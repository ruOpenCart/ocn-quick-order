// Disposable OpenCart demo only. See development-1.12.0.md for fixtures.
const { chromium } = require('playwright')
const assert = require('node:assert/strict')

async function check(browser, port, lang) {
  assert.match(port, /^\d+$/)
  const root = 'http://127.0.0.1:' + port + '/'
  const page = await browser.newPage({ viewport: { width: lang === 'ru-ru' ? 390 : 1280, height: 850 } })
  page.setDefaultTimeout(8000)
  let forms = 0
  page.on('request', request => { if (request.url().includes('quick_order.form')) forms++ })
  const orders = []
  const errors = []
  page.on('pageerror', e => errors.push(e.message))
  await page.route('**/*', async route => {
    const url = route.request().url()
    if (!url.startsWith(root)) return route.abort()
    if (!url.includes('quick_order.submit')) return route.continue()
    const response = await route.fetch()
    const result = await response.json()
    assert.ok(result.order_id, JSON.stringify(result.error))
    orders.push(result.order_id)
    return orders.length === 1 ? route.abort() : route.fulfill({ response })
  })
  const go = route => page.goto(root + 'index.php?language=' + lang + '&route=' + route)
  const list = page.locator('[data-qo-list-open]')
  const dialog = page.locator('#ocn-quick-order-dialog')
  const open = id => page.locator('[data-qo-list-open="' + id + '"]').first().click()
  const close = async () => {
    await page.click('[data-qo-close]')
    await dialog.waitFor({ state: 'detached' })
  }
  const ready = () => page.waitForSelector('#button-qo-submit:enabled')
  try {
    for (const route of ['common/home', 'product/category&path=20', 'product/special', 'product/search&search=Product&sort=p.price']) {
      await go(route)
      console.log(port, lang, route, await list.count())
      assert.ok(await list.count())
      assert.equal(forms, 0)
      assert.equal(await list.count(), await page.locator('.product-thumb form input[name="product_id"], .ocn-product-card form input[name="product_id"]').count())
      // A theme may style buttons in its cart bar as absolutely positioned icons.
      assert(await list.evaluateAll(nodes => nodes.every(button => {
        const style = getComputedStyle(button)
        const rect = button.getBoundingClientRect()
        const parent = button.parentElement
        const box = getComputedStyle(parent)
        const available = parent.clientWidth - parseFloat(box.paddingLeft) - parseFloat(box.paddingRight)
        return style.position !== 'absolute' && rect.height >= 44 && !button.closest('form') &&
          (button.dataset.qoAlign !== 'stretch' || rect.width >= available - 2)
      })), 'List buttons must keep their own space in the tile')
      assert.equal(await dialog.count(), 0)
    }
    assert.ok(await page.locator('[data-qo-list-open="35"]').first().getAttribute('aria-label'))
    await open(35)
    await page.waitForSelector('[data-qo-warning]:visible')
    const select = page.locator('[data-qo-choice] select')
    const qty = page.locator('#input-qo-quantity')
    assert.equal(await qty.inputValue(), '2')
    assert.ok(await page.isDisabled('#button-qo-submit'))
    await select.selectOption('13')
    await ready()
    assert.equal(await qty.getAttribute('max'), '10')
    const total = await page.innerText('[data-qo-total]')
    await qty.fill('11')
    assert.ok(await page.isDisabled('#button-qo-submit'))
    await select.selectOption('14')
    await ready()
    assert.equal(await qty.getAttribute('max'), '15')
    assert.notEqual(total, await page.innerText('[data-qo-total]'))
    await qty.fill('2')
    await ready()
    assert.notEqual(total, await page.innerText('[data-qo-total]'))
    assert.ok(await dialog.evaluate(d => d.scrollWidth <= d.clientWidth + 1))
    await page.locator('[data-qo-product]').click()
    if (process.env.QO_CAPTURE && lang === 'ru-ru') await dialog.screenshot({ path: port + '.png' })
    await page.fill('#input-qo-name', 'Test QA')
    await page.fill('#input-qo-telephone', '20255501' + (lang === 'ru-ru' ? '21' : '22'))
    await page.check('#input-qo-agree')
    await page.click('#button-qo-submit')
    await page.waitForSelector('[data-qo-retry]:visible')
    await close()
    await open(40)
    await dialog.waitFor()
    assert.notEqual(await page.getAttribute('#ocn-quick-order-form', 'data-product'), '35')
    await close()
    await open(35)
    await page.click('[data-qo-retry]')
    await page.waitForSelector('[data-qo-success]:visible')
    assert.equal(forms, 2)
    assert.deepEqual(orders, [orders[0], orders[0]])
    await close()
    await go('product/product&product_id=40')
    await page.click('#ocn-quick-order-open')
    await ready()
    assert.equal(await dialog.count(), 1)
    assert.deepEqual(errors, [])
    console.log('OK', port, lang, orders)
  } catch (error) {
    console.error((await page.locator('body').innerText()).slice(-380))
    throw error
  } finally {
    await page.close()
  }
}

;(async () => {
  assert.ok(process.argv.length > 2, 'Pass one or more disposable OpenCart demo ports')
  const browser = await chromium.launch({ channel: 'chrome', args: ['--no-proxy-server'] })
  try {
    for (const port of process.argv.slice(2)) {
      for (const lang of ['ru-ru', 'en-gb']) await check(browser, port, lang)
    }
  } finally {
    await browser.close()
  }
})()
