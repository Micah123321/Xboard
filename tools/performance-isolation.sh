#!/usr/bin/env bash
set -euo pipefail
# Host Python stages selected inputs only; project code runs after bwrap proof.
exec /usr/bin/python3 - "$@" <<'PY'
import argparse, errno, hashlib, json, os, pathlib, re, shutil, subprocess, sys, tempfile, threading
p = argparse.ArgumentParser(description='Offline bwrap performance verification (Debian x86_64)')
p.add_argument('--mode', choices=['probe', 'go', 'browser'], default='go')
p.add_argument('--runtime', required=True, help='Linux temporary runtime directory containing go/ or node/ and playwright/')
p.add_argument('--source', help='Go module root; only go.mod, go.sum and internal/**/*.go are staged')
p.add_argument('--modcache', help='Existing extracted Go module cache (read only)')
p.add_argument('--cache-from', help='Finished isolation output directory; copy its Go build cache into this fresh output')
p.add_argument('--pattern', default='.')
p.add_argument('--bench', help='Run matching Go benchmarks after the selected tests')
p.add_argument('--bench-time', default='1s', help='Go benchmark duration or iteration count')
p.add_argument('--wall-seconds', type=int, default=900, help='Overall namespace execution timeout')
p.add_argument('--tags', default='')
p.add_argument('--packages', nargs='+', default=['service', 'access', 'kernel/singbox', 'kernel/xray', 'tracker'])
p.add_argument('--script', help='Standalone mocked browser .mjs (no host execution)')
p.add_argument('--assets', help='Precompiled static assets; no server credentials')
p.add_argument('--baseline-assets', help='Optional baseline production build for user frontend')
p.add_argument('--admin-prebuilt', action='store_true', help='Replace the reviewed admin script build preamble with --assets')
a = p.parse_args()
if a.wall_seconds < 1: p.error('--wall-seconds must be positive')
runtime = pathlib.Path(a.runtime).resolve(strict=True)
if not str(runtime).startswith(('/tmp/', '/var/tmp/')):
    p.error('runtime must be in Linux /tmp or /var/tmp')
run = pathlib.Path(tempfile.mkdtemp(prefix='performance-isolation-', dir='/var/tmp'))
stage, out = run / 'source', run / 'output'
stage.mkdir(); out.mkdir()
print('ISOLATION_RUN ' + str(run), flush=True)
base = ['/usr/bin/bwrap', '--unshare-all', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
        '--clearenv', '--ro-bind', '/usr', '/usr', '--ro-bind', '/lib', '/lib',
        '--symlink', 'usr/bin', '/bin', '--symlink', 'usr/lib64', '/lib64',
        '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp', '--dir', '/etc',
        '--ro-bind', str(stage), '/src', '--bind', str(out), '/out',
        '--setenv', 'PATH', '/runtime/go/bin:/runtime/node/bin:/usr/bin:/bin',
        '--setenv', 'HOME', '/tmp/home', '--setenv', 'TMPDIR', '/out/tmp',
        '--setenv', 'LANG', 'C.UTF-8', '--setenv', 'XDG_CACHE_HOME', '/out/cache',
        '--setenv', 'XDG_CONFIG_HOME', '/tmp/config', '--setenv', 'XDG_DATA_HOME', '/tmp/data',
        '--setenv', 'HOST_NETNS', os.readlink('/proc/self/ns/net')]
(out / 'tmp').mkdir()
manifest = []
def copy_file(src, dst):
    if src.is_symlink() or not src.is_file():
        raise RuntimeError('Only ordinary input files are accepted: ' + str(src))
    dst.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(src, dst)
    manifest.append({'file': str(dst.relative_to(stage)), 'sha256': hashlib.sha256(dst.read_bytes()).hexdigest()})
if a.mode == 'go':
    if not a.source or not a.modcache: p.error('go mode requires --source and --modcache')
    source, cache = pathlib.Path(a.source).resolve(strict=True), pathlib.Path(a.modcache).resolve(strict=True)
    if a.cache_from:
        previous = pathlib.Path(a.cache_from).resolve(strict=True)
        if not str(previous).startswith('/var/tmp/performance-isolation-') or previous.name != 'output' or not (previous / 'result.json').is_file():
            p.error('--cache-from must be a finished isolated output')
        shutil.copytree(previous / 'go-cache', out / 'go-cache', symlinks=True)
    for name in ['go.mod', 'go.sum']: copy_file(source / name, stage / name)
    for src in (source / 'internal').rglob('*.go'):
        if any(x.startswith('.') for x in src.relative_to(source).parts): continue
        copy_file(src, stage / src.relative_to(source))
    if any(re.search(r'(?m)^//go:embed ', f.read_text()) for f in stage.rglob('*.go')):
        raise RuntimeError('Embedded resources need an explicit reviewed staging rule')
    base += ['--ro-bind', str(runtime / 'go'), '/runtime/go', '--dir', '/modules']
    # Bind extracted module code and public proxy metadata, never cache/vcs.
    modules = set(re.findall(r'(?m)^\s*(?:replace\s+\S+\s+=>\s+)?([^\s()]+)\s+(v[^\s]+)', (stage / 'go.mod').read_text()))
    escape = lambda s: ''.join('!' + c.lower() if c.isupper() else c for c in s)
    for name, version in sorted(modules):
        rel = escape(name) + '@' + escape(version)
        if (cache / rel).is_dir(): base += ['--ro-bind', str(cache / rel), '/modules/' + rel]
    for name in sorted({name for name, _ in modules}):
        metadata = cache / 'cache/download' / escape(name) / '@v'
        if metadata.is_dir():
            base += ['--ro-bind', str(metadata), '/modules/cache/download/' + escape(name) + '/@v']
    for key, val in {'GOROOT':'/runtime/go', 'GOMODCACHE':'/modules', 'GOPATH':'/out/gopath',
                     'GOCACHE':'/out/go-cache', 'GOTOOLCHAIN':'local', 'GOPROXY':'off', 'GOSUMDB':'off',
                     'GOWORK':'off', 'GOENV':'off', 'CGO_ENABLED':'0', 'GOMAXPROCS':'4'}.items():
        base += ['--setenv', key, val]
    allowed = {'service', 'access', 'kernel/singbox', 'kernel/xray', 'tracker'}
    if not set(a.packages) <= allowed: p.error('package outside reviewed selection')
    command = ['/runtime/go/bin/go', 'test', '-mod=readonly', '-p=2', '-count=1', '-timeout=180s', '-run', a.pattern]
    if a.tags: command += ['-tags', a.tags]
    if a.bench: command += ['-bench', a.bench, '-benchmem', '-benchtime', a.bench_time]
    command += ['./internal/' + name for name in a.packages]
elif a.mode == 'browser':
    if not a.script or not a.assets: p.error('browser mode requires --script and --assets')
    copy_file(pathlib.Path(a.script).resolve(strict=True), stage / 'browser.mjs')
    if a.admin_prebuilt and 'process.env.ASSET_DIR' not in (stage / 'browser.mjs').read_text():
        script = stage / 'browser.mjs'
        text = script.read_text()
        begin, end = text.index('await build({'), text.index('const mime =')
        if end <= begin or "const outDir = join(temp, 'assets')" not in text:
            raise RuntimeError('Admin build preamble changed; review adapter before proceeding')
        text = text[:begin] + text[end:]
        text = re.sub(r"(?m)^import .* from '(?:vite|@vitejs/plugin-vue|unplugin-auto-import/vite|unplugin-vue-components/vite|unplugin-vue-components/resolvers)'\n", '', text)
        text = text.replace("const outDir = join(temp, 'assets')", "const outDir = process.env.ASSET_DIR")
        script.write_text(text)
        manifest.append({'file':'browser.mjs', 'adapter':'admin-prebuilt', 'sha256':hashlib.sha256(script.read_bytes()).hexdigest()})
    for supplied, target in [(a.assets, 'assets'), (a.baseline_assets, 'baseline')]:
        if not supplied: continue
        assets = pathlib.Path(supplied).resolve(strict=True)
        for src in assets.rglob('*'):
            rel = src.relative_to(assets)
            if any(x.startswith('.') for x in rel.parts) and str(rel) != '.vite/manifest.json': continue
            if src.is_symlink(): raise RuntimeError('Asset symlinks are not accepted')
            if src.is_file() and src.suffix in {'.html','.js','.css','.json','.svg','.png','.jpg','.webp','.ico','.woff','.woff2','.ttf'}:
                copy_file(src, stage / target / rel)
    (stage / 'fonts.conf').write_text('<fontconfig><dir>/usr/share/fonts</dir><cachedir>/out/font-cache</cachedir></fontconfig>')
    base += ['--setenv', 'FONTCONFIG_FILE', '/src/fonts.conf']
    for name in ['node', 'playwright', 'browsers', 'libs']:
        if (runtime / name).is_dir(): base += ['--ro-bind', str(runtime / name), '/runtime/' + name]
    for key, val in {'PLAYWRIGHT_MODULE':'/runtime/playwright/node_modules/playwright/index.mjs',
                     'PLAYWRIGHT_BROWSERS_PATH':'/runtime/browsers', 'ASSET_DIR':'/src/assets',
                     'OUTPUT_DIR':'/out', 'LD_LIBRARY_PATH':'/runtime/libs/usr/lib/x86_64-linux-gnu'}.items():
        base += ['--setenv', key, val]
    command = ['/runtime/node/bin/node', '/src/browser.mjs']
    if a.baseline_assets: command += ['/src/assets', '/src/baseline']
else:
    (stage / 'probe.txt').write_text('synthetic source')
    command = ['/usr/bin/true']
(out / 'inputs.json').write_text(json.dumps(manifest, indent=2))
proof = r'''
import errno, json, os, pathlib, socket, subprocess, sys
for path in ['/mnt', '/home', '/root', '/etc/resolv.conf', '/etc/passwd']:
    assert not os.path.exists(path), 'Host path visible: ' + path
assert os.readlink('/proc/self/ns/net') != os.environ['HOST_NETNS']
interfaces = sorted(name for _, name in socket.if_nameindex())
assert interfaces == ['lo'], interfaces
s = socket.socket(); s.settimeout(1)
try:
    s.connect(('192.0.2.1', 9))
except OSError as e:
    assert e.errno in (errno.ENETUNREACH, errno.EHOSTUNREACH), repr(e)
else:
    raise AssertionError('External network reachable')
finally: s.close()
listener = socket.socket(); listener.bind(('127.0.0.1', 0)); listener.listen()
client = socket.create_connection(listener.getsockname(), 1)
peer, _ = listener.accept(); client.sendall(b'isolated'); assert peer.recv(8) == b'isolated'
peer.close(); client.close(); listener.close()
try:
    pathlib.Path('/src/WRITE_PROBE').write_text('must fail')
except OSError as e:
    assert e.errno == errno.EROFS, repr(e)
else: raise AssertionError('Source is writable')
for root in ['/runtime', '/modules']:
    if not os.path.exists(root): continue
    try:
        pathlib.Path(root + '/WRITE_PROBE').write_text('must fail')
    except OSError as e:
        assert e.errno == errno.EROFS, repr(e)
    else: raise AssertionError('Read-only mount root writable: ' + root)
assert not any(key.upper().endswith(('TOKEN','PASSWORD','PROXY','SECRET')) for key in os.environ if key != 'GOPROXY')
pathlib.Path('/tmp/home').mkdir()
result = {'host_paths_hidden': True, 'network_namespace_separate': True, 'interfaces': interfaces,
          'external_network_unreachable': True, 'loopback_roundtrip': True, 'source_readonly': True,
          'environment_keys': sorted(os.environ), 'command': sys.argv[1:]}
pathlib.Path('/out/isolation-proof.json').write_text(json.dumps(result, indent=2))
print('ISOLATION_PROOF ' + json.dumps(result), flush=True)
sys.exit(subprocess.call(sys.argv[1:], close_fds=True))
'''
base += ['--chdir', '/src', '--remount-ro', '/', '/usr/bin/python3', '-c', proof, *command]
(out / 'invocation.json').write_text(json.dumps({'mode':a.mode, 'command':command}, indent=2))
# No project subprocess exists before this namespace boundary.
with (out / 'run.log').open('w') as log:
    child = subprocess.Popen(base, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, env={'PATH':'/usr/bin:/bin'})
    expired = threading.Event()
    def stop():
        expired.set(); child.terminate()
    timer = threading.Timer(a.wall_seconds, stop)
    timer.daemon = True; timer.start()
    try:
        for line in child.stdout:
            print(line, end='', flush=True); log.write(line); log.flush()
        status = child.wait()
    finally:
        timer.cancel()
    if expired.is_set(): status = 124
(out / 'result.json').write_text(json.dumps({'exit_code':status}, indent=2))
print('ISOLATION_RESULT ' + json.dumps({'exit_code':status, 'output':str(out)}), flush=True)
sys.exit(status)
PY
