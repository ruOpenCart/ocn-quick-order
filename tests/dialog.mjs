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
    classList: { toggle() {} }, setAttribute() {}, removeAttribute() {}, getAttribute() {},
    setCustomValidity(message) { this.validity.valid = !message },
    querySelector: get, querySelectorAll: () => [], replaceChildren() {}, reset() {},
    focus() { this.focused = true }, scrollIntoView() { this.scrolled = true }
  }))
  return nodes.get(id)
}
const emit = (node, type) => node.dispatchEvent(new Event(type, { cancelable: true }))
const part = key => get('[data-qo-' + key + ']')
const contacts = ['telephone', 'name', 'callback_time', 'email', 'comment'].map(get)
const steps = ['-1', '1'].map(qoStep => ({ dataset: { qoStep }, addEventListener() {} }))
const quantity = Object.assign(get('quantity'), {
  min: '1', max: '12', dataset: { ocnRequiredMessage: 'Check stock' }
})
Object.defineProperty(quantity, 'valueAsNumber', { get() { return Number(this.value) } })
Object.defineProperty(quantity, 'validity', { get() { return { valid: this.valueAsNumber >= Number(this.min) && this.valueAsNumber <= Number(this.max) } } })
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
  querySelectorAll: selector => selector === '[data-qo-contact]' ? contacts : steps,
  elements: { namedItem: get }, closest: () => dialog, action: 'submit', hidden: false,
  dataset: { token: 'original', quote: 'quote', product: '5' }
})
const purchase = Object.assign(get('form-product'), {
  elements: { namedItem: () => ({ value: '2', dispatchEvent() {} }) }, checkValidity: () => true,
  querySelector: () => null,
  options: [['option[1][]', '3'], ['option[1][]', '4']]
})
get('telephone').value = '123456789'
get('name').value = ''
get('name').dataset.ocnRequiredMessage = 'Required'
Object.assign(get('callback_time'), { required: true, value: '   ', dataset: { ocnRequiredMessage: 'Specify a time' } })
get('comment').value = '   '
get('email').value = 'test@example.invalid'
get('agree').checked = true

let timeout
const calls = []
const replies = [
  { error: { quantity: 'Only one available' }, maximum: 1 },
  { signature: 'price', total: '10', maximum: 1 },
  { signature: 'new-price', total: '20', maximum: 5 },
  { error: { email: 'Check email', comment: 'Check comment' } },
  'timeout',
  { error: { warning: 'Busy' }, retryable: true },
  { success: 'Done', order_id: 27 }
]
const document = { getElementById: get, querySelector: get }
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
  clearTimeout(id) { if (id === timeout) timeout = undefined },
  fetch(url, { body, signal }) {
    calls.push([url, [...body]])
    const reply = replies.shift()
    if (reply === 'timeout') return new Promise((_, reject) => signal.addEventListener('abort', reject))
    return { json: async () => reply }
  }
})

emit(open, 'click')
await flush()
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
quantity.value = '1'
emit(quantity, 'input')
await flush()
assert.equal(get('[type="submit"]').disabled, false)
assert.equal(part('range').textContent, 'Minimum 1 · Available 1')
emit(part('edit'), 'click')
purchase.options = [['option[1][]', '6'], ['option[1][]', '7']]
emit(open, 'click')
await flush()
assert.equal(quantity.max, '5', 'reopening must clear previous option limit')
assert.equal(steps[1].disabled, false)
assert.equal(calls.length, 3)
for (const [, data] of calls) assert.ok(!data.some(([key]) => contacts.some(field => field.name === key)))
calls.length = 0
emit(form, 'submit')
assert.ok(get('name').focused && get('name').scrolled)
get('name').value = 'Test'
emit(form, 'submit')
assert.equal(calls.length, 0)
assert.ok(get('callback_time').focused)
get('callback_time').value = ' 14:00–16:00 '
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
console.log('OK: option limits, quantity correction, configurable fields, validation, timeout, reopen, explicit retries and confirmed order')
