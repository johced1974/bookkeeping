// Invoicing: invoice editor with autosave, live totals, inline customer/product creation.
(function () {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));

  async function post(path, body) {
    const res = await fetch(BK.base + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
      body: JSON.stringify(body), credentials: 'same-origin',
    });
    let json = {};
    try { json = await res.json(); } catch (_) { /* ignore */ }
    if (!res.ok) { const e = new Error(json.error || res.statusText); e.status = res.status; throw e; }
    return json;
  }

  // Inline create dialogs (customer/product) post JSON instead of navigating away.
  function inlineForm(sel, path, onDone) {
    const f = $(sel);
    if (!f) return;
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = {};
      new FormData(f).forEach((v, k) => { if (k !== '_csrf' && k !== 'id') data[k] = v; });
      const err = $('[data-form-error]', f);
      err.textContent = '';
      try {
        const r = await post(path, data);
        f.closest('dialog').close();
        f.reset();
        onDone(r);
      } catch (ex) { err.textContent = ex.message; }
    });
  }

  const root = $('[data-invoice-editor]');
  if (!root) return;
  const state = JSON.parse($('#invoice-state').textContent);
  const L = JSON.parse($('#invoice-i18n').textContent);
  const tbody = $('[data-rows]', root);
  const ind = $('[data-save-indicator]', root), indText = $('[data-save-text]', root);
  const f = (k) => $(`[data-f=${k}]`, root);
  const products = new Map(state.products.map((p) => [String(p.id), p]));
  const locale = state.locale === 'en' ? 'en-GB' : 'sv-SE';
  let timer = null, inFlight = null, queued = false;

  // Money helpers (öre integers)
  function parse(s) {
    s = String(s ?? '').replace(/[\s  ']/g, '').replace('−', '-');
    if (s === '') return null;
    const c = s.lastIndexOf(','), d = s.lastIndexOf('.');
    if (c >= 0 && d >= 0) s = c > d ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '');
    else s = s.replace(',', '.');
    if (!/^-?\d+(\.\d{0,2})?$/.test(s)) return NaN;
    return Math.round(parseFloat(s) * 100);
  }
  const fmt = (o) => (o / 100).toLocaleString(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const roundHalfAway = (x) => Math.sign(x) * Math.round(Math.abs(x));

  function vatType() {
    const c = state.customers[f('customer_id').value];
    return c ? c.vat : 'se';
  }
  function zeroVat() { return vatType() !== 'se' || !state.vat_registered; }

  function rowHtml() {
    const opts = state.products.map((p) => `<option value="${p.id}">${p.name.replace(/</g, '&lt;')}</option>`).join('');
    return `<td class="c-prod"><select data-k="product_id"><option value="">${L.pick_product}</option>${opts}</select></td>
      <td class="c-text"><textarea data-k="description" rows="1" placeholder="${L.row_text}"></textarea></td>
      <td class="c-qty"><input data-k="quantity" class="amt" inputmode="decimal" placeholder="1"></td>
      <td class="c-unit"><input data-k="unit" list="unit-list" placeholder="st"></td>
      <td class="c-price"><input data-k="price" class="amt" inputmode="decimal" placeholder="0,00"></td>
      <td class="c-vat"><select data-k="vat_rate"><option value="25">25 %</option><option value="12">12 %</option><option value="6">6 %</option><option value="0">0 %</option></select></td>
      <td class="c-amt mono right" data-amt></td>
      <td class="c-x"><button type="button" class="row-x" tabindex="-1" title="×">×</button></td>`;
  }
  function addRow(d = {}) {
    const tr = document.createElement('tr');
    tr.innerHTML = rowHtml();
    for (const k of ['product_id', 'description', 'quantity', 'unit', 'price']) $(`[data-k=${k}]`, tr).value = d[k] ?? '';
    $('[data-k=vat_rate]', tr).value = String(d.vat_rate ?? 25);
    tr.dataset.account = d.account || ''; // sales account chosen through the API; follows the row
    tbody.appendChild(tr);
    autoGrow($('[data-k=description]', tr));
    return tr;
  }
  function autoGrow(t) { t.style.height = 'auto'; t.style.height = Math.min(t.scrollHeight, 160) + 'px'; }

  function rows() {
    return $$('tr', tbody).map((tr) => {
      const o = {};
      for (const k of ['product_id', 'description', 'quantity', 'unit', 'price', 'vat_rate']) o[k] = $(`[data-k=${k}]`, tr).value;
      o.account = tr.dataset.account || '';
      return o;
    });
  }

  function recalc() {
    const zero = zeroVat();
    const byRate = {};
    let net = 0;
    $$('tr', tbody).forEach((tr) => {
      const q = parse($('[data-k=quantity]', tr).value), p = parse($('[data-k=price]', tr).value);
      const qty = q === null ? 100 : q, price = p === null ? 0 : p;
      const vatSel = $('[data-k=vat_rate]', tr);
      vatSel.disabled = zero;
      const amtCell = $('[data-amt]', tr);
      if (Number.isNaN(qty) || Number.isNaN(price)) { amtCell.textContent = '—'; amtCell.classList.add('bad'); return; }
      amtCell.classList.remove('bad');
      const amt = roundHalfAway(qty * price / 100);
      amtCell.textContent = (p === null && !$('[data-k=description]', tr).value) ? '' : fmt(amt);
      const rate = zero ? 0 : Number(vatSel.value);
      byRate[rate] = (byRate[rate] || 0) + amt;
      net += amt;
    });
    let vat = 0;
    const lines = $('[data-t=vat-lines]', root);
    lines.innerHTML = '';
    Object.keys(byRate).map(Number).sort((a, b) => b - a).forEach((rate) => {
      const v = roundHalfAway(byRate[rate] * rate / 100);
      vat += v;
      if (rate === 0 && !zero) return;
      const div = document.createElement('div');
      div.className = 'tot-row';
      div.innerHTML = `<span>${L.pdf_vat_line.replace('{rate}', rate).replace('{base}', fmt(byRate[rate]))}</span><span class="mono">${fmt(v)}</span>`;
      lines.appendChild(div);
    });
    const gross = net + vat;
    const total = state.round ? Math.round(gross / 100) * 100 : gross;
    $('[data-t=net]', root).textContent = fmt(net);
    $('[data-t=total]', root).textContent = fmt(total);
    $('[data-t=rounding-row]', root).hidden = total === gross;
    $('[data-t=rounding]', root).textContent = fmt(total - gross);
    const hint = $('[data-vat-hint]', root);
    const vt = vatType();
    hint.hidden = !zero;
    hint.textContent = !state.vat_registered ? L.not_vat_registered : (vt === 'eu' ? L.reverse_charge_hint : L.export_hint);
  }

  // Dates: due date = invoice date + terms; editing the due date changes the terms.
  function addDays(iso, n) { const d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
  function daysBetween(a, b) { return Math.round((new Date(b + 'T12:00:00Z') - new Date(a + 'T12:00:00Z')) / 86400000); }
  function terms() {
    const t = f('payment_terms');
    if (!t) return 0;
    if (t.value === '') { const c = state.customers[f('customer_id').value]; t.value = c ? c.terms : state.default_terms; }
    return Math.max(0, parseInt(t.value, 10) || 0);
  }
  function syncDue() { const due = f('due_date'); if (due && f('invoice_date').value) due.value = addDays(f('invoice_date').value, terms()); }

  function payload() {
    return {
      revision: state.revision,
      customer_id: f('customer_id').value || null,
      invoice_date: f('invoice_date').value,
      payment_terms: f('payment_terms') ? terms() : 0,
      delivery_date: f('delivery_date').value || null,
      our_reference: f('our_reference').value,
      their_reference: f('their_reference').value,
      notes: f('notes').value,
      rows: rows(),
    };
  }

  function setInd(cls, text) { ind.className = 'save-indicator ' + (cls || ''); indText.textContent = text; }
  function showErrors(list) {
    const box = $('[data-errors]', root);
    box.innerHTML = '';
    (list || []).forEach((m) => { const s = document.createElement('span'); s.className = 'err'; s.textContent = m; box.appendChild(s); });
    $('[data-issue]', root).disabled = !state.id || (list || []).length > 0;
  }

  async function save() {
    clearTimeout(timer);
    if (inFlight) { queued = true; return inFlight; }
    setInd('saving', L.saving);
    inFlight = (async () => {
      try {
        const r = state.id ? await post('/api/invoices/' + state.id, payload()) : await post('/api/invoices', payload());
        if (!state.id) {
          state.id = r.id;
          history.replaceState(null, '', r.url);
          $('[data-issue-form]', root).action = r.url + '/issue';
          const pv = $('[data-preview]', root); pv.href = r.url + '/pdf'; pv.hidden = false;
        }
        state.revision = r.revision;
        setInd('', L.saved + ' ' + new Date().toLocaleTimeString(locale));
        showErrors(r.errors);
        if (r.totals) $('[data-t=total]', root).textContent = fmt(r.totals.total);
      } catch (e) {
        if (!e.status) { setInd('error', L.offline); timer = setTimeout(save, 4000); }
        else setInd('error', e.message || L.save_failed);
      } finally {
        inFlight = null;
        if (queued) { queued = false; setTimeout(save, 50); }
      }
    })();
    return inFlight;
  }
  function changed() { recalc(); setInd('dirty', L.saving); clearTimeout(timer); timer = setTimeout(save, 700); }

  // Events
  root.addEventListener('input', (e) => {
    if (e.target.matches('textarea[data-k]')) autoGrow(e.target);
    if (e.target.matches('[data-f=payment_terms], [data-f=invoice_date]')) syncDue();
    if (e.target.matches('[data-f=due_date]') && e.target.value) {
      const n = daysBetween(f('invoice_date').value, e.target.value);
      if (n >= 0) f('payment_terms').value = n;
    }
    if (e.target.closest('[data-f], [data-rows]')) changed();
  });
  root.addEventListener('change', (e) => {
    const t = e.target;
    if (t.matches('[data-k=product_id], [data-k=vat_rate]')) t.closest('tr').dataset.account = '';
    if (t.matches('[data-k=product_id]')) {
      const p = products.get(t.value), tr = t.closest('tr');
      if (p) {
        $('[data-k=description]', tr).value = p.description ? p.name + '\n' + p.description : p.name;
        $('[data-k=unit]', tr).value = p.unit;
        $('[data-k=price]', tr).value = p.price;
        $('[data-k=vat_rate]', tr).value = String(p.vat);
        if (!$('[data-k=quantity]', tr).value) $('[data-k=quantity]', tr).value = '1';
        autoGrow($('[data-k=description]', tr));
        if (tr === tbody.lastElementChild) addRow();
      }
      changed();
    }
    if (t.matches('[data-f=customer_id]')) {
      const c = state.customers[t.value];
      if (c && f('payment_terms')) { f('payment_terms').value = c.terms; syncDue(); }
      if (c && c.ref && !f('their_reference').value) f('their_reference').value = c.ref;
      changed();
    }
    if (t.matches('select[data-k], input[type=date]')) changed();
  });
  root.addEventListener('click', (e) => {
    const x = e.target.closest('.row-x');
    if (x) { x.closest('tr').remove(); if (!tbody.children.length) addRow(); changed(); }
    if (e.target.closest('[data-add-row]')) { $('[data-k=product_id]', addRow()).focus(); }
  });
  $('[data-issue-form]', root).addEventListener('submit', async (e) => {
    if (inFlight || timer) { e.preventDefault(); await save(); if (!$('[data-errors]', root).children.length) e.target.submit(); }
  });
  $('[data-preview]', root).addEventListener('click', async (e) => { if (timer || inFlight) { e.preventDefault(); await save(); window.open(e.currentTarget.href, '_blank'); } });
  window.addEventListener('beforeunload', (e) => { if (timer || inFlight) { e.preventDefault(); e.returnValue = ''; } });

  inlineForm('[data-customer-form]', '/api/customers', (c) => {
    state.customers[c.id] = { terms: c.payment_terms, vat: c.vat_type, ref: c.their_reference, email: c.email };
    const o = new Option(`${c.name} (${c.customer_no})`, c.id, true, true);
    f('customer_id').add(o);
    f('customer_id').dispatchEvent(new Event('change', { bubbles: true }));
  });
  inlineForm('[data-product-form]', '/api/products', (p) => {
    state.products.push(p);
    products.set(String(p.id), p);
    $$('[data-k=product_id]', tbody).forEach((s) => s.add(new Option(p.name, p.id)));
    let tr = $$('tr', tbody).find((r) => !$('[data-k=product_id]', r).value && !$('[data-k=description]', r).value) || addRow();
    const sel = $('[data-k=product_id]', tr);
    sel.value = String(p.id);
    sel.dispatchEvent(new Event('change', { bubbles: true }));
  });

  // Init
  (state.rows.length ? state.rows : [{}]).forEach(addRow);
  if (state.rows.length) addRow();
  if (f('payment_terms') && state.payment_terms !== null) f('payment_terms').value = state.payment_terms;
  syncDue();
  recalc();
  if (state.id) save(); // refresh errors and totals
})();
