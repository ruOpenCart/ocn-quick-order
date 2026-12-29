(() => {
  'use strict'
  const desk = document.querySelector('#qo-desk')
  const dialog = desk.querySelector('dialog')
  const form = dialog.querySelector('form')
  const batch = desk.querySelector('[data-batch]')
  const all = batch.querySelector('[data-all]')
  const checks = [...batch.querySelectorAll('tbody input[type=checkbox]')]
  const labels = desk.dataset
  let busy = false
  let revision, order

  async function request(url, data, done) {
    if (busy) return
    busy = true
    const alert = (dialog.open ? dialog : desk).querySelector('[role=alert]')
    alert.hidden = true
    try {
      const response = await fetch(url, {method:'POST', body:data, mode:'same-origin', redirect:'error'})
      const result = await response.json()
      if (!response.ok || result.error) throw new Error()
      done(result)
    } catch {
      alert.textContent = labels.failed
      alert.hidden = false
      alert.scrollIntoView({block:'nearest'})
    } finally {
      busy = false
    }
  }
  const refresh = () => location.reload()
  const sync = () => {
    form.elements.due.disabled = ['done','declined'].includes(form.elements.outcome.value)
    form.elements.due.required = form.elements.outcome.value === 'later'
  }
  form.elements.outcome.addEventListener('change', sync)
  dialog.querySelector('[data-close]').onclick = () => dialog.close()
  for (const btn of desk.querySelectorAll('[data-edit]')) {
    btn.onclick = () => request(labels.calls, new URLSearchParams({order:btn.dataset.edit}), data => {
      const item = data.current
      order = btn.dataset.edit
      revision = item.revision || '0'
      dialog.querySelector('h2').textContent = '#' + order
      dialog.querySelector('[role=alert]').hidden = true
      form.elements.manager.value = item.manager_id || '0'
      form.elements.outcome.value = item.outcome || 'open'
      form.elements.due.value = item.due || ''
      form.elements.note.value = item.note || ''
      sync()
      dialog.showModal()
    })
  }
  form.onsubmit = event => {
    event.preventDefault()
    const data = new FormData(form)
    data.set('order', order)
    data.set('save', '1')
    data.set('revision', revision)
    request(labels.calls, data, refresh)
  }
  batch.onchange = event => {
    if (event.target === all) for (const input of checks) input.checked = all.checked
    const count = checks.filter(input => input.checked).length
    all.checked = count > 0 && count === checks.length
    all.indeterminate = count > 0 && !all.checked
    batch.elements.owner.disabled = batch.elements.action.value !== 'owner'
    batch.querySelector('button:not([type])').disabled = !count
  }
  batch.onsubmit = event => {
    event.preventDefault()
    const count = checks.filter(input => input.checked).length
    if (count && confirm(labels.confirm + ' (' + count + ')')) request(labels.work, new FormData(batch), refresh)
  }
  for (const btn of desk.querySelectorAll('[data-again]')) {
    btn.onclick = () => { if (confirm(labels.retry)) request(labels.work, new URLSearchParams({retry:btn.dataset.again}), refresh) }
  }
})()
