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
const open = get('ocn-quick-order-open')
const dialog = Object.assign(get('dialog'), {
  isConnected: true,
  showModal() { this.open = true },
  close() { this.open = false; emit(this, 'close') }
})
const form = Object.assign(get('ocn-quick-order-form'), {
  elements: { namedItem: get }, closest: () => dialog, action: 'submit', hidden: false,
  dataset: { token: 'original', quote: 'quote', product: '5' }
})
const purchase = Object.assign(get('form-product'), {
  elements: { namedItem: () => ({ value: '2' }) }, checkValidity: () => true,
  options: [['option[1][]', '3'], ['option[1][]', '4']]
})
get('telephone').value = '123456789'
get('name').value = ''
get('name').dataset.ocnRequiredMessage = 'Required'
get('agree').checked = true

let timeout
const calls = []
const replies = [
  { signature: 'price', total: '10' },
  'timeout',
  { error: { warning: 'Busy' }, retryable: true },
  { success: 'Done', order_id: 27 }
]
runInNewContext(script, {
  document: { getElementById: get, querySelector: get },
  MutationObserver: class { observe() {} },
  FormData: class extends FormData {
    constructor(source) {
      super()
      for (const [name, value] of source?.options || []) this.append(name, value)
    }
  },
  AbortController,
  setTimeout(fn, delay) {
    if (delay === 0) return setImmediate(fn)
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
assert.equal(timeout, undefined)
emit(form, 'submit')
assert.ok(get('name').focused && get('name').scrolled)
assert.equal(calls.length, 1)
get('name').value = 'Test'
emit(form, 'submit')
emit(form, 'submit')
assert.equal(calls.length, 2)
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
console.log('OK: validation, timeout, reopen, explicit retries, original payload and confirmed order')
