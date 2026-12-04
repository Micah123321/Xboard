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

const bytes = (upload,download,estimated=false,partial=false) => ({upload,download,total:upload+download,estimated,partial})
const stats={started_at:1704067200,sampled_at:1704196800,today:bytes(0,0),yesterday:bytes(1024,2048,true,true),month:null,total:bytes(16384,8192,false,true)}
const base={type:'vless',host:'node.invalid',port:443,server_port:443,show:true,enabled:true,rate:1,online:0,online_conn:0,is_online:1,available_status:2,group_ids:[],route_ids:[],gfw_check_enabled:false,machine_id:300,machine_traffic_stats:stats,traffic_stats:{today:bytes(400,500),yesterday:bytes(200,300),month:bytes(700,800),total:bytes(1024,2500)},traffic_limit_enabled:true,transfer_enable:10737418240,u:1073741824,d:1073741824}
const fixtures=[{id:41,name:'东京 A'},{id:42,name:'东京 B',traffic_stats:{...base.traffic_stats,today:bytes(11,22)}},{id:43,name:'新加坡',machine_id:null,machine_traffic_stats:null},{id:44,name:'法兰克福',machine_traffic_stats:null},{id:45,name:'伦敦',machine_traffic_stats:{...stats,today:null,yesterday:null,month:null,total:null}}].map(x=>({...base,...x}))
let page
try {
 browser=await chromium.launch({headless:true})
 const url=origin+'/assets/admin/#/nodes';console.log('URL',url)
 for(const [width,height,touch] of [[1440,900,false],[390,640,true]]){
 const ctx=await browser.newContext({viewport:{width,height},hasTouch:touch,isMobile:touch,locale:'zh-CN',timezoneId:'UTC',serviceWorkers:'block'})
 await ctx.addInitScript(()=>{window.settings={secure_path:'fixture-admin',title:'节点管理'};sessionStorage.setItem('xboard_admin_auth','synthetic-local')})
 await ctx.routeWebSocket('**/*',s=>{errors.push('websocket');s.close()})
 await ctx.route('**/*',async r=>{const u=new URL(r.request().url());if(u.origin!==origin){errors.push('external '+u.origin);return r.abort()}if(!u.pathname.startsWith('/api/'))return r.continue();const path=u.pathname;if(!/get|fetch|list/i.test(path)){errors.push('unexpected api '+path);return r.abort()}const data=/getAllNodes|getNodesPaginated/.test(path)?fixtures:/getSystemStatus/.test(path)?{}:[];return r.fulfill({json:{data,total:Array.isArray(data)?data.length:0}})})
 page=await ctx.newPage();page.setDefaultTimeout(6500);page.on('console',m=>{if(m.type()==='error'||m.type()==='warning')errors.push(m.type()+' '+m.text())});page.on('pageerror',e=>errors.push(e.message));await page.goto(url)
 const pop=page.locator('.node-traffic-popover:visible'),card=pop.locator('.node-traffic-card'),table=card.locator('.traffic-periods');const button=t=>card.getByRole('button',{name:t,exact:true});const snap=async name=>{await page.screenshot({path:join(artifacts,name+'.png'),animations:'disabled'})}
 const open=async name=>{const trigger=page.getByRole('button',{name,exact:true});await trigger.scrollIntoViewIfNeeded();if(touch){await trigger.tap()}else{await trigger.hover()};await pop.waitFor();await page.waitForTimeout(350);assert.equal(await button('机器实际流量').getAttribute('aria-pressed'),'true');assert.equal(await card.locator('.node-traffic-card__header strong').innerText(),name)}
 const close=async()=>{if(touch){await page.touchscreen.tap(2,2)}else{await page.mouse.move(2,2)};await pop.waitFor({state:'hidden'})}
 const select=async label=>{if(touch)await button(label).tap();else await button(label).click();await page.waitForTimeout(420);assert.equal(await button(label).getAttribute('aria-pressed'),'true');assert.equal(await pop.count(),1)}
 const bounds=async()=>{const box=await pop.boundingBox();console.log('BOUNDS',width,JSON.stringify(box));assert.ok(box.x>=-1 && box.y>=-1 && box.x+box.width<=width+1 && box.y+box.height<=height+1);assert.ok(await card.evaluate(el=>el.scrollWidth<=el.clientWidth+1));assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1))}
 await open('东京 A');if(!touch){await card.hover();await page.waitForTimeout(500)}await bounds();let text=await card.innerText();for(const term of ['机器 #300','同机节点共享','统计始于','最近采样','2024','出站','入站','合计'])assert.ok(text.includes(term),term);assert.doesNotMatch(text,/月额度/)
 const row=async i=>table.locator('tbody tr').nth(i).locator('td').allInnerTexts();assert.deepEqual(await row(0),['0 B','0 B','0 B']);assert.deepEqual(await row(1),['1.00 KB','2.00 KB','3.00 KB']);assert.deepEqual(await row(2),['—','—','—']);assert.deepEqual(await row(3),['16.00 KB','8.00 KB','24.00 KB']);assert.match(await table.locator('tbody tr').nth(1).innerText(),/估算 · 部分缺测/);await snap(touch?'mobile-machine':'desktop-machine');await select('代理流量');await bounds();text=await card.innerText();assert.match(text,/代理月额度/);assert.match(text,/2 GiB \/ 10 GiB/);assert.doesNotMatch(text,/同机节点共享|统计始于|部分缺测/);assert.deepEqual(await row(0),['400 B','500 B','900 B']);await snap(touch?'mobile-proxy':'desktop-proxy');if(touch){const y=await card.evaluate(el=>{el.scrollTop=el.scrollHeight;return el.scrollTop});assert.ok(y>0);await snap('mobile-scrolled')};await select('机器实际流量');assert.deepEqual(await row(0),['0 B','0 B','0 B']);await select('代理流量');await close()
 if(!touch){for(const f of fixtures.slice(1)){await open(f.name);const s=await card.innerText();if(f.id===42){assert.deepEqual(await row(3),['16.00 KB','8.00 KB','24.00 KB']);await select('代理流量');assert.deepEqual(await row(0),['11 B','22 B','33 B'])}if(f.id===43){assert.match(s,/未绑定/);assert.equal(await table.count(),0);await snap('unbound')}if(f.id===44){assert.match(s,/尚未上报/);assert.equal(await table.count(),0);await snap('unreported')}if(f.id===45){assert.match(s,/暂无可比较采样/);assert.deepEqual(await row(0),['—','—','—']);await snap('baseline')}await close()}}
 await ctx.close();console.log('PASS',width,height,touch?'touch':'hover')}
 assert.deepEqual(errors,[]);console.log('PASS no console warnings/errors, page errors or external requests')
} catch(e){console.log('ERRORS',errors);if(page&&!page.isClosed())await page.screenshot({path:join(artifacts,'failure.png')});throw e} finally{await browser?.close();await new Promise(r=>server.close(r))}

