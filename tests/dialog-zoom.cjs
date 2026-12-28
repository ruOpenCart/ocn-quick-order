// node tests/dialog-zoom.cjs with Playwright and Chrome. No network or store.
const assert = require('node:assert/strict')
const path = require('node:path')
const { chromium } = require('playwright')

async function run() {
  const browser = await chromium.launch({ channel: 'chrome' })
  try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } })
    await page.setContent(`<!doctype html>
      <dialog class="ocn-quick-order-dialog">
        <form method="dialog" class="ocn-quick-order-form">
          <input autofocus>
          <div style="height:560px"></div>
          <button value="sent">Submit</button>
        </form>
      </dialog>`)
    await page.addStyleTag({ path: path.resolve(__dirname, '../ocn_quick_order.ocmod/catalog/view/stylesheet/quick_order.css') })
    for (const zoom of [1, 2]) {
      for (const keyboard of [false, true]) {
        await page.evaluate(({ zoom, keyboard }) => {
          document.documentElement.style.zoom = zoom
          const dialog = document.querySelector('dialog')
          dialog.style.setProperty('--qo-visible-height', keyboard ? '270px' : '100dvh')
          dialog.returnValue = ''
          dialog.showModal()
        }, { zoom, keyboard })
        const dialog = page.locator('dialog')
        const box = await dialog.boundingBox()
        assert(box.y >= 0 && box.y + box.height <= 900, 'Dialog outside viewport')
        if (keyboard) assert(box.height <= 270 * zoom)
        await page.getByRole('button').click({ timeout: 3000 })
        assert.equal(await dialog.evaluate(el => el.returnValue), 'sent')
        console.log('OK', zoom, keyboard)
      }
    }
  } finally {
    await browser.close()
  }
}

run().catch(error => { console.error(error); process.exitCode = 1 })
