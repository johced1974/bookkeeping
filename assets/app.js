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

  // ---------- Generic behaviours ----------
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
      <td class="col-text"><input data-k="description" autocomplete="off"></td>
      <td class="col-amt"><input class="amt" data-k="debit" inputmode="decimal" autocomplete="off"></td>
      <td class="col-amt"><input class="amt" data-k="credit" inputmode="decimal" autocomplete="off"></td>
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
    dlg.showModal();
    setTimeout(() => f.name.focus(), 30);
  }
  document.querySelector('[data-account-form]')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target, dlg = f.closest('dialog'), errBox = dlg.querySelector('[data-account-error]');
    try {
      const a = await api('/api/accounts', { number: f.number.value.trim(), name: f.name.value.trim(), vat_box: f.vat_box.value });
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
    return { d, c };
  }

  function payload() {
    return {
      _csrf: BK.csrf,
      revision: state.revision,
      date: $('[data-f=date]', root).value,
      series: $('[data-f=series]', root).value,
      description: $('[data-f=description]', root).value,
      rows: rows().filter((r) => r.account || r.description || r.debit || r.credit),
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
    const sig = JSON.stringify([p.date, p.series, p.description, p.rows]);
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

  $('[data-post]', root)?.addEventListener('click', async (e) => {
    if (!confirm(L.post_confirm)) return;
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
  });

  $('[data-new-voucher]', root)?.addEventListener('click', async (e) => {
    if (dirty || inFlight) { e.preventDefault(); await save(); if (inFlight) await inFlight; location.href = e.currentTarget.href; }
  });

  // Keyboard: Ctrl/Cmd+S saves now, Ctrl/Cmd+Enter posts
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); save(); }
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); $('[data-post]', root)?.click(); }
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
      state.id = r.id; state.revision = r.revision; history.replaceState(null, '', r.url);
    }
    for (const f of files) {
      const temp = attItem({ name: f.name, size: f.size });
      temp.classList.add('uploading'); list.appendChild(temp);
      const fd = new FormData(); fd.append('file', f); fd.append('_csrf', BK.csrf);
      try {
        const res = await fetch(BK.base + '/api/vouchers/' + state.id + '/attachments', { method: 'POST', body: fd, headers: { Accept: 'application/json', 'X-CSRF-Token': BK.csrf }, credentials: 'same-origin' });
        const j = await res.json();
        if (!res.ok) throw new Error(j.error || L.upload_failed);
        temp.replaceWith(attItem(j));
      } catch (e) { temp.remove(); alert(L.upload_failed + ': ' + e.message); }
    }
  }
  if (dz && !ro) {
    dz.addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', () => { upload(Array.from(fileInput.files)); fileInput.value = ''; });
    dz.addEventListener('dragover', (e) => { e.preventDefault(); dz.classList.add('over'); });
    dz.addEventListener('dragleave', () => dz.classList.remove('over'));
    dz.addEventListener('drop', (e) => { e.preventDefault(); dz.classList.remove('over'); upload(Array.from(e.dataTransfer.files)); });
  } else if (dz) { dz.classList.add('disabled'); }

  // Init
  (state.rows.length ? state.rows : []).forEach((r) => addRow(r));
  ensureTrailingRow();
  totals();
  lastSent = JSON.stringify([state.date, state.series, state.description, payload().rows]);
  if (!state.id && !ro) $('[data-f=description]', root).focus();
})();
