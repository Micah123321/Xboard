#!/usr/bin/env node
import { spawnSync } from 'node:child_process'

// This launcher never imports project code. Python stages allowlisted files;
// the proof inside the same bwrap namespace gates all Vitest execution.
const python = String.raw`
import argparse, errno, hashlib, json, os, pathlib, re, shutil, socket, subprocess, sys, tempfile
p = argparse.ArgumentParser(description='Three focused Vitest suites in offline Debian bwrap')
p.add_argument('--source', required=True, help='Linux path to the Vue project (read only)')
p.add_argument('--node', required=True, help='Existing Linux temporary Node distribution')
p.add_argument('--prepare', action='store_true', help='Install dependencies only; no project execution')
p.add_argument('--deps', help='Directory returned by --prepare')
p.add_argument('--wall-seconds', type=int, default=180)
a = p.parse_args()
if a.wall_seconds < 1: p.error('wall-seconds must be positive')
source = pathlib.Path(a.source).resolve(strict=True)
node = pathlib.Path(a.node).resolve(strict=True)
def temporary(path):
    return str(path).startswith(('/var/tmp/', '/tmp/'))
if not temporary(node): p.error('Node must live in Linux temporary storage')
if not (node / 'bin/node').is_file(): p.error('Node executable missing')
names = ['vitest', 'vite', 'vue', '@vue/test-utils', '@vitejs/plugin-vue', 'jsdom',
         '@vueuse/core', '@element-plus/icons-vue', 'markdown-it', 'sass', 'esbuild', 'rollup']
def digest(path): return hashlib.sha256(path.read_bytes()).hexdigest()
if a.prepare:
    if a.deps: p.error('--prepare creates a fresh dependency directory; omit --deps')
    deps = pathlib.Path(tempfile.mkdtemp(prefix='performance-vitest-deps-', dir='/var/tmp'))
    versions = {}
    for name in names:
        metadata = json.loads((source / 'node_modules' / name / 'package.json').read_text())
        version = metadata['version']
        if not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?', version):
            raise RuntimeError('Invalid dependency version: ' + name)
        versions[name] = version
    (deps / 'package.json').write_text(json.dumps({'name':'isolated-vitest-runtime', 'private':True,
        'type':'module', 'dependencies':versions}, indent=2))
    (deps / 'home').mkdir()
    for name in ['user.npmrc', 'global.npmrc']: (deps / name).write_text('')
    env = {'PATH':str(node / 'bin') + ':/usr/bin:/bin', 'HOME':str(deps / 'home'),
        'npm_config_cache':str(deps / 'npm-cache'), 'npm_config_userconfig':str(deps / 'user.npmrc'),
        'npm_config_globalconfig':str(deps / 'global.npmrc'), 'npm_config_registry':'https://registry.npmjs.org/',
        'LANG':'C.UTF-8'}
    print('DEPENDENCIES ' + str(deps), flush=True)
    command = [str(node / 'bin/node'), str(node / 'lib/node_modules/npm/bin/npm-cli.js'),
        'install', '--ignore-scripts', '--no-audit', '--no-fund', '--include=optional']
    with (deps / 'install.log').open('w') as log:
        result = subprocess.run(command, cwd=deps, env=env, stdout=log, stderr=subprocess.STDOUT, timeout=600)
    print((deps / 'install.log').read_text(), flush=True)
    if result.returncode: sys.exit(result.returncode)
    record = {'dependencies':versions, 'node_sha256':digest(node / 'bin/node'),
        'lock_sha256':digest(deps / 'package-lock.json'), 'install_scripts':False}
    (deps / 'prepared.json').write_text(json.dumps(record, indent=2))
    print('PREPARED ' + json.dumps({'deps':str(deps), **record}), flush=True)
    sys.exit(0)
if not a.deps: p.error('run requires --deps from a successful --prepare')
deps = pathlib.Path(a.deps).resolve(strict=True)
if not temporary(deps) or not deps.name.startswith('performance-vitest-deps-'):
    p.error('dependencies must be an isolated temporary directory')
prepared = json.loads((deps / 'prepared.json').read_text())
assert prepared['node_sha256'] == digest(node / 'bin/node'), 'Node changed after preparation'
assert prepared['lock_sha256'] == digest(deps / 'package-lock.json'), 'Dependency lock changed'
run = pathlib.Path(tempfile.mkdtemp(prefix='performance-vitest-run-', dir='/var/tmp'))
stage, out = run / 'source', run / 'output'
stage.mkdir(); out.mkdir()
for directory in ['tmp', 'cache', 'empty-env']: (out / directory).mkdir()
files = ['src/composables/usePaymentPolling.ts', 'src/composables/useNotices.ts',
    'src/composables/__tests__/usePaymentPolling.spec.ts', 'src/composables/__tests__/useNotices.spec.ts',
    'src/layouts/default/index.vue', 'src/layouts/default/__tests__/notice.spec.ts',
    'src/styles/variables.scss', 'src/styles/mixins.scss', 'src/assets/logo2.svg']
manifest = []
for name in files:
    original = source / name
    assert original.is_file() and not original.is_symlink() and original.resolve().is_relative_to(source), name
    target = stage / name
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(original, target)
    manifest.append({'file':name, 'sha256':digest(target)})
(stage / 'node_modules').symlink_to('/deps/node_modules')
(stage / 'package.json').write_text('{"private":true,"type":"module"}')
(stage / 'fixtures').mkdir()
# The existing vi.mock factories supply all behavior; these fail if a mock is absent.
for name in ['api', 'user', 'router', 'element']:
    (stage / 'fixtures' / (name + '.mjs')).write_text("throw new Error('Required spec mock absent: " + name + "')\n")
suites = [name for name in files if name.endswith('.spec.ts')]
config = r"""
import { defineConfig } from '/deps/node_modules/vitest/config'
import vue from '/deps/node_modules/@vitejs/plugin-vue/dist/index.mjs'
export default defineConfig({
  root: '/src', envDir: '/out/empty-env', cacheDir: '/out/cache/vite',
  publicDir: false, plugins: [vue()],
  server: { host: '127.0.0.1', hmr: false },
  resolve: { alias: [
    { find: /^@\/api$/, replacement: '/src/fixtures/api.mjs' },
    { find: /^@\/stores\/modules\/user$/, replacement: '/src/fixtures/user.mjs' },
    { find: /^vue-router$/, replacement: '/src/fixtures/router.mjs' },
    { find: /^element-plus$/, replacement: '/src/fixtures/element.mjs' },
    { find: '@', replacement: '/src/src' }
  ] },
  test: {
    environment: 'jsdom', environmentOptions: { jsdom: { url: 'http://fixture.test/' } },
    include: SUITES, watch: false, fileParallelism: false, maxWorkers: 1, minWorkers: 1,
    pool: 'forks', css: false, reporters: ['verbose', 'json'],
    outputFile: { json: '/out/vitest-results.json' }
  }
})
""".replace('SUITES', json.dumps(suites))
# Absolute exported config entry avoids resolving packages relative to writable output.
config = config.replace('/deps/node_modules/vitest/config', '/deps/node_modules/vitest/dist/config.js')
(out / 'vitest.config.mjs').write_text(config)
(out / 'inputs.json').write_text(json.dumps(manifest, indent=2))
(out / 'dependencies.json').write_text(json.dumps(prepared, indent=2))
host_namespaces = {name:os.readlink('/proc/self/ns/' + name) for name in ['net', 'mnt', 'pid', 'ipc', 'uts']}
listener = socket.socket(); listener.bind(('127.0.0.1', 0)); listener.listen()
proof = r'''
import errno, json, os, pathlib, socket, subprocess, sys, time
host = json.loads(os.environ.pop('HOST_NAMESPACES'))
port = int(os.environ.pop('HOST_PORT'))
for path in ['/mnt', '/home', '/root', '/etc/resolv.conf', '/etc/passwd']:
    assert not os.path.exists(path), 'Host path visible: ' + path
namespaces = {name:os.readlink('/proc/self/ns/' + name) for name in host}
assert all(namespaces[name] != host[name] for name in host), namespaces
interfaces = sorted(name for _, name in socket.if_nameindex())
assert interfaces == ['lo'], interfaces
s = socket.socket(); s.settimeout(1)
try: s.connect(('192.0.2.1', 9))
except OSError as e:
    assert e.errno in (errno.ENETUNREACH, errno.EHOSTUNREACH), repr(e)
    external_errno = e.errno
else: raise AssertionError('External network reachable')
finally: s.close()
s = socket.socket(); s.settimeout(1)
try: s.connect(('127.0.0.1', port))
except OSError as e:
    assert e.errno == errno.ECONNREFUSED, repr(e)
    host_port_errno = e.errno
else: raise AssertionError('Host loopback service reachable')
finally: s.close()
readonly = {}
for root in ['/', '/src', '/deps/node_modules', '/runtime/node']:
    try: pathlib.Path(root, 'WRITE_PROBE').write_text('must fail')
    except OSError as e:
        assert e.errno == errno.EROFS, (root, repr(e))
        readonly[root] = 'EROFS'
    else: raise AssertionError('Read-only path writable: ' + root)
assert os.environ['PWD'] == '/src', 'Unexpected namespace working directory'
allowed = {'PATH', 'PWD', 'HOME', 'TMPDIR', 'LANG', 'XDG_CACHE_HOME', 'XDG_CONFIG_HOME', 'XDG_DATA_HOME', 'CI'}
assert set(os.environ) == allowed, sorted(os.environ)
pathlib.Path('/tmp/home').mkdir()
pathlib.Path('/out/write-probe').write_text('synthetic output')
pathlib.Path('/out/mountinfo.txt').write_text(pathlib.Path('/proc/self/mountinfo').read_text())
result = {'host_paths_hidden':True, 'namespaces':namespaces, 'host_namespaces':host,
    'interfaces':interfaces, 'external_network_errno':external_errno,
    'host_loopback_errno':host_port_errno, 'readonly':readonly,
    'environment_keys':sorted(os.environ), 'project_code_executed_before_proof':False,
    'proof_time_ns':time.time_ns(), 'command':sys.argv[1:]}
pathlib.Path('/out/isolation-proof.json').write_text(json.dumps(result, indent=2))
print('ISOLATION_PROOF ' + json.dumps(result), flush=True)
# No project source, Vite config or dependency entrypoint runs until all assertions pass.
sys.exit(subprocess.call(sys.argv[1:], close_fds=True))
'''
command = ['/runtime/node/bin/node', '/deps/node_modules/vitest/vitest.mjs', 'run', '--config', '/out/vitest.config.mjs']
base = ['/usr/bin/bwrap', '--unshare-all', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
    '--clearenv', '--ro-bind', '/usr', '/usr', '--ro-bind', '/lib', '/lib',
    '--symlink', 'usr/bin', '/bin', '--symlink', 'usr/lib64', '/lib64',
    '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp', '--dir', '/etc',
    '--ro-bind', str(stage), '/src', '--ro-bind', str(deps / 'node_modules'), '/deps/node_modules',
    '--ro-bind', str(node), '/runtime/node', '--bind', str(out), '/out']
env = {'PATH':'/runtime/node/bin:/usr/bin:/bin', 'HOME':'/tmp/home', 'TMPDIR':'/out/tmp',
    'LANG':'C.UTF-8', 'XDG_CACHE_HOME':'/out/cache', 'XDG_CONFIG_HOME':'/tmp/config',
    'XDG_DATA_HOME':'/tmp/data', 'CI':'1', 'HOST_NAMESPACES':json.dumps(host_namespaces),
    'HOST_PORT':str(listener.getsockname()[1])}
for key, value in env.items(): base += ['--setenv', key, value]
base += ['--chdir', '/src', '--remount-ro', '/', '/usr/bin/python3', '-c', proof, *command]
(out / 'invocation.json').write_text(json.dumps({'argv':base, 'source':str(source), 'node':str(node), 'deps':str(deps)}, indent=2))
print('ISOLATION_RUN ' + str(run), flush=True)
with (out / 'run.log').open('w') as log:
    try:
        completed = subprocess.run(base, stdout=log, stderr=subprocess.STDOUT,
            env={'PATH':'/usr/bin:/bin'}, timeout=a.wall_seconds)
        status = completed.returncode
    except subprocess.TimeoutExpired:
        status = 124
listener.close()
unchanged = all(digest(source / item['file']) == item['sha256'] for item in manifest)
result = {'exit_code':status, 'source_unchanged':unchanged, 'proof_passed':(out / 'isolation-proof.json').is_file(),
    'test_report_exists':(out / 'vitest-results.json').is_file(), 'output':str(out)}
(out / 'result.json').write_text(json.dumps(result, indent=2))
print((out / 'run.log').read_text(), flush=True)
print('ISOLATION_RESULT ' + json.dumps(result), flush=True)
sys.exit(status if status else (0 if unchanged else 1))
`
const args = process.argv.slice(2)
const windows = process.platform === 'win32'
const result = spawnSync(windows ? 'wsl.exe' : '/usr/bin/python3',
  windows ? ['-d', 'Debian', '--', '/usr/bin/python3', '-c', python, ...args] : ['-c', python, ...args],
  { stdio: 'inherit' })
if (result.error) throw result.error
process.exit(result.status ?? 1)
