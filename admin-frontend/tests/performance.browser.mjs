import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { mkdtemp, readFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { dirname, extname, join, resolve, sep } from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
// ASSET_DIR allows the reviewed browser suite to run inside a network-isolated
// filesystem with only a production build and Playwright mounted.

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright')
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const temp = process.env.OUTPUT_DIR || await mkdtemp(join(tmpdir(), 'xboard-admin-performance-'))
const outDir = process.env.ASSET_DIR || join(temp, 'assets')
console.log('ARTIFACTS ' + temp)
if (!process.env.ASSET_DIR) {
const [{ build }, { default: vue }, { default: AutoImport }, { default: Components }, { ElementPlusResolver }] = await Promise.all([
  import('vite'), import('@vitejs/plugin-vue'), import('unplugin-auto-import/vite'), import('unplugin-vue-components/vite'), import('unplugin-vue-components/resolvers'),
])
await build({ configFile: false, root, base: '/assets/admin/', envDir: temp, cacheDir: join(temp, 'cache'),
  define: { 'import.meta.env.VITE_API_BASE_URL': JSON.stringify('/api/v2') },
  resolve: { alias: { '@': join(root, 'src') } }, logLevel: 'error', plugins: [vue(),
    AutoImport({ resolvers: [ElementPlusResolver({ importStyle: 'sass' })], imports: ['vue', 'vue-router', 'pinia'], dts: false }),
    Components({ resolvers: [ElementPlusResolver({ importStyle: 'sass' })], dts: false }),
  ], build: { outDir, emptyOutDir: false } })
}
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml' }
const server = createServer(async (req, res) => {
  try {
    const path = decodeURIComponent(new URL(req.url, 'http://localhost').pathname)
    assert.ok(path.startsWith('/assets/admin/'))
    const file = resolve(outDir, path.slice('/assets/admin/'.length) || 'index.html')
    assert.ok(file.startsWith(outDir + sep))
    res.setHeader('Content-Type', mime[extname(file)] || 'application/octet-stream')
    res.end(await readFile(file))
  } catch { res.writeHead(404); res.end() }
})
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
const origin = 'http://127.0.0.1:' + server.address().port
const references = ['getAllNodes', 'group/fetch', 'route/fetch', 'plan/fetch', 'subscription-label/fetch']
const node = (id, name) => ({ id, name, sort: id, host: 'node-' + id + '.test', type: 'vless', port: 443, rate: 1,
  show: true, online: 3, online_conn: 5, is_online: 1, group_ids: ['1'], route_ids: [], gfw_check_enabled: false })
const nodes = Array.from({ length: 25 }, (_, i) => node(i + 1, '测试节点 ' + (i + 1)))
const row = { installation_id: 'fixture-install', installation: null, discoveries: [], nodes: [{ id: 1, name: '测试安装节点', machine_id: null }], scope_mismatch_node_ids: [], last_seen_at: null }
const pageOf = items => ({ items, total: items.length, page: 1, page_size: 20 })
const errors = [], calls = [], writes = [], expectedErrorUrls = new Set()
let rejectFullList = false, rejectGfw = false
const installation = { id: 'queued-install', scope: { kind: 'legacy', node_ids: [2] },
  versions: { mi_node: 'v1.1.0', xbctl: 'v1.1.0' }, installed_sha256: { mi_node: null, xbctl: null },
  runtime: { os: 'linux', arch: 'amd64', init: 'systemd', container: false }, capability: { status: 'supported', reason: null },
  last_seen_at: null, online: true, policy: { enabled: true, follow_latest: true, target_release_id: null, revision: 1 },
  active_task_id: null, revoked_at: null, update: { status: 'task_claimed', available: false, latest_version: 'v1.2.0', latest_release_id: 'fixture-release' } }
const queuedRow = { ...row, installation_id: installation.id, installation, nodes: [{ id: 2, name: '排队安装节点', machine_id: null }] }
let overviewRows = [row]
const changingTask = { id: 'fixture-task', batch_id: 'fixture-batch', installation_id: 'queued-install', state: 'queued',
  last_phase: null, code: null, message: null, attempt_id: null, lease_expires_at: null, created_at: '2026-01-15 10:00 UTC', finished_at: null }
const count = path => calls.filter(c => c.path.endsWith('/' + path)).length
const deferred = () => { let resolve; const promise = new Promise(done => { resolve = done }); return { promise, resolve } }
const allowOld = deferred(), allowOverview = deferred()
const pausedBatch = { id: 'fixture-batch', release_id: 'fixture-release', release_version: 'v1.2.0', state: 'paused',
  max_concurrency: 4, fail_pause_after: 1, created_at: '2026-01-15 10:00 UTC', finished_at: null,
  counts: Object.fromEntries(['queued', 'claimed', 'downloading', 'verifying_artifacts', 'installing', 'verifying', 'succeeded', 'failed', 'canceled', 'skipped', 'rolling_back', 'rolled_back', 'rollback_failed', 'uncertain'].map(state => [state, state === 'installing' ? 1 : 0])) }
let browser
try {
  browser = await chromium.launch({ headless: true, ...(process.env.BROWSER_EXECUTABLE && { executablePath: process.env.BROWSER_EXECUTABLE }) })
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' })
  await ctx.addInitScript(() => { window.settings = { secure_path: 'mock-admin', title: '节点管理测试' }; sessionStorage.setItem('xboard_admin_auth', 'synthetic-token') })
  await ctx.route('**/*', async route => {
    const url = new URL(route.request().url()), path = url.pathname
    if (url.origin !== origin) { errors.push('External request: ' + url.origin); return route.abort() }
    if (!path.startsWith('/api/')) return route.continue()
    const q = url.searchParams, keyword = q.get('keyword')
    calls.push({ path, keyword, page: q.get('current') })
    const json = (data, extra = {}) => route.fulfill({ json: { data, ...extra } })
    if (route.request().method() !== 'GET') {
      const payload = route.request().postDataJSON(); writes.push({ path, payload })
      if (path.endsWith('/sort')) {
        for (const item of payload) nodes.find(n => n.id === item.id).sort = item.order
        nodes.sort((a, b) => a.sort - b.sort); return json(true)
      }
      if (path.endsWith('/batchDelete')) {
        for (const id of payload.ids) { const i = nodes.findIndex(n => n.id === id); if (i >= 0) nodes.splice(i, 1) }
        return json(true)
      }
      if (path.endsWith('/update') || path.endsWith('/batchUpdate')) {
        const ids = payload.ids || [payload.id]
        for (const n of nodes) if (ids.includes(n.id)) Object.assign(n, Object.fromEntries(Object.entries(payload).filter(([key]) => !['id', 'ids'].includes(key))))
        return json(true)
      }
      if (path.endsWith('/checkGfw')) {
        if (rejectGfw) { expectedErrorUrls.add(url.href); return route.fulfill({ status: 503, json: { message: 'fixture GFW unavailable' } }) }
        for (const n of nodes) if (payload.ids.includes(n.id)) n.gfw_check = { status: 'pending' }
        return json({ started: payload.ids.map(id => ({ id })), skipped: [] })
      }
    }
    if (path.endsWith('/getNodesPaginated')) {
      if (keyword === 'old') { await allowOld.promise; return json([node(99, '旧结果')], { total: 1 }) }
      let items = keyword ? [node(7, '搜索结果 ' + keyword)] : nodes
      if (q.get('visibility') === 'visible') items = items.filter(n => n.show)
      if (q.get('visibility') === 'hidden') items = items.filter(n => !n.show)
      const start = (Number(q.get('current')) - 1) * Number(q.get('page_size'))
      return json(items.slice(start, start + Number(q.get('page_size'))), { total: items.length })
    }
    if (path.endsWith('/getAllNodes')) {
      if (rejectFullList) { expectedErrorUrls.add(url.href); return route.fulfill({ status: 503, json: { message: 'fixture overview unavailable' } }) }
      return json(nodes.map(({ gfw_check, ...n }) => n))
    }
    if (path.endsWith('/group/fetch')) return json([{ id: 1, name: '测试分组' }])
    if (path.endsWith('/plan/fetch')) { assert.equal(q.get('view'), 'options'); return json([{ id: 1, name: '基础', show: true }]) }
    if (path.endsWith('/overview')) { await allowOverview.promise; return json(pageOf(overviewRows)) }
    if (path.endsWith('/settings')) return json({ enabled: true, revision: 1, max_concurrency: 4 })
    if (path.endsWith('/release-source')) return json({ latest: { version: 'v1.2.0' }, url: 'https://fixture.invalid/builds', checked_at: '2026-01-15 10:00 UTC', error: null })
    if (path.endsWith('/releases')) return json(pageOf([{ id: 'fixture-release', version: 'v1.2.0', artifacts: [], revoked_at: null }]))
    if (path.endsWith('/batches/fixture-batch/tasks')) {
      const state = q.get('state')
      return json(pageOf(state && changingTask.state !== state ? [] : [changingTask]))
    }
    if (path.endsWith('/tasks/fixture-task/events')) return json(pageOf([]))
    if (path.endsWith('/batches/fixture-batch')) return json(pausedBatch)
    if (path.endsWith('/batches')) return json(pageOf([pausedBatch]))
    if (path.endsWith('/getSystemStatus')) return json({})
    return json([])
  })
  const page = await ctx.newPage()
  page.on('pageerror', e => errors.push(e.message))
  page.on('console', m => { if (m.type() === 'error' && !expectedErrorUrls.has(m.location().url)) errors.push(m.text()) })
  const visit = async path => { await page.goto(origin + '/assets/admin/#/' + path); console.log('URL ' + page.url()) }
  const shot = async (name, width, height) => {
    await page.setViewportSize({ width, height }); await page.evaluate(() => document.fonts.ready)
    await page.evaluate(() => { document.querySelectorAll('main, .el-main').forEach(el => el.scrollTop = 0); window.scrollTo(0, 0) })
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), name + ' page overflow')
    await page.screenshot({ path: join(temp, name + '.png'), animations: 'disabled' })
  }
  const text = s => page.getByText(s, { exact: true }).first()
  const search = page.getByPlaceholder('搜索节点...')
  await visit('nodes?group=1'); await text(nodes[0].name).waitFor()
  await page.locator('.footer-pagination .btn-next').click(); await text(nodes[20].name).waitFor()
  assert.equal(count('getNodesPaginated'), 2)
  assert.deepEqual(references.map(count), [1,1,1,1,1])
  const firstRequest = page.waitForRequest(r => new URL(r.url()).searchParams.get('keyword') === 'old', { timeout: 5000 })
  await search.pressSequentially('old', { delay: 20 }); await firstRequest
  const aborted = page.waitForEvent('requestfailed', { predicate: r => new URL(r.url()).searchParams.get('keyword') === 'old', timeout: 10000 })
  await search.fill('new'); await text('搜索结果 new').waitFor()
  allowOld.resolve(); await aborted
  assert.ok(await text('搜索结果 new').isVisible()); assert.equal(await text('旧结果').count(), 0)
  assert.deepEqual(calls.filter(c => c.keyword).map(c => [c.keyword, c.page]), [['old','1'],['new','1']])
  assert.deepEqual(references.map(count), [1,1,1,1,1])
  await search.fill(''); await text(nodes[0].name).waitFor()
  const refreshedReferences = Promise.all(references.map(path => page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/' + path))))
  await page.getByRole('button', { name: '刷新数据' }).click()
  await refreshedReferences; await page.waitForLoadState('networkidle'); assert.deepEqual(references.map(count), [2,2,2,2,2])
  await shot('nodes-desktop', 1440, 1000); await shot('nodes-mobile', 390, 844)
  console.log('PASS debounce, abort, latest row, page reset, reference cache, explicit refresh')
  await page.setViewportSize({ width: 1440, height: 1000 })
  const nodeRow = name => page.locator('.nodes-table tr.el-table__row').filter({ has: page.getByText(name, { exact: true }) }).first()
  const nodesIdle = () => page.locator('.nodes-table .el-loading-mask').waitFor({ state: 'hidden' })
  await page.locator('.footer-pagination .btn-next').click(); await text('测试节点 22').waitFor()
  await nodeRow('测试节点 22').locator('.action-trigger').click()
  await page.getByRole('menuitem', { name: '置顶节点', exact: true }).click(); await nodesIdle(); await page.waitForLoadState('networkidle')
  const sorted = writes.filter(w => w.path.endsWith('/sort')).at(-1).payload
  assert.equal(sorted.length, 25); assert.equal(sorted[0].id, 22); assert.equal(new Set(sorted.map(n => n.id)).size, 25)
  const optionCounts = ['plan/fetch', 'subscription-label/fetch', 'route/fetch', 'group/fetch'].map(count)
  await page.locator('.toolbar-select').filter({ hasText: '全部显隐' }).click(); await page.getByRole('option', { name: '显示中', exact: true }).click(); await nodesIdle()
  await nodeRow('测试节点 22').locator('.el-switch').first().click()
  await nodeRow('测试节点 22').waitFor({ state: 'hidden' }); await page.waitForLoadState('networkidle')
  assert.equal(await page.locator('.page-header__stat').filter({ has: page.getByText('显示中', { exact: true }) }).locator('dd').textContent(), '24')
  assert.deepEqual(['plan/fetch', 'subscription-label/fetch', 'route/fetch', 'group/fetch'].map(count), optionCounts)
  await nodeRow('测试节点 1').locator('.el-switch').nth(1).click(); await page.waitForLoadState('networkidle')
  assert.ok(await page.getByText('本页', { exact: false }).filter({ hasText: '墙检' }).count() > 0)
  await nodeRow('测试节点 1').locator('.el-checkbox').click()
  await page.getByRole('button', { name: '批量修改', exact: true }).click()
  const batchEditor = page.locator('.node-batch-edit-dialog')
  await batchEditor.getByTestId('batch-gfwCheckEnabled').locator('label').filter({ hasText: /^开启$/ }).click()
  rejectGfw = true
  await batchEditor.getByRole('button', { name: '确认批量修改', exact: true }).click()
  await page.locator('.el-message-box .el-button--primary').click()
  await batchEditor.waitFor({ state: 'hidden' }); await page.waitForLoadState('networkidle')
  assert.equal(writes.filter(w => w.path.endsWith('/batchUpdate')).length, 1)
  assert.ok(await page.locator('.el-message--warning').count() > 0); rejectGfw = false
  await page.locator('.footer-pagination .btn-next').click(); await text('测试节点 21').waitFor()
  const lastPageRows = page.locator('.nodes-table tr.el-table__row'); assert.equal(await lastPageRows.count(), 4)
  for (let i = 0; i < await lastPageRows.count(); i++) await lastPageRows.nth(i).locator('.el-checkbox').click()
  await page.getByRole('button', { name: '批量删除', exact: true }).click()
  const lastPageDelete = page.locator('.el-message-box'); assert.match(await lastPageDelete.textContent(), /批量删除 4 个节点/)
  await lastPageDelete.getByRole('button', { name: '确认删除', exact: true }).click()
  await text('测试节点 1').waitFor(); await page.locator('.footer-pagination .el-pager li.is-active').getByText('1', { exact: true }).waitFor()
  rejectFullList = true; await page.reload(); await text('测试节点 1').waitFor(); await page.waitForLoadState('networkidle')
  await nodeRow('测试节点 1').locator('.el-checkbox').click()
  await page.getByRole('button', { name: '批量删除', exact: true }).click()
  const deleteDialog = page.locator('.el-message-box')
  assert.match(await deleteDialog.textContent(), /批量删除 1 个节点/)
  await deleteDialog.getByRole('button', { name: '确认删除', exact: true }).click(); await nodeRow('测试节点 1').waitFor({ state: 'hidden' })
  assert.deepEqual(writes.filter(w => w.path.endsWith('/batchDelete')).at(-1).payload.ids, [1])
  rejectFullList = false
  console.log('PASS global pin, filtered toggle refresh, batch partial success, deletion without full reference data')
  await page.setViewportSize({ width: 1440, height: 1000 }); await page.clock.install()
  await visit('node-updates'); await text('当前最新版：v1.2.0').waitFor(); await text('已启用').waitFor()
  assert.equal(count('overview'), 1); assert.equal(count('releases'), 0)
  allowOverview.resolve(); await text('测试安装节点').waitFor()
  const idle = () => page.locator('.node-updates > .toolbar button:not(.is-loading)').waitFor()
  await idle(); await page.clock.fastForward(6000); assert.equal(count('overview'), 1)
  const poll = page.waitForResponse(r => r.url().includes('/update/overview'))
  await page.clock.fastForward(24500); await poll; await idle(); assert.equal(count('overview'), 2)
  assert.equal(count('settings'), 1); assert.equal(count('release-source'), 1)
  const hidden = value => page.evaluate(value => { Object.defineProperty(document, 'hidden', { configurable: true, value }); document.dispatchEvent(new Event('visibilitychange')) }, value)
  await hidden(true); await page.clock.fastForward(90000); assert.equal(count('overview'), 2)
  await hidden(false); await page.waitForLoadState('networkidle'); await idle(); assert.equal(count('overview'), 3)
  assert.equal(count('settings'), 2); assert.equal(count('release-source'), 2)
  await page.getByRole('tab', { name: '自动构建版本' }).click(); await text('fixture-release').waitFor()
  assert.equal(count('releases'), 1)
  await page.getByRole('tab', { name: '节点与更新' }).click(); await idle()
  await page.getByText('高级设置：指定版本与批量更新').click(); await idle(); assert.equal(count('releases'), 1)
  await page.getByText('高级设置：指定版本与批量更新').click()
  await page.getByRole('button', { name: '接入诊断' }).click(); await page.getByRole('dialog').waitFor()
  const before = count('overview'), activePoll = page.waitForResponse(r => r.url().includes('/update/overview'))
  await page.clock.fastForward(5100); await activePoll; await idle(); assert.equal(count('overview'), before + 1)
  await page.keyboard.press('Escape'); await page.getByRole('dialog').waitFor({ state: 'hidden' })
  await shot('updates-desktop', 1440, 1000); await shot('updates-mobile', 390, 844)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.getByRole('tab', { name: '更新批次' }).click(); await text('已暂停').waitFor(); await idle()
  const activeBatches = count('batches'), pausedPoll = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/batches'))
  await page.clock.fastForward(5100); await pausedPoll; await idle(); assert.equal(count('batches'), activeBatches + 1)
  pausedBatch.counts.queued = 1
  await page.getByRole('button', { name: '任务详情', exact: true }).click()
  const taskFilter = page.locator('.el-drawer .el-select').filter({ hasText: '全部任务状态' }); await taskFilter.click(); await page.getByRole('option', { name: '排队中', exact: true }).click()
  await text('fixture-task').waitFor(); await page.getByRole('button', { name: '事件详情', exact: true }).click()
  const taskDrawer = page.locator('.el-drawer').last(); await taskDrawer.getByText('排队中', { exact: true }).waitFor()
  changingTask.state = 'claimed'
  const detailPoll = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/tasks'))
  await page.clock.fastForward(5100); await detailPoll; await idle()
  await taskDrawer.getByText(/不在当前结果中/).waitFor(); assert.equal(await taskDrawer.getByText('排队中', { exact: true }).count(), 0)
  await page.keyboard.press('Escape')
  pausedBatch.counts.queued = 0; pausedBatch.counts.installing = 0; pausedBatch.counts.succeeded = 1
  const settledPoll = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/batches'))
  await page.clock.fastForward(5100); await settledPoll; await idle()
  const settledBatches = count('batches')
  await page.clock.fastForward(6000); assert.equal(count('batches'), settledBatches)
  const idleBatches = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/batches'))
  await page.clock.fastForward(24500); await idleBatches; await idle(); assert.equal(count('batches'), settledBatches + 1)
  await page.keyboard.press('Escape'); await page.locator('.el-drawer:visible').waitFor({ state: 'hidden' })
  overviewRows = [queuedRow]
  await page.getByRole('tab', { name: '节点与更新' }).click(); await text('排队安装节点').waitFor(); await idle()
  const queuedCalls = count('overview'), queuedPoll = page.waitForResponse(r => r.url().includes('/update/overview'))
  await page.clock.fastForward(5100); await queuedPoll; await idle(); assert.equal(count('overview'), queuedCalls + 1)
  assert.deepEqual(errors, []); console.log('PASS parallel overview, queued and paused in-flight polling, idle backoff, hidden pause, metadata TTL, lazy releases; no unexpected console/runtime errors')
} finally {
  allowOld.resolve(); allowOverview.resolve(); await browser?.close(); await new Promise(resolve => server.close(resolve))
}
