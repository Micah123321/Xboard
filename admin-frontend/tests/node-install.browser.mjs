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

const discovery = {discovered:true, last_seen_at:1704067200, version:'fixture'}
const base = {type:'vless', host:'node.example.test', port:443, server_port:443, show:true, enabled:true, rate:1, online:0, online_conn:0, is_online:1, available_status:2, group_ids:[], route_ids:[], gfw_check_enabled:false, machine_id:null, machine_traffic_id:21}
const rows = [
  {id:1,name:'在线节点',installation_discovery:discovery,machine_id:21,machine_traffic_id:undefined},
  {id:2,name:'离线节点',is_online:0,available_status:0,online:12,installation_discovery:discovery},
  {id:3,name:'待发现节点',online:5,installation_discovery:{discovered:false,last_seen_at:null,version:null}},
  {id:4,name:'独立节点',type:'snell',is_online:0}, {id:5,name:'旧版节点'},
  {id:6,name:'面板证书节点'}, {id:7,name:'已停用节点',enabled:false},
  {id:8,name:'离线子节点',parent_id:2,is_online:0,installation_discovery:discovery},
  {id:9,name:'待发现子节点',parent_id:2,installation_discovery:{discovered:false,last_seen_at:null,version:null}},
].map(n => ({...base,...n}))
const defaults = {panel_url:'https://panel.example.test',cert_mode:'dns',cert_domain:'',cert_email:'',dns_provider:'cloudflare',cert_file:'',key_file:''}
const command = id => 'printf synthetic-node-' + id
let page
try {
  browser = await chromium.launch({headless:true})
  for (const [width,height,touch] of [[1440,900,false],[390,844,true]]) {
    const ctx = await browser.newContext({viewport:{width,height},hasTouch:touch,isMobile:touch,locale:'zh-CN',serviceWorkers:'block'})
    await ctx.grantPermissions(['clipboard-read','clipboard-write'],{origin})
    await ctx.addInitScript(() => {window.settings={secure_path:'fixture-admin',title:'节点管理'};sessionStorage.setItem('xboard_admin_auth','synthetic-session')})
    const posts = [], writes = new Map()
    let hold, intercept, expected422 = false
    await ctx.routeWebSocket('**/*', s => {errors.push('WebSocket'); s.close()})
    await ctx.route('**/*',async r => {
      const u = new URL(r.request().url()), path = u.pathname
      if (u.origin !== origin || /fixture-secret|synthetic-node/.test(u.href)) {errors.push('unexpected URL'); return r.abort()}
      if (!path.startsWith('/api/')) return r.continue()
      if (path.endsWith('/fixture-admin/server/manage/installCommand') && r.request().method()==='POST' && !u.search) {
        const body = r.request().postDataJSON(); posts.push(body)
        if (intercept) {intercept(); intercept=null; await hold}
        const {id,options,save_certificate}=body; assert.ok([2,3,5,6,7].includes(id))
        if (id===7) return r.fulfill({status:422,json:{message:'Node is disabled.'}})
        const initial = writes.get(id) ?? {...defaults,...(id===5 ? {cert_mode:''} : id===6 ? {cert_mode:'content',panel_url:''} : {})}
        const merged = {...initial,...options}, fields = []
        if (id===3 && !merged.cert_domain) fields.push('cert_domain')
        if (id===3 && options && !save_certificate && (options.cert_domain!==initial.cert_domain || options.dns_env)) fields.push('cert_config')
        if (id===5 && !merged.cert_mode) fields.push('cert_mode')
        if (id===5 && merged.cert_mode==='file' && !save_certificate && (initial.cert_file!==merged.cert_file || initial.key_file!==merged.key_file)) fields.push('cert_config')
        if (!merged.panel_url) fields.push('panel_url')
        const certificate_saved = save_certificate===true && fields.length===0
        if (certificate_saved) writes.set(id,Object.fromEntries(Object.keys(defaults).map(k=>[k,merged[k]])))
        return r.fulfill({json:{data:{node_id:id,agent:'mi-node',command:fields.length?null:command(id),needs_configuration:!!fields.length,fields,defaults:merged,has_saved_dns_env:id===3,certificate_saved}}})
      }
      if (r.request().method()!=='GET' || !['getNodesPaginated','getAllNodes','fetch','getSystemStatus'].includes(path.split('/').at(-1))) {errors.push('unexpected API '+path);return r.abort()}
      const data=/getNodesPaginated|getAllNodes/.test(path)?rows:/getSystemStatus/.test(path)?{}:[]
      return r.fulfill({json:{data,total:Array.isArray(data)?data.length:0}})
    })
    page=await ctx.newPage();page.setDefaultTimeout(7500)
    page.on('console',m=>{if(expected422 && m.type()==='error' && /Failed to load resource.*422/.test(m.text()) && m.location().url.endsWith('/installCommand')) return; if(['warning','error'].includes(m.type())||/fixture-secret/.test(m.text())) errors.push('console '+m.type()+': '+m.text().replace(/fixture-secret/g,'[redacted]'))});page.on('pageerror',e=>errors.push('runtime '+e.name))
    await page.goto(origin+'/assets/admin/#/nodes');console.log('URL',page.url(),width,height)
    const row=name=>page.locator('.el-table__row').filter({has:page.getByRole('button',{name,exact:true})})
    const btn=(scope,name)=>scope.getByRole('button',{name,exact:true})
    const install=name=>btn(row(name),'安装命令'), offline=install('离线节点'), setup=install('待发现节点')
    const dialog=page.getByRole('dialog'), generate=btn(dialog,'生成并复制'), success=page.locator('.el-message--success')
    const snap=async name=>{
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1))
      if(await dialog.isVisible()){const b=await dialog.boundingBox(); assert.ok(b.x>=0 && b.y>=0 && b.x+b.width<=width+1 && b.y+b.height<=height+1)}
      await page.screenshot({path:join(OUTPUT_DIR,width+'-'+name+'.png'),animations:'disabled'})
    }
    assert.equal(await install('离线子节点').count(),0);assert.equal(await install('待发现子节点').count(),0);
    await row('待发现子节点').scrollIntoViewIfNeeded();await snap('children');
    await offline.waitFor();assert.equal(await install('在线节点').count(),0);assert.equal(await install('独立节点').count(),0);assert.equal(await setup.count(),1);assert.equal(await install('旧版节点').count(),1)
    await offline.scrollIntoViewIfNeeded();await snap('nodes')
    let release;hold=new Promise(r=>{release=r});const arrived=new Promise(r=>{intercept=r})
    await offline.click();await arrived;assert.match(await offline.getAttribute('class'),/is-loading/);assert.doesNotMatch(await setup.getAttribute('class'),/is-loading/);release()
    await success.waitFor();assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),command(2));assert.deepEqual(posts.at(-1),{id:2})
    await page.waitForFunction(()=>!document.querySelector('.el-message--success'));await setup.click();await dialog.waitFor();assert.match(await dialog.innerText(),/节点实际服务器/)
    const env=dialog.getByLabel('DNS 凭据',{exact:true}),mode=dialog.getByLabel('证书模式'),domain=dialog.getByLabel('证书域名')
    const save=dialog.getByRole('checkbox',{name:'保存为节点证书配置'}), alert=dialog.getByRole('alert')
    assert.equal(await save.isChecked(),false);assert.deepEqual(posts.at(-1),{id:3});assert.equal(writes.size,0)
    assert.match(await dialog.innerText(),/已有 DNS 凭据/);assert.equal(await env.inputValue(),'')
    await env.fill('FIXTURE=fixture-secret');assert.equal(await env.evaluate(el=>getComputedStyle(el).webkitTextSecurity),'disc')
    await btn(dialog,'显示').click();assert.equal(await env.evaluate(el=>getComputedStyle(el).webkitTextSecurity),'none');await btn(dialog,'隐藏').click();await snap('config');await save.check()
    await btn(dialog,'取消').click();await dialog.waitFor({state:'detached'});await setup.click();await dialog.waitFor();assert.equal(await env.inputValue(),'');assert.equal(await save.isChecked(),false);assert.equal(writes.size,0)
    await mode.selectOption('none');assert.equal(await domain.count(),0);await mode.selectOption('self');await domain.waitFor();await mode.selectOption('http');await dialog.getByLabel('证书邮箱').waitFor()
    await mode.selectOption('file');await dialog.getByLabel('证书路径').waitFor();await dialog.getByLabel('私钥路径').waitFor();await mode.selectOption('dns')
    await generate.click();await dialog.getByRole('alert').waitFor();assert.match(await dialog.getByRole('alert').innerText(),/证书域名/)
    await domain.fill('node.example.test');await generate.click();await alert.filter({hasText:'请勾选“保存为节点证书配置”'}).waitFor()
    assert.deepEqual(posts.at(-1),{id:3,options:{panel_url:defaults.panel_url,cert_mode:'dns',cert_domain:'node.example.test',cert_email:'',dns_provider:'cloudflare'}})
    assert.equal(writes.size,0);assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),command(2));await snap('conflict')
    await dialog.getByLabel('DNS 服务商').selectOption('alidns');await env.fill(['ALI_KEY=fixture-secret=1','ALI_SECRET=synthetic'].join('\n'))
    await save.check();await generate.click();await dialog.waitFor({state:'detached'});assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),command(3))
    assert.deepEqual(posts.at(-1),{id:3,save_certificate:true,options:{panel_url:defaults.panel_url,cert_mode:'dns',cert_domain:'node.example.test',cert_email:'',dns_provider:'alidns',dns_env:{ALI_KEY:'fixture-secret=1',ALI_SECRET:'synthetic'}}})
    assert.equal(writes.size,1);await success.filter({hasText:'配置已保存'}).waitFor()
    await install('面板证书节点').click();await dialog.waitFor();assert.equal(await mode.inputValue(),'content');assert.match(await dialog.innerText(),/将使用面板已存的证书和私钥/)
    assert.equal(await dialog.locator('textarea').count(),0);assert.equal(await dialog.locator('input:not([type=checkbox])').count(),1)
    await dialog.getByLabel('面板地址').fill(defaults.panel_url);await generate.click();await dialog.waitFor({state:'detached'})
    assert.deepEqual(posts.at(-1),{id:6,options:{panel_url:defaults.panel_url,cert_mode:'content'}});assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),command(6))
    assert.equal(await page.evaluate(()=>/fixture-secret|synthetic-node/.test(JSON.stringify([localStorage,sessionStorage,location.href]))),false)
    // Keep an independent read handle to verify that the legacy path really copied.
    await page.evaluate(()=>{window.readFixtureClipboard=navigator.clipboard.readText.bind(navigator.clipboard);Object.defineProperty(navigator,'clipboard',{value:undefined,configurable:true})})
    await offline.click();await page.waitForFunction(expected=>window.readFixtureClipboard().then(text=>text===expected),command(2));assert.equal(await dialog.count(),0)
    await page.waitForFunction(()=>!document.querySelector('.el-message--success'))
    await page.evaluate(()=>{document.execCommand=()=>false});await offline.click();await dialog.waitFor();assert.equal(await success.count(),0)
    const manual=dialog.getByLabel('待复制的安装命令');assert.equal(await manual.inputValue(),command(2));await btn(dialog,'选中命令').click();assert.ok(await manual.evaluate(el=>el.selectionStart===0 && el.selectionEnd===el.value.length));await snap('manual-unsaved');assert.doesNotMatch(await dialog.getByRole('status').innerText(),/配置已保存/)
    await btn(dialog,'关闭').last().click();await dialog.waitFor({state:'detached'});assert.equal(await page.locator('textarea').evaluateAll(els=>els.some(el=>el.value.includes('synthetic-node'))),false)
    await install('旧版节点').click();await dialog.waitFor();assert.equal(await mode.inputValue(),'');assert.match(await mode.locator('option:checked').innerText(),/请选择/)
    assert.equal(await mode.locator('option[value="content"]').count(),0);await mode.selectOption('file');assert.match(await dialog.innerText(),/新路径需勾选保存/)
    await dialog.getByLabel('证书路径').fill('/fixture/fullchain.pem');await dialog.getByLabel('私钥路径').fill('/fixture/key.pem');await generate.click()
    await alert.filter({hasText:'请勾选“保存为节点证书配置”'}).waitFor();assert.equal(writes.has(5),false);assert.equal('save_certificate' in posts.at(-1),false)
    await save.check();await generate.click();await manual.waitFor();assert.equal(await manual.inputValue(),command(5));assert.equal(await success.count(),0)
    assert.match(await dialog.getByRole('status').innerText(),/配置已保存。未能自动复制.*手动复制/)
    assert.deepEqual(posts.at(-1),{id:5,options:{panel_url:defaults.panel_url,cert_mode:'file',cert_file:'/fixture/fullchain.pem',key_file:'/fixture/key.pem'},save_certificate:true});assert.equal(writes.size,2)
    await btn(dialog,'选中命令').click();assert.ok(await manual.evaluate(el=>el.selectionStart===0 && el.selectionEnd===el.value.length));await snap('manual')
    await btn(dialog,'关闭').last().click();await dialog.waitFor({state:'detached'});assert.equal(await page.locator('textarea').evaluateAll(els=>els.some(el=>el.value.includes('synthetic-node'))),false)
    await setup.click();await manual.waitFor();assert.deepEqual(posts.at(-1),{id:3});assert.equal(await manual.inputValue(),command(3));assert.doesNotMatch(await dialog.getByRole('status').innerText(),/配置已保存/)
    await btn(dialog,'关闭').last().click();await dialog.waitFor({state:'detached'})
    expected422=true;await install('已停用节点').click();await page.locator('.el-message--error').filter({hasText:'获取安装命令失败'}).waitFor();expected422=false
    assert.equal(await success.count(),0);assert.equal(await dialog.count(),0);assert.equal(writes.has(7),false)
    await page.locator('.el-message--error').filter({hasText:'获取安装命令失败'}).waitFor({state:'hidden'});
    const trigger=btn(row('离线节点'),'离线节点');await trigger.scrollIntoViewIfNeeded();if(touch)await trigger.tap();else await trigger.hover()
    const pop=page.locator('.node-traffic-popover:visible');await pop.waitFor();const machine=btn(pop,'机器实际流量'),proxy=btn(pop,'代理流量')
    assert.equal(await machine.getAttribute('aria-pressed'),'true');assert.match(await pop.innerText(),/机器 #21/);await pop.evaluate(async el=>{await Promise.all(el.getAnimations({subtree:true}).map(animation=>animation.finished.catch(()=>{})))});await snap('machine');if(touch)await proxy.tap();else await proxy.click();assert.equal(await proxy.getAttribute('aria-pressed'),'true');await pop.getByRole('table',{name:'代理流量统计'}).waitFor();await snap('traffic')
    if(touch)await machine.tap();else await machine.click();assert.equal(await machine.getAttribute('aria-pressed'),'true');assert.deepEqual(errors,[])
    console.log('PASS',width,'visibility, clipboard, loading, certificate modes, opt-in certificate save, conflicts, file and content, ephemeral DNS, cancel, saved manual copy, disabled 422, traffic, console and network');await ctx.close()
  }
} catch(e) {console.error('DIAGNOSTICS',errors);if(page&&!page.isClosed())await page.screenshot({path:join(OUTPUT_DIR,'failure.png')});throw e} finally {await browser?.close();await new Promise(r=>server.close(r))}
