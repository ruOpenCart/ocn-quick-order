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
  const actions = new Map([...desk.querySelector('[data-actions]').content.querySelectorAll('span')].map(el => [el.dataset.code, el.textContent]))
  function history(item, managers) {
    const list = dialog.querySelector('[data-log]')
    list.replaceChildren()
    for (const entry of item.activity || []) {
      const li = document.createElement('li')
      li.textContent = [entry.created, managers[entry.actor] || '#' + entry.actor, actions.get(entry.action)].join(' · ')
      list.append(li)
    }
  }
  function edit(id, later = false) {
    request(labels.calls, new URLSearchParams({order:id, desk:'1'}), data => {
      const item = data.current
      order = id
      history(item, data.managers)
      dialog.querySelector('[data-phone]').hidden = !item.tel
      for (const link of dialog.querySelectorAll('[data-dial]')) {
        const mode = link.dataset.dial
        link.hidden = !item[mode]
        link.removeAttribute('href')
        if (item[mode]) link.href = item[mode]
        link.onclick = event => {
          if (busy) return event.preventDefault()
          request(labels.calls, new URLSearchParams({order, desk:'1', dial:mode}), r => history(r.current, r.managers))
        }
      }
      revision = item.revision || '0'
      dialog.querySelector('h2').textContent = '#' + order
      dialog.querySelector('[role=alert]').hidden = true
      form.elements.manager.value = item.manager_id || '0'
      form.elements.outcome.value = later ? 'later' : item.outcome || 'open'
      form.elements.due.value = item.due || ''
      form.elements.note.value = item.note || ''
      sync()
      dialog.showModal()
    })
  }
  for (const btn of desk.querySelectorAll('[data-edit],[data-card-edit]')) {
    btn.onclick = () => edit(btn.dataset.edit || btn.dataset.cardEdit)
  }
  const board = desk.querySelector('[data-board]')
  const key = 'ocn-quick-order-' + location.pathname + '-' + labels.key
  const views = desk.querySelectorAll('[data-view]')
  function view(name) {
    board.hidden = name !== 'board'
    batch.hidden = !board.hidden
    for (const btn of views) {
      btn.classList.toggle('active', btn.dataset.view === name)
      btn.setAttribute('aria-pressed', String(btn.dataset.view === name))
    }
  }
  for (const btn of views) btn.onclick = () => {
    view(btn.dataset.view)
    try { localStorage.setItem(key + '-view', btn.dataset.view) } catch {}
  }
  try { view(localStorage.getItem(key + '-view') || 'table') } catch { view('table') }
  const filters = desk.querySelector('form[method=get]')
  const saved = desk.querySelector('[data-filters]')
  const remove = desk.querySelector('[data-remove]')
  const save = desk.querySelector('[data-preset]')
  const names = ['manager','state','priority']
  const presets = new Map()
  function render() {
    saved.length = 1
    for (const name of presets.keys()) saved.add(new Option(name, name))
    remove.disabled = true
  }
  function persist() {
    try { localStorage.setItem(key, JSON.stringify([...presets])) } catch { save.disabled = true }
    render()
  }
  try {
    for (const [name, values] of JSON.parse(localStorage.getItem(key) || '[]')) {
      if (Array.isArray(values) && values.length === 3) presets.set(name, values)
    }
  } catch { save.disabled = true }
  render()
  save.onclick = () => {
    const name = prompt(save.textContent)?.trim().slice(0, 40)
    if (!name) return
    presets.set(name, names.map(n => filters.elements[n].value))
    persist()
  }
  saved.onchange = () => {
    const values = presets.get(saved.value)
    remove.disabled = !values
    if (values) names.forEach((name, i) => { filters.elements[name].value = values[i] })
  }
  remove.onclick = () => { presets.delete(saved.value); persist() }
  const store = filters.elements.store_id.value
  filters.elements.store_id.onchange = () => {
    saved.disabled = save.disabled = remove.disabled = filters.elements.store_id.value !== store
  }
  let dragging
  function move(card, action) {
    const id = card.dataset.ticket
    if (!action || action === card.closest('[data-lane]').dataset.lane) return
    if (action === 'later') return edit(id, true)
    if (!['urgent','normal'].includes(action) && !confirm(labels.moveConfirm)) return
    const data = new URLSearchParams({action})
    data.set('items[' + id + ']', card.dataset.rev)
    request(labels.work, data, refresh)
  }
  for (const card of board.querySelectorAll('[data-ticket]')) {
    const flag = card.querySelector('[data-flag]')
    flag.onclick = () => move(card, flag.dataset.flag)
    card.querySelector('[data-move]').onchange = e => {
      const action = e.target.value
      e.target.value = ''
      move(card, action)
    }
    card.ondragstart = e => {
      if (e.target !== card) return e.preventDefault()
      dragging = card
      e.dataTransfer.setData('text/plain', card.dataset.ticket)
    }
    card.ondragend = () => { dragging = null }
  }
  for (const lane of board.querySelectorAll('[data-lane]')) {
    lane.ondragover = e => { if (dragging) e.preventDefault() }
    lane.ondrop = e => {
      e.preventDefault()
      if (dragging) move(dragging, lane.dataset.lane)
      dragging = null
    }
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
