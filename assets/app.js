/* Cass Bookkeeping — client script (no build step, no dependencies). */
(function () {
  'use strict';
  const BK = window.BK || {};
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));

  // ---------- Money helpers (öre integers) ----------
  const Money = {
    parse(s) {
      if (s == null) return 0;
      s = String(s).replace(/[\s  ']/g, '').replace('−', '-');
      if (!s) return 0;
      const c = s.lastIndexOf(','), d = s.lastIndexOf('.');
      if (c >= 0 && d >= 0) s = c > d ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '');
      else s = s.replace(',', '.');
      if (!/^-?\d*(\.\d{0,2})?$/.test(s) || s === '-' || s === '.') return NaN;
      const neg = s.startsWith('-');
      const [i, f = ''] = s.replace('-', '').split('.');
      const v = (parseInt(i || '0', 10) * 100) + parseInt((f + '00').slice(0, 2), 10);
      return neg ? -v : v;
    },
    format(ore) {
      const neg = ore < 0; ore = Math.abs(ore);
      const kr = Math.floor(ore / 100).toString(), o = String(ore % 100).padStart(2, '0');
      const sep = BK.locale === 'en' ? ',' : ' ', dec = BK.locale === 'en' ? '.' : ',';
      return (neg ? '-' : '') + kr.replace(/\B(?=(\d{3})+(?!\d))/g, sep) + dec + o;
    },
  };

  // Draft delete button in the editor appears as soon as autosave has created the draft.
  function showDeleteDraft(id) {
    const f = document.querySelector('form[data-delete-draft]');
    if (f && id) { f.action = f.dataset.base + '/' + id + '/delete'; f.hidden = false; }
  }

  // ---------- Generic behaviours ----------
  // Quick text filter for admin tables: <input data-table-filter="#table-id">
  document.addEventListener('input', (e) => {
    const inp = e.target.closest('[data-table-filter]');
    if (!inp) return;
    const q = inp.value.trim().toLowerCase();
    $$(inp.dataset.tableFilter + ' tbody tr').forEach((tr) => { tr.hidden = q !== '' && !tr.textContent.toLowerCase().includes(q); });
  });

  document.addEventListener('submit', (e) => {
    const f = e.target.closest('form[data-confirm]');
    if (f && !confirm(f.dataset.confirm)) e.preventDefault();
  }, true);

  document.addEventListener('click', (e) => {
    const open = e.target.closest('[data-open]');
    if (open) {
      const dlg = $(open.dataset.open);
      if (dlg) {
        const data = open.dataset.account ? JSON.parse(open.dataset.account) : null;
        if (data) {
          $$('input, select', dlg).forEach((el) => {
            if (!el.name || el.name === '_csrf') return;
            if (el.type === 'checkbox') el.checked = !!Number(data[el.name] ?? 0);
            else el.value = data[el.name] ?? '';
          });
          const num = $('input[name=number]', dlg);
          if (num) num.readOnly = !!data.id;
        }
        dlg.showModal();
      }
    }
    if (e.target.closest('[data-close]')) e.target.closest('dialog')?.close();
    const row = e.target.closest('tr[data-href]');
    if (row && !e.target.closest('a, button, input, form')) location.href = row.dataset.href;
    const copy = e.target.closest('[data-copy]');
    if (copy) {
      const src = copy.parentElement.querySelector('[data-copy-src]');
      navigator.clipboard?.writeText(src.textContent.trim());
      copy.textContent = '✓';
    }
  });

  // Opening balances: live sum and filters
  const ib = $('[data-ib-form]');
  if (ib) {
    const sum = () => {
      let t = 0;
      $$('[data-ib]', ib).forEach((i) => { const v = Money.parse(i.value); if (!isNaN(v)) t += v; });
      const el = $('[data-ib-sum]', ib);
      el.textContent = Money.format(t);
      el.style.color = t === 0 ? 'var(--green)' : 'var(--red)';
    };
    ib.addEventListener('input', sum); sum();
    const only = $('[data-only-nonzero]', ib), q = $('[data-filter-rows]', ib);
    const filter = () => {
      const term = (q.value || '').toLowerCase();
      $$('#ib-table tbody tr').forEach((tr) => {
        const hasVal = $('input', tr).value.trim() !== '';
        const match = !term || tr.textContent.toLowerCase().includes(term);
        tr.style.display = match && (!only.checked || hasVal || term) ? '' : 'none';
      });
    };
    only.addEventListener('change', filter); q.addEventListener('input', filter); filter();
  }

  // ---------- Voucher editor with autosave ----------
  const root = $('[data-voucher-editor]');
  if (!root) return;

  const state = JSON.parse($('#voucher-state').textContent);
  const accounts = JSON.parse($('#voucher-accounts').textContent);
  const L = JSON.parse($('#voucher-i18n').textContent);
  const accMap = new Map(accounts.map((a) => [String(a.n), a]));
  const tbody = $('[data-rows]', root);
  const ind = $('[data-save-indicator]', root), indText = $('[data-save-text]', root);
  const ro = state.readonly;
  let dirty = false, inFlight = null, queued = false, timer = null, lastSent = null;

  function setIndicator(cls, text) {
    ind.className = 'save-indicator ' + (cls || '');
    indText.textContent = text;
  }

  function rowHtml() {
    return `<td class="col-acc"><input class="acc" data-k="account" inputmode="numeric" autocomplete="off" placeholder="····"></td>
      <td class="col-name"><div class="acc-name"></div></td>
      <td class="col-text"><input data-k="description" autocomplete="off" placeholder="${L.row_text_ph}"></td>
      <td class="col-amt"><input class="amt" data-k="debit" inputmode="decimal" autocomplete="off" placeholder="${L.debit_ph}"></td>
      <td class="col-amt"><input class="amt" data-k="credit" inputmode="decimal" autocomplete="off" placeholder="${L.credit_ph}"></td>
      <td class="col-x">${ro ? '' : '<button type="button" class="row-x" tabindex="-1" title="×">×</button>'}</td>`;
  }

  function addRow(data = {}) {
    const tr = document.createElement('tr');
    tr.className = 'row';
    tr.innerHTML = rowHtml();
    for (const k of ['account', 'description', 'debit', 'credit']) {
      const i = $(`[data-k=${k}]`, tr);
      i.value = data[k] ?? '';
      if (ro) i.readOnly = true;
    }
    tbody.appendChild(tr);
    showName(tr);
    return tr;
  }

  function showName(tr) {
    const v = $('[data-k=account]', tr).value.trim();
    const el = $('.acc-name', tr);
    const a = accMap.get(v);
    el.classList.toggle('bad', !!v && !a);
    el.innerHTML = '';
    if (a) {
      el.textContent = a.name;
      if (a.vat) { const b = document.createElement('span'); b.className = 'badge badge-blue small vat'; b.textContent = 'R' + a.vat; el.appendChild(b); }
      if (a.r && state.vat_registered) { const b = document.createElement('span'); b.className = 'badge small vat-rate'; b.textContent = a.r + ' %'; el.appendChild(b); }
    } else if (v) {
      el.textContent = L.unknown_account;
      if (!ro && /^[1-9]\d{3}$/.test(v)) {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'create-acc'; b.tabIndex = -1;
        b.textContent = '+ ' + L.create_account;
        b.addEventListener('mousedown', (e) => e.preventDefault());
        b.addEventListener('click', () => openAccountDialog(v));
        el.appendChild(b);
      }
    }
  }

  // Create a missing account inline, then refresh every row that uses it.
  function openAccountDialog(number) {
    const dlg = document.getElementById('account-dialog');
    if (!dlg) return;
    const f = dlg.querySelector('[data-account-form]');
    f.number.value = number; f.name.value = '';
    dlg.querySelector('[data-account-error]').textContent = '';
    // Suggest the VAT box of the nearest existing account in the same group (e.g. 3041 -> 3001).
    const near = accounts.filter((a) => String(a.n).slice(0, 2) === number.slice(0, 2) && a.vat)
      .sort((x, y) => Math.abs(x.n - number) - Math.abs(y.n - number))[0];
    f.vat_box.value = near ? near.vat : '';
    const nearR = accounts.filter((a) => String(a.n).slice(0, 2) === number.slice(0, 2) && a.r)
      .sort((x, y) => Math.abs(x.n - number) - Math.abs(y.n - number))[0];
    f.vat_rate.value = nearR ? nearR.r : '';
    dlg.showModal();
    setTimeout(() => f.name.focus(), 30);
  }
  document.querySelector('[data-account-form]')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target, dlg = f.closest('dialog'), errBox = dlg.querySelector('[data-account-error]');
    try {
      const a = await api('/api/accounts', { number: f.number.value.trim(), name: f.name.value.trim(), vat_box: f.vat_box.value, vat_rate: f.vat_rate.value });
      accounts.push(a); accounts.sort((x, y) => x.n - y.n);
      accMap.set(String(a.n), a);
      tbody.querySelectorAll('tr.row').forEach(showName);
      dlg.close();
      dirty = true; save();
    } catch (err) {
      errBox.textContent = '';
      const s = document.createElement('span'); s.className = 'err'; s.textContent = err.message; errBox.appendChild(s);
    }
  });

  function rows() {
    return $$('tr.row', tbody).map((tr) => ({
      account: $('[data-k=account]', tr).value.trim(),
      description: $('[data-k=description]', tr).value.trim(),
      debit: $('[data-k=debit]', tr).value.trim(),
      credit: $('[data-k=credit]', tr).value.trim(),
    }));
  }

  function ensureTrailingRow() {
    if (ro) return;
    const trs = $$('tr.row', tbody);
    const last = trs[trs.length - 1];
    const empty = (tr) => $$('input', tr).every((i) => i.value.trim() === '');
    if (!last || !empty(last)) addRow();
    if (trs.length < 2) addRow();
  }

  function totals() {
    let d = 0, c = 0, bad = false;
    rows().forEach((r) => {
      const dv = Money.parse(r.debit), cv = Money.parse(r.credit);
      if (isNaN(dv) || isNaN(cv)) bad = true; else { d += dv; c += cv; }
    });
    $('[data-total-debit]', root).textContent = Money.format(d);
    $('[data-total-credit]', root).textContent = Money.format(c);
    const diff = $('[data-diff]', root);
    diff.textContent = Money.format(d - c);
    diff.className = 'right mono ' + (d === c && d > 0 && !bad ? 'ok' : (d !== c ? 'bad' : ''));
    const side = $('[data-diff-side]', root);
    if (side) {
      const ok = d === c && d > 0 && !bad;
      side.textContent = Money.format(d - c);
      side.className = 'mono ' + (ok ? 'ok' : (d !== c ? 'bad' : ''));
      const st = $('[data-post-state]', root);
      st.textContent = ok ? '✓' : (d !== c ? '≠' : '');
      st.className = 'post-state ' + (ok ? 'ok' : (d !== c ? 'bad' : ''));
    }
    updateRep();
    suggestSeries();
    return { d, c };
  }

  // Representation (607x, 763x): show the participants/purpose fields.
  const isRep = (n) => { n = parseInt(n, 10); return (n >= 6070 && n <= 6079) || (n >= 7630 && n <= 7639); };
  const repBox = $('[data-rep]', root);
  function hasRep() { return rows().some((r) => isRep(r.account)); }
  function updateRep() {
    if (!repBox) return;
    const p = $('[data-f=participants]', root).value.trim(), u = $('[data-f=purpose]', root).value.trim();
    repBox.hidden = !(hasRep() || p || u);
    repBox.classList.toggle('missing', hasRep() && (!p || !u));
  }

  // Fortnox-style series: suggest B/C/D/E from the rows until the user picks a series by hand
  // (same rules as VoucherSeries::classify in PHP).
  var seriesSel = $('[data-f=series]', root); // var: totals() may run before this line
  var seriesTouched = !seriesSel || seriesSel.disabled || seriesSel.value !== 'A';
  seriesSel?.addEventListener('change', () => { seriesTouched = true; });
  function classifySeries(list) {
    const h = {};
    list.forEach((r) => {
      const a = parseInt(r.account, 10); if (!a) return;
      const d = Money.parse(r.debit) || 0, c = Money.parse(r.credit) || 0;
      const deb = d - c > 0, cred = c - d > 0;
      if (a >= 1900 && a <= 1989) h.bank = h.bank || deb || cred;
      else if (a >= 2440 && a <= 2449) { h.supD = h.supD || deb; h.supC = h.supC || cred; }
      else if (a >= 1510 && a <= 1519) { h.recD = h.recD || deb; h.recC = h.recC || cred; }
      else if (a >= 3000 && a <= 3799) h.sales = h.sales || cred;
    });
    if (h.bank && h.supD) return 'E';
    if (h.supC && !h.bank) return 'D';
    if (h.bank && h.recC) return 'C';
    if (h.recD && h.sales && !h.bank) return 'B';
    return 'A';
  }
  function suggestSeries() {
    if (!seriesSel || seriesTouched || ro) return;
    let code = classifySeries(rows());
    if (sinvOn && code === 'A') code = 'D'; // a supplier invoice still being filled in
    if (seriesSel.value !== code && [...seriesSel.options].some((o) => o.value === code)) seriesSel.value = code;
  }

  // ---------- Kvitto (already paid) or leverantörsfaktura (to be paid) ----------
  // A supplier invoice is booked on 2440 in series D and lands in the Leverantörsfakturor list;
  // a receipt is booked against the bank/card (1930). Switching rebooks the payment row.
  const docBox = $('[data-doctype]', root), sinvBox = $('[data-sinv]', root);
  var sinvOn = !!(state.sinv && state.sinv.enabled); // var: suggestSeries() may run before this line
  const isPayAcc = (n) => (n >= 1900 && n <= 1999) || (n >= 2890 && n <= 2899) || n === 2018;
  const sField = (k) => $(`[data-s=${k}]`, root);
  function sinvData() {
    const o = { enabled: sinvOn };
    $$('[data-s]', root).forEach((el) => { o[el.dataset.s] = el.value.trim(); });
    return o;
  }
  function rebook(toInvoice) {
    let n = 0;
    $$('tr.row', tbody).forEach((tr) => {
      const accIn = $('[data-k=account]', tr), a = parseInt(accIn.value, 10);
      if (!$('[data-k=credit]', tr).value.trim() || $('[data-k=debit]', tr).value.trim()) return;
      if (toInvoice ? isPayAcc(a) : (a >= 2440 && a <= 2449)) { accIn.value = toInvoice ? '2440' : '1930'; showName(tr); n++; }
    });
    return n;
  }
  let aiInvoice = null; // what the AI last read from the document, also for receipts
  function prefillSinv() {
    if (!sinvBox) return;
    const fill = (k, v) => { const el = sField(k); if (el && !el.value.trim() && v) el.value = v; };
    // Amounts come from the 2440 row below (in SEK), not from the document (which may be in another currency).
    if (aiInvoice) Object.entries(aiInvoice).forEach(([k, v]) => { if (!['total', 'vat', 'currency'].includes(k)) fill(k, v); });
    // No AI reading at hand (e.g. an older draft): the supplier is the first part of the description ("Wix.com – Premium…").
    fill('supplier', $('[data-f=description]', root).value.split(/\s+[–—-]\s+|,\s/)[0].trim());
    if (!sField('invoice_date').value) sField('invoice_date').value = $('[data-f=date]', root).value;
    if (!sField('total').value) {
      let t = 0;
      rows().forEach((r) => { const a = parseInt(r.account, 10); if (a >= 2440 && a <= 2449) t += (Money.parse(r.credit) || 0) - (Money.parse(r.debit) || 0); });
      if (t > 0) sField('total').value = Money.format(t);
    }
  }
  function fillSinv(inv) {
    if (!inv || !sinvBox) return;
    Object.entries(inv).forEach(([k, v]) => { const el = sField(k); if (el && v) el.value = v; });
  }
  function setDoc(type, opts = {}) {
    const on = type === 'supplier_invoice';
    if (docBox) {
      docBox.hidden = false;
      $$('[data-doc]', docBox).forEach((b) => { b.classList.toggle('on', b.dataset.doc === type); b.setAttribute('aria-checked', String(b.dataset.doc === type)); });
    }
    if (sinvBox) sinvBox.hidden = !on;
    const was = sinvOn;
    sinvOn = on;
    const moved = opts.rebook && was !== on ? rebook(on) : 0;
    if (on) prefillSinv();
    // The series follows the document (D for an unpaid bill), except on posted vouchers.
    if (seriesSel && !seriesSel.disabled && !ro) {
      let code = classifySeries(rows());
      if (on && code === 'A') code = 'D';
      if ([...seriesSel.options].some((o) => o.value === code)) seriesSel.value = code;
    }
    totals();
    return moved;
  }
  if (docBox && !ro) {
    $$('[data-doc]', docBox).forEach((b) => b.addEventListener('click', () => {
      if (b.disabled || (b.dataset.doc === 'supplier_invoice') === sinvOn) return;
      const moved = setDoc(b.dataset.doc, { rebook: true });
      if (moved) showAiNote('done', esc(sinvOn ? L.sinv_rebooked_2440 : L.sinv_rebooked_1930));
      changed();
    }));
  }
  $$('[data-s]', root).forEach((el) => el.addEventListener('input', changed));

  function payload() {
    return {
      _csrf: BK.csrf,
      revision: state.revision,
      date: $('[data-f=date]', root).value,
      series: $('[data-f=series]', root).value,
      description: $('[data-f=description]', root).value,
      participants: $('[data-f=participants]', root)?.value || '',
      purpose: $('[data-f=purpose]', root)?.value || '',
      rows: rows().filter((r) => r.account || r.description || r.debit || r.credit),
      sinv: sinvData(),
    };
  }

  function hasContent(p) {
    return p.description.trim() !== '' || p.rows.length > 0;
  }

  function showErrors(list) {
    const box = $('[data-errors]', root);
    box.innerHTML = '';
    (list || []).forEach((m) => { const s = document.createElement('span'); s.className = 'err'; s.textContent = m; box.appendChild(s); });
  }

  async function api(path, body) {
    const res = await fetch(BK.base + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
      body: JSON.stringify(body),
      credentials: 'same-origin',
    });
    let json = {};
    try { json = await res.json(); } catch (_) { /* ignore */ }
    if (!res.ok) { const err = new Error(json.error || res.statusText); err.status = res.status; err.code = json.code; throw err; }
    return json;
  }

  async function save() {
    if (ro) return;
    clearTimeout(timer);
    if (inFlight) { queued = true; return inFlight; }
    const p = payload();
    if (!state.id && !hasContent(p)) return;
    const sig = JSON.stringify([p.date, p.series, p.description, p.rows, p.sinv]);
    if (sig === lastSent && !dirty) return;
    setIndicator('saving', L.saving);
    dirty = false;
    inFlight = (async () => {
      try {
        const r = state.id ? await api('/api/vouchers/' + state.id, p) : await api('/api/vouchers', p);
        lastSent = sig;
        if (!state.id) {
          state.id = r.id;
          history.replaceState(null, '', r.url);
          showDeleteDraft(r.id);
          $('[data-dropzone]', root)?.classList.remove('disabled');
        }
        state.revision = r.revision;
        if (r.saved === false) {
          setIndicator('error', L.not_saved_unbalanced);
          showErrors(r.errors);
          dirty = true; lastSent = null;
        } else {
          setIndicator('', L.saved + ' ' + new Date().toLocaleTimeString(BK.locale === 'en' ? 'en-GB' : 'sv-SE'));
          showErrors(r.warnings || []);
        }
        return r;
      } catch (e) {
        dirty = true; lastSent = null;
        if (e.code === 'error.revision_conflict') setIndicator('error', L.conflict);
        else if (!e.status) { setIndicator('error', L.offline); timer = setTimeout(save, 4000); }
        else { setIndicator('error', e.message || L.save_failed); }
        throw e;
      } finally {
        inFlight = null;
        if (queued) { queued = false; setTimeout(save, 50); }
      }
    })();
    return inFlight.catch(() => null);
  }

  function changed() {
    if (ro) return;
    dirty = true;
    setIndicator('dirty', L.saving.replace('…', '') + '…');
    clearTimeout(timer);
    timer = setTimeout(save, 700);
  }

  // Autocomplete for account inputs
  let ac = null, acInput = null, acIndex = 0, acItems = [];
  function closeAc() { ac?.remove(); ac = null; acInput = null; }
  function openAc(input) {
    const q = input.value.trim().toLowerCase();
    acItems = accounts.filter((a) => !q || String(a.n).startsWith(q) || a.name.toLowerCase().includes(q)).slice(0, 40);
    if (!ac) { ac = document.createElement('div'); ac.className = 'ac'; document.body.appendChild(ac); }
    acInput = input; acIndex = 0;
    const r = input.getBoundingClientRect();
    ac.style.left = (r.left + window.scrollX) + 'px';
    ac.style.top = (r.bottom + window.scrollY + 4) + 'px';
    renderAc();
  }
  function renderAc() {
    if (!ac) return;
    ac.innerHTML = acItems.length ? '' : `<div class="ac-empty">${L.no_match}</div>`;
    acItems.forEach((a, i) => {
      const d = document.createElement('div');
      d.className = 'ac-item' + (i === acIndex ? ' on' : '');
      d.innerHTML = `<span class="n">${a.n}</span><span></span>${a.vat ? `<span class="badge badge-blue small vat">R${a.vat}</span>` : ''}`;
      d.children[1].textContent = a.name;
      d.addEventListener('mousedown', (e) => { e.preventDefault(); pickAc(i); });
      ac.appendChild(d);
    });
    ac.children[acIndex]?.scrollIntoView({ block: 'nearest' });
  }
  function pickAc(i) {
    const a = acItems[i];
    if (!a || !acInput) return;
    acInput.value = a.n;
    const tr = acInput.closest('tr');
    showName(tr);
    closeAc();
    const next = $('[data-k=description]', tr);
    next.focus();
    ensureTrailingRow(); totals(); changed();
  }

  // ---------- Automatic VAT rows ----------
  // A row on an account with a VAT rate gets a linked VAT row (2611/2621/2631 for sales, 2641 for purchases).
  // The linked row follows the net amount until the user edits it by hand.
  let rowSeq = 0;
  const rowId = (tr) => tr.dataset.rid || (tr.dataset.rid = 'r' + (++rowSeq));
  const vatAccount = (n, rate) => (n >= 3000 && n < 4000 ? ({ 25: 2611, 12: 2621, 6: 2631 }[rate] || 2611) : 2641);
  function rowVat(tr) {
    if (!state.vat_registered || ro) return null;
    const a = accMap.get($('[data-k=account]', tr).value.trim());
    return a && a.r ? { n: a.n, r: a.r } : null;
  }
  const linkedRow = (tr) => $$('tr.row', tbody).find((x) => x.dataset.vatFor === rowId(tr));
  function syncVat(tr) {
    const v = rowVat(tr);
    let link = linkedRow(tr);
    const d = $('[data-k=debit]', tr).value.trim(), c = $('[data-k=credit]', tr).value.trim();
    const net = Money.parse(d || c);
    if (!v || !net || isNaN(net)) {
      if (link && link.dataset.manual !== '1') link.remove();
      return;
    }
    if (!link) {
      // Adopt an existing VAT row right below (e.g. loaded or filled in by AI) instead of adding a second one.
      const next = tr.nextElementSibling;
      if (next && !next.dataset.vatFor && $('[data-k=account]', next).value.trim() === String(vatAccount(v.n, v.r))) { link = next; link.dataset.vatFor = rowId(tr); link.classList.add('vat-row'); }
    }
    if (link && link.dataset.manual === '1') return;
    const vat = Math.round(net * v.r / 100);
    if (!link) {
      link = document.createElement('tr');
      link.className = 'row vat-row'; link.innerHTML = rowHtml();
      link.dataset.vatFor = rowId(tr);
      tr.after(link);
    }
    $('[data-k=account]', link).value = String(vatAccount(v.n, v.r));
    $('[data-k=description]', link).value = L.vat_row + ' ' + v.r + ' %';
    $('[data-k=debit]', link).value = d ? Money.format(vat) : '';
    $('[data-k=credit]', link).value = c ? Money.format(vat) : '';
    showName(link);
  }
  // Account chosen on a row without amount while the voucher is unbalanced: split the difference into net + VAT.
  function splitGross(tr) {
    const v = rowVat(tr);
    if (!v) return;
    const dIn = $('[data-k=debit]', tr), cIn = $('[data-k=credit]', tr);
    if (dIn.value.trim() || cIn.value.trim()) return;
    const others = $$('tr.row', tbody).filter((x) => x !== tr);
    let d = 0, c = 0;
    others.forEach((x) => { d += Money.parse($('[data-k=debit]', x).value) || 0; c += Money.parse($('[data-k=credit]', x).value) || 0; });
    const diff = d - c;
    if (!diff) return;
    const gross = Math.abs(diff);
    const net = Math.round(gross * 100 / (100 + v.r));
    (diff > 0 ? cIn : dIn).value = Money.format(net);
    syncVat(tr);
    const link = linkedRow(tr);
    if (link) $(diff > 0 ? '[data-k=credit]' : '[data-k=debit]', link).value = Money.format(gross - net); // exact remainder, no öre rounding gap
    ensureTrailingRow(); totals(); changed();
  }
  tbody.addEventListener('change', (e) => {
    const i = e.target, tr = i.closest('tr.row');
    if (!tr || ro) return;
    if (tr.dataset.vatFor) { if (i.dataset.k !== 'description') tr.dataset.manual = '1'; return; }
    if (i.dataset.k === 'account') {
      if ($('[data-k=debit]', tr).value.trim() || $('[data-k=credit]', tr).value.trim()) syncVat(tr); else splitGross(tr);
    }
    if (i.dataset.k === 'debit' || i.dataset.k === 'credit') syncVat(tr);
    ensureTrailingRow(); totals(); changed();
  });

  // Events
  tbody.addEventListener('input', (e) => {
    const i = e.target, tr = i.closest('tr');
    if (i.dataset.k === 'account') { showName(tr); openAc(i); }
    if (i.dataset.k === 'debit' && i.value.trim()) $('[data-k=credit]', tr).value = '';
    if (i.dataset.k === 'credit' && i.value.trim()) $('[data-k=debit]', tr).value = '';
    ensureTrailingRow(); totals(); changed();
  });
  tbody.addEventListener('focusin', (e) => { if (e.target.dataset.k === 'account' && !ro) openAc(e.target); });
  tbody.addEventListener('focusout', (e) => {
    const i = e.target;
    if (i.dataset.k === 'account') setTimeout(() => { if (acInput === i && document.activeElement !== i) closeAc(); }, 120);
    if (i.classList.contains('amt') && i.value.trim()) {
      const v = Money.parse(i.value);
      if (!isNaN(v)) i.value = Money.format(Math.abs(v));
    }
    if (dirty) save();
  });
  tbody.addEventListener('keydown', (e) => {
    const i = e.target;
    if (ac && acInput === i) {
      if (e.key === 'ArrowDown') { acIndex = Math.min(acIndex + 1, acItems.length - 1); renderAc(); e.preventDefault(); return; }
      if (e.key === 'ArrowUp') { acIndex = Math.max(acIndex - 1, 0); renderAc(); e.preventDefault(); return; }
      if ((e.key === 'Enter' || e.key === 'Tab') && acItems.length && i.value.trim() !== String(acItems[acIndex]?.n)) {
        if (e.key === 'Enter' || !accMap.has(i.value.trim())) { e.preventDefault(); pickAc(acIndex); return; }
      }
      if (e.key === 'Escape') { closeAc(); return; }
    }
    if (e.key === 'Enter' && i.tagName === 'INPUT') {
      e.preventDefault();
      const inputs = $$('input', tbody);
      const idx = inputs.indexOf(i);
      inputs[idx + 1]?.focus();
    }
  });
  tbody.addEventListener('click', (e) => {
    const x = e.target.closest('.row-x');
    if (!x) return;
    x.closest('tr').remove();
    ensureTrailingRow(); totals(); changed();
  });
  $$('[data-f]', root).forEach((el) => el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', changed));
  $$('[data-f]', root).forEach((el) => el.addEventListener('blur', () => { if (dirty) save(); }));
  $$('[data-f=participants], [data-f=purpose]', root).forEach((el) => el.addEventListener('input', updateRep));

  $('[data-balance]', root)?.addEventListener('click', () => {
    const { d, c } = totals();
    const diff = d - c;
    if (!diff) return;
    const trs = $$('tr.row', tbody);
    const noAmt = (tr) => !$('[data-k=debit]', tr).value && !$('[data-k=credit]', tr).value;
    const target = trs.slice().reverse().find((tr) => noAmt(tr) && $('[data-k=account]', tr).value.trim())
      || trs.slice().reverse().find(noAmt) || addRow();
    $(diff > 0 ? '[data-k=credit]' : '[data-k=debit]', target).value = Money.format(Math.abs(diff));
    ensureTrailingRow(); totals(); changed();
    $('[data-k=account]', target).focus();
  });

  $$('[data-post]', root).forEach((b) => b.addEventListener('click', async (e) => {
    updateRep();
    if (hasRep() && (!$('[data-f=participants]', root).value.trim() || !$('[data-f=purpose]', root).value.trim())) {
      repBox.hidden = false;
      if (!confirm(L.rep_missing)) { $(!$('[data-f=participants]', root).value.trim() ? '[data-f=participants]' : '[data-f=purpose]', root).focus(); return; }
    } else if (!confirm(sinvOn && state.cash_method ? L.sinv_post_cash_confirm : L.post_confirm)) return;
    const btn = e.currentTarget;
    btn.disabled = true;
    try {
      await save();
      if (inFlight) await inFlight;
      if (!state.id) throw new Error(L.save_failed);
      const r = await api('/api/vouchers/' + state.id + '/post', payload());
      location.href = r.url;
    } catch (err) {
      setIndicator('error', err.message || L.save_failed);
      showErrors([err.message]);
      btn.disabled = false;
    }
  }));

  // Browse previous/next: save first, then go. Arrow keys work when no field has focus.
  async function goNav(a) {
    if (!a) return;
    if (dirty || inFlight) { await save(); if (inFlight) await inFlight; }
    location.href = a.href;
  }
  $$('[data-v-nav]', root).forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); goNav(a); }));
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    const t = document.activeElement;
    if (t && (t.matches('input, textarea, select, [contenteditable]') || t.closest('dialog[open]'))) return;
    goNav($(`[data-v-nav=${e.key === 'ArrowLeft' ? 'prev' : 'next'}]`, root));
  });

  $$('[data-new-voucher]', root).forEach((a) => a.addEventListener('click', async (e) => {
    if (dirty || inFlight) { e.preventDefault(); await save(); if (inFlight) await inFlight; location.href = a.href; }
  }));

  // Keyboard: Ctrl/Cmd+S saves now, Ctrl/Cmd+Enter posts
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); save(); }
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); $$('[data-post]', root).find((b) => b.offsetParent !== null)?.click(); }
  });

  // Save when leaving the page
  function flushOnLeave() {
    if (ro || !dirty || !state.id) return;
    const blob = new Blob([JSON.stringify(payload())], { type: 'application/json' });
    navigator.sendBeacon?.(BK.base + '/api/vouchers/' + state.id, blob);
  }
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') { if (dirty) flushOnLeave(); } });
  window.addEventListener('beforeunload', (e) => {
    if (dirty && !state.id && hasContent(payload())) { save(); e.preventDefault(); e.returnValue = ''; }
    else flushOnLeave();
  });

  // Attachments
  const dz = $('[data-dropzone]', root), fileInput = $('[data-file]', root), list = $('[data-attachments]', root);
  function attItem(a) {
    const li = document.createElement('li');
    const isImg = (a.mime || '').startsWith('image/') && a.mime !== 'image/heic';
    li.innerHTML = `${isImg ? `<img class="att-thumb" alt="">` : `<span class="att-thumb">${(a.name.split('.').pop() || 'FIL').toUpperCase().slice(0, 4)}</span>`}
      <div class="att-meta"><a target="_blank" rel="noopener"></a><small>${a.size ? (a.size / 1024).toFixed(0) + ' kB' : ''}</small></div>
      ${!ro && state.status === 'draft' && a.id ? '<button type="button" class="row-x" title="×">×</button>' : ''}`;
    if (isImg) $('img', li).src = a.url;
    if (state.ai && !ro && a.id && a.mime !== 'image/heic') {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'ai-btn'; b.textContent = '✨ ' + L.ai_read;
      b.addEventListener('click', () => aiSuggest(a.id, true));
      $('.att-meta', li).appendChild(b);
    }
    const link = $('a', li); link.textContent = a.name; if (a.url) link.href = a.url;
    $('.row-x', li)?.addEventListener('click', async () => {
      if (!confirm(L.remove_attachment)) return;
      try { await api('/api/attachments/' + a.id + '/delete', { _csrf: BK.csrf }); li.remove(); } catch (e) { alert(e.message); }
    });
    return li;
  }
  state.attachments.forEach((a) => list.appendChild(attItem(a)));
  async function upload(files) {
    if (ro) return;
    if (!state.id) { await save(); if (inFlight) await inFlight; }
    if (!state.id) {
      // Create an empty draft so the receipt can be attached first.
      const p = payload();
      const r = await api('/api/vouchers', p);
      state.id = r.id; state.revision = r.revision; history.replaceState(null, '', r.url); showDeleteDraft(r.id);
    }
    for (const f of files) {
      const temp = attItem({ name: f.name, size: f.size });
      temp.classList.add('uploading'); list.appendChild(temp);
      const fd = new FormData(); fd.append('file', f); fd.append('_csrf', BK.csrf);
      try {
        const res = await fetch(BK.base + '/api/vouchers/' + state.id + '/attachments', { method: 'POST', body: fd, headers: { Accept: 'application/json', 'X-CSRF-Token': BK.csrf }, credentials: 'same-origin' });
        const j = await res.json();
        if (!res.ok) throw new Error(j.error || L.upload_failed);
        const item = attItem(j);
        temp.replaceWith(item);
        if (docBox) docBox.hidden = false;
        // Same file already attached to another voucher: ask before going on.
        if (j.duplicates && j.duplicates.length) {
          const goOn = await askDuplicate(j.duplicates, L.dup_file);
          if (!goOn) {
            try { await api('/api/attachments/' + j.id + '/delete', { _csrf: BK.csrf }); item.remove(); } catch (_) { /* ignore */ }
            showAiNote('error', esc(L.dup_removed));
            continue;
          }
        }
        // Read the first receipt automatically when the voucher has no amounts yet.
        if (state.ai && !rows().some((r) => r.debit || r.credit) && j.mime !== 'image/heic') aiSuggest(j.id, false);
      } catch (e) { temp.remove(); alert(L.upload_failed + ': ' + e.message); }
    }
  }
  // ---------- AI receipt reading ----------
  const aiNote = $('[data-ai-note]', root);
  let aiBusy = false;
  function showAiNote(cls, html) {
    if (!aiNote) return;
    aiNote.hidden = false; aiNote.className = 'ai-note ' + cls; aiNote.innerHTML = html;
  }
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function applySuggestion(s, title) {
    if (s.date) $('[data-f=date]', root).value = s.date;
    if (s.description) $('[data-f=description]', root).value = s.description;
    if (s.participants) $('[data-f=participants]', root).value = s.participants;
    if (s.purpose) $('[data-f=purpose]', root).value = s.purpose;
    if (s.rows && s.rows.length) {
      tbody.innerHTML = '';
      s.rows.forEach((r) => addRow(r));
      ensureTrailingRow();
      totals();
    }
    // What kind of document the AI saw: an unpaid supplier invoice goes to 2440 / series D and into the list.
    if (s.invoice) aiInvoice = Object.assign({}, s.invoice, { supplier: s.invoice.supplier || s.supplier || '' });
    if (s.document_type === 'supplier_invoice') { setDoc('supplier_invoice'); fillSinv(s.invoice); prefillSinv(); }
    else if (s.document_type === 'receipt' && sinvOn) setDoc('receipt');
    else if (s.document_type && docBox) docBox.hidden = false;
    let html = '<strong>✨ ' + esc(title) + '</strong><div>' + esc(L.ai_check) + '</div>';
    if (s.document_type === 'supplier_invoice') html += '<div class="doc-kind">📥 ' + esc(L.sinv_doc_supplier_ai) + '</div>';
    else if (s.document_type === 'receipt') html += '<div class="doc-kind">🧾 ' + esc(L.sinv_doc_receipt_ai) + '</div>';
    if (s.unknown_accounts && s.unknown_accounts.length) html += '<div class="warn">' + esc(L.ai_unknown_accounts) + ' ' + esc(s.unknown_accounts.join(', ')) + '</div>';
    if (s.notes) html += '<div class="notes">' + esc(s.notes) + '</div>';
    if (s.duplicates && s.duplicates.length) html += '<div class="dup-inline"><strong>⚠ ' + esc(L.dup_amount) + '</strong>' + dupList(s.duplicates) + '</div>';
    showAiNote('done', html);
    dirty = true; save();
  }
  // Duplicate warning with Continue / Cancel. Resolves true to continue.
  function dupList(d) {
    return '<ul class="dup-list">' + d.map((x) => '<li><a href="' + esc(BK.base + '/vouchers/' + x.id) + '" target="_blank" rel="noopener">' + esc(x.label) + '</a> · ' + esc(x.date) + ' · ' + esc(x.description || '') + '</li>').join('') + '</ul>';
  }
  function askDuplicate(d, text) {
    return new Promise((resolve) => {
      showAiNote('dup', '<strong>⚠ ' + esc(text) + '</strong>' + dupList(d)
        + '<div class="dup-actions"><button type="button" class="btn btn-sm btn-ghost" data-dup="no">' + esc(L.dup_cancel) + '</button>'
        + '<button type="button" class="btn btn-sm btn-primary" data-dup="yes">' + esc(L.dup_continue) + '</button></div>');
      aiNote.querySelectorAll('[data-dup]').forEach((b) => b.addEventListener('click', () => {
        aiNote.hidden = true;
        resolve(b.dataset.dup === 'yes');
      }));
    });
  }
  // Lets the AI assistant panel fill a proposal into this editor ("Ja, fyll i").
  window.BKEditor = {
    canFill: !ro && state.status === 'draft',
    fill(p) {
      if (rows().some((r) => r.debit || r.credit) && !confirm(L.ai_replace)) return false;
      applySuggestion(p, L.ai_filled);
      root.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return true;
    },
  };
  const askForm = $('[data-ai-ask]', root);
  askForm?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const input = askForm.instruction, text = input.value.trim();
    if (!text || aiBusy || ro) return;
    aiBusy = true; askForm.classList.add('busy'); input.disabled = true;
    showAiNote('busy', '<span class="spinner"></span> ' + esc(L.ai_thinking));
    try {
      if (inFlight) await inFlight;
      const p = payload();
      const s = await api('/api/ai/instruct', { _csrf: BK.csrf, voucher_id: state.id || 0, date: p.date, description: p.description, participants: p.participants, purpose: p.purpose, rows: p.rows, supplier_invoice: sinvOn, instruction: text });
      applySuggestion(s, L.ai_revised);
      input.value = '';
    } catch (err) {
      showAiNote('error', esc(L.ai_failed) + ' ' + esc(err.message));
    } finally {
      aiBusy = false; askForm.classList.remove('busy'); input.disabled = false; input.focus();
    }
  });
  async function aiSuggest(attId, manual) {
    if (aiBusy || ro) return;
    if (manual && rows().some((r) => r.debit || r.credit) && !confirm(L.ai_replace)) return;
    aiBusy = true;
    showAiNote('busy', '<span class="spinner"></span> ' + esc(L.ai_reading));
    try {
      const s = await api('/api/attachments/' + attId + '/suggest', { _csrf: BK.csrf });
      applySuggestion(s, L.ai_filled);
    } catch (e) {
      showAiNote('error', esc(L.ai_failed) + ' ' + esc(e.message));
    } finally {
      aiBusy = false;
    }
  }

  if (dz && !ro) {
    dz.addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', () => { upload(Array.from(fileInput.files)); fileInput.value = ''; });
    dz.addEventListener('dragover', (e) => { e.preventDefault(); dz.classList.add('over'); });
    dz.addEventListener('dragleave', () => dz.classList.remove('over'));
    dz.addEventListener('drop', (e) => { e.preventDefault(); dz.classList.remove('over'); upload(Array.from(e.dataTransfer.files)); });
  } else if (dz) { dz.classList.add('disabled'); }

  // ---------- Camera ----------
  // iOS Safari cannot switch the torch from a web page, so there we open the
  // phone's own camera (capture=environment), where the user picks the flash.
  // Elsewhere we show an in-app camera with a flash (torch) toggle, on by default.
  const camBtn = $('[data-camera]', root), camNative = $('[data-camera-native]', root), camDlg = document.getElementById('camera-dialog');
  if (camBtn && camNative && !ro) {
    const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const video = $('[data-cam-video]', camDlg), msg = $('[data-cam-msg]', camDlg);
    const torchBtn = $('[data-cam-torch]', camDlg), torchLbl = $('[data-cam-torch-label]', camDlg);
    let stream = null, track = null, torchOn = false;
    const stop = () => { stream?.getTracks().forEach((t) => t.stop()); stream = null; track = null; video.srcObject = null; };
    const setTorch = async (on) => {
      try { await track.applyConstraints({ advanced: [{ torch: on }] }); torchOn = on; } catch (_) { torchOn = false; }
      torchLbl.textContent = torchOn ? L.cam_flash_on : L.cam_flash_off;
      torchBtn.classList.toggle('on', torchOn);
    };
    const openNative = () => { if (camDlg.open) camDlg.close(); camNative.click(); };
    camNative.addEventListener('change', () => { upload(Array.from(camNative.files)); camNative.value = ''; });
    camBtn.addEventListener('click', async () => {
      if (isIOS || !navigator.mediaDevices?.getUserMedia || !camDlg?.showModal) { camNative.click(); return; }
      msg.hidden = true; torchBtn.hidden = true; $('[data-cam-noflash]', camDlg).hidden = true; $('[data-cam-spacer]', camDlg).hidden = false;
      camDlg.showModal();
      try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1440 } } });
        video.srcObject = stream; track = stream.getVideoTracks()[0];
        await video.play().catch(() => {});
        const caps = track.getCapabilities ? track.getCapabilities() : {};
        if (caps.torch) { torchBtn.hidden = false; $('[data-cam-spacer]', camDlg).hidden = true; await setTorch(true); }
        else $('[data-cam-noflash]', camDlg).hidden = false;
      } catch (e) {
        msg.hidden = false; msg.textContent = L.cam_failed + ' ' + (e.message || '');
      }
    });
    torchBtn.addEventListener('click', () => track && setTorch(!torchOn));
    $('[data-cam-native]', camDlg).addEventListener('click', openNative);
    $('[data-cam-close]', camDlg).addEventListener('click', () => camDlg.close());
    camDlg.addEventListener('close', stop);
    $('[data-cam-shoot]', camDlg).addEventListener('click', () => {
      if (!track || !video.videoWidth) return;
      const c = document.createElement('canvas');
      c.width = video.videoWidth; c.height = video.videoHeight;
      c.getContext('2d').drawImage(video, 0, 0);
      c.toBlob((blob) => {
        camDlg.close();
        if (!blob) return;
        const ts = new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '');
        upload([new File([blob], 'kvitto-' + ts + '.jpg', { type: 'image/jpeg' })]);
      }, 'image/jpeg', 0.9);
    });
  }

  // Init
  (state.rows.length ? state.rows : []).forEach((r) => addRow(r));
  ensureTrailingRow();
  totals();
  lastSent = JSON.stringify([state.date, state.series, state.description, payload().rows, payload().sinv]);
  if (sinvOn && !state.id && !ro) setDoc('supplier_invoice');
  if (!state.id && !ro) $('[data-f=description]', root).focus();
})();

// ---------- Responsive shell: menu drawer + scrollable tables ----------
(function () {
  const body = document.body, toggle = document.querySelector('[data-nav-toggle]');
  const set = (open) => { body.classList.toggle('nav-open', open); toggle?.setAttribute('aria-expanded', open ? 'true' : 'false'); };
  toggle?.addEventListener('click', () => set(!body.classList.contains('nav-open')));
  document.querySelector('[data-nav-close]')?.addEventListener('click', () => set(false));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') set(false); });
  document.querySelectorAll('table.table').forEach((t) => {
    if (t.parentElement.classList.contains('table-scroll')) return;
    const w = document.createElement('div'); w.className = 'table-scroll';
    t.before(w); w.appendChild(t);
  });
})();

// Forms that start long work: disable the button so it is only sent once.
document.querySelectorAll('form[data-busy]').forEach((f) => f.addEventListener('submit', () => {
  const b = f.querySelector('button'); if (!b) return;
  setTimeout(() => { b.disabled = true; b.classList.add('busy'); b.insertAdjacentHTML('afterbegin', '<span class="spinner"></span> '); }, 0);
}));

// ---------- Onboarding: welcome screen + guided tour ----------
(function () {
  const dataEl = document.getElementById('tour-data');
  if (!dataEl) return;
  const T = JSON.parse(dataEl.textContent);
  const post = (body) => fetch(BK.base + '/api/onboarding', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
    body: JSON.stringify(Object.assign({ _csrf: BK.csrf }, body)),
  }).catch(() => {});
  const visible = (el) => { if (!el) return false; const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };

  // Help menu
  const helpBtn = document.querySelector('[data-help]'), helpMenu = document.querySelector('[data-help-menu]');
  helpBtn?.addEventListener('click', (e) => { e.stopPropagation(); helpMenu.hidden = !helpMenu.hidden; });
  document.addEventListener('click', (e) => { if (helpMenu && !helpMenu.hidden && !helpMenu.contains(e.target)) helpMenu.hidden = true; });

  // Welcome
  const dlg = document.getElementById('welcome-dialog');
  const hide = dlg?.querySelector('[data-welcome-hide]');
  let welcomeOpen = false;
  const openWelcome = () => { if (!dlg) return; helpMenu && (helpMenu.hidden = true); dlg.showModal(); welcomeOpen = true; };
  const closeWelcome = (thenTour) => {
    if (!dlg) return;
    post({ welcome_hidden: !!hide.checked });
    dlg.close(); welcomeOpen = false;
    if (thenTour) start(); else if (!T.done) setTimeout(start, 250);
  };
  dlg?.querySelector('[data-welcome-close]')?.addEventListener('click', () => closeWelcome(false));
  dlg?.querySelector('[data-welcome-tour]')?.addEventListener('click', () => closeWelcome(true));
  dlg?.addEventListener('cancel', (e) => { e.preventDefault(); closeWelcome(false); });
  document.querySelector('[data-welcome-open]')?.addEventListener('click', openWelcome);

  // Tour
  let idx = -1, steps = [], tip = null, ring = null;
  function end(markDone) {
    tip?.remove(); ring?.remove(); tip = ring = null; idx = -1;
    window.removeEventListener('resize', place); window.removeEventListener('scroll', place, true);
    if (markDone && T.page) { post({ tour_done: T.page }); T.done = true; }
  }
  function place() {
    if (idx < 0 || !tip) return;
    const el = steps[idx].el, r = el.getBoundingClientRect(), pad = 6;
    Object.assign(ring.style, { top: (r.top - pad) + 'px', left: (r.left - pad) + 'px', width: (r.width + pad * 2) + 'px', height: (r.height + pad * 2) + 'px' });
    const W = document.documentElement.clientWidth, H = window.innerHeight, tw = tip.offsetWidth, th = tip.offsetHeight, gap = 14;
    let below = r.bottom + gap + th < H || r.top - gap - th < 0;
    let top = below ? r.bottom + gap : r.top - gap - th;
    top = Math.max(8, Math.min(top, H - th - 8));
    let left = Math.max(10, Math.min(r.left + r.width / 2 - tw / 2, W - tw - 10));
    Object.assign(tip.style, { top: top + 'px', left: left + 'px' });
    tip.dataset.side = below ? 'below' : 'above';
    const arrow = tip.querySelector('.tour-arrow');
    arrow.style.left = Math.max(16, Math.min(r.left + r.width / 2 - left, tw - 16)) + 'px';
  }
  function show(i) {
    idx = i;
    const s = steps[i];
    s.el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    tip.querySelector('.tour-count').textContent = (i + 1) + ' / ' + steps.length;
    tip.querySelector('.tour-title').textContent = s.title;
    tip.querySelector('.tour-text').textContent = s.text;
    tip.querySelector('[data-tour-back]').hidden = i === 0;
    tip.querySelector('[data-tour-next]').textContent = i === steps.length - 1 ? T.labels.done : T.labels.next;
    place(); setTimeout(place, 350);
    tip.querySelector('[data-tour-next]').focus({ preventScroll: true });
  }
  function start() {
    end(false);
    if (helpMenu) helpMenu.hidden = true;
    if (document.body.classList.contains('nav-open')) document.body.classList.remove('nav-open');
    steps = (T.steps || []).map((s) => Object.assign({}, s, { el: Array.from(document.querySelectorAll(s.sel)).find(visible) })).filter((s) => s.el);
    if (!steps.length) return;
    ring = document.createElement('div'); ring.className = 'tour-ring';
    tip = document.createElement('div'); tip.className = 'tour-tip'; tip.setAttribute('role', 'dialog');
    tip.innerHTML = '<span class="tour-arrow"></span><div class="tour-count"></div><div class="tour-title"></div><div class="tour-text"></div>'
      + '<div class="tour-actions"><button type="button" class="link-btn tour-skip" data-tour-skip></button><span class="tour-spacer"></span>'
      + '<button type="button" class="btn btn-ghost btn-sm" data-tour-back></button><button type="button" class="btn btn-primary btn-sm" data-tour-next></button></div>';
    tip.querySelector('[data-tour-skip]').textContent = T.labels.skip;
    tip.querySelector('[data-tour-back]').textContent = T.labels.back;
    tip.querySelector('[data-tour-skip]').addEventListener('click', () => end(true));
    tip.querySelector('[data-tour-back]').addEventListener('click', () => show(idx - 1));
    tip.querySelector('[data-tour-next]').addEventListener('click', () => (idx < steps.length - 1 ? show(idx + 1) : end(true)));
    document.body.append(ring, tip);
    window.addEventListener('resize', place); window.addEventListener('scroll', place, true);
    show(0);
  }
  document.addEventListener('keydown', (e) => { if (idx >= 0 && e.key === 'Escape') end(true); });
  document.querySelector('[data-tour-start]')?.addEventListener('click', start);

  if (dlg && dlg.hasAttribute('data-auto')) openWelcome();
  else if (!T.done && T.steps && T.steps.length) setTimeout(start, 500);
})();

/* ---------- AI assistant panel ---------- */
(function () {
  'use strict';
  const panel = document.getElementById('ai-panel');
  const fab = document.querySelector('[data-ai-open]');
  if (!panel || !fab) return;
  const BK = window.BK || {};
  const L = JSON.parse(panel.dataset.labels || '{}');
  const log = panel.querySelector('[data-ai-log]');
  const form = panel.querySelector('[data-ai-form]');
  const input = form.querySelector('textarea');
  const send = form.querySelector('button');
  const KEY = 'bk-ai-' + panel.dataset.tenant;
  let history = [];
  try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch (_) { history = []; }
  let convId = parseInt(sessionStorage.getItem(KEY + '-conv') || '0', 10) || null;
  let listing = false;
  const api = (path, body) => fetch(BK.base + '/api/assistant' + path, body === undefined
    ? { credentials: 'same-origin', headers: { Accept: 'application/json' } }
    : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf }, body: JSON.stringify(body) });
  // Remember on the server that a proposal card was used, so it shows as done when the conversation is reopened.
  function markApplied(p, ctx) {
    p.applied = true; save();
    if (convId && ctx && ctx.idx != null) api('/conversations/' + convId + '/applied', { message: ctx.idx, proposal: ctx.i }).catch(() => {});
  }
  let busy = false;

  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function inline(s) {
    return s
      .replace(/`([^`]+)`/g, '<code>$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>')
      .replace(/\[([^\]]+)\]\((\/[^)\s]*)\)/g, (m, t, href) => '<a href="' + BK.base + href + '">' + t + '</a>');
  }
  // Small, safe markdown: everything is escaped first; only internal links are kept.
  function md(src) {
    const lines = esc(src).split('\n');
    let html = '';
    let list = null;
    let i = 0;
    const closeList = () => { if (list) { html += '</' + list + '>'; list = null; } };
    while (i < lines.length) {
      const line = lines[i];
      if (/^\s*\|.*\|\s*$/.test(line) && i + 1 < lines.length && /^\s*\|[\s:|-]+\|\s*$/.test(lines[i + 1])) {
        closeList();
        const cells = (l) => l.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim());
        const head = cells(line);
        html += '<div class="ai-table"><table><thead><tr>' + head.map((c) => '<th>' + inline(c) + '</th>').join('') + '</tr></thead><tbody>';
        i += 2;
        while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) {
          html += '<tr>' + cells(lines[i]).map((c) => '<td' + (/^[−\-+]?[\d\s ]+([,.]\d+)?( kr)?$/.test(c) ? ' class="num"' : '') + '>' + inline(c) + '</td>').join('') + '</tr>';
          i++;
        }
        html += '</tbody></table></div>';
        continue;
      }
      let m;
      if ((m = line.match(/^\s*[-*•]\s+(.*)$/))) {
        if (list !== 'ul') { closeList(); html += '<ul>'; list = 'ul'; }
        html += '<li>' + inline(m[1]) + '</li>';
      } else if ((m = line.match(/^\s*\d+[.)]\s+(.*)$/))) {
        if (list !== 'ol') { closeList(); html += '<ol>'; list = 'ol'; }
        html += '<li>' + inline(m[1]) + '</li>';
      } else if ((m = line.match(/^#{1,6}\s+(.*)$/))) {
        closeList(); html += '<h4>' + inline(m[1]) + '</h4>';
      } else if (line.trim() === '') {
        closeList();
      } else {
        closeList(); html += '<p>' + inline(line) + '</p>';
      }
      i++;
    }
    closeList();
    return html;
  }

  function bubble(role, text, drafts, idx) {
    const b = document.createElement('div');
    b.className = 'ai-msg ai-' + role;
    if (role === 'user') b.textContent = text;
    else b.innerHTML = md(text);
    (drafts || []).forEach((p, i) => b.appendChild(proposalCard(p, { idx, i })));
    log.appendChild(b);
    log.scrollTop = log.scrollHeight;
    return b;
  }

  function openingCard(p, ctx) {
    const c = document.createElement('div');
    c.className = 'ai-proposal';
    let html = '<div class="ai-prop-head"><span class="ai-draft-badge">' + esc(L.opening_proposal) + '</span><span>' + esc(p.year) + '</span></div>'
      + (p.explanation ? '<p class="ai-prop-why">' + esc(p.explanation) + '</p>' : '')
      + '<table class="ai-prop-rows"><thead><tr><th class="acc"></th><th></th><th class="num">' + esc(L.ib_current) + '</th><th class="num">' + esc(L.ib_new) + '</th></tr></thead><tbody>';
    (p.changes || []).forEach((r) => {
      html += '<tr><td class="acc">' + esc(r.account) + '</td><td>' + esc(r.name || '') + '</td><td class="num">' + esc(r.current_fmt || r.current) + '</td><td class="num"><strong>' + esc(r.new_fmt || r.new) + '</strong></td></tr>';
    });
    html += '</tbody></table><div class="ai-prop-actions"><button type="button" class="btn btn-primary btn-sm" data-fill>✓ ' + esc(L.apply_opening) + '</button><span class="ai-prop-hint">' + esc(L.opening_hint) + '</span></div>';
    c.innerHTML = html;
    const btn = c.querySelector('[data-fill]');
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      try {
        const res = await fetch(BK.base + '/api/assistant/apply-opening', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
          body: JSON.stringify({ year_id: p.year_id, changes: p.changes }),
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(json.error || res.statusText);
        btn.textContent = '✓ ' + L.opening_applied;
        markApplied(p, ctx);
        setTimeout(() => { location.href = json.url; }, 150);
      } catch (e) {
        btn.disabled = false;
        const err = document.createElement('div'); err.className = 'ai-prop-err'; err.textContent = (L.error || 'Error') + ': ' + e.message;
        c.appendChild(err);
      }
    });
    if (p.applied) { btn.textContent = '✓ ' + L.opening_applied; btn.disabled = true; }
    return c;
  }

  function proposalCard(p, ctx) {
    if (p.kind === 'opening') return openingCard(p, ctx);
    const c = document.createElement('div');
    c.className = 'ai-proposal';
    let html = '<div class="ai-prop-head"><span class="ai-draft-badge">' + esc(L.proposal) + '</span><span>' + esc(p.date) + '</span></div>'
      + '<strong>' + esc(p.description) + '</strong><table class="ai-prop-rows"><tbody>';
    (p.rows || []).forEach((r) => {
      html += '<tr><td class="acc">' + esc(r.account) + '</td><td>' + esc(r.name || r.description || '') + '</td><td class="num">' + esc(r.debit || '') + '</td><td class="num">' + esc(r.credit || '') + '</td></tr>';
    });
    html += '</tbody></table>';
    if (p.representation || p.participants || p.purpose) {
      html += '<div class="ai-prop-rep"><div><b>' + esc(L.participants) + ':</b> ' + (p.participants ? esc(p.participants) : '<em>' + esc(L.missing) + '</em>') + '</div>'
        + '<div><b>' + esc(L.purpose) + ':</b> ' + (p.purpose ? esc(p.purpose) : '<em>' + esc(L.missing) + '</em>') + '</div></div>';
    }
    html += '<div class="ai-prop-actions"><button type="button" class="btn btn-primary btn-sm" data-fill>✓ ' + esc(L.fill) + '</button><span class="ai-prop-hint">' + esc(L.fill_hint) + '</span></div>';
    c.innerHTML = html;
    const btn = c.querySelector('[data-fill]');
    btn.addEventListener('click', async () => {
      const ed = window.BKEditor;
      if (ed && ed.canFill) {
        if (ed.fill(p)) {
          btn.textContent = '✓ ' + L.filled; btn.disabled = true; markApplied(p, ctx);
          if (window.matchMedia('(max-width: 640px)').matches) close();
        }
        return;
      }
      btn.disabled = true;
      try {
        const res = await fetch(BK.base + '/api/assistant/apply', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
          body: JSON.stringify({ proposal: p }),
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(json.error || res.statusText);
        if (window.matchMedia('(max-width: 640px)').matches) close();
        markApplied(p, ctx);
        setTimeout(() => { location.href = json.url; }, 150);
      } catch (e) {
        btn.disabled = false;
        const err = document.createElement('div'); err.className = 'ai-prop-err'; err.textContent = (L.error || 'Error') + ': ' + e.message;
        c.appendChild(err);
      }
    });
    if (p.applied) { btn.textContent = '✓ ' + L.filled; btn.disabled = true; }
    return c;
  }

  function render() {
    listing = false; panel.classList.remove('ai-listing');
    log.innerHTML = '';
    bubble('assistant', L.hello);
    if (!history.length) {
      const s = document.createElement('div');
      s.className = 'ai-suggest';
      (L.suggest || []).forEach((q) => {
        const b = document.createElement('button');
        b.type = 'button'; b.textContent = q;
        b.addEventListener('click', () => ask(q));
        s.appendChild(b);
      });
      log.appendChild(s);
    }
    history.forEach((h) => bubble(h.role, h.text, h.drafts, h.idx));
  }

  function save() {
    try {
      sessionStorage.setItem(KEY, JSON.stringify(history.slice(-60)));
      if (convId) sessionStorage.setItem(KEY + '-conv', String(convId)); else sessionStorage.removeItem(KEY + '-conv');
    } catch (_) { /* full */ }
  }

  // Saved conversations: list, open, delete.
  const fmtDate = (s) => { const d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? s : d.toLocaleString(BK.locale === 'en' ? 'en-GB' : 'sv-SE', { dateStyle: 'medium', timeStyle: 'short' }); };
  async function showList() {
    if (busy) return;
    listing = true; panel.classList.add('ai-listing');
    log.innerHTML = '<div class="ai-hist-head"><strong>' + esc(L.history) + '</strong><button type="button" class="btn btn-ghost btn-sm" data-hist-back>← ' + esc(L.back) + '</button></div><div class="ai-hist-list"><div class="ai-msg ai-assistant ai-wait"><span class="ai-dots"><i></i><i></i><i></i></span></div></div>';
    log.querySelector('[data-hist-back]').addEventListener('click', render);
    const box = log.querySelector('.ai-hist-list');
    try {
      const res = await api('/conversations');
      const json = await res.json();
      if (!res.ok) throw new Error(json.error || res.statusText);
      if (!listing) return;
      box.innerHTML = '';
      if (!json.conversations.length) { box.innerHTML = '<p class="muted ai-hist-empty">' + esc(L.history_empty) + '</p>'; return; }
      json.conversations.forEach((c) => {
        const row = document.createElement('div');
        row.className = 'ai-hist-item' + (c.id === convId ? ' is-current' : '');
        row.innerHTML = '<button type="button" class="ai-hist-open"><span class="ai-hist-title">' + esc(c.title || '…') + '</span><span class="ai-hist-meta">' + esc(fmtDate(c.updated_at)) + ' · ' + Math.ceil(c.messages / 2) + ' ' + esc(Math.ceil(c.messages / 2) === 1 ? L.question : L.questions) + '</span></button>'
          + '<button type="button" class="ai-hist-del" title="' + esc(L.delete) + '" aria-label="' + esc(L.delete) + '">🗑</button>';
        row.querySelector('.ai-hist-open').addEventListener('click', () => openConversation(c.id));
        row.querySelector('.ai-hist-del').addEventListener('click', async () => {
          if (!confirmDelete(row)) return;
          await api('/conversations/' + c.id + '/delete', {});
          if (c.id === convId) { convId = null; history = []; save(); }
          row.remove();
          if (!box.children.length) box.innerHTML = '<p class="muted ai-hist-empty">' + esc(L.history_empty) + '</p>';
        });
        box.appendChild(row);
      });
    } catch (e) {
      box.innerHTML = '<p class="ai-prop-err">' + esc((L.error || 'Error') + ': ' + e.message) + '</p>';
    }
  }
  // Two-step delete inside the row (no browser dialog).
  function confirmDelete(row) {
    if (row.classList.contains('confirm')) return true;
    row.classList.add('confirm');
    row.querySelector('.ai-hist-del').textContent = L.delete_confirm;
    setTimeout(() => { row.classList.remove('confirm'); const b = row.querySelector('.ai-hist-del'); if (b) b.textContent = '🗑'; }, 3500);
    return false;
  }
  async function openConversation(id) {
    try {
      const res = await api('/conversations/' + id);
      const json = await res.json();
      if (!res.ok) throw new Error(json.error || res.statusText);
      convId = json.id;
      history = json.messages.map((m, i) => (m.role === 'assistant' ? Object.assign({}, m, { idx: i }) : m));
      save(); render(); input.focus();
    } catch (e) {
      const b = bubble('assistant', (L.error || 'Error') + ': ' + e.message); b.classList.add('ai-error');
    }
  }

  async function ask(text) {
    text = text.trim();
    if (!text || busy) return;
    if (listing) render();
    busy = true; send.disabled = true;
    log.querySelector('.ai-suggest')?.remove();
    const prior = history.map((h) => ({ role: h.role, text: h.text + (h.drafts || []).map((p) => p.kind === 'opening'
      ? '\n[Proposed IB change for ' + p.year + (p.applied ? ' (APPLIED by the user)' : ' (card with apply button)') + ': ' + (p.changes || []).map((r) => r.account + ' ' + r.current + ' -> ' + r.new).join(', ') + ']'
      : '\n[Proposed verifikat (card with "Ja, fyll i"): ' + p.date + ' ' + p.description + '; '
      + (p.rows || []).map((r) => r.account + ' ' + (r.debit ? 'D ' + r.debit : 'K ' + r.credit)).join(', ') + (p.participants ? '; deltagare: ' + p.participants : '') + (p.purpose ? '; syfte: ' + p.purpose : '') + ']').join('') }));
    history.push({ role: 'user', text });
    bubble('user', text);
    input.value = ''; grow();
    const wait = document.createElement('div');
    wait.className = 'ai-msg ai-assistant ai-wait';
    wait.innerHTML = '<span class="ai-dots"><i></i><i></i><i></i></span> ' + esc(L.thinking);
    log.appendChild(wait); log.scrollTop = log.scrollHeight;
    const h1 = document.querySelector('.content h1');
    try {
      const res = await fetch(BK.base + '/api/assistant', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': BK.csrf },
        body: JSON.stringify({ message: text, conversation_id: convId, history: convId ? [] : prior, history_full: convId ? [] : history.slice(0, -1).map((h) => ({ role: h.role, text: h.text, drafts: h.drafts || [] })), page: { path: location.pathname.replace(BK.base, '') + location.search, title: document.title, heading: h1 ? h1.textContent.trim() : '' } }),
      });
      let json = {};
      try { json = await res.json(); } catch (_) { /* ignore */ }
      wait.remove();
      if (!res.ok) throw new Error(json.error || res.statusText);
      if (json.conversation_id) convId = json.conversation_id;
      history.push({ role: 'assistant', text: json.reply, drafts: json.proposals || [], idx: json.message_index });
      bubble('assistant', json.reply, json.proposals, json.message_index);
    } catch (e) {
      wait.remove();
      history.pop();
      const b = bubble('assistant', (L.error || 'Error') + ': ' + e.message);
      b.classList.add('ai-error');
      input.value = text; grow();
    } finally {
      busy = false; send.disabled = false; save();
      input.focus();
    }
  }

  function grow() { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 140) + 'px'; }
  function open() {
    panel.hidden = false; fab.setAttribute('aria-expanded', 'true'); document.body.classList.add('ai-open');
    if (!log.childElementCount) render();
    setTimeout(() => input.focus(), 50);
  }
  function close() { panel.hidden = true; fab.setAttribute('aria-expanded', 'false'); document.body.classList.remove('ai-open'); fab.focus(); }

  fab.addEventListener('click', () => (panel.hidden ? open() : close()));
  panel.querySelector('[data-ai-close]').addEventListener('click', close);
  panel.querySelector('[data-ai-new]').addEventListener('click', () => { history = []; convId = null; save(); render(); input.focus(); });
  panel.querySelector('[data-ai-history]').addEventListener('click', () => (listing ? render() : showList()));
  form.addEventListener('submit', (e) => { e.preventDefault(); ask(input.value); });
  input.addEventListener('input', grow);
  input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(input.value); } });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden && !document.querySelector('dialog[open]')) close(); });
  if (sessionStorage.getItem(KEY + '-open') === '1') open();
  window.addEventListener('pagehide', () => sessionStorage.setItem(KEY + '-open', panel.hidden ? '0' : '1'));
})();
