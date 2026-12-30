(() => {
  'use strict'
  const desk = document.querySelector('#qo-desk')
  const dialog = desk.querySelector('dialog')
  const form = dialog.querySelector('form')
  const batch = desk.querySelector('[data-batch]')
  const all = batch.querySelector('[data-all]')
  const checks = [...batch.querySelectorAll('tbody input[type=checkbox]')]
  const labels = desk.dataset
  if (labels.noMail === '1') desk.querySelectorAll('[data-dispatch]').forEach(el => el.disabled = true)
  if (labels.readonly === '1') {
    desk.querySelectorAll('[data-batch] input,[data-batch] select,[data-batch] button[type=submit],dialog input,dialog textarea,dialog select,dialog button[type=submit]').forEach(el => el.disabled = true)
    desk.querySelectorAll('[data-issue],[data-again],[data-recover],[data-sync],[data-flag],[data-move],button[data-all]').forEach(el => el.disabled = true)
    desk.querySelectorAll('[data-ticket]').forEach(el => el.draggable = false)
  }
  let busy = false
  let revision, order

  async function request(url, data, done) {
    if (busy) return
    if (labels.readonly === '1' && (url !== labels.calls || [...data.keys()].some(key => !['order','desk','page','phone'].includes(key)))) return
    if (labels.noMail === '1' && data.has('dispatch')) return
    busy = true
    const alert = (dialog.open ? dialog : desk).querySelector('[role=alert]')
    alert.hidden = true
    try {
      const response = await fetch(url, {method:'POST', body:data, mode:'same-origin', redirect:'error'})
      const result = await response.json()
      if (!response.ok || result.error) {
        if (typeof result.error === 'string' && data.has('dispatch')) {
          alert.textContent = result.error
          alert.hidden = false
          alert.scrollIntoView({block:'nearest'})
          return
        }
        throw new Error()
      }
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
    if (form.elements.reason) form.querySelector('[data-reason]').hidden = form.elements.outcome.value !== 'declined'
    form.elements.due.disabled = labels.readonly === '1' || ['done','declined'].includes(form.elements.outcome.value)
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
      li.textContent = [entry.created + ' UTC', Number(entry.actor) ? managers[entry.actor] || '#' + entry.actor : '',
          actions.get(entry.action), entry.mail ? actions.get('mail_' + entry.mail) : ''].filter(Boolean).join(' · ')
      if (entry.action === 'edited' && entry.previous && entry.updated) {
        const change = document.createElement('div')
        change.className = 'small text-break'
        change.textContent = entry.previous + ' → ' + entry.updated
        li.append(change)
      }
      list.append(li)
    }
  }
  function customer(item) {
    const modify = dialog.querySelector('[data-modify]')
    if (modify) {
      modify.hidden = !item.editable
      modify.href = modify.dataset.modify + order + '#order-product'
      const lines = dialog.querySelector('[data-order-lines]')
      lines.replaceChildren()
      for (const line of item.lines || []) {
        const li = document.createElement('li')
        li.textContent = line.name + ' × ' + line.quantity
        if (line.price) li.textContent += ' · ' + line.price
        for (const option of line.options || []) {
          const detail = document.createElement('div')
          detail.className = 'small text-muted'
          detail.textContent = option
          li.append(detail)
        }
        lines.append(li)
      }
    }
    const open = dialog.querySelector('[data-inline]')
    if (open) {
      const native = desk.querySelector('[data-native]')
      const frame = native.querySelector('iframe')
      dialog.querySelector('[data-stored]').textContent = item.order_total || ''
      open.hidden = !item.editable || !item.snapshot
      const id = order
      const review = callback => request(labels.calls, new URLSearchParams({order:id, desk:'1'}), data => {
        if (!dialog.open || order !== id) return
        customer(data.current)
        history(data.current, data.managers)
        callback(data.current)
      })
      open.onclick = () => review(current => {
        if (!current.editable || !current.snapshot || current.snapshot !== item.snapshot ||
            String(current.revision || 0) !== String(item.revision || 0)) {
          open.hidden = true
          const warning = dialog.querySelector('[role=alert]')
          warning.textContent = open.dataset.stale
          warning.hidden = false
          warning.scrollIntoView({block:'nearest'})
          return
        }
        const url = new URL(modify.href)
        if (url.origin !== location.origin) throw new Error()
        open.hidden = true
        frame.onload = () => {
          const win = frame.contentWindow
          if (!win?.jQuery || !win.document.querySelector('#button-confirm')) return
          win.jQuery.ajaxPrefilter(options => {
            const target = new URL(options.url, win.location.href)
            if (target.searchParams.get('route') !== 'sale/order.call' || target.searchParams.get('call') !== 'confirm') return
            const guard = new URL(labels.calls, location.href)
            guard.searchParams.set('route', guard.searchParams.get('route').replace(/\.calls$/, '.revise'))
            for (const key of ['call','currency','language']) guard.searchParams.set(key, target.searchParams.get(key))
            options.url = guard.href
            options.data += '&qo_snapshot=' + current.snapshot + '&qo_revision=' + (current.revision || 0)
          })
        }
        frame.src = url.href
        native.showModal()
      })
      native.querySelector('[data-return]').onclick = () => native.close()
      native.onclose = () => {
        frame.onload = null
        frame.removeAttribute('src')
        open.hidden = true
        review(() => {})
      }
    }
    const queue = dialog.querySelector('[data-queue]')
    if (queue) {
      const status = dialog.querySelector('[data-payment-status]')
      if (status) status.textContent = item.payment_status || '—'
      const dispatch = (kind, job = '') => {
        const slot = kind === 'payment' ? '0' : (dialog.querySelector('[data-slot]').value || '0')
        const delay = dialog.querySelector('[data-delay]').value
        request(labels.calls, new URLSearchParams({order, desk:'1', dispatch:kind, slot, delay, job}), data => {
          customer(data.current)
          history(data.current, data.managers)
        })
      }
      for (const button of dialog.querySelectorAll('[data-dispatch]')) {
        button.onclick = () => dispatch(button.dataset.dispatch)
        if (button.dataset.dispatch === 'payment') button.hidden = !item.editable
      }
      queue.replaceChildren()
      for (const job of item.dispatches || []) {
        const li = document.createElement('li')
        li.textContent = [actions.get(job.kind), actions.get(job.state), job.state === 'queued' ? job.available : job.updated, 'UTC'].join(' · ')
        if (job.state === 'queued') {
          const stop = document.createElement('button')
          stop.type = 'button'
          stop.className = 'btn btn-sm btn-outline-danger ms-1'
          stop.textContent = queue.dataset.queue
          stop.onclick = () => dispatch('stop', job.id)
          li.append(stop)
        }
        queue.append(li)
      }
    }
    const checkout = dialog.querySelector('[data-issue=checkout]')
    if (checkout) checkout.hidden = !item.editable
    const destination = dialog.querySelector('[data-destination]')
    if (destination) {
      dialog.querySelector('[data-in-checkout]').hidden = !item.in_checkout
      destination.hidden = !item.checkout_id
      destination.href = destination.dataset.destination + item.checkout_id
    }
    const link = dialog.querySelector('[data-ticket-url]')
    if (link) {
      link.hidden = true
      link.value = ''
      for (const button of dialog.querySelectorAll('[data-issue]')) button.onclick = () => {
        const issue = button.dataset.issue
        link.hidden = true
        request(labels.calls, new URLSearchParams({order, desk:'1', issue}), data => {
          const url = new URL(link.dataset.ticketUrl)
          url.searchParams.set('purpose', issue)
          url.searchParams.set('order', order)
          url.hash = data.current.ticket
          link.value = url.href
          link.hidden = false
          link.select()
          history(data.current, data.managers)
        })
      }
    }
    const card = dialog.querySelector('[data-card]')
    if (card && item.client) {
      const {history, count, person, matches, revision = 0, tags = '', memo = ''} = item.client
      const segment = card.querySelector('[data-segment]')
      segment.textContent = segment.dataset[person < 0 ? 'guest' : count > 1 ? 'repeat' : 'first']
      card.querySelector('[data-history]').replaceChildren(...history.map(row => {
        const li = document.createElement('li')
        li.textContent = '#' + row.order_id + ' · ' + row.date_added + ' · ' + row.amount + ' ' + row.currency_code
        return li
      }))
      const duplicates = card.querySelector('[data-matches]')
      duplicates.textContent = matches.length ? duplicates.dataset.title + ' · #' + matches.join(', #') : ''
      const editor = card.querySelector('[data-memo]')
      const labelsInput = card.querySelector('[data-tags]')
      editor.value = memo
      labelsInput.value = tags
      const save = card.querySelector('[data-save-card]')
      if (save) save.onclick = () => request(labels.calls, new URLSearchParams({desk:'1', order, person,
        memo:editor.value, tags:labelsInput.value, client_rev:revision}), refresh)
    }
    const list = dialog.querySelector('[data-related]')
    if (list) {
      const phone = dialog.querySelector('[data-search-phone]')
      phone.value = ''
      const draw = current => {
        list.replaceChildren()
        for (const row of current.related || []) {
          const li = document.createElement('li')
          const anchor = document.createElement('a')
          anchor.href = list.dataset.url + row.order_id
          anchor.target = '_blank'
          anchor.rel = 'noopener noreferrer'
          anchor.textContent = ['#' + row.order_id, row.date_added, actions.get(row.outcome)].filter(Boolean).join(' · ')
          li.append(anchor)
          list.append(li)
        }
      }
      draw(item)
      dialog.querySelector('[data-find]').onclick = () => request(labels.calls,
        new URLSearchParams({order, desk:'1', phone:phone.value}), data => draw(data.current))
      phone.onkeydown = e => {
        if (e.key === 'Enter') { e.preventDefault(); dialog.querySelector('[data-find]').click() }
      }
    }
    const reply = dialog.querySelector('[data-reply]')
    if (!reply) return
    const text = dialog.querySelector('[data-text]')
    reply.value = text.value = ''
    const update = () => {
      for (const chat of dialog.querySelectorAll('[data-chat]')) {
        const dial = chat.dataset.chat
        chat.hidden = !item[dial]
        chat.removeAttribute('href')
        if (!item[dial]) continue
        chat.href = item[dial] + '?text=' + encodeURIComponent(text.value)
        chat.onclick = e => {
          if (busy) return e.preventDefault()
          request(labels.calls, new URLSearchParams({order, desk:'1', dial}), r => history(r.current, r.managers))
        }
      }
    }
    text.oninput = update
    reply.onchange = () => { text.value = reply.value.replaceAll('{order}', order); update() }
    update()
  }
  function edit(id, later = false) {
    request(labels.calls, new URLSearchParams({order:id, desk:'1'}), data => {
      const item = data.current
      order = id
      customer(item)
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
      if (form.elements.reason) form.elements.reason.value = item.reason || ''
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
  const initialView = window.matchMedia('(max-width: 575px)').matches ? 'board' : 'table'
  try { view(localStorage.getItem(key + '-view') || initialView) } catch { view(initialView) }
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
    if (labels.readonly === '1') return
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
    batch.elements.owner.disabled = labels.readonly === '1' || batch.elements.action.value !== 'owner'
    batch.querySelector('button:not([type])').disabled = !count
  }
  batch.onsubmit = event => {
    event.preventDefault()
    const count = checks.filter(input => input.checked).length
    if (!count || labels.readonly === '1') return
    const data = new FormData(batch)
    const preview = checks.filter(input => input.checked).map(input => '#' + input.name.match(/\d+/)[0])
    const action = batch.elements.action
    const owner = action.value === 'owner' ? batch.elements.owner.selectedOptions[0].textContent : ''
    if (confirm([labels.confirm, action.selectedOptions[0].textContent + ' ' + owner, preview.join(', ')].join('\n'))) request(labels.work, data, refresh)
  }
  for (const btn of desk.querySelectorAll('[data-sync]')) {
    btn.onclick = () => { if (confirm(btn.dataset.warning)) request(labels.work, new URLSearchParams({sync:btn.dataset.sync}), refresh) }
  }
  for (const button of desk.querySelectorAll('[data-export]')) {
    button.onclick = () => {
      const report = button.dataset.export
      const table = desk.querySelector('[data-report="' + report + '"]')
      const quote = cell => {
        const value = cell.textContent.trim().replace(/[\r\n\t]/g, ' ')
        return '"' + (/^[=+\-@]/.test(value) ? "'" : '') + value.replace(/"/g, '""') + '"'
      }
      const rows = Array.from(table.rows, row => Array.from(row.cells, quote).join(','))
      const link = document.createElement('a')
      link.href = URL.createObjectURL(new Blob(['\uFEFF' + rows.join('\r\n')], {type:'text/csv;charset=utf-8'}))
      link.download = 'quick-order-' + report + '.csv'
      link.click()
      setTimeout(() => URL.revokeObjectURL(link.href), 30000)
    }
  }
  const recover = desk.querySelector('[data-recover]')
  if (recover) recover.onclick = () => {
    if (confirm(recover.dataset.recover)) request(labels.work, new URLSearchParams({recover:'1'}), refresh)
  }
  for (const btn of desk.querySelectorAll('[data-again]')) {
    btn.onclick = () => { if (confirm(labels.retry)) request(labels.work, new URLSearchParams({retry:btn.dataset.again}), refresh) }
  }
})()
