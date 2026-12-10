<?php
// Shared "Koppla" dialog. Open it with a button carrying:
//   data-link-voucher="<payment voucher id>"            → pick the invoice it pays
//   data-link-sinv="<supplier invoice id>" or data-link-inv="<customer invoice id>" → pick the payment that paid it
if (!App\Core\Tenant::canWrite()) { return; }
$L = ['invoices' => t('link.pick_invoice'), 'payments' => t('link.pick_payment'), 'none_invoices' => t('link.none_invoices'), 'none_payments' => t('link.none_payments'),
      'exact' => t('link.exact'), 'loading' => t('link.loading'), 'supplier' => t('link.type_supplier'), 'customer' => t('link.type_customer'),
      'via_suspense' => t('link.via_suspense'), 'via_supplier' => t('link.via_supplier'), 'via_customer' => t('link.via_customer'), 'due' => t('sinv.due_short', ['date' => ''])];
?>
<dialog id="link-dialog" class="dialog dialog-wide">
  <form method="post" action="<?= e(url('links')) ?>" class="stack" data-link-form>
    <?= csrf_field() ?>
    <input type="hidden" name="voucher_id"><input type="hidden" name="type"><input type="hidden" name="invoice_id">
    <h2 data-link-title></h2>
    <p class="muted small" data-link-sub></p>
    <input type="search" class="input-search" placeholder="<?= e(t('link.search')) ?>" data-link-search>
    <div class="link-list" data-link-list></div>
    <p class="muted small"><?= e(t('link.how')) ?></p>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('editor.cancel')) ?></button><button class="btn btn-primary" data-link-submit disabled>🔗 <?= e(t('link.btn_link')) ?></button></div>
  </form>
</dialog>
<script>
(function () {
  const L = <?= json_encode($L, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  const dlg = document.getElementById('link-dialog'), form = dlg.querySelector('[data-link-form]');
  const list = dlg.querySelector('[data-link-list]'), search = dlg.querySelector('[data-link-search]'), submit = dlg.querySelector('[data-link-submit]');
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let mode = '', items = [];
  function render() {
    const q = search.value.trim().toLowerCase();
    const shown = items.filter((c) => !q || JSON.stringify(c).toLowerCase().includes(q));
    if (!shown.length) { list.innerHTML = '<p class="muted">' + esc(mode === 'invoices' ? L.none_invoices : L.none_payments) + '</p>'; return; }
    list.innerHTML = shown.map((c, i) => {
      const val = mode === 'invoices' ? c.type + ':' + c.id : String(c.voucher_id);
      const main = mode === 'invoices'
        ? '<strong>' + esc(c.name || '—') + '</strong> <span class="muted">' + esc(c.number ? '#' + c.number : '') + '</span><small class="muted">' + esc(L[c.type]) + ' · ' + esc(c.date) + (c.due ? ' · ' + esc(L.due) + esc(c.due) : '') + (c.voucher ? ' · ' + esc(c.voucher) : '') + '</small>'
        : '<strong>' + esc(c.label) + '</strong> <span>' + esc(c.text) + '</span><small class="muted">' + esc(c.date) + ' · ' + esc(L['via_' + c.via]) + '</small>';
      return '<label class="link-item' + (c.exact ? ' exact' : '') + '"><input type="radio" name="pick" value="' + esc(val) + '"><span class="link-main">' + main + '</span><span class="link-amt mono">' + esc(c.amount_fmt) + (c.exact ? '<small class="link-exact">' + esc(L.exact) + '</small>' : '') + '</span></label>';
    }).join('');
  }
  list.addEventListener('change', (e) => {
    const v = e.target.value;
    if (mode === 'invoices') { const [t, id] = v.split(':'); form.type.value = t; form.invoice_id.value = id; }
    else form.voucher_id.value = v;
    submit.disabled = false;
  });
  search.addEventListener('input', render);
  dlg.querySelector('[data-close]').addEventListener('click', () => dlg.close());
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-link-voucher],[data-link-sinv],[data-link-inv]');
    if (!b) return;
    e.preventDefault(); e.stopPropagation();
    form.voucher_id.value = b.dataset.linkVoucher || ''; form.type.value = b.dataset.linkSinv ? 'supplier' : (b.dataset.linkInv ? 'customer' : '');
    form.invoice_id.value = b.dataset.linkSinv || b.dataset.linkInv || '';
    mode = b.dataset.linkVoucher ? 'invoices' : 'payments';
    dlg.querySelector('[data-link-title]').textContent = mode === 'invoices' ? L.invoices : L.payments;
    dlg.querySelector('[data-link-sub]').textContent = b.dataset.linkLabel || '';
    search.value = ''; submit.disabled = true; list.innerHTML = '<p class="muted">' + esc(L.loading) + '</p>';
    dlg.showModal();
    const qs = b.dataset.linkVoucher ? 'voucher_id=' + b.dataset.linkVoucher : (b.dataset.linkSinv ? 'supplier_invoice_id=' + b.dataset.linkSinv : 'invoice_id=' + b.dataset.linkInv);
    try {
      const res = await fetch(BK.base + '/api/links/candidates?' + qs, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      items = (await res.json()).items || [];
    } catch (_) { items = []; }
    render();
  });
})();
</script>
