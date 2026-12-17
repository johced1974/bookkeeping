<?php
declare(strict_types=1);

use App\Controllers\AccountController as Acc;
use App\Controllers\AdminController as Admin;
use App\Controllers\ApiController as Api;
use App\Controllers\AuthController as AuthC;
use App\Controllers\ClientController as Cl;
use App\Controllers\CompanyController as Co;
use App\Controllers\DashboardController as Dash;
use App\Controllers\InvoiceController as Inv;
use App\Controllers\ReportController as Rep;
use App\Controllers\SieController as Sie;
use App\Controllers\VoucherController as V;
use App\Controllers\YearController as Y;
use App\Core\Router;

$r = new Router();

$r->get('/login', [AuthC::class, 'loginPage']);
$r->get('/login/auth0', [AuthC::class, 'auth0Redirect']);
$r->get('/callback', [AuthC::class, 'callback']);
$r->post('/login/dev', [AuthC::class, 'devLogin']);
$r->post('/logout', [AuthC::class, 'logout']);
$r->post('/locale', [AuthC::class, 'setLocale']);

$r->get('/', [Dash::class, 'index']);
$r->post('/year/select', [Dash::class, 'selectYear']);

$r->get('/companies', [Co::class, 'list']);
$r->post('/companies/switch', [Co::class, 'switch']);
$r->get('/companies/new', [Co::class, 'create']);
$r->post('/companies', [Co::class, 'store']);
$r->get('/clients/{id}', [Cl::class, 'show']);
$r->post('/clients/{id}/invite', [Cl::class, 'invite']);
$r->post('/clients/{id}/users/{uid}/remove', [Cl::class, 'removeUser']);
$r->get('/company', [Co::class, 'edit']);
$r->post('/company', [Co::class, 'update']);
$r->post('/company/delete-test', [Co::class, 'deleteTest']);
$r->get('/company/members', [Co::class, 'members']);
$r->post('/company/members', [Co::class, 'invite']);
$r->post('/company/members/{id}/role', [Co::class, 'role']);
$r->post('/company/members/{id}/remove', [Co::class, 'remove']);
$r->get('/company/audit', [Co::class, 'audit']);
$r->get('/company/reminders', [\App\Controllers\ReminderController::class, 'settings']);
$r->post('/company/reminders', [\App\Controllers\ReminderController::class, 'save']);
$r->post('/deadlines/done', [\App\Controllers\ReminderController::class, 'done']);
$r->get('/cron/reminders', [\App\Controllers\ReminderController::class, 'cron']);

$r->get('/years', [Y::class, 'index']);
$r->post('/years', [Y::class, 'store']);
$r->post('/years/next', [Y::class, 'next']);
$r->post('/years/{id}/lock', [Y::class, 'lock']);
$r->post('/years/{id}/close', [Y::class, 'close']);
$r->post('/years/{id}/carry-over', [Y::class, 'carryOver']);
$r->get('/years/{id}/opening', [Y::class, 'opening']);
$r->post('/years/{id}/opening', [Y::class, 'saveOpening']);

$r->get('/bokslut', [\App\Controllers\BokslutController::class, 'index']);
$r->post('/bokslut/create', [\App\Controllers\BokslutController::class, 'create']);
$r->post('/bokslut/save', [\App\Controllers\BokslutController::class, 'save']);
$r->post('/bokslut/fix-ib', [\App\Controllers\BokslutController::class, 'fixIb']);
$r->get('/bokslut/opening', [\App\Controllers\BokslutController::class, 'opening']);
$r->post('/bokslut/opening', [\App\Controllers\BokslutController::class, 'applyOpening']);
$r->post('/bokslut/voucher', [\App\Controllers\BokslutController::class, 'voucher']);
$r->post('/bokslut/close', [\App\Controllers\BokslutController::class, 'close']);
$r->get('/bokslut/tax', [\App\Controllers\BokslutController::class, 'tax']);
$r->get('/bokslut/sru', [\App\Controllers\BokslutController::class, 'sru']);
$r->get('/bokslut/report', [\App\Controllers\BokslutController::class, 'report']);
$r->get('/bokslut/report/print', [\App\Controllers\BokslutController::class, 'print']);
$r->get('/bokslut/archive', [\App\Controllers\BokslutController::class, 'archive']);
$r->post('/bokslut/archive', [\App\Controllers\BokslutController::class, 'upload']);
$r->post('/bokslut/archive/{id}/read', [\App\Controllers\BokslutController::class, 'read']);
$r->post('/bokslut/archive/{id}/accept', [\App\Controllers\BokslutController::class, 'acceptDoc']);
$r->post('/bokslut/archive/{id}/delete', [\App\Controllers\BokslutController::class, 'deleteDoc']);
$r->get('/bokslut/archive/{id}/file', [\App\Controllers\BokslutController::class, 'file']);

$r->get('/accounts', [Acc::class, 'index']);
$r->post('/accounts', [Acc::class, 'save']);
$r->post('/accounts/import-bas', [Acc::class, 'importBas']);
$r->post('/api/accounts', [Acc::class, 'apiCreate']);

$r->get('/vouchers', [V::class, 'index']);
$r->get('/vouchers/new', [V::class, 'create']);
$r->get('/vouchers/{id}', [V::class, 'edit']);
$r->post('/vouchers/{id}/delete', [V::class, 'delete']);
$r->post('/vouchers/{id}/reverse', [V::class, 'reverse']);
$r->post('/vouchers/{id}/copy', [V::class, 'copy']);
$r->post('/api/vouchers', [V::class, 'apiCreate']);
$r->post('/api/vouchers/{id}', [V::class, 'apiSave']);
$r->post('/api/vouchers/{id}/post', [V::class, 'apiPost']);
$r->post('/api/vouchers/{id}/attachments', [V::class, 'upload']);
$r->post('/api/attachments/{id}/suggest', [V::class, 'aiSuggest']);
$r->post('/api/ai/instruct', [V::class, 'aiInstruct']);
$r->post('/api/assistant', [\App\Controllers\AssistantController::class, 'chat']);
$r->post('/api/assistant/apply', [\App\Controllers\AssistantController::class, 'apply']);
$r->post('/api/assistant/apply-opening', [\App\Controllers\AssistantController::class, 'applyOpening']);
$r->get('/api/assistant/conversations', [\App\Controllers\AssistantController::class, 'conversations']);
$r->get('/api/assistant/conversations/{id}', [\App\Controllers\AssistantController::class, 'conversation']);
$r->post('/api/assistant/conversations/{id}/delete', [\App\Controllers\AssistantController::class, 'deleteConversation']);
$r->post('/api/assistant/conversations/{id}/applied', [\App\Controllers\AssistantController::class, 'markApplied']);
$r->post('/api/onboarding', [\App\Controllers\OnboardingController::class, 'save']);
$r->get('/attachments/{id}', [V::class, 'attachment']);
$r->post('/api/attachments/{id}/delete', [V::class, 'deleteAttachment']);

$r->get('/reports', [Rep::class, 'index']);
$r->get('/reports/vat', [Rep::class, 'vat']);
$r->get('/reports/vat/file', [Rep::class, 'vatFile']);
$r->post('/reports/vat/settle', [Rep::class, 'settleVat']);
$r->get('/reports/trial-balance', [Rep::class, 'trialBalance']);
$r->get('/reports/ledger', [Rep::class, 'ledger']);
$r->get('/reports/journal', [Rep::class, 'journal']);
$r->get('/reports/income', [Rep::class, 'income']);
$r->get('/reports/balance', [Rep::class, 'balance']);

$r->get('/supplier-invoices', [\App\Controllers\SupplierInvoiceController::class, 'index']);
$r->post('/supplier-invoices/{id}/pay', [\App\Controllers\SupplierInvoiceController::class, 'pay']);
$r->post('/supplier-invoices/{id}/undo', [\App\Controllers\SupplierInvoiceController::class, 'undo']);

$r->get('/unmatched', [\App\Controllers\PaymentLinkController::class, 'unmatched']);
$r->get('/api/links/candidates', [\App\Controllers\PaymentLinkController::class, 'candidates']);
$r->post('/links', [\App\Controllers\PaymentLinkController::class, 'link']);
$r->post('/links/{id}/delete', [\App\Controllers\PaymentLinkController::class, 'unlink']);

$r->get('/statements', [\App\Controllers\StatementController::class, 'index']);
$r->post('/statements', [\App\Controllers\StatementController::class, 'upload']);
$r->post('/statements/confirm', [\App\Controllers\StatementController::class, 'confirm']);
$r->get('/statements/{id}', [\App\Controllers\StatementController::class, 'show']);
$r->post('/statements/{id}/act', [\App\Controllers\StatementController::class, 'act']);
$r->post('/statements/{id}/ai', [\App\Controllers\StatementController::class, 'ai']);
$r->post('/statements/{id}/delete', [\App\Controllers\StatementController::class, 'delete']);
$r->get('/statements/{id}/file', [\App\Controllers\StatementController::class, 'file']);

$r->get('/sie', [Sie::class, 'index']);
$r->get('/sie/export', [Sie::class, 'export']);
$r->post('/sie/preview', [Sie::class, 'preview']);
$r->post('/sie/import', [Sie::class, 'import']);
$r->post('/sie/cancel', [Sie::class, 'cancel']);

// Invoicing (kundfakturor, kunder, produkter)
$r->get('/invoices', [Inv::class, 'index']);
$r->get('/invoices/new', [Inv::class, 'create']);
$r->get('/invoices/settings', [Inv::class, 'settings']);
$r->post('/invoices/settings', [Inv::class, 'saveSettings']);
$r->get('/invoices/{id}', [Inv::class, 'show']);
$r->get('/invoices/{id}/pdf', [Inv::class, 'pdf']);
$r->get('/invoices/{id}/preview', [Inv::class, 'preview']);
$r->post('/invoices/{id}/issue', [Inv::class, 'issue']);
$r->post('/invoices/{id}/delete', [Inv::class, 'delete']);
$r->post('/invoices/{id}/payment', [Inv::class, 'payment']);
$r->post('/invoices/{id}/credit', [Inv::class, 'credit']);
$r->post('/invoices/{id}/email', [Inv::class, 'email']);
$r->post('/invoices/{id}/mark-sent', [Inv::class, 'markSent']);
$r->post('/api/invoices', [Inv::class, 'apiCreate']);
$r->post('/api/invoices/{id}', [Inv::class, 'apiSave']);
// Customer's personal invoice link (no login; views and downloads are logged)
$r->get('/i/{token}', [\App\Controllers\PublicInvoiceController::class, 'show']);
$r->get('/i/{token}/pdf', [\App\Controllers\PublicInvoiceController::class, 'pdf']);
$r->get('/i/{token}/p.gif', [\App\Controllers\PublicInvoiceController::class, 'pixel']);
$r->get('/customers', [Inv::class, 'customers']);
$r->post('/customers', [Inv::class, 'saveCustomer']);
$r->post('/api/customers', [Inv::class, 'apiCustomer']);
$r->get('/products', [Inv::class, 'products']);
$r->post('/products', [Inv::class, 'saveProduct']);
$r->post('/api/products', [Inv::class, 'apiProduct']);

$r->get('/company/api', [Api::class, 'keys']);
$r->post('/company/api', [Api::class, 'createKey']);
$r->post('/company/api/{id}/revoke', [Api::class, 'revokeKey']);

// External REST API (Bearer API key, no CSRF)
$r->get('/api/v1/company', [Api::class, 'company']);
$r->get('/api/v1/accounts', [Api::class, 'accounts']);
$r->post('/api/v1/vouchers', [Api::class, 'createVoucher']);
$r->get('/api/v1/vouchers', [Api::class, 'findVoucher']);
$r->get('/api/v1/vouchers/{id}', [Api::class, 'getVoucher']);
$r->post('/api/v1/invoices', [Api::class, 'createInvoice']);
$r->get('/api/v1/invoices', [Api::class, 'findInvoice']);
$r->get('/api/v1/invoices/{id}', [Api::class, 'getInvoice']);

$r->get('/admin', [Admin::class, 'index']);
$r->get('/admin/clients', [Admin::class, 'clients']);
$r->get('/admin/companies', [Admin::class, 'companies']);
$r->get('/admin/users', [Admin::class, 'users']);
$r->get('/admin/activity', [Admin::class, 'activity']);
$r->get('/admin/system', [Admin::class, 'system']);
$r->post('/admin/tenants', [Admin::class, 'createTenant']);
$r->post('/admin/clients', [Admin::class, 'createClient']);
$r->post('/admin/clients/{id}/status', [Admin::class, 'clientStatus']);
$r->post('/admin/tenants/{id}/status', [Admin::class, 'tenantStatus']);
$r->post('/admin/tenants/{id}/enter', [Admin::class, 'enterTenant']);
$r->post('/admin/tenants/{id}/modules', [Admin::class, 'tenantModule']);
$r->post('/admin/users/{id}/toggle-admin', [Admin::class, 'toggleAdmin']);
$r->post('/admin/users/{id}/toggle-active', [Admin::class, 'toggleActive']);
$r->post('/admin/migrate', [Admin::class, 'migrate']);
$r->get('/install', [Admin::class, 'install']);

return $r;
