<?php
$title = t('stmt.title');
$w = App\Core\Tenant::canWrite();
$open = array_filter($lines, fn ($l) => $l['status'] === 'new');
$showAll = !empty($_GET['all']) || !$open;
$accName = [];
foreach ($accounts as $a) { $accName[(int) $a['number']] = $a['name_sv']; }
$fmtAcc = fn (?int $n) => $n ? $n . ' ' . ($accName[$n] ?? '') : '';
$diffBadge = function (array $c): string {
    $d = $c['file'] - $c['books'];
    return $d === 0 ? '<span class="badge badge-ok">✓ ' . e(t('stmt.bal_ok')) . '</span>' : '<span class="badge badge-warn">' . e(t('stmt.bal_diff')) . ' ' . e(money($d)) . '</span>';
};
?>
<link rel="stylesheet" href="<?= e(asset('statements.css')) ?>">
<div class="page-head">
  <div>
    <div class="crumbs"><a href="<?= e(url('statements')) ?>"><?= e(t('stmt.back')) ?></a> /</div>
    <h1><?= $import['kind'] === 'tax' ? '🏛' : '🏦' ?> <?= e($import['original_name'] ?: t('stmt.title')) ?></h1>
    <p class="muted">
      <span class="badge <?= $import['kind'] === 'tax' ? 'badge-warn' : 'badge-blue' ?>"><?= e(t($import['kind'] === 'tax' ? 'stmt.kind_tax' : 'stmt.kind_bank')) ?></span>
      <span class="mono"><?= (int) $import['account_number'] ?></span> <?= e($accName[(int) $import['account_number']] ?? '') ?>
      · <?= e($import['period_from'] . ' – ' . $import['period_to']) ?>
      · <?= e(t('stmt.summary', ['lines' => (int) $import['line_count'], 'dups' => (int) $import['duplicate_count']])) ?>
      <?php if ($import['account_ref']): ?>· <span class="mono"><?= e($import['account_ref']) ?></span><?php endif; ?>
    </p>
  </div>
  <div class="actions">
    <?php if ($import['storage_path']): ?><a class="btn btn-ghost" href="<?= e(url('statements/' . $import['id'] . '/file')) ?>">⬇ <?= e(t('stmt.download')) ?></a><?php endif; ?>
    <?php if ($w): ?>
    <form method="post" action="<?= e(url('statements/' . $import['id'] . '/delete')) ?>" onsubmit="return confirm(<?= e(json_encode(t('stmt.delete_confirm'))) ?>)">
      <?= csrf_field() ?><button class="btn btn-ghost btn-danger-text"><?= e(t('stmt.delete')) ?></button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($import['notes']): ?>
<div class="card kx-note"><strong><?= e(t('stmt.ai_notes')) ?>:</strong> <?= e($import['notes']) ?></div>
<?php endif; ?>

<section class="card kx-balance">
  <h2><?= e(t('stmt.balance')) ?></h2>
  <?php if (!$check['opening'] && !$check['closing']): ?>
    <p class="muted"><?= e(t('stmt.bal_none')) ?></p>
  <?php else: ?>
  <div class="kx-bal-grid">
    <?php foreach (['opening' => 'stmt.bal_opening', 'closing' => 'stmt.bal_closing'] as $k => $label): $c = $check[$k]; if (!$c) { continue; } ?>
    <div class="kx-bal">
      <div class="kx-bal-h"><?= e(t($label, ['date' => $c['date']])) ?></div>
      <dl>
        <dt><?= e(t('stmt.bal_file')) ?></dt><dd class="mono"><?= e(money($c['file'])) ?></dd>
        <dt><?= e(t('stmt.bal_books')) ?></dt><dd class="mono"><?= e(money($c['books'])) ?></dd>
      </dl>
      <div><?= $diffBadge($c) ?></div>
      <?php if ($k === 'opening' && $c['file'] !== $c['books'] && $c['year_start']): ?>
        <p class="small muted"><?= e(t('stmt.bal_ib_off')) ?> <a href="<?= e(url('years/' . $c['year_id'] . '/opening')) ?>"><?= e(t('stmt.bal_ib_fix')) ?> →</a></p>
      <?php elseif ($k === 'closing' && $c['file'] !== $c['books'] && $open): ?>
        <p class="small muted"><?= e(t('stmt.bal_off')) ?></p>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php if ($invoices): ?>
<section class="card kx-inv">
  <h2>🧾 <?= e(t('stmt.inv_title')) ?></h2>
  <?php foreach (['stmt.inv_checked' => array_merge($invoices['paid'] ?? [], $invoices['overpaid'] ?? []), 'stmt.inv_part_head' => $invoices['partial'] ?? []] as $head => $paidAll): if (!$paidAll) { continue; } ?>
  <p class="kx-inv-lead"><strong><?= e(t($head)) ?></strong></p>
  <ul class="kx-inv-list">
    <?php foreach ($paidAll as $r): ?>
    <li class="kx-inv-<?= e($r['outcome']) ?>">
      <a href="<?= e(url('invoices/' . $r['invoice_id'])) ?>"><?= e(t('stmt.inv_label', ['number' => $r['number'], 'customer' => $r['customer']])) ?></a>
      <span class="mono"><?= e(money($r['received'])) ?></span> <span class="muted small"><?= e($r['date']) ?></span>
      <?php if ($r['outcome'] === 'paid'): ?><span class="badge badge-ok">✓ <?= e(t('stmt.inv_paid')) ?></span>
      <?php elseif ($r['outcome'] === 'partial'): ?><span class="badge badge-warn"><?= e(t('stmt.inv_partial')) ?></span>
        <div class="small"><?= e(t('stmt.inv_partial_d', ['diff' => money($r['remaining']), 'total' => money($r['total'])])) ?></div>
      <?php else: ?><span class="badge badge-warn"><?= e(t('stmt.inv_over')) ?></span>
        <div class="small"><?= e(t('stmt.inv_over_d', ['diff' => money($r['excess']), 'total' => money($r['total'])])) ?></div><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endforeach; ?>
  <?php if (!empty($invoices['already_paid'])): ?>
  <p class="kx-inv-lead"><strong>⚠ <?= e(t('stmt.inv_double')) ?></strong></p>
  <ul class="kx-inv-list">
    <?php foreach ($invoices['already_paid'] as $r): ?>
    <li><a href="<?= e(url('invoices/' . $r['invoice_id'])) ?>"><?= e(t('stmt.inv_label', ['number' => $r['number'], 'customer' => $r['customer']])) ?></a>
      <span class="mono"><?= e(money($r['received'])) ?></span> <span class="muted small"><?= e($r['date']) ?></span>
      <div class="small"><?= e(t('stmt.inv_double_d')) ?></div></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (!empty($invoices['to_check'])): ?>
  <p class="kx-inv-lead"><strong><?= e(t('stmt.inv_check')) ?></strong> <span class="muted small"><?= e(t('stmt.inv_check_d')) ?></span></p>
  <ul class="kx-inv-list">
    <?php foreach ($invoices['to_check'] as $r): ?>
    <li><?= e($r['text']) ?> <span class="mono"><?= e(money($r['received'])) ?></span> <span class="muted small"><?= e($r['date']) ?> · <?= e(t('stmt.inv_match_' . ($r['match'] ?: 'amount'))) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<form method="post" action="<?= e(url('statements/' . $import['id'] . '/act')) ?>" class="card kx-lines" data-lines>
  <?= csrf_field() ?>
  <div class="card-head kx-head">
    <div class="kx-filter">
      <a class="chip<?= !$showAll ? ' on' : '' ?>" href="<?= e(url('statements/' . $import['id'])) ?>"><?= e(t('stmt.filter_open')) ?> <span class="pill"><?= count($open) ?></span></a>
      <a class="chip<?= $showAll ? ' on' : '' ?>" href="<?= e(url('statements/' . $import['id'], ['all' => 1])) ?>"><?= e(t('stmt.filter_all')) ?> <span class="pill"><?= count($lines) ?></span></a>
    </div>
    <?php if ($w && $ai && $open): ?>
      <button class="btn btn-ghost" formaction="<?= e(url('statements/' . $import['id'] . '/ai')) ?>" formnovalidate data-busy-btn="<?= e(t('stmt.ai_busy')) ?>" name="sel[]" value="0">✨ <?= e(t('stmt.btn_ai')) ?></button>
    <?php endif; ?>
  </div>
  <?php if ($w && $groups): $gi = 0; ?>
  <div class="kx-groups">
    <div class="kx-groups-h"><strong><?= e(t('stmt.groups')) ?></strong> <span class="muted small"><?= e(t('stmt.groups_sub')) ?></span></div>
    <?php foreach ($groups as $gk => $g): $gi++; ?>
    <div class="kx-group" data-group="g<?= $gi ?>">
      <div class="kx-group-name"><strong><?= e($g['label']) ?></strong> <span class="badge <?= $g['dir'] === 'in' ? 'badge-ok' : '' ?>"><?= e(t($g['dir'] === 'in' ? 'stmt.dir_in' : 'stmt.dir_out')) ?></span>
        <div class="muted small"><?= e(t('stmt.group_count', ['count' => count($g['ids'])])) ?> · <span class="mono"><?= e(money($g['total'])) ?></span></div></div>
      <input class="input-sm kx-acc" list="kx-accounts" data-group-acc value="<?= e($fmtAcc($g['account'])) ?>" placeholder="<?= e(t('stmt.col_counter')) ?>">
      <input class="input-sm kx-vtext" data-group-text placeholder="<?= e(t('stmt.group_text_ph')) ?>">
      <button type="button" class="btn btn-ghost btn-sm" data-group-apply><?= e(t('stmt.group_apply')) ?></button>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <datalist id="kx-accounts"><?php foreach ($accounts as $a): ?><option value="<?= (int) $a['number'] ?> <?= e($a['name_sv']) ?>"></option><?php endforeach; ?></datalist>
  <div class="table-scroll">
  <table class="table kx-table">
    <thead><tr>
      <th class="kx-cb"><?php if ($w): ?><input type="checkbox" data-all title="<?= e(t('stmt.select_all')) ?>"><?php endif; ?></th>
      <th><?= e(t('stmt.col_date')) ?></th><th><?= e(t('stmt.col_text')) ?></th><th class="right"><?= e(t('stmt.col_amount')) ?></th>
      <th><?= e(t('stmt.col_counter')) ?></th><th><?= e(t('stmt.col_vtext')) ?></th><th><?= e(t('stmt.col_status')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($lines as $l): if (!$showAll && $l['status'] !== 'new') { continue; }
      $p = json_decode((string) $l['proposal_json'], true) ?: [];
      $isNew = $l['status'] === 'new'; ?>
      <?php $gid = ''; $n = 0; foreach ($groups as $g) { $n++; if (in_array((int) $l['id'], $g['ids'], true)) { $gid = 'g' . $n; break; } } ?>
      <tr class="kx-<?= e($l['status']) ?>"<?= $gid ? ' data-in-group="' . $gid . '"' : '' ?>>
        <td class="kx-cb"><?php if ($w && $l['status'] !== 'booked'): ?><input type="checkbox" name="sel[]" value="<?= (int) $l['id'] ?>" data-row<?= $isNew && !empty($p['account']) ? ' data-ready' : '' ?>><?php endif; ?></td>
        <td class="nowrap mono"><?= e($l['booking_date']) ?></td>
        <td><div class="kx-text"><?= e($l['text']) ?></div>
          <?php if ($l['counterparty'] !== '' || $l['reference'] !== ''): ?><div class="muted small"><?= e(implode(' · ', array_filter([$l['counterparty'], $l['reference']], fn ($x) => $x !== ''))) ?></div><?php endif; ?></td>
        <td class="right mono nowrap <?= (int) $l['amount_ore'] < 0 ? 'kx-neg' : 'kx-pos' ?>"><?= e(money((int) $l['amount_ore'])) ?></td>
        <?php if ($isNew): ?>
        <td><input class="input-sm kx-acc" list="kx-accounts" name="acc[<?= (int) $l['id'] ?>]" value="<?= e($fmtAcc(isset($p['account']) ? (int) $p['account'] : null)) ?>" placeholder="—"<?= $w ? '' : ' disabled' ?>></td>
        <td><input class="input-sm kx-vtext" name="text[<?= (int) $l['id'] ?>]" value="<?= e($p['text'] ?? $l['text']) ?>"<?= $w ? '' : ' disabled' ?>>
          <?php if (!empty($p['note'])): ?><div class="muted small">✨ <?= e($p['note']) ?></div><?php endif; ?></td>
        <td><span class="badge"><?= e(t('stmt.status_new')) ?></span>
          <?php if (!empty($p['reason']) && $p['reason'] !== 'none'): ?><span class="badge badge-blue small"><?= e(t('stmt.reason_' . $p['reason'])) ?></span><?php endif; ?></td>
        <?php else: ?>
        <td colspan="2"><?php if ($l['voucher_id']): ?><a href="<?= e(url('vouchers/' . $l['voucher_id'])) ?>"><?= e($l['voucher_status'] === 'posted' ? $l['series'] . $l['number'] : t('vouchers.status_draft')) ?></a> <span class="muted small"><?= e($l['voucher_description']) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td><?php if ($l['voucher_status'] === 'draft'): ?><span class="badge badge-draft"><?= e(t('stmt.status_draft')) ?></span>
          <?php else: ?><span class="badge <?= ['matched' => 'badge-ok', 'booked' => 'badge-ok', 'ignored' => ''][$l['status']] ?>"><?= e(t('stmt.status_' . $l['status'])) ?></span><?php endif; ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($w && $lines): ?>
  <div class="kx-actions">
    <span class="muted small"><?= e(t('stmt.vat_note')) ?></span>
    <div class="kx-btns">
      <button class="btn btn-ghost" name="action" value="ignore"><?= e(t('stmt.btn_ignore')) ?></button>
      <?php if ($showAll): ?><button class="btn btn-ghost" name="action" value="reopen"><?= e(t('stmt.btn_reopen')) ?></button><?php endif; ?>
      <button class="btn btn-ghost" name="action" value="unmatched" title="<?= e(t('link.btn_unmatched_hint')) ?>">❓ <?= e(t('link.btn_unmatched')) ?></button>
      <button class="btn btn-ghost" name="action" value="drafts"><?= e(t('stmt.btn_drafts')) ?></button>
      <button class="btn btn-primary" name="action" value="post" data-confirm="<?= e(t('stmt.post_confirm')) ?>">✓ <?= e(t('stmt.btn_post')) ?></button>
    </div>
  </div>
  <?php endif; ?>
</form>
<script>
(function () {
  var f = document.querySelector('[data-lines]'); if (!f) return;
  // Enter in a field must not submit (the first button would win).
  f.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });
  var all = f.querySelector('[data-all]');
  var rows = function () { return f.querySelectorAll('input[data-row]'); };
  if (all) all.addEventListener('change', function () { rows().forEach(function (c) { c.checked = all.checked; }); });
  // Editing a line ticks it.
  f.querySelectorAll('.kx-acc, .kx-vtext').forEach(function (i) {
    i.addEventListener('input', function () { var c = i.closest('tr').querySelector('input[data-row]'); if (c) c.checked = true; });
  });
  // One account for a whole group of similar rows (e.g. all Swish deposits).
  f.querySelectorAll('[data-group]').forEach(function (g) {
    g.querySelector('[data-group-apply]').addEventListener('click', function () {
      var acc = g.querySelector('[data-group-acc]').value, txt = g.querySelector('[data-group-text]').value, n = 0;
      f.querySelectorAll('tr[data-in-group="' + g.dataset.group + '"]').forEach(function (tr) {
        var a = tr.querySelector('.kx-acc'), t = tr.querySelector('.kx-vtext'), c = tr.querySelector('input[data-row]');
        if (a) a.value = acc; if (t && txt) t.value = txt; if (c) c.checked = true; tr.classList.add('kx-flash'); n++;
      });
      this.textContent = '✓ ' + n;
    });
  });
  f.querySelectorAll('[data-confirm]').forEach(function (b) {
    b.addEventListener('click', function (e) { if (!confirm(b.dataset.confirm)) e.preventDefault(); });
  });
  f.querySelectorAll('[data-busy-btn]').forEach(function (b) {
    b.addEventListener('click', function () { setTimeout(function () { b.disabled = true; b.textContent = '⏳ ' + b.dataset.busyBtn; }, 0); });
  });
})();
</script>
