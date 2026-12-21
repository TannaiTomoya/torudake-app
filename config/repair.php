<?php

return [
    // 確認済みの候補2件。UUID の SHA-256 だけを保持する。移行後は順序も固定。
    'company_candidates' => [
        '311eedd9bfb20939bc9f9c2627e90dd0794cf8225340d794c5dae9294de1f113',
        '5fb3817f0c7f751ba690502271b7abf6caaa102b5a835afb4eda21693485777d',
    ],

    // 2026-12-21 10:34:00 UTC より前の受付は取り込まない。
    'starts_at' => 1797849240,

    // Vault で生成した乱数の SHA-256 照合値のみ。送信用トークンはアプリに配布しない。
    'digest' => env('REPAIR_INTAKE_DIGEST', env('APP_ENV') === 'production'
        && rtrim((string) env('APP_URL'), '/') === 'https://torudake-app.com'
            ? '365c2177446f8ea236bb4691e57c87e68ee5aae7159f635be9b77f6fde18c5ab'
            : null),
];
