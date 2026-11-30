import gzip
import hashlib
import importlib.util
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

TOOLS = pathlib.Path(__file__).resolve().parents[2] / 'tools' / 'deploy'
sys.path.insert(0, str(TOOLS))
from release_io import verify_artifact


class ArtifactTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name)
        self.artifact = self.root / 'backup.gz'
        self.artifact.write_bytes(gzip.compress(b'orders-and-history' * 1000))
        self.digest = hashlib.sha256(self.artifact.read_bytes()).hexdigest()
        self.receipt = self.root / 'verified.json'

    def verify(self, **kwargs):
        return verify_artifact(self.artifact, self.digest, self.receipt, gzip_check=True, **kwargs)

    def test_receipt_reuses_only_unchanged_artifact(self):
        first = self.verify()
        second = self.verify()
        self.assertFalse(first['reused'])
        self.assertEqual(second['reused'], os.name == 'posix')
        self.assertTrue(second['verified'])

    def test_same_size_change_with_restored_mtime_is_detected(self):
        self.verify()
        old = self.artifact.stat()
        time.sleep(0.02)
        content = bytearray(self.artifact.read_bytes())
        content[-9] ^= 1
        self.artifact.write_bytes(content)
        os.utime(self.artifact, ns=(old.st_atime_ns, old.st_mtime_ns))
        with self.assertRaisesRegex(ValueError, 'SHA256'):
            self.verify()

    def test_truncated_gzip_fails_even_with_matching_digest(self):
        self.artifact.write_bytes(self.artifact.read_bytes()[:-5])
        self.digest = hashlib.sha256(self.artifact.read_bytes()).hexdigest()
        with self.assertRaises((EOFError, OSError)):
            self.verify()
        self.assertFalse(self.receipt.exists())

    def test_changed_expected_hash_does_not_use_receipt(self):
        self.verify()
        self.digest = '0' * 64
        with self.assertRaisesRegex(ValueError, 'SHA256'):
            self.verify()

    def test_malformed_receipt_falls_back_to_full_check(self):
        self.receipt.write_text('[]', encoding='utf-8')
        self.assertFalse(self.verify()['reused'])

    def test_force_performs_full_verification(self):
        self.verify()
        with patch('release_io.gzip.open', wraps=gzip.open) as opened:
            self.assertFalse(self.verify(fresh=True)['reused'])
            opened.assert_called_once()

    def test_file_replaced_during_check_has_no_receipt(self):
        original = gzip.open
        def replace_then_open(*args, **kwargs):
            replacement = self.root / 'replacement'
            replacement.write_bytes(self.artifact.read_bytes())
            os.replace(replacement, self.artifact)
            return original(*args, **kwargs)
        with patch('release_io.gzip.open', side_effect=replace_then_open):
            with self.assertRaisesRegex(ValueError, 'changed during'):
                self.verify()
        self.assertFalse(self.receipt.exists())

    def test_wrong_size_fails_before_reuse(self):
        self.verify()
        with self.assertRaisesRegex(ValueError, 'size mismatch'):
            self.verify(expected_size=1)


class RunnerTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name)
        self.runner = TOOLS / 'run_release.py'
        self.job = self.root / 'job'
        self.fixture = self.root / 'fixture.py'
        self.fixture.write_text(
            "import pathlib,sys,time\n"
            "with pathlib.Path('runs.txt').open('a') as f:f.write('run\\n')\n"
            "print('started',flush=True)\n"
            "time.sleep(float(sys.argv[1]))\n"
            "raise SystemExit(int(sys.argv[2]))\n", encoding='utf-8')

    def command(self, delay='0.4', code='0'):
        return [sys.executable, str(self.runner), 'launch', '--job', str(self.job),
                '--cwd', str(self.root), '--', sys.executable, str(self.fixture), delay, code]

    def launch(self, **kwargs):
        result = subprocess.run(self.command(**kwargs), capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return json.loads(result.stdout)

    def wait(self):
        limit = time.monotonic() + 12
        while time.monotonic() < limit:
            result = subprocess.run([sys.executable, str(self.runner), 'status', str(self.job)],
                                    capture_output=True, text=True)
            value = json.loads(result.stdout)
            if value['state'] not in ['launching', 'running']:
                return value, result.returncode
            time.sleep(0.05)
        self.fail('Detached fixture timed out')

    def test_command_finishes_after_launcher_exits(self):
        first = self.launch()
        self.assertEqual(first['state'], 'running')
        final, code = self.wait()
        self.assertEqual(code, 0)
        self.assertTrue(final['success'])
        self.assertEqual(final['exit_code'], 0)
        self.assertIn('started', (self.job / 'command.log').read_text())
        self.assertGreater(final['elapsed_seconds'], 0)

    def test_nonzero_result_is_persisted_and_not_retried(self):
        self.launch(code='7')
        value, exit_code = self.wait()
        self.assertEqual(value['exit_code'], 7)
        self.assertEqual(exit_code, 1)
        again = subprocess.run(self.command(), capture_output=True, text=True)
        self.assertEqual(again.returncode, 1)
        self.assertTrue(json.loads(again.stdout)['reused'])
        self.assertEqual((self.root / 'runs.txt').read_text().splitlines(), ['run'])

    def test_parallel_launches_run_only_once(self):
        processes = [subprocess.Popen(self.command(delay='1'), stdout=subprocess.PIPE,
                                      stderr=subprocess.PIPE, text=True) for _ in range(3)]
        values = []
        for process in processes:
            stdout, stderr = process.communicate(timeout=10)
            self.assertEqual(process.returncode, 0, stderr)
            values.append(json.loads(stdout))
        final, _ = self.wait()
        self.assertTrue(final['success'])
        self.assertEqual(len({v['attempt'] for v in values}), 1)
        self.assertEqual((self.root / 'runs.txt').read_text().splitlines(), ['run'])

    def test_closed_launcher_output_does_not_stop_command(self):
        process = subprocess.Popen(self.command(), stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        process.stdout.close()
        self.assertEqual(process.wait(timeout=8), 0)
        value, _ = self.wait()
        self.assertTrue(value['success'])
        self.assertEqual((self.root / 'runs.txt').read_text().splitlines(), ['run'])

    def test_stale_running_is_reported_without_rerun(self):
        self.job.mkdir()
        (self.job / 'status.json').write_text(json.dumps({'state':'running','success':False}), encoding='utf-8')
        value = subprocess.run([sys.executable, str(self.runner), 'status', str(self.job)],
                               capture_output=True, text=True)
        self.assertEqual(value.returncode, 1)
        self.assertEqual(json.loads(value.stdout)['state'], 'interrupted')
        self.assertFalse((self.root / 'runs.txt').exists())


if __name__ == '__main__':
    unittest.main()
