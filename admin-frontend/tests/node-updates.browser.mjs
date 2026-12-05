import assert from 'node:assert/strict'
import { readFile, mkdir, writeFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { resolve, extname, sep } from 'node:path'
import { pathToFileURL } from 'node:url'
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE ? pathToFileURL(process.env.PLAYWRIGHT_MODULE).href : 'playwright')
const root = resolve(process.env.ASSET_DIR || process.env.ADMIN_BUILD_OUT_DIR || 'dist-node-updates-merged-review')
const output = resolve(process.env.OUTPUT_DIR || root, 'browser-evidence'); await mkdir(output, { recursive: true })
const server = createServer(async (req, res) => {
 try { const pathname = decodeURIComponent(new URL(req.url, 'http://localhost').pathname); const file = resolve(root, (pathname.startsWith('/assets/admin/') ? pathname.slice('/assets/admin/'.length) : '') || 'index.html'); if (!file.startsWith(root + sep)) throw Error('path'); const body = await readFile(file); res.setHeader('Content-Type', ({ '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml' })[extname(file)] || 'application/octet-stream'); res.end(body) } catch { res.writeHead(404); res.end() }
})
await new Promise(done => server.listen(0, '127.0.0.1', done))
const origin = 'http://127.0.0.1:' + server.address().port
const pageUrl = origin + '/assets/admin/#/node-updates'
const stamp = '2026-10-31T16:00:00Z'
const installation = (id, ids, patch = {}) => ({ id, scope: { kind: 'legacy', node_ids: ids }, versions: { mi_node: 'v1.0.0', xbctl: 'v1.0.0' }, installed_sha256: { mi_node: 'a'.repeat(64), xbctl: 'b'.repeat(64) }, runtime: { os: 'linux', arch: 'amd64', init: 'systemd', container: false }, capability: { status: 'supported', reason: null }, last_seen_at: stamp, online: true, policy: { enabled: false, follow_latest: false, target_release_id: null, revision: 1 }, active_task_id: null, revoked_at: null, update: { latest_release_id: 'release', latest_version: 'v2.0.0', available: true, status: 'update_available' }, ...patch })
const row = (id, ids, managed = true, patch = {}) => ({ installation_id: id, installation: managed ? installation(id, ids) : null, discoveries: ids.map(node_id => ({ node_id, node_name: '测试节点 ' + node_id, machine_id: null, installation_id: id, version: 'v1.0.0', os: 'linux', arch: 'amd64', last_seen_at: stamp, auto_enroll_supported: true, enrollment_status: { state: 'registered', stage: 'poll', code: null, updated_at: stamp } })), nodes: ids.map(id => ({ id, name: '测试节点 ' + id, machine_id: null })), scope_mismatch_node_ids: [], last_seen_at: stamp, ...patch })
const rows = [row('install-a', [328, 376]), row('discovery-only', [500, 503], false), row('managed-only', [], true), row('revoked', [501], true), row('mismatch', [502], true)]
rows[0].discoveries[1].version = 'v1.1.0'
rows[1].discoveries[1].enrollment_status = { state: 'retrying', stage: 'enroll', code: 'invalid_credentials', updated_at: stamp }
rows[3].installation.revoked_at = stamp; rows[4].installation.scope.node_ids = [999]; rows[4].scope_mismatch_node_ids = [502]
const second = row('install-b', [398, 433]); const writes = [], requests = [], errors = [], unexpected = []
rows[4].installation.online = false
rows[4].installation.capability = { status: 'unsupported', reason: 'unsupported' }
rows[3].installation.capability = { status: 'unsupported', reason: 'unsupported' }
const allRows = [...rows, ...Array.from({ length: 17 }, (_, i) => row('extra-' + i, [600 + i])), second]
const blockers = [
 { batch_id: 'outside-list', release_version: 'v1.8.1', state: 'paused', manual: false, queued: 2, active: 1, uncertain: 3, reason: 'task_uncertain' },
 { batch_id: 'manual-fixed', release_version: 'v1.7.0', state: 'running', manual: true, queued: 4, active: 2, uncertain: 0, reason: 'batch_running' },
]
const settings = { enabled: true, revision: 4, max_concurrency: 5 }
let scheduler = { state: 'blocked', blockers }, settingsGate, failSettings = false
const settingsWrites = []
const batchCounts = { queued: 2, claimed: 1, downloading: 0, verifying_artifacts: 0, installing: 0, verifying: 0, succeeded: 0, failed: 0, canceled: 1, skipped: 0, rolling_back: 0, rolled_back: 0, rollback_failed: 0, uncertain: 3 }
const browser = await chromium.launch({ headless: true, ...(process.env.BROWSER_CHANNEL ? { channel: process.env.BROWSER_CHANNEL } : {}), ...(process.env.BROWSER_EXECUTABLE ? { executablePath: process.env.BROWSER_EXECUTABLE } : {}) })
try {
 const context = await browser.newContext({ viewport: { width: 1600, height: 1200 }, serviceWorkers: 'block' })
 await context.addInitScript(() => { window.settings = { secure_path: 'fixture', title: 'Xboard Admin' }; sessionStorage.setItem('xboard_admin_auth', 'Bearer synthetic-fixture') })
 await context.route('**/*', async route => {
  const request = route.request(), url = new URL(request.url());
  if (url.origin !== origin) { unexpected.push(request.url()); return route.abort() }
  if (url.pathname.includes('/api/')) {
   requests.push(url.pathname); const endpoint = url.pathname.split('/server/update')[1]; let data = {}
   if (request.method() === 'GET' && url.pathname === '/api/v2/fixture/system/getSystemStatus') data = {}
   else if (endpoint === '/overview') {
    const params = url.searchParams, page = Number(params.get('page')), size = Number(params.get('page_size'))
    const matches = allRows.filter(({ installation }) => {
     const enrollment = installation && !installation.revoked_at ? 'registered' : 'unregistered'
     return (!params.has('enrollment_status') || enrollment === params.get('enrollment_status')) &&
      (!params.has('capability_status') || installation?.capability.status === params.get('capability_status'))
    })
    data = { items: matches.slice((page - 1) * size, page * size), page, page_size: size, total: matches.length }
   }
   else if (endpoint === '/settings' && request.method() === 'PATCH') {
    const body = request.postDataJSON(); settingsWrites.push(body)
    settings.max_concurrency = body.max_concurrency; settings.enabled = body.enabled; settings.revision++
    data = { ...settings }
   } else if (endpoint === '/settings' && request.method() === 'GET') {
    if (settingsGate) await settingsGate
    if (failSettings) return route.fulfill({ status: 503, json: { error: { code: 'fixture_unavailable', message: '合成故障' } } })
    data = { ...settings, ...(scheduler ? { scheduler } : {}) }
   } else if (endpoint === '/batches/outside-list') data = { id: blockers[0].batch_id, release_version: blockers[0].release_version, state: 'paused', counts: batchCounts, max_concurrency: 3, fail_pause_after: 1, created_at: stamp, finished_at: null }
   else if (endpoint === '/batches/outside-list/tasks') data = { page: 1, page_size: 20, total: 1, items: [{ id: 'superseded-task', state: 'canceled', installation_id: 'install-a', code: 'release_superseded' }] }
   else if (endpoint === '/release-source') data = { latest: { id: 'release', version: 'v2.0.0' }, url: 'https://fixture.invalid/releases', checked_at: stamp, error: null }
   else if (endpoint === '/releases') data = { items: [], page: 1, page_size: 20, total: 0 }
   else if (endpoint === '/installations/policies') { const body = request.postDataJSON(); writes.push(body); data = { items: body.installations.map(item => { const target = allRows.find(row => row.installation_id === item.id).installation; target.policy = { enabled: body.enabled, follow_latest: body.enabled, target_release_id: null, revision: item.revision + 1 }; return { id: item.id, policy: target.policy } }), updated_count: body.installations.length, global_enabled: settings.enabled } }
   else unexpected.push(request.method() + ' ' + url.pathname)
   await route.fulfill({ json: { data } }); return
  }
  if (url.origin === origin && request.method() === 'GET') return route.continue()
  unexpected.push(request.url()); await route.abort()
 })
 const page = await context.newPage(), expectedConsole = []; page.on('pageerror', e => errors.push(e.message)); page.on('console', m => {
  if (m.type() !== 'error') return
  if (failSettings && m.location().url.endsWith('/settings') && m.text().includes('503')) expectedConsole.push(m.text())
  else errors.push(m.text())
 })
 await page.goto(pageUrl, { waitUntil: 'networkidle' })
 const table = page.locator('.overview-table'); await table.getByText('测试节点 328', { exact: true }).waitFor()
 const card = page.locator('.global-settings'), status = card.getByRole('region', { name: '自动更新调度' })
 const refresh = page.getByRole('button', { name: '刷新', exact: true })
 const label = text => status.getByText(text, { exact: true })
 await label('调度受阻').waitFor(); assert.equal(await status.getByRole('listitem').count(), 2)
 const blocked = status.getByRole('listitem').filter({ hasText: 'v1.8.1' })
 for (const text of ['自动批次 · 任务结果待人工核验', '排队 2', '执行中 1', '待核验 3']) await blocked.getByText(text, { exact: true }).waitFor()
 await label('手动批次 · 批次仍在运行').waitFor()
 await card.scrollIntoViewIfNeeded(); await page.screenshot({ path: resolve(output, 'scheduler-desktop.png') })
 await page.setViewportSize({ width: 390, height: 844 }); await card.scrollIntoViewIfNeeded()
 assert.ok(await card.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().right <= innerWidth))
 await page.screenshot({ path: resolve(output, 'scheduler-mobile.png') })
 await page.setViewportSize({ width: 1600, height: 1200 }); await blocked.getByRole('button', { name: 'v1.8.1 批次任务详情' }).click()
 const batchDrawer = page.getByRole('dialog', { name: '批次与任务' }); await batchDrawer.getByText('已由更新版本接替', { exact: true }).waitFor()
 assert.match(await batchDrawer.innerText(), /批次 ID：outside-list/)
 assert.ok(requests.some(p => p.endsWith('/batches/outside-list/tasks'))); assert.ok(!requests.some(p => p.endsWith('/batches')))
 await batchDrawer.screenshot({ path: resolve(output, 'scheduler-details.png'), animations: 'disabled' })
 await page.keyboard.press('Escape'); await batchDrawer.waitFor({ state: 'hidden' })
 await card.getByRole('button', { name: '修改全局设置' }).click()
 const edit = page.getByRole('dialog', { name: '全局更新设置' }); await edit.getByRole('spinbutton').fill('7'); await edit.getByRole('spinbutton').press('Tab')
 await edit.getByRole('button', { name: '保存修订 4' }).click(); await edit.waitFor({ state: 'hidden' })
 assert.deepEqual(settingsWrites, [{ enabled: true, max_concurrency: 7, revision: 4 }]); await card.getByText('并发上限 7 · 修订 5', { exact: true }).waitFor()
 scheduler = { state: 'ready', blockers: [] }; await refresh.click(); await label('调度就绪').waitFor(); assert.equal(await status.getByRole('listitem').count(), 0)
 await card.screenshot({ path: resolve(output, 'scheduler-ready.png') })
 let releaseSettings; settingsGate = new Promise(done => { releaseSettings = done }); failSettings = true
 try { await refresh.click(); await label('正在读取').waitFor(); assert.equal(await label('调度就绪').count(), 0) } finally { releaseSettings(); settingsGate = undefined }
 await label('调度状态读取失败，请刷新重试。').waitFor(); assert.equal(await label('调度就绪').count(), 0)
 failSettings = false; scheduler = undefined; await refresh.click(); await status.getByText('服务端未返回调度状态。', { exact: false }).waitFor(); await label('状态未知').waitFor()
 assert.equal(await label('调度就绪').count(), 0)
 scheduler = { state: 'disabled', blockers: [] }; settings.enabled = false; await refresh.click(); await label('调度已关闭').waitFor()
 assert.equal(await table.locator('.el-table__body tbody > tr').count(), 20)
 const a = table.locator('.el-table__row').filter({ hasText: '测试节点 328' }); assert.match(await a.innerText(), /376/); assert.match(await a.innerText(), /节点上报版本有差异/)
 await a.locator('.el-checkbox').click()
 await page.locator('.el-pagination').first().getByRole('button', { name: 'Go to next page' }).click()
 await table.getByText('测试节点 398', { exact: true }).waitFor(); await table.locator('.el-table__row').filter({ hasText: '测试节点 398' }).locator('.el-checkbox').click()
 await page.getByRole('button', { name: '一键开启自动更新', exact: true }).click(); await page.getByText('已为 2 个安装', { exact: false }).waitFor()
 assert.deepEqual(writes[0].installations.map(i => i.id), ['install-a', 'install-b'])
 await page.locator('.el-pagination').first().getByRole('button', { name: 'Go to previous page' }).click(); await a.waitFor()
 await table.scrollIntoViewIfNeeded(); await page.waitForTimeout(400); await page.screenshot({ path: resolve(output, 'desktop.png'), fullPage: true })
 await a.getByRole('button', { name: '在线更新', exact: true }).click(); let dialog = page.getByRole('dialog'); await dialog.getByText('安装 ID：install-a', { exact: false }).waitFor(); await dialog.getByText('节点 #376：v1.1.0', { exact: false }).waitFor(); await dialog.getByText('同一安装的节点上报版本有差异', { exact: false }).waitFor(); await dialog.getByRole('button', { name: 'Close this dialog' }).click()
 await table.locator('.el-table__row').filter({ hasText: '测试节点 500' }).getByRole('button', { name: '接入诊断' }).click(); dialog = page.getByRole('dialog'); await dialog.getByText('节点 #503：自动接入失败', { exact: false }).waitFor(); await dialog.getByText('现有节点认证失败', { exact: false }).waitFor(); assert.equal(await dialog.getByRole('button', { name: '安装最新版', exact: true }).count(), 0); await page.waitForTimeout(400); await page.screenshot({ path: resolve(output, 'diagnostic.png'), fullPage: true }); await dialog.getByRole('button', { name: 'Close this dialog' }).click()
 const revoked = table.locator('.el-table__row').filter({ hasText: '测试节点 501' }); assert.equal(await revoked.getByRole('button', { name: '安装最新版' }).isDisabled(), true)
 const mismatch = table.locator('.el-table__row').filter({ hasText: '测试节点 502' }); assert.match(await mismatch.innerText(), /节点 999/); assert.match(await mismatch.innerText(), /#502/)
 const filters = page.getByRole('form', { name: '节点与更新筛选' })
 const submit = filters.getByRole('button', { name: '查询', exact: true })
 const choose = async (name, label) => {
  await filters.locator('.el-select__wrapper').filter({ has: page.getByRole('combobox', { name, exact: true }) }).click()
  await page.getByRole('option', { name: label, exact: true }).click()
 }
 const query = async (button, number, params = {}) => {
  const [response] = await Promise.all([page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/server/update/overview')), button.click()])
  assert.deepEqual(Object.fromEntries(new URL(response.url()).searchParams), { page: String(number), page_size: '20', ...params })
 }
 const tableIds = () => table.locator('.el-table__row [aria-label^="选择安装 "]').evaluateAll(labels => labels.map(label => label.getAttribute('aria-label').slice('选择安装 '.length)))
 const next = page.locator('.el-pagination').first().getByRole('button', { name: 'Go to next page' })
 const registered = { enrollment_status: 'registered' }, unregistered = { enrollment_status: 'unregistered' }
 await choose('接入状态', '成功接入'); await query(submit, 1, registered)
 await page.getByText('已选 0 个安装（支持跨页）', { exact: true }).waitFor()
 await revoked.waitFor({ state: 'hidden' }); assert.ok((await tableIds()).includes('managed-only')); await mismatch.waitFor()
 await query(next, 2, registered); await table.getByText('测试节点 398', { exact: true }).waitFor()
 assert.deepEqual(await tableIds(), ['install-b']); await table.locator('.el-table__row').filter({ hasText: '测试节点 398' }).locator('.el-checkbox').click()
 await choose('接入状态', '未成功接入'); await query(refresh, 2, registered)
 await query(submit, 1, unregistered); await revoked.waitFor()
 assert.deepEqual(await tableIds(), ['discovery-only', 'revoked']); await page.getByText('已选 0 个安装（支持跨页）', { exact: true }).waitFor()
 await choose('能力状态', '不支持'); await choose('接入状态', '成功接入')
 await query(submit, 1, { capability_status: 'unsupported', ...registered }); await mismatch.waitFor()
 assert.deepEqual(await tableIds(), ['mismatch']); await mismatch.getByText('执行器离线或未报告', { exact: true }).waitFor()
 const captureFilters = async name => {
  await filters.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
  assert.ok(await filters.evaluate(el => Array.from(el.children).every(child => { const r = child.getBoundingClientRect(); return r.width > 0 && r.left >= 0 && r.right <= innerWidth })))
  await page.screenshot({ path: resolve(output, name), animations: 'disabled' })
 }
 await captureFilters('enrollment-desktop.png')
 await choose('接入状态', '全部接入状态'); await query(submit, 1, { capability_status: 'unsupported' }); await revoked.waitFor()
 assert.deepEqual(await tableIds(), ['revoked', 'mismatch'])
 await page.setViewportSize({ width: 390, height: 844 })
 await query(filters.getByRole('button', { name: '清除筛选' }), 1); await a.waitFor()
 assert.equal((await tableIds()).length, 20); await filters.getByText('全部接入状态', { exact: true }).waitFor()
 await captureFilters('enrollment-mobile.png')
 await choose('接入状态', '未成功接入'); await query(submit, 1, unregistered); await a.waitFor({ state: 'hidden' }); assert.deepEqual(await tableIds(), ['discovery-only', 'revoked'])
 await query(filters.getByRole('button', { name: '清除筛选' }), 1); await a.waitFor()
 await page.setViewportSize({ width: 390, height: 844 }); await dialog.waitFor({ state: 'hidden' }); await table.scrollIntoViewIfNeeded(); await page.waitForTimeout(400); await page.screenshot({ path: resolve(output, 'mobile.png'), fullPage: true }); assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)); assert.ok(await table.locator('.el-scrollbar__wrap').first().evaluate(el => el.scrollWidth > el.clientWidth))
 assert.deepEqual(errors, []); assert.deepEqual(unexpected, []); assert.ok(requests.every(url => !url.endsWith('/installations') && !url.endsWith('/discoveries')))
 const report = { passed: true, pageUrl, viewports: ['1600x1200', '390x844'], writes, settingsWrites, expectedConsole, errors, unexpected, screenshots: ['enrollment-desktop.png', 'enrollment-mobile.png', 'scheduler-desktop.png', 'scheduler-mobile.png', 'scheduler-details.png', 'scheduler-ready.png', 'desktop.png', 'diagnostic.png', 'mobile.png'].map(name => resolve(output, name)) }; await writeFile(resolve(output, 'report.json'), JSON.stringify(report, null, 2)); console.log(JSON.stringify(report))
} finally { await browser.close(); server.close() }
