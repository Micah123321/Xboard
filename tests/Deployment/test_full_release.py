"""Isolated behavioral tests; no daemon, PHP, network, or production data.

Run only this module in an isolated tools/deploy + tests/Deployment snapshot.
Release.__init__ pins a production public path; method fixtures intentionally
bypass that host binding while retaining real file, receipt and hash checks.
"""
import copy
import gzip
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import tarfile
import tempfile
import time
import unittest
from unittest.mock import Mock, patch
import urllib.request


ENTRY = Path(__file__).resolve().parents[2] / 'tools' / 'deploy' / 'full_release.py'


def import_release():
    spec = importlib.util.spec_from_file_location('full_release_under_test', ENTRY)
    module = importlib.util.module_from_spec(spec)
    # Import must not parse CLI arguments or reach any external execution path.
    with patch('argparse.ArgumentParser.parse_args', side_effect=AssertionError('main ran')), \
            patch.object(subprocess, 'run', side_effect=AssertionError('process on import')), \
            patch.object(subprocess, 'Popen', side_effect=AssertionError('process on import')), \
            patch.object(urllib.request, 'build_opener', side_effect=AssertionError('HTTP on import')):
        spec.loader.exec_module(module)
    return module


release = import_release()


def checksum(data):
    return hashlib.sha256(data).hexdigest()


def encode(value):
    return json.dumps(value, sort_keys=True, separators=(',', ':')).encode()


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        for owner, name in ((subprocess, 'run'), (subprocess, 'Popen'),
                            (urllib.request, 'urlopen'), (urllib.request, 'build_opener')):
            blocker = patch.object(owner, name, side_effect=AssertionError('external I/O: ' + name))
            mock = blocker.start()
            self.addCleanup(blocker.stop)
            self.addCleanup(mock.assert_not_called)
        temp = tempfile.TemporaryDirectory(prefix='full-release-test-')
        self.addCleanup(temp.cleanup)
        self.workspace = Path(temp.name).resolve()
        self.r = release.Release.__new__(release.Release)
        r = self.r
        r.root = self.workspace / 'project'
        r.bundle = self.workspace / 'bundle'
        r.state = self.workspace / 'state'
        r.public = self.workspace / 'public'
        for path in (r.root, r.bundle, r.state, r.public):
            path.mkdir()
        r.base = r.root / 'compose.yaml'
        r.override = r.root / 'compose.override.yaml'
        self.original_override = b'{"services":{"web":{"environment":{"MODE":"original"}}}}'
        r.base.write_bytes(b'services: {}\n')
        r.override.write_bytes(self.original_override)
        r.timeout = 30
        r.identity = checksum(b'synthetic manifest identity')
        self.old_public = {'index.html': b'<script src="assets/old.abc.js"></script>',
                           'assets/old.abc.js': b'old application'}
        for name, data in self.old_public.items():
            self.put(r.public / name, data)
        payload = {
            'src': {'app/example.php': b'<?php // synthetic fixture'},
            'admin': {'index.html': b'admin candidate'},
            'user': {'index.html': b'<script src="assets/new.def.js"></script>',
                     'assets/new.def.js': b'new application'},
        }
        r.files = {}
        for group, entries in payload.items():
            r.files[group] = []
            for name, data in entries.items():
                self.put(r.bundle / group / name, data)
                r.files[group].append({'path': name, 'sha256': checksum(data), 'size': len(data)})
        self.image_config = {'Env': ['MODE=original'], 'Entrypoint': ['/entrypoint'],
                             'Cmd': ['serve'], 'User': '1000', 'WorkingDir': '/app'}
        runtime = release.Release.runtime(self.image_config, [])
        self.live = {name: {'id': 'container-' + name, 'image': 'sha256:' + checksum(name.encode()),
                            'running': True, 'restarts': 0, 'runtime': copy.deepcopy(runtime),
                            'mounts_sha256': checksum(encode([]))}
                     for name in (*release.SERVICES, 'redis')}
        self.initial_live = copy.deepcopy(self.live)
        self.images = {name: 'sha256:' + checksum(('candidate-' + name).encode())
                       for name in release.SERVICES}
        self.config = {'services': {name: {'image': value['image'], 'environment': {'MODE': 'original'}}
                                    for name, value in self.live.items()}}
        r.m = {'project': 'synthetic', 'release_id': 'fixture-release',
               'compose_base_sha256': checksum(r.base.read_bytes()),
               'compose_override_sha256': checksum(self.original_override),
               'backup_max_age_seconds': 3600,
               'source_revision': 'a' * 40,
               'static_policy': {'fixed_file_strategy': 'require-unchanged',
                                 'content_addressed_paths': ['assets/new.def.js']},
               'services': {name: {'expected_image_id': self.live[name]['image'], 'target': '/app'}
                            for name in release.SERVICES}}
        self.review_bundle()
        self.put(r.state / 'original.override', self.original_override)
        for filename, images in (('candidate.images.json', self.images),
                                  ('rollback.images.json', {s: self.live[s]['image'] for s in release.SERVICES})):
            self.put(r.state / filename, encode({'services': {s: {'image': image} for s, image in images.items()}}))
        self.prepared = {'baseline': copy.deepcopy(self.live), 'images': self.images,
                         'config_sha256': checksum(encode(self.config)),
                         'non_image_config_sha256': checksum(encode(r.without_images(self.config))),
                         'source_revision': r.m['source_revision'],
                         'source_review_sha256': r.m['source_review']['sha256'],
                         'overlay_sha256': checksum((r.state / 'candidate.images.json').read_bytes())}
        r.save('prepared.json', self.prepared)
        self.backup_public()
        self.replacement = r.state / 'candidate.override.json'
        self.put(self.replacement, encode({'services': {s: {'image': image} for s, image in self.images.items()}}))
        self.failure_stage = None
        self.events = []
        r.snapshot = Mock(side_effect=lambda allow_missing=False: copy.deepcopy(self.live))
        r.config = Mock(side_effect=self.resolve_config)
        r.compose = Mock(side_effect=self.command)
        r.docker = Mock(side_effect=self.docker)
        r.install_override = Mock(return_value=self.replacement)
        r.php = Mock(side_effect=lambda *args, **kwargs: self.stage('migrate'))
        r.migrate = Mock(wraps=r.migrate)
        self.real_publish = r.publish
        r.publish = Mock(side_effect=self.publish)
        r.health = Mock(side_effect=self.health)
        r.rollback = Mock(wraps=r.rollback)

    @staticmethod
    def put(path, data):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)

    def review_bundle(self):
        r = self.r
        common = {'source_revision': r.m['source_revision'], 'decision': 'approved',
                  'reviewed_by': 'fixture reviewer', 'summary': 'Synthetic reviewed fixture'}
        report = b'Synthetic test report: passed; not evidence for a real deployment.'
        self.put(r.bundle / 'reports/unit.txt', report)
        reports = [{'path': 'reports/unit.txt', 'sha256': checksum(report)}]
        reviews = {
            'source_review': ('source-review.json', {**common, 'files': r.files['src'],
                'complete_source_roots': list(release.ROOTS),
                'inventory_sha256': checksum(encode(r.files['src']))}),
            'validation': ('validation.json', {**common, 'reports': reports,
                'inventory_sha256': checksum(encode(r.files)),
                'artifact_sha256': {g: checksum(encode(v)) for g, v in r.files.items()}}),
        }
        for key, (name, value) in reviews.items():
            data = encode(value)
            self.put(r.bundle / name, data)
            r.m[key] = {'path': name, 'sha256': checksum(data)}
        r.m['validation']['reports'] = reports

    def add_fixed_asset(self, name='config.json', data=b'candidate fixed file'):
        self.put(self.r.bundle / 'user' / name, data)
        self.r.files['user'].append({'path': name, 'sha256': checksum(data), 'size': len(data)})
        self.review_bundle()
        self.backup_public()
        return self.r.public / name

    def assert_automatic_rollback(self):
        self.r.rollback.assert_called_once()
        self.assertEqual(self.r.rollback.call_args.args, ())
        arguments = self.r.rollback.call_args.kwargs
        self.assertEqual(set(arguments), {'journal', 'prepared'})
        self.assertEqual(arguments['prepared'], self.r.receipt('prepared.json'))
        return arguments['journal']

    def backup_public(self):
        r = self.r
        archive = r.state / 'public-before.tar.gz'
        # Index is deliberately first in the archive to exercise rollback ordering.
        with tarfile.open(archive, 'w:gz') as stream:
            for name, data in self.old_public.items():
                member = tarfile.TarInfo(name)
                member.size = len(data)
                member.mode = 0o644
                stream.addfile(member, io.BytesIO(data))
        database = r.state / 'database-before.sql.gz'
        database.write_bytes(gzip.compress(b'synthetic backup; never restored'))
        r.save('backup.json', {'created_at': time.time(),
                              'database_identity_sha256': checksum(b'synthetic database identity'),
                              'static_plan': r.static_plan(release.tree(r.public)),
                              'files': {p.name: {'sha256': checksum(p.read_bytes()), 'size': p.stat().st_size}
                                        for p in (archive, database)},
                              'public_files': {name: {'sha256': checksum(data), 'size': len(data)}
                                               for name, data in self.old_public.items()}})

    def resolve_config(self, overlay=None):
        config = copy.deepcopy(self.config)
        for path in (self.r.override, overlay):
            if path:
                for service, settings in json.loads(Path(path).read_bytes())['services'].items():
                    config['services'][service].update(settings)
        return config

    def docker(self, *args, **kwargs):
        if args[:2] == ('image', 'inspect') and len(args) == 3:
            return encode([{'Id': args[2], 'Config': copy.deepcopy(self.image_config)}])
        if args[0] == 'start':
            expected = {value['id'] for value in self.live.values() if not value['running']}
            self.assertEqual(set(args[1:]), expected)
            for value in self.live.values():
                if value['id'] in args[1:]:
                    value['running'] = True
            self.stage('start')
            return b''
        raise AssertionError('Unexpected Docker command: ' + repr(args))

    def stage(self, name):
        self.events.append(name)
        if self.failure_stage == name:
            self.failure_stage = None
            raise RuntimeError('injected ' + name)

    def command(self, *args, **kwargs):
        self.assertIn(args[0], ('stop', 'up'))
        if args[0] == 'stop':
            # Docker can stop some services before the CLI reports a failure.
            for name in release.PHP_SERVICES:
                self.live[name]['running'] = False
                if self.failure_stage == 'stop':
                    break
        else:
            config = self.resolve_config(kwargs.get('overlay'))
            for name in release.SERVICES:
                self.live[name]['running'] = True
                self.live[name]['image'] = config['services'][name]['image']
        self.stage(args[0])
        return b''

    def publish(self, journal, backup):
        if self.failure_stage == 'publish':
            real_atomic = release.atomic

            def fail_after_asset(path, data, mode=0o600):
                real_atomic(path, data, mode)
                if self.r.public in Path(path).parents and Path(path).name != 'index.html':
                    self.stage('publish')

            with patch.object(release, 'atomic', side_effect=fail_after_asset):
                self.real_publish(journal, backup)
        else:
            self.real_publish(journal, backup)
        self.stage('publish')

    def health(self, images, redis, candidate=True):
        self.assertEqual(self.live['redis'], redis)
        for name, image in images.items():
            self.assertTrue(self.live[name]['running'], name)
            self.assertEqual(self.live[name]['image'], image, name)
        self.stage('health' if candidate else 'rollback-health')

    def assert_failure_rolls_back(self, stage):
        self.failure_stage = stage
        with self.assertRaisesRegex(release.ReleaseError, 'application/static rolled back'):
            self.r.deploy()
        self.assert_automatic_rollback()
        self.assertIn(stage, self.events)
        self.assertEqual(self.events[-1], 'rollback-health')
        self.assertEqual(self.r.override.read_bytes(), self.original_override)
        for name, data in self.old_public.items():
            self.assertEqual((self.r.public / name).read_bytes(), data)
        journal = self.r.receipt('deploy.json')
        self.assertEqual(journal['status'], 'rolled_back')
        self.assertIs(journal['database_restored'], False)
        rollback_health = self.r.health.call_args
        self.assertEqual(rollback_health.args, ({s: self.initial_live[s]['image'] for s in release.SERVICES},
                                               self.initial_live['redis'], False))

    def test_stop_failure_rolls_back(self):
        self.assert_failure_rolls_back('stop')
        self.r.migrate.assert_not_called()

    def test_migrate_failure_rolls_back(self):
        self.assert_failure_rolls_back('migrate')
        self.r.publish.assert_not_called()

    def test_publish_failure_rolls_back_partial_static_changes(self):
        self.assert_failure_rolls_back('publish')
        self.assertEqual((self.r.public / 'assets/new.def.js').read_bytes(), b'new application')

    def test_up_failure_rolls_back_installed_override(self):
        self.assert_failure_rolls_back('up')

    def test_health_failure_rolls_back(self):
        self.assert_failure_rolls_back('health')

    def test_interrupt_during_migration_also_rolls_back(self):
        self.r.php.side_effect = KeyboardInterrupt
        with self.assertRaisesRegex(release.ReleaseError, 'application/static rolled back'):
            self.r.deploy()
        self.assert_automatic_rollback()
        self.assertEqual(self.r.receipt('deploy.json')['status'], 'rolled_back')

    def test_rollback_failure_reports_incomplete_recovery_and_keeps_recovery_phase(self):
        self.r.health.side_effect = RuntimeError('health failed')
        with self.assertRaisesRegex(release.ReleaseError, 'automatic rollback incomplete; explicit recovery required'):
            self.r.deploy()
        self.assert_automatic_rollback()
        self.assertEqual(self.r.health.call_count, 2)
        journal = self.r.receipt('deploy.json')
        self.assertEqual(journal['status'], 'rolling_back')
        self.assertEqual(journal['rollback_phase'], 'containers-restored')
        self.assertTrue(journal['static_restored'])
        self.assertNotIn('database_restored', journal)

    def test_static_rollback_commits_index_last_and_keeps_extra_hashed_asset(self):
        self.r.deploy()
        writes = []
        real_atomic = release.atomic

        def observe(path, data, mode=0o600):
            path = Path(path)
            if self.r.public in path.parents:
                writes.append(path.relative_to(self.r.public).as_posix())
                if path.name == 'index.html':
                    self.assertEqual((self.r.public / 'assets/old.abc.js').read_bytes(), b'old application')
            return real_atomic(path, data, mode)

        self.put(self.r.public / 'assets/old.abc.js', b'damaged after deployment')
        with patch.object(release, 'atomic', side_effect=observe):
            self.r.rollback()
        self.assertEqual(writes[-1], 'index.html')
        self.assertEqual(set(writes), set(self.old_public))
        self.assertEqual((self.r.public / 'index.html').read_bytes(), self.old_public['index.html'])
        self.assertEqual((self.r.public / 'assets/new.def.js').read_bytes(), b'new application')

    def assert_preflight_failure(self, message):
        with self.assertRaisesRegex(release.ReleaseError, message):
            self.r.deploy()
        self.r.compose.assert_not_called()
        self.r.migrate.assert_not_called()
        self.r.publish.assert_not_called()
        self.r.rollback.assert_not_called()
        self.assertFalse((self.r.state / 'deploy.json').exists())

    def test_deploy_rejects_unexpected_override_before_stop(self):
        self.r.override.write_bytes(b'operator edit')
        self.assert_preflight_failure('Compose override drift')
        self.assertEqual(self.r.override.read_bytes(), b'operator edit')

    def test_deploy_rejects_base_config_file_drift(self):
        self.r.base.write_bytes(b'operator base edit')
        self.assert_preflight_failure('Compose base drift')

    def test_deploy_rejects_resolved_config_drift(self):
        self.config['services']['web']['labels'] = {'review': 'unreviewed'}
        self.assert_preflight_failure('Resolved Compose config drift')

    def test_deploy_rejects_non_image_candidate_override_changes(self):
        overlay = self.r.state / 'candidate.images.json'
        value = json.loads(overlay.read_bytes())
        value['services']['web']['privileged'] = True
        overlay.write_bytes(encode(value))
        # Matching receipt deliberately isolates semantic checks from checksum checks.
        self.prepared['overlay_sha256'] = checksum(overlay.read_bytes())
        self.r.save('prepared.json', self.prepared)
        self.assert_preflight_failure('Compose changes beyond images')

    def test_deploy_rejects_candidate_overlay_checksum_drift(self):
        with (self.r.state / 'candidate.images.json').open('ab') as stream:
            stream.write(b' ')
        self.assert_preflight_failure('Candidate overlay drift')

    def test_rollback_preserves_unrelated_override_edits(self):
        self.r.deploy()
        self.r.override.write_bytes(b'operator edit after deploy')
        before = {p: p.read_bytes() for p in self.r.public.rglob('*') if p.is_file()}
        self.r.compose.reset_mock()
        with self.assertRaisesRegex(release.ReleaseError, 'Override changed outside this release'):
            self.r.rollback()
        self.r.compose.assert_not_called()
        self.assertEqual(self.r.override.read_bytes(), b'operator edit after deploy')
        self.assertEqual({p: p.read_bytes() for p in before}, before)
        self.assertEqual(self.r.receipt('deploy.json')['status'], 'deployed')

    def test_deployed_reentry_only_checks_health_without_repeating_cutover(self):
        self.r.deploy()
        before = {p: p.read_bytes() for root in (self.r.root, self.r.public, self.r.state)
                  for p in root.rglob('*') if p.is_file()}
        for method in (self.r.compose, self.r.migrate, self.r.publish, self.r.health,
                       self.r.install_override, self.r.rollback):
            method.reset_mock()
        self.r.deploy()
        self.r.health.assert_called_once_with(self.images, self.initial_live['redis'])
        for method in (self.r.compose, self.r.migrate, self.r.publish,
                       self.r.install_override, self.r.rollback):
            method.assert_not_called()
        self.assertEqual({p: p.read_bytes() for p in before}, before)

    def test_deployed_reentry_rejects_override_drift(self):
        self.r.deploy()
        self.r.override.write_bytes(b'unrelated update')
        self.r.health.reset_mock()
        self.r.rollback.reset_mock()
        with self.assertRaisesRegex(release.ReleaseError, 'Deployed override drift'):
            self.r.deploy()
        self.r.health.assert_not_called()
        self.r.rollback.assert_not_called()

    def test_bundle_content_corruption_prevents_cutover(self):
        (self.r.bundle / 'user/assets/new.def.js').write_bytes(b'bad application')
        self.assert_preflight_failure('Bundle inventory mismatch')

    def test_unlisted_bundle_file_prevents_cutover(self):
        self.put(self.r.bundle / 'user/assets/unlisted.js', b'undeclared')
        self.assert_preflight_failure('Bundle inventory mismatch')

    def test_manifest_evidence_path_traversal_prevents_cutover(self):
        outside = self.workspace / 'validation.json'
        outside.write_bytes((self.r.bundle / 'validation.json').read_bytes())
        for name in ('../validation.json', '/validation.json', 'a/../../validation.json',
                     './validation.json', 'a//validation.json', 'a\\validation.json'):
            with self.subTest(path=name):
                self.r.m['validation']['path'] = name
                self.assert_preflight_failure('path|Path')
        self.assertEqual(outside.read_bytes(), (self.r.bundle / 'validation.json').read_bytes())

    def test_constructor_rejects_manifest_project_directory_traversal(self):
        manifest = self.workspace / 'manifest.json'
        manifest.write_bytes(encode({'schema': 1, 'ready': True, 'release_id': 'fixture',
                                     'project': 'fixture',
                                     'project_dir': str(self.r.root / '..' / 'public')}))
        with self.assertRaisesRegex(release.ReleaseError, 'absolute normalized path'):
            release.Release(manifest)
        self.assertEqual((self.r.public / 'index.html').read_bytes(), self.old_public['index.html'])

    def test_manifest_inventory_path_parser_rejects_escape_and_noncanonical_names(self):
        for name in ('../outside.js', 'assets/../../outside.js', '/outside.js',
                     'assets//file.js', './index.html', 'C:/outside.js', 'assets\\file.js'):
            with self.subTest(path=name):
                with self.assertRaises(release.ReleaseError):
                    release.relative(name)
        self.assertEqual(release.relative('assets/app.8e0c7.js'), 'assets/app.8e0c7.js')

    def test_validation_receipt_checksum_failure_prevents_cutover(self):
        (self.r.bundle / 'validation.json').write_bytes(b'{}')
        self.assert_preflight_failure('Review evidence hash mismatch')

    def test_validation_review_must_approve_revision_and_exact_artifacts(self):
        original = json.loads((self.r.bundle / 'validation.json').read_bytes())
        cases = (
            ({'decision': 'rejected'}, 'Independent review'),
            ({'source_revision': 'b' * 40}, 'Independent review'),
            ({'reviewed_by': ' '}, 'Independent review'),
            ({'inventory_sha256': checksum(b'another inventory')}, 'Test review must bind'),
            ({'artifact_sha256': {}}, 'Test review must bind'),
            ({'reports': []}, 'Test review must bind'),
        )
        for changes, message in cases:
            with self.subTest(changes=changes):
                data = encode({**original, **changes})
                (self.r.bundle / 'validation.json').write_bytes(data)
                self.r.m['validation']['sha256'] = checksum(data)
                self.assert_preflight_failure(message)

    def test_corrupt_database_backup_does_not_block_application_rollback(self):
        self.r.deploy()
        database = self.r.state / 'database-before.sql.gz'
        database.write_bytes(b'corrupted archive')
        with patch.object(self.r, 'verify_backup', wraps=self.r.verify_backup) as verify:
            result = self.r.rollback()
        verify.assert_called_once_with(database=False)
        self.assertEqual(result['validity'], 'runtime-verified')
        self.assertEqual(database.read_bytes(), b'corrupted archive')
        self.assertEqual(self.r.override.read_bytes(), self.original_override)
        self.assertEqual((self.r.public / 'index.html').read_bytes(), self.old_public['index.html'])
        self.assertFalse(self.r.receipt('deploy.json')['database_restored'])

    def test_failed_journal_writes_still_restart_stopped_original_containers(self):
        real_save = self.r.save
        failed_statuses = []

        def fail_recovery_journal(name, value):
            if name == 'deploy.json' and value['status'] in ('failed', 'rolling_back', 'rolled_back'):
                failed_statuses.append(value['status'])
                raise OSError('synthetic journal storage failure')
            return real_save(name, value)

        self.failure_stage = 'stop'
        with patch.object(self.r, 'save', side_effect=fail_recovery_journal), \
                patch.object(release.sys, 'stderr', new=io.StringIO()):
            with self.assertRaisesRegex(release.ReleaseError, 'application/static rolled back'):
                self.r.deploy()
        journal = self.assert_automatic_rollback()
        self.assertEqual(journal['status'], 'rolled_back')
        self.assertEqual(journal['static_written'], [])
        self.assertEqual(self.live, self.initial_live)
        self.assertEqual(self.events, ['stop', 'start', 'rollback-health'])
        self.assertEqual(failed_statuses, ['failed', 'rolling_back', 'rolled_back'])
        # The persisted receipt is stale; recovery succeeds using the in-memory journal.
        self.assertEqual(self.r.receipt('deploy.json')['status'], 'switching')
        self.r.migrate.assert_not_called()

    def test_stop_failure_does_not_read_backups_corrupted_after_preflight(self):
        command = self.command

        def corrupt_after_stop(*args, **kwargs):
            try:
                return command(*args, **kwargs)
            finally:
                if args[0] == 'stop':
                    for name in ('backup.json', 'database-before.sql.gz', 'public-before.tar.gz'):
                        (self.r.state / name).write_bytes(b'broken after preflight')

        self.r.compose.side_effect = corrupt_after_stop
        with patch.object(self.r, 'verify_backup', wraps=self.r.verify_backup) as verify:
            self.assert_failure_rolls_back('stop')
        verify.assert_called_once_with(fresh=True)
        self.assertEqual(self.live, self.initial_live)
        self.assertEqual(self.r.receipt('deploy.json')['static_written'], [])
        self.assertIn('start', self.events)

    def test_rollback_removes_only_written_unchanged_new_fixed_files(self):
        added = self.add_fixed_asset()
        self.r.deploy()
        journal = self.r.receipt('deploy.json')
        self.assertEqual(set(journal['static_written']), {f['path'] for f in self.r.files['user']})
        self.assertEqual(journal['static_written'][-1], 'index.html')
        self.assertTrue(added.exists())
        unrelated = self.r.public / 'operator.json'
        self.put(unrelated, b'operator owned')
        result = self.r.rollback()
        self.assertFalse(added.exists())
        self.assertEqual(unrelated.read_bytes(), b'operator owned')
        self.assertEqual(result['retained_changed_fixed'], [])
        self.assertEqual((self.r.public / 'assets/new.def.js').read_bytes(), b'new application')

    def test_rollback_preserves_new_fixed_file_with_hash_drift(self):
        added = self.add_fixed_asset()
        self.r.deploy()
        added.write_bytes(b'operator modified fixed file')
        result = self.r.rollback()
        self.assertEqual(added.read_bytes(), b'operator modified fixed file')
        self.assertEqual(result['retained_changed_fixed'], ['config.json'])
        self.assertEqual(self.r.receipt('deploy.json')['retained_changed_fixed'], ['config.json'])
        self.assertEqual((self.r.public / 'index.html').read_bytes(), self.old_public['index.html'])

    def test_publish_records_fixed_write_intent_before_atomic_write(self):
        added = self.add_fixed_asset()
        atomic = release.atomic

        def fail_after_fixed_write(path, data, mode=0o600):
            if Path(path) == added:
                self.assertIn('config.json', self.r.receipt('deploy.json')['static_written'])
                atomic(path, data, mode)
                raise OSError('interrupted after fixed-file rename')
            return atomic(path, data, mode)

        with patch.object(release, 'atomic', side_effect=fail_after_fixed_write):
            with self.assertRaisesRegex(release.ReleaseError, 'application/static rolled back'):
                self.r.deploy()
        self.assert_automatic_rollback()
        self.assertFalse(added.exists())
        journal = self.r.receipt('deploy.json')
        self.assertNotIn('index.html', journal['static_written'])
        self.assertTrue(journal['static_restored'])
        self.assertEqual((self.r.public / 'index.html').read_bytes(), self.old_public['index.html'])

    def test_existing_fixed_filename_change_is_blocked_before_stop(self):
        added = self.add_fixed_asset()
        original = b'original fixed file'
        self.old_public['config.json'] = original
        self.put(added, original)
        # Build a valid archive receipt before changing the candidate inventory.
        entry = next(f for f in self.r.files['user'] if f['path'] == 'config.json')
        candidate = (self.r.bundle / 'user/config.json').read_bytes()
        entry.update(sha256=checksum(original), size=len(original))
        self.backup_public()
        entry.update(sha256=checksum(candidate), size=len(candidate))
        self.assert_preflight_failure('Changed fixed/immutable filename')
        self.assertEqual(added.read_bytes(), original)

    def test_deploy_rejects_runtime_baseline_drift(self):
        for field, value, message in (
                ('id', 'replacement-container', 'Container baseline changed'),
                ('restarts', 1, 'Container baseline changed'),
                ('mounts_sha256', checksum(b'changed mount metadata'), 'Container baseline changed'),
                ('runtime', {**self.initial_live['web']['runtime'], 'User': '2000'},
                 'Compose changes were not applied')):
            with self.subTest(field=field):
                self.live = copy.deepcopy(self.initial_live)
                self.live['web'][field] = value
                self.assert_preflight_failure(message)

    def test_deployed_reentry_rejects_runtime_drift_before_health(self):
        self.r.deploy()
        self.live['web']['runtime']['environment_sha256'] = checksum(b'drift')
        self.r.health.reset_mock()
        self.r.compose.reset_mock()
        with self.assertRaisesRegex(release.ReleaseError, 'Container runtime or mount drift'):
            self.r.deploy()
        self.r.health.assert_not_called()
        self.r.compose.assert_not_called()
        self.r.rollback.assert_not_called()

    def test_tar_member_corruption_is_detected_even_with_updated_outer_hash(self):
        self.r.deploy()
        archive = self.r.state / 'public-before.tar.gz'
        with tarfile.open(archive, 'w:gz') as stream:
            for name, data in self.old_public.items():
                member = tarfile.TarInfo(name)
                member.size = len(data)
                stream.addfile(member, io.BytesIO(b'x' * len(data)))
        backup = self.r.receipt('backup.json')
        backup['files'][archive.name] = {'sha256': checksum(archive.read_bytes()),
                                         'size': archive.stat().st_size}
        self.r.save('backup.json', backup)
        public_before = release.tree(self.r.public)
        self.r.compose.reset_mock()
        with self.assertRaisesRegex(release.ReleaseError, 'Archive member hash mismatch'):
            self.r.rollback()
        self.assertEqual(release.tree(self.r.public), public_before)
        self.assertEqual(self.r.override.read_bytes(), self.original_override)
        self.r.compose.assert_called_once_with(
            'up', '-d', '--no-deps', '--no-build', '--pull', 'never', *release.SERVICES,
            overlay=self.r.state / 'rollback.images.json')
        self.assertEqual(self.live, self.initial_live)
        self.assertEqual(self.r.receipt('deploy.json')['status'], 'rolling_back')

    def test_database_identity_is_required_before_cutover(self):
        backup = self.r.receipt('backup.json')
        backup.pop('database_identity_sha256')
        self.r.save('backup.json', backup)
        self.assert_preflight_failure('Backup lacks database identity binding')

    def test_migration_binds_candidate_php_to_backup_database_identity(self):
        self.r.deploy()
        self.r.php.assert_called_once()
        args, kwargs = self.r.php.call_args
        identity = self.r.receipt('backup.json')['database_identity_sha256']
        self.assertIn('$expectedIdentity=' + json.dumps(identity), args[0])
        self.assertEqual(kwargs, {'candidate': True})

    def test_rollback_does_not_require_candidate_images_to_exist(self):
        self.r.deploy()
        self.r.docker.reset_mock()
        self.r.docker.side_effect = AssertionError('candidate image inspection during rollback')
        result = self.r.rollback()
        self.r.docker.assert_not_called()
        self.assertEqual(result['validity'], 'runtime-verified')

    def test_prepared_receipt_requires_same_source_review(self):
        self.prepared['source_review_sha256'] = checksum(b'other source review')
        self.r.save('prepared.json', self.prepared)
        self.assert_preflight_failure('Prepared source review drift')

    def test_source_review_must_cover_exact_source_inventory(self):
        path = self.r.bundle / 'source-review.json'
        review = json.loads(path.read_bytes())
        review['files'] = []
        path.write_bytes(encode(review))
        self.r.m['source_review']['sha256'] = checksum(path.read_bytes())
        self.assert_preflight_failure('Independent source review must cover')

    def test_test_report_corruption_is_rejected_before_cutover(self):
        (self.r.bundle / 'reports/unit.txt').write_bytes(b'altered report')
        self.assert_preflight_failure('Test report bytes differ from review')


class ImportTests(unittest.TestCase):
    def test_import_does_not_run_main(self):
        module = import_release()
        self.assertTrue(callable(module.main))
        self.assertTrue(callable(module.Release.deploy))


if __name__ == '__main__':
    unittest.main()
