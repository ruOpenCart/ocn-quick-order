// node tests/dialog.mjs — exercise the actual storefront script without a browser or network.
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { setImmediate as flush } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

const script = readFileSync(new URL('../ocn_quick_order.ocmod/catalog/view/javascript/quick_order.js', import.meta.url), 'utf8')
const nodes = new Map()
function get(id) {
  if (!nodes.has(id)) nodes.set(id, Object.assign(new EventTarget(), {
    name: id, textContent: '', dataset: {}, hidden: true, validity: { valid: true },
    classList: { toggle() {} }, attributes: {},
    setAttribute(key, value) { this.attributes[key] = value }, removeAttribute(key) { delete this.attributes[key] },
    setCustomValidity(message) { this.validity.valid = !message },
    querySelector: get, querySelectorAll: () => [], replaceChildren() { this.children = [] },
    append(child) { this.children.push(child) }, reset() {},
    focus() { this.focused = true }, scrollIntoView() { this.scrolled = true }
  }))
  return nodes.get(id)
}
const emit = (node, type) => node.dispatchEvent(new Event(type, { cancelable: true }))
const part = key => get('[data-qo-' + key + ']')
const contacts = ['telephone', 'name', 'callback_time', 'email', 'comment', 'captcha'].map(get)
const steps = ['-1', '1'].map(qoStep => ({ dataset: { qoStep }, addEventListener() {} }))
const quantity = Object.assign(get('quantity'), {
  min: '1', max: '12', dataset: { ocnRequiredMessage: 'Whole number', minimumError: 'At least %d', maximumError: 'At most %d' }
})
Object.defineProperty(quantity, 'valueAsNumber', { get() { return Number(this.value) } })
Object.defineProperty(quantity, 'validity', { get() {
  const rangeUnderflow = this.valueAsNumber < Number(this.min)
  const rangeOverflow = this.valueAsNumber > Number(this.max)
  return { valid: !rangeUnderflow && !rangeOverflow && Number.isInteger(this.valueAsNumber), rangeUnderflow, rangeOverflow }
} })
part('range').dataset = { minimum: 'Minimum', maximum: 'Available' }
const open = get('ocn-quick-order-open')
const viewport = Object.assign(new EventTarget(), { height: 640, offsetTop: 0, scale: 1 })
const dialog = Object.assign(get('dialog'), {
  isConnected: true,
  style: { setProperty(key, value) { this[key] = value }, removeProperty(key) { delete this[key] } },
  contains: field => contacts.includes(field),
  getBoundingClientRect: () => ({ top: 10, bottom: viewport.height - 10 }),
  showModal() { this.open = true },
  close() { this.open = false; emit(this, 'close') }
})
nodes.set('ocn-quick-order-dialog', dialog)
const form = Object.assign(get('ocn-quick-order-form'), {
  querySelectorAll: selector => selector === '[data-qo-contact]' ? contacts : selector === '[data-depends]' ? [] : steps,
  elements: { namedItem: get }, closest: () => dialog, action: 'submit', hidden: false,
  dataset: { token: 'original', quote: 'quote', product: '5' }
})
const checkbox = Object.assign(get('checked'), { name: 'option[7][]', checked: true })
const radio = Object.assign(get('radio'), { name: 'option[8]' })
const purchase = Object.assign(get('form-product'), {
  elements: { namedItem: () => ({ value: '2', dispatchEvent() {} }) }, checkValidity: () => true,
  querySelectorAll: () => [get('option[1]'), get('option[7][]'), checkbox, radio],
  options: [['option[1][]', '3'], ['option[1][]', '4']]
})
get('telephone').value = '123456789'
get('name').value = ''
get('name').dataset.ocnRequiredMessage = 'Required'
Object.assign(get('callback_time'), { required: true, value: '   ', dataset: { ocnRequiredMessage: 'Specify a time' } })
get('comment').value = '   '
get('email').value = 'test@example.invalid'
get('agree').checked = true
Object.assign(get('captcha'), { required: true, value: '', dataset: { ocnRequiredMessage: 'Solve the sum' } })
get('website').value = ''

let timeout
const calls = []
const replies = [
  { error: { option: 'Out of stock' }, option_id: 7 },
  { error: { option: 'Please select' }, option_id: 8 },
  { error: { quantity: 'Only one available' }, minimum: 1, maximum: 1 },
  { signature: 'price', total: '10', maximum: 1 },
  { signature: 'new-price', total: '20', minimum: 2, maximum: 5, options: [{ name: 'Note', value: 'First\n<second>' }] },
  { error: { captcha: 'Incorrect answer' } },
  { error: { email: 'Check email', comment: 'Check comment' } },
  'timeout',
  { error: { warning: 'Busy' }, retryable: true },
  { success: 'Done', order_id: 27 }
]
const document = { getElementById: get, querySelector: get, createElement: () => ({ append(...items) { this.children = items } }) }
runInNewContext(script, {
  document, visualViewport: viewport, innerHeight: 640,
  MutationObserver: class { observe() {} },
  FormData: class extends FormData {
    constructor(source) {
      super()
      for (const [name, value] of source?.options || []) this.append(name, value)
    }
  },
  AbortController, Event,
  setTimeout(fn, delay) {
    if (delay <= 200) return setImmediate(fn)
    timeout = fn
    return fn
  },
  clearTimeout(id) {
    if (id === timeout) timeout = undefined
    else if (id) clearImmediate(id)
  },
  fetch(url, { body, signal }) {
    calls.push([url, [...body]])
    const reply = replies.shift()
    if (reply === 'timeout') return new Promise((_, reject) => signal.addEventListener('abort', reject))
    return { json: async () => reply }
  }
})

for (const target of [checkbox, radio]) {
  emit(open, 'click')
  await flush()
  assert.equal(part('edit').attributes['aria-describedby'], 'qo-warning')
  assert.ok(part('edit').focused)
  emit(part('edit'), 'click')
  assert.ok(target.focused && target.scrolled)
}
assert.equal(get('option[1]').focused, undefined)
calls.length = 0
emit(open, 'click')
emit(dialog, 'close') // queued event from the previous opening
await flush()
assert.equal(calls.length, 1, 'late close must not cancel the new quote')
assert.equal(part('edit').attributes['aria-describedby'], undefined)
document.activeElement = get('comment')
Object.assign(document.activeElement, {
  matches: () => true, getBoundingClientRect: () => ({ top: 380, bottom: 460 })
})
viewport.height = 270
emit(viewport, 'resize')
assert.equal(dialog.style['--qo-visible-height'], '270px')
assert.ok(document.activeElement.scrolled)
viewport.height = 640
emit(viewport, 'resize')
assert.equal(dialog.style['--qo-visible-height'], undefined)
document.activeElement = null
assert.equal(timeout, undefined)
assert.equal(quantity.max, '1')
assert.equal(get('error-qo-quantity').textContent, 'Only one available')
assert.equal(steps[1].disabled, true)
assert.equal(steps[0].disabled, false)
assert.equal(get('[type="submit"]').disabled, true)
for (const [value, message] of [['0', 'At least 1'], ['3', 'At most 1']]) {
  quantity.value = value
  emit(quantity, 'input')
  assert.equal(get('error-qo-quantity').textContent, message)
}
quantity.value = '1'
emit(quantity, 'input')
await flush()
assert.equal(get('[type="submit"]').disabled, false)
assert.equal(part('range').textContent, 'Minimum 1 · Available 1')
emit(part('edit'), 'click')
purchase.options = [['option[1][]', '6'], ['option[1][]', '7'], ['option[2]', 'Text'], ['option[3]', 'First\n<second>'],
  ['option[4]', '12:30'], ['option[5]', '2026-12-27T12:30']]
emit(open, 'click')
await flush()
assert.equal(quantity.max, '5', 'reopening must clear previous option limit')
assert.equal(quantity.min, '2')
assert.equal(steps[0].disabled, true)
assert.equal(part('options').children[0].children[1].textContent, 'First\n<second>')
assert.deepEqual(calls[2][1].slice(-purchase.options.length), purchase.options)
assert.equal(steps[1].disabled, false)
assert.equal(calls.length, 3)
for (const [, data] of calls) assert.ok(!data.some(([key]) => key === 'website' || contacts.some(field => field.name === key)))
calls.length = 0
emit(form, 'submit')
assert.ok(get('name').focused && get('name').scrolled)
get('name').value = 'Test'
emit(form, 'submit')
assert.equal(calls.length, 0)
assert.ok(get('callback_time').focused)
get('callback_time').value = ' 14:00–16:00 '
emit(form, 'submit')
assert.equal(calls.length, 0)
assert.equal(get('error-qo-captcha').textContent, 'Solve the sum')
get('captcha').value = '21'
get('captcha').focused = false
emit(form, 'submit')
await flush()
assert.equal(get('error-qo-captcha').textContent, 'Incorrect answer')
assert.ok(get('captcha').focused)
assert.equal(Object.fromEntries(calls[0][1]).captcha, '21')
assert.equal(Object.fromEntries(calls[0][1]).website, '')
get('captcha').value = '20'
emit(get('captcha'), 'input')
assert.equal(get('error-qo-captcha').textContent, '')
calls.length = 0
emit(form, 'submit')
await flush()
assert.equal(get('error-qo-comment').textContent, 'Check comment')
assert.ok(get('email').focused)
assert.equal(Object.fromEntries(calls[0][1]).comment, '')
get('comment').value = ' Call first '
get('email').value = 'new@example.invalid'
emit(form, 'submit')
emit(form, 'submit')
assert.equal(calls.length, 2)
assert.equal(Object.fromEntries(calls[1][1]).comment, 'Call first')
assert.equal(Object.fromEntries(calls[1][1]).callback_time, '14:00–16:00')
assert.equal(Object.fromEntries(calls[1][1]).email, 'new@example.invalid')
assert.equal(Object.fromEntries(calls[1][1]).captcha, '20')
assert.deepEqual(calls[1][1].filter(([name]) => name.startsWith('option[')), purchase.options)
assert.equal(form.inert, true)
assert.equal(emit(dialog, 'cancel'), false)
timeout()
await flush()
assert.equal(form.inert, false)
assert.equal(emit(dialog, 'cancel'), true)
assert.equal(part('recovery').hidden, false)
assert.equal(form.hidden, true)

dialog.close()
purchase.checkValidity = () => false
purchase.options = []
form.dataset.token = 'changed'
get('quantity').value = '9'
get('telephone').value = '987654321'
get('captcha').value = '42'
emit(open, 'click')
await flush()
assert.equal(dialog.open, true)
assert.equal(calls.length, 2, 'reopening must not send or recalculate')
emit(part('retry'), 'click')
emit(part('retry'), 'click')
await flush()
assert.equal(calls.length, 3)
assert.equal(part('recovery').hidden, false)
emit(part('retry'), 'click')
await flush()
assert.deepEqual(calls[2], calls[1])
assert.deepEqual(calls[3], calls[1])
assert.equal(part('order').textContent, 27)
assert.equal(part('success').hidden, false)
assert.equal(part('recovery').hidden, true)
assert.equal(timeout, undefined)

// Simulate a consent change on quote or submit, including reopening the stale dialog.
for (const stage of ['quote', 'submit']) {
  dialog.close()
  quantity.min = '1'
  form.hidden = false
  part('success').hidden = true
  part('changed').hidden = true
  get('agree').checked = true
  get('agree').disabled = false
  purchase.checkValidity = () => true
  calls.length = 0
  if (stage === 'submit') replies.push({ signature: 'new', total: '10' })
  replies.push({ form_changed: true, error: { warning: 'Reload' } })
  emit(open, 'click')
  await flush()
  if (stage === 'submit') {
    emit(form, 'submit')
    await flush()
  }
  assert.equal(get('agree').checked, false)
  assert.equal(get('agree').disabled, true)
  assert.equal(get('[type="submit"]').disabled, true)
  assert.equal(part('changed').hidden, false)
  assert.equal(form.hidden, true)
  const count = calls.length
  dialog.close()
  emit(open, 'click')
  emit(quantity, 'input')
  emit(form, 'submit')
  await flush()
  assert.equal(calls.length, count)
}
console.log('OK: options, fields, CAPTCHA, timeout, retry, success and consent changes')
