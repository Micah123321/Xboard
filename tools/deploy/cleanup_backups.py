#!/usr/bin/env python3
"""Plan and apply seven-day retention only within RELEASE_ROOT/<release>/backup/."""
import argparse
import hashlib
import json
import os
import pathlib
import stat
import time

from release_io import atomic_json, identity

DAY = 86400


def checked_root(root):
    root = pathlib.Path(root).absolute()
    if root.is_symlink() or not root.is_dir() or root == pathlib.Path(root.anchor):
        raise ValueError('Expected an existing real release directory')
    return root.resolve()


def candidate(root, relative, protected):
    relative = pathlib.PurePosixPath(relative)
    if relative.is_absolute() or '..' in relative.parts or len(relative.parts) < 3:
        raise ValueError('Invalid backup path')
    if relative.parts[1] != 'backup' or relative.parts[0] in protected:
        raise ValueError('Path is outside an unprotected release backup directory')
    current = root
    for part in relative.parts:
        current = current / part
        if current.is_symlink():
            raise ValueError('Backup path contains a symlink')
    info = current.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError('Backup is not an independent regular file')
    if not current.resolve().is_relative_to(root):
        raise ValueError('Backup escaped release root')
    return current


def plan_cleanup(root, protected, *, now=None, days=7, active_paths=()):
    root = checked_root(root)
    if days < 7 or not protected:
        raise ValueError('Keep at least seven days and explicitly protect the current release')
    if any('/' in name or '\\' in name or name in ['', '.', '..'] for name in protected):
        raise ValueError('Protected releases must be direct directory names')
    for name in protected:
        if (root / name).is_symlink() or not (root / name).is_dir():
            raise ValueError('Protected release does not exist')
    now = time.time() if now is None else now
    cutoff = now - days * DAY
    active = [pathlib.Path(p).resolve() for p in active_paths]
    files, kept, skipped = [], 0, []
    for release in sorted(root.iterdir()):
        if release.is_symlink() or not release.is_dir():
            continue
        backup = release / 'backup'
        if backup.is_symlink() or not backup.is_dir():
            continue
        for directory, dirs, names in os.walk(backup, followlinks=False):
            dirs[:] = [d for d in dirs if not (pathlib.Path(directory) / d).is_symlink()]
            for name in sorted(names):
                path = pathlib.Path(directory) / name
                relative = path.relative_to(root).as_posix()
                if release.name in protected:
                    kept += 1
                    continue
                try:
                    path = candidate(root, relative, protected)
                except (ValueError, OSError):
                    skipped.append(relative)
                    continue
                if any(path == p or path.is_relative_to(p) or p.is_relative_to(path) for p in active):
                    skipped.append(relative)
                    continue
                stamp = identity(path)
                # copy2 preserves source mtime; ctime keeps a newly copied backup within retention.
                age_anchor_ns = max(stamp['mtime_ns'], stamp['ctime_ns'])
                if age_anchor_ns >= cutoff * 1_000_000_000:
                    kept += 1
                    continue
                files.append({'path': relative, 'identity': stamp, 'age_anchor_ns': age_anchor_ns})
    return {'version': 1, 'root': str(root), 'created_at': now, 'cutoff': cutoff, 'days': days,
            'protected_releases': sorted(protected), 'active_paths': [str(p) for p in active],
            'files': files, 'count': len(files), 'bytes': sum(f['identity']['size'] for f in files),
            'kept_files': kept, 'skipped_files': skipped}


def apply_cleanup(root, plan_path, report_path):
    root, plan_path, report_path = checked_root(root), pathlib.Path(plan_path), pathlib.Path(report_path)
    raw = plan_path.read_bytes()
    plan = json.loads(raw)
    if plan.get('version') != 1 or plan.get('root') != str(root) or plan.get('days', 0) < 7:
        raise ValueError('Cleanup plan does not match this root or retention')
    if not plan.get('protected_releases'):
        raise ValueError('Current release protection is missing')
    if time.time() - plan['created_at'] > 3600 or plan['created_at'] > time.time() + 5:
        raise ValueError('Cleanup plan must be generated within the last hour')
    if plan['cutoff'] > plan['created_at'] - 7 * DAY:
        raise ValueError('Cleanup plan has a shorter retention than seven days')
    paths = []
    for row in plan['files']:
        path = candidate(root, row['path'], plan['protected_releases'])
        if path in paths:
            raise ValueError('Duplicate cleanup candidate')
        if path.resolve() in [plan_path.resolve(), report_path.resolve()]:
            raise ValueError('Plan or report must not be a deletion candidate')
        active = [pathlib.Path(p).resolve() for p in plan.get('active_paths', [])]
        if any(path == p or path.is_relative_to(p) or p.is_relative_to(path) for p in active):
            raise ValueError('Backup is referenced by an active path')
        stamp = identity(path)
        if stamp != row['identity'] or max(stamp['mtime_ns'], stamp['ctime_ns']) >= plan['cutoff'] * 1_000_000_000:
            raise ValueError('Backup changed or became too recent: ' + row['path'])
        paths.append(path)
    report = {'plan_sha256': hashlib.sha256(raw).hexdigest(), 'started_at': time.time(),
              'state': 'running', 'deleted': [], 'deleted_bytes': 0}
    atomic_json(report_path, report)
    try:
        for row, path in zip(plan['files'], paths):
            path = candidate(root, row['path'], plan['protected_releases'])
            if identity(path) != row['identity']:
                raise ValueError('Backup changed before deletion: ' + row['path'])
            path.unlink()
            report['deleted'].append(row['path'])
            report['deleted_bytes'] += row['identity']['size']
            atomic_json(report_path, report)
        report.update(state='completed', finished_at=time.time())
    except Exception as error:
        report.update(state='partial', error_type=type(error).__name__, finished_at=time.time())
        raise
    finally:
        atomic_json(report_path, report)
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='action', required=True)
    preview = commands.add_parser('plan')
    preview.add_argument('--root', type=pathlib.Path, required=True)
    preview.add_argument('--protect-release', action='append', required=True)
    preview.add_argument('--active-paths-json', type=pathlib.Path)
    preview.add_argument('--out', type=pathlib.Path, required=True)
    apply = commands.add_parser('apply')
    apply.add_argument('--root', type=pathlib.Path, required=True)
    apply.add_argument('--plan', type=pathlib.Path, required=True)
    apply.add_argument('--report', type=pathlib.Path, required=True)
    args = parser.parse_args()
    if args.action == 'plan':
        active = json.loads(args.active_paths_json.read_text()) if args.active_paths_json else []
        value = plan_cleanup(args.root, args.protect_release, active_paths=active)
        atomic_json(args.out, value)
        print(json.dumps({k:v for k,v in value.items() if k != 'files'}))
    else:
        value = apply_cleanup(args.root, args.plan, args.report)
        print(json.dumps({'state':value['state'],'deleted_files':len(value['deleted']),
                          'deleted_bytes':value['deleted_bytes']}))


if __name__ == '__main__':
    main()
