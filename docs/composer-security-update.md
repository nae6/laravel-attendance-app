# Composer依存パッケージのセキュリティ更新手順書

## 1. 適用範囲

Laravel、Symfony、認証・暗号関連ライブラリ等の直接依存・間接依存を対象とする。影響評価、優先度、Issue管理、完了条件は [セキュリティ更新手順書](security-update.md) に従う。単純なパッチ更新は [パッチ更新手順書](patch-update.md) を利用できる。

コマンドはリポジトリルートから実行し、PHPコンテナの作業ディレクトリがComposerプロジェクトであることを確認する。

## 2. 依存関係の基本

- composer.json：直接依存と許容バージョンの制約。
- composer.lock：解決済みの直接・間接依存の具体的なバージョン。
- vendor：実際にインストールされた依存パッケージ。

composer install は通常lockに従ってインストールし、composer update は依存関係を再解決してlockを更新する。間接依存を更新するためだけにcomposer.jsonへ直接依存を追加しない。

## 3. 更新前の状態と監査

```bash
git status
git log -1 --oneline
docker compose exec php composer --version
docker compose exec php composer validate
docker compose exec php composer show --locked
docker compose exec php composer audit --locked
docker compose exec php composer check-platform-reqs
docker compose exec php php artisan test
```

監査結果をJSONで保存する例（ホスト側のリポジトリ外に保存）：

```bash
mkdir -p ../attendance-management-backups
docker compose exec -T php composer audit --locked --format=json > ../attendance-management-backups/composer-audit-before.json
```

監査の非ゼロ終了コードは脆弱性検出等でも発生する。通信・実行エラーと区別し、JSONが正常に取得できたか確認する。監査日時、Composerバージョン、lockのGit状態、開発依存を含むかを記録する。vendorの状態を調べる場合は composer audit（--lockedなし）も実施する。

## 4. アドバイザリの影響評価

CVEまたはGHSA・PKSA等のアドバイザリID、パッケージ、影響範囲、修正版、公開・更新日、重大度の根拠を記録する。同一アドバイザリの別IDを重複計上しない。CVEや重大度がない場合は未確認とし、推測で補わない。

公式アドバイザリと実際の利用経路を照合する。認証、署名、証明書、CBOR等では、該当機能の有効化、入力の到達可能性、認証要否、検証処理を確認する。間接依存であることや機能名が見当たらないことだけで影響なしとしない。

## 5. 依存関係・制約の調査

以下は例。実際のパッケージ名と修正版に置き換える。

```bash
docker compose exec php composer show --locked symfony/http-foundation
docker compose exec php composer why symfony/http-foundation --tree
docker compose exec php composer outdated --direct
docker compose exec php composer prohibits symfony/http-foundation '<修正版>' --tree
```

why は導入経路、prohibits（why-not）は指定バージョンを妨げる制約を調べる。lockとvendorが一致していることを確認し、必要に応じて --locked を利用する。PHP要件、親パッケージの制約、公式アップグレードガイドを確認する。

修正版が制約内にない場合は、親パッケージ更新やcomposer.jsonの制約変更を別途評価する。メジャー更新はパッチ更新として扱わない。

## 6. 更新範囲の決定とdry-run

対象を限定し、必要な場合のみ依存関係を含める。

```bash
docker compose exec php composer update symfony/http-foundation --dry-run
docker compose exec php composer update symfony/http-foundation --with-all-dependencies --minimal-changes --dry-run
```

--with-all-dependencies（-W）はルート要件に含まれる依存も制約内で更新可能にする。--minimal-changes（-m）は依存関係の不要な変更を抑えるが、指定対象の更新を特定のパッチに固定するものではない。利用可能なオプションは composer update --help で確認する。

更新候補、追加・削除・更新されるパッケージ、バージョン差、修正対象を確認する。必要に応じて既存制約と互換性のある一時的なバージョン指定を利用する。依存解決が失敗した場合は原因を調査し、セキュリティブロックやプラットフォーム要件を安易に無効化しない。

複数Issueの対象が同時に更新される場合は、関連Issueに結果を共有し、後続Issueで同じ更新を繰り返さない。

## 7. 更新の実施

dry-runで承認した対象・オプションと同じ条件で実行する。

```bash
docker compose exec php composer update symfony/http-foundation --with-all-dependencies --minimal-changes
git diff -- src/composer.json src/composer.lock
docker compose exec php composer validate
docker compose exec php composer check-platform-reqs
```

上記は -W と -m が必要と判断した場合の例。不要なら指定しない。全体更新は対象限定で解決できない理由を確認してから判断する。

PHPコンテナにはGitがない構成のため、VCS取得が必要な場合は取得方法を確認する。認証情報をログやIssueに掲載しない。

## 8. 更新後の監査とテスト

```bash
docker compose exec php composer audit --locked
docker compose exec -T php composer audit --locked --format=json > ../attendance-management-backups/composer-audit-after.json
docker compose exec php composer audit
docker compose exec php php artisan test
```

更新前後で同じ監査条件を用い、アドバイザリIDとパッケージ単位で比較する。監査データベースの更新により件数が変わる可能性も考慮する。対象パッケージの実際の導入版と公式修正版を照合する。

認証関連では実際に利用するログイン、ログアウト、メール認証、権限チェック、署名検証等の正常系・異常系を確認する。未使用機能は利用状況の根拠を記録する。テスト用DBを確認し、通常の回帰確認で migrate:fresh を実行しない。

## 9. 残存リスクと最終監査

各アドバイザリを修正済み、成立条件に非該当、修正版未公開、対応保留、別Issueで対応等に分類する。非該当や保留は修正済みと区別し、根拠と再確認条件を残す。新規検出は既存Issueとの重複を確認する。

複数Issueの対応後はlock全体を再監査し、未解消項目と新規項目を整理する。件数ゼロだけを完了条件としない。

## 10. ロールバックと記録

更新前のcomposer.jsonとcomposer.lockを復元し、composer install で依存関係を復元する。共有済み変更は原則git revertを用いる。DB変更を伴う場合は [バックアップ・復旧手順書](backup-and-restore.md) に従う。

共通手順書の記録ルールに従い、依存経路、dry-run結果、更新前後のバージョン・監査結果、差分、テスト、残存リスクを記録する。

完了条件は共通手順書に加え、lockと実際の導入状態の整合、意図しない依存更新がないこと、対象アドバイザリの対応状況が明確であることとする。

## 11. 公式資料

- [Composer CLI](https://getcomposer.org/doc/03-cli.md)
- [Composer Basic Usage](https://getcomposer.org/doc/01-basic-usage.md)
- [Composer Versions and Constraints](https://getcomposer.org/doc/articles/versions.md)
- [Laravel Security Advisories](https://github.com/laravel/framework/security/advisories)
- [Symfony Security Advisories](https://symfony.com/blog/category/security-advisories)
- [GitHub Advisory Database](https://github.com/advisories)
