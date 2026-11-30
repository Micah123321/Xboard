import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import { createRequire } from 'node:module'
import { extname, join, resolve, sep } from 'node:path'
import { pathToFileURL } from 'node:url'

// The browser runner stages this file alone, alongside read-only production assets.
const { ASSET_DIR, OUTPUT_DIR, PLAYWRIGHT_MODULE } = process.env
assert.ok(ASSET_DIR && OUTPUT_DIR && PLAYWRIGHT_MODULE, 'Use the browser isolation runner with --assets')
const entry = createRequire(import.meta.url).resolve(resolve(PLAYWRIGHT_MODULE))
const playwright = await import(pathToFileURL(entry).href)
const { chromium } = playwright.default ?? playwright
const build = resolve(ASSET_DIR), artifacts = resolve(OUTPUT_DIR)
await mkdir(artifacts, { recursive: true })
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff2': 'font/woff2', '.woff': 'font/woff' }
const server = createServer(async (request, response) => {
  try {
    const path = decodeURIComponent(new URL(request.url, 'http://localhost').pathname)
    assert.ok(request.method === 'GET' && path.startsWith('/assets/admin/'))
    const file = resolve(build, path.slice('/assets/admin/'.length) || 'index.html')
    assert.ok(file.startsWith(build + sep))
    const body = await readFile(file)
    response.writeHead(200, { 'Content-Type': mime[extname(file)] || 'application/octet-stream' }).end(body)
  } catch { response.writeHead(404).end() }
})
await new Promise(done => server.listen(0, '127.0.0.1', done))
const origin = 'http://127.0.0.1:' + server.address().port
const pageUrl = origin + '/assets/admin/#/nodes'
const node = (id, parentId) => ({ id, parent_id: parentId, name: 'Fixture node ' + id, type: 'hysteria', host: 'node.test', port: 443, server_port: 443,
  show: false, enabled: true, rate: 2, auto_online: false, online: 0, online_conn: 0, is_online: 1, available_status: 1, group_ids: [], route_ids: [], tags: [],
  entry_points_enabled: false, entry_points: [{ host: 'extra.test', port: 8443 }], gfw_check_enabled: false, protocol_settings: { version: 2 },
})
const nodes = [node(11, 10), node(12, 10)]
const errors = [], unexpected = [], writes = [], screenshots = []
const fields = [
  ['childRateEnabled', 'child_rate_enabled'], ['entryPointsEnabled', 'entry_points_enabled'], ['show', 'show'],
  ['autoOnline', 'auto_online'], ['autoOnlineCooldownEnabled', 'auto_online_cooldown_enabled'], ['gfwCheckEnabled', 'gfw_check_enabled'],
  ['tcpCheckEnabled', 'tcp_check_enabled'], ['bandwidthCheckEnabled', 'bandwidth_check_enabled'], ['enabled', 'enabled'],
]
let browser
try {
  browser = await chromium.launch({ headless: true, ...(process.env.BROWSER_EXECUTABLE ? { executablePath: process.env.BROWSER_EXECUTABLE } : {}) })
  const context = await browser.newContext({ viewport: { width: 1440, height: 1080 }, serviceWorkers: 'block' })
  await context.addInitScript(() => {
    window.settings = { secure_path: 'fixture', title: 'Node batch review' }
    sessionStorage.setItem('xboard_admin_auth', 'synthetic-fixture')
  })
  await context.routeWebSocket('**/*', socket => { unexpected.push('Unexpected WebSocket: ' + socket.url()); return socket.close() })
  await context.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url())
    const respond = data => route.fulfill({ json: { data } })
    if (url.origin !== origin) { unexpected.push(request.url()); return route.abort() }
    if (url.pathname.startsWith('/api/')) {
      if (url.pathname.endsWith('/getNodesPaginated') || url.pathname.endsWith('/getAllNodes')) return route.fulfill({ json: { data: nodes, total: nodes.length } })
      if (url.pathname.endsWith('/batchUpdate')) { writes.push(request.postDataJSON()); return respond(true) }
      if (url.pathname.endsWith('/checkGfw')) return respond({ started: [], skipped: [] })
      if (url.pathname.endsWith('/getSystemStatus')) return respond({})
      if (request.method() !== 'GET') { unexpected.push(request.method() + ' ' + url.pathname); return route.abort() }
      return respond([])
    }
    if (request.method() === 'GET') return route.continue()
    unexpected.push(request.url()); return route.abort()
  })
  const page = await context.newPage()
  page.on('pageerror', error => errors.push(error.message))
  page.on('console', message => { if (message.type() === 'error') errors.push(message.text()) })
  await page.goto(pageUrl, { waitUntil: 'networkidle' })
  await page.getByText('Fixture node 12', { exact: true }).first().waitFor()
  const dialog = page.locator('.node-batch-edit-dialog:visible')
  const open = async () => {
    for (const id of [11, 12]) {
      const row = page.locator('.el-table__row').filter({ hasText: 'Fixture node ' + id }).first()
      const checkbox = row.getByRole('checkbox').first()
      if (!await checkbox.isChecked()) await checkbox.locator('xpath=ancestor::label[1]').click()
      assert.ok(await checkbox.isChecked())
    }
    await page.getByRole('button', { name: '批量修改', exact: true }).click()
    await dialog.waitFor()
  }
  const choose = async (key, label) => {
    const option = dialog.getByTestId('batch-' + key).getByRole('radio', { name: label, exact: true })
    await option.locator('xpath=ancestor::label[1]').click()
    assert.ok(await option.isChecked())
  }
  const submit = async () => {
    await dialog.getByRole('button', { name: '确认批量修改', exact: true }).click()
    const confirmation = page.locator('.el-message-box')
    await confirmation.waitFor()
    await confirmation.locator('.el-message-box__btns .el-button--primary').click()
    await dialog.waitFor({ state: 'hidden' })
  }
  const capture = async name => { const path = join(artifacts, name + '.png'); await page.screenshot({ path, animations: 'disabled' }); screenshots.push(path) }
  await open()
  assert.equal(await dialog.getByRole('button', { name: '确认批量修改' }).isDisabled(), true)
  for (const [key] of fields) assert.equal(await dialog.getByTestId('batch-' + key).getByRole('radio', { name: '保持不变' }).isChecked(), true)
  await capture('batch-desktop-top')
  for (const [key] of fields) await choose(key, '开启')
  await dialog.locator('.batch-options').evaluate(el => el.scrollIntoView({ block: 'end' }))
  await capture('batch-desktop-options')
  await submit()
  assert.deepEqual(writes.at(-1), { ids: [11, 12], ...Object.fromEntries(fields.map(([, api]) => [api, api === 'show' ? 1 : true])) })
  await open()
  assert.equal(await dialog.getByRole('button', { name: '确认批量修改' }).isDisabled(), true)
  for (const [key] of fields) await choose(key, '关闭')
  await submit()
  assert.deepEqual(writes.at(-1), { ids: [11, 12], ...Object.fromEntries(fields.map(([, api]) => [api, api === 'show' ? 0 : false])) })
  // A changed field reset to unchanged must disappear from the payload.
  await open()
  await choose('childRateEnabled', '开启')
  await choose('childRateEnabled', '保持不变')
  await choose('tcpCheckEnabled', '关闭')
  await submit()
  assert.deepEqual(writes.at(-1), { ids: [11, 12], tcp_check_enabled: false })
  // Keep the existing address, group, rate and label controls interoperable.
  await open()
  const section = label => dialog.locator('.batch-section').filter({ has: page.locator('strong').filter({ hasText: new RegExp('^' + label + '$') }) })
  for (const label of ['节点地址', '权限组', '基础倍率']) {
    await section(label).locator('.el-switch').click()
    assert.ok(await section(label).getByRole('switch').isChecked())
  }
  await section('节点地址').getByRole('textbox').fill(' changed.test ')
  const rateInput = section('基础倍率').getByRole('spinbutton')
  assert.equal(await rateInput.evaluate(el => el.disabled), false)
  // Element Plus initializes aria-disabled once; exercise the enabled native input via its visible wrapper.
  await section('基础倍率').locator('.el-input__wrapper').click()
  await page.keyboard.press('ControlOrMeta+A')
  await page.keyboard.type('3.5')
  await page.keyboard.press('Tab')
  assert.equal(Number(await rateInput.inputValue()), 3.5)
  await dialog.getByTestId('enable-batch-subscription-label').click()
  await dialog.getByTestId('clear-batch-subscription-label').click()
  await choose('enabled', '关闭')
  await submit()
  assert.deepEqual(writes.at(-1), { ids: [11, 12], host: 'changed.test', rate: 3.5, group_ids: [], subscription_label_id: null, enabled: false })
  await page.setViewportSize({ width: 390, height: 844 })
  await open()
  await choose('childRateEnabled', '开启')
  await capture('batch-mobile-options')
  await choose('enabled', '关闭')
  assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1))
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
  const footer = await dialog.getByRole('button', { name: '确认批量修改' }).boundingBox()
  assert.ok(footer && footer.y >= 0 && footer.y + footer.height <= 844)
  await capture('batch-mobile-footer')
  await submit()
  assert.deepEqual(writes.at(-1), { ids: [11, 12], child_rate_enabled: true, enabled: false })
  await page.setViewportSize({ width: 1440, height: 1080 })
  await page.locator('.el-table__row').filter({ hasText: 'Fixture node 12' }).first().locator('.action-trigger').click()
  await page.getByRole('menuitem', { name: '编辑节点', exact: true }).click()
  const editor = page.locator('.node-editor-dialog:visible')
  await editor.waitFor()
  await editor.getByText('子节点独立倍率', { exact: true }).waitFor()
  assert.equal(await editor.getByText('动态倍率', { exact: true }).count(), 1)
  assert.equal(await editor.getByText('高级：手动套餐限制', { exact: true }).count(), 1)
  await capture('editor-desktop')
  await editor.getByText('TCP 端口检测', { exact: true }).scrollIntoViewIfNeeded()
  await capture('editor-desktop-status')
  await page.setViewportSize({ width: 390, height: 844 })
  await editor.getByText('子节点独立倍率', { exact: true }).scrollIntoViewIfNeeded()
  assert.ok(await editor.evaluate(el => el.scrollWidth <= el.clientWidth + 1))
  await capture('editor-mobile')
  assert.deepEqual(errors, [])
  assert.deepEqual(unexpected, [])
  const report = { passed: true, pageUrl, viewports: ['1440x1080', '390x844'], writes, errors, unexpected, screenshots }
  await writeFile(join(artifacts, 'report.json'), JSON.stringify(report, null, 2))
  console.log(JSON.stringify(report, null, 2))
} finally {
  await browser?.close()
  await new Promise(done => server.close(done))
}
