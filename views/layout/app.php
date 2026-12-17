<?php
use App\Core\Auth;
use App\Core\Db;
use App\Core\Flash;
use App\Core\I18n;
use App\Core\Tenant;
use App\Services\FiscalYearService;

$user = Auth::user();
$tenant = Tenant::has() ? Tenant::current() : null;
$years = $tenant ? FiscalYearService::all((int) $tenant['id']) : [];
$curYearId = $tenant ? (int) ($_SESSION['year'][$tenant['id']] ?? (FiscalYearService::current((int) $tenant['id'])['id'] ?? 0)) : 0;
$path = '/' . trim(App\Core\Request::fromGlobals()->path ?? '/', '/');
$active = function (string $prefix) use ($path): string {
    return ($prefix === '/' ? $path === '/' : str_starts_with($path, $prefix)) ? ' active' : '';
};
// Super admin "god mode": platform navigation instead of the open company's bookkeeping menu.
$adminMode = $user && !empty($user['is_super_admin']) && ($path === '/admin' || str_starts_with($path, '/admin/'));
$companyCount = $user ? (int) Db::value('SELECT COUNT(*) FROM bookkeeping_memberships WHERE user_id = ?', [$user['id']]) : 0;
// Onboarding: welcome screen (once per session until hidden) and a short tour per page.
$onb = App\Controllers\OnboardingController::state($user);
$tourPage = match (true) {
    $path === '/' => 'dashboard',
    $path === '/vouchers' => 'vouchers',
    $path === '/vouchers/new' || (bool) preg_match('#^/vouchers/\d+$#', $path) => 'editor',
    $path === '/reports/vat' => 'vat',
    $path === '/reports' => 'reports',
    $path === '/accounts' => 'accounts',
    $path === '/sie' => 'sie',
    $path === '/company/api' => 'api',
    $path === '/years' => 'years',
    $path === '/company/members' => 'members',
    default => null,
};
$tourSteps = [];
if ($tenant && $tourPage) {
    foreach ((require dirname(__DIR__) . '/layout/_tours.php')[$tourPage] ?? [] as [$sel, $key]) {
        $tourSteps[] = ['sel' => $sel, 'title' => t('tour.' . $key . '.t'), 'text' => t('tour.' . $key . '.d')];
    }
}
$showWelcome = $tenant && $user && empty($onb['welcome_hidden']) && empty($_SESSION['welcome_shown']);
if ($showWelcome) {
    $_SESSION['welcome_shown'] = true;
}
$draftCount = $tenant && Tenant::hasModule('bookkeeping') ? (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND status = \'draft\'', [$tenant['id']]) : 0;
$sinvOverdue = $tenant && Tenant::hasModule('bookkeeping') ? App\Services\SupplierInvoiceService::reminders((int) $tenant['id'])['overdue'] : 0;
$unmatchedCount = $tenant && Tenant::hasModule('bookkeeping') ? count(App\Services\PaymentLinkService::unmatched((int) $tenant['id'])) : 0;
?><!DOCTYPE html>
<html lang="<?= e(I18n::locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($title ?? '') !== '' ? $title . ' · ' : '') ?>Cass Bookkeeping</title>
<link rel="icon" href="<?= e(asset('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('bokslut.css')) ?>">
<meta name="csrf-token" content="<?= e(App\Core\Csrf::token()) ?>">
</head>
<body<?= $adminMode ? ' class="admin-mode"' : '' ?>>
<div class="shell">
  <aside class="sidebar">
    <a class="brand" href="<?= e(url($tenant && !$adminMode ? Tenant::homePath() : '/')) ?>">
      <span class="brand-mark"><svg viewBox="0 0 32 32" aria-hidden="true"><defs><linearGradient id="bg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#7dd3fc"/><stop offset="1" stop-color="#a78bfa"/></linearGradient></defs><rect x="3" y="3" width="26" height="26" rx="8" fill="url(#bg)"/><path d="M10 21V11h7a4 4 0 0 1 0 8h-7M15 19l4 4" stroke="#0f172a" stroke-width="2.4" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
      <span class="brand-text">Cass<strong>Bookkeeping</strong></span>
    </a>
    <?php if ($adminMode): ?>
    <nav class="nav">
      <div class="nav-label"><?= e(t('nav.platform')) ?></div>
      <a class="nav-item<?= $path === '/admin' ? ' active' : '' ?>" href="<?= e(url('admin')) ?>"><i class="ico ico-home"></i><?= e(t('admin.nav_overview')) ?></a>
      <a class="nav-item<?= $active('/admin/clients') ?>" href="<?= e(url('admin/clients')) ?>"><i class="ico ico-crown"></i><?= e(t('admin.nav_clients')) ?></a>
      <a class="nav-item<?= $active('/admin/companies') ?>" href="<?= e(url('admin/companies')) ?>"><i class="ico ico-building"></i><?= e(t('admin.nav_companies')) ?></a>
      <a class="nav-item<?= $active('/admin/users') ?>" href="<?= e(url('admin/users')) ?>"><i class="ico ico-users"></i><?= e(t('admin.nav_users')) ?></a>
      <div class="nav-label"><?= e(t('nav.operations')) ?></div>
      <a class="nav-item<?= $active('/admin/activity') ?>" href="<?= e(url('admin/activity')) ?>"><i class="ico ico-pulse"></i><?= e(t('admin.nav_activity')) ?></a>
      <a class="nav-item<?= $active('/admin/system') ?>" href="<?= e(url('admin/system')) ?>"><i class="ico ico-server"></i><?= e(t('admin.nav_system')) ?></a>
    </nav>
    <nav class="nav nav-admin">
      <a class="nav-item nav-back" href="<?= e(url($tenant ? '/' : 'companies')) ?>"><i class="ico ico-back"></i><span><?= e(t('nav.exit_admin')) ?><?php if ($tenant): ?><small><?= e($tenant['name']) ?></small><?php endif; ?></span></a>
    </nav>
    <?php elseif ($tenant): ?>
    <?php $modBk = Tenant::hasModule('bookkeeping'); $modInv = Tenant::hasModule('invoicing'); ?>
    <nav class="nav">
      <?php if ($modBk): ?>
      <div class="nav-label"><?= e(t('nav.bookkeeping')) ?></div>
      <a class="nav-item<?= $active('/') ?>" href="<?= e(url('/')) ?>"><i class="ico ico-home"></i><?= e(t('nav.dashboard')) ?></a>
      <a class="nav-item<?= $active('/vouchers') ?>" href="<?= e(url('vouchers')) ?>"><i class="ico ico-doc"></i><?= e(t('nav.vouchers')) ?><?php if ($draftCount): ?><span class="pill"><?= $draftCount ?></span><?php endif; ?></a>
      <a class="nav-item<?= $active('/supplier-invoices') ?>" href="<?= e(url('supplier-invoices')) ?>"><i class="ico ico-doc"></i><?= e(t('nav.supplier_invoices')) ?><?php if ($sinvOverdue): ?><span class="pill" style="background: linear-gradient(135deg, #ef4444, #dc2626)" title="<?= e(t('sinv.f_overdue')) ?>"><?= $sinvOverdue ?></span><?php endif; ?></a>
      <a class="nav-item<?= $active('/unmatched') ?>" href="<?= e(url('unmatched')) ?>"><i class="ico ico-swap"></i><?= e(t('nav.unmatched')) ?><?php if ($unmatchedCount): ?><span class="pill"><?= $unmatchedCount ?></span><?php endif; ?></a>
      <a class="nav-item<?= $active('/statements') ?>" href="<?= e(url('statements')) ?>"><i class="ico ico-swap"></i><?= e(t('nav.statements')) ?></a>
      <a class="nav-item<?= $active('/accounts') ?>" href="<?= e(url('accounts')) ?>"><i class="ico ico-list"></i><?= e(t('nav.accounts')) ?></a>
      <a class="nav-item<?= $active('/years') ?>" href="<?= e(url('years')) ?>"><i class="ico ico-cal"></i><?= e(t('nav.years')) ?></a>
      <a class="nav-item<?= $active('/bokslut') ?>" href="<?= e(url('bokslut')) ?>"><i class="ico ico-shield"></i><?= e(t('nav.bokslut')) ?></a>
      <?php endif; ?>
      <?php if ($modInv): ?>
      <div class="nav-label"><?= e(t('nav.invoicing')) ?></div>
      <a class="nav-item<?= $active('/invoices') && !str_starts_with($path, '/invoices/settings') ? ' active' : '' ?>" href="<?= e(url('invoices')) ?>"><i class="ico ico-doc"></i><?= e(t('nav.invoices')) ?></a>
      <a class="nav-item<?= $active('/customers') ?>" href="<?= e(url('customers')) ?>"><i class="ico ico-users"></i><?= e(t('nav.customers')) ?></a>
      <a class="nav-item<?= $active('/products') ?>" href="<?= e(url('products')) ?>"><i class="ico ico-list"></i><?= e(t('nav.products')) ?></a>
      <?php if (App\Core\Tenant::isOwner()): ?><a class="nav-item<?= $active('/invoices/settings') ?>" href="<?= e(url('invoices/settings')) ?>"><i class="ico ico-building"></i><?= e(t('nav.invoice_settings')) ?></a><?php endif; ?>
      <?php endif; ?>
      <?php if ($modBk): ?>
      <div class="nav-label"><?= e(t('nav.reports')) ?></div>
      <a class="nav-item<?= $active('/reports/vat') ?>" href="<?= e(url('reports/vat')) ?>"><i class="ico ico-pct"></i><?= e(t('nav.vat')) ?></a>
      <a class="nav-item<?= $path === '/reports' || (str_starts_with($path, '/reports/') && !str_starts_with($path, '/reports/vat')) ? ' active' : '' ?>" href="<?= e(url('reports')) ?>"><i class="ico ico-chart"></i><?= e(t('nav.reports_all')) ?></a>
      <a class="nav-item<?= $active('/sie') ?>" href="<?= e(url('sie')) ?>"><i class="ico ico-swap"></i><?= e(t('nav.sie')) ?></a>
      <?php endif; ?>
      <div class="nav-label"><?= e(t('nav.company')) ?></div>
      <a class="nav-item<?= $path === '/company' ? ' active' : '' ?>" href="<?= e(url('company')) ?>"><i class="ico ico-building"></i><?= e(t('nav.company_info')) ?></a>
      <a class="nav-item<?= $active('/company/members') ?>" href="<?= e(url('company/members')) ?>"><i class="ico ico-users"></i><?= e(t('nav.members')) ?></a>
      <?php if ($modBk && App\Core\Tenant::isOwner()): ?><a class="nav-item<?= $active('/company/api') ?>" href="<?= e(url('company/api')) ?>"><i class="ico ico-plug"></i><?= e(t('nav.api')) ?></a><?php endif; ?>
      <?php if (App\Core\Tenant::isOwner()): ?><a class="nav-item<?= $active('/company/reminders') ?>" href="<?= e(url('company/reminders')) ?>"><i class="ico ico-cal"></i><?= e(t('nav.reminders')) ?></a><?php endif; ?>
      <a class="nav-item<?= $active('/company/audit') ?>" href="<?= e(url('company/audit')) ?>"><i class="ico ico-shield"></i><?= e(t('nav.audit')) ?></a>
    </nav>
    <?php endif; ?>
    <?php $myClients = $user && !$adminMode ? App\Services\ClientService::forUser((int) $user['id']) : []; ?>
    <?php if (!$adminMode): ?>
    <nav class="nav<?= $tenant ? ' nav-admin' : '' ?>">
      <?php if (!$tenant): ?><a class="nav-item<?= $active('/companies') ?>" href="<?= e(url('companies')) ?>"><i class="ico ico-building"></i><?= e(t('nav.switch_company')) ?></a><?php endif; ?>
      <?php foreach ($myClients as $mc): ?>
        <a class="nav-item<?= $path === '/clients/' . $mc['id'] ? ' active' : '' ?>" href="<?= e(url('clients/' . $mc['id'])) ?>"><i class="ico ico-users"></i><?= e($mc['name']) ?></a>
      <?php endforeach; ?>
    </nav>
 <?php endif; ?>
    <?php if ($user && $user['is_super_admin'] && !$adminMode): ?>
    <nav class="nav nav-admin">
      <a class="nav-item" href="<?= e(url('admin')) ?>"><i class="ico ico-crown"></i><?= e(t('nav.admin')) ?></a>
    </nav>
    <?php endif; ?>
    <div class="sidebar-foot">
      <form method="post" action="<?= e(url('locale')) ?>" class="lang-switch">
        <?= csrf_field() ?>
        <button name="locale" value="sv" class="<?= I18n::locale() === 'sv' ? 'on' : '' ?>">SV</button>
        <button name="locale" value="en" class="<?= I18n::locale() === 'en' ? 'on' : '' ?>">EN</button>
      </form>
      <?php if ($user): ?><form method="post" action="<?= e(url('logout')) ?>" class="side-logout"><?= csrf_field() ?><span class="avatar"><?= e(mb_strtoupper(mb_substr($user['name'] ?? '?', 0, 1))) ?></span><span class="side-user"><?= e($user['name'] ?? '') ?></span><button class="btn btn-ghost btn-sm"><?= e(t('auth.logout')) ?></button></form><?php endif; ?>
    </div>
  </aside>
  <div class="nav-backdrop" data-nav-close></div>

  <div class="main">
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" class="nav-toggle" data-nav-toggle aria-label="<?= e(t('nav.menu')) ?>" aria-expanded="false"><span></span><span></span><span></span></button>
        <?php if ($adminMode): ?>
        <span class="admin-chip"><span class="admin-chip-mark"><i class="ico ico-crown"></i></span><span><strong><?= e(t('nav.admin')) ?></strong><small><?= e(t('admin.chip_sub')) ?></small></span></span>
        <?php elseif ($tenant): ?>
        <a class="company-chip" href="<?= e(url('companies')) ?>" title="<?= e(t('nav.switch_company')) ?>">
          <span class="avatar avatar-co"><?= e(mb_strtoupper(mb_substr($tenant['name'], 0, 1))) ?></span>
          <span><strong><?= e($tenant['name']) ?><?php if (!empty($tenant['is_test'])): ?> <span class="badge badge-test">TEST</span><?php endif; ?></strong><small><?= $tenant['org_nr'] !== '' ? e($tenant['org_nr']) . ' · ' : '' ?><?= e(t('role.' . Tenant::role())) ?></small></span>
          <i class="ico ico-chevron"></i>
        </a>
        <?php if ($years && !$adminMode && Tenant::hasModule('bookkeeping')): ?>
        <form method="post" action="<?= e(url('year/select')) ?>" class="year-select">
          <?= csrf_field() ?>
          <label><?= e(t('years.fiscal_year')) ?></label>
          <select name="year_id" onchange="this.form.submit()">
            <?php foreach ($years as $y): ?>
              <option value="<?= (int) $y['id'] ?>" <?= (int) $y['id'] === $curYearId ? 'selected' : '' ?>><?= e(substr($y['start_date'], 0, 7) === substr($y['start_date'], 0, 4) . '-01' && substr($y['end_date'], 5) === '12-31' && substr($y['start_date'], 0, 4) === substr($y['end_date'], 0, 4) ? substr($y['start_date'], 0, 4) : $y['start_date'] . ' – ' . $y['end_date']) ?><?= $y['status'] === 'closed' ? ' 🔒' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </form>
        <?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="topbar-right">
        <?php if ($tenant && !$adminMode && Tenant::canWrite() && Tenant::hasModule('bookkeeping')): ?>
          <a class="btn btn-primary btn-new" href="<?= e(url('vouchers/new')) ?>" title="<?= e(t('vouchers.new')) ?>"><i class="ico ico-plus"></i><span><?= e(t('vouchers.new')) ?></span></a>
        <?php endif; ?>
        <?php if ($tenant && !$adminMode): ?><button type="button" class="help-btn" data-help aria-label="<?= e(t('tour.help')) ?>" title="<?= e(t('tour.help')) ?>">?</button>
        <div class="help-menu" data-help-menu hidden>
          <?php if ($tourSteps): ?><button type="button" data-tour-start>🧭 <?= e(t('tour.replay')) ?></button><?php endif; ?>
          <button type="button" data-welcome-open>👋 <?= e(t('welcome.show')) ?></button>
        </div><?php endif; ?>
        <div class="user-menu">
          <span class="avatar user-avatar"><?= e(mb_strtoupper(mb_substr($user['name'] ?? '?', 0, 1))) ?></span>
          <span class="user-name"><?= e($user['name'] ?? '') ?></span>
          <form method="post" action="<?= e(url('logout')) ?>" class="top-logout"><?= csrf_field() ?><button class="btn btn-ghost btn-sm" title="<?= e(t('auth.logout')) ?>"><?= e(t('auth.logout')) ?></button></form>
        </div>
      </div>
    </header>
    <main class="content">
      <?php if (!$adminMode && Tenant::has() && !empty(Tenant::current()['is_test'])): ?><div class="test-banner"><span class="badge badge-test">TEST</span> <?= e(t('company.test_banner')) ?></div><?php endif; ?>
      <?php foreach (Flash::pull() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?><button class="flash-x" onclick="this.parentNode.remove()">×</button></div>
      <?php endforeach; ?>
      <?= $content ?>
    </main>
  </div>
</div>
<?php if ($tenant && !$adminMode): ?>
<dialog id="welcome-dialog" class="dialog welcome"<?= $showWelcome ? ' data-auto' : '' ?>>
  <div class="welcome-hero">
    <div class="welcome-mark">✨</div>
    <h2><?= e(t('welcome.title')) ?></h2>
    <p><?= e(t('welcome.lead')) ?></p>
  </div>
  <div class="welcome-grid">
    <?php foreach ([['🧾', 'vouchers'], ['📷', 'ai'], ['%', 'vat'], ['📊', 'reports'], ['⇄', 'sie'], ['🔌', 'api'], ['🏢', 'companies'], ['🧪', 'test']] as [$ico, $k]): if (!Tenant::hasModule('bookkeeping') && !in_array($k, ['companies', 'test'], true)) { continue; } ?>
      <div class="welcome-item"><span class="welcome-ico"><?= $ico ?></span><div><strong><?= e(t('welcome.' . $k . '.t')) ?></strong><span><?= e(t('welcome.' . $k . '.d')) ?></span></div></div>
    <?php endforeach; ?>
  </div>
  <div class="welcome-foot">
    <label class="check"><input type="checkbox" data-welcome-hide<?= !empty($onb['welcome_hidden']) ? ' checked' : '' ?>><span><?= e(t('welcome.dont_show')) ?></span></label>
    <div class="welcome-actions">
      <?php if ($tourSteps): ?><button type="button" class="btn btn-ghost" data-welcome-tour><?= e(t('welcome.tour')) ?></button><?php endif; ?>
      <button type="button" class="btn btn-primary" data-welcome-close autofocus><?= e(t('welcome.start')) ?></button>
    </div>
  </div>
</dialog>
<?php if (\App\Services\ReceiptAiService::enabled() && Tenant::hasModule('bookkeeping')): ?>
<button type="button" class="ai-fab" data-ai-open aria-controls="ai-panel" aria-expanded="false"><span class="ai-spark">✦</span><span class="ai-fab-label"><?= e(t('assistant.open')) ?></span></button>
<aside class="ai-panel" id="ai-panel" hidden aria-label="<?= e(t('assistant.title')) ?>" data-tenant="<?= (int) Tenant::id() ?>"
  data-labels="<?= e(json_encode(['hello' => t('assistant.hello', ['company' => Tenant::current()['name']]), 'thinking' => t('assistant.thinking'), 'error' => t('assistant.error'), 'proposal' => t('assistant.proposal'), 'fill' => t('assistant.fill'), 'filled' => t('assistant.filled'), 'fill_hint' => t('assistant.fill_hint'), 'participants' => t('editor.rep_participants'), 'purpose' => t('editor.rep_purpose'), 'missing' => t('assistant.missing'), 'opening_proposal' => t('assistant.opening_proposal'), 'apply_opening' => t('assistant.apply_opening'), 'opening_applied' => t('assistant.opening_applied'), 'opening_hint' => t('assistant.opening_hint'), 'ib_current' => t('assistant.ib_current'), 'ib_new' => t('assistant.ib_new'), 'history' => t('assistant.history'), 'back' => t('assistant.back'), 'history_empty' => t('assistant.history_empty'), 'questions' => t('assistant.questions'), 'question' => t('assistant.question'), 'delete' => t('assistant.delete'), 'delete_confirm' => t('assistant.delete_confirm'), 'suggest' => [t('assistant.s2'), t('assistant.s5'), t('assistant.s1'), t('assistant.s3'), t('assistant.s4')]], JSON_UNESCAPED_UNICODE)) ?>">
  <header class="ai-head">
    <span class="ai-avatar">✦</span>
    <div class="ai-head-text"><strong><?= e(t('assistant.title')) ?></strong><span><?= e(Tenant::current()['name']) ?></span></div>
    <button type="button" class="ai-icon-btn ai-icon-hist" data-ai-history title="<?= e(t('assistant.history')) ?>" aria-label="<?= e(t('assistant.history')) ?>">☰</button>
    <button type="button" class="ai-icon-btn" data-ai-new title="<?= e(t('assistant.new')) ?>" aria-label="<?= e(t('assistant.new')) ?>">↺</button>
    <button type="button" class="ai-icon-btn" data-ai-close title="<?= e(t('assistant.close')) ?>" aria-label="<?= e(t('assistant.close')) ?>">×</button>
  </header>
  <div class="ai-log" data-ai-log aria-live="polite"></div>
  <form class="ai-form" data-ai-form>
    <textarea rows="1" name="message" placeholder="<?= e(t('assistant.placeholder')) ?>" aria-label="<?= e(t('assistant.placeholder')) ?>"></textarea>
    <button type="submit" class="ai-send" title="<?= e(t('assistant.send')) ?>" aria-label="<?= e(t('assistant.send')) ?>">➤</button>
  </form>
  <p class="ai-foot"><?= e(t('assistant.foot')) ?></p>
</aside>
<?php endif; ?>
<script type="application/json" id="tour-data"><?= json_encode(['page' => $tourPage, 'steps' => $tourSteps, 'done' => !empty($onb['tours'][$tourPage ?? '']), 'labels' => ['next' => t('tour.next'), 'skip' => t('tour.skip'), 'done' => t('tour.done'), 'back' => t('tour.back')]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
<script>window.BK = { base: <?= json_encode(rtrim(url(''), '/')) ?>, locale: <?= json_encode(I18n::locale()) ?>, csrf: <?= json_encode(App\Core\Csrf::token()) ?> };</script>
<script src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
