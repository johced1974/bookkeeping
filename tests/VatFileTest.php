<?php
declare(strict_types=1);

use App\Services\VatReportService;

/** Validates the file against Skatteverket's DTD (copied to tests/fixtures from skatteverket.se). */
function eskd_validate(string $xml): bool
{
    $local = str_replace(
        'https://www.skatteverket.se/download/18.3f4496fd14864cc5ac99cb1/1415022101213/eSKDUpload_6p0.dtd',
        'file://' . __DIR__ . '/fixtures/eSKDUpload_6p0.dtd',
        $xml
    );
    $doc = new DOMDocument();
    $doc->loadXML($local);
    libxml_use_internal_errors(true);
    $ok = $doc->validate();
    libxml_clear_errors();
    return $ok;
}

test('vat eskd file: quarter with sales and purchases', function () {
    $xml = VatReportService::eskdXml('556677-8899', '2026-03-31', ['05' => 10000, '10' => 2500, '48' => 300, '49' => 2200, '06' => 0]);
    assert_true(str_starts_with($xml, '<?xml version="1.0" encoding="ISO-8859-1"?>'), 'declaration first');
    assert_true(str_contains($xml, '<OrgNr>556677-8899</OrgNr>'), 'orgnr');
    assert_true(str_contains($xml, '<Period>202603</Period>'), 'period = last month of the quarter');
    assert_true(str_contains($xml, '<ForsMomsEjAnnan>10000</ForsMomsEjAnnan>'), 'box 05');
    assert_true(str_contains($xml, '<MomsBetala>2200</MomsBetala>'), 'box 49');
    assert_true(!str_contains($xml, 'UttagMoms'), 'zero box left out');
    assert_true(eskd_validate($xml), 'valid against the DTD');
});

test('vat eskd file: refund, empty period and order', function () {
    $refund = VatReportService::eskdXml('5566778899', '2026-12-31', ['48' => 1953, '49' => -1953]);
    assert_true(str_contains($refund, '<MomsBetala>-1953</MomsBetala>'), 'refund is negative MomsBetala');
    assert_true(str_contains($refund, '<Period>202612</Period>'), 'period');
    assert_true(eskd_validate($refund), 'refund valid');

    $empty = VatReportService::eskdXml('16556677-8899', '2026-02-28', []);
    assert_true(str_contains($empty, '<OrgNr>556677-8899</OrgNr>'), '12-digit orgnr shortened');
    assert_true(str_contains($empty, '<MomsBetala>0</MomsBetala>'), 'box 49 always written');
    assert_true(eskd_validate($empty), 'empty valid');

    // Every box at once: the elements must come in the DTD's order, not box-number order.
    $all = array_fill_keys(array_keys(VatReportService::ESKD_ELEMENTS), 1);
    assert_true(eskd_validate(VatReportService::eskdXml('556677-8899', '2026-06-30', $all)), 'all boxes valid in DTD order');

    assert_throws('error.vat_eskd_orgnr', fn () => VatReportService::eskdXml('', '2026-03-31', []));
    assert_throws('error.vat_eskd_orgnr', fn () => VatReportService::eskdXml('12345', '2026-03-31', []));
});

test('vat eskd file: uses the books', function () {
    $t = make_company();
    App\Services\VoucherService::createPosted($t, v('2026-02-10', 'Försäljning', [[1930, '1250.00'], [3001, '', '1000.00'], [2611, '', '250.00']]));
    $boxes = VatReportService::compute($t, '2026-01-01', '2026-03-31')['boxes'];
    $xml = VatReportService::eskdXml('556677-8899', '2026-03-31', $boxes);
    assert_true(str_contains($xml, '<ForsMomsEjAnnan>1000</ForsMomsEjAnnan>'), 'sales');
    assert_true(str_contains($xml, '<MomsUtgHog>250</MomsUtgHog>'), 'output VAT 25 %');
    assert_true(str_contains($xml, '<MomsBetala>250</MomsBetala>'), 'to pay');
    assert_true(eskd_validate($xml), 'valid');
});
