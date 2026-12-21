# 修理受付の運用

会社HPの既存フォームが見積アプリの `public.kenki_contact` で保存した新規の修理相談を扱う。画面や公開コードに送信鍵を置かない。原票を読めるのは従来の見積担当者本人だけ。権限の正本は [認可表](../../docs/authorization.md)。

## 日常の確認

- Google Chat の新着通知で[修理の受付待ち](https://torudake-app.com/repairs/waiting)を押すと、必要なログインと本人確認を済ませた後、対象会社の社内共有ボードで未着手の修理相談だけが開く。ログイン中も所属と権限を確認する。リンクには会社や受付の識別子を含めない。すでに着手・完了した分は「元のボードに戻る」で確認する。
- 社内共有の「修理の受付待ち」を開く。担当・期限・次の作業を入れ、着手したら「対応中」に変える。担当名だけでは受付待ちに残る。通常の検索条件と「今日まで」は受付待ちに影響しない。
- 見積担当者は見積アプリで原票を確認する。顧客の名前や連絡先、相談メモ、金額を共有カードやチャットに転記しない。通知は受付時刻と案内、認証の必要な入口だけ。ボードの「Google Chat」は従来の会社設定に従う。
- 処理は毎分起動する。通信エラー時は1、2、4分と間隔を広げ、最大60分間隔で再試行する。先に登録が成功したカードは、チャットが一時的に止まっても残る。再送しても作業内容を上書きせず、削除済みのカードを復活させない。

## 導入条件

1. 帳簿への送信は Vault の `kenki_repair_torudake_v1` で生成した32バイトの乱数を小文字の16進表記で使用する。帳簿にはSHA-256の照合値だけを置く。送信先は本番ドメインの `POST /api/intake/repair`。JSONは連携専用のUUIDv4と受付のUNIX秒だけ。元の相談IDは外へ出さない。
2. 帳簿では本番反映時にIDの照合値と運営者の作成記録の両方が一致した実会社を1社だけ固定する。候補の配列順を入れ替えない。会社変更が必要なら本人の確認を受け、新しい移行ファイルで行う。認証付きの `POST /api/intake/repair/check` に空のJSONオブジェクトを送ると、カードを作らずに接続可否を確認できる。204が成功、401は専用認証に失敗、422は入力不正、503は対象の不一致または一時障害。
3. 通知先には Vault の `kenki_repair_chat_v1` を使う。指定スペースの照合値も検査する。Webhookを更新するときは同じスペースで発行し、URLをログ・チケット・リポジトリに残さない。受信Webhookは `requestId` に非対応。成功を記録したら再送しない。Google側が受信した直後に応答が途切れる場合は、同じ時刻の通知が重なる可能性がある。件数はボードを基準にする。
4. 見積側で Vault と pg_cron を使用する。HTTP拡張は専用スキーマ `kenki_transport` に置き、公開ロールからは使えないようにする。既存のHTTP拡張を別のアプリが使っている場合、移動や権限の変更を行わず構成を再確認する。

新規導入時の通信領域の準備例（プロジェクト管理者のみ）

```sql
begin;
create schema kenki_transport;
revoke all on schema kenki_transport from public, anon, authenticated, service_role;
create extension if not exists pg_cron;
create extension http with schema kenki_transport;
commit;
```

5. 見積側で権限と通知先を確認し、帳簿の接続確認に成功した後で [配信用SQL](supabase/migrations/20261221102642_kenki_repair_delivery.sql) を一度だけ適用する。帳簿のLaravel移行とは別のデータベースで動作する。既存の原票は取り込まない。テスト用の `tests/fixtures` はメモリ上の検証専用で、本番に適用しない。
6. 帳簿側の `/repairs/waiting` が利用可能になったことを確認してから、見積側で[通知リンク更新用SQL](supabase/migrations/20261221123259_kenki_repair_waiting_link.sql) を一度だけ適用する。配信を導入済みならこの手順だけを行う。以降に送られる通知の案内文とリンクだけが変わる。過去の通知は再送せず、従来の `/dashboard` リンクのまま残る。

## 監視と復旧

見積側の管理者は次の集計で確認できる。本文、宛先、連携用IDやトークンは出力しない。

```sql
select count(*) filter (where task_registered_at is null) as waiting_board,
       count(*) filter (where task_registered_at is not null and notified_at is null) as waiting_chat,
       count(*) filter (where notified_at is null and failures > 0) as retrying,
       min(next_attempt_at) as next_attempt
from kenki_private.repair_delivery;
select status, start_time, end_time from cron.job_run_details
where jobid = (select jobid from cron.job where jobname = 'kenki-repair-delivery-v1')
order by start_time desc limit 5;
```

送信を一時停止する場合は管理画面でこのジョブだけを無効にし、受付と未配信の行は保持する。異常を解消したら同じジョブを再開する。失敗が続く場合は接続先と資格情報を照合し、見積担当者が既存の受信一覧で漏れを確認する。

## 自動検査

帳簿リポジトリの `vendor/bin/sail composer test` で受信・表示の認可と配信を検査する。`npm run test:delivery` はメモリ上のPostgreSQLに架空の受付と模擬HTTPを用意し、権限・対象外・再送・誤送信を検査する。外部送信や本物の資格情報は使用しない。
