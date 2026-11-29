#!/usr/bin/env node
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// The launcher never executes project code on the host. All execution is in bwrap.
const args = process.argv.slice(2);
const linuxPath = value => /^[A-Za-z]:[\\/]/.test(value)
  ? '/mnt/' + value[0].toLowerCase() + value.slice(2).replaceAll('\\', '/') : value;
const paths = new Set(['--runtime', '--source', '--modcache', '--script', '--assets', '--baseline-assets', '--cache-from']);
for (let i = 0; i < args.length; i++) if (paths.has(args[i])) args[++i] = linuxPath(args[i]);
const entry = fileURLToPath(new URL('./performance-isolation.sh', import.meta.url));
const result = process.platform === 'win32'
  ? spawnSync('wsl.exe', ['-d', 'Debian', '--exec', '/bin/bash', linuxPath(entry), ...args], { stdio: 'inherit' })
  : spawnSync('/bin/bash', [entry, ...args], { stdio: 'inherit' });
if (result.error) console.error(result.error.message);
process.exit(result.status ?? 1);
