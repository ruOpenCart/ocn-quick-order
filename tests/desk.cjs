const {chromium}=require('playwright'),assert=require('node:assert/strict')
// Only run on a fresh disposable Quick Order vanilla fixture with an empty order table.
assert.equal(process.argv[2], '21030')
assert.equal(process.argv[4], '--disposable')
assert.ok(process.env.QO_TEST_PASSWORD)
;(async()=>{
 const port=+process.argv[2],lang=process.argv[3]||'ru-ru',root='http://127.0.0.1:'+port+'/',second='http://127.0.0.1:'+(port+8)+'/',a=root+'admin/index.php?route=',b=await chromium.launch({channel:'chrome',args:['--no-proxy-server']})
 try{
 const ctx=await b.newContext({viewport:{width:lang==='ru-ru'?1440:320,height:970}})
 ctx.setDefaultTimeout(85000)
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


 p.on('pageerror',e=>console.log('admin js',e.message.slice(0,120)))
 s.on('pageerror',e=>console.log('shop js',e.message.slice(0,120)))
 await edit()
 await tab('flow')
 const flow=k=>p.locator('[name="module_quick_order_flow['+k+']"]')
 await flow('assign').check()
 await p.locator('[name="module_quick_order_flow[pool][]"][value="1"]').check()
 for (const k of ['crm','email','telegram','utm','ga4'])await flow(k).check()
 await flow('counter').fill('12345')
 await flow('ru-ru').fill('Спасибо за заявку!')
 await flow('en-gb').fill('Thank you!')
 await tab('fields')
 for(const [id,kind] of [['1','select'],['2','radio'],['3','checkbox'],['4','text']]){
  const field=p.locator('[data-extra=extra_'+id+']')
  await field.locator('[data-flag=enabled]').check()
  await field.locator('[data-flag=required]').check()
  await field.locator('[data-caption=ru-ru]').fill(['','Доставка','Когда','Подтвердить','Индекс'][id])
  await field.locator('[data-caption=en-gb]').fill(['','Delivery','When','Confirm','Postal code'][id])
  await field.locator('[data-kind]').selectOption(kind)
  if (+id<3){
   await field.locator('textarea').first().fill(id==='1'?'Курьер\nСамовывоз':'Сегодня\nЗавтра')
   await field.locator('textarea').last().fill(id==='1'?'Courier\nPickup':'Today\nTomorrow')
  }
  if(id==='4'){
   await field.locator('[data-mask-box] input').fill('###-###')
   await field.locator('[data-depends]').selectOption('extra_1')
   await field.locator('[data-when-box] input').fill('1')
  }
 }
 await save()
 console.log('save OK')
 await s.addInitScript(()=>{window.record=[];window.gtag=(...a)=>record.push(a);window.ym=(...a)=>record.push(a)})
 await card('40&utm_source=demo&utm_medium=email')
 await open.click()
 await s.waitForSelector('#button-qo-submit:enabled')
 await s.fill('#input-qo-name','Demo')
 await s.fill('#input-qo-telephone','2025550189')
 assert(await s.locator('#input-qo-extra_4').isHidden())
 await s.selectOption('#input-qo-extra_1','1')
 await s.check('[name=extra_2][value="2"]')
 await s.check('#input-qo-extra_3')
 await s.fill('#input-qo-extra_4','123456')
 assert.equal(await s.inputValue('#input-qo-extra_4'),'123-456')
 await s.check('[data-metrics]')
 await s.check('#input-qo-agree')
 const post=async()=>{
 const result=s.waitForResponse(r=>r.url().includes('quick_order.submit'))
 await s.click('#button-qo-submit')
 return result
 }
 await s.route('**/*quick_order.submit*',r=>r.continue({postData:r.request().postData().replace('123-456','A23-456')}),{times:1})
 const bad=await(await post()).json()
 assert(bad.error?.extra_4,JSON.stringify(Object.keys(bad.error||{})))
 await s.selectOption('#input-qo-extra_1','2')
 assert(await s.locator('#input-qo-extra_4').isHidden())
 const response=await post()
 const created=await response.json()
 assert.equal(created.order_id,1,JSON.stringify(Object.keys(created.error||{})))
 await s.waitForSelector('[data-qo-success]:visible')
 assert.equal(await s.innerText('[data-qo-success] p'),lang==='ru-ru'?'Спасибо за заявку!':'Thank you!')
 assert.equal((await s.evaluate(()=>record)).length,2)
 const r=response.request()
 const replay=await(await req.post(r.url(),{data:r.postDataBuffer(),headers:{'content-type':r.headers()['content-type']}})).json()
 assert.equal(replay.order_id,1);assert(!replay.metrics)
 console.log('choices, mask, conditions, success, metrics, replay OK')
 await tab('flow')
 await p.click('#quick_order-flow a')
 await p.waitForSelector('#qo-desk')
 assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1))
 assert(await p.locator('#menu-quick-orders').count())
 await p.waitForSelector('[data-edit="1"]')
 assert((await p.innerText('[data-batch]')).includes('admin'))
 await p.click('[data-batch] summary')
 assert.equal(await p.innerText('[data-batch] details div:first-of-type'),'source · demo')
 await p.click('[data-batch] summary')
 await p.click('[data-edit="1"]')
 await p.fill('[data-call] [name=note]','Demo')
 await p.selectOption('[data-call] [name=outcome]','later')
 await p.fill('[data-call] [name=due]','2035-01-10T16:00')
 const wait=()=>p.waitForEvent('load')
 await Promise.all([wait(),p.click('[data-call] button:not([type])')])
 await p.waitForSelector('[data-edit="1"]')
 await p.check('[data-all]')
 await p.selectOption('[data-batch] select[name=action]','done')
 p.once('dialog',d=>d.accept())
 await Promise.all([wait(),p.click('[data-batch] button:not([type])')])
 await p.waitForSelector('[data-edit="1"]')
 await p.selectOption('[name=state]','done')
 await Promise.all([wait(),p.click('#qo-desk form[method=get] button')])
 await p.waitForSelector('[data-edit="1"]')
 console.log('desk assignments, calendar, bulk, filter OK')
 }finally{await b.close()}
})().catch(e=>{console.error(e.message.replace(/token=\w+/g,'*').slice(0,183),e.stack.split('\n').filter(l=>l.includes('.cjs:')).pop());process.exitCode=1})
