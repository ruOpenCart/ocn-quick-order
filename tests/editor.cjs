// node tests/editor.cjs <OpenCart upload> with PHP CLI, Playwright and Chrome installed.
// Render the actual editor. Fulfil all browser requests locally, including the preview POST.
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const { readFileSync } = require('node:fs')
const path = require('node:path')
const { chromium } = require('playwright')

if (!process.argv[2]) throw new Error('Usage: node tests/editor.cjs <OpenCart upload>')
const upload = path.resolve(process.argv[2])
const root = path.resolve(__dirname, '../ocn_quick_order.ocmod')
const read = file => readFileSync(file, 'utf8')
const render = String.raw`
require $argv[1] . '/system/storage/vendor/autoload.php';
require $argv[1] . '/system/engine/model.php';
$root = $argv[2];
require "$root/admin/model/quick_order.php";
require "$root/system/library/appearance.php";
use Opencart\System\Library\Extension\OcnQuickOrder\Appearance;
require "$root/system/library/visibility.php";
use Opencart\System\Library\Extension\OcnQuickOrder\Visibility;
require "$root/system/library/fields.php";
require "$root/system/library/schedule.php";
require "$root/system/library/protection.php";
$views = "$root/admin/view/template";
$twig = new Twig\Environment(new Twig\Loader\ArrayLoader([
    'editor' => file_get_contents("$views/module/quick_order.twig"),
    'extension/ocn_quick_order/admin/view/template/kit/preview_panel.twig' => file_get_contents("$views/kit/preview_panel.twig")
]), ['autoescape' => false]);
$codes = ['ru-ru', 'en-gb'];
$defaults = [];
foreach ($codes as $code) {
    $_ = [];
    require "$root/catalog/language/$code/module/quick_order.php";
    $defaults[$code] = $_['text_manager_body'];
    $designDefaults[$code] = ['button' => $_['button_quick_order'], 'title' => $_['heading_title']];
}
$tags = Opencart\Admin\Model\Extension\OcnQuickOrder\QuickOrder::MANAGER_TAGS;
$pages = [];
foreach ($codes as $code) {
    $_ = [];
    foreach (['module/quick_order', 'kit/preview_panel', 'kit/settings_history', 'kit/version'] as $file) {
        require "$root/admin/language/$code/$file.php";
    }
    foreach (['edit', 'read'] as $mode) {
        $pages[$code][$mode] = $twig->render('editor', [
            'desk'=>$mode==='edit' ? '/desk':'','pool'=>[1=>'Demo'],
            'flow'=>Opencart\System\Library\Extension\OcnQuickOrder\Workflow::read([]),
            'visibility' => Visibility::defaults(), 'visibility_sections' => Visibility::SECTIONS,
            'layout_options' => Appearance::LAYOUT, 'layout' => Appearance::layout([]),
            'appearance_options' => Appearance::OPTIONS, 'appearance' => Appearance::read([]),
            'appearance_defaults' => $designDefaults, 'appearance_language' => $code, 'can_edit_appearance' => $mode === 'edit',
            'manager_tags' => $tags, 'manager_defaults' => $defaults,
            'manager_preview_url' => $mode === 'edit' ? '/preview' : '',
            'quick_order_history_labels' => $_['history_labels'],
            'schedule' => Opencart\System\Library\Extension\OcnQuickOrder\Schedule::defaults(),
            'schedule_steps' => Opencart\System\Library\Extension\OcnQuickOrder\Schedule::STEPS,
            'fields' => Opencart\System\Library\Extension\OcnQuickOrder\Fields::defaults(),
            'protection' => Opencart\System\Library\Extension\OcnQuickOrder\Protection::DEFAULTS,
            'journal_url' => '/journal', 'journal_results' => ['stock'=>$_['text_attempt_stock']],
            'save' => '/save', 'store_id' => 0, 'log_total' => 0
        ] + $_);
    }
}
echo json_encode(compact('pages', 'tags', 'defaults'), JSON_THROW_ON_ERROR);
`
const { pages, tags, defaults } = JSON.parse(execFileSync('php', ['-r', render, '--', upload, root],
  { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 }))
const view = path.join(root, 'admin/view')
const styles = [
  ...['bootstrap.css', 'stylesheet.css'].map(file => path.join(upload, 'admin/view/stylesheet', file)),
  ...['quick_order.css', 'kit/preview-panel.css', 'kit/settings-history.css'].map(file => path.join(view, 'stylesheet', file))
].map(read).join('\n')
const scripts = new Map(['quick_order.js', 'kit/preview-panel.js', 'kit/settings-history.js'].map(file =>
  ['/extension/ocn_quick_order/admin/view/javascript/' + file, read(path.join(view, 'javascript', file))]))

async function check(page, code) {
  const other = code === 'ru-ru' ? 'en-gb' : 'ru-ru'
  const box = page.locator('[data-mail-editor="' + code + '"]')
  const field = page.locator('#input-manager-' + code)
  const original = await page.locator('#input-manager-' + other).inputValue()
  const builtin = box.locator('[data-use-default]')
  const name = box.locator('[data-insert-tag="{name}"]')
  const preview = page.locator('#button-preview-' + code)
  const result = page.locator('#mail-preview-' + code)
  assert.equal(await box.count(), 1)
  assert.deepEqual((await box.locator('[data-insert-tag]').evaluateAll(nodes => nodes.map(n => n.dataset.insertTag))).sort(), [...tags].sort())
  assert(await builtin.isEnabled())
  await field.fill(' ')
  assert(await builtin.isDisabled(), 'Whitespace is not an empty draft')
  await field.fill('')
  await preview.press('Enter')
  await result.waitFor()
  assert.equal(await result.locator('[data-mail-body]').textContent(), code + ' <demo>')
  await builtin.press('Space')
  assert.equal(await field.inputValue(), defaults[code])
  assert(await result.isHidden(), 'Loading the built-in template must clear the preview')
  assert(await builtin.isDisabled())
  assert(await page.locator('[data-unsaved]').isVisible())

  const draft = 'A\n12345 B'
  await field.fill(draft)
  await preview.press('Enter')
  await result.waitFor()
  await field.evaluate(el => { el.focus(); el.setSelectionRange(2, 7) })
  await name.press('Enter')
  assert.equal(await field.inputValue(), 'A\n{name} B')
  assert.deepEqual(await field.evaluate(el => [el === document.activeElement, el.selectionStart, el.selectionEnd]), [true, 8, 8])
  assert(await result.isHidden(), 'Tag insertion must clear the preview')

  const full = 'a'.repeat(4000)
  await field.fill(full)
  await field.evaluate(el => el.setSelectionRange(4000, 4000))
  await name.press('Space')
  assert.equal(await field.inputValue(), full)
  const note = box.locator('[data-editor-note]')
  assert.match(await note.innerText(), /4[ ,\u00a0]?000/)
  await field.evaluate(el => { el.focus(); el.setSelectionRange(3994, 4000) })
  await name.click()
  assert.equal(await field.inputValue(), full.slice(0, -6) + '{name}')
  assert.equal(await note.textContent(), '')
  assert.equal(await page.locator('#input-manager-' + other).inputValue(), original)
  assert(await box.evaluate(el => {
    const r = el.getBoundingClientRect()
    return r.left >= -1 && r.right <= innerWidth + 1 && el.scrollWidth <= el.clientWidth + 1
  }), 'Editor exceeds the viewport')
}

async function run() {
  const browser = await chromium.launch({ channel: 'chrome', headless: true })
  try {
    const page = await browser.newPage({ viewport: { width: 320, height: 680 }, serviceWorkers: 'block' })
    page.setDefaultTimeout(5000)
    const errors = []
    const requests = []
    page.on('pageerror', e => errors.push(e.message))
    await page.addInitScript(() => {
      window.submitCount = 0
      document.addEventListener('submit', () => window.submitCount++, true)
    })
    await page.route('**/*', async route => {
      const request = route.request()
      const url = new URL(request.url())
      if (url.origin !== 'https://quick-order.invalid') return route.abort()
      if (request.method() === 'POST') {
        if (url.pathname === '/save') return route.fulfill({ json: { error: { visibility: 'Invalid IDs' } } })
        if (url.pathname === '/journal') {
          const data = await new Response(request.postDataBuffer(), { headers: request.headers() }).formData()
          const selected = data.get('result') === 'stock'
          const rows = [{ id: 1, source: 'home', product_id: 30, result: 'Stock', mail: '—' }]
          if (!selected) rows.push({ id: 2, result: 'Created', mail: '—' })
          return route.fulfill({ json: {
            rows, page: 1, pages: 1, through: 2, days: 30, total: rows.length,
            sources: [{item: 'home', attempts: 2, created: 1, rejected: 1, conversion: 50}],
            products: [{item: '30', attempts: 2, created: 1, rejected: 1, conversion: 50}],
            statistics: { attempts: 2, created: 1, rejected: 1, conversion: 50, replay: 0, resends: 0, reasons: { stock: 1 } }
          } })
        }
        requests.push(url.pathname)
        if (url.pathname !== '/preview') return route.abort()
        const data = await new Response(request.postDataBuffer(), { headers: request.headers() }).formData()
        return route.fulfill({ json: { subject: 'Sample', body: data.get('code') + ' <demo>' } })
      }
      if (scripts.has(url.pathname)) return route.fulfill({ contentType: 'application/javascript', body: scripts.get(url.pathname) })
      const [, lang, mode] = url.pathname.split('/')
      const pageHtml = pages[lang]?.[mode]
      if (!pageHtml) return route.abort()
      const html = '<!doctype html><html lang="' + lang + '"><meta charset="utf-8"><style>' + styles + '</style><body>' + pageHtml + '</body></html>'
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html })
    })
    for (const lang of Object.keys(pages)) {
      for (const mode of ['read', 'edit']) {
        await page.goto('https://quick-order.invalid/' + lang + '/' + mode)
        await page.locator('#quick_order-tab-general').press('ArrowRight')
        await page.keyboard.press('ArrowRight')
        const panel = page.locator('#quick_order-visibility')
        await panel.waitFor()
        assert.equal(await panel.locator('input:checked').count(), 8)
        assert.equal(await panel.locator('select').inputValue(), 'all')
        if (mode === 'edit') {
          await panel.locator('input[value="home"]').uncheck()
          await panel.locator('select').selectOption('include')
          await panel.locator('#input-visibility-products').fill('10, 30')
          assert(await page.locator('[data-unsaved]').isVisible())
          const data = await panel.evaluate(el => [...new FormData(el.closest('form'))].filter(([key]) => key.startsWith('module_quick_order_visibility')))
          assert.equal(data.length, 10)
          assert(!data.some(([, value]) => value === 'home'))
          assert(data.some(([, value]) => value === '10, 30'))
          await panel.locator('#input-visibility-products').fill('0')
          await page.locator('#form-quick_order').evaluate(form => form.requestSubmit())
          await page.waitForSelector('#error-visibility:focus')
          assert.equal(await page.textContent('#error-visibility'), 'Invalid IDs')
          await panel.locator('#input-visibility-products').fill('35')
        }
        await page.locator('#quick_order-tab-visibility').press('ArrowRight')
        await page.locator('#quick_order-manager').waitFor()
        if (mode === 'read') {
          assert.equal(await page.locator('[data-use-default], [data-insert-tag], [data-manager-preview]').count(), 0)
        } else {
          for (const code of Object.keys(defaults)) await check(page, code)
        }
        await page.click('#quick_order-tab-journal')
        const rate = page.locator('[data-stat="conversion"]')
        await rate.waitFor()
        assert.equal((await rate.textContent()).replace(/\s/g, ''), '50%')
        await page.click('[data-breakdown] summary')
        for (const [key, name, value] of [['sources','source','home'], ['products','product_id','30']]) {
          const button = page.locator('[data-ranking=' + key + '] button')
          await button.press('Enter')
          await page.locator('[data-ranking=' + key + '] [aria-pressed=true]').waitFor()
          assert.equal(await page.inputValue('#journal-' + name), value)
          await button.click()
          await page.locator('[data-ranking=' + key + '] [aria-pressed=false]').waitFor()
          assert.equal(await page.inputValue('#journal-' + name), '')
        }
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
        await page.click('[data-reasons] summary')
        const reason = page.locator('[data-reason-list] button')
        await reason.press('Enter')
        await page.locator('[data-reason-list] [aria-pressed="true"]').waitFor()
        assert.equal(await page.inputValue('#journal-result'), 'stock')
        assert.equal(await page.locator('[data-journal-rows] tr').count(), 1)
        assert.equal(await page.locator('[data-stat="attempts"]').textContent(), '2')
        // Journal input bubbles through the panel containing the manager resend prompt.
        await page.locator('#journal-product_id').dispatchEvent('input')
        if (mode === 'edit') {
          await page.click('#quick_order-tab-flow')
          const sales = page.locator('#quick_order-flow fieldset').filter({has:page.locator('[name="module_quick_order_sales[shifts]"]')})
          assert.equal(await sales.locator('input:checked').count(), 0)
          await sales.locator('[data-tree] summary').click()
          assert.equal(await sales.locator('[data-tree] fieldset').count(), 6)
          await sales.locator('[data-tree] summary').click()
          await sales.locator('details:has([name*="[roster]"]) > summary').click()
          await sales.locator('[name="module_quick_order_sales[roster][0][id]"]').selectOption('1')
          assert.equal(await sales.locator('[name="module_quick_order_sales[roster][0][days]"]').inputValue(), '12345')
          assert.equal(await sales.locator('[name="module_quick_order_sales[roster][0][time]"]').inputValue(), '09:00-18:00')
          await sales.locator('details:has([name*="[rules]"]) > summary').click()
          await sales.locator('[name="module_quick_order_sales[rules][0][type]"]').selectOption('category')
          await sales.locator('[name="module_quick_order_sales[rules][0][value]"]').fill('20')
          assert(await sales.evaluate(el => el.scrollWidth <= el.clientWidth + 2))
          await page.click('#quick_order-tab-fields')
          const callback = page.locator('[data-extra=callback_time] [data-flag=enabled]')
          const schedule = page.locator('#input-schedule')
          assert(await schedule.isDisabled())
          await callback.check()
          await schedule.check()
          assert.equal(await page.locator('#quick-order-hours input:visible').count(), 7)
          await callback.uncheck()
          assert(!await schedule.isChecked())
          assert(await page.locator('#quick-order-hours').isHidden())
        }
        await page.click('#quick_order-tab-appearance')
        const button = page.locator('#design-button-' + lang)
        assert.equal(await button.isEnabled(), mode === 'edit')
        if (mode === 'edit') {
          await button.fill('Example & sample')
          await page.selectOption('#design-style', 'teal')
          await page.selectOption('#design-icon', 'none')
          assert.equal(await page.locator('.quick_order-example span').textContent(), 'Example & sample')
          assert.equal(await page.locator('[data-preview-screen]').getAttribute('data-style'), 'teal')
          assert.equal(await page.locator('.quick_order-example i').getAttribute('hidden'), '')
          await page.selectOption('#design-size', 'compact')
          await page.selectOption('#design-align', 'center')
          await page.selectOption('#design-product', 'above')
          assert.equal(await page.locator('.quick_order-example + .quick_order-reference').count(), 1)
          await page.selectOption('#design-listing', 'heading')
          assert.equal(await page.inputValue('#design-surface'), 'listing')
          assert.equal(await page.locator('[data-list-reference]').getAttribute('hidden'), null)
          assert.equal(await page.locator('[data-preview-screen]').getAttribute('data-align'), 'center')
          await page.locator('[data-design-reset]').press('Enter')
          assert.equal(await page.locator('.quick_order-reference + .quick_order-example').count(), 1)
          assert.equal(await page.inputValue('#design-product'), 'below')
          assert.equal(await page.inputValue('#design-listing'), 'usual')
          assert.equal(await page.inputValue('#design-size'), 'standard')
          assert.equal(await page.inputValue('#design-align'), 'stretch')
          assert.equal(await button.inputValue(), '')
          assert.equal(await page.locator('#design-style').inputValue(), 'outline')
        }
        assert.equal(await page.evaluate(() => window.submitCount), mode === 'edit' ? 1 : 0)
        assert.deepEqual(errors, [])
        console.log('OK', lang, mode, '320px')
      }
    }
    assert.deepEqual(requests, Array(8).fill('/preview'), 'Only email previews are expected outside the journal')
    // The channel is optional. Mock only the admin endpoints, never contact Telegram.
    for (const lang of Object.keys(pages)) {
      await page.goto('https://quick-order.invalid/' + lang + '/edit')
      let phase = 'ready'
      const calls = []
      const channel = () => ({ telegram: { available: phase !== 'queued', pending: phase === 'queued',
        status: 'Telegram · ' + phase, repeat: phase === 'accepted' } })
      await page.route('**/journal', async route => {
        const request = route.request()
        const data = await new Response(request.postDataBuffer(), { headers: request.headers() }).formData()
        if (data.has('watch[]')) {
          assert.deepEqual(data.getAll('watch[]'), ['8'])
          phase = 'accepted'
          return route.fulfill({ json: { updates: { 8: { order_id: 9, channels: channel() } } } })
        }
        return route.fulfill({ json: { page: 1, pages: 1, total: 1, days: 30, through: 8,
          rows: [{id: 8, order_id: 9, product_id: 30, source: 'home', result: 'Created',
            order_url: '/order', channels: channel(), notify_url: '/send', mail: 'Off', manual: true}] } })
      })
      await page.route('**/send', async route => {
        const fields = Object.fromEntries(new URLSearchParams(route.request().postData()))
        calls.push(fields)
        if (fields.ack) {
          phase = 'queued'
          return route.fulfill({ json: { queued: true } })
        }
        return route.fulfill({ json: { store: 'Demo', chat: 'Staff', text: 'Order 9', operation: 'test' } })
      })
      await page.click('#quick_order-tab-journal')
      const row = page.locator('[data-journal-rows] tr')
      const source = await row.locator('td').nth(6).innerText()
      const send = row.locator('.qo-journal-actions button')
      page.once('dialog', dialog => dialog.dismiss())
      const refreshed = page.waitForResponse(response => response.url().endsWith('/journal'))
      await send.press('Enter')
      await refreshed
      await row.waitFor()
      assert.equal(calls.length, 1)
      page.once('dialog', async dialog => {
        assert.match(dialog.message(), /Demo[\s\S]+Staff[\s\S]+Order 9/)
        await dialog.accept()
      })
      await send.press('Enter')
      await row.getByText('Telegram · queued').waitFor()
      assert.equal(await send.count(), 0)
      await row.getByText('Telegram · accepted').waitFor({timeout: 8000})
      assert.equal(await row.locator('td').nth(6).innerText(), source)
      const preview = { event: '8', channel: 'telegram' }
      assert.deepEqual(calls, [preview, preview, {...preview, operation: 'test', ack: '1'}])
      assert.deepEqual(errors, [])
      await page.unroute('**/send')
      await page.unroute('**/journal')
      console.log('OK', lang, 'Telegram preview, cancel, confirm, status and source')
    }
    await page.close()
  } finally {
    await browser.close()
  }
}

run().catch(error => { console.error(error); process.exitCode = 1 })
