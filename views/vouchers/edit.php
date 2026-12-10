<?php
use App\Core\Money;
use App\Services\VoucherService;
$v = $voucher;
$title = $v ? ($v['number'] ? $v['series'] . $v['number'] : t('vouchers.status_draft')) : t('vouchers.new');
$state = [
    'id' => $v ? (int) $v['id'] : null,
    'revision' => $v ? (int) $v['revision'] : 0,
    'status' => $v['status'] ?? 'draft',
    'label' => $v && $v['number'] ? $v['series'] . $v['number'] : null,
    'date' => $date,
    'series' => $v['series'] ?? 'A',
    'description' => $v['description'] ?? '',
    'rows' => $v ? array_map(fn ($r) => [
        'account' => $r['account_number'] === null ? '' : (string) $r['account_number'],
        'description' => $r['description'],
        'debit' => (int) $r['debit_ore'] ? Money::format((int) $r['debit_ore']) : '',
        'credit' => (int) $r['credit_ore'] ? Money::format((int) $r['credit_ore']) : '',
    ], $v['rows']) : [],
    'participants' => (string) ($v['rep_participants'] ?? ''),
    'purpose' => (string) ($v['rep_purpose'] ?? ''),
    'readonly' => (bool) $readonly,
    'ai' => App\Services\ReceiptAiService::enabled(),
    'vat_registered' => (bool) App\Core\Tenant::current()['vat_registered'],
    'sinv' => $sinv,
    'cash_method' => (bool) $cash_method,
    'attachments' => array_map(fn ($a) => ['id' => (int) $a['id'], 'name' => $a['original_name'], 'size' => (int) $a['size_bytes'], 'mime' => $a['mime_type'], 'url' => url('attachments/' . $a['id'])], $attachments),
];
$jsI18n = [];
foreach (['saving', 'saved', 'save_failed', 'not_saved_unbalanced', 'offline', 'conflict', 'post_confirm', 'posted_ok', 'unknown_account', 'upload_failed', 'remove_attachment', 'type_to_search', 'no_match', 'draft_autosave', 'posted_autosave', 'balance_hint', 'create_account', 'create_account_title', 'account_number', 'account_name', 'vat_box', 'vat_box_none', 'create', 'cancel', 'ai_read', 'ai_reading', 'ai_filled', 'ai_replace', 'ai_failed', 'ai_check', 'ai_unknown_accounts', 'vat_rate', 'vat_row', 'ai_thinking', 'ai_revised', 'dup_file', 'dup_amount', 'dup_continue', 'dup_cancel', 'dup_removed', 'take_photo', 'cam_flash_on', 'cam_flash_off', 'cam_failed', 'row_text_ph', 'debit_ph', 'credit_ph', 'rep_missing'] as $k) {
    $jsI18n[$k] = t('editor.' . $k);
}
foreach (['doc_receipt_ai', 'doc_supplier_ai', 'post_cash_confirm', 'rebooked_2440', 'rebooked_1930'] as $k) {
    $jsI18n['sinv_' . $k] = t('sinv.' . $k);
}
$sv = $sinv + ['supplier' => '', 'orgnr' => '', 'number' => '', 'invoice_date' => '', 'due_date' => '', 'total' => '', 'currency' => 'SEK', 'ocr' => '', 'bankgiro' => '', 'plusgiro' => '', 'status' => 'unpaid'];
$showDocType = !empty($sinv['enabled']) || $attachments;
?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<div class="voucher-editor" data-voucher-editor>
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="<?= e(url('vouchers')) ?>"><?= e(t('nav.vouchers')) ?></a> /</div>
      <h1 class="voucher-title">
        <span data-v-title><?= e($state['label'] ?? ($v ? t('vouchers.status_draft') : t('vouchers.new'))) ?></span>
        <span class="badge <?= $state['status'] === 'posted' ? 'badge-ok' : 'badge-draft' ?>" data-v-status><?= e(t('vouchers.status_' . $state['status'])) ?></span>
        <?php if ($locked): ?><span class="badge badge-dark">🔒 <?= e(t('vouchers.locked')) ?></span><?php endif; ?>
      </h1>
    </div>
    <div class="head-actions">
    <?php if (!empty($nav) && $nav['count'] > 1): ?>
      <nav class="v-nav" aria-label="<?= e(t('vouchers.browse')) ?>">
        <?php if ($nav['prev']): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('vouchers/' . $nav['prev'])) ?>" data-v-nav="prev" title="<?= e(t('vouchers.prev')) ?> (←)">‹ <?= e(t('vouchers.prev')) ?></a><?php else: ?><span class="btn btn-ghost btn-sm disabled">‹ <?= e(t('vouchers.prev')) ?></span><?php endif; ?>
        <?php if ($nav['pos']): ?><span class="v-nav-pos muted small"><?= (int) $nav['pos'] ?> / <?= (int) $nav['count'] ?></span><?php endif; ?>
        <?php if ($nav['next']): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('vouchers/' . $nav['next'])) ?>" data-v-nav="next" title="<?= e(t('vouchers.next')) ?> (→)"><?= e(t('vouchers.next')) ?> ›</a><?php else: ?><span class="btn btn-ghost btn-sm disabled"><?= e(t('vouchers.next')) ?> ›</span><?php endif; ?>
      </nav>
    <?php endif; ?>
    <div class="save-indicator" data-save-indicator aria-live="polite">
      <span class="save-dot"></span><span data-save-text><?= e($readonly ? t('editor.readonly') : ($v ? t('editor.saved') : t('editor.draft_autosave'))) ?></span>
    </div>
    </div>
  </div>

  <?php if (!empty($related['reverses_voucher_id'])): $rv = $related['reverses_voucher_id']; ?>
    <div class="flash flash-info"><?= e(t('vouchers.is_reversal_of')) ?> <a class="link" href="<?= e(url('vouchers/' . $rv['id'])) ?>"><?= e($rv['series'] . $rv['number']) ?></a></div>
  <?php endif; ?>
  <?php if (!empty($related['reversed_by_voucher_id'])): $rv = $related['reversed_by_voucher_id']; ?>
    <div class="flash flash-warn"><?= e(t('vouchers.was_reversed_by')) ?> <a class="link" href="<?= e(url('vouchers/' . $rv['id'])) ?>"><?= e($rv['series'] . $rv['number']) ?></a></div>
  <?php endif; ?>
  <?php if ($state['status'] === 'posted' && !$readonly): ?>
    <div class="flash flash-info small"><?= e(t('editor.posted_autosave')) ?></div>
  <?php endif; ?>

  <div class="editor-grid">
    <section class="card editor-card">
      <div class="editor-head">
        <label class="field"><span><?= e(t('common.date')) ?></span><input type="date" data-f="date" value="<?= e($state['date']) ?>" <?= $readonly ? 'readonly' : '' ?>></label>
        <label class="field field-series"><span><?= e(t('vouchers.series')) ?></span>
          <select data-f="series" <?= $readonly || $state['status'] === 'posted' ? 'disabled' : '' ?>><?php foreach ($series as $s): ?><option value="<?= e($s['code']) ?>" <?= $s['code'] === $state['series'] ? 'selected' : '' ?>><?= e($s['code']) ?> – <?= e($s['name']) ?></option><?php endforeach; ?></select></label>
        <label class="field field-grow"><span><?= e(t('common.description')) ?></span><input data-f="description" value="<?= e($state['description']) ?>" placeholder="<?= e(t('vouchers.description_ph')) ?>" maxlength="255" <?= $readonly ? 'readonly' : '' ?> autocomplete="off"></label>
      </div>

      <div class="doc-type" data-doctype<?= $showDocType ? '' : ' hidden' ?>>
        <span class="doc-type-label"><?= e(t('sinv.doc_question')) ?></span>
        <div class="seg doc-seg" role="radiogroup">
          <button type="button" role="radio" class="seg-item<?= empty($sinv['enabled']) ? ' on' : '' ?>" data-doc="receipt" <?= $readonly || ($sv['status'] === 'paid') ? 'disabled' : '' ?>>🧾 <?= e(t('sinv.doc_receipt')) ?></button>
          <button type="button" role="radio" class="seg-item<?= !empty($sinv['enabled']) ? ' on' : '' ?>" data-doc="supplier_invoice" <?= $readonly ? 'disabled' : '' ?>>📥 <?= e(t('sinv.doc_supplier')) ?></button>
        </div>
      </div>
      <fieldset class="sinv-box" data-sinv<?= empty($sinv['enabled']) ? ' hidden' : '' ?>>
        <legend><span class="sinv-ico">📥</span> <?= e(t('sinv.box_title')) ?>
          <?php if ($sv['status'] === 'paid'): ?><span class="badge badge-ok"><?= e(t('sinv.state_paid')) ?> <?= e($sv['paid_date']) ?></span>
          <?php elseif (!empty($sinv['id'])): ?><span class="badge badge-blue"><?= e(t('sinv.state_unpaid')) ?></span><?php endif; ?></legend>
        <p class="sinv-hint"><?= e(t($cash_method ? 'sinv.box_hint_cash' : 'sinv.box_hint')) ?></p>
        <div class="sinv-grid">
          <label class="field sinv-wide"><span><?= e(t('sinv.supplier')) ?></span><input data-s="supplier" value="<?= e($sv['supplier']) ?>" maxlength="191" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span><?= e(t('sinv.number')) ?></span><input data-s="number" value="<?= e($sv['number']) ?>" maxlength="64" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span><?= e(t('sinv.invoice_date')) ?></span><input type="date" data-s="invoice_date" value="<?= e($sv['invoice_date']) ?>" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span><?= e(t('sinv.due_date')) ?></span><input type="date" data-s="due_date" value="<?= e($sv['due_date']) ?>" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span><?= e(t('sinv.to_pay')) ?></span><span class="sinv-amt"><input data-s="total" value="<?= e($sv['total']) ?>" inputmode="decimal" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>><input data-s="currency" value="<?= e($sv['currency']) ?>" maxlength="3" class="sinv-cur" aria-label="<?= e(t('sinv.currency')) ?>" <?= $readonly ? 'readonly' : '' ?>></span></label>
          <label class="field"><span>OCR</span><input data-s="ocr" value="<?= e($sv['ocr']) ?>" inputmode="numeric" maxlength="64" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span>Bankgiro</span><input data-s="bankgiro" value="<?= e($sv['bankgiro']) ?>" maxlength="20" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>></label>
          <label class="field"><span>Plusgiro</span><input data-s="plusgiro" value="<?= e($sv['plusgiro']) ?>" maxlength="20" autocomplete="off" <?= $readonly ? 'readonly' : '' ?>></label>
          <input type="hidden" data-s="orgnr" value="<?= e($sv['orgnr']) ?>">
        </div>
        <div class="sinv-foot"><a class="link small" href="<?= e(url('supplier-invoices')) ?>"><?= e(t('sinv.to_list')) ?> →</a>
          <?php if (!empty($sinv['payment_voucher_id']) && $v && (int) $sinv['payment_voucher_id'] !== (int) $v['id']): ?><a class="link small" href="<?= e(url('vouchers/' . $sinv['payment_voucher_id'])) ?>"><?= e(t('sinv.show_payment')) ?> →</a><?php endif; ?></div>
      </fieldset>

      <div class="rows-wrap">
        <table class="rows-table">
          <thead><tr><th class="col-acc"><?= e(t('vouchers.account')) ?></th><th class="col-name"></th><th class="col-text"><?= e(t('vouchers.row_text')) ?></th><th class="col-amt right"><?= e(t('vouchers.debit')) ?></th><th class="col-amt right"><?= e(t('vouchers.credit')) ?></th><th class="col-x"></th></tr></thead>
          <tbody data-rows></tbody>
          <tfoot>
            <tr class="totals">
              <td colspan="3" class="right">
                <?php if (!$readonly): ?><button type="button" class="btn btn-ghost btn-sm" data-balance title="<?= e(t('editor.balance_hint')) ?>">⚖ <?= e(t('editor.balance')) ?></button><?php endif; ?>
                <span class="muted"><?= e(t('vouchers.total')) ?></span>
              </td>
              <td class="right mono" data-total-debit>0,00</td>
              <td class="right mono" data-total-credit>0,00</td>
              <td></td>
            </tr>
            <tr class="diff-row"><td colspan="3" class="right muted"><?= e(t('vouchers.difference')) ?></td><td colspan="2" class="right mono" data-diff>0,00</td><td></td></tr>
          </tfoot>
        </table>
      </div>
      <fieldset class="rep-box" data-rep hidden>
        <legend><span class="rep-ico">🍽</span> <?= e(t('editor.rep_title')) ?></legend>
        <p class="rep-hint"><?= e(t('editor.rep_hint')) ?></p>
        <div class="rep-grid">
          <label class="field"><span><?= e(t('editor.rep_participants')) ?></span><textarea data-f="participants" rows="2" maxlength="2000" placeholder="<?= e(t('editor.rep_participants_ph')) ?>" <?= $readonly ? 'readonly' : '' ?>><?= e($state['participants']) ?></textarea></label>
          <label class="field"><span><?= e(t('editor.rep_purpose')) ?></span><textarea data-f="purpose" rows="2" maxlength="500" placeholder="<?= e(t('editor.rep_purpose_ph')) ?>" <?= $readonly ? 'readonly' : '' ?>><?= e($state['purpose']) ?></textarea></label>
        </div>
      </fieldset>
      <div class="editor-errors" data-errors></div>
      <?php if (App\Services\ReceiptAiService::enabled() && !$readonly): ?>
      <form class="ai-ask" data-ai-ask autocomplete="off">
        <span class="ai-ask-ico">✨</span>
        <input name="instruction" maxlength="2000" placeholder="<?= e(t('editor.ai_ask_ph')) ?>" aria-label="<?= e(t('editor.ai_ask')) ?>">
        <button class="btn btn-primary btn-sm ai-ask-btn"><?= e(t('editor.ai_ask')) ?></button>
      </form>
      <?php endif; ?>
      <div class="ai-note" data-ai-note hidden></div>

      <div class="editor-actions">
        <div class="left">
          <?php if ($v && App\Core\Tenant::canWrite()): ?>
            <form method="post" action="<?= e(url('vouchers/' . $v['id'] . '/copy')) ?>"><?= csrf_field() ?><button class="btn btn-ghost"><?= e(t('vouchers.copy')) ?></button></form>
          <?php endif; ?>
          <?php if ($state['status'] === 'draft' && !$readonly): ?>
            <form method="post" action="<?= $v ? e(url('vouchers/' . $v['id'] . '/delete')) : '' ?>" data-delete-draft data-base="<?= e(url('vouchers')) ?>" data-confirm="<?= e(t('vouchers.confirm_delete')) ?>"<?= $v ? '' : ' hidden' ?>><?= csrf_field() ?><button class="btn btn-ghost btn-danger-text"><i class="ico ico-trash"></i><?= e(t('vouchers.delete_draft')) ?></button></form>
          <?php endif; ?>
          <?php if ($v && $state['status'] === 'posted' && !$v['reversed_by_voucher_id'] && !$v['reverses_voucher_id'] && App\Core\Tenant::canWrite()): ?>
            <form method="post" action="<?= e(url('vouchers/' . $v['id'] . '/reverse')) ?>" class="inline-form" data-confirm="<?= e(t('vouchers.confirm_reverse')) ?>"><?= csrf_field() ?>
              <input type="date" name="date" value="<?= e(date('Y-m-d')) ?>" class="input-sm"><button class="btn btn-ghost"><?= e(t('vouchers.reverse')) ?></button></form>
          <?php endif; ?>
        </div>
        <div class="right">
          <a class="btn btn-ghost<?= $state['status'] === 'draft' && !$readonly ? ' post-bottom' : '' ?>" href="<?= e(url('vouchers/new')) ?>" data-new-voucher><?= e(t('vouchers.save_and_new')) ?></a>
          <?php if ($state['status'] === 'draft' && !$readonly): ?>
            <button type="button" class="btn btn-primary btn-lg post-bottom" data-post><?= e(t('vouchers.post')) ?></button>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <aside class="editor-side">
      <?php if ($state['status'] === 'draft' && !$readonly): ?>
      <section class="card post-card">
        <div class="post-sum">
          <div><span class="muted small"><?= e(t('vouchers.difference')) ?></span><strong class="mono" data-diff-side>0,00</strong></div>
          <span class="post-state" data-post-state></span>
        </div>
        <button type="button" class="btn btn-primary btn-lg btn-block" data-post><?= e(t('vouchers.post')) ?></button>
        <a class="post-new small" href="<?= e(url('vouchers/new')) ?>" data-new-voucher><?= e(t('vouchers.save_and_new')) ?> →</a>
      </section>
      <?php endif; ?>
      <section class="card att-card">
        <h3><?= e(t('vouchers.attachments')) ?></h3>
        <div class="dropzone<?= $readonly && !$v ? ' disabled' : '' ?>" data-dropzone>
          <input type="file" accept="application/pdf,image/*" multiple hidden data-file>
          <div class="dz-ico">⬆</div>
          <div><?= e(t('vouchers.drop_here')) ?></div>
          <small class="muted">PDF, JPG, PNG · max 20 MB</small>
          <?php if (App\Services\ReceiptAiService::enabled() && !$readonly): ?><small class="ai-hint">✨ <?= e(t('editor.ai_hint')) ?></small><?php endif; ?>
        </div>
        <?php if (!$readonly): ?>
        <div class="cam-row">
          <button type="button" class="btn btn-ghost btn-block" data-camera>📷 <?= e(t('editor.take_photo')) ?></button>
          <input type="file" accept="image/*" capture="environment" hidden data-camera-native>
        </div>
        <?php endif; ?>
        <ul class="att-list" data-attachments></ul>
      </section>
      <?php
      $canLink = $v && App\Core\Tenant::canWrite();
      $sinvOpenId = !empty($sinv['id']) && ($sinv['status'] ?? '') === 'unpaid' ? (int) $sinv['id'] : null;
      if ($links || ($canLink && ($linkable || $sinvOpenId || $open_invoice))): ?>
      <section class="card links-card">
        <h3>🔗 <?= e(t('link.card_title')) ?></h3>
        <?php foreach ($links as $lk): ?>
          <div class="link-row"><a class="vnum" href="<?= e(url('vouchers/' . $lk['voucher']['id'])) ?>"><?= e($lk['voucher']['label']) ?></a>
            <span class="link-kind"><?= e(t('link.kind_' . $lk['kind'])) ?><?= $lk['text'] !== '' ? ' · ' . e($lk['text']) : '' ?></span>
            <?php if ($lk['link_id'] && $canLink): ?><form method="post" action="<?= e(url('links/' . $lk['link_id'] . '/delete')) ?>" data-confirm="<?= e(t('link.unlink_confirm')) ?>"><?= csrf_field() ?><button class="unlink" title="<?= e(t('link.unlink')) ?>" aria-label="<?= e(t('link.unlink')) ?>">✕</button></form><?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php if (!$links): ?><p class="muted small"><?= e(t('link.card_none')) ?></p><?php endif; ?>
        <?php if ($canLink): ?><div class="link-actions">
          <?php if ($linkable): ?><button type="button" class="btn btn-ghost btn-block" data-link-voucher="<?= (int) $v['id'] ?>" data-link-label="<?= e(VoucherService::label($v) . ' · ' . money($linkable['amount']) . ' kr · ' . $v['description']) ?>">🔗 <?= e(t('link.btn_link_invoice')) ?></button><?php endif; ?>
          <?php if ($sinvOpenId): ?><button type="button" class="btn btn-ghost btn-block" data-link-sinv="<?= $sinvOpenId ?>" data-link-label="<?= e(trim(($sinv['supplier'] ?? '') . ' ' . ($sinv['number'] ?? ''))) ?>">🔗 <?= e(t('link.btn_link_payment')) ?></button><?php endif; ?>
          <?php if ($open_invoice): ?><button type="button" class="btn btn-ghost btn-block" data-link-inv="<?= (int) $open_invoice['id'] ?>" data-link-label="<?= e('Faktura ' . $open_invoice['number'] . ' ' . $open_invoice['customer_name']) ?>">🔗 <?= e(t('link.btn_link_payment')) ?></button><?php endif; ?>
        </div><?php endif; ?>
      </section>
      <?php endif; ?>
      <?php if ($history): ?>
      <section class="card">
        <h3><?= e(t('vouchers.history')) ?></h3>
        <ul class="timeline">
          <?php foreach ($history as $h): ?>
            <li><span class="tl-dot"></span><div><strong><?= e(t('audit.action.' . $h['action'])) ?></strong><small class="muted"><?= e(substr($h['created_at'], 0, 16)) ?> UTC · <?= e($h['user_name'] ?? '—') ?></small>
              <?php if ($h['action'] === 'posted_changed'): ?><details><summary class="small"><?= e(t('audit.show')) ?></summary><pre class="json"><?= e(json_encode(['before' => json_decode((string) $h['before_json'], true), 'after' => json_decode((string) $h['after_json'], true)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endif; ?>
            </div></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
    </aside>
  </div>
</div>
<?php if (!$readonly): ?>
<dialog id="camera-dialog" class="dialog cam-dialog">
  <div class="cam-view"><video playsinline muted autoplay data-cam-video></video><div class="cam-frame"></div><div class="cam-msg" data-cam-msg hidden></div></div>
  <div class="cam-controls">
    <button type="button" class="btn btn-ghost btn-sm" data-cam-close><?= e(t('editor.cancel')) ?></button>
    <button type="button" class="cam-shutter" data-cam-shoot aria-label="<?= e(t('editor.take_photo')) ?>"></button>
    <button type="button" class="btn btn-ghost btn-sm cam-torch" data-cam-torch hidden>⚡ <span data-cam-torch-label></span></button>
    <span class="cam-spacer" data-cam-spacer></span>
  </div>
  <p class="cam-native muted small"><span data-cam-noflash hidden><?= e(t('editor.cam_no_flash')) ?> </span><button type="button" class="link-btn" data-cam-native><?= e(t('editor.cam_use_native')) ?></button></p>
</dialog>
<dialog id="account-dialog" class="dialog">
  <form method="dialog" class="stack" data-account-form>
    <h2><?= e(t('editor.create_account_title')) ?></h2>
    <div class="row-2">
      <label class="field"><span><?= e(t('editor.account_number')) ?></span><input name="number" inputmode="numeric" pattern="[1-9][0-9]{3}" required></label>
      <label class="field"><span><?= e(t('editor.vat_box')) ?></span>
        <select name="vat_box"><option value=""><?= e(t('editor.vat_box_none')) ?></option>
          <?php foreach (App\Services\AccountService::VAT_BOXES as $b): ?><option value="<?= $b ?>"><?= $b ?> – <?= e(mb_strimwidth(t('vat.box_' . $b), 0, 60, '…')) ?></option><?php endforeach; ?>
        </select></label>
    </div>
    <label class="field"><span><?= e(t('accounts.vat_rate')) ?></span><select name="vat_rate"><option value=""><?= e(t('accounts.vat_rate_none')) ?></option><?php foreach (App\Services\AccountService::VAT_RATES as $vr): ?><option value="<?= $vr ?>"><?= $vr ?> %</option><?php endforeach; ?></select></label>
    <label class="field"><span><?= e(t('editor.account_name')) ?></span><input name="name" required maxlength="191" autocomplete="off"></label>
    <div class="editor-errors" data-account-error></div>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('editor.cancel')) ?></button><button class="btn btn-primary" value="create"><?= e(t('editor.create')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
<script type="application/json" id="voucher-state"><?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="voucher-accounts"><?= json_encode($accounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="voucher-i18n"><?= json_encode($jsI18n, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php if ($v) { require dirname(__DIR__) . '/links/_dialog.php'; } ?>
