# Docker・OSパッケージのセキュリティ更新手順書

## 1. 適用範囲

PHP、Nginx、MySQL、Mailpitの公式ベースイメージおよびプロジェクトでビルドするイメージを対象とする。影響評価、優先度、記録、完了条件の共通ルールは [セキュリティ更新手順書](security-update.md) に従う。単純なパッチ更新は [パッチ更新手順書](patch-update.md) を利用できる。

以下はリポジトリルートで実行する。サービス名、タグ、パッケージ名は実際の構成に合わせる。

## 2. 更新前の状態を記録する

```bash
git status
docker compose ps
docker compose config --images
docker compose images
docker compose exec nginx nginx -v
docker compose exec nginx nginx -V
docker compose exec php php -v
```

対象サービスの稼働コンテナからイメージIDを取得する例：

```bash
CID=$(docker compose ps -q nginx)
IMAGE_ID=$(docker inspect --format '{{.Image}}' "$CID")
docker image inspect "$IMAGE_ID" --format '{{.Id}} {{.Os}}/{{.Architecture}} {{json .RepoDigests}}'
docker compose exec nginx cat /etc/os-release
```

タグは可変の名前、Digestはレジストリ上の内容を識別する値、Image IDはローカルイメージの設定オブジェクトの識別子である。マルチプラットフォームのインデックスDigestと個別プラットフォームのマニフェストDigestを区別する。自作イメージではRepoDigestsが空の場合もある。

更新前のID、タグ、OS、アーキテクチャ、検査日時を記録する。必要に応じて旧イメージを退避タグで保全する（[パッチ更新手順書](patch-update.md)）。永続データの変更を伴う場合は [バックアップ・復旧手順書](backup-and-restore.md) に従う。

## 3. 脆弱性を検査する

```bash
docker scout quickview "local://$IMAGE_ID"
docker scout cves --only-severity critical,high "local://$IMAGE_ID"
docker scout cves --only-severity critical,high --only-fixed "local://$IMAGE_ID"
```

ID指定が利用環境で解決できない場合は、同じIDを指すローカルタグを指定する。検査対象が実際の稼働イメージと一致することを確認する。対象CVEが表示されない場合は重大度フィルタなしでも確認する。--only-fixed は検査ツールが修正版ありと判定した項目の抽出であり、未表示は安全を意味しない。

CVE、パッケージ、導入済みバージョン、修正版、重大度の情報源、成立条件を記録する。件数だけで修正を判断しない。

### 3.1 対象CVEと公式情報の照合

重大度の違いによる見落としを避けるため、対象CVEを指定して全重大度で検査する。

```bash
# 例：対象CVEに置き換える（複数指定はカンマ区切り）
docker scout cves --only-cve-id CVE-2026-141132,CVE-2026-141133 "local://$IMAGE_ID"
```

Scoutの結果と公式アドバイザリが一致しない場合は、次の順で確認する。

1. CVE単位で、検査対象のパッケージ名・導入済みバージョン・重大度・修正版表示を記録する。
2. パッケージの実際の配布元を確認する。ベースOSがDebianでも、ベンダー独自のリポジトリから導入したパッケージがDebian公式パッケージと同じ修正状況とは限らない。
3. 配布元の公式アドバイザリ・修正済みバージョンと、稼働中のパッケージやアプリケーションの実行版を照合する。

```bash
# Debian系の例：Nginxパッケージの版と配布元
docker compose exec nginx dpkg-query -W -f='${Package}\t${Version}\t${Maintainer}\t${Source}\n' nginx
docker compose exec nginx nginx -v
```

公式の修正済みバージョンが実際に適用されていると確認できる場合も、Scoutの検出結果を「未検出」と書き換えず、表示差・判断根拠・再確認条件を記録する。配布元や修正状況が特定できなければ未確認として扱い、安易に検出を除外しない。

実例：[#179](https://github.com/nae6/laravel-attendance-app/pull/179) ではF5配布のNginx 1.30.9を使用。公式で修正済みの6件がScoutでMedium／not fixedと表示されたため、Debian配布版との違いを確認し、[Nginx公式アドバイザリ](https://nginx.org/en/security_advisories.html)と実行版を根拠に判定した。

## 4. OSパッケージの修正状況を確認する

実際のベースOSを特定してから、そのディストリビューションのアドバイザリを参照する。

| OS | 確認例 | 公式情報 |
|---|---|---|
| Debian | `dpkg-query -W openssl libssl3t64` | [Debian Security Tracker](https://security-tracker.debian.org/tracker/) |
| Oracle Linux等RPM系 | `rpm -q openssl openssl-libs` | [Oracle Linux Errata](https://linux.oracle.com/errata/) |
| Alpine | `apk info -v openssl libssl3` | [Alpine SecDB](https://secdb.alpinelinux.org/) |

コマンドは対象コンテナ内で実行する。パッケージ名やツールが存在しない場合は実際のOS・構成を確認する。最小イメージではシェルやパッケージ管理ツールがない場合もあり、SBOMやビルド情報を利用する。

Debianの例：

```bash
docker compose exec php dpkg-query -W openssl libssl3t64
```

Debianの修正版との比較には、対象OS内で `dpkg --compare-versions "$installed" ge "$fixed"` を使用する（変数には実際のバージョンを設定する）。終了コード0は比較条件が真であることを示す。同一ディストリビューション・リリース・対象パッケージの修正版と比較する。

上流のバージョン番号だけで判定しない。ディストリビューションが修正をバックポートしている場合がある。OSパッケージの修正と、アプリケーションが実際にリンク・同梱するライブラリの修正を区別する。必要に応じてビルド情報やリンク情報を確認する。

### 4.1 実行時のライブラリ版を確認する（OpenSSLの例）

アプリケーションのビルド時に使用されたライブラリ版と、実行時に動的リンクされるライブラリ版は異なる場合がある。コンテナの再作成後、パッケージ版に加えて実行時の版とリンク先を確認する。

```bash
docker compose exec nginx nginx -V
docker compose exec nginx openssl version
docker compose exec nginx dpkg-query -W openssl libssl3t64
docker compose exec nginx sh -c 'ldd /usr/sbin/nginx | grep -E "lib(ssl|crypto)"'

docker compose exec php php -i | grep -E 'OpenSSL (Library|Header) Version'
docker compose exec php dpkg-query -W openssl libssl3t64
```

- `nginx -V` の `built with OpenSSL` はビルド時の版、`running with OpenSSL` が表示される場合は実行時の版を示す。
- PHPの `OpenSSL Library Version` は利用ライブラリ版、`Header Version` はビルド時のヘッダー版を示す。
- `openssl version` はCLI自身の版であり、NginxやPHPがその版を使うことの証明にはならない。`ldd` は信頼できる導入済み実行ファイルのリンク先確認に利用する。静的リンク等の場合はビルド情報により別途確認する。
- 実行時の版・配布元のパッケージ修正版・対象CVEの再検査をそろえて判定する。版の違いがあるだけで脆弱性が残っているとは判断しない。

実例：[#179](https://github.com/nae6/laravel-attendance-app/pull/179) ではNginxのビルド時OpenSSLは3.5.7、実行時は3.5.10。動的リンク先とDebianの修正版 `3.5.10-1~deb13u1` の適用を確認した。

## 5. 公式イメージへの反映を確認する

1. 上流公式アドバイザリとOSの修正版を確認する。
2. Docker Official Imagesのタグ定義と配信状況を確認する。
3. 対象プラットフォームのマニフェストを確認する。
4. 候補イメージのパッケージとScout結果を確認する。

```bash
# 例：実際の更新候補タグに置き換える
docker buildx imagetools inspect nginx:1.30
docker pull --platform linux/arm64 nginx:1.30
docker run --rm --platform linux/arm64 --entrypoint nginx nginx:1.30 -v
docker run --rm --platform linux/arm64 --entrypoint dpkg-query nginx:1.30 -W openssl
docker scout cves --platform linux/arm64 --only-severity critical,high nginx:1.30
```

例はDebian系Nginxイメージを想定する。linux/arm64を優先するが実際の配備先に合わせる。pullはローカルタグを更新するため、先に旧イメージを保全する。候補イメージの検査は稼働中のコンテナの検査とは別である。

上流修正公開、OS修正公開、公式イメージ反映、自作イメージ反映、稼働コンテナ反映を別々に判定する。

## 6. 更新方法を決定する

公式イメージによる修正を優先する。同じタグでもDigestが変われば修正が含まれる可能性がある。固定タグの場合は修正版へ変更する。

未反映の場合は、公式イメージを待つ、設定による緩和、Dockerfileでの限定的なOSパッケージ更新を比較する。暫定更新は公式リポジトリの修正版、互換性、再現性を確認し、撤去条件を記録する。稼働コンテナ内だけでパッケージを更新して恒久対応としない。

## 7. 更新・再作成

Dockerfileでビルドするサービスの例：

```bash
docker compose build --pull nginx
docker compose up -d --no-deps --force-recreate nginx
```

キャッシュが修正反映を妨げる場合は必要性を確認して --no-cache を追加する。Composeでイメージを直接指定する場合は、対象タグを確認したうえで：

```bash
docker compose pull mailpit
docker compose up -d --no-deps --force-recreate mailpit
```

対象外のサービスは意図的に更新しない。MySQLは公式アップグレード条件、バックアップ、復元テストを先に確認する。docker compose down -v は実行しない。

## 8. 更新後の検証

第2〜4章を新しい稼働イメージに対して再実行する。対象CVEごとに修正状況を照合し、新規Critical/Highと残存リスクを確認する。

| サービス | 追加確認 |
|---|---|
| Nginx | nginx -v、nginx -t、nginx -V、必要な設定（nginx -T）、HTTP応答、FastCGI経由の画面表示 |
| PHP | php -v、php-fpm -v、php -m、composer check-platform-reqs |
| MySQL | SELECT VERSION()、DB接続、データ整合性、マイグレーション状態 |
| Mailpit | 起動ログ、Web UI、SMTP送信・受信、メール認証 |

```bash
docker compose exec nginx nginx -t
docker compose logs --tail=100 nginx
docker compose exec php php artisan test
git diff -- src/composer.json src/composer.lock
```

設定出力やログの秘密情報は共有前に除去する。テスト用DBを確認し、既存データを初期化しない。関連機能のブラウザ確認も実施する。

## 9. 記録・復旧・完了

共通手順書の記録ルールに従い、更新前後のイメージID・Digest（取得可能な場合）、OSパッケージ、対象CVE、検査結果、動作確認、残存リスクを記録する。Git差分がない再ビルドの場合も、実行環境の変更と再現方法をIssueに残す。

問題があれば旧設定と保全したイメージで復旧する。MySQLの更新済みデータ領域を旧版で安易に再利用しない。復旧後も脆弱性の再発を記録する。

完了条件は共通手順書に加え、実際の稼働イメージに修正が反映されたこと、または未解消の理由と再確認条件が明確であることとする。

## 10. 公式資料

- [Docker Scout CLI](https://docs.docker.com/reference/cli/docker/scout/)
- [Docker Compose CLI](https://docs.docker.com/reference/cli/docker/compose/)
- [Docker Official Images](https://github.com/docker-library/official-images)
- [Buildx imagetools inspect](https://docs.docker.com/reference/cli/docker/buildx/imagetools/inspect/)
- [Nginx Security Advisories](https://nginx.org/en/security_advisories.html)
- [PHP ChangeLog](https://www.php.net/ChangeLog-8.php)
- [OpenSSL Vulnerabilities](https://openssl-library.org/news/vulnerabilities/)
- [MySQL Reference Manual](https://dev.mysql.com/doc/refman/8.4/en/)
- [Mailpit Releases](https://github.com/axllent/mailpit/releases)
