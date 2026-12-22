# 帳票受付ボット

対象は設定で照合する1社・1ワークスペース・1個のSlackアプリに限定する。接続済みのGensparkやGoogle Chatの資格情報は使わない。既存のWebでの提出は接続停止中も利用できる。認可の正本は [docs/authorization.md](../../docs/authorization.md#slack帳票受付)。

## 初回の接続

1. Slack側で導入済みの「丹内建機 帳票受付」を[管理画面](https://api.slack.com/apps)から開く。作成時の構成は [manifest.json](manifest.json) を参照。別のアプリIDで作成し直しても、対象を固定しているため接続できない。
2. 帳簿で社長が「レシートを送る」→「Slackで送る」→「会社のSlack接続設定」を開きパスワードを再確認する。
3. Slackの Basic Information にある App ID と Signing Secret、OAuth & Permissions にある Bot User OAuth Token を設定画面へ直接入力する。チャット・問い合わせ・Git・スクリーンショットには含めない。トークンの身元、所属、付与された3権限を確認し、接続情報を暗号化して保存する。
4. Slackの App Manifest または Event Subscriptions で `https://torudake-app.com/api/slack/events` が Verified になることを確認する。必要なら Verify または Retry を実行する。URL検証のリクエストも署名が必要。登録完了だけでは、入力した署名鍵と実際のSlackアプリとの対応はまだ検証できていない。
5. 本人のDMで連携コードを送り、連携完了の返信を確認する。申請の受付と原資料の作成まで試す場合は、許可を取った上で架空の試験用ファイルを使う。実帳票や本物の鍵をテストに使わない。

## 社員と経理担当

- 初回は各社員が本人の帳簿から「Slackで送る」を開く。5分間有効なコードを発行し、自分だけの専用ボットDMにコードだけを送る。本人の連携解除と会社全体の停止は別の操作。
- 完了の返信を確認してから、自分で撮影した写真（JPEG、PNG、WebP）またはPDFを新しく添付する。1回10件まで、1件10MBまで。HEICには従来のWeb提出を利用する。添付はSlackにも残る。
- 1件ごとに経理専用ボードの「書類」に未着手カードができる。「原資料と仕訳を開く」でAI下書きを確認し、必要な修正後に保存する。タスクを完了にしても仕訳は確定しない。読み取りに失敗した場合も経理担当が原資料を確認する。
- 同一内容の再送は二重登録しない。再撮影した写真など、ファイルの中身が変わった場合は同じ取引の重複がないか確かめる。

## 運用上の注意

- 返信が来ないときは、導入先とボットDM、URLの Verified、イベント `message.im`、トークン権限、本人の所属と連携状態、帳簿のキューの順に確認する。チャンネルの投稿や第三者のファイルは対象外。
- 接続設定の差し替え・停止は社長だけが行う。社員全員の連携、未使用のコード、旧接続の未処理ジョブは無効になる。受け付け済みの帳票とカードは残る。漏えいが疑われる場合は停止し、Slack側でも鍵とトークンを更新する。
- 署名は[Slackの署名検証手順](https://docs.slack.dev/authentication/verifying-requests-from-slack/)に従う。イベントIDを記録して[再配信](https://docs.slack.dev/apis/events-api/)を判別する。実ファイルは署名イベントのURLを信用せず、[files.info](https://docs.slack.dev/reference/methods/files.info/)で所有者と配布先を照合して取得する。
- 本番は同一MySQL接続のdatabaseキュー（after_commit=false）を利用する。受付とキュー投入、原資料・経理カード・AIジョブ投入はそれぞれ同じ取引で確定する。他のキュードライバーに切り替える前に、整合性と再送時の動作を再検討する。
