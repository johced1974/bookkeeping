<?php
declare(strict_types=1);

use App\Services\DeadlineService as DL;

test('deadlines: vat due dates', function () {
    assert_eq('2026-05-12', DL::vatDue('2026-03-31', 'quarter'), 'Q1');
    assert_eq('2026-08-17', DL::vatDue('2026-06-30', 'quarter'), 'Q2: August exception');
    assert_eq('2027-02-12', DL::vatDue('2026-12-31', 'quarter'), 'Q4');
    assert_eq('2026-08-17', DL::vatDue('2026-06-30', 'month'), 'June: August exception');
    assert_eq('2026-03-12', DL::vatDue('2026-01-31', 'month'), 'January');
    assert_eq('2027-02-26', DL::vatDue('2026-12-31', 'year'), 'yearly');
    assert_eq('2026-10-12', DL::vatDue('2026-08-31', 'month'), 'Oct 12 is a Monday');
    assert_eq('2026-12-14', DL::vatDue('2026-10-31', 'month'), 'Dec 12 2026 is a Saturday');
});

test('deadlines: other kinds and holidays', function () {
    assert_eq('2027-01-18', DL::agiDue('2026-12'), 'January 17 is a Sunday');
    assert_eq('2026-08-17', DL::agiDue('2026-07'), 'August');
    assert_eq('2026-04-13', DL::agiDue('2026-03'), 'April 12 2026 is a Sunday');
    assert_eq('2027-08-02', DL::ink2Due('2026-12-31'), 'calendar year, Aug 1 is a Sunday');
    assert_eq('2026-12-15', DL::ink2Due('2026-04-30'), 'year ending April');
    assert_eq('2027-01-15', DL::ink2Due('2026-06-30'), 'year ending June');
    assert_eq('2027-04-01', DL::ink2Due('2026-08-31'), 'year ending August');
    assert_eq('2027-07-31', DL::annualReportDue('2026-12-31'));
    assert_eq('2027-01-31', DL::annualReportDue('2026-06-30'));
    assert_eq('2026-12-28', DL::workday('2026-12-24'), 'Christmas');
    assert_eq('2026-04-07', DL::workday('2026-04-03'), 'Good Friday to after Easter Monday');
    assert_eq('2026-06-22', DL::workday('2026-06-19'), 'Midsummer Eve');
    assert_eq('2026-05-15', DL::workday('2026-05-14'), 'Ascension Day 2026');
    assert_eq(-3, DL::daysLeft('2026-05-15', '2026-05-12'));
    assert_eq(7, DL::daysLeft('2026-05-05', '2026-05-12'));
});

test('deadlines: upcoming list', function () {
    $years = [['start_date' => '2026-01-01', 'end_date' => '2026-12-31']];
    $ab = ['vat_registered' => 1, 'vat_period' => 'quarter', 'legal_form' => 'AB'];
    $list = DL::upcoming($ab, $years, '2026-05-01', ['agi' => false]);
    assert_eq(['vat:2026-01-01:2026-03-31'], array_column($list, 'ref'), 'only Q1 VAT is near');

    $withAgi = DL::upcoming($ab, $years, '2026-05-01');
    assert_true(in_array('agi:2026-04', array_column($withAgi, 'ref'), true), 'April salaries due May 12');

    $ef = DL::upcoming(['vat_registered' => 1, 'vat_period' => 'year', 'legal_form' => 'EF'], $years, '2027-07-20', ['agi' => false]);
    assert_eq([], array_column($ef, 'ref'), 'no INK2 or annual report for enskild firma');
    $abLate = DL::upcoming($ab, $years, '2027-07-20', ['agi' => false, 'vat' => false]);
    assert_eq(['ar:2026-12-31', 'ink2:2026-12-31'], array_column($abLate, 'ref'), 'AB year end');
});
