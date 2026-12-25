#!/usr/bin/env bash
# 配布用の zip を作る。合言葉・データ・デモの設定と見本は入れない。
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-bouchu.zip; tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT; d="$tmp/kurage-bouchu"
mkdir -p "$d/public" "$d/docs" "$d/tests" "$d/scripts" "$d/data"
cp public/kbouchu.php public/kbouchu_seido.php public/kbouchu_chart.php public/kbouchu_print.php public/kbouchu_mcp.php public/kbouchu_config.php.example public/kbouchu-mascot.png public/.htaccess "$d/public/"
cp README.md LICENSE "$d/"; cp data/NOTICE.md "$d/data/"; cp docs/01_setup.md docs/02_ai_mcp.md docs/03_sources.md "$d/docs/"
cp tests/logic_cli.php tests/verify_egov.py tests/serve_local.sh tests/e2e.py "$d/tests/"
cp scripts/export_sources.php scripts/egov_fetch.py scripts/egov_text.py scripts/egov_find.py scripts/egov_show.py "$d/scripts/"
for f in "$d"/public/*.php; do php -l "$f" >/dev/null; done
if find "$d" \( -name '*.sqlite*' -o -name 'kbouchu_config.php' -o -name 'kbouchu_data' -o -name 'demo_seed' -o -name '.env*' -o -name '__pycache__' \) | grep -q .; then echo "設定かデータが混ざった。止める" >&2; exit 1; fi
if grep -rqE "sk-[A-Za-z0-9]{20}|BC_(API_TOKEN|PASS|PASS_FIELD)', *'[^'\$（]{12,}|/home/[a-z]+/|192\.168\." "$d"; then echo "鍵か社内の場所らしい文字がある。止める" >&2; exit 1; fi
for p in $(sed -n '/^## 中身/,/^## 試験/p' README.md | grep -oE '^\| `[^`]+`' | tr -d '|` '); do [ -e "$d/$p" ] || { echo "README の $p が zip に無い。止める" >&2; exit 1; }; done
rm -f "$out"; (cd "$tmp" && zip -qrX - kurage-bouchu) > "$out"; unzip -l "$out"
