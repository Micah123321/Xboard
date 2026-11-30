import json
import os
import pathlib
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

TOOLS = pathlib.Path(__file__).resolve().parents[2] / 'tools' / 'deploy'
sys.path.insert(0, str(TOOLS))
from cleanup_backups import DAY, apply_cleanup, plan_cleanup


class CleanupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name) / 'releases'
        self.old = self.root / 'old' / 'backup' / 'database.sql.gz'
        self.current = self.root / 'current' / 'backup' / 'database.sql.gz'
        for path in [self.old, self.current]:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b'backup')
        self.clock = time.time() + 9 * DAY
        self.plan_file = self.root / 'retention-plan.json'
        self.report = self.root / 'retention-report.json'

    def make_plan(self, **kwargs):
        with patch('cleanup_backups.time.time', return_value=self.clock):
            plan = plan_cleanup(self.root, ['current'], **kwargs)
        self.plan_file.write_text(json.dumps(plan), encoding='utf-8')
        return plan

    def apply(self):
        with patch('cleanup_backups.time.time', return_value=self.clock):
            return apply_cleanup(self.root, self.plan_file, self.report)

    def test_preview_is_read_only_and_apply_keeps_current_and_recent(self):
        recent = self.old.parent / 'recent.sql.gz'
        recent.write_bytes(b'recent')
        os.utime(recent, (self.clock, self.clock))
        plan = self.make_plan()
        self.assertEqual([r['path'] for r in plan['files']], ['old/backup/database.sql.gz'])
        self.assertTrue(self.old.exists())
        report = self.apply()
        self.assertEqual(report['state'], 'completed')
        self.assertEqual(report['deleted_bytes'], 6)
        self.assertFalse(self.old.exists())
        self.assertTrue(recent.exists())
        self.assertTrue(self.current.exists())

    def test_recent_copy_with_old_source_mtime_is_kept(self):
        os.utime(self.old, (1, 1))
        plan = plan_cleanup(self.root, ['current'])
        self.assertEqual(plan['count'], 0)

    def test_active_mount_is_excluded(self):
        plan = self.make_plan(active_paths=[str(self.old.parent)])
        self.assertEqual(plan['count'], 0)
        self.assertTrue(self.old.exists())

    def test_files_outside_backup_are_never_selected(self):
        source = self.root / 'old' / 'deploy.py'
        source.write_text('print(1)')
        plan = self.make_plan()
        self.assertEqual(plan['count'], 1)
        self.apply()
        self.assertTrue(source.exists())

    def test_changed_file_aborts_before_any_deletion(self):
        self.make_plan()
        self.old.write_bytes(b'new-backup')
        with self.assertRaisesRegex(ValueError, 'changed'):
            self.apply()
        self.assertTrue(self.old.exists())
        self.assertFalse(self.report.exists())

    def test_path_escape_plan_is_rejected(self):
        plan = self.make_plan()
        plan['files'][0]['path'] = '../outside/backup/data'
        self.plan_file.write_text(json.dumps(plan))
        with self.assertRaisesRegex(ValueError, 'Invalid backup path'):
            self.apply()
        self.assertTrue(self.old.exists())

    def test_expired_plan_requires_new_preview(self):
        self.make_plan()
        with patch('cleanup_backups.time.time', return_value=self.clock + 3601):
            with self.assertRaisesRegex(ValueError, 'last hour'):
                apply_cleanup(self.root, self.plan_file, self.report)
        self.assertTrue(self.old.exists())

    def test_hardlinked_backup_is_excluded(self):
        linked = self.root / 'linked-source'
        os.link(self.old, linked)
        plan = self.make_plan()
        self.assertEqual(plan['count'], 0)
        self.assertTrue(linked.exists())

    @unittest.skipIf(os.name == 'nt', 'Symlinks require a separate Windows privilege')
    def test_symlink_backup_directory_is_excluded(self):
        outside = self.root / 'outside'
        outside.mkdir()
        (outside / 'data').write_bytes(b'keep')
        release = self.root / 'linked'
        release.mkdir()
        (release / 'backup').symlink_to(outside, target_is_directory=True)
        self.make_plan()
        self.apply()
        self.assertTrue((outside / 'data').exists())


if __name__ == '__main__':
    unittest.main()
