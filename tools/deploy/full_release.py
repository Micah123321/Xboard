#!/usr/bin/env python3
"""Reviewed local-host release driver; Python >=3.10, Linux, Docker Compose v2.

Default inspect validates local inputs only: no Docker, application, or writes.
Explicit prepare/backup mutate staging/images or create backups; deploy/rollback
also require --confirm RELEASE_ID. No SSH, download, dependency install or DB restore.
Manifest paths are absolute host paths; files are an exact prebuilt bundle inventory.
Validation and independent source review bind revision, full inventories, and reports.
Review that evidence independently: local review receipts are not test runners.
Run with a trusted, private manifest/bundle/state and exclusive operational window.
SIGKILL/power loss leaves a journal: run explicit rollback, never blind redeploy.
"""
import argparse
import contextlib
import copy
import gzip
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import signal
import stat
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
import urllib.parse

SERVICES = ('web', 'horizon', 'scheduler', 'ws-server', 'admin', 'user')
PHP_SERVICES = SERVICES[:4]
MIGRATIONS = (
    '2026_11_14_000001_add_traffic_limit_accounting_mode.php',
    '2026_11_30_000001_add_traffic_report_totals.php',
)
MIGRATION_HASHES = {
    MIGRATIONS[0]: 'bfba33a170e862e18920bfae7f626300af3fa7c434102349b97f51dca52eb69f',
    MIGRATIONS[1]: '282910c6ece3de1c865d49214160ed6541c1e69a3e854f89c68af895701ddb0b',
}
ROOTS = ('app', 'config', 'routes', 'database', 'resources')
HEX = re.compile(r'[0-9a-f]{64}')
IMAGE = re.compile(r'sha256:[0-9a-f]{64}')


class ReleaseError(Exception):
    pass


def need(value, message):
    if not value:
        raise ReleaseError(message)


def canonical(value):
    return json.dumps(value, sort_keys=True, separators=(',', ':')).encode()


def digest(value):
    return hashlib.sha256(value).hexdigest()


def checked(path, exists=True):
    path = Path(path)
    need(path.is_absolute() and '..' not in path.parts, 'Expected absolute normalized path')
    for part in (path, *path.parents):
        need(not part.is_symlink(), 'Symlink in path')
    if exists:
        need(path.exists(), 'Required path missing')
    if path.exists() and not path.is_dir():
        info = path.stat()
        need(stat.S_ISREG(info.st_mode) and info.st_nlink == 1, 'Special file or hardlink in path')
    return path


def relative(name):
    need(isinstance(name, str) and re.fullmatch(r'[A-Za-z0-9_.@+/-]+', name), 'Invalid relative path')
    parts = PurePosixPath(name).parts
    need(parts and not name.startswith('/') and all(x not in ('.', '..') for x in parts)
         and str(PurePosixPath(name)) == name, 'Path traversal or noncanonical path')
    for part in parts:
        low = part.lower()
        need(not (low.startswith('.env') or low in ('.git', '.ssh', '.aws', 'auth.json',
                  '.npmrc', '.netrc', 'id_rsa', 'id_ed25519') or
                  low.endswith(('.pem', '.key', '.p12', '.pfx', '.sqlite', '.sqlite3', '.sql'))),
             'Forbidden secret or data file in payload')
    return name


def sha(path):
    path = checked(path)
    need(path.is_file() and path.stat().st_nlink == 1, 'Expected regular unlinked file')
    h = hashlib.sha256()
    before = path.stat()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            h.update(block)
    after = path.stat()
    need((before.st_size, before.st_mtime_ns, before.st_ino) ==
         (after.st_size, after.st_mtime_ns, after.st_ino), 'File changed while hashing')
    return h.hexdigest()


def load(path):
    return json.loads(checked(path).read_text(encoding='utf-8'))


def atomic(path, data, mode=0o600):
    path = checked(path, False)
    checked(path.parent)
    fd, temp = tempfile.mkstemp(prefix='.full-release-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temp, mode)
        os.replace(temp, path)
        if os.name == 'posix':
            directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
    finally:
        if os.path.exists(temp):
            os.unlink(temp)


def tree(root):
    checked(root)
    found = {}
    for directory, dirs, files in os.walk(root, followlinks=False):
        for name in dirs + files:
            p = checked(Path(directory) / name)
            rel = relative(p.relative_to(root).as_posix())
            need(p.is_dir() or p.is_file(), 'Special file in tree')
            if p.is_file():
                found[rel] = {'sha256': sha(p), 'size': p.stat().st_size}
    return found


def gzip_valid(path):
    total = 0
    with gzip.open(checked(path), 'rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            total += len(block)
    need(total > 0, 'Empty gzip backup')


class Release:
    def __init__(self, manifest):
        self.m = load(manifest)
        m = self.m
        need(m.get('schema') == 1 and m.get('ready') is True, 'Manifest is incomplete; populate and review it first')
        need(re.fullmatch(r'[a-z0-9][a-z0-9-]{0,63}', m['release_id']), 'Invalid release ID')
        need(re.fullmatch(r'[a-z0-9][a-z0-9_-]{0,63}', m['project']), 'Invalid Compose project')
        self.identity = digest(canonical(m))
        self.root = checked(m['project_dir'])
        self.bundle = checked(m['bundle_dir'])
        self.state = checked(m['state_dir'], False)
        self.public = checked(m['public_dir'])
        need(self.public.as_posix() == '/root/nginxhome/vue-xboard-theme-micah', 'Unexpected public directory')
        need(self.root.is_dir() and self.bundle.is_dir() and self.public.is_dir(), 'Missing input directory')
        for a, b in ((self.state, self.bundle), (self.state, self.public), (self.bundle, self.public)):
            need(a != b and a not in b.parents and b not in a.parents, 'Overlapping release directories')
        need(self.state != self.root and self.state not in self.root.parents, 'State must not contain project')
        self.base = checked(self.root / relative(m['compose_base']))
        self.override = checked(self.root / relative(m['compose_override']))
        need(self.base != self.override, 'Compose paths must differ')
        for key in ('compose_base_sha256', 'compose_override_sha256'):
            need(HEX.fullmatch(m[key]), 'Missing expected Compose checksum')
        need(set(m['services']) == set(SERVICES), 'Exactly six service baselines required')
        for s, spec in m['services'].items():
            need(IMAGE.fullmatch(spec['expected_image_id']), 'Missing service image ID: ' + s)
            target = spec['target']
            need(re.fullmatch(r'/[A-Za-z0-9_/-]+', target) and '..' not in PurePosixPath(target).parts
                 and target != '/' and str(PurePosixPath(target)) == target, 'Invalid image destination')
        need(len({m['services'][s]['target'] for s in PHP_SERVICES}) == 1, 'PHP application paths differ')
        for s in PHP_SERVICES:
            target = m['services'][s]['admin_target']
            need(re.fullmatch(r'/[A-Za-z0-9_/-]+', target) and str(PurePosixPath(target)) == target
                 and target.startswith(m['services'][s]['target'] + '/public/'),
                 'Explicit PHP admin static destination required')
        need(m['migrations'] == list(MIGRATIONS), 'Only the two reviewed migrations are permitted')
        need(m.get('complete_source_roots') == list(ROOTS), 'Complete application source required')
        self.files = m['files']
        need(set(self.files) == {'src', 'admin', 'user'}, 'Missing payload groups')
        for group, entries in self.files.items():
            need(isinstance(entries, list) and entries, 'Empty file inventory')
            names = set()
            for f in entries:
                name = relative(f['path'])
                need(name not in names and HEX.fullmatch(f['sha256']) and isinstance(f['size'], int)
                     and f['size'] >= 0 and f.get('mode', 0o644) in (0o644, 0o755), 'Invalid file entry')
                names.add(name)
            if group != 'src':
                need('index.html' in names, 'Static index missing')
            else:
                need(all(any(n.startswith(r + '/') for n in names) for r in ROOTS), 'Incomplete source roots')
                need({'composer.json', 'composer.lock', 'artisan', 'bootstrap/app.php'} <= names,
                     'Application bootstrap or dependency manifest missing')
                need(all(n.split('/')[0] in (*ROOTS, 'bootstrap', 'composer.json', 'composer.lock', 'artisan')
                         for n in names), 'Unexpected source root')
                need(not any(n.startswith('bootstrap/cache/') for n in names), 'Do not package generated bootstrap cache')
                for name, expected_hash in MIGRATION_HASHES.items():
                    need(any(f['path'] == 'database/migrations/' + name and f['sha256'] == expected_hash
                             for f in entries), 'Migration bytes differ from reviewed reconciliation logic')
        need(set(m['health']) == {'web', 'admin', 'user'}, 'Three local HTTP checks required')
        for s, h in m['health'].items():
            u = urllib.parse.urlsplit(h['url'])
            need(u.scheme == 'http' and u.hostname == '127.0.0.1' and not u.username and not u.password
                 and not u.query and not u.fragment and u.port == {'web': 7001, 'admin': 7002, 'user': 7003}[s],
                 'Health endpoint must be local and use the expected port')
            if s == 'web':
                need(u.path == '/api/v1/guest/comm/config', 'Guest config health path required')
            else:
                expected = next(f['sha256'] for f in self.files[s] if f['path'] == 'index.html')
                need(h.get('sha256') == expected, 'HTTP check must verify packaged static index')
        need(isinstance(m['command_timeout_seconds'], int) and 30 <= m['command_timeout_seconds'] <= 900,
             'Command timeout must be 30..900 seconds')
        need(isinstance(m['backup_max_age_seconds'], int) and 60 <= m['backup_max_age_seconds'] <= 86400,
             'Explicit backup freshness window required')
        need(m['dump_extra_options'] in ([], ['--ssl'], ['--ssl', '--skip-ssl-verify-server-cert']),
             'Review dump transport options explicitly')
        need(re.fullmatch(r'[0-9a-f]{40}|[0-9a-f]{64}', m.get('source_revision', '')),
             'Exact source revision required')
        policy = m.get('static_policy', {})
        need(policy.get('fixed_file_strategy') == 'require-unchanged',
             'Only unchanged fixed filenames are supported; version changed assets first')
        immutable = policy.get('content_addressed_paths', [])
        need(isinstance(immutable, list) and len(immutable) == len(set(immutable))
             and set(immutable) <= {f['path'] for f in self.files['user']}
             and 'index.html' not in immutable, 'Invalid reviewed content-addressed inventory')
        for name in immutable:
            relative(name)
        self.timeout = m['command_timeout_seconds']

    def save(self, name, value):
        atomic(self.state / name, canonical({**value, 'receipt_version': 2, 'manifest_sha256': self.identity}) + b'\n')

    def receipt(self, name):
        value = load(self.state / name)
        need(value.get('manifest_sha256') == self.identity, 'Receipt belongs to another manifest')
        need(value.get('receipt_version') == 2, 'Historical receipt lacks required bindings; use a new release ID')
        return value

    def save_best_effort(self, name, value):
        try:
            self.save(name, value)
            return True
        except BaseException:
            with contextlib.suppress(Exception):
                print('Recovery journal write failed; recovery continues', file=sys.stderr)
            return False

    def validate_bundle(self):
        for group, entries in self.files.items():
            expected = {f['path']: {'sha256': f['sha256'], 'size': f['size']} for f in entries}
            need(tree(self.bundle / group) == expected, 'Bundle inventory mismatch: ' + group)
        def reviewed(spec):
            p = checked(self.bundle / relative(spec['path']))
            need(HEX.fullmatch(spec['sha256']) and sha(p) == spec['sha256'], 'Review evidence hash mismatch')
            review = load(p)
            need(review.get('source_revision') == self.m['source_revision']
                 and review.get('decision') == 'approved'
                 and isinstance(review.get('reviewed_by'), str) and review['reviewed_by'].strip()
                 and isinstance(review.get('summary'), str) and review['summary'].strip(),
                 'Independent review must identify revision, reviewer, decision and findings')
            return review

        source = reviewed(self.m['source_review'])
        need(source.get('files') == self.files['src']
             and source.get('complete_source_roots') == list(ROOTS)
             and source.get('inventory_sha256') == digest(canonical(self.files['src'])),
             'Independent source review must cover the complete revision inventory')
        evidence = self.m['validation']
        reports = evidence.get('reports')
        need(isinstance(reports, list) and reports, 'Concrete test report references required')
        names = {self.m['source_review']['path'], evidence['path']}
        need(len(names) == 2, 'Source and test reviews must be separate artifacts')
        for report in reports:
            name = relative(report['path'])
            need(name not in names and HEX.fullmatch(report['sha256']), 'Invalid or duplicate test report')
            names.add(name)
            path = checked(self.bundle / name)
            need(path.stat().st_size > 0 and sha(path) == report['sha256'], 'Test report bytes differ from review')
        review = reviewed(evidence)
        need(review.get('reports') == reports
             and review.get('inventory_sha256') == digest(canonical(self.files))
             and review.get('artifact_sha256') == {g: digest(canonical(v)) for g, v in self.files.items()},
             'Test review must bind concrete reports and every exact artifact inventory')

    def run(self, argv, timeout=None, input_data=None):
        # Never expose command output: Compose/config/PHP errors can contain credentials.
        seconds = timeout or self.timeout
        env = dict(os.environ)
        env.update(DOCKER_BUILDKIT='0', COMPOSE_ANSI='never', COMPOSE_PROGRESS='quiet')
        need(not env.get('DOCKER_HOST') and not env.get('DOCKER_CONTEXT'), 'Remote Docker environment is unsupported')
        try:
            p = subprocess.run(argv, cwd=self.root, env=env, input=input_data,
                               stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=seconds, check=False)
        except subprocess.TimeoutExpired:
            raise ReleaseError('Bounded command timed out; review local daemon state') from None
        need(p.returncode == 0, 'Command failed (output withheld), executable=' + Path(argv[0]).name)
        return p.stdout

    def compose(self, *args, overlay=None, timeout=None):
        argv = ['docker', '--host', 'unix:///var/run/docker.sock', 'compose', '--project-directory', str(self.root),
                '-p', self.m['project'], '-f', str(self.base), '-f', str(self.override)]
        if overlay:
            argv += ['-f', str(overlay)]
        return self.run(argv + list(args), timeout=timeout)

    def docker(self, *args, **kw):
        return self.run(['docker', '--host', 'unix:///var/run/docker.sock', *args], **kw)

    def snapshot(self, allow_missing=False):
        result = {}
        for s in (*SERVICES, 'redis'):
            ids = self.compose('ps', '-a', '-q', s).decode().split()
            if allow_missing and not ids and s != 'redis':
                continue
            need(len(ids) == 1, 'Expected exactly one container: ' + s)
            # Raw environment values exist in memory only, never in receipts or diagnostics.
            item = json.loads(self.docker('inspect', ids[0]))[0]
            result[s] = {'id': item['Id'], 'image': item['Image'], 'running': item['State']['Running'],
                         'restarts': item['RestartCount'], 'runtime': self.runtime(item['Config'], item['Mounts']),
                         'mounts_sha256': digest(canonical(sorted(item['Mounts'], key=lambda x: x['Destination'])))}
        return result

    @staticmethod
    def runtime(config, mounts):
        environment = dict(x.split('=', 1) for x in config.get('Env') or [])
        normalized = []
        for mount in mounts:
            kind = mount['Type']
            need(kind in ('bind', 'volume', 'tmpfs'), 'Unsupported runtime mount')
            normalized.append({'type': kind, 'source': mount.get('Name', '') if kind == 'volume'
                               else mount.get('Source', '') if kind == 'bind' else '',
                               'target': mount['Destination'], 'read_only': not mount['RW'],
                               'propagation': mount.get('Propagation', '') if kind == 'bind' else ''})
        return {'environment_sha256': digest(canonical(environment)),
                'mounts': sorted(normalized, key=lambda x: x['target']),
                **{k: config.get(k) or ([] if k in ('Entrypoint', 'Cmd') else '')
                   for k in ('Entrypoint', 'Cmd', 'User', 'WorkingDir')}}

    def intended_runtime(self, config, service, image):
        spec = config['services'][service]
        desired = copy.deepcopy(image['Config'])
        environment = dict(x.split('=', 1) for x in desired.get('Env') or [])
        supplied = spec.get('environment') or {}
        need(isinstance(supplied, dict) and all(v is not None for v in supplied.values()),
             'Unresolved service environment: ' + service)
        environment.update({k: str(v) for k, v in supplied.items()})
        desired['Env'] = [k + '=' + v for k, v in environment.items()]
        for key, field in (('entrypoint', 'Entrypoint'), ('command', 'Cmd'),
                           ('user', 'User'), ('working_dir', 'WorkingDir')):
            if key in spec and spec[key] is not None:
                value = spec[key]
                need(isinstance(value, list if key in ('entrypoint', 'command') else str),
                     'Unresolved runtime setting: ' + service)
                desired[field] = value
        if spec.get('entrypoint') is not None and spec.get('command') is None:
            desired['Cmd'] = []
        mounts = []
        for volume in spec.get('volumes', []):
            kind = volume['type']
            source = volume.get('source', '')
            need(kind in ('bind', 'volume', 'tmpfs'), 'Unsupported Compose mount')
            if kind == 'volume':
                need(source and not volume.get('volume', {}).get('subpath'), 'Anonymous/subpath volume needs separate review')
                source = config['volumes'][source]['name']
            mounts.append({'Type': kind, 'Name': source if kind == 'volume' else '',
                           'Source': source, 'Destination': volume['target'],
                           'RW': not volume.get('read_only', False),
                           'Propagation': volume.get('bind', {}).get('propagation', 'rprivate') if kind == 'bind' else ''})
        for target in desired.get('Volumes') or {}:
            need(any(v['Destination'] == target for v in mounts), 'Unreviewed image anonymous volume: ' + service)
        return self.runtime(desired, mounts)

    def runtime_unchanged(self, prepared, allow_missing=False):
        need(digest(canonical(self.without_images(self.config()))) == prepared['non_image_config_sha256'],
             'Effective Compose runtime configuration drift')
        live = self.snapshot(allow_missing=allow_missing)
        for s, item in live.items():
            expected = prepared['baseline'][s]
            need(item['runtime'] == expected['runtime'] and item['mounts_sha256'] == expected['mounts_sha256'],
                 'Container runtime or mount drift: ' + s)
            if s == 'redis':
                need(item == expected, 'Redis changed')
            else:
                need(item['image'] in (expected['image'], prepared['images'][s]), 'Unrelated container image: ' + s)
        return live

    def config(self, overlay=None):
        return json.loads(self.compose('config', '--format', 'json', overlay=overlay))

    @staticmethod
    def without_images(config):
        result = copy.deepcopy(config)
        for s in SERVICES:
            result['services'][s].pop('image', None)
        return result

    def base_unchanged(self):
        need(sha(self.base) == self.m['compose_base_sha256'], 'Compose base drift')

    def original_unchanged(self):
        self.base_unchanged()
        need(sha(self.override) == self.m['compose_override_sha256'], 'Compose override drift')

    def baseline(self, saved=None):
        self.original_unchanged()
        live = self.snapshot()
        need(all(v['running'] for v in live.values()), 'Baseline service is stopped')
        config = self.config()
        for s, item in live.items():
            image_ref = config['services'][s].get('image')
            need(image_ref, 'Explicit effective Compose image required: ' + s)
            image = json.loads(self.docker('image', 'inspect', image_ref))[0]
            need(image['Id'] == item['image'], 'Compose image change was not applied: ' + s)
            need(item['runtime'] == self.intended_runtime(config, s, image),
                 'Compose changes were not applied to the live service: ' + s)
        for s in SERVICES:
            need(live[s]['image'] == self.m['services'][s]['expected_image_id'], 'Baseline image drift: ' + s)
        if saved:
            need(live == saved['baseline'], 'Container baseline changed; prepare a new release')
            need(digest(canonical(self.config())) == saved['config_sha256'], 'Resolved Compose config drift')
        return live

    def image_overlay(self, images, name):
        p = self.state / name
        atomic(p, canonical({'services': {s: {'image': images[s]} for s in SERVICES}}))
        return p

    def verify_overlay(self, overlay, old):
        new = self.config(overlay)
        need(self.without_images(new) == self.without_images(old), 'Compose changes beyond images')
        return new

    def prepare(self):
        self.validate_bundle()
        need(not (self.state / 'deploy.json').exists(), 'prepare receipt is historical after cutover; use a new release ID')
        self.static_plan(tree(self.public))
        if (self.state / 'prepared.json').exists():
            self.baseline(self.prepared())
            return {'receipt': 'reused', 'validity': 'current-baseline'}
        live = self.baseline()
        config = self.config()
        for s in SERVICES:
            target = PurePosixPath(self.m['services'][s]['target'])
            protected = [target / r for r in ROOTS] + [target / n for n in
                         ('bootstrap', 'vendor', 'artisan', 'composer.json', 'composer.lock')] if s in PHP_SERVICES else [target]
            if s in PHP_SERVICES:
                protected.append(PurePosixPath(self.m['services'][s]['admin_target']))
            for volume in config['services'][s].get('volumes', []):
                mount = PurePosixPath(volume['target'])
                need(not any(mount == p or mount in p.parents or p in mount.parents for p in protected),
                     'Mount hides candidate files: ' + s)
        if not (self.state / 'baseline.json').exists():
            atomic(self.state / 'original.override', self.override.read_bytes())
            self.save('baseline.json', {'baseline': live, 'config_sha256': digest(canonical(config))})
        before = self.receipt('baseline.json')
        self.baseline(before)
        need(sha(self.state / 'original.override') == self.m['compose_override_sha256'], 'Rollback override checksum mismatch')
        images = {}
        for s in SERVICES:
            image = live[s]['image']
            metadata = json.loads(self.docker('image', 'inspect', image))[0]
            need(not metadata['Config'].get('OnBuild'), 'Unreviewed ONBUILD instructions')
            base_tag = 'xboard-release-base:' + self.m['release_id'] + '-' + s
            self.docker('tag', image, base_tag)
            need(json.loads(self.docker('image', 'inspect', base_tag))[0]['Id'] == image, 'Base tag drift')
            group = 'src' if s in PHP_SERVICES else s
            target = self.m['services'][s]['target']
            context = Path(tempfile.mkdtemp(prefix='build-' + s + '-', dir=self.state))
            (context / 'payload').mkdir()
            for f in self.files[group]:
                dest = context / 'payload' / f['path']
                dest.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(checked(self.bundle / group / f['path']), dest)
                dest.chmod(f.get('mode', 0o644))
                parent = dest.parent
                while parent != context:
                    parent.chmod(0o755)
                    parent = parent.parent
            uid = self.docker('exec', live[s]['id'], 'id', '-u').decode().strip()
            gid = self.docker('exec', live[s]['id'], 'id', '-g').decode().strip()
            need(uid.isdigit() and gid.isdigit(), 'Expected numeric current service UID/GID')
            lines = ['FROM ' + base_tag + ' AS candidate']
            if s in PHP_SERVICES:
                # Preserve the production dependency tree only when its lock and manifest match.
                dependency_sums = ''.join(f['sha256'] + '  ' + target + '/' + f['path'] + '\n'
                                          for f in self.files['src']
                                          if f['path'] in ('composer.json', 'composer.lock'))
                atomic(context / 'dependency-checksums', dependency_sums.encode(), 0o644)
                lines += ['COPY dependency-checksums /tmp/full-release-dependency-checksums',
                          'RUN sha256sum -c /tmp/full-release-dependency-checksums > /dev/null' +
                          ' && test -f ' + target + '/vendor/autoload.php']
                lines += ['RUN rm -rf ' + ' '.join(target + '/' + r for r in ROOTS) +
                          ' && rm -f ' + target + '/bootstrap/cache/*.php']
            lines += ['COPY payload/ ' + target + '/']
            sums = ''.join(f['sha256'] + '  ' + target + '/' + f['path'] + '\n' for f in self.files[group])
            if s in PHP_SERVICES:
                admin_target = self.m['services'][s]['admin_target']
                for f in self.files['admin']:
                    dest = context / 'admin-payload' / f['path']
                    dest.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(checked(self.bundle / 'admin' / f['path']), dest)
                    dest.chmod(0o644)
                    parent = dest.parent
                    while parent != context:
                        parent.chmod(0o755)
                        parent = parent.parent
                    sums += f['sha256'] + '  ' + admin_target + '/' + f['path'] + '\n'
                lines += ['COPY admin-payload/ ' + admin_target + '/']
            if s in PHP_SERVICES:
                lines += ['RUN cd ' + target +
                          ' && composer --no-plugins dump-autoload --no-dev --optimize --no-interaction --no-scripts']
            lines += ['COPY checksums /tmp/full-release-checksums',
                      'RUN sha256sum -c /tmp/full-release-checksums > /dev/null']
            # A separate stage checks readability as the running service UID without changing image defaults.
            lines += ['FROM candidate AS service_read_check', 'USER ' + uid + ':' + gid,
                      'RUN sha256sum -c /tmp/full-release-checksums > /dev/null',
                      'FROM candidate',
                      'COPY --from=service_read_check /tmp/full-release-checksums /tmp/full-release-checksums']
            atomic(context / 'checksums', sums.encode(), 0o644)
            atomic(context / 'Dockerfile', ('\n'.join(lines) + '\n').encode())
            tag = 'xboard-full-release:' + self.m['release_id'] + '-' + s
            self.docker('build', '--pull=false', '--network=none', '--no-cache', '-t', tag, str(context))
            built = json.loads(self.docker('image', 'inspect', tag))[0]
            runtime_keys = ('Entrypoint', 'Cmd', 'Env', 'User', 'WorkingDir', 'Volumes',
                            'ExposedPorts', 'Healthcheck', 'StopSignal', 'Shell', 'Labels', 'OnBuild')
            need(all(built['Config'].get(k) == metadata['Config'].get(k) for k in runtime_keys),
                 'Runtime configuration changed while building')
            need(built['RootFS']['Layers'][:len(metadata['RootFS']['Layers'])] == metadata['RootFS']['Layers'],
                 'Candidate does not inherit its own baseline')
            images[s] = built['Id']
        self.validate_bundle()
        self.baseline(before)
        overlay = self.image_overlay(images, 'candidate.images.json')
        self.verify_overlay(overlay, config)
        self.image_overlay({s: live[s]['image'] for s in SERVICES}, 'rollback.images.json')
        self.save('prepared.json', {'images': images, 'overlay_sha256': sha(overlay),
                                  'baseline': before['baseline'], 'config_sha256': before['config_sha256'],
                                  'non_image_config_sha256': digest(canonical(self.without_images(config))),
                                  'source_revision': self.m['source_revision'],
                                  'source_review_sha256': self.m['source_review']['sha256']})
        return {'receipt': 'created', 'validity': 'current-baseline'}

    def prepared(self, require_candidates=True):
        p = self.receipt('prepared.json')
        need(p.get('source_revision') == self.m['source_revision']
             and p.get('source_review_sha256') == self.m['source_review']['sha256'], 'Prepared source review drift')
        need(sha(self.state / 'candidate.images.json') == p['overlay_sha256'], 'Candidate overlay drift')
        need(sha(self.state / 'original.override') == self.m['compose_override_sha256'], 'Original override drift')
        expected = {'services': {s: {'image': p['baseline'][s]['image']} for s in SERVICES}}
        need(load(self.state / 'rollback.images.json') == expected, 'Rollback image map drift')
        for s in SERVICES:
            need(IMAGE.fullmatch(p['images'][s]), 'Invalid candidate image ID')
            if require_candidates:
                need(json.loads(self.docker('image', 'inspect', p['images'][s]))[0]['Id'] == p['images'][s],
                     'Candidate image missing')
        return p

    def php(self, code, candidate=False, container=None):
        root = self.m['services']['web']['target']
        boot = 'require ' + json.dumps(root + '/vendor/autoload.php') + ';$app=require ' + json.dumps(root + '/bootstrap/app.php') + ';$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
        wrapped = 'ini_set("display_errors","0");try{' + boot + code + '}catch(\\Throwable $e){exit(71);}'
        args = ['--signal=TERM', '--kill-after=10', str(max(10, self.timeout - 20)), 'php', '-r', wrapped]
        if candidate:
            token = os.urandom(16).hex()
            name = self.m['project'] + '-release-' + token
            label = 'xboard.full-release.operation=' + token
            need(not self.docker('ps', '-aq', '--filter', 'name=^/' + name + '$').strip(),
                 'One-off name already exists; existing container left intact')
            cid = None
            try:
                cid = self.compose('run', '-d', '--no-deps', '--pull', 'never', '-T', '--name', name,
                                   '--label', label, '--entrypoint', 'timeout', 'web', *args,
                                   overlay=self.state / 'candidate.images.json').decode().strip()
                need(re.fullmatch(r'[0-9a-f]{64}', cid), 'One-off did not return a full container ID')
                item = json.loads(self.docker('inspect', cid))[0]
                need(item['Name'] == '/' + name and item['Config']['Labels'].get(label.split('=')[0]) == token,
                     'One-off ownership mismatch')
                need(self.docker('wait', cid).strip() == b'0', 'One-off PHP operation failed (output withheld)')
                return self.docker('logs', cid)
            finally:
                # Recover a daemon-created container after CLI timeout, then remove by its verified ID only.
                ids = self.docker('ps', '-aq', '--no-trunc', '--filter', 'name=^/' + name + '$',
                                  '--filter', 'label=' + label).decode().split()
                for owned in ids:
                    item = json.loads(self.docker('inspect', owned))[0]
                    need(item['Name'] == '/' + name and item['Id'] == owned
                         and item['Config']['Labels'].get(label.split('=')[0]) == token
                         and (not cid or cid == owned), 'One-off cleanup ownership mismatch')
                    self.docker('rm', '-f', owned)
        cid = container or self.snapshot()['web']['id']
        return self.docker('exec', cid, 'timeout', *args)

    @staticmethod
    def database_identity_code():
        # Bind the configured transport and selected server/database without exposing credentials.
        return r'''$db=\Illuminate\Support\Facades\DB::connection();$c=$db->getConfig();
if($c['driver']!=='mysql'||!is_string($c['host'])||!empty($c['read'])||!empty($c['write']))throw new \RuntimeException();
$db->setReconnector(function(){throw new \RuntimeException();});
$identity=function()use($db,$c){
 $r=$db->selectOne('SELECT @@hostname AS host,@@port AS port,DATABASE() AS db,@@server_uuid AS uuid');
 if(!$r->db||!$r->uuid||$r->db!==$c['database'])throw new \RuntimeException();
 return hash('sha256',json_encode([$c['host'],(int)$c['port'],$c['unix_socket']??'',
                                 $r->host,(int)$r->port,$r->db,$r->uuid],JSON_THROW_ON_ERROR));
};$databaseIdentity=$identity();'''

    def static_plan(self, before):
        immutable = set(self.m['static_policy']['content_addressed_paths'])
        added = {}
        for f in self.files['user']:
            name = f['path']
            if name in before:
                need(name == 'index.html' or before[name]['sha256'] == f['sha256'],
                     'Changed fixed/immutable filename would mix release assets; version it first: ' + name)
            elif name not in immutable:
                added[name] = f['sha256']
        return {'added_fixed': added}

    def verify_archive(self, inventory):
        with tarfile.open(checked(self.state / 'public-before.tar.gz'), 'r:gz') as tar:
            members = tar.getmembers()
            need(len(members) == len(inventory) and {x.name for x in members} == set(inventory),
                 'Public archive inventory mismatch')
            for member in members:
                relative(member.name)
                need(member.isfile() and member.size == inventory[member.name]['size'],
                     'Archive link, special file or size mismatch')
                h = hashlib.sha256()
                with tar.extractfile(member) as stream:
                    for block in iter(lambda: stream.read(1024 * 1024), b''):
                        h.update(block)
                need(h.hexdigest() == inventory[member.name]['sha256'], 'Archive member hash mismatch')

    def backup(self):
        self.validate_bundle()
        p = self.prepared()
        need(not (self.state / 'deploy.json').exists(), 'backup receipt is historical after cutover; use a new release ID')
        self.baseline(p)
        if (self.state / 'backup.json').exists():
            b = self.verify_backup(fresh=True)
            identity = self.php(self.database_identity_code() + 'echo $databaseIdentity;').decode().strip()
            need(identity == b['database_identity_sha256'], 'Historical backup database identity changed')
            return {'receipt': 'reused', 'validity': 'fresh-current-baseline'}
        public_before = tree(self.public)
        need('index.html' in public_before, 'Public index missing')
        plan = self.static_plan(public_before)
        remote_dir = '/tmp/full-release-' + self.m['release_id'] + '-' + os.urandom(8).hex()
        remote = remote_dir + '/database.sql.gz'
        opts = ''.join('->addExtraOption(' + json.dumps(x) + ')' for x in self.m['dump_extra_options'])
        code = self.database_identity_code() + r'''
foreach($db->select("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'") as $t){if(strtoupper($t->ENGINE)!=='INNODB')throw new \RuntimeException();}
$d=\Spatie\DbDumper\Databases\MySql::create()->setHost($c['host'])->setPort((int)$c['port'])
->setDbName($c['database'])->setUserName($c['username'])->setPassword($c['password'])'''
        code += opts + r'''->useSingleTransaction()->skipLockTables()->useQuick()->setTimeout(''' + str(self.timeout - 30) + r''');
if(!empty($c['unix_socket']))$d->setSocket($c['unix_socket']);
$d->useCompressor(new \Spatie\DbDumper\Compressors\GzipCompressor())->dumpToFile(''' + json.dumps(remote) + r''');
if(!hash_equals($databaseIdentity,$identity()))throw new \RuntimeException();echo $databaseIdentity;'''
        db = self.state / 'database-before.sql.gz'
        cid = p['baseline']['web']['id']
        # mkdir must succeed before this operation owns the temporary directory.
        self.docker('exec', cid, 'mkdir', '-m', '0700', remote_dir)
        try:
            identity = self.php(code, container=cid).decode().strip()
            need(HEX.fullmatch(identity), 'Backup did not return a database identity hash')
            self.docker('cp', cid + ':' + remote, str(checked(db, False)))
            db.chmod(0o600)
            gzip_valid(db)
        finally:
            # Only this generated temporary directory is removed, including failed dump/copy paths.
            self.docker('exec', cid, 'rm', '-rf', '--', remote_dir)
        archive = self.state / 'public-before.tar.gz'
        with tarfile.open(checked(archive, False), 'w:gz') as tar:
            for name in sorted(public_before):
                tar.add(checked(self.public / name), arcname=name, recursive=False)
        archive.chmod(0o600)
        gzip_valid(archive)
        self.verify_archive(public_before)
        need(tree(self.public) == public_before, 'Public files changed during backup')
        self.baseline(p)
        self.save('backup.json', {'created_at': time.time(), 'database_identity_sha256': identity,
                                 'files': {x.name: {'sha256': sha(x), 'size': x.stat().st_size}
                                           for x in (db, archive)},
                                 'public_files': public_before, 'static_plan': plan})
        return {'receipt': 'created', 'validity': 'fresh-current-baseline'}

    def verify_backup(self, fresh=False, database=True):
        b = self.receipt('backup.json')
        need(HEX.fullmatch(b.get('database_identity_sha256', '')), 'Backup lacks database identity binding')
        names = ('database-before.sql.gz', 'public-before.tar.gz') if database else ('public-before.tar.gz',)
        for name in names:
            f = checked(self.state / name)
            need(f.stat().st_size == b['files'][name]['size'] and sha(f) == b['files'][name]['sha256'], 'Backup hash mismatch')
            gzip_valid(f)
        self.verify_archive(b['public_files'])
        need(self.static_plan(b['public_files']) == b['static_plan'], 'Backup static plan drift')
        if fresh:
            need(0 <= time.time() - b['created_at'] <= self.m['backup_max_age_seconds'], 'Backup expired; use a new release ID')
            need(tree(self.public) == b['public_files'], 'Public tree changed after backup')
        return b

    def migrate(self):
        backup = self.receipt('backup.json')
        identity = backup.get('database_identity_sha256', '')
        need(HEX.fullmatch(identity), 'Migration requires a bound database backup')
        root = self.m['services']['web']['target']
        expected = {name[:-4]: {'path': root + '/database/migrations/' + name, 'sha256': value}
                    for name, value in MIGRATION_HASHES.items()}
        code = self.database_identity_code()
        code += '$expected=json_decode(' + json.dumps(json.dumps(expected)) + ',true);'
        code += '$expectedIdentity=' + json.dumps(identity) + ';' + r'''
$assertIdentity=function()use($identity,$expectedIdentity){
 if(!hash_equals($expectedIdentity,$identity()))throw new \RuntimeException();
};$assertIdentity();
$m=app('migrator');$m->setConnection($db->getName());$repo=$m->getRepository();
if(!$repo->repositoryExists())throw new \RuntimeException();
$paths=array_unique(array_merge([database_path('migrations')],$m->paths()));$discovered=[];
foreach($paths as $path){
 $candidates=is_dir($path)?glob(rtrim($path,'/').'/*.php'):[$path];
 foreach($candidates as $file){
  $name=basename($file,'.php');
  if(isset($discovered[$name])||!is_file($file)||is_link($file))throw new \RuntimeException();
  $discovered[$name]=$file;
 }
}
$files=$m->getMigrationFiles($paths);
foreach($expected as $name=>$spec){
 if(!isset($discovered[$name],$files[$name])||$discovered[$name]!==$spec['path']
    ||$files[$name]!==$spec['path']||realpath($files[$name])!==$spec['path']
    ||hash_file('sha256',$files[$name])!==$spec['sha256'])throw new \RuntimeException();
}
$lock=$db->selectOne("SELECT GET_LOCK('xboard-full-release-migrations',0) AS acquired");
if((int)$lock->acquired!==1)throw new \RuntimeException();
try{
 $ran=$repo->getRan();$allowed=array_keys($expected);
 if(array_diff(array_keys($files),$ran,$allowed))throw new \RuntimeException();
 $schema=$db->getSchemaBuilder();
 $columns=[['v2_server','traffic_limit_accounting_mode','mode'],
           ['v2_traffic_report','raw_upload','raw'],['v2_traffic_report','raw_download','raw']];
 $validate=function($table,$column,$kind,$required=false)use($db){
  $r=$db->selectOne('SELECT DATA_TYPE AS data_type,COLUMN_TYPE AS column_type,IS_NULLABLE AS nullable,
   COLUMN_DEFAULT AS default_value,CHARACTER_MAXIMUM_LENGTH AS maximum_length,EXTRA AS extra
   FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
   [$db->getTablePrefix().$table,$column]);
  if(!$r){if($required)throw new \RuntimeException();return false;}
  $valid=$kind==='raw'
   ?(strtolower($r->data_type)==='bigint'&&preg_match('/^bigint(?:\(\d+\))? unsigned$/i',$r->column_type)
     &&$r->nullable==='YES'&&$r->default_value===null)
   :(strtolower($r->data_type)==='varchar'&&(int)$r->maximum_length===24
     &&strtolower($r->column_type)==='varchar(24)'&&$r->nullable==='NO'&&$r->default_value==='proxy');
  if(!$valid||$r->extra!=='')throw new \RuntimeException();return true;
 };
 // Validate every existing or already-recorded column before the first DDL or repository log.
 foreach($columns as [$table,$column,$kind]){
  $owner=$kind==='mode'?$allowed[0]:$allowed[1];
  $validate($table,$column,$kind,in_array($owner,$ran,true));
 }
 foreach($expected as $name=>$spec){
  $checks=$name==='2026_11_14_000001_add_traffic_limit_accounting_mode'?[$columns[0]]:array_slice($columns,1);
  if(in_array($name,$ran,true)){
   foreach($checks as [$table,$column,$kind])$validate($table,$column,$kind,true);
   continue;
  }
  if(hash_file('sha256',$spec['path'])!==$spec['sha256'])throw new \RuntimeException();
  $migration=require $spec['path'];
  if($migration->getConnection()!==null&&$migration->getConnection()!==$db->getName())throw new \RuntimeException();
  if(count($checks)===1){
   $assertIdentity();$migration->up();
  }else{
   foreach($checks as [$table,$column,$kind]){
    if(!$validate($table,$column,$kind)){
     $assertIdentity();
     $schema->table($table,function($t)use($column){$t->unsignedBigInteger($column)->nullable();});
    }
   }
  }
  foreach($checks as [$table,$column,$kind])$validate($table,$column,$kind,true);
  $assertIdentity();$repo->log($name,$repo->getNextBatchNumber());
 }
 if(array_diff(array_keys($files),$repo->getRan()))throw new \RuntimeException();
}finally{$db->select("SELECT RELEASE_LOCK('xboard-full-release-migrations')");}
'''
        self.php(code, candidate=True)

    def publish(self, journal, backup):
        need(tree(self.public) == backup['public_files'], 'Public files changed before publishing')
        need(self.static_plan(backup['public_files']) == backup['static_plan'], 'Static plan changed')
        for f in sorted(self.files['user'], key=lambda f: f['path'] == 'index.html'):
            target = checked(self.public / f['path'], False)
            if f['path'] in backup['public_files']:
                need(sha(target) == backup['public_files'][f['path']]['sha256'], 'Static file changed during cutover')
            else:
                need(not target.exists(), 'New static path appeared during cutover')
            target.parent.mkdir(parents=True, exist_ok=True)
            parent = target.parent
            while parent != self.public:
                parent.chmod(0o755)
                parent = parent.parent
            # Persist write intent first, so interrupted additions can be removed conservatively.
            journal.setdefault('static_written', []).append(f['path'])
            self.save('deploy.json', journal)
            atomic(target, checked(self.bundle / 'user' / f['path']).read_bytes(), 0o644)
        for f in self.files['user']:
            need(sha(self.public / f['path']) == f['sha256'], 'Published file checksum mismatch')

    def health(self, images, redis, candidate=True):
        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, req, fp, code, msg, headers, newurl):
                return None
        client = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
        baseline = self.receipt('prepared.json')['baseline']
        deadline = time.monotonic() + 120
        while True:
            try:
                live = self.snapshot()
                need(live['redis'] == redis, 'Redis changed')
                for s in SERVICES:
                    expected_restarts = (baseline[s]['restarts'] if not candidate and
                                         live[s]['id'] == baseline[s]['id'] else 0)
                    need(live[s]['running'] and live[s]['image'] == images[s]
                         and live[s]['restarts'] == expected_restarts
                         and live[s]['runtime'] == baseline[s]['runtime']
                         and live[s]['mounts_sha256'] == baseline[s]['mounts_sha256'],
                         'Service image, running state or restart count mismatch')
                for s, h in self.m['health'].items():
                    with client.open(h['url'], timeout=5) as response:
                        body = response.read(8 * 1024 * 1024 + 1)
                        need(response.status == 200 and len(body) <= 8 * 1024 * 1024, 'HTTP health failed')
                        if s == 'web':
                            value = json.loads(body)
                            need(isinstance(value, dict) and isinstance(value.get('data'), dict), 'Guest config JSON invalid')
                        elif candidate:
                            need(digest(body) == h['sha256'], 'HTTP static index mismatch')
                break
            except (ReleaseError, OSError, ValueError):
                if time.monotonic() >= deadline:
                    raise ReleaseError('Health deadline exceeded') from None
                time.sleep(2)
        time.sleep(3)
        again = self.snapshot()
        need(again == live, 'Services restarted during health observation')
        if candidate:
            for s in SERVICES:
                self.docker('exec', live[s]['id'], 'sha256sum', '-c', '/tmp/full-release-checksums')

    def install_override(self, overlay):
        # Compose accepts JSON as YAML. Parse the original inside its existing PHP runtime.
        # This is used before stopping web; it preserves all original non-image values.
        original = self.state / 'original.override'
        root = self.m['services']['web']['target']
        code = 'require ' + json.dumps(root + '/vendor/autoload.php') + ';echo json_encode(\\Symfony\\Component\\Yaml\\Yaml::parse(stream_get_contents(STDIN)));'
        cid = self.snapshot()['web']['id']
        result = json.loads(self.docker('exec', '-i', cid, 'php', '-r', code, input_data=original.read_bytes()))
        need(isinstance(result, dict), 'Original override must be a mapping')
        candidate = copy.deepcopy(result)
        for s, spec in load(overlay)['services'].items():
            candidate.setdefault('services', {}).setdefault(s, {})['image'] = spec['image']
        p = self.state / 'candidate.override.json'
        atomic(p, canonical(candidate))
        # Validation uses original + image overlay; the replacement must resolve identically.
        argv = ['docker', '--host', 'unix:///var/run/docker.sock', 'compose', '--project-directory', str(self.root), '-p', self.m['project'],
                '-f', str(self.base), '-f', str(p), 'config', '--format', 'json']
        need(json.loads(self.run(argv)) == self.config(overlay), 'Replacement override changes Compose semantics')
        return p

    def restore_public(self, journal):
        b = self.verify_backup(database=False)
        with tarfile.open(self.state / 'public-before.tar.gz', 'r:gz') as tar:
            for member in sorted(tar.getmembers(), key=lambda x: x.name == 'index.html'):
                target = checked(self.public / member.name, False)
                target.parent.mkdir(parents=True, exist_ok=True)
                parent = target.parent
                while parent != self.public:
                    parent.chmod(0o755)
                    parent = parent.parent
                with tar.extractfile(member) as stream:
                    data = stream.read()
                need(digest(data) == b['public_files'][member.name]['sha256'], 'Restored static hash mismatch')
                atomic(target, data, member.mode & 0o777)
        retained = []
        for name in set(journal.get('static_written', [])) & set(b['static_plan']['added_fixed']):
            target = checked(self.public / relative(name), False)
            if target.exists():
                if sha(target) == b['static_plan']['added_fixed'][name]:
                    target.unlink()
                else:
                    retained.append(name)
        # Content-addressed additions remain available to clients with an old/new cached index.
        for name, info in b['public_files'].items():
            need(sha(self.public / name) == info['sha256'], 'Public rollback mismatch')
        journal['retained_changed_fixed'] = sorted(retained)
        journal['static_restored'] = True

    def rollback(self, journal=None, prepared=None):
        p = prepared if prepared is not None else self.prepared(require_candidates=False)
        journal = journal if journal is not None else self.receipt('deploy.json')
        need(journal['status'] in ('switching', 'failed', 'deployed', 'rolling_back', 'rolled_back'), 'No deployment to roll back')
        self.base_unchanged()
        need(sha(self.override) in (self.m['compose_override_sha256'], journal['candidate_override_sha256']),
             'Override changed outside this release')
        need(sha(self.state / 'original.override') == self.m['compose_override_sha256'], 'Original override drift')
        live = self.runtime_unchanged(p, allow_missing=True)
        journal['status'] = 'rolling_back'
        has_static_writes = bool(journal.get('static_written'))
        journal['rollback_phase'] = 'restore-static' if has_static_writes else 'restore-containers'
        self.save_best_effort('deploy.json', journal)
        if not has_static_writes:
            # No static mutation was attempted. Even corrupt backups must not delay restarting old containers.
            need(sha(self.override) == self.m['compose_override_sha256'], 'Override changed before static cutover')
            need(all(s in live and live[s]['id'] == p['baseline'][s]['id']
                     and live[s]['image'] == p['baseline'][s]['image'] for s in SERVICES),
                 'Stopped baseline containers changed')
            stopped = [live[s]['id'] for s in SERVICES if not live[s]['running']]
            if stopped:
                self.docker('start', *stopped)
        else:
            try:
                if sha(self.override) != self.m['compose_override_sha256']:
                    atomic(self.override, checked(self.state / 'original.override').read_bytes())
                self.restore_public(journal)
            finally:
                # Restore service availability even if the public archive or static restoration failed.
                journal['rollback_phase'] = 'restore-containers'
                self.save_best_effort('deploy.json', journal)
                self.runtime_unchanged(p, allow_missing=True)
                self.compose('up', '-d', '--no-deps', '--no-build', '--pull', 'never', *SERVICES,
                             overlay=self.state / 'rollback.images.json')
                journal['rollback_phase'] = 'containers-restored'
                self.save_best_effort('deploy.json', journal)
        self.health({s: p['baseline'][s]['image'] for s in SERVICES}, p['baseline']['redis'], False)
        journal.update(status='rolled_back', rollback_phase='verified', database_restored=False)
        journal_saved = self.save_best_effort('deploy.json', journal)
        return {'receipt': 'recovered', 'validity': 'runtime-verified', 'journal_saved': journal_saved,
                'retained_changed_fixed': journal.get('retained_changed_fixed', [])}

    def deploy(self):
        self.validate_bundle()
        p = self.prepared()
        prior = self.receipt('deploy.json') if (self.state / 'deploy.json').exists() else None
        if prior:
            if prior['status'] == 'deployed':
                self.base_unchanged()
                need(sha(self.override) == prior['candidate_override_sha256'], 'Deployed override drift')
                self.runtime_unchanged(p)
                self.health(p['images'], p['baseline']['redis'])
                for f in self.files['user']:
                    need(sha(self.public / f['path']) == f['sha256'], 'Deployed public drift')
                return {'receipt': 'historical', 'validity': 'deployed-runtime-verified'}
            need(False, 'Existing deployment journal: use rollback; retries require a new release ID')
        self.baseline(p)
        b = self.verify_backup(fresh=True)
        self.verify_overlay(self.state / 'candidate.images.json', self.config())
        replacement = self.install_override(self.state / 'candidate.images.json')
        journal = {'status': 'switching', 'phase': 'stopping', 'static_started': False,
                   'static_written': [], 'candidate_override_sha256': sha(replacement)}
        self.save('deploy.json', journal)

        def phase(name, **changes):
            journal.update(phase=name, **changes)
            self.save('deploy.json', journal)

        try:
            self.runtime_unchanged(p)
            self.compose('stop', '--timeout', '90', *PHP_SERVICES, timeout=420)
            stopped = self.snapshot()
            need(all(not stopped[s]['running'] for s in PHP_SERVICES), 'PHP service did not stop')
            phase('migrating')
            self.runtime_unchanged(p)
            self.migrate()
            phase('publishing', static_started=True)
            self.publish(journal, b)
            phase('switching')
            self.runtime_unchanged(p)
            atomic(self.override, checked(replacement).read_bytes())
            phase('starting')
            self.compose('up', '-d', '--no-deps', '--no-build', '--pull', 'never', *SERVICES)
            phase('health')
            self.health(p['images'], p['baseline']['redis'])
            journal.update(status='deployed', phase='verified', database_restored=False)
            self.save('deploy.json', journal)
            return {'receipt': 'created', 'validity': 'deployed-runtime-verified'}
        except BaseException:
            journal['status'] = 'failed'
            try:
                self.save_best_effort('deploy.json', journal)
            finally:
                try:
                    self.rollback(journal=journal, prepared=p)
                except BaseException:
                    raise ReleaseError('Cutover failed and automatic rollback incomplete; explicit recovery required') from None
            raise ReleaseError('Cutover failed; application/static rolled back, new DB columns retained') from None


@contextlib.contextmanager
def lock(release):
    import fcntl
    # Project-wide lock, shared across release IDs. All release operators must use it.
    path = checked(release.root / '.full-release.lock', False)
    fd = os.open(path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        need(stat.S_ISREG(os.fstat(fd).st_mode) and os.fstat(fd).st_nlink == 1, 'Invalid lock file')
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
    finally:
        os.close(fd)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('stage', nargs='?', default='inspect', choices=('inspect', 'prepare', 'backup', 'deploy', 'rollback'))
    parser.add_argument('--manifest', required=True, type=Path)
    parser.add_argument('--confirm', help='Exact release ID; required for deploy and rollback')
    args = parser.parse_args()
    release = Release(args.manifest.absolute())
    if args.stage == 'inspect':
        release.validate_bundle()
        print(json.dumps({'stage': 'inspect', 'local_inputs_valid': True, 'runtime_checked': False,
                          'release_id': release.m['release_id'], 'services': SERVICES,
                          'manifest_sha256': release.identity, 'deployed': False}))
        return
    need(os.name == 'posix' and sys.platform.startswith('linux'), 'Execution stages require the reviewed Linux host')
    if args.stage in ('deploy', 'rollback'):
        need(args.confirm == release.m['release_id'], 'Explicit --confirm RELEASE_ID required')
    os.umask(0o077)
    with lock(release):
        checked(release.state, False).mkdir(parents=True, exist_ok=True, mode=0o700)
        need(release.state.stat().st_uid == os.geteuid() and release.state.stat().st_mode & 0o077 == 0,
             'State directory must be private and owned by this operator')
        def interrupted(*_):
            raise KeyboardInterrupt()
        signal.signal(signal.SIGTERM, interrupted)
        result = getattr(release, args.stage)()
    print(json.dumps({'stage': args.stage, 'status': 'completed', 'release_id': release.m['release_id'],
                      **(result or {})}))


if __name__ == '__main__':
    try:
        main()
    except ReleaseError as error:
        print(json.dumps({'status': 'stopped', 'reason': str(error)}), file=sys.stderr)
        sys.exit(1)
    except (Exception, KeyboardInterrupt) as error:
        # Avoid exception repr/traceback: input and tool errors may include secrets.
        print(json.dumps({'status': 'stopped', 'error_type': type(error).__name__}), file=sys.stderr)
        sys.exit(1)
