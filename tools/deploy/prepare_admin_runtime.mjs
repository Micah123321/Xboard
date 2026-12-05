import { readFile, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'

// Standalone admin hosting must receive the same prefix as Laravel's admin routes.
// Run on a release copy before packaging; never read credentials or .env files.
const [indexPath, securePath, title = 'Xboard Admin'] = process.argv.slice(2)
if (!indexPath || !securePath || !/^[A-Za-z0-9_-]+$/.test(securePath)) {
  throw new Error('Usage: node prepare_admin_runtime.mjs <index.html> <verified-admin-prefix> [title]')
}
const path = resolve(indexPath)
const html = await readFile(path, 'utf8')
if (!/<head(?:\s[^>]*)?>/i.test(html) || !/<script[^>]+type=["']module["']/i.test(html)) {
  throw new Error('Expected a compiled admin HTML entry')
}
if (/window\.settings\s*=/.test(html)) {
  throw new Error('Runtime configuration already exists; preserve and verify it instead of overwriting')
}
const settings = JSON.stringify({ secure_path: securePath, title }).replaceAll('<', '\\u003c')
const script = '<script>window.settings=' + settings + ';</script>'
const prepared = html.replace(/<head(?:\s[^>]*)?>/i, (head) => head + script)
await writeFile(path, prepared)
console.log('Admin runtime configuration prepared: ' + path)
