// Shipped storefront dialog in Chromium. Quote responses are local fixtures.
const { chromium } = require('playwright')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const root = path.resolve(__dirname,'../ocn_quick_order.ocmod')
const render = String.raw`
require $argv[1].'/system/storage/vendor/autoload.php';
require $argv[2].'/catalog/language/'.$argv[3].'/module/quick_order.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($argv[2]),['autoescape'=>false]);
echo $twig->render('catalog/view/template/module/quick_order.twig',[
 'product_id'=>1,'minimum'=>1,'maximum'=>5,'token'=>'test','submit'=>'/submit','quote'=>'/quote','countries'=>[1=>'Demo'],
 'fields'=>['name'=>['value'=>'Demo','required'=>true],'telephone'=>['value'=>'123456789','required'=>true]]
]+$_);`
;(async()=>{
 const browser=await chromium.launch({channel:'chrome'})
 try {
  for (const lang of ['ru-ru','en-gb']) {
   const page=await browser.newPage({viewport:{width:lang==='ru-ru'?320:1280,height:850}})
   page.setDefaultTimeout(6000)
   const errors=[]
   page.on('pageerror',e=>errors.push(e.message))
   const html=execFileSync('php',['-r',render,'--',path.resolve(process.argv[2]),root,lang],{encoding:'utf8'})
   const read=file=>fs.readFileSync(root+'/catalog/view/'+file,'utf8')
   await page.route('**/*',route=>{
    const url=new URL(route.request().url())
    if(url.origin!=='https://shop.invalid')return route.abort()
    if(url.pathname==='/')return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><style>*{box-sizing:border-box}select,input{max-width:100%}'+read('stylesheet/quick_order.css')+'</style><form id="form-product"></form><button id="ocn-quick-order-open">Open</button>'+html+'<script>'+read('javascript/quick_order.js')+'</script>'})
    if(url.pathname!=='/quote')return route.abort()
    const data=route.request().postData()
    const json={signature:'ok',name:'Demo',quantity:1,price:'$10',total:'$10',minimum:1,maximum:5,options:[]}
    if(data.includes('delivery[country_id]')) {
     json.methods={zones:{2:'North'},shipping:{'pickup.a':'Pickup A','pickup.b':'Pickup B'},payment:{'cod.cod':'COD'}}
     if(data.includes('cod.cod')) json.total=data.includes('pickup.b')?'$15':'$12'
     else delete json.signature
    }
    return route.fulfill({json})
   })
   await page.goto('https://shop.invalid/')
   await page.click('#ocn-quick-order-open')
   const total=page.locator('[data-qo-total]')
   const price=t=>page.waitForFunction(t=>document.querySelector('[data-qo-total]').textContent===t,t)
   await price('$10')
   await page.check('[data-delivery]')
   const field=name=>page.locator('[name="delivery['+name+']"]')
   await field('country_id').selectOption('1')
   await field('zone_id').selectOption('2')
   await field('city').fill('Test')
   await field('address_1').fill('Demo')
   await field('postcode').fill('123')
   await field('shipping').selectOption('pickup.a')
   await field('payment').selectOption('cod.cod')
   await price('$12')
   await field('shipping').selectOption('pickup.b')
   await price('$15')
   await page.uncheck('[data-delivery]')
   await price('$10')
   assert(await total.isVisible())
   assert.deepEqual(errors,[])
   console.log(lang,'quote, pickup switch and return to callback OK')
   await page.close()
  }
 } finally { await browser.close() }
})().catch(e=>{console.error(e);process.exitCode=1})
