(() => {
  'use strict'

  const container = document.getElementById('quick_order-editor')
  if (!container) return
  const form = container.querySelector('#form-quick_order')
  const status = container.querySelector('#input-status')
  const text = form.dataset
  const tabs = [...form.querySelectorAll('[role="tab"]')]
  const message = container.querySelector('[data-message]')
  const dirtyLabel = container.querySelector('[data-unsaved]')
  const preview = container.querySelector('.quick_order-preview')
  let saved
  let leaving = false
  const historyPanel = form.querySelector('[data-settings-history]')
  historyPanel.addEventListener('ocn:settings-reload', () => { leaving = true })
  let saving = false
  const checks = form.querySelector('[data-checks]')
  if (checks) {
    const output = checks.querySelector('output')
    for (const button of checks.querySelectorAll('[data-channel]')) button.onclick = async () => {
      const channel = button.dataset.channel
      if (channel !== 'status' && !confirm(checks.dataset.confirm + ' ' + channel.toUpperCase())) return
      checks.disabled = true
      output.textContent = '…'
      try {
        const response = await fetch(checks.dataset.url, {method:'POST',mode:'same-origin',redirect:'error',body:new URLSearchParams({channel,confirm:'1'})})
        const data = await response.json()
        output.textContent = data.success || checks.dataset.failed
      } catch { output.textContent = checks.dataset.failed }
      finally { checks.disabled = false }
    }
  }

  function showTab(tab) {
    for (const button of tabs) {
      const selected = button === tab
      button.setAttribute('aria-selected', String(selected))
      button.tabIndex = selected ? 0 : -1
      document.getElementById(button.getAttribute('aria-controls')).hidden = !selected
    }
    if (journal.hidden) {
      stopWatching()
      clearQueued()
    } else if (!clearing) loadJournal()
  }

  for (const tab of tabs) {
    tab.addEventListener('click', () => showTab(tab))
    tab.addEventListener('keydown', event => {
      const visible = tabs.filter(button => !button.hidden)
      const index = visible.indexOf(event.currentTarget)
      const target = {
        ArrowLeft: (index + visible.length - 1) % visible.length,
        ArrowRight: (index + 1) % visible.length,
        Home: 0,
        End: visible.length - 1
      }[event.key]
      if (target === undefined) return
      event.preventDefault()
      showTab(visible[target])
      visible[target].focus()
    })
  }

  function clearQueued() {
    if (message.dataset.queuedEvent) notify('', 'success')
  }

  function notify(content, type) {
    delete message.dataset.queuedEvent
    message.className = 'alert alert-' + type
    message.textContent = content
    message.hidden = !content
  }

  const fields = [...form.querySelectorAll('select[data-field]')]
  const extras = [...form.querySelectorAll('[data-extra]')].map(row => ({
    captions: [...row.querySelectorAll('[data-caption]')],
    enabled: row.querySelector('[data-flag="enabled"]'),
    required: row.querySelector('[data-flag="required"]'),
    sort: row.querySelector('[type="number"]'),
    sample: preview.querySelector('[data-preview-field="' + row.dataset.extra + '"]')
  }))
  const samples = preview.querySelector('.quick_order-preview-fields')
  const fieldsError = form.querySelector('#error-fields')
  const actions = container.querySelector('.quick_order-actions')
  const purge = form.querySelector('[data-purge]')
  const schedule = form.querySelector('#input-schedule')
  const callback = form.querySelector('[data-extra="callback_time"] [data-flag="enabled"]')
  const hours = form.querySelector('#quick-order-hours')
  const dayFields = [...hours.querySelectorAll('input, select')]
  let savedHours = dayFields.map(field => field.value)
  const customerStatus = form.querySelector('#input-customer-status')
  const emailEnabled = form.querySelector('[data-extra="email"] [data-flag="enabled"]')
  const managerStatus = form.querySelector('#input-manager-status')
  const managerEmails = form.querySelector('[data-manager="manager_emails"]')
  const managerPanel = form.querySelector('#quick_order-manager')
  const managerFields = [...managerPanel.querySelectorAll('[data-manager]')]
  const managerUrl = form.querySelector('[data-manager="manager_url"]')

  for (const editor of managerPanel.querySelectorAll('[data-mail-editor]')) {
    const field = document.getElementById('input-manager-' + editor.dataset.mailEditor)
    const useDefault = editor.querySelector('[data-use-default]')
    const note = editor.querySelector('[data-editor-note]')
    function syncEditor() {
      useDefault.disabled = field.value !== ''
      note.textContent = ''
    }
    syncEditor()
    field.addEventListener('input', syncEditor)
    editor.addEventListener('click', event => {
      const button = event.target.closest('button')
      if (!button || saving || field.disabled || field.readOnly) return
      if (button === useDefault && field.value !== '') return
      const text = button.dataset.insertTag ?? button.dataset.useDefault
      if (!text) return
      const start = field.selectionStart
      const end = field.selectionEnd
      if (field.value.length - (end - start) + text.length > field.maxLength) {
        note.textContent = editor.dataset.limitError
        return
      }
      field.focus()
      field.setRangeText(text, start, end, 'end')
      field.dispatchEvent(new Event('input', { bubbles: true }))
    })
  }

  for (const box of managerPanel.querySelectorAll('[data-manager-preview]')) {
    const labels = managerPanel.dataset
    const code = box.dataset.managerPreview
    const template = document.getElementById('input-manager-' + code)
    const button = box.querySelector('button')
    const result = box.querySelector('[role="region"]')
    const note = box.querySelector('[data-mail-status]')
    const subject = box.querySelector('[data-mail-subject]')
    const body = box.querySelector('[data-mail-body]')
    let pending

    function clearPreview() {
      pending?.abort()
      pending = null
      button.removeAttribute('aria-disabled')
      result.hidden = true
      subject.textContent = body.textContent = note.textContent = ''
      note.className = ''
    }

    function previewError(message) {
      note.className = 'alert alert-danger mt-2 mb-0'
      note.textContent = message
    }

    template.addEventListener('input', clearPreview)
    managerUrl.addEventListener('input', clearPreview)
    button.addEventListener('click', async () => {
      if (pending || saving || !labels.managerPreviewUrl) return
      clearPreview()
      const url = managerUrl.value.trim()
      const draft = template.value
      if (/[?#@]/.test(url)) return previewError(labels.previewUrlError)
      const data = new FormData()
      data.set('code', code)
      data.set('template', draft)
      data.set('url', url)
      const controller = new AbortController()
      pending = controller
      const timeout = setTimeout(() => controller.abort(), 15000)
      button.setAttribute('aria-disabled', 'true')
      note.textContent = labels.previewLoading
      try {
        const response = await fetch(labels.managerPreviewUrl.replace(/&amp;/g, '&'), {
          method: 'POST', body: data, signal: controller.signal, mode: 'same-origin', redirect: 'error',
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        const mail = await response.json()
        if (pending !== controller) return
        if (draft !== template.value || url !== managerUrl.value.trim()) return clearPreview()
        if (typeof mail?.error === 'string' && mail.error) return previewError(mail.error)
        if (!response.ok || typeof mail?.subject !== 'string' || typeof mail?.body !== 'string') throw new Error()
        subject.textContent = mail.subject
        body.textContent = mail.body
        result.hidden = false
        note.className = 'visually-hidden'
        note.textContent = labels.previewReady
      } catch {
        if (pending === controller) previewError(labels.previewError)
      } finally {
        clearTimeout(timeout)
        if (pending === controller) {
          pending = null
          button.removeAttribute('aria-disabled')
        }
      }
    })
  }

  const journal = form.querySelector('#quick_order-journal')
  const filters = container.querySelector('#form-quick_order-journal')
  const labels = journal.dataset
  const rows = journal.querySelector('[data-journal-rows]')
  const table = rows.closest('[role="region"]')
  const summary = journal.querySelector('[data-journal-status]')
  const stats = journal.querySelector('[data-stats]')
  const reasons = stats.querySelector('[data-reasons]')
  const reasonList = stats.querySelector('[data-reason-list]')
  const resultFilter = filters.elements.result
  const locale = document.documentElement.lang || 'en'
  const countFormat = new Intl.NumberFormat(locale)
  const rateFormat = new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 2 })
  const pages = journal.querySelector('[data-journal-pages]')
  const prev = pages.querySelector('[data-journal-prev]')
  const next = pages.querySelector('[data-journal-next]')
  const clear = journal.querySelector('[data-journal-clear]')
  const from = filters.elements.from
  const to = filters.elements.to
  let pending
  let clearing = false
  let through = 0
  let page = 1

  // Watch only the displayed events, independently of new orders and pagination.
  const workerWarning = document.createElement('div')
  workerWarning.className = 'alert alert-warning my-2'
  workerWarning.hidden = true
  workerWarning.setAttribute('role', 'status')
  table.before(workerWarning)

  function showWorkerWarning(warning) {
    workerWarning.hidden = !warning
    workerWarning.textContent = warning || ''
  }

  const watched = new Map()
  let watchTimer
  let watchRequest
  let watchDelay = 2500

  function stopWatching() {
    clearTimeout(watchTimer)
    watchRequest?.abort()
    watchRequest = null
  }

  function scheduleWatch() {
    clearTimeout(watchTimer)
    if (watched.size && !journal.hidden && !document.hidden && !watchRequest) {
      watchTimer = setTimeout(refreshChannels, watchDelay)
    }
  }

  async function refreshChannels() {
    if (journal.hidden || document.hidden || !watched.size || watchRequest) return
    if (saving || clearing || pending) return scheduleWatch()
    const controller = new AbortController()
    watchRequest = controller
    const timeout = setTimeout(() => controller.abort(), 12000)
    try {
      const body = new URLSearchParams()
      for (const id of watched.keys()) body.append('watch[]', id)
      const response = await fetch(filters.action, {
        method: 'POST', body, signal: controller.signal, mode: 'same-origin', redirect: 'error',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
      const result = await response.json()
      if (watchRequest !== controller || saving || clearing) return
      if (!response.ok || !result.updates) throw new Error()
      for (const [id, { row, mail }] of watched) {
        const update = result.updates[id]
        if (!update || update.order_id !== row.order_id || !update.channels?.telegram) {
          clearQueued()
          return loadJournal(page)
        }
        const channel = update.channels.telegram
        showWorkerWarning(channel.warning)
        if (channel.pending) {
          const status = mail.querySelector('[role="status"]')
          if (channel.status !== row.channels.telegram.status) status.textContent = channel.status
          row.channels = update.channels
          continue
        }
        watched.delete(id)
        if (message.dataset.queuedEvent === id) clearQueued()
        row.channels = update.channels
        renderNotifications(row, mail)
      }
      watchDelay = Math.min(15000, watchDelay + 1000)
    } catch {
      if (watchRequest === controller) {
        clearQueued()
        watchDelay = Math.min(30000, watchDelay * 2)
      }
    } finally {
      clearTimeout(timeout)
      if (watchRequest === controller) {
        watchRequest = null
        scheduleWatch()
      }
    }
  }

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) stopWatching()
    else if (!journal.hidden) refreshChannels()
  })

  function resetJournal() {
    stopWatching()
    watched.clear()
    showWorkerWarning('')
    watchDelay = 2500
    pending?.abort()
    pending = null
    through = 0
    if (clear) clear.disabled = true
    stats.hidden = pages.hidden = table.hidden = true
    rows.replaceChildren()
    summary.className = summary.textContent = ''
    to.setCustomValidity('')
  }

  function sourceLabel(value) {
    return [...filters.elements.source.options].find(option => option.value === (value || 'unknown'))?.textContent || '—'
  }

  function renderRanking(key, items, filter) {
    const body = stats.querySelector('[data-ranking="' + key + '"]')
    body.replaceChildren()
    for (const row of items) {
      const tr = body.insertRow()
      const heading = document.createElement('th')
      heading.scope = 'row'
      tr.append(heading)
      const button = document.createElement('button')
      button.type = 'button'
      button.className = 'btn btn-sm btn-outline-primary'
      const value = String(row.item)
      button.textContent = key === 'sources' ? sourceLabel(value) : '#' + value
      button.setAttribute('aria-pressed', String(filter.value === value))
      button.addEventListener('click', async () => {
        if (saving || clearing) return
        filter.value = filter.value === value ? '' : value
        await loadJournal()
        if (!journal.hidden) summary.focus()
      })
      heading.append(button)
      for (const name of ['attempts', 'created', 'rejected']) tr.insertCell().textContent = countFormat.format(row[name])
      tr.insertCell().textContent = rateFormat.format(row.conversion / 100)
    }
  }

  function renderStatistics(data) {
    if (!data) return
    for (const field of stats.querySelectorAll('[data-stat]')) {
      const key = field.dataset.stat
      const value = data[key]
      if (key === 'conversion') {
        field.textContent = value === null ? '—' : rateFormat.format(value / 100)
      } else {
        field.textContent = countFormat.format(value)
      }
    }
    reasonList.replaceChildren()
    for (const [code, count] of Object.entries(data.reasons)) {
      const option = [...resultFilter.options].find(item => item.value === code)
      if (!option) continue
      const button = document.createElement('button')
      button.type = 'button'
      button.className = 'btn btn-outline-primary'
      button.setAttribute('aria-pressed', String(resultFilter.value === code))
      button.textContent = option.textContent + ' · ' + countFormat.format(count)
      button.addEventListener('click', async () => {
        if (saving || clearing) return
        resultFilter.value = resultFilter.value === code ? '' : code
        await loadJournal()
        if (!journal.hidden) summary.focus()
      })
      reasonList.append(button)
    }
    reasons.hidden = !reasonList.childElementCount
    stats.hidden = false
  }

  const orderDialog = journal.querySelector('[data-order-dialog]')
  let orderRequest
  if (orderDialog) {
    for (const close of orderDialog.querySelectorAll('[data-order-close]')) {
      close.addEventListener('click', () => orderDialog.close())
    }
    orderDialog.addEventListener('close', () => {
      if (orderDialog.open) return
      orderRequest?.abort()
      orderRequest = null
      for (const field of orderDialog.querySelectorAll('dd')) field.textContent = ''
      orderDialog.querySelector('a').removeAttribute('href')
    })
  }

  async function viewOrder(row, url) {
    if (orderDialog.open) return
    orderRequest?.abort()
    const request = orderRequest = new AbortController()
    const status = orderDialog.querySelector('[role=status]')
    const details = orderDialog.querySelector('dl')
    orderDialog.querySelector('h2 span').textContent = '#' + row.order_id
    orderDialog.querySelector('a').href = url
    details.hidden = true
    status.textContent = labels.loading
    status.hidden = false
    orderDialog.showModal()
    orderDialog.scrollTop = 0
    const timeout = setTimeout(() => request.abort(), 15000)
    try {
      const response = await fetch(labels.orderPreview, {
        method: 'POST', mode: 'same-origin', redirect: 'error', signal: request.signal,
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams({ event: row.id })
      })
      if (!response.ok) throw new Error()
      const data = await response.json()
      if (orderRequest !== request || !orderDialog.open) return
      if (!data.details) throw new Error()
      for (const field of details.querySelectorAll('dd')) {
        const value = data.details[field.dataset.field]
        field.textContent = value || ''
        field.hidden = field.previousElementSibling.hidden = !value
      }
      details.hidden = false
      status.hidden = true
    } catch {
      if (orderRequest === request) status.textContent = orderDialog.dataset.error
    } finally {
      clearTimeout(timeout)
    }
  }

  function appendJournalRow(row) {
    const tr = rows.insertRow()
    tr.insertCell().textContent = row.id
    tr.insertCell().textContent = row.date_added
    tr.insertCell().textContent = Number(row.product_id) > 0 ? row.product_id : '—'
    const order = tr.insertCell()
    order.textContent = Number(row.order_id) > 0 ? '#' + row.order_id : '—'
    if (Number(row.order_id) > 0 && row.order_url) {
      const url = new URL(row.order_url, location.href)
      if (url.origin === location.origin && url.protocol === location.protocol) {
        const link = document.createElement('a')
        link.href = url.href
        link.target = '_blank'
        link.rel = 'noopener noreferrer'
        link.textContent = order.textContent
        link.title = labels.openOrder
        link.setAttribute('aria-label', link.textContent + ' · ' + labels.openOrder)
        const icon = document.createElement('i')
        icon.className = 'fa-solid fa-arrow-up-right-from-square ms-1'
        icon.setAttribute('aria-hidden', 'true')
        link.append(icon)
        order.replaceChildren(link)
        if (orderDialog) {
          const view = document.createElement('button')
          view.type = 'button'
          view.className = 'qo-journal-icon ms-1'
          view.title = labels.view
          view.setAttribute('aria-label', labels.view + ' #' + row.order_id)
          view.setAttribute('aria-haspopup', 'dialog')
          const eye = document.createElement('i')
          eye.className = 'fa-solid fa-eye'
          eye.setAttribute('aria-hidden', 'true')
          view.append(eye)
          view.addEventListener('click', () => viewOrder(row, url.href))
          order.append(view)
        }
      }
    }
    const outcome = tr.insertCell()
    outcome.textContent = row.result
    if (calls && row.order_url && row.order_id) {
      const edit = document.createElement('button')
      edit.type = 'button'
      edit.className = 'btn btn-sm btn-link d-block p-0'
      edit.textContent = calls.dataset.edit
      edit.addEventListener('click', () => agenda(row.order_id))
      outcome.append(edit)
    }
    const mail = tr.insertCell()
    tr.insertCell().textContent = sourceLabel(row.source)
    tr.insertCell().className = 'qo-journal-actions'
    renderNotifications(row, mail)
  }

  function renderNotifications(row, mail) {
    const action = mail.parentElement.querySelector('.qo-journal-actions')
    action.replaceChildren()
    mail.replaceChildren()
    const email = document.createElement('div')
    email.className = 'qo-channel'
    email.textContent = row.channels?.telegram && !row.manual ? labels.email + ' · ' + row.mail : row.mail
    mail.append(email)
    function gear(control, title) {
      control.className = 'qo-journal-icon'
      control.title = title
      control.setAttribute('aria-label', title)
      const icon = document.createElement('i')
      icon.className = 'fa-solid fa-gear'
      icon.setAttribute('aria-hidden', 'true')
      control.append(icon)
    }
    if (labels.resend && row.order_url && row.manual && !row.resend) {
      const setup = document.createElement('button')
      setup.type = 'button'
      gear(setup, labels.setup)
      setup.addEventListener('click', () => {
        document.getElementById('quick_order-tab-manager').click()
        managerStatus.focus()
      })
      email.prepend(setup)
    }
    let choices = action
    const telegram = row.channels?.telegram
    if (telegram) {
      const status = document.createElement('div')
      status.setAttribute('role', 'status')
      showWorkerWarning(telegram.warning)
      const line = document.createElement('div')
      line.className = 'qo-channel'
      status.textContent = telegram.status
      line.append(status)
      if (telegram.pending) watched.set(String(row.id), { row, mail })
      mail.append(line)
      if (telegram.setup) {
        const link = document.createElement('a')
        link.href = telegram.setup
        gear(link, labels.channelSetup)
        line.prepend(link)
      }
      if (telegram.available && row.notify_url) {
        if (row.resend === 'manager') {
          choices = document.createElement('details')
          const title = document.createElement('summary')
          title.textContent = labels.channels
          choices.append(title)
          action.append(choices)
        }
        const send = document.createElement('button')
        send.type = 'button'
        send.className = 'btn btn-sm btn-outline-primary'
        send.textContent = telegram.repeat ? labels.channelRepeat : labels.channel
        choices.append(send)
        send.addEventListener('click', async () => {
          if (clearing || saving) return
          if (saved !== snapshot()) return notify(labels.first, 'danger')
          clearing = actions.inert = send.disabled = true
          let confirmed = false
          const request = async extra => {
            const controller = new AbortController()
            const timeout = setTimeout(() => controller.abort(), 15000)
            try {
              const response = await fetch(row.notify_url, {
                method: 'POST', mode: 'same-origin', redirect: 'error', signal: controller.signal,
                body: new URLSearchParams({ event: row.id, channel: 'telegram', ...extra })
              })
              const data = await response.json()
              if (!response.ok || data.error) throw new Error()
              return data
            } finally {
              clearTimeout(timeout)
            }
          }
          try {
            const preview = await request({})
            if (!preview.operation) throw new Error()
            const confirmation = [preview.store, 'Telegram · ' + preview.chat, preview.text, labels.channelConfirm]
            if (preview.button) confirmation.splice(3, 0, preview.button.text + ' → ' + preview.button.url)
            if (preview.repeat) confirmation.push(labels.duplicate)
            if (!window.confirm(confirmation.join('\n\n'))) return
            confirmed = true
            const result = await request({ operation: preview.operation, ack: '1' })
            if (!result.queued) throw new Error()
            notify(labels.queued, 'success')
            message.dataset.queuedEvent = String(row.id)
          } catch {
            notify(confirmed ? labels.channelUnknown : labels.channelError, 'danger')
          } finally {
            clearing = actions.inert = send.disabled = false
            await loadJournal(page)
            if (!journal.hidden) summary.focus()
          }
        })
      }
    }
    if (labels.resend && ['customer', 'manager'].includes(row.resend)) {
      const button = document.createElement('button')
      button.type = 'button'
      button.className = 'btn btn-sm btn-outline-primary'
      button.textContent = row.manual ? labels.send : labels.repeat
      const prompt = (row.manual ? labels.sendConfirm : labels[row.resend]).replace('%s', row.order_id)
      button.setAttribute('aria-label', button.textContent + ' · ' + prompt)
      button.addEventListener('click', async () => {
        if (clearing || saving) return
        if (saved !== snapshot()) return notify(labels.first, 'danger')
        if (!window.confirm(prompt)) return
        clearing = actions.inert = button.disabled = true
        try {
          const response = await fetch(labels.resend, {
            method: 'POST', mode: 'same-origin', redirect: 'error',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams({ event: row.id, ack: '1' })
          })
          if (!response.ok) throw new Error()
          const data = await response.json()
          notify(data.success || data.error || labels.unknown, data.success ? 'success' : 'danger')
        } catch {
          notify(labels.unknown, 'danger')
        } finally {
          clearing = actions.inert = false
          await loadJournal(page)
          if (!journal.hidden) summary.focus()
        }
      })
      if (choices !== action && !row.manual) button.textContent = labels.emailRepeat
      choices.append(button)
    }
  }

  const calls = journal.querySelector('[data-calls]')
  let agendaPage = 1
  let editing = 0
  let revision = 0
  let busyCalls = false
  const part = name => calls.querySelector('[data-' + name + ']')
  function syncDue() {
    part('due').disabled = ['done', 'declined'].includes(part('outcome').value)
  }
  async function agenda(order = 0, save = false, target = agendaPage) {
    if (!calls || busyCalls || (editing && !save)) {
      if (calls && editing && order) part('owner').focus()
      return
    }
    const params = new URLSearchParams({order, page: target})
    const editor = part('call-editor')
    const error = part('call-error')
    if (save) {
      params.set('save', '1')
      params.set('revision', revision)
      params.set('manager', part('owner').value)
      for (const name of ['outcome','due','note']) params.set(name, part(name).value)
    }
    busyCalls = editor.disabled = true
    error.hidden = true
    if (order) calls.open = true
    try {
      const response = await fetch(calls.dataset.calls, {method:'POST', body:params, mode:'same-origin', redirect:'error'})
      const data = await response.json()
      if (data.error) {
        error.textContent = data.error
        error.hidden = false
        return
      }
      const select = part('owner')
      select.options.length = 1
      for (const [id, name] of Object.entries(data.managers)) select.add(new Option(name, id))
      part('zone').textContent = data.zone
      editing = save ? 0 : order
      editor.hidden = !editing
      if (editing) {
        const item = data.current
        revision = item.revision || 0
        editor.querySelector('legend').textContent = '#' + order
        select.value = item.manager_id || '0'
        if (select.selectedIndex < 0) select.value = '0'
        part('outcome').value = item.outcome || 'open'
        part('due').value = item.due || ''
        part('note').value = item.note || ''
        syncDue()
        editor.disabled = false
        select.focus()
      }
      agendaPage = data.page
      part('call-prev').disabled = agendaPage <= 1
      part('call-next').disabled = !data.more
      part('call-count').textContent = data.overdue || ''
      const list = part('agenda')
      list.textContent = data.rows.length ? '' : calls.dataset.empty
      for (const item of data.rows) {
        const btn = document.createElement('button')
        btn.type = 'button'
        btn.className = 'list-group-item list-group-item-action' + (item.late ? ' list-group-item-danger' : '')
        const time = item.when ? (item.late ? calls.dataset.late : calls.dataset.next) + ' ' + item.when : ''
        const status = part('outcome').querySelector('option[value="' + item.outcome + '"]').textContent
        btn.textContent = ['#' + item.order_id, time, data.managers[item.manager_id] || select.options[0].text, status].filter(Boolean).join(' · ')
        btn.addEventListener('click', () => agenda(item.order_id))
        list.append(btn)
      }
    } catch {
      error.textContent = labels.failed
      error.hidden = false
    } finally {
      busyCalls = editor.disabled = false
    }
  }
  if (calls) {
    calls.addEventListener('keydown', event => {
      if (event.key === 'Enter' && event.target.matches('input')) event.preventDefault()
    })
    part('outcome').addEventListener('change', syncDue)
    part('call-save').addEventListener('click', () => agenda(editing, true, 1))
    part('call-close').addEventListener('click', () => {
      editing = 0
      part('call-editor').hidden = true
      agenda()
    })
    part('call-prev').addEventListener('click', () => agenda(0, false, agendaPage - 1))
    part('call-next').addEventListener('click', () => agenda(0, false, agendaPage + 1))
    calls.addEventListener('toggle', () => { if (calls.open && !editing) agenda() })
    setInterval(() => { if (!journal.hidden && !document.hidden && !editing) agenda() }, 60000)
  }

  const exportButton = journal.querySelector('[data-export]')
  exportButton?.addEventListener('click', async () => {
    if (clearing || saving || !filters.reportValidity()) return
    exportButton.disabled = true
    try {
      const body = new FormData(filters)
      body.set('export', 'csv')
      const response = await fetch(filters.action, {method: 'POST', body, mode: 'same-origin', redirect: 'error'})
      const data = await response.json()
      if (data.overflow) return notify(exportButton.dataset.export, 'danger')
      if (!Array.isArray(data.events)) throw new Error()
      const keys = ['id','date_added','product_id','source','order_id','result','mail']
      const cell = value => '"' + String(value ?? '').replace(/^[\s=+@-]/, "'$&").replaceAll('"','""') + '"'
      const csv = [keys.join(';'), ...data.events.map(row => keys.map(k => cell(row[k])).join(';'))]
      const link = document.createElement('a')
      link.href = URL.createObjectURL(new Blob(['\uFEFF', csv.join('\r\n')], {type: 'text/csv;charset=utf-8'}))
      link.download = 'quick-order.csv'
      link.click()
      setTimeout(() => URL.revokeObjectURL(link.href), 30000)
    } catch {
      notify(labels.failed, 'danger')
    } finally {
      exportButton.disabled = false
    }
  })

  function renderTrend(result, data) {
    const body = stats.querySelector('[data-trend] tbody')
    if (!body) return
    body.replaceChildren()
    const line = (title, values, bold = false) => {
      const tr = body.insertRow()
      if (bold) tr.className = 'fw-bold'
      tr.insertCell().textContent = title
      tr.insertCell().textContent = countFormat.format(values.attempts)
      tr.insertCell().textContent = countFormat.format(values.created)
      const rate = tr.insertCell()
      rate.textContent = values.conversion === null ? '—' : rateFormat.format(values.conversion / 100)
      if (values.conversion !== null) {
        const bar = document.createElement('meter')
        bar.max = 100
        bar.value = values.conversion
        bar.className = 'd-block w-100'
        bar.setAttribute('aria-hidden', 'true')
        rate.append(bar)
      }
    }
    if (result.previous) {
      line(data.get('from') + ' – ' + data.get('to'), result.statistics, true)
      line(result.previous.first + ' – ' + result.previous.last, result.previous, true)
    }
    for (const [date, values] of Object.entries(result.trend || {})) line(date, values)
  }

  async function loadJournal(requested = 1, erase = false) {
    if (clearing || saving) return
    const data = erase ? new FormData() : new FormData(filters)
    if (erase) {
      if (!clear?.dataset.journalClear || !through || !clear.dataset.confirm) return
      const store = journal.querySelector('[data-journal-store]').textContent
      if (!window.confirm([store, clear.dataset.confirm].join('\n\n'))) return
      data.set('ack', '1')
      data.set('through', String(through))
      clearing = true
      actions.inert = true
      for (const field of filters.elements) field.disabled = true
      journal.querySelector('[data-journal-reset]').disabled = true
    } else {
      to.setCustomValidity(to.value && from.value > to.value ? labels.range : '')
      if (!filters.reportValidity()) return
      data.set('page', String(requested))
    }
    const focus = pages.contains(document.activeElement) || document.activeElement === clear
    resetJournal()
    summary.textContent = labels.loading
    const controller = new AbortController()
    pending = controller
    const timeout = setTimeout(() => controller.abort(), 15000)
    let cleared = false
    try {
      const response = await fetch(erase ? clear.dataset.journalClear : filters.action, {
        method: 'POST', body: data, signal: controller.signal, mode: 'same-origin', redirect: 'error',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
      const result = await response.json()
      if (pending !== controller) return
      if (typeof result?.error === 'string' && result.error) {
        summary.className = 'alert alert-danger mb-0'
        summary.textContent = result.error
        return
      }
      if (!response.ok) throw new Error()
      if (erase) {
        if (result?.success !== true) throw new Error()
        cleared = true
        notify(labels.cleared, 'success')
        return
      }
      if (!Array.isArray(result?.rows)) throw new Error()
      renderRanking('sources', result.sources || [], filters.elements.source)
      renderRanking('products', result.products || [], filters.elements.product_id)
      stats.querySelector('[data-breakdown]').hidden = !result.sources?.length
      renderStatistics(result.statistics)
      renderTrend(result, data)
      if (!editing) agenda()
      for (const row of result.rows) appendJournalRow(row)
      if (!watched.has(message.dataset.queuedEvent)) clearQueued()
      scheduleWatch()
      page = Number(result.page)
      through = Number(result.through)
      if (clear) clear.disabled = !Number.isSafeInteger(through) || through < 1
      table.hidden = !result.rows.length
      pages.hidden = !(result.pages > 1)
      prev.disabled = page <= 1
      next.disabled = page >= result.pages
      summary.textContent = (table.hidden ? labels.empty + ' ' : '') + labels.summary
        .replace('{total}', result.total).replace('{page}', page || 1)
        .replace('{pages}', result.pages || 1).replace('{days}', result.days)
    } catch {
      if (pending === controller) {
        summary.className = 'alert alert-danger mb-0'
        summary.textContent = labels.failed
      }
    } finally {
      clearTimeout(timeout)
      if (pending === controller) {
        pending = null
        if (table.hidden) clearQueued()
        if (erase) {
          clearing = actions.inert = false
          for (const field of filters.elements) field.disabled = false
          journal.querySelector('[data-journal-reset]').disabled = false
          if (cleared) loadJournal()
        }
        if (focus && !journal.hidden && document.activeElement === document.body) summary.focus()
      }
    }
  }

  filters.addEventListener('submit', event => {
    event.preventDefault()
    loadJournal()
  })
  journal.addEventListener('input', event => {
    if (event.target.form !== filters) return
    clearQueued()
    resetJournal()
  })
  journal.querySelector('[data-journal-reset]').addEventListener('click', () => {
    filters.reset()
    resetJournal()
    loadJournal()
  })
  prev.addEventListener('click', () => loadJournal(page - 1))
  next.addEventListener('click', () => loadJournal(page + 1))
  clear?.addEventListener('click', () => loadJournal(1, true))

  const design = [...form.querySelectorAll('[data-design]')]
  const designError = form.querySelector('#error-appearance')
  const sample = preview.querySelector('[data-preview-screen]')
  const language = preview.querySelector('#design-language')
  const surface = sample.querySelector('#design-surface')
  surface.addEventListener('change', renderDesign)
  function renderDesign() {
    for (const field of design) {
      if (!field.dataset.locale) sample.dataset[field.dataset.design] = field.value
    }
    const listing = surface.value === 'listing'
    sample.querySelector('[data-product-reference]').hidden = listing
    sample.querySelector('[data-list-reference]').hidden = !listing
    const example = sample.querySelector('.quick_order-example')
    const reference = sample.querySelector('.quick_order-reference')
    if (listing ? sample.dataset.listing === 'heading' : sample.dataset.product === 'above') reference.before(example)
    else reference.after(example)
    const icon = example.querySelector('i')
    icon.hidden = sample.dataset.icon === 'none'
    icon.className = icon.hidden ? '' : 'fa-solid fa-' + sample.dataset.icon
    for (const [key, selector] of [['title', '[data-design-title]'], ['button', '.quick_order-example span']]) {
      const input = form.querySelector('#design-' + key + '-' + language.value)
      const target = sample.querySelector(selector)
      target.lang = language.value
      target.textContent = input.value.trim() || input.placeholder
    }
  }
  function designChanged() {
    designError.hidden = true
    dirtyLabel.hidden = saved === snapshot()
    message.hidden = true
    renderDesign()
  }
  language.addEventListener('change', renderDesign)
  for (const field of design) {
    field.addEventListener('input', () => {
      if (field.dataset.locale) language.value = field.dataset.locale
      if (['product', 'listing'].includes(field.dataset.design)) surface.value = field.dataset.design
      field.removeAttribute('aria-invalid')
      designChanged()
    })
  }
  form.querySelector('[data-design-reset]')?.addEventListener('click', () => {
    for (const field of design) {
      field.value = field.options ? field.options[0].value : ''
      field.removeAttribute('aria-invalid')
    }
    designChanged()
  })

  const protectionFields = [...form.querySelectorAll('[data-protection]:enabled')]
  const captcha = form.querySelector('#input-captcha')
  const retention = form.querySelector('#input-retention_days')
  let savedDays = Number(retention?.defaultValue || 0)
  const journalDays = form.querySelector('#input-journal_days')
  let savedJournalDays = journalDays.valueAsNumber
  const visibility = [...form.querySelectorAll('#quick_order-visibility input, #quick_order-visibility select, #quick_order-visibility textarea')]
  const visibilityError = form.querySelector('#error-visibility')
  for (const input of visibility) {
    input.addEventListener('input', () => {
      visibilityError.hidden = message.hidden = true
      dirtyLabel.hidden = saved === snapshot()
    })
  }
  const tree = form.querySelector('[data-tree]')
  tree?.querySelector('[data-run]').addEventListener('click', async event => {
    const output = tree.querySelector('output')
    const url = new URL(location.href)
    url.searchParams.set('route', 'extension/ocn_quick_order/module/quick_order.simulate')
    const body = new URLSearchParams({event:tree.querySelector('[data-event]').value, sum:tree.querySelector('[data-sum]').value})
    for (const input of tree.querySelectorAll('[name]')) body.set(input.name, input.value)
    try {
      const reply = await fetch(url, {method:'POST', body, mode:'same-origin', redirect:'error'})
      const run = await reply.json()
      if (!reply.ok || run.error) throw Error()
      const label = [...tree.querySelectorAll('option')].find(o => o.value === run.action)
      output.textContent = [...run.path, label?.textContent || run.action, '+' + run.delay + ' min'].join(' → ')
    } catch { output.textContent = event.target.dataset.run }
  })
  const extended = [...form.querySelectorAll('[data-variants] input, [data-variants] textarea, [data-variants] select, [data-flow]')]
  for (const box of form.querySelectorAll('[data-variants]')) {
    const update = () => {
      const kind = box.querySelector('[data-kind]').value
      for (const item of box.querySelectorAll('[data-choice-box]')) item.hidden = !['radio','select'].includes(kind)
      box.querySelector('[data-mask-box]').hidden = kind !== 'text'
      box.querySelector('[data-when-box]').hidden = !box.querySelector('[data-depends]').value
    }
    box.addEventListener('change', () => { update(); drawFields() })
    update()
  }
  for (const input of extended) input.addEventListener('input', () => {
    dirtyLabel.hidden = saved === snapshot()
  })
  const snapshot = () => JSON.stringify([ ...extended.map(input => input.type === 'checkbox' ? input.checked : input.value), ...extras.flatMap(row => row.captions.map(input => input.value)),visibility.map(input => input.type === 'checkbox' ? input.checked : input.value), status.checked, purge.checked, ...fields.map(field => field.value), ...design.map(field => field.value),
    ...extras.flatMap(row => [row.enabled.checked, row.required.checked, row.sort.value]),
    schedule.checked, ...dayFields.map(field => field.value),
    customerStatus.checked, managerStatus.checked, ...managerFields.map(field => field.value),
    ...protectionFields.map(field => field === captcha ? field.checked : field.value)])

  function render() {
    renderDesign()
    if (captcha) preview.querySelector('[data-preview-captcha]').hidden = !captcha.checked
    schedule.disabled = !callback.checked
    if (!callback.checked) schedule.checked = false
    // Do not submit a hidden, unfinished draft when switching back to free text.
    if (!schedule.checked && !hours.hidden) dayFields.forEach((field, i) => { field.value = savedHours[i] })
    hours.hidden = !schedule.checked
    customerStatus.disabled = !emailEnabled.checked
    if (!emailEnabled.checked) customerStatus.checked = false
    managerEmails.required = managerStatus.checked
    for (const field of fields) field.required = status.checked && !('optional' in field.dataset)
    preview.querySelector('[data-preview-disabled]').hidden = status.checked
    preview.querySelector('[data-preview-article]').textContent = fields[1].selectedOptions[0].textContent.replace(/ \(.*\)$/, '')
    preview.querySelector('[data-preview-status] strong').textContent = fields[0].selectedOptions[0].textContent
    samples.hidden = !extras.some(row => row.enabled.checked)
    for (const row of extras) {
      row.required.disabled = !row.enabled.checked
      if (row.required.disabled) row.required.checked = false
      if (row.captions.length) {
        row.sample.querySelector('b').textContent = row.captions[locale.startsWith('ru') ? 0 : 1].value
      }
      row.sample.hidden = !row.enabled.checked
      row.sample.querySelector('small').hidden = row.required.checked
      row.sample.style.order = row.sort.value
    }
    drawFields()
  }

  function drawFields() {
    const list = form.querySelector('[data-fields-order]')
    if (!list) return
    const rows = extras.filter(row => row.enabled.checked).sort((a,b) => Number(a.sort.value) - Number(b.sort.value))
    list.replaceChildren()
    let from = -1
    function move(i, j) {
      if (i < 0 || i === j || j < 0 || j >= rows.length) return
      rows.splice(j, 0, rows.splice(i, 1)[0])
      rows.forEach((row, index) => { row.sort.value = (index + 1) * 10 })
      render()
      dirtyLabel.hidden = saved === snapshot()
      list.children[j]?.querySelector('button:not(:disabled)')?.focus()
    }
    rows.forEach((row, index) => {
      const li = document.createElement('li')
      li.className = 'd-flex align-items-center gap-2 border-bottom py-2'
      li.draggable = true
      const label = document.createElement('span')
      label.className = 'me-auto text-break'
      const field = row.sort.closest('[data-extra]')
      const title = row.sample.querySelector('b')?.textContent || field.querySelector('legend').textContent.trim()
      const kind = field.querySelector('[data-kind]')?.selectedOptions[0]?.textContent
      label.textContent = '⠿  ' + title + (row.required.checked ? ' *' : '') + (kind ? ' · ' + kind : '')
      li.append(label)
      for (const delta of [-1,1]) {
        const button = document.createElement('button')
        button.type = 'button'
        button.className = 'btn btn-sm btn-outline-secondary'
        button.textContent = delta < 0 ? '↑' : '↓'
        button.setAttribute('aria-label', title + ' ' + button.textContent)
        button.disabled = !rows[index + delta]
        button.onclick = () => move(index, index + delta)
        li.append(button)
      }
      li.ondragstart = e => { from = index; e.dataTransfer.setData('text/plain', String(index)) }
      li.ondragover = e => { if (from >= 0) e.preventDefault() }
      li.ondragend = () => { from = -1 }
      li.ondrop = e => { e.preventDefault(); move(from, index) }
      list.append(li)
    })
  }

  for (const btn of form.querySelectorAll('[data-builder] [data-preset]')) btn.onclick = () => {
    for (const row of extras) {
      const key = row.sort.closest('[data-extra]').dataset.extra
      if (key.startsWith('extra_')) continue
      row.enabled.checked = btn.dataset.preset === 'extended' || (btn.dataset.preset === 'callback' && key === 'callback_time')
      row.required.checked = btn.dataset.preset === 'callback' && key === 'callback_time'
    }
    render()
    dirtyLabel.hidden = saved === snapshot()
  }

  function fieldError(field, error) {
    field.classList.toggle('is-invalid', !!error)
    field.setAttribute('aria-invalid', String(!!error))
    document.getElementById(field.getAttribute('aria-errormessage')).textContent = error || ''
  }

  function showErrors(errors) {
    for (const field of fields) fieldError(field, errors[field.dataset.field])
    for (const field of managerFields) fieldError(field, errors[field.dataset.manager])
    for (const field of protectionFields) fieldError(field, errors[field.dataset.protection])
    const protection = protectionFields.find(field => errors[field.dataset.protection])
    const manager = managerFields.find(field => errors[field.dataset.manager])
    const first = fields.find(field => errors[field.dataset.field])
    fieldsError.hidden = !errors.fields
    fieldsError.textContent = errors.fields || ''
    const invalid = extras.find(row => row.sort.getAttribute('aria-invalid') === 'true')
    designError.textContent = errors.appearance || ''
    designError.hidden = !errors.appearance
    const badDesign = design.find(field => field.getAttribute('aria-invalid') === 'true')
    visibilityError.hidden = !errors.visibility
    visibilityError.textContent = errors.visibility || ''
    const target = first || (errors.visibility && visibilityError) || (errors.fields ? invalid?.sort || fieldsError : manager || (errors.appearance ? badDesign || designError : protection))
    const panel = target?.closest('[role="tabpanel"]')
    showTab(panel ? document.getElementById(panel.getAttribute('aria-labelledby')) : tabs[0])
    notify(errors.warning || (target ? '' : text.errorSave), 'danger')
    return target || message
  }

  for (const control of [managerStatus, ...managerFields, ...protectionFields]) {
    control.addEventListener('input', () => {
      if (control === captcha || control === managerStatus) render()
      fieldError(control === managerStatus ? managerEmails : control, '')
      dirtyLabel.hidden = saved === snapshot()
      message.hidden = true
    })
  }

  for (const row of extras) {
    for (const control of [row.enabled, row.required, row.sort, ...row.captions]) {
      control.addEventListener(control === row.sort || row.captions.includes(control) ? 'input' : 'change', () => {
        render()
        dirtyLabel.hidden = saved === snapshot()
        message.hidden = true
        fieldsError.hidden = true
        row.sort.classList.remove('is-invalid')
        row.sort.removeAttribute('aria-invalid')
      })
    }
  }

  for (const control of [schedule, ...dayFields]) {
    control.addEventListener('input', () => {
      render()
      fieldsError.hidden = message.hidden = true
      dirtyLabel.hidden = saved === snapshot()
    })
  }
  for (const control of [status, purge, customerStatus, ...fields]) {
    control.addEventListener('change', () => {
      dirtyLabel.hidden = saved === snapshot()
      message.hidden = true
      for (const field of fields) {
        if (field === control || !status.checked) fieldError(field, '')
      }
      render()
    })
  }
  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (saving || clearing) return
    const errors = {}
    for (const field of design) {
      if (field.dataset.locale && (/[<>\p{Cc}\u2028\u2029]/u.test(field.value) || [...field.value].length > 60)) {
        field.setAttribute('aria-invalid', 'true')
        errors.appearance = designError.dataset.error
      }
    }
    for (const { sort } of extras) {
      const invalid = !sort.validity.valid || !/^\d{1,3}$/.test(sort.value)
      sort.classList.toggle('is-invalid', invalid)
      sort.setAttribute('aria-invalid', String(invalid))
      if (invalid) errors.fields = fieldsError.dataset.error
    }
    for (const field of fields) {
      if (status.checked && field.value === '0' && !('optional' in field.dataset)) errors[field.dataset.field] = field.dataset.error
    }
    for (const field of protectionFields) {
      if (field !== captcha && (!field.validity.valid || !/^(0|[1-9]\d{0,3})$/.test(field.value))) {
        errors[field.dataset.protection] = field.dataset.error
      }
    }
    if (Object.keys(errors).length) {
      showErrors(errors).focus()
      return
    }
    const body = new FormData(form)
    for (const input of extended) {
      if (input.type === 'checkbox' && !input.name.endsWith('[]')) body.set(input.name, input.checked ? '1' : '0')
      if (input.closest('[data-variants] label[hidden]')) body.set(input.name, '')
    }
    body.set(schedule.name, schedule.checked ? '1' : '0')
    body.set(customerStatus.name, customerStatus.checked ? '1' : '0')
    // Unchecked and disabled switches are absent from FormData.
    for (const { enabled, required } of extras) {
      body.set(enabled.name, enabled.checked ? '1' : '0')
      body.set(required.name, enabled.checked && required.checked ? '1' : '0')
    }
    if (purge.checked) {
      if (!purge.dataset.purge || !window.ocnRiskText || !window.confirm(purge.dataset.purge + '\n\n' + window.ocnRiskText)) return
      body.set('ocn_risk_ack', '1')
    }
    const days = retention?.valueAsNumber || 0
    if (days > 0 && (!savedDays || days < savedDays)) {
      if (!retention.dataset.confirm || !window.ocnRiskText || !window.confirm(retention.dataset.confirm + '\n\n' + window.ocnRiskText)) return
      body.set('retention_ack', '1')
    }
    if (!journalDays.disabled && journalDays.valueAsNumber < savedJournalDays) {
      if (!journalDays.dataset.confirm || !window.confirm(journalDays.dataset.confirm)) return
      body.set('journal_ack', '1')
    }
    const close = event.submitter?.name === 'close'
    if (close) body.set('close', '1')
    saving = true
    form.inert = actions.inert = true
    form.setAttribute('aria-busy', 'true')
    notify(text.saving, 'info')
    let focus = message
    try {
      const response = await fetch(form.action, {
        method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      if (!response.ok) throw new Error()
      const data = await response.json()
      if (data.error || !data.success) {
        focus = showErrors(data.error || {})
        return
      }
      if (close) {
        leaving = true
        location.assign(data.redirect || container.querySelector('[data-cancel]').href)
        return
      }
      savedHours = dayFields.map(field => field.value)
      saved = snapshot()
      savedDays = days
      savedJournalDays = journalDays.valueAsNumber
      dirtyLabel.hidden = true
      historyPanel.dispatchEvent(new Event('ocn:settings-saved'))
      notify(data.success, 'success')
    } catch {
      notify(text.errorSave, 'danger')
    } finally {
      form.inert = actions.inert = false
      form.removeAttribute('aria-busy')
      saving = false
      if (!journal.hidden) loadJournal()
      focus.focus({ preventScroll: true })
      focus.scrollIntoView({ block: 'nearest' })
    }
  })

  for (const link of container.querySelectorAll('[data-cancel], [data-store]')) {
    link.addEventListener('click', event => {
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
      if (saved !== snapshot() && !confirm(text.textDiscard)) event.preventDefault()
      else leaving = true
    })
  }
  window.addEventListener('beforeunload', event => {
    if (leaving || saved === snapshot()) return
    event.preventDefault()
    event.returnValue = true
  })
  window.addEventListener('pageshow', () => { leaving = false })
  render()
  saved = snapshot()
})()
