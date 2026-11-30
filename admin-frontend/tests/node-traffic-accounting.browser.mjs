import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { mkdir, readFile } from 'node:fs/promises'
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
let browser
const errors = []
const saves = []
const fixture = {
  traffic_limit_enabled: true, transfer_enable: 450 * 1024 ** 3, u: 100 * 1024 ** 3, d: 134 * 1024 ** 3,
  id: 7, name: 'Existing HY2', type: 'hysteria', host: 'node.test', port: 26111, server_port: 26111,
  show: true, enabled: true, rate: 1.75, online: 0, online_conn: 0, is_online: 1, available_status: 1, group_ids: [], route_ids: [], gfw_check_enabled: false,
  protocol_settings: { version: 2, bandwidth: { up: 200, down: 300 }, hop_interval: 0, obfs: { open: true, type: 'salamander', password: 'fixture-existing-password' }, tls: { server_name: 'node.test', allow_insecure: false } },
}
try {
  browser = await chromium.launch({ headless: true, ...(process.env.BROWSER_EXECUTABLE ? { executablePath: process.env.BROWSER_EXECUTABLE } : {}) })
  const context = await browser.newContext({ viewport: { width: 1440, height: 1080 }, serviceWorkers: 'block' })
  const page = await context.newPage()
  page.on('pageerror', error => errors.push(error.message))
  page.on('console', message => { if (message.type() === 'error') errors.push(message.text()) })
  await context.addInitScript(() => {
    window.settings = { secure_path: 'mock-admin', title: 'HY2 Form Test' }
    sessionStorage.setItem('xboard_admin_auth', 'synthetic-admin-token')
  })
  await context.routeWebSocket('**/*', socket => { errors.push('Unexpected WebSocket: ' + socket.url()); return socket.close() })
  await context.route('**/*', async route => {
    const url = new URL(route.request().url())
    if (url.origin !== origin) { errors.push('External request: ' + url.origin); return route.abort() }
    if (!url.pathname.startsWith('/api/')) { await route.continue(); return }
    const json = data => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(data) })
    if (url.pathname.endsWith('/getNodesPaginated') || url.pathname.endsWith('/getAllNodes')) { await json({ data: [fixture], total: 1 }); return }
    if (url.pathname.endsWith('/server/manage/save')) { saves.push(route.request().postDataJSON()); await json({ data: true }); return }
    if (url.pathname.endsWith('/getSystemStatus')) { await json({ data: {} }); return }
    await json({ data: [], total: 0 })
  })
  console.log('URL ' + origin + '/assets/admin/#/nodes')
  await page.goto(origin + '/assets/admin/#/nodes')
  await page.getByText('Existing HY2', { exact: true }).first().waitFor()
  const dialog = page.locator('.node-editor-dialog:visible')
  const field = label => dialog.locator('.el-form-item').filter({ has: page.locator('.el-form-item__label').filter({ hasText: label }) })
  const input = label => field(label).locator('input').first()
  const edit = async () => {
    await page.locator('.el-table__row').filter({ hasText: fixture.name }).locator('.action-trigger').first().click()
    await page.getByRole('menuitem', { name: '编辑节点', exact: true }).click()
    await dialog.waitFor()
  }
  const save = async () => {
    await dialog.getByRole('button', { name: '保存修改', exact: true }).click()
    await dialog.waitFor({ state: 'hidden' })
  }
  const mode = () => field('限额统计口径')
  await edit()
  assert.match(await mode().innerText(), /代理流量（上传 \+ 下载）/)
  assert.equal(Number(await input('月流量额度（GiB）').inputValue()), 450)
  await save()
  assert.equal(saves.at(-1).traffic_limit_accounting_mode, 'proxy')
  assert.equal(saves.at(-1).rate, 1.75)
  console.log('PASS legacy node defaults to proxy and saves unchanged rate')
  await edit()
  await mode().locator('.el-select').click()
  await page.getByRole('option', { name: '双向收发估算（2 × 代理流量）', exact: true }).click()
  await page.getByRole('option', { name: '双向收发估算（2 × 代理流量）', exact: true }).waitFor({ state: 'hidden' })
  await mode().locator('xpath=ancestor::section[1]').evaluate(el => el.scrollIntoView({ block: 'start' }))
  await page.screenshot({ animations: 'disabled', path: join(artifacts, 'accounting-desktop.png') })
  await save()
  assert.equal(saves.at(-1).traffic_limit_accounting_mode, 'bidirectional')
  assert.equal(saves.at(-1).rate, 1.75)
  assert.equal(saves.at(-1).transfer_enable, 450 * 1024 ** 3)
  console.log('PASS bidirectional payload preserves rate and binary quota')
  fixture.traffic_limit_accounting_mode = 'bidirectional'
  fixture.traffic_limit_snapshot = { enabled: true, accounting_mode: 'bidirectional', used: 468 * 1024 ** 3, limit: 450 * 1024 ** 3, percent: 104, suspended: true }
  await page.reload()
  await page.getByText(fixture.name, { exact: true }).first().waitFor()
  await page.locator('.node-name-trigger').first().hover()
  const details = page.locator('.node-traffic-popover:visible')
  await details.waitFor()
  assert.match(await details.innerText(), /代理流量统计/)
  assert.match(await details.innerText(), /468 GiB \/ 450 GiB/)
  assert.match(await details.innerText(), /双向估算/)
  assert.doesNotMatch(await details.innerText(), /936 GiB/)
  await page.screenshot({ animations: 'disabled', path: join(artifacts, 'accounting-snapshot.png') })
  console.log('PASS snapshot 468 GiB / 450 GiB is displayed without doubling')
  fixture.traffic_limit_snapshot = { ...fixture.traffic_limit_snapshot, used: 440 * 1024 ** 3, suspended: false, status: 'normal' }
  fixture.metrics = { traffic_limit: { accounting_mode: 'proxy', used: 900 * 1024 ** 3, limit: 450 * 1024 ** 3, suspended: true, status: 'suspended' } }
  await page.reload()
  await page.getByText(fixture.name, { exact: true }).first().waitFor()
  await page.locator('.node-name-trigger').first().hover()
  await details.waitFor()
  assert.ok((await details.innerText()).includes('440 GiB / 450 GiB'))
  assert.match(await details.innerText(), /接近额度/)
  assert.doesNotMatch(await details.innerText(), /已限额/)
  console.log('PASS authoritative snapshot ignores old proxy usage and suspension')
  await page.mouse.move(0, 0)
  await details.waitFor({ state: 'hidden' })
  await page.setViewportSize({ width: 390, height: 844 })
  await edit()
  assert.match(await mode().innerText(), /双向收发估算/)
  await mode().scrollIntoViewIfNeeded()
  const box = await mode().boundingBox()
  assert.ok(box && box.x >= 0 && box.x + box.width <= 390)
  assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1))
  if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) {
    await page.screenshot({ animations: 'disabled', path: join(artifacts, 'accounting-mobile-overflow.png') })
    console.log('OVERFLOW_DIAGNOSTICS', await page.evaluate(() => [...document.querySelectorAll('body *')].map(el => ({ tag: el.tagName, cls: el.className, right: el.getBoundingClientRect().right, width: el.getBoundingClientRect().width, display: getComputedStyle(el).display })).filter(el => el.right > innerWidth + 1 && el.width > 0).slice(0, 25)))
  }
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
  await mode().locator('.el-select').click()
  const option = page.getByRole('option', { name: '代理流量（上传 + 下载）', exact: true })
  await option.click()
  await mode().locator('.el-select').click()
  await page.getByRole('option', { name: '双向收发估算（2 × 代理流量）', exact: true }).click()
  await page.getByRole('option', { name: '双向收发估算（2 × 代理流量）', exact: true }).waitFor({ state: 'hidden' })
  await page.screenshot({ animations: 'disabled', path: join(artifacts, 'accounting-mobile.png') })
  await save()
  assert.equal(saves.at(-1).traffic_limit_accounting_mode, 'bidirectional')
  assert.equal(saves.at(-1).rate, 1.75)
  assert.deepEqual(errors, [])
  console.log('PASS mobile selector visible and operable without horizontal overflow; no console/runtime errors')
  console.log('ARTIFACTS ' + artifacts)
} finally {
  await browser?.close()
  await new Promise(resolve => server.close(resolve))
}
