<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Db;
use App\Core\Money;
use App\Services\FiscalYearService;
use App\Services\OrgNr;
use App\Services\ReportService;
use App\Services\Sie4Service;
use App\Services\TenantService;
use App\Services\VatReportService;
use App\Services\VoucherService;

function make_company(int $year = 2026, string $vatPeriod = 'quarter'): int
{
    $uid = Db::insert('bookkeeping_users', ['auth_subject' => 'test|1', 'email' => 'owner@example.com', 'name' => 'Owner']);
    Auth::actAs(Db::one('SELECT * FROM bookkeeping_users WHERE id = ?', [$uid]));
    return TenantService::create(['name' => 'Testbolaget AB', 'org_nr' => '556677-8899', 'vat_registered' => '1', 'vat_period' => $vatPeriod], $uid, $year);
}

function v(string $date, string $text, array $rows): array
{
    return ['date' => $date, 'series' => 'A', 'description' => $text, 'rows' => array_map(fn ($r) => ['account' => (string) $r[0], 'debit' => $r[1] ?? '', 'credit' => $r[2] ?? ''], $rows)];
}

test('money parsing and formatting', function () {
    assert_eq(123450, Money::parse('1 234,50'));
    assert_eq(123450, Money::parse('1234.5'));
    assert_eq(123450, Money::parse('1.234,50'));
    assert_eq(123450, Money::parse('1,234.50'));
    assert_eq(-1200, Money::parse('-12'));
    assert_eq(null, Money::parse(''));
    assert_throws('error.invalid_amount', fn () => Money::parse('12,345'));
    assert_eq("1\u{00A0}234,50", Money::format(123450));
    assert_eq('-0.05', Money::toDecimal(-5));
});

test('org nr validation', function () {
    assert_eq('556677-8899', OrgNr::normalize('5566778899'));
    assert_eq(null, OrgNr::normalize('556677-8898'));
    assert_eq('SE556677889901', OrgNr::vatNumber('556677-8899'));
});

test('company gets BAS accounts, series and first year', function () {
    $t = make_company();
    assert_true((int) Db::value('SELECT COUNT(*) FROM bookkeeping_accounts WHERE tenant_id = ?', [$t]) > 300, 'BAS imported');
    assert_eq('05', Db::value('SELECT vat_box FROM bookkeeping_accounts WHERE tenant_id = ? AND number = 3041', [$t]));
    $y = FiscalYearService::current($t);
    assert_eq('2026-01-01', $y['start_date']);
    assert_eq('2026-12-31', $y['end_date']);
    assert_throws('error.year_overlap', fn () => FiscalYearService::create($t, '2026-06-01', '2027-05-31'));
    assert_throws('error.year_too_long', fn () => FiscalYearService::create($t, '2027-01-01', '2028-12-31'));
});

test('draft autosave, posting with gapless numbers', function () {
    $t = make_company();
    $id = VoucherService::createDraft($t, v('2026-02-10', '', [[1930, '', '125'], [3001, '', '']]));
    $r = VoucherService::save($t, $id, v('2026-02-10', 'Försäljning', [[1930, '125', ''], [3001, '', '100']]), 1);
    assert_true($r['saved']);
    assert_eq(['error.unbalanced'], $r['errors']);
    assert_throws('error.revision_conflict', fn () => VoucherService::save($t, $id, v('2026-02-10', 'x', []), 1));
    assert_throws('error.unbalanced', fn () => VoucherService::post($t, $id));
    VoucherService::save($t, $id, v('2026-02-10', 'Försäljning', [[1930, '125', ''], [3001, '', '100'], [2611, '', '25']]), 2);
    $p = VoucherService::post($t, $id);
    assert_eq(1, (int) $p['number']);
    $id2 = VoucherService::createDraft($t, v('2026-01-05', 'Hyra', [[5010, '1000', ''], [1930, '', '1000']]));
    assert_eq(2, (int) VoucherService::post($t, $id2)['number']);
    assert_throws('error.delete_posted', fn () => VoucherService::deleteDraft($t, $id2));
});

test('posted voucher edits are audited, unbalanced edits are not saved', function () {
    $t = make_company();
    $id = VoucherService::createPosted($t, v('2026-03-01', 'Inköp', [[5460, '80', ''], [2641, '20', ''], [1930, '', '100']]));
    $v = VoucherService::find($t, $id);
    $r = VoucherService::save($t, $id, v('2026-03-01', 'Inköp', [[5460, '80', ''], [1930, '', '100']]), (int) $v['revision']);
    assert_eq(false, $r['saved']);
    $r = VoucherService::save($t, $id, v('2026-03-02', 'Inköp kontorsmaterial', [[6110, '80', ''], [2641, '20', ''], [1930, '', '100']]), (int) $v['revision']);
    assert_true($r['saved']);
    $log = Db::value('SELECT COUNT(*) FROM bookkeeping_audit_log WHERE entity = \'voucher\' AND entity_id = ? AND action = \'posted_changed\'', [$id]);
    assert_eq(1, (int) $log);
    FiscalYearService::createNext($t);
    assert_throws('error.posted_change_year', fn () => VoucherService::save($t, $id, v('2027-01-02', 'x', [[6110, '80', ''], [1930, '', '80']]), $r['revision']));
});

test('locked periods block changes, reversal works', function () {
    $t = make_company();
    $y = FiscalYearService::current($t);
    $id = VoucherService::createPosted($t, v('2026-01-15', 'Hyra', [[5010, '1000', ''], [1930, '', '1000']]));
    FiscalYearService::lockThrough($t, (int) $y['id'], '2026-03-31');
    assert_throws('error.period_locked', fn () => VoucherService::save($t, $id, v('2026-01-15', 'Hyra jan', [[5010, '1000', ''], [1930, '', '1000']])));
    assert_throws('error.period_locked', fn () => VoucherService::createDraft($t, v('2026-02-01', 'x', [])));
    assert_throws('error.lock_backwards', fn () => FiscalYearService::lockThrough($t, (int) $y['id'], '2026-01-31'));
    $rev = VoucherService::reverse($t, $id, '2026-04-01');
    $rv = VoucherService::find($t, $rev);
    assert_eq(100000, (int) $rv['rows'][1]['debit_ore']);
    $tb = ReportService::trialBalance($t, $y, $y['start_date'], $y['end_date']);
    assert_eq(0, $tb['totals']['closing']);
    assert_eq([], array_filter(array_column($tb['rows'], 'closing')), 'everything reversed');
});

test('VAT report boxes and settlement', function () {
    $t = make_company();
    // Sale 10 000 + 25% VAT
    VoucherService::createPosted($t, v('2026-01-20', 'Faktura 1', [[1510, '12500,40', ''], [3001, '', '10000,32'], [2611, '', '2500,08']]));
    // Sale 12% food 1 000 + 120
    VoucherService::createPosted($t, v('2026-02-02', 'Kassa', [[1930, '1120', ''], [3002, '', '1000'], [2621, '', '120']]));
    // Purchase with 25% VAT
    VoucherService::createPosted($t, v('2026-02-10', 'Inköp', [[5460, '800', ''], [2641, '200,50', ''], [2440, '', '1000,50']]));
    // EU service purchase, reverse charge
    VoucherService::createPosted($t, v('2026-03-05', 'Google Ads', [[5910, '400', ''], [4535, '400', ''], [4598, '', '400'], [2645, '100', ''], [2614, '', '100'], [1930, '', '400']]));
    // Outside the quarter
    VoucherService::createPosted($t, v('2026-04-01', 'Q2', [[1930, '125', ''], [3001, '', '100'], [2611, '', '25']]));
    $r = VatReportService::compute($t, '2026-01-01', '2026-03-31');
    $b = $r['boxes'];
    assert_eq(11000, $b['05'], 'box 05');
    assert_eq(2500, $b['10'], 'box 10');
    assert_eq(120, $b['11'], 'box 11');
    assert_eq(400, $b['21'], 'box 21');
    assert_eq(100, $b['30'], 'box 30');
    assert_eq(300, $b['48'], 'box 48');
    assert_eq(2500 + 120 + 100 - 300, $b['49'], 'box 49');
    $vid = VatReportService::settle($t, '2026-01-01', '2026-03-31', '2026-04-12', true);
    $sv = VoucherService::find($t, $vid);
    $tot = VoucherService::totals($sv['rows']);
    assert_eq(0, $tot['diff']);
    $acc2650 = array_values(array_filter($sv['rows'], fn ($row) => (int) $row['account_number'] === 2650))[0];
    assert_eq(242000, (int) $acc2650['credit_ore']);
    $y = FiscalYearService::current($t);
    assert_eq('2026-03-31', FiscalYearService::find($t, (int) $y['id'])['locked_through']);
    assert_throws('error.vat_already_settled', fn () => VatReportService::settle($t, '2026-01-01', '2026-03-31', '2026-04-12', false));
    // After settlement the quarter still reports the same (settlement voucher has no box accounts but VAT accounts are zeroed)
    $vatQ1After = VatReportService::compute($t, '2026-01-01', '2026-03-31');
    assert_eq(2420, $vatQ1After['boxes']['49']);
});

test('vat periods', function () {
    $y = ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
    assert_eq(4, count(FiscalYearService::vatPeriods($y, 'quarter')));
    assert_eq(12, count(FiscalYearService::vatPeriods($y, 'month')));
    assert_eq(['2026-10-01', '2026-12-31'], FiscalYearService::vatPeriods($y, 'quarter')[3]);
    $broken = ['start_date' => '2026-05-01', 'end_date' => '2027-04-30'];
    assert_eq(['2026-05-01', '2026-06-30'], FiscalYearService::vatPeriods($broken, 'quarter')[0]);
});

test('year carry-over moves result to 2099', function () {
    $t = make_company(2025);
    $y25 = FiscalYearService::current($t);
    FiscalYearService::setOpeningBalances($t, (int) $y25['id'], [1930 => 5000000, 2081 => -2500000, 2091 => -2500000]);
    VoucherService::createPosted($t, v('2025-05-01', 'Försäljning', [[1930, '1000', ''], [3004, '', '1000']]));
    $y26 = FiscalYearService::createNext($t);
    $ib = FiscalYearService::openingBalances($t, $y26);
    assert_eq(5100000, $ib[1930]);
    assert_eq(-100000, $ib[2099]);
    $bs = ReportService::balanceSheet($t, FiscalYearService::find($t, $y26), '2026-12-31');
    assert_eq($bs['totals']['assets'], $bs['totals']['liabilities']);
});

test('SIE4 export and import round-trip', function () {
    $t = make_company();
    $y = FiscalYearService::current($t);
    FiscalYearService::setOpeningBalances($t, (int) $y['id'], [1930 => 100000, 2081 => -100000]);
    VoucherService::createPosted($t, v('2026-02-01', 'Räksmörgås "special"', [[1930, '125', ''], [3001, '', '100'], [2611, '', '25']]));
    $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$t]);
    $sie = Sie4Service::export($tenant, $y);
    assert_true(str_contains($sie, '#SIETYP 4'));
    $parsed = Sie4Service::parse($sie);
    assert_eq('Räksmörgås "special"', $parsed['vouchers'][0]['description']);
    assert_eq('556677-8899', $parsed['orgnr']);
    $uid = Auth::id();
    $t2 = TenantService::create(['name' => 'Kopia AB', 'org_nr' => '556677-8899'], $uid, 2025);
    $sum = Sie4Service::import($t2, $sie);
    assert_eq(1, $sum['vouchers']);
    $y2 = FiscalYearService::forDate($t2, '2026-06-01');
    $tb1 = ReportService::trialBalance($t, $y, $y['start_date'], $y['end_date']);
    $tb2 = ReportService::trialBalance($t2, $y2, $y2['start_date'], $y2['end_date']);
    assert_eq($tb1['rows'], $tb2['rows']);
    assert_throws('error.sie_year_not_empty', fn () => Sie4Service::import($t2, $sie));
});

test('SIE4 import tolerates Fortnox quirks and previews first', function () {
    $t = make_company(2025);
    $sie = implode("\r\n", [
        '#FLAGGA 0', '#FORMAT PC8', '#SIETYP 4', '#PROGRAM "Fortnox" 3.62.17', '#FNAMN "Fortnox Test AB"', '#ORGNR 556677-8899',
        '#RAR 0 20250101 20251231', '#KONTO 1930 "Bank"', '#KONTO 2081 "Aktiekapital"', '#KONTO 3011 "Försäljning"', '#KONTO 2611 "Moms"', '#KONTO 1510 "Kundfordringar"',
        '#IB 0 1930 25000.00', '#IB 0 2081 -25000.00',
        '#VER A 1 20250110 "Försäljning" 20250110', '{', '#TRANS 1930 {} 1250 "" "" 0', '#TRANS 3011 {} -1000 "" "" 0', '#TRANS 2611 {} -250 "" "" 0', '#TRANS 1510 {} 0 "" "" 0', '}',
        '#VER B 79 20250524 "Kundfaktura 0 kr" 20250524', '{', '#TRANS 3011 {} 0 "" "" 0', '#TRANS 1510 {} 0 "" "" 0', '}',
        '#VER A 2 20250303 "Rättad" 20250605', '{', '#TRANS 1930 {} -100 "" "" 0', '#RTRANS 3011 {} 100 "" "" 0 "Sign"', '#TRANS 3011 {} 100 "" "" 0', '#BTRANS 2611 {} 100 "" "" 0 "Sign"', '}',
        '#UB 0 1930 26150.00', '#UB 0 2081 -25000.00',
    ]) . "\r\n";
    $a = Sie4Service::analyze($t, $sie);
    assert_eq([], $a['errors']);
    assert_eq(2, $a['vouchers']['import']);
    assert_eq('B79', $a['vouchers']['skipped'][0]['label']);
    assert_eq([], $a['ub']['mismatch']);
    assert_eq(90000, $a['result']);
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$t]), 'analyze writes nothing');
    $sum = Sie4Service::import($t, $sie);
    assert_eq(2, $sum['vouchers']);
    assert_eq(1, $sum['skipped']);
    $bad = str_replace('#TRANS 2611 {} -250', '#TRANS 2611 {} -200', $sie);
    $t2 = TenantService::create(['name' => 'Annan AB', 'org_nr' => '556677-8899'], Auth::id(), 2025);
    $b = Sie4Service::analyze($t2, $bad);
    assert_eq('sie.e_unbalanced', $b['errors'][0][0]);
    assert_throws('sie.e_unbalanced', fn () => Sie4Service::import($t2, $bad));
});

test('report columns merge lines across years', function () {
    $a = ['groups' => [['key' => 'g', 'lines' => [['number' => 3001, 'name' => 'A', 'amount' => 100]], 'sum' => 100]], 'result' => 100];
    $b = ['groups' => [['key' => 'g', 'lines' => [['number' => 3002, 'name' => 'B', 'amount' => 50], ['number' => 3001, 'name' => 'A', 'amount' => 20]], 'sum' => 70]], 'result' => 70];
    $c = ReportService::columns([$a, $b]);
    assert_eq([3001, 3002], array_column($c['groups'][0]['lines'], 'number'));
    assert_eq([100, 20], $c['groups'][0]['lines'][0]['amounts']);
    assert_eq([0, 50], $c['groups'][0]['lines'][1]['amounts']);
    assert_eq([100, 70], $c['groups'][0]['sums']);
    assert_eq([100, 70], $c['result']);
});

test('tenant isolation: vouchers of another tenant are invisible', function () {
    $t1 = make_company();
    $t2 = TenantService::create(['name' => 'Annat AB', 'org_nr' => '556677-8899'], Auth::id(), 2026);
    $id = VoucherService::createPosted($t1, v('2026-02-01', 'Hemlig', [[1930, '1', ''], [3004, '', '1']]));
    assert_eq(null, VoucherService::find($t2, $id));
    assert_throws('error.unknown_account', fn () => VoucherService::createDraft($t2, v('2026-02-01', 'x', [[99999, '1', '']])));
});

test('invites are claimed on first login and last owner is protected', function () {
    $t = make_company();
    TenantService::invite($t, 'Revisor@Example.com', 'readonly');
    $_SESSION = [];
    $u = Auth::loginWithProfile('auth0|abc', 'revisor@example.com', 'Revisor');
    assert_eq('readonly', Db::value('SELECT role FROM bookkeeping_memberships WHERE tenant_id = ? AND user_id = ?', [$t, $u['id']]));
    $owner = Db::value('SELECT id FROM bookkeeping_memberships WHERE tenant_id = ? AND role = \'owner\'', [$t]);
    assert_throws('error.last_owner', fn () => TenantService::removeMember($t, (int) $owner));
});

test('API keys: only hash stored, revoked keys rejected', function () {
    $t = make_company();
    $k = App\Services\ApiKeyService::create($t, 'Booking', true);
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_api_keys WHERE key_hash = ?', [$k['key']]), 'plain key not stored');
    assert_eq($t, (int) App\Services\ApiKeyService::authenticate($k['key'])['tenant_id']);
    App\Services\ApiKeyService::revoke($t, $k['id']);
    assert_eq(null, App\Services\ApiKeyService::authenticate($k['key']));
    assert_eq(null, App\Services\ApiKeyService::authenticate('bk_' . str_repeat('0', 48)));
});

test('clients: invited admin sees all client companies, suspension blocks access', function () {
    $_SESSION = [];
    Auth::loginWithProfile('auth0|super', 'super@example.com', 'Super');
    $_SESSION = [];
    $cid = App\Services\ClientService::create('Andersson Holding', '', 'Admin@Kund.se');
    $u = Auth::loginWithProfile('auth0|kund', 'admin@kund.se', 'Kund Admin');
    assert_true(App\Services\ClientService::isAdmin((int) $u['id'], $cid), 'invite claimed');
    $a = TenantService::create(['name' => 'Bolag A AB', 'org_nr' => '556677-8899'], (int) $u['id'], 2026, $cid);
    $b = TenantService::create(['name' => 'Bolag B AB', 'org_nr' => '556677-8899'], null, 2026, $cid);
    $ids = array_map(fn ($r) => (int) $r['id'], App\Services\ClientService::accessibleCompanies((int) $u['id']));
    sort($ids);
    assert_eq([$a, $b], $ids);
    assert_true(App\Core\Tenant::switchTo($b), 'admin can open company without direct membership');
    assert_eq('owner', App\Core\Tenant::role());
    assert_throws('client.last_admin', fn () => App\Services\ClientService::removeUser($cid, (int) Db::value('SELECT id FROM bookkeeping_client_users WHERE client_id = ?', [$cid])));
    App\Services\ClientService::setStatus($cid, 'suspended');
    App\Core\Tenant::clear();
    assert_true(!App\Core\Tenant::switchTo($a), 'suspended client blocked');
    // another user's client is invisible
    $other = Db::insert('bookkeeping_users', ['auth_subject' => 'x|2', 'email' => 'x@y.se', 'name' => 'X']);
    assert_eq([], App\Services\ClientService::accessibleCompanies($other));
});

test('test companies: no org nr needed, can be deleted, real ones cannot', function () {
    $real = make_company();
    $uid = Auth::id();
    $tc = TenantService::create(['name' => 'Lekstuga', 'org_nr' => '', 'is_test' => '1', 'vat_registered' => '1'], $uid, 2026);
    $y = FiscalYearService::current($tc);
    VoucherService::createPosted($tc, v('2026-03-01', 'Test', [[1930, '100', ''], [3001, '', '80'], [2611, '', '20']]));
    TenantService::update($real, ['name' => 'Testbolaget AB', 'org_nr' => '556677-8899', 'is_test' => '1']);
    assert_eq(0, (int) Db::value('SELECT is_test FROM bookkeeping_tenants WHERE id = ?', [$real]), 'real cannot become test');
    assert_throws('company.delete_only_test', fn () => TenantService::deleteTest($real));
    assert_throws('error.org_nr', fn () => TenantService::create(['name' => 'X', 'org_nr' => ''], $uid, 2026));
    TenantService::deleteTest($tc);
    assert_eq(null, Db::one('SELECT id FROM bookkeeping_tenants WHERE id = ?', [$tc]));
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$tc]));
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_opening_balances WHERE tenant_id = ?', [$tc]));
    assert_true((int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$real]) >= 0);
});

test('default VAT rates per account', function () {
    $t = make_company();
    $r = fn (int $n) => Db::value('SELECT vat_rate FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$t, $n]);
    assert_eq(25, (int) $r(3041));
    assert_eq(12, (int) $r(3002));
    assert_eq(6, (int) $r(3003));
    assert_eq(25, (int) $r(5410));
    assert_eq(null, $r(3044));
    assert_eq(null, $r(2611));
    assert_eq(null, $r(3106));
    assert_eq(2621, App\Services\AccountService::vatAccountFor(3002, 12));
    assert_eq(2641, App\Services\AccountService::vatAccountFor(5410, 25));
});

test('possible duplicates: same amount within 3 days and 2 %', function () {
    $t = make_company();
    $a = VoucherService::createPosted($t, v('2026-07-20', 'Hotel', [[5832, '1056,25', ''], [1930, '', '1056,25']]));
    $b = VoucherService::createDraft($t, v('2026-07-20', 'Hotel', [[5832, '1048,06', ''], [2893, '', '1048,06']]));
    $d = VoucherService::possibleDuplicates($t, $b, null, '2026-07-21', 104806);
    assert_eq([$a], array_column($d, 'id'));
    assert_eq([], VoucherService::possibleDuplicates($t, $b, null, '2026-08-01', 104806));
    assert_eq([], VoucherService::possibleDuplicates($t, $b, null, '2026-07-20', 90000));
});

test('AI assistant tools only see the open company; drafts only, never posted', function () {
    $a = make_company();
    $uid = (int) Auth::id();
    $b = TenantService::create(['name' => 'Annat AB', 'org_nr' => '556036-0793', 'vat_registered' => '1', 'vat_period' => 'quarter'], $uid, 2026);
    $foreign = VoucherService::createPosted($b, v('2026-02-01', 'Hemlig', [[1930, '999', ''], [3001, '', '999']]));
    $own = VoucherService::createPosted($a, v('2026-02-01', 'Egen', [[1930, '100', ''], [3001, '', '100']]));
    $yearA = FiscalYearService::current($a);
    $tool = function (App\Services\AssistantService $s, string $name, array $in) {
        $m = new ReflectionMethod($s, 'runTool');
        return $m->invoke($s, $name, $in);
    };
    $s = new App\Services\AssistantService($a, true, $yearA);
    assert_throws_any(fn () => $tool($s, 'get_voucher', ['id' => $foreign]));
    assert_eq('Egen', $tool($s, 'get_voucher', ['id' => $own])['description']);
    $found = $tool($s, 'search_vouchers', ['query' => 'Hemlig']);
    assert_eq([], $found['vouchers']);
    $bal = $tool($s, 'account_balances', ['accounts' => '1930']);
    assert_eq('100.00', $bal['accounts'][0]['closing']);
    $before = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$a]);
    $prop = ['date' => '2026-03-01', 'description' => 'Lunch kund', 'participants' => 'Anna (Kund AB)', 'purpose' => 'Avtal', 'rows' => [['account' => 6071, 'debit' => 80, 'credit' => 0], ['account' => 2641, 'debit' => 20, 'credit' => 0], ['account' => 1930, 'debit' => 0, 'credit' => 100]]];
    $tool($s, 'propose_voucher', $prop);
    assert_eq($before, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$a]), 'proposal saves nothing');
    $id = App\Services\AssistantService::createDraftFromProposal($a, $prop);
    $v = VoucherService::find($a, $id);
    assert_eq('draft', $v['status']);
    assert_eq('Anna (Kund AB)', $v['rep_participants']);
    assert_eq('Avtal', $v['rep_purpose']);
    assert_true(VoucherService::hasRepresentation($v['rows']), 'representation detected');
    assert_throws_any(fn () => $tool($s, 'propose_voucher', ['date' => '2026-03-01', 'description' => 'Obalans', 'rows' => [['account' => 6110, 'debit' => 80, 'credit' => 0], ['account' => 1930, 'debit' => 0, 'credit' => 100]]]));
    $ro = new App\Services\AssistantService($a, false, $yearA);
    assert_throws_any(fn () => $tool($ro, 'propose_voucher', $prop));
});

test('AI usage cap per client', function () {
    $t = make_company();
    App\Services\AiUsageService::record($t, (object) ['inputTokens' => 1000000, 'outputTokens' => 1000000, 'cacheCreationInputTokens' => 0, 'cacheReadInputTokens' => 0]);
    assert_eq(24.0, App\Services\AiUsageService::current($t)['cost_usd']);
    App\Services\AiUsageService::assertWithinLimit($t);
    App\Services\AiUsageService::record($t, (object) ['inputTokens' => 0, 'outputTokens' => 100000]);
    assert_throws('ai.limit_reached', fn () => App\Services\AiUsageService::assertWithinLimit($t));
});

test('book check: unbalanced IB (unclosed prior year) is found and fixed via an IB proposal', function () {
    $t = make_company(2025);
    $y = FiscalYearService::current($t);
    // Like an SIE import from a system where the prior year was never closed: IB does not add up.
    foreach ([1930 => 5000000, 2081 => -2500000, 2440 => -272744] as $acc => $amt) {
        Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $y['id'], 'tenant_id' => $t, 'account_number' => $acc, 'amount_ore' => $amt]);
    }
    $codes = array_column(App\Services\BooksCheckService::check($t, $y), 'code');
    assert_true(in_array('opening_unbalanced', $codes, true), 'gap found');
    $s = new App\Services\AssistantService($t, true, $y);
    $tool = fn (string $name, array $in) => (new ReflectionMethod($s, 'runTool'))->invoke($s, $name, $in);
    $chk = $tool('check_books', []);
    assert_eq('-22272.56', $chk['findings'][0]['data']['fix_delta_on_equity']);
    assert_eq('22272.56', (new ReflectionMethod($s, 'compareOpening'))->invoke($s, [])['opening_sum']);
    assert_throws_any(fn () => $tool('propose_opening_balances', ['date' => '2025-01-01', 'changes' => [['account' => 2099, 'new_amount' => -100]], 'explanation' => 'x']));
    assert_throws_any(fn () => $tool('propose_opening_balances', ['date' => '2025-01-01', 'changes' => [['account' => 3001, 'new_amount' => -22272.56]], 'explanation' => 'x']));
    $tool('propose_opening_balances', ['date' => '2025-01-01', 'changes' => [['account' => 2099, 'new_amount' => -22272.56]], 'explanation' => 'Resultat 2024']);
    assert_eq(2227256, array_sum(FiscalYearService::openingBalances($t, (int) $y['id'])), 'proposal changes nothing');
    $p = (new ReflectionProperty($s, 'proposals'))->getValue($s)[0];
    assert_eq('opening', $p['kind']);
    App\Services\AssistantService::applyOpeningProposal($t, (int) $y['id'], $p['changes']);
    $ib = FiscalYearService::openingBalances($t, (int) $y['id']);
    assert_eq(0, array_sum($ib), 'IB balances after apply');
    assert_eq(-2227256, $ib[2099]);
    assert_eq([], array_values(array_filter(array_column(App\Services\BooksCheckService::check($t, $y), 'code'), fn ($c) => $c === 'opening_unbalanced')));
    FiscalYearService::close($t, (int) $y['id']);
    assert_throws('assistant.opening_invalid', fn () => App\Services\AssistantService::applyOpeningProposal($t, (int) $y['id'], $p['changes']));
});

test('book check: IB that differs from the previous year UB, numbering gaps, odd signs', function () {
    $t = make_company(2025);
    VoucherService::createPosted($t, v('2025-03-01', 'Försäljning', [[1930, '1000', ''], [3001, '', '1000']]));
    VoucherService::createPosted($t, v('2025-04-01', 'Hyra', [[5010, '1500', ''], [1930, '', '1500']]));
    $y26 = FiscalYearService::find($t, FiscalYearService::createNext($t));
    FiscalYearService::carryOver($t, (int) $y26['id']);
    $cmp = App\Services\BooksCheckService::openingVsPreviousClosing($t, $y26);
    assert_eq([], $cmp['differences'], 'carry-over matches');
    // The previous year is changed after the carry-over.
    VoucherService::createPosted($t, v('2025-12-31', 'Sen faktura', [[6110, '200', ''], [2440, '', '200']]));
    $cmp = App\Services\BooksCheckService::openingVsPreviousClosing($t, $y26);
    assert_eq([2099, 2440], array_column($cmp['differences'], 'account'));
    $y25 = FiscalYearService::forDate($t, '2025-06-01');
    $codes = array_column(App\Services\BooksCheckService::check($t, $y25), 'code');
    assert_true(in_array('unusual_balances', $codes, true), 'bank in credit flagged');
    Db::run('DELETE FROM bookkeeping_vouchers WHERE tenant_id = ? AND description = ?', [$t, 'Hyra']);
    $gaps = array_values(array_filter(App\Services\BooksCheckService::check($t, $y25), fn ($f) => $f['code'] === 'numbering_gaps'));
    assert_eq([2], $gaps[0]['data'][0]['missing']);
    $codes26 = array_column(App\Services\BooksCheckService::check($t, $y26), 'code');
    assert_true(in_array('opening_differs_from_previous_closing', $codes26, true));
});

test('modules: paths map to Bokföring/Fakturering, and a switched-off module is off for the company', function () {
    assert_eq('invoicing', App\Core\Tenant::moduleForPath('/invoices/12/pdf'));
    assert_eq('invoicing', App\Core\Tenant::moduleForPath('/customers'));
    assert_eq('bookkeeping', App\Core\Tenant::moduleForPath('/reports/vat'));
    assert_eq('bookkeeping', App\Core\Tenant::moduleForPath('/api/v1/vouchers'));
    assert_eq(null, App\Core\Tenant::moduleForPath('/company'));
    assert_eq(null, App\Core\Tenant::moduleForPath('/invoicesx'));
    $id = TenantService::create(['name' => 'Modul AB', 'org_nr' => '556677-8899'], null);
    $t = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$id]);
    App\Core\Tenant::set($t, 'owner');
    assert_true(App\Core\Tenant::hasModule('bookkeeping') && App\Core\Tenant::hasModule('invoicing'), 'both on by default');
    Db::update('bookkeeping_tenants', ['module_bookkeeping' => 0], ['id' => $id]);
    App\Core\Tenant::set(Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$id]), 'owner');
    assert_true(!App\Core\Tenant::hasModule('bookkeeping'), 'bookkeeping off');
    assert_eq('invoices', App\Core\Tenant::homePath());
});

test('AI conversations are saved per company and user, with proposal state', function () {
    $a = make_company();
    $uid = (int) Auth::id();
    $other = Db::insert('bookkeeping_users', ['auth_subject' => 'test|2', 'email' => 'other@example.com', 'name' => 'Other']);
    $b = TenantService::create(['name' => 'Annat AB', 'org_nr' => '556036-0793', 'vat_registered' => '1', 'vat_period' => 'quarter'], $uid, 2026);
    $C = App\Services\AiConversationService::class;
    $prop = ['kind' => 'opening', 'year' => '2026', 'changes' => [['account' => 2099, 'current' => '0.00', 'new' => '-10.00']]];
    $id = $C::append($a, $uid, null, "Varför   går IB\ninte ihop?", 'Därför.', [$prop]);
    assert_eq($id, $C::append($a, $uid, $id, 'Och nu?', 'Nu stämmer det.', []));
    $conv = $C::find($a, $uid, $id);
    assert_eq('Varför går IB inte ihop?', $conv['title']);
    assert_eq(4, count($conv['messages']));
    assert_eq(null, $C::find($a, $other, $id), 'other user cannot read');
    assert_eq(null, $C::find($b, $uid, $id), 'other company cannot read');
    assert_eq([], $C::list($b, $uid));
    assert_eq(1, count($C::list($a, $uid)));
    $C::markApplied($a, $uid, $id, 1, 0);
    $hist = $C::historyForModel($C::find($a, $uid, $id)['messages']);
    assert_true(str_contains($hist[1]['text'], 'APPLIED by the user'), 'applied state passed to the model');
    assert_true(!$C::delete($a, $other, $id), 'other user cannot delete');
    assert_true($C::delete($a, $uid, $id));
    assert_eq([], $C::list($a, $uid));
});

test('AI conversation started before saving existed keeps its earlier turns', function () {
    $a = make_company();
    $uid = (int) Auth::id();
    $C = App\Services\AiConversationService::class;
    $id = $C::append($a, $uid, null, 'Tredje frågan', 'Svar 3', [], [['role' => 'user', 'text' => 'Första'], ['role' => 'assistant', 'text' => 'Svar 1', 'drafts' => [['kind' => 'opening']]], ['role' => 'bogus', 'text' => 'Andra'], ['text' => '']]);
    $m = $C::find($a, $uid, $id)['messages'];
    assert_eq(['Första', 'Svar 1', 'Andra', 'Tredje frågan', 'Svar 3'], array_column($m, 'text'));
    assert_eq('user', $m[2]['role']);
    assert_eq('Första', $C::find($a, $uid, $id)['title']);
});
