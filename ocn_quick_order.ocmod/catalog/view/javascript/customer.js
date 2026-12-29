(() => {
  const ticket = location.hash.slice(1)
  history.replaceState(null, '', location.pathname + location.search)
  if (/^[a-f0-9]{64}$/.test(ticket)) {
    document.querySelector('[name=ticket]').value = ticket
    document.querySelector('button').disabled = false
  }
})()
