// Render the shipped Twig views locally. Block all external requests.
const {chromium} = require('playwright')
const assert = require('node:assert/strict')
const {execFileSync} = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const root = path.resolve(__dirname,'../ocn_quick_order.ocmod')
const upload = path.resolve(process.argv[2])
const render = String.raw`
require $argv[1].'/system/storage/vendor/autoload.php';
$root = $argv[2];
$lang = $argv[3];
require "$root/admin/language/$lang/module/quick_order.php";
$sales = array_fill_keys(['client','profile','message','confirm','report','monitor','checkout','editor','inline','dashboard','outbound','payment','mailbox','chains','retention','insights'],1);
$sales['templates'] = [$lang==='ru-ru' ? 'Здравствуйте! Подтвердите заказ № {order}.' : 'Please confirm order #{order}.'];
$_['button_save'] = $lang==='ru-ru' ? 'Сохранить' : 'Save';
$_['button_cancel'] = $lang==='ru-ru' ? 'Отмена' : 'Cancel';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($root),['autoescape'=>false]);
$desk = $twig->render('admin/view/template/module/desk.twig',[
 'sales'=>$sales,'calls'=>'/calls','work'=>'/work','store_id'=>0,'actor'=>1,'zone'=>'Europe/Moscow',
 'customer_url'=>'https://store.invalid/index.php?route=extension/ocn_quick_order/module/quick_order.customer',
 'order_url'=>'/order?id=','pool'=>[1=>'Demo'],'stores'=>[['store_id'=>0,'name'=>'Demo']],
 'responseStats'=>['waiting'=>1,'expired'=>1,'unassigned'=>0],'total'=>1,'pages'=>1,'page'=>1,'rows'=>[['order_id'=>42,'minutes'=>7,'expired'=>true,'manager_id'=>1,'revision'=>1,'outcome'=>'open',
 'amount'=>'150.00','currency_code'=>'USD','date_added'=>'2026-12-29 11:30:00','priority'=>'normal']],
 'comparison'=>['overall'=>[['orders'=>2,'rate'=>50,'currency_code'=>'EUR','average'=>23,'revenue'=>23,'recent'=>1]]],'can_edit_order'=>true,'trend'=>[['day'=>'2026-12-29','orders'=>1,'currency_code'=>'USD','revenue'=>0,'rate'=>0,'paid'=>0]],
 'stats'=>[['owner'=>1,'orders'=>1,'currency_code'=>'USD','revenue'=>0,'rate'=>0,'paid'=>0,'assigned'=>1]],
 'timer'=>['status'=>1,'date_modified'=>'2026-12-29 11:31:00'],'health'=>['stuck'=>1,'waiting'=>0,'review'=>0]
]+$_);
$_ = [];
require "$root/catalog/language/$lang/module/quick_order.php";
$customer = $twig->render('catalog/view/template/module/quick_order_customer.twig',['base'=>'/','purpose'=>'confirm']+$_);
$checkout = $twig->render('catalog/view/template/module/quick_order_customer.twig',['base'=>'/','purpose'=>'checkout']+$_);
$labels=[];
foreach (['preferences','letters','offers','apply'] as $key) $labels[$key]=$_['service_'.$key];
$account=$twig->render('catalog/view/template/module/quick_order_account.twig',[
 'mail'=>true,'marketing'=>true,'permissions'=>['service_mail'=>1,'marketing'=>0],
 'rows'=>[['order_id'=>42]],'labels'=>$labels,'csrf'=>'test','url'=>'/manage']);
echo json_encode(compact('account','customer','desk','checkout'),JSON_THROW_ON_ERROR);
`
const read = p=>fs.readFileSync(p,'utf8')
const css = ['bootstrap','stylesheet'].map(k=>read(upload+'/admin/view/stylesheet/'+k+'.css')).join('\n')
;(async()=>{
 const browser = await chromium.launch({channel:'chrome'})
 try {
  for(const lang of ['ru-ru','en-gb']){
   const pages = JSON.parse(execFileSync('php',['-r',render,'--',upload,root,lang]))
   const page = await browser.newPage({viewport:{width:lang==='ru-ru'?1728:320,height:1266}})
   page.setDefaultTimeout(6000)
   const errors = []
   let snapshot = 'first'
   page.on('pageerror',e=>errors.push(e.message))
   await page.route('**/*',r=>{
    const url = new URL(r.request().url())
    if(url.hostname!=='store.invalid') return r.abort()
    if(url.pathname==='/calls') return r.fulfill({json:{current:{
      payment_status:'Processing',dispatches:[{id:1,kind:'note',state:'queued',available:'2030-01-01'}],in_checkout:true,editable:true,snapshot,order_total:'30 USD',lines:[{name:'Demo',quantity:2,price:'15 USD',options:['Size — <XL>']}],ticket:'a'.repeat(64),revision:1,manager_id:1,activity:[{action:'edited',actor:1,previous:'#40 × 1',updated:'#40 × 2',created:'2030-01-01'}],tg:'https://t.me/+12025550101',wa:'https://wa.me/12025550101',
      client:{person:2,count:2,tags:'Demo',memo:'Example',matches:[41],revision:1,
        history:[{order_id:42,date_added:'2026-12-28',amount:30,currency_code:'USD'}]},
      related:[{order_id:41,date_added:'2026-12-28',outcome:'open'}]},managers:{1:'Demo'}}})
    if(url.pathname.endsWith('.js')){
     const side=url.pathname.endsWith('desk.js')?'admin':'catalog'
     return r.fulfill({contentType:'text/javascript',body:read(root+'/'+side+'/view/javascript/'+path.basename(url.pathname))})
    }
    if(url.pathname==='/order')return r.fulfill({contentType:'text/html',body:'<main>Native order</main>'})
    if(url.pathname==='/desk')return r.fulfill({contentType:'text/html',body:'<!doctype html><meta charset="utf-8"><style>'+css+'</style>'+pages.desk})
    if(url.pathname==='/checkout')return r.fulfill({contentType:'text/html',body:pages.checkout})
    if(url.pathname==='/account')return r.fulfill({contentType:'text/html',body:pages.account})
    if(url.pathname==='/customer')return r.fulfill({contentType:'text/html',body:pages.customer})
    return r.abort()
   })
   await page.goto('https://store.invalid/desk')
   assert.equal(await page.locator('select[name=state] option[value=expired]').count(),1)
   assert((await page.locator('body').innerText()).includes(lang==='ru-ru'?'Просрочка реакции, мин · 7':'Response overdue in minutes · 7'))
   for (const report of ['daily','staff']) {
     const download = page.waitForEvent('download')
     await page.click('[data-export='+report+']')
     const file = await download
     const csv = read(await file.path())
     assert(csv.includes('0 USD') && !csv.includes('user_token'))
     assert.equal(file.suggestedFilename(),'quick-order-'+report+'.csv')
   }
   if (process.argv[4] && lang==='ru-ru') {
     await page.mouse.move(0,0)
     await page.waitForTimeout(300)
     await page.screenshot({path:process.argv[4]})
   }
   const trigger = page.locator(lang === 'en-gb' ? '[data-card-edit="42"]' : '[data-edit="42"]')
   assert(await trigger.isVisible())
   await trigger.focus()
   await page.keyboard.press('Enter')
   await page.waitForSelector('dialog[open]')
   for(const details of await page.locator('dialog details').all()) await details.locator('summary').click()
   assert.equal(await page.inputValue('[data-memo]'),'Example')
   assert((await page.innerText('[data-matches]')).includes('#41'))
   assert.equal(await page.locator('[data-history] li').count(),1)
   assert.equal(await page.locator('[data-related] a').getAttribute('href'),'/order?id=41')
   assert(await page.isVisible('[data-in-checkout]'))
   assert.match(await page.innerText('[data-in-checkout]'),/Оформление не завершено|Checkout incomplete/)
   assert.equal(await page.getAttribute('[data-modify]','href'),'/order?id=42#order-product')
   assert.equal(await page.textContent('[data-order-lines]'),'Demo × 2 · 15 USDSize — <XL>')
   assert.equal(await page.textContent('[data-payment-status]'),'Processing')
   assert.match(await page.textContent('[data-log]'),/#40 × 1 → #40 × 2/)
   assert.match(await page.textContent('[data-queue]'),/2030-01-01/)
   assert.equal(await page.getAttribute('progress','value'),'50')
   assert.equal(await page.textContent('[data-stored]'),'30 USD')
   await page.click('[data-inline]')
   await page.frameLocator('[data-native] iframe').locator('main').waitFor()
   await page.click('[data-return]')
   await page.waitForSelector('[data-inline]:visible')
   snapshot = 'second'
   await page.click('[data-inline]')
   await page.waitForSelector('dialog [role=alert]:visible')
   assert.equal(await page.locator('[data-native][open]').count(),0)
   assert.equal(await page.locator('[data-issue=checkout]').count(),1)
   await page.selectOption('[data-reply]',{index:1})
   assert.equal(await page.inputValue('[data-text]'),lang==='ru-ru'?'Здравствуйте! Подтвердите заказ № 42.':'Please confirm order #42.')
   assert.match(await page.getAttribute('[data-chat=wa]','href'),/text=.*42\./)
   await page.selectOption('[name=outcome]','declined')
   await page.selectOption('[name=reason]','price')
   assert(await page.locator('dialog[open]').evaluate(el=>el.scrollWidth<=el.clientWidth+1))
   if (process.argv[3] && lang==='ru-ru') {
     await page.locator('dialog details').last().locator('summary').click()
     await page.mouse.move(0,0)
     await page.screenshot({path:process.argv[3]})
   }
   await page.click('[data-issue=checkout]')
   await page.waitForSelector('[data-ticket-url]:visible')
   assert.equal(new URL(await page.inputValue('[data-ticket-url]')).searchParams.get('purpose'),'checkout')
   await page.click('[data-issue=confirm]')
   await page.waitForSelector('[data-ticket-url]:visible')
   const params = new URL(await page.inputValue('[data-ticket-url]')).searchParams
   assert.equal(params.get('purpose'),'confirm')
   assert.equal(params.get('order'),'42')
   await page.goto('https://store.invalid/customer#'+'a'.repeat(64))
   assert(await page.isEnabled('button'))
   assert.equal(await page.inputValue('[name=ticket]'),'a'.repeat(64))
   assert(!page.url().includes('#'))
   await page.goto('https://store.invalid/checkout#'+'b'.repeat(64))
   assert(!await page.locator('form').evaluate(form=>form.checkValidity()))
   await page.check('[name=accept]')
   assert(await page.locator('form').evaluate(form=>form.checkValidity()))
   await page.goto('https://store.invalid/account')
   assert(await page.isChecked('[name=service_mail]'))
   assert(!await page.isChecked('[name=marketing]'))
   assert.equal(await page.inputValue('[name=order]'),'42')
   assert.equal(await page.inputValue('[name=csrf]'),'test')
   assert.deepEqual(errors,[])
   console.log(lang,'desk, related, chat, reason, link and customer form OK')
   await page.close()
  }
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1})
