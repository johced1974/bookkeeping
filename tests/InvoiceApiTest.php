<?php
declare(strict_types=1);

use App\Controllers\ApiController;
use App\Core\Db;
use App\Core\Request;
use App\Services\ApiKeyService;
use App\Services\CustomerService;
use App\Services\InvoiceApiService;
use App\Services\InvoiceService;
use App\Services\WebhookService;

function api_setup(): array
{
    $t = make_company();
    $k = ApiKeyService::create($t, 'CRM', true, 'A', true, 'https://example.com/hook');
    return [$t, $k];
}

function api_call(string $method, string $action, string $key, array $body = [], array $query = [], array $params = []): array
{
    $r = new Request($method, '/api/v1/invoices', $query, $body, [], ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
    $r->params = $params;
    $res = (new ApiController())->$action($r);
    return [$res->status, json_decode($res->body, true)];
}

function api_invoice(array $over = []): array
{
    return $over + [
        'source' => 'crm', 'external_id' => 'job-1', 'invoice_date' => '2026-06-01', 'payment_terms' => 14, 'expected_total' => 995,
        'customer' => ['external_id' => '77', 'name' => 'Andersson', 'address_line1' => 'Gatan 1', 'city' => 'Motala'],
        'rows' => [['description' => 'Spindelsanering', 'price_incl_vat' => 995, 'vat_rate' => 25, 'account' => 3040]],
    ];
}

test('invoice API: creates customer, issues, books on the given account and never twice', function () {
    [$t, $k] = api_setup();
    [$code, $o] = api_call('POST', 'createInvoice', $k['key'], api_invoice());
    assert_eq(201, $code);
    assert_eq(['issued', '995.00', '199.00', '2026-06-15', 'Andersson'], [$o['status'], $o['total'], $o['vat'], $o['due_date'], $o['customer']['name']]);
    assert_true(str_contains($o['public_url'], '/i/'));
    $inv = InvoiceService::find($t, $o['id']);
    assert_eq([1510 => 99500, 2611 => -19900, 3040 => -79600], inv_rows((int) $inv['voucher_id']));
    [$code, $again] = api_call('POST', 'createInvoice', $k['key'], api_invoice());
    assert_eq([200, $o['id'], true], [$code, $again['id'], $again['idempotent_replay']]);
    assert_eq(1, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_invoices'));
    assert_eq($o['id'], api_call('GET', 'findInvoice', $k['key'], [], ['source' => 'crm', 'external_id' => 'job-1'])[1]['id']);
    assert_eq($o['id'], api_call('GET', 'getInvoice', $k['key'], [], [], ['id' => (string) $o['id']])[1]['id']);
});

test('invoice API: a credit invoice keeps the account of the original', function () {
    [$t, $k] = api_setup();
    $id = api_call('POST', 'createInvoice', $k['key'], api_invoice())[1]['id'];
    $credit = InvoiceService::find($t, InvoiceService::createCredit($t, $id));
    assert_eq(3040, (int) $credit['rows'][0]['account_number']);
});

test('invoice API: customer matched by external id, then org number, else created', function () {
    [$t] = api_setup();
    $org = CustomerService::save($t, ['name' => 'Bolaget AB', 'org_nr' => '556677-8899', 'email' => 'old@example.com']);
    $a = InvoiceApiService::resolveCustomer($t, ['external_id' => '1', 'org_nr' => '165566778899', 'name' => 'Annat namn', 'email' => 'new@example.com', 'city' => 'Motala'], 'crm');
    assert_eq($org, $a, 'same org number');
    $c = CustomerService::find($t, $org);
    assert_eq(['Bolaget AB', 'old@example.com', 'Motala', '1'], [$c['name'], $c['email'], $c['city'], $c['external_id']], 'only empty details filled in');
    assert_eq($org, InvoiceApiService::resolveCustomer($t, ['external_id' => '1', 'email' => 'new@example.com'], 'crm'));
    $c = CustomerService::find($t, $org);
    assert_eq(['new@example.com', 'Bolaget AB', 1], [$c['email'], $c['name'], (int) $c['is_active']], 'linked customer is updated, the rest kept');
    $b = InvoiceApiService::resolveCustomer($t, ['external_id' => '2', 'name' => 'Ny'], 'crm');
    assert_true($b !== $org);
    assert_true(InvoiceApiService::resolveCustomer($t, ['external_id' => '2', 'name' => 'Ny'], 'annat') !== $b, 'ids belong to one system');
    assert_throws('api.inv_customer_id', fn () => InvoiceApiService::resolveCustomer($t, ['name' => 'Okänd'], 'crm'));
});

test('invoice API: refused calls leave nothing behind', function () {
    [$t, $k] = api_setup();
    assert_throws('api.inv_total', fn () => InvoiceApiService::create($t, api_invoice(['expected_total' => 1000])));
    assert_throws('api.inv_external_id', fn () => InvoiceApiService::create($t, api_invoice(['external_id' => ''])));
    assert_throws('error.unknown_account', fn () => InvoiceApiService::create($t, api_invoice(['rows' => [['description' => 'x', 'price' => 1, 'account' => 1930]]])));
    assert_throws('api.inv_price', fn () => InvoiceApiService::create($t, api_invoice(['rows' => [['description' => 'x']]])));
    assert_throws('error.no_year_for_date', fn () => InvoiceApiService::create($t, api_invoice(['invoice_date' => '2031-01-01'])));
    assert_eq([0, 0], [(int) Db::value('SELECT COUNT(*) FROM bookkeeping_invoices'), (int) Db::value('SELECT COUNT(*) FROM bookkeeping_customers')]);
    $plain = ApiKeyService::create($t, 'Voucher key', true);
    assert_throws_any(fn () => api_call('POST', 'createInvoice', $plain['key'], api_invoice()));
    assert_throws('api.webhook_invalid', fn () => ApiKeyService::create($t, 'x', true, 'A', true, 'ftp://example.com'));
});

test('invoice API: draft, and a missing e-mail address does not stop the invoice', function () {
    [$t, $k] = api_setup();
    [, $d] = api_call('POST', 'createInvoice', $k['key'], api_invoice(['issue' => false, 'send' => true]));
    assert_eq(['draft', null, null], [$d['status'], $d['number'], $d['public_url']]);
    [$code, $o] = api_call('POST', 'createInvoice', $k['key'], api_invoice(['external_id' => 'job-2', 'send' => true]));
    assert_eq([201, 'issued', null], [$code, $o['status'], $o['sent_at']]);
    assert_true($o['email_error'] !== '');
});

test('webhook: paid is signed and delivered once, part payment is silent, removal reopens', function () {
    [$t, $k] = api_setup();
    $id = api_call('POST', 'createInvoice', $k['key'], api_invoice())[1]['id'];
    $got = [];
    $post = function ($url, $body, $headers) use (&$got) { $got[] = [$url, $body, $headers]; return 200; };
    InvoiceService::registerPayment($t, $id, '2026-06-10', 50000);
    assert_eq(0, WebhookService::deliverPending(5, $post));
    $pid = InvoiceService::registerPayment($t, $id, '2026-06-12', 49500);
    assert_eq(1, WebhookService::deliverPending(5, $post));
    assert_eq(0, WebhookService::deliverPending(5, $post));
    [$url, $body, $headers] = $got[0];
    $d = json_decode($body, true);
    assert_eq(['https://example.com/hook', 'invoice.paid', 'job-1', 'paid', '2026-06-12'], [$url, $d['event'], $d['invoice']['external_id'], $d['invoice']['status'], $d['invoice']['paid_date']]);
    assert_true(in_array('X-Bookkeeping-Signature: ' . hash_hmac('sha256', $body, hash('sha256', $k['key'])), $headers, true), 'signature');
    InvoiceService::detachPayment($t, $pid);
    WebhookService::deliverPending(5, $post);
    assert_eq('invoice.reopened', json_decode($got[1][1], true)['event']);
});

test('webhook: a credited invoice is never reported as paid', function () {
    [$t, $k] = api_setup();
    $id = api_call('POST', 'createInvoice', $k['key'], api_invoice())[1]['id'];
    InvoiceService::issue($t, InvoiceService::createCredit($t, $id));
    assert_eq(['invoice.credited'], array_column(Db::all('SELECT event FROM bookkeeping_webhook_events'), 'event'));
    assert_eq('credited', InvoiceApiService::out(InvoiceService::find($t, $id))['status']);
});

test('webhook: failed delivery is retried later and a rolled back payment sends nothing', function () {
    [$t, $k] = api_setup();
    $id = api_call('POST', 'createInvoice', $k['key'], api_invoice())[1]['id'];
    try {
        Db::transaction(function () use ($t, $id) {
            InvoiceService::registerPayment($t, $id, '2026-06-12', 99500);
            throw new RuntimeException('x');
        });
    } catch (RuntimeException) {
    }
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_webhook_events'));
    InvoiceService::registerPayment($t, $id, '2026-06-12', 99500);
    assert_eq(0, WebhookService::deliverPending(5, fn () => 500));
    $e = Db::one('SELECT * FROM bookkeeping_webhook_events');
    assert_eq([1, 'HTTP 500', null], [(int) $e['attempts'], $e['last_result'], $e['delivered_at']]);
    assert_eq(0, WebhookService::deliverPending(5, fn () => 200), 'not due yet');
    Db::run('UPDATE bookkeeping_webhook_events SET next_attempt_at = UTC_TIMESTAMP()');
    assert_eq(1, WebhookService::deliverPending(5, fn () => 200));
});
