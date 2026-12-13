<?php $title = t('api.title'); $base = rtrim((string) App\Core\App::config('app_url'), '/'); ?>
<div class="page-head"><div><h1><?= e(t('api.title')) ?></h1><p class="muted"><?= e(t('api.sub')) ?></p></div></div>
<?php if ($newKey): ?>
  <div class="card key-reveal">
    <h2>🔑 <?= e(t('api.new_key')) ?></h2>
    <p class="muted"><?= e(t('api.copy_now')) ?></p>
    <div class="copy-row"><code data-copy-src><?= e($newKey) ?></code><button class="btn btn-primary btn-sm" data-copy><?= e(t('common.copy')) ?></button></div>
  </div>
<?php endif; ?>
<div class="grid-2 grid-2-wide">
  <section class="card">
    <h2><?= e(t('api.keys')) ?></h2>
    <?php if (!$keys): ?><p class="muted"><?= e(t('api.none')) ?></p><?php else: ?>
    <table class="table table-compact">
      <thead><tr><th><?= e(t('common.name')) ?></th><th><?= e(t('api.key')) ?></th><th><?= e(t('api.access')) ?></th><th><?= e(t('api.last_used')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($keys as $k): ?>
        <tr class="<?= $k['revoked_at'] ? 'inactive' : '' ?>">
          <td class="strong"><?= e($k['name']) ?><?php if (!empty($k['webhook_url'])): ?><div class="muted small"><?= e($k['webhook_url']) ?></div><?php endif; ?></td>
          <td class="mono small"><?= e($k['key_prefix']) ?>…</td>
          <td><span class="badge <?= $k['allow_post'] ? 'badge-blue' : '' ?>"><?= e(t($k['allow_post'] ? 'api.read_write' : 'api.read_only')) ?></span> <?php if (!empty($k['allow_invoices'])): ?><span class="badge badge-blue"><?= e(t('api.invoices_badge')) ?></span> <?php endif; ?><span class="muted small"><?= e(t('vouchers.series')) ?> <?= e($k['default_series']) ?></span></td>
          <td class="muted small"><?= e($k['last_used_at'] ?? '—') ?></td>
          <td class="right"><?php if ($k['revoked_at']): ?><span class="badge badge-danger"><?= e(t('api.revoked_badge')) ?></span><?php else: ?>
            <form method="post" action="<?= e(url('company/api/' . $k['id'] . '/revoke')) ?>" data-confirm="<?= e(t('api.confirm_revoke')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('api.revoke')) ?></button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>
  <section class="card">
    <h2><?= e(t('api.create')) ?></h2>
    <form method="post" action="<?= e(url('company/api')) ?>" class="stack">
      <?= csrf_field() ?>
      <label class="field"><span><?= e(t('common.name')) ?></span><input name="name" required placeholder="<?= e(t('api.name_ph')) ?>"></label>
      <label class="field"><span><?= e(t('vouchers.series')) ?></span><select name="series"><?php foreach ($series as $s): ?><option value="<?= e($s['code']) ?>"><?= e($s['code'] . ' – ' . $s['name']) ?></option><?php endforeach; ?></select></label>
      <label class="check"><input type="checkbox" name="allow_post" value="1" checked><span><?= e(t('api.allow_post')) ?></span></label>
      <label class="check"><input type="checkbox" name="allow_invoices" value="1"><span><?= e(t('api.allow_invoices')) ?></span></label>
      <label class="field"><span><?= e(t('api.webhook_url')) ?></span><input type="url" name="webhook_url" maxlength="500" placeholder="https://"><small class="muted"><?= e(t('api.webhook_help')) ?></small></label>
      <button class="btn btn-primary"><?= e(t('api.create_btn')) ?></button>
    </form>
  </section>
</div>
<section class="card">
  <h2><?= e(t('api.docs')) ?></h2>
  <ol class="steps">
    <li><?= e(t('api.step1')) ?></li>
    <li><?= e(t('api.step2')) ?></li>
    <li><?= e(t('api.step3')) ?></li>
    <li><?= e(t('api.step4')) ?></li>
  </ol>
  <p class="muted"><?= e(t('api.docs_sub')) ?></p>
  <pre class="code"><?= e(<<<TXT
# Create a verifikat (posted directly). Safe to retry: the same source + external_id is only booked once.
curl -X POST {$base}/api/v1/vouchers \\
  -H "Authorization: Bearer bk_xxxxxxxx" \\
  -H "Content-Type: application/json" \\
  -d '{
    "source": "booking-app",
    "external_id": "booking-10234",
    "date": "2026-12-09",
    "description": "Bokning #10234 – Anna Andersson",
    "post": true,
    "rows": [
      { "account": 1930, "debit": 1250.00 },
      { "account": 3001, "credit": 1000.00 },
      { "account": 2611, "credit": 250.00 }
    ],
    "attachments": [ { "filename": "kvitto-10234.pdf", "content_base64": "JVBERi0x..." } ]
  }'

# → 201 { "id": 42, "number": "A17", "status": "posted", ... }   (200 + "idempotent_replay": true on retry)

GET {$base}/api/v1/vouchers?source=booking-app&external_id=booking-10234
GET {$base}/api/v1/vouchers/42
GET {$base}/api/v1/accounts
GET {$base}/api/v1/company

# Create, book and e-mail an invoice. The customer is created if it does not exist (needs a key that may create invoices).
curl -X POST {$base}/api/v1/invoices \\
  -H "Authorization: Bearer bk_xxxxxxxx" \\
  -H "Content-Type: application/json" \\
  -d '{
    "source": "booking-app",
    "external_id": "order-10234",
    "issue": true,
    "send": true,
    "customer": { "external_id": "customer-77", "name": "Anna Andersson", "email": "anna@example.com",
                  "address_line1": "Storgatan 1", "postal_code": "111 22", "city": "Stockholm" },
    "payment_terms": 14,
    "expected_total": 1250,
    "rows": [ { "description": "Konsultation", "quantity": 1, "price_incl_vat": 1250, "vat_rate": 25 } ]
  }'

GET {$base}/api/v1/invoices?source=booking-app&external_id=order-10234
GET {$base}/api/v1/invoices/7
TXT) ?></pre>
  <p class="muted small"><?= e(t('api.docs_notes')) ?></p>
</section>
