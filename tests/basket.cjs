const {chromium}=require('playwright'),assert=require('node:assert/strict')
// Clean disposable vanilla store, cart enabled, products 35/40 and a tier price of 77 from three units.
assert.equal(process.argv[2],'--disposable')
;(async()=>{
const url='http://127.0.0.1:21030/',route=r=>url+'index.php?language=en-gb&route='+r
const b=await chromium.launch({channel:'chrome',args:['--no-proxy-server']})
try{
const c=await b.newContext({viewport:{width:390,height:850}})
await c.route('**/*',r=>r.request().url().startsWith(url)?r.continue():r.abort())
const s=await c.newPage();s.setDefaultTimeout(9500)
s.on('pageerror',e=>console.log(e.message.slice(0,65)))
const add=async(product_id,quantity,options={})=>{
 const r=await c.request.post(route('checkout/cart.add'),{form:{product_id,quantity,...options}})
 const x=await r.json();assert(x.success,JSON.stringify(x.error))}
await s.goto(route('common/home'))
await add(40,2)
await add(35,1,{'option[224]':13})
async function start(expected){
 await s.goto(route('checkout/cart'))
 console.log('cart',await s.locator('#shopping-cart').count(),await s.locator('[data-basket]').count(),await s.locator('[data-order-cart]').count())
 const form=s.waitForResponse(r=>r.url().includes('quick_order.form'))
 await s.click('[data-order-cart]')
 const x=await(await form).json();assert(x.html,x.error)
 await s.waitForSelector('#button-qo-submit:enabled')
 assert.match(await s.innerText('[data-qo-options]'),/Medium/)
 assert.equal(await s.innerText('[data-qo-total]'),expected)
 await s.fill('#input-qo-name','Demo');await s.fill('#input-qo-telephone','2025550196');await s.check('#input-qo-agree')
}
const submit=async()=>{const r=s.waitForResponse(r=>r.url().includes('quick_order.submit'));await s.click('#button-qo-submit');return r}
await start('$378.40')
await add(40,1)
const stale=await(await submit()).json()
assert(stale.error&&!stale.order_id)
await start('$413.20')
const response=await submit(),data=await response.json()
assert(data.order_id,JSON.stringify(data.error))
const request=response.request()
const repeat=await c.request.post(request.url(),{data:request.postDataBuffer(),headers:{'content-type':request.headers()['content-type']}})
assert.equal((await repeat.json()).order_id,data.order_id)
console.log('changed cart refused and preserved, submitted, replay OK')
}finally{await b.close()}
})().catch(e=>{console.error(e.message.slice(0,215),e.stack.split('\n').filter(l=>l.includes('.cjs:')).pop());process.exitCode=1})
