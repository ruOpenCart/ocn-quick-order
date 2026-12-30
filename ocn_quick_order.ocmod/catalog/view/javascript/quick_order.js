(() => {
  'use strict'

  // Plain JavaScript: no jQuery, no theme helpers. Works with the standard theme and with AI Simple.
  const url = value => String(value || '').replace(/&amp;/g, '&')

  async function request(address, body) {
    const controller = new AbortController()
    const timeout = setTimeout(() => controller.abort(), 20000)
    try {
      const response = await fetch(url(address), {
        method: 'POST', body, credentials: 'same-origin',
        signal: controller.signal,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      return await response.json()
    } catch {
      return null
    } finally {
      clearTimeout(timeout)
    }
  }

  function init(listForm) {
    const form = listForm || document.getElementById('ocn-quick-order-form')
    const purchase = listForm || document.getElementById('form-product')
    const open = document.getElementById('ocn-quick-order-open')
    if (!form || !purchase || (!listForm && !open) || form.dataset.ready) return
    form.dataset.ready = '1'

    const dialog = form.closest('dialog')
    const node = key => dialog.querySelector('[data-qo-' + key + ']')
    const quantity = form.elements.namedItem('quantity')
    const productMax = quantity.max
    const range = node('range')
    const contacts = [...form.querySelectorAll('[data-qo-contact]')]
    const agree = form.elements.namedItem('agree')
    const sourceQty = purchase.elements.namedItem('quantity')
    const submit = form.querySelector('[type="submit"]')
    const options = node('options')
    const warning = node('warning')
    let changed = node('changed')
    // The theme cache may still serve the previous dialog after an upgrade.
    if (!changed) {
      changed = document.createElement('div')
      changed.hidden = true
      changed.tabIndex = -1
      changed.setAttribute('role', 'alert')
      dialog.append(changed)
    }
    const success = node('success')
    const recovery = node('recovery')
    const retry = node('retry')
    const edit = node('edit')
    const unit = node('unit')
    let timer, signature, pending, optionId, revision = 0, saving = false

    function choice() {
      const fields = [...purchase.querySelectorAll('[name^="option["]:not([type=hidden]):not(:disabled)')]
      const name = 'option[' + optionId + ']'
      const group = fields.filter(field => field.name === name || field.name === name + '[]')
      return group.find(field => field.checked) || group[0] || fields[0]
    }

    // Shows or clears the message under a field.
    function feedback(field, message) {
      const target = document.getElementById('error-qo-' + field.name)
      field.classList.toggle('is-invalid', !!message)
      field.setAttribute('aria-invalid', String(!!message))
      if (target) {
        target.textContent = message || ''
        target.classList.toggle('d-block', !!message)
      }
    }

    // Only the quote and submit routes receive the selected product fields.
    const address = form.querySelector('[data-address]')
    form.querySelector('[data-delivery]')?.addEventListener('change', event => {
      address.disabled = address.hidden = !event.target.checked
      quote()
    })
    address?.addEventListener('input', event => {
      if (event.target.name === 'delivery[country_id]') form.elements['delivery[zone_id]'].value = ''
      quote(300)
    })
    function selection() {
      const body = new FormData()
      if (address && !address.disabled) {
        for (const el of address.elements) body.set(el.name, el.value)
      }
      body.set('product_id', form.dataset.product)
      body.set('quick_order_token', form.dataset.token)
      body.set('quantity', quantity.value)
      for (const [key, value] of new FormData(purchase)) {
        if (key.startsWith('option[')) body.append(key, value)
      }
      return body
    }

    function errors(error, id) {
      const notice = typeof error === 'string' ? error : error?.warning || error?.option
      let first
      for (const field of [quantity, ...contacts, agree]) {
        if (!error?.[field.name]) continue
        feedback(field, error[field.name])
        first ||= field
      }
      warning.hidden = !notice && !!first
      warning.textContent = notice || form.dataset.failure
      if (listForm && error?.option) {
        optionId = id
        // Keep focus in the control while the buyer types.
        if (!form.contains(document.activeElement)) reveal(choice() || warning)
      } else if (error?.option && !edit.hidden) {
        optionId = id
        edit.setAttribute('aria-describedby', 'qo-warning')
        reveal(edit)
      } else {
        reveal(first || warning)
      }
    }

    const steps = form.dataset.steps === '1'
    let stage = 1
    function setStage(value) {
      if (!steps) return
      stage = value
      for (const block of form.querySelectorAll('[data-stage]')) {
        block.style.display = Number(block.dataset.stage) === stage ? '' : 'none'
      }
      form.querySelector('[data-next]').hidden = stage !== 1
      form.querySelector('[data-back]').hidden = stage === 1
      submit.hidden = stage === 1
    }
    if (steps) {
      setStage(1)
      form.querySelector('[data-back]').onclick = () => { setStage(1); reveal(contacts[0]) }
      form.querySelector('[data-next]').onclick = () => {
        for (const field of contacts.slice(0,2)) {
          validateContact(field)
          if (!field.validity.valid) {
            feedback(field, field.dataset.ocnRequiredMessage)
            return reveal(field)
          }
        }
        setStage(2)
        reveal(contacts.slice(2).find(input => !input.disabled) || agree)
      }
    }
    function reveal(target) {
      if (steps && target.closest('[data-stage]')) setStage(Number(target.closest('[data-stage]').dataset.stage))
      target.focus({ preventScroll: true })
      target.scrollIntoView({ block: 'center' })
    }

    function showOptions(items) {
      options.replaceChildren()
      for (const item of items || []) {
        const row = document.createElement('div')
        const key = document.createElement('dt')
        const value = document.createElement('dd')
        key.textContent = item.name + ' · '
        value.textContent = item.value
        row.append(key, value)
        options.append(row)
      }
      options.hidden = !options.childElementCount
    }

    function cancelQuote() {
      revision++
      clearTimeout(timer)
      signature = ''
      submit.disabled = true
    }

    // The article or form displayed on this page is no longer the one we can accept.
    function invalidateForm(message) {
      cancelQuote()
      if (message) changed.textContent = message
      pending = null
      agree.checked = false
      agree.disabled = true
      form.hidden = true
      recovery.hidden = true
      changed.hidden = false
      reveal(changed)
    }

    function updateLimits({ minimum, maximum } = {}) {
      if (Number.isInteger(minimum) && minimum > 0) quantity.min = String(minimum)
      if (Number.isInteger(maximum) && maximum >= 0) quantity.max = String(maximum)
      const message = range.dataset.minimum + ' ' + quantity.min + ' · ' + range.dataset.maximum + ' ' + quantity.max
      if (message !== range.textContent) range.textContent = message
      for (const button of form.querySelectorAll('[data-qo-step]')) {
        button.disabled = button.dataset.qoStep === '-1'
          ? quantity.valueAsNumber <= Number(quantity.min)
          : !!quantity.max && quantity.valueAsNumber >= Number(quantity.max)
      }
    }

    function quote(delay = 0) {
      if (!changed.hidden) return
      cancelQuote()
      const current = revision
      optionId = undefined
      edit.removeAttribute('aria-describedby')
      warning.hidden = true
      unit.hidden = true
      node('total').textContent = '—'
      updateLimits()
      if (!quantity.validity.valid) {
        const { rangeUnderflow, rangeOverflow } = quantity.validity
        let message = quantity.dataset.ocnRequiredMessage
        if (rangeUnderflow) message = quantity.dataset.minimumError.replace('%d', quantity.min)
        if (rangeOverflow) message = quantity.dataset.maximumError.replace('%d', quantity.max)
        feedback(quantity, message)
        return
      }
      feedback(quantity, '')
      node('total').textContent = form.dataset.loading
      timer = setTimeout(async () => {
        const json = await request(form.dataset.quote, selection())
        if (current !== revision || !dialog.open || !dialog.isConnected) return
        if (json?.form_changed) return invalidateForm(json.error?.warning)
        if (json?.methods && address) {
          for (const [key, list] of Object.entries(json.methods)) {
            const select = form.elements['delivery[' + (key === 'zones' ? 'zone_id' : key) + ']']
            const value = select.value
            select.replaceChildren(new Option('—', ''))
            for (const [id, name] of Object.entries(list)) select.add(new Option(name, id, false, id === value))
          }
          if (!json.signature) {
            node('total').textContent = '—'
            return
          }
        }
        if (json) updateLimits(json)
        if (!json?.signature || !json.total || json.error) {
          node('total').textContent = '—'
          if (json?.error?.option) range.textContent = ''
          errors(json?.error || (json ? null : form.dataset.failure), json?.option_id)
          return
        }
        node('product').textContent = json.name
        showOptions(json.options)
        node('total').textContent = json.total
        unit.hidden = Number(json.quantity) <= 1 || !json.price
        unit.querySelector('span').textContent = json.price
        signature = json.signature
        submit.disabled = false
      }, delay)
    }

    // The product form is checked by the browser first: required fields of the product page stop the dialog.
    function show(event) {
      event?.preventDefault()
      if (dialog.open || saving) return
      if (!listForm && !pending && changed.hidden && success.hidden && !purchase.checkValidity()) {
        purchase.reportValidity()
        return
      }
      dialog.showModal()
      fitKeyboard()
      dialog.scrollTop = 0
      if (!changed.hidden) return reveal(changed)
      if (pending) return reveal(retry)
      if (!success.hidden) return success.focus()
      // Limits for a previous option must not prevent checking a different selection.
      setStage(1)
      quantity.max = productMax
      quantity.value = sourceQty ? sourceQty.value : quantity.min
      edit.hidden = !!listForm || !choice()
      if (!listForm) node('product').textContent = document.querySelector('#product-info h1')?.textContent.trim() || ''
      showOptions([])
      quote()
    }

    if (listForm) {
      form.addEventListener('input', event => {
        if (!event.target.closest('[data-qo-choice]')) return
        quantity.max = productMax
        showOptions([])
        quote(200)
      })
    } else open.addEventListener('click', show)

    edit.addEventListener('click', () => {
      if (sourceQty && quantity.validity.valid) {
        sourceQty.value = quantity.value
        sourceQty.dispatchEvent(new Event('input', { bubbles: true }))
      }
      dialog.close()
      const target = choice()
      if (target) reveal(target)
    })
    for (const button of dialog.querySelectorAll('[data-qo-close]')) {
      button.addEventListener('click', () => { if (!saving) dialog.close() })
    }
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault() })
    // A queued close event can arrive after a keyboard user has reopened the dialog.
    dialog.addEventListener('close', () => { if (!dialog.open && !pending) cancelQuote() })
    // A click on the backdrop closes the dialog.
    dialog.addEventListener('mousedown', event => {
      const box = dialog.getBoundingClientRect()
      const outside = event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom
      if (event.target === dialog && outside && !saving) dialog.close()
    })
    for (const button of form.querySelectorAll('[data-qo-step]')) {
      button.addEventListener('click', () => {
        quantity.stepUp(Number(button.dataset.qoStep))
        quantity.dispatchEvent(new Event('input', { bubbles: true }))
      })
    }
    quantity.addEventListener('input', () => quote(200))

    function dependencies() {
      for (const group of form.querySelectorAll('[data-depends]')) {
        const visible = contacts.some(input => input.name === group.dataset.depends && !input.disabled &&
          input.value === group.dataset.equals && (input.tagName === 'SELECT' || input.checked))
        group.hidden = !visible
        for (const input of group.querySelectorAll('[data-qo-contact]')) input.disabled = !visible
      }
    }
    dependencies()
    function validateContact(field) {
      if (field.disabled) return
      const value = field.value.trim()
      let valid = !field.required || !!value
      if (field.dataset.mask && value) valid = value.length === field.dataset.mask.length
      if (field.name === 'telephone') valid = /^\+?[\d ()-]+$/.test(value) && /^\d{7,15}$/.test(value.replace(/\D/g, ''))
      if (field.name === 'name') valid = /\p{L}/u.test(value) && !/[<>]/.test(value)
      field.setCustomValidity(valid ? '' : field.dataset.ocnRequiredMessage)
    }
    for (const input of contacts) {
      input.addEventListener('input', () => {
        if (input.dataset.mask) {
          const digits = input.value.replace(/\D/g, '').split('')
          let text = ''
          for (const char of input.dataset.mask) {
            if (!digits.length) break
            text += char === '#' ? digits.shift() : char
          }
          if (text.length === input.dataset.mask.lastIndexOf('#') + 1) text += input.dataset.mask.slice(text.length)
          input.value = text
        }
        dependencies()
        validateContact(input)
        if (input.validity.valid) feedback(input, '')
      })
    }
    agree.addEventListener('change', () => { if (agree.checked) feedback(agree, '') })

    form.addEventListener('submit', event => {
      event.preventDefault()
      if (saving || pending || !success.hidden || !changed.hidden) return
      if (steps && stage === 1) return form.querySelector('[data-next]').click()
      dependencies()
      contacts.forEach(validateContact)
      for (const field of [...contacts, agree]) {
        feedback(field, field.validity.valid ? '' : field.dataset.ocnRequiredMessage)
      }
      const invalid = [...contacts, agree].find(field => !field.disabled && !field.validity.valid)
      if (invalid) {
        reveal(invalid)
        return
      }
      if (!signature || submit.disabled || !dialog.open) return
      const body = selection()
      for (const input of contacts) {
        if (input.disabled || (['radio','checkbox'].includes(input.type) && !input.checked)) continue
        body.set(input.name, input.value.trim())
      }
      body.set('website', form.elements.namedItem('website')?.value || '')
      body.set('agree', agree.checked ? '1' : '0')
      if (form.querySelector('[data-metrics]')?.checked) {
        body.set('analytics', '1')
        const query = new URLSearchParams(location.search)
        for (const key of ['utm_source','utm_medium','utm_campaign','utm_content','utm_term']) {
          if (query.has(key)) body.set(key, query.get(key).slice(0, 80))
        }
      }
      body.set('signature', signature)
      // Keep the exact request in memory until its outcome is known, even across dialog closes.
      pending = body
      send()
    })
    retry.addEventListener('click', send)

    async function send() {
      if (saving || !pending || !dialog.open) return
      saving = true
      retry.disabled = true
      warning.hidden = true
      form.inert = true
      form.setAttribute('aria-busy', 'true')
      node('close').disabled = true
      let json
      try {
        json = await request(form.action, pending)
      } finally {
        saving = false
        retry.disabled = false
        form.inert = false
        form.removeAttribute('aria-busy')
        node('close').disabled = false
      }
      if (!dialog.isConnected) return
      if (json?.form_changed) return invalidateForm(json.error?.warning)
      const confirmed = json?.success && json.order_id
      if (!confirmed && (!json?.error || json.retryable)) {
        form.hidden = true
        recovery.hidden = false
        reveal(retry)
        return
      }
      pending = null
      recovery.hidden = true
      if (confirmed) {
        cancelQuote()
        form.reset()
        form.hidden = true
        node('order').textContent = json.order_id
        success.querySelector('p').textContent = success.dataset?.message || json.success
        if (json.metrics) {
          try { if (json.metrics.ga4) window.gtag?.('event', 'quick_order_created') } catch {}
          try { if (json.metrics.counter) window.ym?.(Number(json.metrics.counter), 'reachGoal', 'quick_order_created') } catch {}
        }
        success.hidden = false
        success.focus()
        dialog.scrollTop = 0
      } else {
        form.hidden = false
        if (json.error.quantity || json.error.option) {
          cancelQuote()
          node('total').textContent = '—'
          unit.hidden = true
          updateLimits(json)
          if (json.error.option) range.textContent = ''
        }
        errors(json.error, json.option_id)
      }
    }
    if (listForm) return { show, retain: () => !!pending || !success.hidden }
    open.disabled = false
  }

  // Some mobile keyboards shrink only the visual viewport. Keep the focused
  // field reachable without interfering with pinch zoom or normal page scrolling.
  function fitKeyboard() {
    const view = globalThis.visualViewport
    const dialog = document.getElementById('ocn-quick-order-dialog')
    if (!view || !dialog?.open) return
    const covered = innerHeight - view.height
    if (view.scale !== 1 || covered < 1) {
      dialog.style.removeProperty('--qo-visible-height')
      dialog.style.removeProperty('top')
      dialog.style.removeProperty('bottom')
      return
    }
    dialog.style.setProperty('--qo-visible-height', view.height + 'px')
    dialog.style.top = view.offsetTop + 'px'
    dialog.style.bottom = Math.max(0, covered - view.offsetTop) + 'px'
    const field = document.activeElement
    if (dialog.contains(field) && field.matches('input, textarea')) {
      const rect = field.getBoundingClientRect()
      const bounds = dialog.getBoundingClientRect()
      if (rect.top < bounds.top || rect.bottom > bounds.bottom) {
        field.scrollIntoView({ block: 'center' })
      }
    }
  }

  function lists(template) {
    const retained = new Map()
    let loading = false

    async function launch(button, id) {
      if (loading || document.querySelector('.ocn-quick-order-dialog')) return
      let entry = retained.get(id)
      const notice = button.nextElementSibling
      notice.hidden = true
      if (!entry) {
        loading = true
        button.setAttribute('aria-busy', 'true')
        const body = new FormData()
        body.set('product_id', id)
        const result = await request(template.dataset.url, body)
        loading = false
        button.removeAttribute('aria-busy')
        if (!button.isConnected) return
        const fragment = document.createElement('template')
        fragment.innerHTML = result?.html || ''
        const dialog = fragment.content.querySelector('dialog')
        const form = dialog?.querySelector('#ocn-quick-order-form')
        if (!form || (id === '0' ? form.dataset.basket !== '1' : form.dataset.product !== id)) {
          notice.textContent = result?.error || template.dataset.failure
          notice.hidden = false
          return
        }
        entry = { dialog, ...init(form) }
      }
      const { dialog, show, retain } = entry
      document.body.append(dialog)
      dialog.addEventListener('close', () => {
        dialog.remove()
        if (id === '0' && !dialog.querySelector('[data-qo-success]').hidden) {
          location.reload()
          return
        }
        if (retain()) retained.set(id, entry)
        button.focus({ preventScroll: true })
      }, { once: true })
      show()
    }

    if (template.dataset.basket === '1') {
      const attachCart = () => {
        const cart = document.querySelector('#shopping-cart, #checkout-cart')
        if (!cart || cart.querySelector('[data-order-cart]')) return
        const checkout = cart.querySelector('a[href*="checkout/checkout" i],a[href*="checkout%2Fcheckout" i],#button-checkout,.text-end > a.btn-primary,.text-end > a.btn-solid')
        if (!checkout) return
        const button = template.content.querySelector('button').cloneNode(true)
        button.dataset.orderCart = '1'
        button.classList.add('mt-2')
        const notice = document.createElement('div')
        notice.className = 'text-danger small'
        notice.setAttribute('role','alert')
        notice.hidden = true
        checkout.after(button,notice)
        button.onclick = () => launch(button,'0')
      }
      attachCart()
      new MutationObserver(attachCart).observe(document.body,{childList:true,subtree:true})
      return
    }
    const pending = new Set()
    let scheduled = false
    async function filterTiles() {
      scheduled = false
      const inputs = [...pending].filter(input => input.isConnected)
      pending.clear()
      const ids = [...new Set(inputs.map(input => input.value))]
      while (ids.length) {
        const body = new FormData()
        body.set('ids', ids.splice(0, 100).join(','))
        const result = await request(template.dataset.visibility, body)
        if (!Array.isArray(result?.ids)) continue
        const allowed = new Set(result.ids.map(String))
        for (const input of inputs) {
          if (input.isConnected && allowed.has(input.value)) attach(input)
        }
      }
    }

    function decorate(root) {
      for (const input of root.querySelectorAll('.product-thumb form input[name="product_id"], .ocn-product-card form input[name="product_id"], form:is([id^="form-product-"], [id^="form-wish-"]) input[name="product_id"]')) {
        const form = input.form
        if (!form || form.dataset.qoBound || !/^[1-9]\d*$/.test(input.value)) continue
        if (!template.dataset.visibility) attach(input)
        else {
          pending.add(input)
          if (!scheduled) queueMicrotask(filterTiles)
          scheduled = true
        }
      }
    }

    function attach(input) {
      const form = input.form
      if (!form || form.dataset.qoBound) return
      const button = template.content.querySelector('button').cloneNode(true)
      const notice = document.createElement('div')
      notice.hidden = true
      notice.setAttribute('role', 'alert')
      const heading = form.closest('.product-thumb, .ocn-product-card')?.querySelector('h4 a, h3 a')
      const title = (heading || form.closest('td')?.querySelector('a[href]'))?.textContent.trim()
      if (title) button.setAttribute('aria-label', button.textContent.trim() + ' — ' + title)
      button.dataset.qoListOpen = input.value
      button.addEventListener('click', () => launch(button, input.value))
      // Both themes reserve the cart area for their own controls. AI Simple
      // turns extra footer buttons into absolutely positioned 40px icons.
      const description = form.closest('.product-thumb, .ocn-product-card')?.querySelector('.description, .card-body')
      if (button.dataset.qoPosition === 'heading' && heading) heading.closest('h3, h4').after(button, notice)
      else if (description) description.append(button, notice)
      else form.after(button, notice)
      form.dataset.qoBound = '1'
    }
    decorate(document)
    new MutationObserver(records => {
      for (const record of records) {
        for (const node of record.addedNodes) if (node.nodeType === 1) decorate(node)
      }
    }).observe(document.body, { childList: true, subtree: true })
  }

  // A theme may replace the page content without a reload: bind each new form once.
  function watch() {
    const template = document.getElementById('ocn-quick-order-list')
    if (template?.content) lists(template)
    else init()
    globalThis.visualViewport?.addEventListener('resize', fitKeyboard)
    globalThis.visualViewport?.addEventListener('scroll', fitKeyboard)
    if (!template?.content) new MutationObserver(() => init()).observe(document.body, { childList: true, subtree: true })
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', watch)
  else watch()
})()

document.addEventListener('click', async event => {
  const button = event.target.closest('[data-wait] button')
  if (!button || button.disabled) return
  const box = button.closest('[data-wait]')
  const {wait, id, csrf} = box.dataset
  button.disabled = true
  try {
    const response = await fetch(wait, {method:'POST', mode:'same-origin', redirect:'error',
      body:new URLSearchParams({csrf, product_id:id, allow:button.value})})
    const result = await response.json()
    box.querySelector('p').textContent = result.success || result.error
  } catch {
    box.querySelector('p').textContent = '⚠'
  } finally { button.disabled = false }
})
