<?php

return [
    // Monday that starts WEEK 01. Weeks are numbered sequentially from here (earlier dates: WEEK 00, WEEK -01, ...).
    'week_anchor' => env('FINANCE_WEEK_ANCHOR', '2026-11-30'),

    // Accounts every new user starts with. More can be added from the bot with /rekening tambah.
    'default_accounts' => ['BCA', 'Mandiri', 'Krom', 'Shopee'],
];
