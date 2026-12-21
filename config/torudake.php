<?php

return [

    // 社内ボードの外部リンク。会社が一致するときだけ使う。機密情報を URL に入れない。
    'office' => [
        'company_id' => env('OFFICE_COMPANY_ID'),
        'website' => env('OFFICE_WEBSITE_URL'),
        'space' => env('OFFICE_SPACE_URL'),
    ],

    'evidence' => [
        'disk' => 'evidence',
        'retention_days' => (int) env('EVIDENCE_RETENTION_DAYS', 30),
    ],

    'ai' => [
        // claude（本物）／fake（開発・自動テスト）／replay（デモ用の会社で練習の記録を再生し、なければ本物）。未設定なら本物は呼ばない
        'driver' => env('AI_DRIVER', 'fake'),
        'daily_limit' => (int) env('AI_DAILY_LIMIT', 100),
        'timeout_seconds' => 30,
        'corrections_in_prompt' => 20,
    ],

    // 稼働確認（/health）。「生きている印」がこの秒数より古いと、200 ではなく 503 を返す（docs/runbook.md）
    'health' => [
        'scheduler_max_age_seconds' => 300,
        'queue_max_age_seconds' => 600,
        // サーバーの外へのバックアップ（#35）。最後の成功からこの時間を超えたら 503。0 は「見ない」（開発・バックアップを設定する前）
        'backup_max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 0),
    ],
];
