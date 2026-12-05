/* Lenful Connect WooCommerce — admin interactions. No credentials exposed. */
(() => {
  /* ── Selection (session-persisted) ── */
  const KEY = 'lenfulWooSelectedOrders'
  /* Only numeric order ids are ever kept: values come from sessionStorage and end up in selectors / hidden form fields. */
  const getSelected = () => { try { const v = JSON.parse(sessionStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v.filter(id => typeof id === 'string' && /^\d+$/.test(id)) : [] } catch { return [] } }
  const setSelected = ids => sessionStorage.setItem(KEY, JSON.stringify([...new Set(ids)]))
  const boxes = () => [...document.querySelectorAll('.lf-order-select')]

  function refreshSelection () {
    const sel = getSelected()
    boxes().forEach(b => { b.checked = sel.includes(b.value) })
    const badge = document.querySelector('#lf-selected-count')
    if (badge) {
      badge.textContent = `Selected: ${sel.length}`
      badge.classList.toggle('lf-selected-active', sel.length > 0)
      badge.classList.toggle('lf-selected-idle', sel.length === 0)
    }
    const master = document.querySelector('#lf-select-all')
    if (master) master.checked = boxes().length > 0 && boxes().every(b => b.checked)
    const syncBtn = document.querySelector('#lf-bulk-sync-btn')
    if (syncBtn) {
      const eligible = sel.filter(id => {
        const row = document.querySelector(`tr[data-order-id="${id}"]`)
        return row && !row.dataset.synced
      }).length
      syncBtn.disabled = eligible === 0
      const label = syncBtn.querySelector('.lf-bulk-label')
      if (label) label.textContent = eligible > 0 ? `Sync selected (${eligible})` : 'Sync selected'
    }
    /* Highlight rows */
    document.querySelectorAll('tr[data-order-id]').forEach(r => {
      r.classList.toggle('lf-row-selected', sel.includes(r.dataset.orderId))
    })
  }
  refreshSelection()

  /* Per-checkbox */
  document.addEventListener('change', e => {
    if (!e.target.matches('.lf-order-select')) return
    const sel = getSelected().filter(id => id !== e.target.value)
    if (e.target.checked) sel.push(e.target.value)
    setSelected(sel); refreshSelection()
  })

  /* Master toggle */
  const master = document.querySelector('#lf-select-all')
  if (master) master.addEventListener('change', () => {
    const sel = getSelected().filter(id => !boxes().some(b => b.value === id))
    if (master.checked) boxes().forEach(b => sel.push(b.value))
    setSelected(sel); refreshSelection()
  })

  /* Bulk form */
  const bulk = document.querySelector('#lf-bulk')
  if (bulk) bulk.addEventListener('submit', e => {
    const sel = getSelected()
    if (sel.length === 0) { e.preventDefault(); alert('Select at least one order.'); return }
    if (sel.length > 20) { e.preventDefault(); alert('Select at most 20 orders per batch.'); return }
    sel.forEach(id => {
      if (!boxes().some(b => b.value === id)) {
        const inp = document.createElement('input')
        inp.type = 'hidden'; inp.name = 'order_ids[]'; inp.value = id; bulk.appendChild(inp)
      }
    })
    if (!confirm(`Send the recipient name, shipping address, phone number, customer note and item details of ${sel.length} selected WooCommerce order(s) to Lenful (seller-v8.lenful.com) and add them to your Lenful inbox?`)) e.preventDefault()
    else { setSelected([]); setTimeout(() => bulk.querySelectorAll('button[type=submit]').forEach(b => { b.disabled = true }), 0) }
  })

  /* Single sync confirm */
  document.addEventListener('click', e => {
    const btn = e.target.closest('.lf-single-sync')
    if (!btn) return
    if (!confirm('Send this order\'s recipient name, shipping address, phone number, customer note and item details to Lenful (seller-v8.lenful.com) and add it to your Lenful inbox?')) e.preventDefault()
    else setTimeout(() => { btn.disabled = true }, 0)
  })

  /* ── Copy to clipboard ── */
  document.addEventListener('click', async e => {
    const btn = e.target.closest('[data-copy]')
    if (!btn) return
    e.preventDefault()
    try {
      await navigator.clipboard.writeText(btn.dataset.copy)
      const orig = btn.innerHTML
      btn.innerHTML = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>'
      setTimeout(() => { btn.innerHTML = orig }, 1200)
    } catch (_) { /* browser permission */ }
  })

  /* ── Product expand/collapse ── */
  document.addEventListener('click', e => {
    const btn = e.target.closest('.lf-expand-btn')
    if (!btn) return
    const row = btn.closest('tr')
    if (!row) return
    const expanded = row.querySelector('.lf-expanded-items')
    if (!expanded) return
    const isOpen = expanded.style.display !== 'none'
    expanded.style.display = isOpen ? 'none' : 'block'
    btn.textContent = isOpen ? btn.dataset.labelClosed : 'Collapse'
  })

  /* ── Slide-over drawer ── */
  const overlay = document.querySelector('#lf-drawer-overlay')
  const drawer = overlay ? overlay.querySelector('.lf-drawer') : null

  function openDrawer (orderId) {
    if (!overlay || !drawer || !/^\d+$/.test(String(orderId))) return
    const source = document.querySelector(`#lf-drawer-data-${orderId}`)
    if (!source) return
    const body = drawer.querySelector('.lf-drawer-body')
    if (body) body.innerHTML = source.innerHTML
    const title = drawer.querySelector('.lf-drawer-title')
    if (title) title.textContent = `Order #${orderId}`
    overlay.classList.add('is-open')
    document.body.style.overflow = 'hidden'
    /* Activate first tab */
    const tabs = [...drawer.querySelectorAll('[data-lf-tab]')]
    const panels = [...drawer.querySelectorAll('.lf-drawer-panel')]
    if (tabs.length) {
      tabs.forEach((t, i) => {
        t.classList.toggle('is-active', i === 0)
      })
      panels.forEach((p, i) => {
        p.classList.toggle('is-active', i === 0)
      })
    }
  }

  function closeDrawer () {
    if (!overlay) return
    overlay.classList.remove('is-open')
    document.body.style.overflow = ''
  }

  /* Open triggers */
  document.addEventListener('click', e => {
    const trigger = e.target.closest('[data-open-drawer]')
    if (trigger) { e.preventDefault(); openDrawer(trigger.dataset.openDrawer) }
  })

  /* Close triggers */
  if (overlay) overlay.addEventListener('click', e => { if (e.target === overlay) closeDrawer() })
  document.addEventListener('click', e => { if (e.target.closest('.lf-drawer-close')) closeDrawer() })
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeDrawer() })

  /* Drawer tabs */
  document.addEventListener('click', e => {
    const tab = e.target.closest('[data-lf-tab]')
    if (!tab || !drawer) return
    const parent = tab.closest('.lf-drawer-tabs') || drawer
    parent.querySelectorAll('[data-lf-tab]').forEach(t => t.classList.toggle('is-active', t === tab))
    const body = drawer.querySelector('.lf-drawer-body')
    if (body) body.querySelectorAll('.lf-drawer-panel').forEach(p => {
      p.classList.toggle('is-active', p.dataset.panel === tab.dataset.lfTab)
    })
  })

  /* ── Alert dismiss ── */
  document.addEventListener('click', e => {
    const btn = e.target.closest('.lf-alert-dismiss')
    if (btn) { const banner = btn.closest('.lf-alert-banner'); if (banner) banner.remove() }
  })

  /* ── Help modal ── */
  const modal = document.querySelector('#lf-help-modal')
  document.addEventListener('click', e => {
    if (e.target.closest('[data-lf-help]') && modal) modal.hidden = false
    if (e.target.closest('[data-lf-help-close]') && modal) modal.hidden = true
    if (e.target === modal) modal.hidden = true
  })

  /* ── Detail-page tabs (order_page) ── */
  const pageTabs = [...document.querySelectorAll('[data-lf-page-tab]')]
  pageTabs.forEach(tab => tab.addEventListener('click', () => {
    pageTabs.forEach(t => t.classList.toggle('is-active', t === tab))
    document.querySelectorAll('.lf-tab-panel').forEach(p => { p.hidden = p.id !== `lf-tab-${tab.dataset.lfPageTab}` })
  }))
})()
