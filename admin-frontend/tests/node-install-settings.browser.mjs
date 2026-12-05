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

const fixedPanel = 'http://192.0.2.10:7001'
const tlsDomain = 'mka008.example.test'
let page
try {
  browser = await chromium.launch({headless:true})
  for (const [width,height] of [[1440,1000],[390,844]]) {
    const ctx = await browser.newContext({viewport:{width,height},locale:'zh-CN',serviceWorkers:'block'})
    await ctx.grantPermissions(['clipboard-read','clipboard-write'],{origin})
    await ctx.addInitScript(() => {sessionStorage.setItem('xboard_admin_auth','synthetic-session')})
    let settings = {node_install_panel_url:null,node_install_dns_provider:'',node_install_cf_api_token:null,node_install_ali_access_key_id:null,node_install_ali_access_key_secret:null,server_bandwidth_check_interval:3600,server_bandwidth_check_threshold_mbps:8}
    const saves = [], installs = []
    const command = "bash <(curl -fsSL https://example.test/install.sh) -a '"+fixedPanel+"' -t 'synthetic-node-token' -n '342' --cert-domain '"+tlsDomain+"' --cert-mode dns --cert-dns-env 'CF_API_TOKEN=fixture-dns-token' --cert-dns-provider cloudflare"
    const base = {type:'anytls',host:'192.0.2.12',port:443,server_port:443,show:true,enabled:true,rate:1,online:0,online_conn:0,is_online:0,available_status:0,group_ids:[],route_ids:[],gfw_check_enabled:false,protocol_settings:{tls:{server_name:tlsDomain}}}
    const rows = [{...base,id:342,name:'自动识别域名节点'},{...base,id:343,name:'待同步证书节点'}]
    await ctx.routeWebSocket('**/*', socket => {errors.push('unexpected websocket');socket.close()})
    await ctx.route('**/*', async route => {
      const req=route.request(), url=new URL(req.url()), path=url.pathname
      if(url.origin!==origin){errors.push('external request');return route.abort()}
      if(!path.startsWith('/api/'))return route.continue()
      if(!path.startsWith('/api/v2/fixture-admin/')){errors.push('missing admin API prefix: '+path);return route.fulfill({status:404,json:{message:'Admin prefix missing'}})}
      const reply = data => route.fulfill({json:{data}})
      if(path.endsWith('/config/fetch'))return reply({server:settings})
      if(path.endsWith('/config/save')&&req.method()==='POST'){
        const data=req.postDataJSON();saves.push(data);settings={...settings,...data};return reply(true)
      }
      if(path.endsWith('/server/manage/installCommand')&&req.method()==='POST'){
        const data=req.postDataJSON();installs.push(data)
        const pending=data.id===343&&!data.save_certificate
        return reply({node_id:data.id,agent:'mi-node',command:pending?null:command,needs_configuration:pending,certificate_saved:!!data.save_certificate,fields:pending?['cert_config']:[],defaults:{panel_url:settings.node_install_panel_url,cert_mode:'dns',cert_domain:tlsDomain,cert_email:'',dns_provider:settings.node_install_dns_provider,cert_file:'',key_file:''},has_saved_dns_env:true,dns_env_source:'global'})
      }
      if(req.method()!=='GET'){errors.push('unexpected mutation '+path);return route.abort()}
      if(/getNodesPaginated|getAllNodes/.test(path))return route.fulfill({json:{data:rows,total:rows.length}})
      if(path.endsWith('/connection'))return reply({configured:false,token_present:false,url:null})
      if(path.endsWith('/getSystemStatus'))return reply({})
      if(path.endsWith('/fetch'))return reply([])
      errors.push('unexpected API '+path);return route.abort()
    })
    page=await ctx.newPage();page.setDefaultTimeout(10000)
    page.on('pageerror',e=>errors.push(e.message))
    page.on('console',m=>{if(['error','warning'].includes(m.type()))errors.push(m.type()+': '+m.text())})
    const snap=async name=>{
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1))
      await page.screenshot({path:join(OUTPUT_DIR,width+'-'+name+'.png'),animations:'disabled'})
    }
    await page.goto(origin+'/assets/admin/#/system/config')
    const section=page.locator('article').filter({has:page.getByRole('heading',{name:'节点配置',exact:true})})
    const panel=section.getByLabel('固定安装面板地址',{exact:true}),token=section.getByLabel('Cloudflare API Token',{exact:true}),provider=section.locator('.el-form-item').filter({has:page.locator('.el-form-item__label').filter({hasText:'默认 DNS 验证服务商'})}).locator('.el-select')
    await panel.waitFor();await panel.fill(fixedPanel)
    await provider.click();await page.getByRole('option',{name:'Cloudflare',exact:true}).click()
    await token.fill('fixture-dns-token');assert.equal(await token.getAttribute('type'),'password')
    await section.getByLabel('阿里云 AccessKey ID',{exact:true}).fill('fixture-ali-id')
    await section.getByLabel('阿里云 AccessKey Secret',{exact:true}).fill('fixture-ali-secret')
    await panel.scrollIntoViewIfNeeded();await snap('install-settings')
    await page.getByRole('button',{name:'保存配置',exact:true}).click()
    await page.locator('.el-message--success').filter({hasText:'系统配置已保存'}).waitFor()
    assert.equal(saves.length,1);assert.equal(saves[0].node_install_panel_url,fixedPanel);assert.equal(saves[0].node_install_dns_provider,'cloudflare');assert.equal(saves[0].node_install_cf_api_token,'fixture-dns-token')
    await page.getByRole('button',{name:'重新拉取',exact:true}).click()
    await panel.waitFor();assert.equal(await panel.inputValue(),fixedPanel);assert.equal(await token.inputValue(),'fixture-dns-token');assert.equal(await token.getAttribute('type'),'password')
    await provider.click();await page.getByRole('option',{name:'阿里云 DNS',exact:true}).click()
    await page.getByRole('button',{name:'保存配置',exact:true}).click()
    await page.waitForFunction(()=>document.querySelector('.config-status')?.textContent.includes('已与服务端同步'))
    assert.equal(saves.at(-1).node_install_dns_provider,'alidns');assert.equal(saves.at(-1).node_install_ali_access_key_secret,'fixture-ali-secret')
    await provider.click();await page.getByRole('option',{name:'Cloudflare',exact:true}).click()
    await page.getByRole('button',{name:'保存配置',exact:true}).click()
    await page.waitForFunction(()=>document.querySelector('.config-status')?.textContent.includes('已与服务端同步'))
    await page.goto(origin+'/assets/admin/#/nodes')
    const row=name=>page.locator('.el-table__row').filter({has:page.getByRole('button',{name,exact:true})})
    await row('自动识别域名节点').getByRole('button',{name:'安装命令',exact:true}).click()
    await page.waitForFunction(expected=>navigator.clipboard.readText().then(text=>text===expected),command)
    assert.deepEqual(installs.at(-1),{id:342});assert.equal(await page.getByRole('dialog').count(),0)
    await row('待同步证书节点').getByRole('button',{name:'安装命令',exact:true}).click()
    const dialog=page.getByRole('dialog');await dialog.waitFor()
    assert.equal(await dialog.getByLabel('证书域名').inputValue(),tlsDomain)
    assert.equal(await dialog.getByLabel('面板地址').inputValue(),fixedPanel)
    assert.equal(await dialog.getByLabel('DNS 凭据',{exact:true}).inputValue(),'')
    assert.match(await dialog.innerText(),/已配置全局 DNS 凭据/)
    const bounds=await dialog.boundingBox();assert.ok(bounds.x>=0&&bounds.x+bounds.width<=width+1&&bounds.y+bounds.height<=height+1)
    await snap('detected-domain')
    await dialog.getByLabel('DNS 服务商').selectOption('alidns')
    assert.doesNotMatch(await dialog.innerText(),/已配置全局 DNS 凭据/)
    await dialog.getByLabel('DNS 服务商').selectOption('cloudflare')
    await dialog.getByRole('checkbox',{name:'保存为节点证书配置'}).check()
    await dialog.getByRole('button',{name:'生成并复制',exact:true}).click();await dialog.waitFor({state:'detached'})
    assert.deepEqual(installs.at(-1),{id:343,save_certificate:true,options:{panel_url:fixedPanel,cert_mode:'dns',cert_domain:tlsDomain,cert_email:'',dns_provider:'cloudflare'}})
    assert.equal(await page.evaluate(()=>/fixture-dns-token|fixture-ali-secret/.test(JSON.stringify([localStorage,sessionStorage,location.href]))),false)
    assert.deepEqual(errors,[])
    console.log('PASS',width,'settings save/reload, provider selection, masked credentials, detected domain, fixed panel, global credentials, certificate save and clipboard; URL',page.url())
    await ctx.close()
  }
} catch(error){if(page&&!page.isClosed())await page.screenshot({path:join(OUTPUT_DIR,'failure.png')});console.error('DIAGNOSTICS',errors);throw error}
finally{await browser?.close();await new Promise(done=>server.close(done))}
