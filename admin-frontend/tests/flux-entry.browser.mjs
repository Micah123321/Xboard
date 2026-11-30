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
const build = resolve(ASSET_DIR), output = resolve(OUTPUT_DIR)
await mkdir(output, { recursive: true })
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
const bootstrap = process.argv.includes('--bootstrap')
const routePath = bootstrap ? '/login' : '/flux-entry'
const apiRoot = '/api/v2/flux-fixture'
const report = { build, output, mode: bootstrap ? 'bootstrap' : 'flux', status: 'running', urls: [], screenshots: [], checks: [], scenarios: [], failures: [], pending: [] }

export function createFixture(empty = false) {
  const before = { host: '192.0.2.21', entry_points_enabled: false, entry_points: [] }
  const nodes = empty ? [] : [{ id: 901, name: 'Fixture child 901', parent_id: 900, port: 18443, ...before }]
  const groups = empty ? [] : [{ id: 11, name: 'Fixture Flux group', tunnel_id: 21, bindings: [{ server_id: 901, forward_id: 31 }] }]
  const rules = empty ? [] : [{ id: 31, name: 'Fixture forward 31', tunnel_id: 21, tunnel_name: 'Fixture tunnel', port: 18443, hosts: ['192.0.2.21', '198.51.100.21', '203.0.113.21'], status: 1 }]
  const history = [], calls = []
  let preview = null
  let publishedRows = null
  const handle = (method, path, body = {}) => {
    calls.push({ method, path, body: structuredClone(body) })
    if (method === 'GET' && path === '/system/getSystemStatus') return {}
    if (method === 'GET' && path === '/flux-entry/state') return structuredClone({ configured: true, groups, nodes, history })
    if (method === 'POST' && path === '/flux-entry/refresh') return { rules: structuredClone(rules) }
    if (method === 'POST' && path === '/flux-entry/preview') {
      assert.equal(body.group_id, 11)
      assert.equal(body.primary, '198.51.100.21')
      assert.ok(['preserve', 'only', 'random'].includes(body.mode))
      assert.ok(Array.isArray(body.extras))
      assert.ok(body.extras.every(host => rules[0].hosts.includes(host)))
      assert.equal(Object.hasOwn(body, 'token'), false)
      const after = { host: body.primary, entry_points_enabled: body.extras.length > 0 && (body.mode === 'random' || (body.mode === 'preserve' && nodes[0].entry_points_enabled)), entry_points: body.extras.map(host => ({ host, port: 18443 })) }
      const rows = [{ server_id: 901, name: nodes[0].name, port: 18443, before: { host: nodes[0].host, entry_points_enabled: nodes[0].entry_points_enabled, entry_points: structuredClone(nodes[0].entry_points) }, after }]
      preview = { policy: structuredClone(body), rows, token: 'fixture-preview-token-1' }
      return { rows: structuredClone(rows), conflicts: [], token: preview.token }
    }
    if (method === 'POST' && path === '/flux-entry/publish') {
      assert.ok(preview, 'publish must follow preview')
      const { token, ...policy } = body
      assert.equal(token, preview.token)
      assert.deepEqual(policy, preview.policy)
      publishedRows = structuredClone(preview.rows)
      Object.assign(nodes[0], publishedRows[0].after)
      history.unshift({ id: 41, group_id: 11, created_at: 1795788000, rolled_back: false })
      preview = null
      return { id: 41, group_id: 11, rows: structuredClone(publishedRows) }
    }
    if (method === 'POST' && path === '/flux-entry/rollback') {
      assert.equal(body.batch_id, 41)
      assert.ok(publishedRows && !history[0].rolled_back)
      Object.assign(nodes[0], publishedRows[0].before)
      history[0].rolled_back = true
      return { id: 41, group_id: 11, rolled_back: true }
    }
    throw new Error('Unmocked API: ' + method + ' ' + path)
  }
  return { handle, calls, nodes, history }
}

let browser
try {
  browser = await chromium.launch({ headless: true })
  for (const viewport of [{ width: 1440, height: 1000 }, { width: 390, height: 844 }]) {
    for (const empty of bootstrap ? [false] : [false, true]) {
      const fixture = createFixture(empty)
      const scenario = { viewport, empty, errors: [], blocked: [], calls: fixture.calls }
      report.scenarios.push(scenario)
      const context = await browser.newContext({ viewport, serviceWorkers: 'block', reducedMotion: 'reduce' })
      try {
        await context.addInitScript(({ bootstrap }) => {
          window.settings = { secure_path: 'flux-fixture', title: 'Xboard Admin' }
          if (!bootstrap) sessionStorage.setItem('xboard_admin_auth', 'Bearer synthetic-flux-browser-token')
        }, { bootstrap })
        await context.route('**/*', async route => {
          const request = route.request(), url = new URL(request.url())
          try {
            assert.equal(url.origin, origin, 'Outbound URL: ' + url.href)
            if (url.pathname.startsWith(apiRoot + '/')) {
              const body = request.postData() ? request.postDataJSON() : {}
              const data = fixture.handle(request.method(), url.pathname.slice(apiRoot.length), body)
              await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'success', message: '', data }) })
              return
            }
            assert.ok(['GET', 'HEAD'].includes(request.method()))
            assert.ok(url.pathname.startsWith('/assets/admin/'), 'Unmocked URL: ' + url.href)
            await route.continue()
          } catch (error) {
            scenario.blocked.push({ url: url.href, error: error.message })
            await route.abort('blockedbyclient')
          }
        })
        await context.routeWebSocket('**/*', socket => { scenario.blocked.push({ url: socket.url(), error: 'WebSocket blocked' }); socket.close() })
        const page = await context.newPage()
        page.setDefaultTimeout(10000)
        page.on('pageerror', error => scenario.errors.push(error.message))
        page.on('console', message => { if (message.type() === 'error') scenario.errors.push(message.text()) })
        const url = origin + '/assets/admin/#' + routePath
        report.urls.push(url)
        await page.goto(url, { waitUntil: 'networkidle' })
        await page.locator(bootstrap ? 'input' : '.flux-page').first().waitFor({ state: 'visible' })
        const refresh = page.getByRole('button', { name: '刷新数据', exact: true })
        const idle = async () => {
          await page.waitForFunction(() => [...document.querySelectorAll('button')].some(button => button.textContent.trim() === '刷新数据' && !button.disabled))
        }
        const capture = async stage => {
          await page.evaluate(() => document.fonts.ready)
          const path = join(output, (viewport.width > 1000 ? 'desktop' : 'mobile') + (empty ? '-empty-' : '-populated-') + stage + '.png')
          await page.screenshot({ path, fullPage: true })
          report.screenshots.push(path)
          const size = await page.evaluate(() => ({ width: innerWidth, scrollWidth: document.documentElement.scrollWidth }))
          assert.ok(size.scrollWidth <= size.width + 1, stage + ' horizontal overflow: ' + JSON.stringify(size))
        }
        const requestAction = async (endpoint, action) => {
          const [response] = await Promise.all([
            page.waitForResponse(r => r.url().endsWith('/flux-entry/' + endpoint) && r.request().method() === 'POST'),
            action(),
          ])
          assert.equal(response.status(), 200)
          await idle()
        }
        if (!bootstrap) {
          await idle()
          await requestAction('refresh', () => refresh.click())
          await capture('refreshed')
          if (empty) {
            await page.getByRole('tab', { name: '一键切换', exact: true }).click()
            await page.getByText('暂无绑定组', { exact: true }).waitFor()
            assert.equal(await page.getByRole('button', { name: '预览变更', exact: true }).count(), 0)
            await capture('groups')
            await page.getByRole('tab', { name: '发布记录', exact: true }).click()
            await page.getByText('暂无发布记录', { exact: true }).waitFor()
            await capture('history')
          } else {
            assert.match(await page.locator('.member-row').first().innerText(), /192\.0\.2\.21:18443/)
            const primaryField = page.locator('.el-form-item').filter({ has: page.locator('.el-form-item__label').filter({ hasText: /^主入口$/ }) })
            await primaryField.locator('.el-select').click()
            await page.getByRole('option', { name: '198.51.100.21', exact: true }).click()
            const acknowledge = page.locator('.el-checkbox').filter({ hasText: '我已核对每个节点，同意使用此候选池' })
            if (await acknowledge.isVisible()) {
              await acknowledge.click()
              assert.ok(await acknowledge.getByRole('checkbox').isChecked())
            }
            await requestAction('preview', () => page.getByRole('button', { name: '预览变更', exact: true }).click())
            const review = page.getByRole('region', { name: '变更预览', exact: true })
            await review.waitFor()
            assert.match(await review.innerText(), /198\.51\.100\.21:18443/)
            assert.equal(fixture.nodes[0].host, '192.0.2.21', 'Preview must not mutate state')
            await capture('preview')
            const publish = page.getByRole('button', { name: '发布切换', exact: true })
            await publish.click()
            const publishDialog = page.getByRole('dialog', { name: '确认发布', exact: true })
            await publishDialog.waitFor()
            assert.equal(fixture.history.length, 0, 'Publish must await confirmation')
            await capture('publish-confirm')
            await publishDialog.getByRole('button', { name: '取消', exact: true }).click()
            await idle()
            assert.equal(fixture.history.length, 0, 'Cancelled publish must not mutate state')
            await publish.click()
            await requestAction('publish', () => publishDialog.getByRole('button', { name: '确认发布', exact: true }).click())
            assert.equal(fixture.nodes[0].host, '198.51.100.21')
            assert.match(await page.locator('.member-row').first().innerText(), /198\.51\.100\.21:18443/)
            await capture('published')
            await page.reload({ waitUntil: 'networkidle' })
            await idle()
            assert.match(await page.locator('.member-row').first().innerText(), /198\.51\.100\.21:18443/)
            await page.getByRole('tab', { name: '发布记录', exact: true }).click()
            await page.getByRole('button', { name: '回滚', exact: true }).click()
            const rollbackDialog = page.getByRole('dialog', { name: '确认回滚', exact: true })
            await rollbackDialog.waitFor()
            assert.equal(fixture.history[0].rolled_back, false)
            await capture('rollback-confirm')
            await requestAction('rollback', () => rollbackDialog.getByRole('button', { name: '确认回滚', exact: true }).click())
            assert.equal(fixture.nodes[0].host, '192.0.2.21')
            assert.equal(fixture.history[0].rolled_back, true)
            assert.equal(await page.getByRole('button', { name: '回滚', exact: true }).isDisabled(), true)
            await capture('rolled-back')
            await page.getByRole('tab', { name: '一键切换', exact: true }).click()
            assert.match(await page.locator('.member-row').first().innerText(), /192\.0\.2\.21:18443/)
            const operations = fixture.calls.filter(call => /\/(preview|publish|rollback)$/.test(call.path)).map(call => call.path.split('/').at(-1))
            assert.deepEqual(operations, ['preview', 'publish', 'rollback'])
            report.checks.push('Refresh, preview, cancel/confirm publish, reload and confirmed rollback at ' + viewport.width)
          }
        }

        await page.evaluate(() => document.fonts.ready)
        const screenshot = join(output, (viewport.width > 1000 ? 'desktop' : 'mobile') + (empty ? '-empty' : '-populated') + '.png')
        await page.screenshot({ path: screenshot, fullPage: true })
        report.screenshots.push(screenshot)
        const dimensions = await page.evaluate(() => ({ width: innerWidth, scrollWidth: document.documentElement.scrollWidth }))
        assert.ok(dimensions.scrollWidth <= dimensions.width + 1, 'Horizontal page overflow: ' + JSON.stringify(dimensions))
        assert.deepEqual(scenario.errors, [], 'Browser console/page errors')
        assert.deepEqual(scenario.blocked, [], 'Unmocked or outbound requests')
        if (!bootstrap) {
          assert.ok(fixture.calls.some(call => call.path.endsWith('/flux-entry/state')), 'Flux state was not requested')
          assert.match(await page.locator('body').innerText(), /Flux/i)
        }
        report.checks.push((bootstrap ? 'Login shell' : 'Flux state') + ' rendered at ' + viewport.width + (empty ? ' empty' : ' populated'))
      } catch (error) { report.failures.push(error.stack || error.message) }
      finally { await context.close() }
    }
  }
  if (bootstrap) report.pending.push('Bootstrap only: Flux interactions were not exercised')
  report.status = report.failures.length ? 'failed' : bootstrap ? 'partial' : 'passed'
} catch (error) {
  report.status = 'failed'
  report.failures.push(error.stack || error.message)
} finally {
  await browser?.close()
  await new Promise(done => server.close(done))
  await writeFile(join(output, 'report.json'), JSON.stringify(report, null, 2))
  console.log(JSON.stringify(report, null, 2))
  process.exitCode = report.status === 'passed' ? 0 : report.status === 'failed' ? 1 : 2
}
