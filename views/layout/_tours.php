<?php
// Guided tour per page: [CSS selector, text key]. Keep it to the few things that matter most.
// Steps whose element is missing or hidden (e.g. read-only users, phones) are skipped.
return [
    'dashboard' => [
        ['.company-chip', 'company'],
        ['.btn-new', 'new_voucher'],
        ['.kpis', 'kpis'],
        ['[data-help]', 'help'],
    ],
    'vouchers' => [
        ['.toolbar', 'filter'],
        ['.sort-link', 'sort'],
        ['.table tbody tr', 'open_row'],
    ],
    'editor' => [
        ['[data-dropzone]', 'receipt'],
        ['.rows-wrap', 'rows'],
        ['[data-ai-ask]', 'ask_ai'],
        ['[data-post]', 'post'],
    ],
    'vat' => [
        ['.period-tabs', 'vat_period'],
        ['.vat-summary', 'vat_sum'],
        ['.page-head .no-print', 'vat_print'],
    ],
    'reports' => [
        ['.report-grid', 'reports'],
    ],
    'accounts' => [
        ['.input-search', 'acc_search'],
        ['.page-head .actions .btn-primary', 'acc_new'],
    ],
    'sie' => [
        ['a[href$="/sie/export"]', 'sie_export'],
        ['form[action$="/sie/preview"]', 'sie_import'],
    ],
    'api' => [
        ['form[action$="/company/api"]', 'api_create'],
        ['.steps', 'api_steps'],
    ],
    'years' => [
        ['.year-cards', 'years'],
    ],
    'members' => [
        ['form.stack[action$="/company/members"]', 'members'],
    ],
];
