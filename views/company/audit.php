<?php $title = t('nav.audit'); ?>
<div class="page-head"><div><h1><?= e(t('nav.audit')) ?></h1><p class="muted"><?= e(t('audit.sub')) ?></p></div></div>
<section class="card">
  <table class="table table-compact">
    <thead><tr><th><?= e(t('audit.time')) ?></th><th><?= e(t('audit.user')) ?></th><th><?= e(t('audit.what')) ?></th><th><?= e(t('audit.details')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $l): ?>
      <tr>
        <td class="nowrap muted"><?= e(substr($l['created_at'], 0, 19)) ?> UTC</td>
        <td><?= e($l['user_name'] ?? '—') ?></td>
        <td><span class="badge"><?= e($l['entity']) ?></span> <?= e(t('audit.action.' . $l['action'])) ?>
          <?php if ($l['entity'] === 'voucher' && $l['entity_id']): ?> <a class="link" href="<?= e(url('vouchers/' . $l['entity_id'])) ?>">#<?= (int) $l['entity_id'] ?></a><?php endif; ?></td>
        <td><?php if ($l['before_json'] || $l['after_json']): ?><details><summary><?= e(t('audit.show')) ?></summary><pre class="json"><?= e(json_encode(['before' => json_decode((string) $l['before_json'], true), 'after' => json_decode((string) $l['after_json'], true)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="pager">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('company/audit', ['page' => $page - 1])) ?>">← <?= e(t('common.newer')) ?></a><?php endif; ?>
    <?php if ($more): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('company/audit', ['page' => $page + 1])) ?>"><?= e(t('common.older')) ?> →</a><?php endif; ?>
  </div>
</section>
