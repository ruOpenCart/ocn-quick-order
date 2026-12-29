// Disposable OpenCart demo only. See preflight-1.16.0.md for prerequisites.
const {chromium}=require('playwright'),fs=require('fs'),assert=require('node:assert/strict')
;(async()=>{
 const port=+process.argv[2],lang=process.argv[3]||'ru-ru',root='http://127.0.0.1:'+port+'/',second='http://127.0.0.1:'+(port+8)+'/',a=root+'admin/index.php?route=',b=await chromium.launch({channel:'chrome',args:['--no-proxy-server']})
 try{
 assert([21030,21040,21050].includes(port) && process.argv[4]==='--disposable' && process.env.QO_TEST_PASSWORD)
 const ctx=await b.newContext({viewport:{width:lang==='ru-ru'?1440:320,height:970}})
 ctx.setDefaultTimeout(25000)
 await ctx.route('**/*',r=>[root,second].some(url=>r.request().url().startsWith(url))?r.continue():r.abort())
 const req=ctx.request,pass=process.env.QO_TEST_PASSWORD
 const p=await ctx.newPage(),s=await ctx.newPage(),path=a+'extension/ocn_quick_order/module/quick_order'
 let token
 const url=(action='',id=0)=>path+action+'&store_id='+id+'&user_token='+token
 const tab=key=>p.click('#quick_order-tab-'+key)
 const edit=async(id=0,language=lang)=>{
 if(!token){
 const html=await(await req.get(a+'common/login')).text()
 const login=await(await req.post(a+'common/login.login&login_token='+html.match(/login_token=(\w+)/)[1],{form:{username:'admin',password:pass}})).json()
 token=login.redirect.match(/user_token=(\w+)/)[1]
 }
 await ctx.addCookies([{url:root+'admin/',name:'language',value:language}])
 await p.goto(url('',id));await tab('appearance')
 assert((await p.locator('body').innerText()).includes(language==='ru-ru'?'на свой страх и риск':'at your own risk'))
 }
 const save=async()=>{const response=p.waitForResponse(r=>r.url().includes('quick_order.save'));await p.click('[form="form-quick_order"].btn-outline-primary');const result=await(await response).json();assert(result.success,JSON.stringify(Object.keys(result.error||{})));await p.waitForSelector('#form-quick_order[aria-busy]',{state:'detached'})}
 const go=(r,base=root,language=lang)=>s.goto(base+'index.php?language='+language+'&route='+r)
 const card=(id,base=root,language=lang)=>go('product/product&product_id='+id,base,language)
 const open=s.locator('#ocn-quick-order-open')


 await edit()
 await tab('fields')
 const field=p.locator('[data-extra=extra_1]')
 await field.locator('[data-flag=enabled]').check()
 await field.locator('[data-flag=required]').check()
 await field.locator('[data-caption=ru-ru]').fill('Город')
 await field.locator('[data-caption=en-gb]').fill('City')
 await field.locator('[type=number]').fill('1')
 await save()

 await card(40)
 await open.click()
 await s.waitForSelector('#button-qo-submit:enabled')
 assert((await s.locator('label[for=input-qo-extra_1]').innerText()).includes(lang==='ru-ru'?'Город':'City'))
 await s.fill('#input-qo-name','Demo')
 await s.fill('#input-qo-telephone','2025550189')
 await s.check('#input-qo-agree')
 await s.fill('#input-qo-extra_1','Example')
 const block=async r=>{
 const body=r.request().postData()
 assert(body.includes('Example'))
 await r.continue({postData:body.replace('Example','')})
 }
 await s.route('**/*quick_order.submit*',block,{times:1})
 const send=async()=>{
 const res=s.waitForResponse(r=>r.url().includes('quick_order.submit'))
 await s.click('#button-qo-submit')
 return (await res).json()
 }
 const bad=await send()
 assert(bad.error?.extra_1,JSON.stringify(Object.keys(bad.error||{})))
 await s.fill('#input-qo-extra_1','Sample')
 assert.equal((await send()).order_id,1)
 console.log(port,'fields OK')
 await tab('journal')
 const row=p.locator('[data-journal-rows] tr').first()
 await row.waitFor()
 const date=(await row.locator('td').nth(1).innerText()).slice(0,10)
 const read=async(store,form)=>await(await req.post(url('.calls',store),{form})).json()
 const before=await read(0,{order:1})
 assert(before.managers?.[1],JSON.stringify(Object.keys(before)))
 assert((await read(77,{order:1})).error)
 assert((await read(0,{order:1,save:1,manager:999999,revision:0,outcome:'open',note:'Test'})).error)
 await p.fill('#journal-from',date)
 await p.fill('#journal-to',date)
 const filtered=p.waitForResponse(r=>r.url().includes('quick_order.journal'))
 await p.click('button[form=form-quick_order-journal][type=submit]')
 await filtered
 await p.locator('[data-trend] summary').click()
 await p.waitForSelector('[data-trend] tbody tr:nth-child(3)')
 const dl=p.waitForEvent('download')
 await p.click('[data-export]')
 const csv=fs.readFileSync(await (await dl).path(),'utf8')
 assert(csv.includes('"product";"1";"created";"disabled"')&&!csv.includes('202555')&&!csv.includes('Sample'))
 console.log(port,'chart and csv OK')
 await row.locator('td:nth-child(5) button').click()
 await p.waitForSelector('[data-call-editor]:visible')
 await p.selectOption('[data-owner]','1')
 await p.selectOption('[data-outcome]','later')
 await p.fill('[data-note]','Demo')
 await p.fill('[data-due]','2020-05-01T14:00')
 const commit=async()=>{
 const result=p.waitForResponse(r=>r.url().includes('quick_order.calls')&&r.request().postData().includes('save=1'))
 await p.click('[data-call-save]')
 const data=await(await result).json()
 assert(!data.error,data.error)
 await p.waitForSelector('[data-call-editor]',{state:'hidden'})
 return data
 }
 let data=await commit()
 assert.equal(data.overdue,1)
 assert(await row.isVisible())
 assert(await p.locator('[data-trend] tbody tr').first().isVisible())
 assert.equal(data.current.note,'Demo')
 assert.equal(data.current.due,'2020-05-01T14:00')
 assert.equal(data.current.due_utc,'2020-05-01 11:00:00')
 assert((await read(0,{order:1,save:1,revision:0,manager:1,note:'stale',outcome:'open'})).error)
 await p.click('[data-agenda] button')
 await p.fill('[data-due]','2035-05-01T14:00')
 data=await commit()
 assert.equal(data.overdue,0)
 assert.equal(data.rows[0].late,false)

 await p.click('[data-agenda] button')
 await p.selectOption('[data-outcome]','done')
 data=await commit()
 assert.equal(data.current.due_utc,null)
 assert(!data.rows[0].when)
 console.log(port,'calls, timezone, store, conflict, reschedule, complete OK')
 }finally{await b.close()}
})().catch(e=>{console.error(e.message.replace(/token=\w+/g,'*').slice(0,165),e.stack.split('\n').filter(l=>l.includes('.cjs:')).pop());process.exitCode=1})
