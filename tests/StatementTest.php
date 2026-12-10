<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\FiscalYearService;
use App\Services\StatementParser;
use App\Services\StatementService;
use App\Services\VoucherService;

function swedbank_csv(): string
{
    // Swedbank-style export, newest first, Windows-1252 encoded.
    $csv = "* Transaktionsrapport Period 2026-01-01 – 2026-01-31 Skapad 2026-02-01\n"
        . "Radnummer,Clearingnummer,Kontonummer,Produkt,Valuta,Bokföringsdag,Transaktionsdag,Valutadag,Referens,Beskrivning,Belopp,Bokfört saldo\n"
        . "4,8327,1234567,Företagskonto,SEK,2026-01-28,2026-01-28,2026-01-28,\"5001\",\"Inbet kund\",\"12500.00\",\"21950.00\"\n"
        . "3,8327,1234567,Företagskonto,SEK,2026-01-25,2026-01-25,2026-01-25,\"\",\"Pris för Företagspaket\",\"-150.00\",\"9450.00\"\n"
        . "2,8327,1234567,Företagskonto,SEK,2026-01-12,2026-01-12,2026-01-12,\"\",\"SKATTEVERKET\",\"-5000.00\",\"9600.00\"\n"
        . "1,8327,1234567,Företagskonto,SEK,2026-01-05,2026-01-04,2026-01-05,\"\",\"KORTKÖP 260104 CLAS OHLSON\",\"-400.00\",\"14600.00\"\n";
    return mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
}

function skattekonto_csv(): string
{
    return "Skattekonto 556677-8899 Testbolaget AB\n\n"
        . "Datum;Transaktion;Belopp;Saldo\n"
        . "2026-01-01;Ingående saldo;;0\n"
        . "2026-01-12;Inbetalning bokförd 260112;5 000;5 000\n"
        . "2026-01-12;Debiterad preliminärskatt;-3 000;2 000\n"
        . "2026-02-12;Moms dec 2025;-1 800;200\n"
        . "2026-02-12;Arbetsgivaravgift jan 2026;-150;50\n"
        . "2026-02-13;Intäktsränta;1;51\n"
        . "2026-02-28;Utgående saldo;;51\n";
}

test('statements: parser reads a bank CSV (encoding, header, newest first, balances)', function () {
    $p = StatementParser::parse(swedbank_csv(), 'export.csv');
    assert_eq('csv', $p['format']);
    assert_eq(null, $p['kind_hint']);
    assert_eq(4, count($p['lines']));
    assert_eq('2026-01-05', $p['lines'][0]['date'], 'sorted oldest first');
    assert_eq(-40000, $p['lines'][0]['amount']);
    assert_eq('KORTKÖP 260104 CLAS OHLSON', $p['lines'][0]['text']);
    assert_eq(1500000, $p['opening'], 'opening = first balance - first amount');
    assert_eq(2195000, $p['closing']);
    assert_eq(-150000 + 0, StatementParser::amount('-1 500,00'));
    assert_eq(-123450, StatementParser::amount('1.234,50-'));
    assert_eq(100, StatementParser::amount('1'));
    assert_eq('2026-01-31', StatementParser::date('31.01.2026'));
    assert_eq('2026-01-31', StatementParser::date('20260131'));
});

test('statements: parser reads a Skattekonto export and recognises it', function () {
    $p = StatementParser::parse(skattekonto_csv(), 'export.csv');
    assert_eq('tax', $p['kind_hint']);
    assert_eq(5, count($p['lines']), 'saldo rows are not transactions');
    assert_eq(0, $p['opening']);
    assert_eq(5100, $p['closing']);
    assert_eq(500000, $p['lines'][0]['amount']);
});

test('statements: camt.053 and xlsx', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt>'
        . '<Acct><Id><IBAN>SE4550000000058398257466</IBAN></Id></Acct>'
        . '<Bal><Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy="SEK">1000.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>'
        . '<Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="SEK">750.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>'
        . '<Ntry><Amt Ccy="SEK">250.00</Amt><CdtDbtInd>DBIT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-03-02</Dt></BookgDt><AcctSvcrRef>ABC123</AcctSvcrRef>'
        . '<NtryDtls><TxDtls><RltdPties><Cdtr><Nm>Telia</Nm></Cdtr></RltdPties></TxDtls></NtryDtls><AddtlNtryInf>Bg 5050-1055 Telia</AddtlNtryInf></Ntry>'
        . '</Stmt></BkToCstmrStmt></Document>';
    $p = StatementParser::parse($xml);
    assert_eq('camt053', $p['format']);
    assert_eq('SE4550000000058398257466', $p['account_ref']);
    assert_eq(100000, $p['opening']);
    assert_eq(75000, $p['closing']);
    assert_eq(-25000, $p['lines'][0]['amount']);
    assert_eq('Telia', $p['lines'][0]['counterparty']);
    assert_eq('ABC123', $p['lines'][0]['ref']);

    // Minimal xlsx with a date-formatted cell.
    $tmp = tempnam(sys_get_temp_dir(), 'x');
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="A" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="x"/></Relationships>');
    $z->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>');
    $z->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Bokföringsdatum</t></si><si><t>Text</t></si><si><t>Belopp</t></si><si><t>Swish Anna</t></si></sst>');
    $z->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
        . '<row r="2"><c r="A2" s="1"><v>46085</v></c><c r="B2" t="s"><v>3</v></c><c r="C2"><v>-99.5</v></c></row>'
        . '</sheetData></worksheet>');
    $z->close();
    $p = StatementParser::parse((string) file_get_contents($tmp), 'x.xlsx');
    unlink($tmp);
    assert_eq('xlsx', $p['format']);
    assert_eq('2026-03-04', $p['lines'][0]['date']);
    assert_eq(-9950, $p['lines'][0]['amount']);
});

test('statements: bank import proposes, matches existing vouchers and never duplicates', function () {
    $t = make_company();
    // Already booked by hand: the card purchase on 2026-01-06 (one day off).
    $existing = VoucherService::createPosted($t, v('2026-01-06', 'Clas Ohlson verktyg', [[5410, '320', ''], [2641, '80', ''], [1930, '', '400']]));
    $id = StatementService::ingest($t, StatementParser::parse(swedbank_csv(), 'a.csv'), ['kind' => 'bank', 'account' => 1930, 'original_name' => 'a.csv']);
    $lines = array_column(StatementService::lines($t, $id), null, 'text');
    assert_eq('matched', $lines['KORTKÖP 260104 CLAS OHLSON']['status']);
    assert_eq($existing, (int) $lines['KORTKÖP 260104 CLAS OHLSON']['voucher_id']);
    assert_eq(1630, json_decode($lines['SKATTEVERKET']['proposal_json'], true)['account']);
    assert_eq(6570, json_decode($lines['Pris för Företagspaket']['proposal_json'], true)['account']);
    assert_eq(null, json_decode($lines['Inbet kund']['proposal_json'], true)['account']);

    // The same file again (overlap) adds nothing.
    $id2 = StatementService::ingest($t, StatementParser::parse(swedbank_csv(), 'a.csv'), ['kind' => 'bank', 'account' => 1930]);
    $imp = StatementService::findImport($t, $id2);
    assert_eq(0, (int) $imp['line_count']);
    assert_eq(4, (int) $imp['duplicate_count']);

    // Book: tax payment posted, fee posted, customer payment with a chosen account.
    $ids = array_map(fn ($l) => (int) $l['id'], array_filter($lines, fn ($l) => $l['status'] === 'new'));
    $choices = [(int) $lines['Inbet kund']['id'] => ['account' => '3041', 'text' => 'Kundbetalning']];
    $res = StatementService::book($t, $ids, $choices, true);
    assert_eq(3, $res['created']);
    assert_eq(3, $res['posted']);
    assert_eq([], $res['errors']);
    $sale = VoucherService::find($t, (int) Db::value('SELECT voucher_id FROM bookkeeping_statement_lines WHERE id = ?', [$lines['Inbet kund']['id']]));
    assert_eq('Kundbetalning', $sale['description']);
    assert_eq('statement', $sale['source']);
    $byAcc = [];
    foreach ($sale['rows'] as $r) { $byAcc[(int) $r['account_number']] = (int) $r['debit_ore'] - (int) $r['credit_ore']; }
    assert_eq(1250000, $byAcc[1930]);
    if (isset($byAcc[2611])) { // 3041 has 25 % VAT in BAS
        assert_eq(-250000, $byAcc[2611]);
        assert_eq(-1000000, $byAcc[3041]);
    }

    // Closing balance now agrees with the books (opening balance 15 000 set as IB).
    $y = FiscalYearService::current($t);
    FiscalYearService::setOpeningBalances($t, (int) $y['id'], [1930 => 1500000, 2081 => -1500000]);
    $check = StatementService::balanceCheck($t, StatementService::findImport($t, $id));
    assert_eq($check['closing']['file'], $check['closing']['books'], 'closing balance agrees');
    assert_eq($check['opening']['file'], $check['opening']['books'], 'opening balance agrees');

    // Booked lines block deleting the import; the next time the same counterparty is proposed from history.
    assert_throws('stmt.delete_booked', fn () => StatementService::deleteImport($t, $id));
});

test('statements: Skattekonto lines get the right accounts and match the bank payment', function () {
    $t = make_company();
    // The payment from the bank was booked first: D 1630 / K 1930.
    VoucherService::createPosted($t, v('2026-01-11', 'Skattekonto', [[1630, '5000', ''], [1930, '', '5000']]));
    $parsed = StatementParser::parse(skattekonto_csv(), 'Skattekonto.csv');
    $id = StatementService::ingest($t, $parsed, ['kind' => $parsed['kind_hint'], 'account' => 1630]);
    $lines = StatementService::lines($t, $id);
    $acc = fn (int $i) => json_decode((string) $lines[$i]['proposal_json'], true)['account'] ?? null;
    assert_eq('matched', $lines[0]['status'], 'inbetalning matched to the bank voucher');
    assert_eq(2518, $acc(1), 'preliminärskatt AB');
    assert_eq(2650, $acc(2), 'moms');
    assert_eq(2731, $acc(3), 'arbetsgivaravgift');
    assert_eq(8314, $acc(4), 'intäktsränta');
    $res = StatementService::book($t, array_map(fn ($l) => (int) $l['id'], array_slice($lines, 1)), [], true);
    assert_eq(4, $res['posted']);
    $bal = (int) Db::value('SELECT SUM(debit_ore - credit_ore) FROM bookkeeping_voucher_rows WHERE tenant_id = ? AND account_number = 1630', [$t]);
    assert_eq(5100, $bal, '1630 equals the Skattekonto closing balance');
    $vat = (int) Db::value('SELECT SUM(debit_ore - credit_ore) FROM bookkeeping_voucher_rows WHERE tenant_id = ? AND account_number = 2650', [$t]);
    assert_eq(180000, $vat, 'VAT paid debits 2650, no extra VAT split on tax lines');
});

test('statements: drafts without account, deleted draft frees the line, ignore and reopen', function () {
    $t = make_company();
    $id = StatementService::ingest($t, StatementParser::parse(swedbank_csv(), 'a.csv'), ['kind' => 'bank', 'account' => 1930]);
    $line = Db::one("SELECT * FROM bookkeeping_statement_lines WHERE import_id = ? AND text = 'Inbet kund'", [$id]);
    $res = StatementService::book($t, [(int) $line['id']], [], true);
    assert_eq(1, $res['created']);
    assert_eq(0, $res['posted'], 'no account: becomes a draft');
    $vid = (int) Db::value('SELECT voucher_id FROM bookkeeping_statement_lines WHERE id = ?', [$line['id']]);
    assert_eq('draft', VoucherService::find($t, $vid)['status']);
    VoucherService::deleteDraft($t, $vid);
    StatementService::refresh($t, $id);
    assert_eq('new', Db::value('SELECT status FROM bookkeeping_statement_lines WHERE id = ?', [$line['id']]));
    assert_eq(1, StatementService::setStatus($t, [(int) $line['id']], 'ignored'));
    assert_eq(1, StatementService::setStatus($t, [(int) $line['id']], 'new'));
    StatementService::deleteImport($t, $id);
    assert_eq(0, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_statement_lines WHERE tenant_id = ?', [$t]));
});

test('statements: a customer payment pays the open invoice (OCR in the text)', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    $id = \App\Services\InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
        ['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '2', 'price' => '1000'],
    ]]);
    $inv = \App\Services\InvoiceService::issue($t, $id);
    $parsed = ['format' => 'csv', 'opening' => null, 'closing' => null, 'lines' => [
        ['date' => '2026-03-20', 'amount' => 250000, 'text' => 'BG INB OCR ' . $inv['ocr'], 'counterparty' => 'Kund AB', 'reference' => '', 'balance' => null, 'ref' => ''],
    ]];
    $imp = StatementService::ingest($t, $parsed, ['kind' => 'bank', 'account' => 1930]);
    $line = StatementService::lines($t, $imp)[0];
    $p = json_decode($line['proposal_json'], true);
    assert_eq('invoice', $p['reason']);
    assert_eq($id, (int) $line['invoice_id']);
    $res = StatementService::book($t, [(int) $line['id']], [], false);
    assert_eq(1, $res['posted'], 'invoice payment is always posted through invoicing');
    assert_eq('paid', \App\Services\InvoiceService::find($t, $id)['status']);
});

test('statements: warns when the file belongs to another company', function () {
    $t = make_company(); // Testbolaget AB, 556677-8899
    $p = StatementParser::parse(skattekonto_csv(), 'Skattekonto.csv');
    assert_eq('556677-8899', $p['holder_orgnr']);
    assert_eq('Testbolaget AB', $p['holder_name']);
    assert_eq([], StatementService::ownershipIssues($t, $p, 'tax', 1630), 'own Skattekonto passes');

    // Another of the user's companies.
    $uid = (int) \App\Core\Auth::id();
    \App\Services\TenantService::create(['name' => 'Andra Bolaget AB', 'org_nr' => '556123-4567', 'vat_registered' => '1', 'vat_period' => 'quarter'], $uid, 2026);
    $other = StatementParser::parse(str_replace('556677-8899 Testbolaget AB', '556123-4567 Andra Bolaget AB', skattekonto_csv()), 'Skattekonto.csv');
    $issues = StatementService::ownershipIssues($t, $other, 'tax', 1630);
    assert_eq('stmt.own_orgnr', $issues[0][0]);
    assert_eq(['stmt.own_is_other', ['company' => 'Andra Bolaget AB']], $issues[1]);

    // Name only (no org.nr in the file).
    assert_eq([], StatementService::ownershipIssues($t, ['holder_name' => 'TESTBOLAGET AB'] + $p, 'bank', 1930));
    assert_eq('stmt.own_name', StatementService::ownershipIssues($t, ['holder_orgnr' => '', 'holder_name' => 'Kalles Bygg AB', 'account_ref' => ''], 'bank', 1930)[0][0]);

    // Bank account: first upload sets the account, a different account number later is flagged.
    $bank = StatementParser::parse(swedbank_csv(), 'a.csv');
    assert_eq('8327-1234567', $bank['account_ref']);
    assert_eq([], StatementService::ownershipIssues($t, $bank, 'bank', 1930));
    StatementService::ingest($t, $bank, ['kind' => 'bank', 'account' => 1930]);
    assert_eq([], StatementService::ownershipIssues($t, $bank, 'bank', 1930), 'same account again is fine');
    $bank2 = $bank;
    $bank2['account_ref'] = '8327-7654321';
    assert_eq('stmt.own_account_new', StatementService::ownershipIssues($t, $bank2, 'bank', 1930)[0][0]);
});

test('statements: similar lines are grouped (Swish deposits, same supplier)', function () {
    $t = make_company();
    $mk = fn ($d, $a, $txt) => ['date' => $d, 'amount' => $a, 'text' => $txt, 'counterparty' => '', 'reference' => '', 'balance' => null, 'ref' => ''];
    $id = StatementService::ingest($t, ['format' => 'csv', 'lines' => [
        $mk('2026-03-01', 50000, 'Swish från Anna Svensson'), $mk('2026-03-02', 75000, 'Swish från Bo Ek'), $mk('2026-03-03', 20000, 'Swish från Cia'),
        $mk('2026-03-04', -9900, 'Swish till Kalle'),
        $mk('2026-03-05', -45000, 'KORTKÖP 260304 BAUHAUS'), $mk('2026-03-09', -12000, 'KORTKÖP 260308 BAUHAUS'),
        $mk('2026-03-10', -3000, 'KORTKÖP 260309 ICA'),
    ]], ['kind' => 'bank', 'account' => 1930]);
    $g = StatementService::groups(StatementService::lines($t, $id));
    assert_eq(['swish|in', 'bauhaus|out'], array_keys($g));
    assert_eq(3, count($g['swish|in']['ids']));
    assert_eq(145000, $g['swish|in']['total']);
    assert_eq(2, count($g['bauhaus|out']['ids']));
});

test('statements: deposits check off invoices: full, too little, too much, already paid', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    $mkInv = function (string $qty) use ($t, $c, $consult) {
        $id = \App\Services\InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
            ['product_id' => $consult, 'description' => 'Konsult', 'quantity' => $qty, 'price' => '1000'],
        ]]);
        return \App\Services\InvoiceService::issue($t, $id);
    };
    $a = $mkInv('1'); // 1 250
    $b = $mkInv('2'); // 2 500
    $c2 = $mkInv('4'); // 5 000
    $mk = fn ($d, $amt, $txt) => ['date' => $d, 'amount' => $amt, 'text' => $txt, 'counterparty' => '', 'reference' => '', 'balance' => null, 'ref' => ''];
    $imp = StatementService::ingest($t, ['format' => 'csv', 'lines' => [
        $mk('2026-03-20', 125000, 'BG INB ' . $a['ocr']),            // exact, by OCR
        $mk('2026-03-21', 240000, 'Betalning faktura ' . $b['number']), // 100 kr too little
        $mk('2026-03-22', 510000, 'OCR ' . $c2['ocr']),             // 100 kr too much
        $mk('2026-03-23', 125000, 'BG INB ' . $a['ocr']),            // the first invoice again
        $mk('2026-03-24', 777700, 'Swish Okänd'),                     // no match
    ]], ['kind' => 'bank', 'account' => 1930]);
    assert_eq(4, StatementService::autoPayInvoices($t, $imp));
    $inv = fn ($x) => \App\Services\InvoiceService::find($t, (int) $x['id']);
    assert_eq('paid', $inv($a)['status']);
    assert_eq('issued', $inv($b)['status'], 'part payment keeps it open');
    assert_eq(240000, (int) $inv($b)['paid_ore']);
    assert_eq('paid', $inv($c2)['status']);
    $sum = StatementService::invoiceSummary(StatementService::lines($t, $imp));
    assert_eq(1, count($sum['paid']));
    assert_eq(10000, $sum['partial'][0]['remaining']);
    assert_eq(10000, $sum['overpaid'][0]['excess']);
    assert_eq(125000, $sum['already_paid'][0]['excess']);
    assert_true(!isset($sum['to_check']), 'nothing uncertain');
    $adv = (int) Db::value('SELECT SUM(credit_ore - debit_ore) FROM bookkeeping_voucher_rows WHERE tenant_id = ? AND account_number = 2420', [$t]);
    assert_eq(135000, $adv, 'excess + double payment on 2420');
});
