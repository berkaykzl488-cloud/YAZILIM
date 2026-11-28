#!/usr/bin/env bash
# Yükseltme zinciri + büyük yedek tatbikatı (P8). Canlı sitenin yolu: 0.2.0 (P0b) kuruldu, her sürüm üzerine kopyalandı.
#   1. 0.2.0 kurulur (kurulum sihirbazı), Türkçe/emoji veri girilir.
#   2. Sırayla 0.3.0 → 0.4.0 → 0.5.0 → 0.6.0 → 0.6.1 → 0.6.4 → 0.7.0 → çalışma ağacı (güncel) dosyaları üzerine kopyalanır;
#      her adımda ilk istek Updater'ı çalıştırır: hata yok, imza güncel, veri korunur, yönetici girebilir; P2'den sonra bakiye eklenir.
#   3. Sonda: canlı şema = taze kurulum şeması (öz-sınamanın şema adımı; tür farkı yok), defter tutarlı, tüm öz-sınama adımları geçer.
#   4. Büyük yedek: ~40 MB Türkçe + emoji satır, sunucu memory_limit=64M; döküm parça parça, silme → geri yükleme → aynı veri.
# Kullanım: bash tests/http/upgrade.sh  |  YP_TEST_DB=mysql bash tests/http/upgrade.sh   (gerekenler: php 8.1+ gd zlib, curl, jq, git, gzip)
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
PORT="${PORT:-$((31500 + RANDOM % 1500))}"
RUN="$(mktemp -d "${TMPDIR:-/tmp}/yp-upg-XXXXXX")"
B="http://127.0.0.1:$PORT"
SLOG="$RUN/server.log"
CHAIN="${CHAIN:-d49e772:0.3.0 a905dd8:0.4.0 1ef6794:0.5.0 0899893:0.6.0 5e04d12:0.6.1 b72f3a0:0.6.4 740b18b:0.7.0}"
FIRST="${FIRST:-56f5c9c}"
BIG="${BIG:-26000}"

mkdir -p "$RUN/storage" "$RUN/uploads"
if ! git -C "$REPO" cat-file -e "$FIRST^{commit}" 2>/dev/null; then echo "(atlandı: $FIRST git geçmişinde yok)"; exit 0; fi
git -C "$REPO" archive "$FIRST" app api kurulum storage/.htaccess storage/index.php | tar -x -C "$RUN"
cp "$REPO/uploads/.htaccess" "$REPO/uploads/index.php" "$RUN/uploads/"
rm -rf "$RUN/api/data/rl" "$RUN/api/data/log"
. "$REPO/tests/http/_db.sh"
YP_TEST=1 PHP_CLI_SERVER_WORKERS=4 php -d display_errors=0 -d log_errors=1 -d memory_limit=64M -d max_execution_time=120 -d sendmail_path=/bin/true \
  -d upload_max_filesize=64M -d post_max_size=64M -S 127.0.0.1:$PORT -t "$RUN" "$REPO/tests/http/router.php" >"$SLOG" 2>&1 &
SRV=$!
cleanup() { kill $SRV 2>/dev/null; wait $SRV 2>/dev/null; [ "${KEEP:-0}" = 1 ] && echo "çalışma klasörü: $RUN" || rm -rf "$RUN"; db_drop; }
trap cleanup EXIT
for i in $(seq 1 60); do curl -s -o /dev/null "$B/api/durum.php" && break; sleep 0.1; done

PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "PASS  $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL  $1"; [ -n "${2:-}" ] && echo "      → ${2:0:900}"; }
chk() { if eval "$2"; then ok "$1"; else bad "$1" "${BODY:-}"; fi; }
j()   { echo "$BODY" | jq -r "$1" 2>/dev/null; }
url() { local p="$1" q=""; case "$p" in *\?*) q="&${p#*\?}"; p="${p%%\?*}";; esac; echo "$B/api/v1/index.php?r=$p$q"; }
api() {
  local jar="$1" m="$2" p="$3" d="${4:-}"; shift 4 2>/dev/null || shift $#
  local out args=(-s -b "$jar" -c "$jar" -X "$m" -w '\n%{http_code}')
  [ -n "$d" ] && args+=(-H 'Content-Type: application/json' --data "$d")
  out=$(curl "${args[@]}" "$@" "$(url "$p")")
  CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}
kur() {
  local jar="$1"; shift
  local csrf; csrf=$(curl -s -b "$jar" -c "$jar" "$B/kurulum/" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')
  local args=(-s -L -b "$jar" -c "$jar" -w '\n%{http_code}' --data-urlencode "csrf=$csrf")
  for kv in "$@"; do args+=(--data-urlencode "$kv"); done
  local out; out=$(curl "${args[@]}" "$B/kurulum/")
  CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}
csrf_of() { api "$1" GET boot ""; j .data.csrf; }
reg() { local jar="$1" name="$2" mail="$3" tel="$4" ad="$5" soyad="$6"; local cs; cs=$(csrf_of "$jar")
  api "$jar" POST auth/register "{\"name\":\"$name\",\"email\":\"$mail\",\"tel\":\"$tel\",\"ad\":\"$ad\",\"soyad\":\"$soyad\",\"password\":\"Uye-Sifre-123\"}" -H "X-CSRF-Token: $cs"; }
login_adm() { CS_ADM=$(csrf_of "$J_ADM"); api "$J_ADM" POST auth/login "{\"login\":\"yonetici\",\"password\":\"$APW\"}" -H "X-CSRF-Token: $CS_ADM"; CS_ADM="$(j .data.csrf)"; }
upf() { local out; out=$(curl -s -b "$1" -c "$1" -X POST -H "X-CSRF-Token: $2" -F "file=@$3" -w '\n%{http_code}' "$(url "$4")"); CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"; }
step() { api "$J_ADM" POST admin/selftest/run "{\"step\":\"$1\",\"id\":\"$2\"}" -H "X-CSRF-Token: $CS_ADM"; }
fails() { echo "$BODY" | jq -r '[.data.checks[] | select(.ok!=true) | (.n + ": " + .d)] | join(" | ")' 2>/dev/null; }
users_sig() { sq "SELECT COUNT(*)||'|'||GROUP_CONCAT(name||'/'||ad||'/'||soyad, ';') FROM (SELECT name, ad, soyad FROM yp_users ORDER BY id)"; }
SITE_NAME='Yang Pazarı 🐉 İğdır Şişli Çağrı Öğün Ülkü'
J_K="$RUN/k.jar"; J_ADM="$RUN/adm.jar"; J_A="$RUN/a.jar"; J_B="$RUN/b.jar"; J_X="$RUN/x.jar"
APW='Yonetici-Sifre-2026'

echo "=== 1. Kurulum: $FIRST ($(git -C "$REPO" show "$FIRST:app/bootstrap.php" | grep -o "YP_APP_VERSION', '[^']*" | cut -d"'" -f3)) ==="
kur "$J_K" action=env
kur "$J_K" action=dbsave "${DB_KUR[@]}"
kur "$J_K" action=schema
kur "$J_K" action=site "site_name=$SITE_NAME" site_url="http://127.0.0.1:$PORT"
kur "$J_K" action=admin name=Yonetici email=admin@yangpazar.com "password=$APW" "password2=$APW"
kur "$J_K" action=finish
chk "kurulum tamam" '[ -f "$RUN/storage/kurulum_tamam.php" ]'
reg "$J_A" Cagri_Isik a@ornek.com "0555 111 55 01" "Çağrı İlkay" "Işık Öğütçü"; UA="$(j .data.me.id)"
reg "$J_B" Sukru_Ulku b@ornek.com "0555 111 55 02" "Şükrü" "Ülkü Çelik"; UB="$(j .data.me.id)"
login_adm
chk "0.2.0: üyeler (Türkçe ad/soyad), yönetici girişi" '[ -n "$UA" ] && [ "$UA" != null ] && [ "$UB" != null ] && [ "$(j .data.me.admin)" = true ]'
USIG0=$(users_sig)
api "$J_X" GET boot ""
chk "0.2.0: site adı (Türkçe + emoji)" '[ "$(j .data.set.siteName)" = "$SITE_NAME" ]'
if [ "$YPT_DB" = mysql ]; then
  chk "0.2.0 (MariaDB, sunucu latin1): tablolar utf8mb4_unicode_ci açıldı" '[ "$(sq "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_COLLATION<>'\''utf8mb4_unicode_ci'\''")" = 0 ] && [ "$(sq "SELECT @@character_set_server")" = latin1 ]'
fi

N_AUD=0; MONEY=0; PREV="$FIRST"
for pair in $CHAIN; do
  ref="${pair%%:*}"; ver="${pair#*:}"
  echo "=== 2. Yükseltme $ver ($ref) ==="
  if ! git -C "$REPO" cat-file -e "$ref^{commit}" 2>/dev/null; then echo "(atlandı: $ref yok)"; continue; fi
  git -C "$REPO" archive "$ref" app api | tar -x -C "$RUN"   # üzerine kopyalama (canlıdaki gibi; silinen dosyalar kalır)
  rm -rf "$RUN/api/data/rl" "$RUN/api/data/log"
  sleep 3   # php -S işçilerinin opcache'i (revalidate_freq=2) eski dosyaları bıraksın
  api "$J_X" GET boot ""
  MARK=$(cat "$RUN/storage/cache/schema_ver.txt" 2>/dev/null)
  ERRS=$(grep -h "\[hata\]" "$RUN"/storage/log/*.log 2>/dev/null | head -3)
  chk "$ver: ilk istek 200, Updater imzası yazıldı (başarısız değil), günlükte hata yok" '[ "$CODE" = 200 ] && [ -n "$MARK" ] && [ "${MARK#fail:}" = "$MARK" ] && [ -z "$ERRS" ]'
  [ -z "$ERRS" ] || echo "      $ERRS"
  chk "$ver: veri korundu (üyeler, Türkçe ad/soyad, site adı)" '[ "$(users_sig)" = "$USIG0" ] && [ "$(j .data.set.siteName)" = "$SITE_NAME" ]'
  login_adm
  chk "$ver: yönetici girişi" '[ "$(j .data.me.admin)" = true ]'
  if [ "$MONEY" = 0 ] && git -C "$REPO" show "$ref:app/routes/65_admin_money.php" >/dev/null 2>&1; then
    api "$J_ADM" POST admin/balance '{"user":"Cagri_Isik","amount":321.45,"w":true,"note":"Havale — Çağrı 🐉"}' -H "X-CSRF-Token: $CS_ADM"
    api "$J_ADM" POST admin/balance '{"user":"Sukru_Ulku","amount":50,"w":false,"note":"Kampanya"}' -H "X-CSRF-Token: $CS_ADM"
    MONEY=1
    chk "$ver: bakiye eklendi (kuruş BIGINT)" '[ "$(sq "SELECT cash FROM yp_wallets WHERE user_id=${UA#u}")" = 32145 ] && [ "$(sq "SELECT credit FROM yp_wallets WHERE user_id=${UB#u}")" = 5000 ]'
  fi
  if [ "$MONEY" = 1 ]; then
    chk "$ver: cüzdanlar korundu" '[ "$(sq "SELECT cash||'\''/'\''||credit FROM yp_wallets WHERE user_id=${UA#u}")" = "32145/0" ] && [ "$(sq "SELECT cash||'\''/'\''||credit FROM yp_wallets WHERE user_id=${UB#u}")" = "0/5000" ]'
  fi
  PREV="$ref"
done

echo "=== 3. Güncel kod (çalışma ağacı) ==="
cp -a "$REPO/app" "$REPO/api" "$REPO/kurulum" "$RUN/"
rm -rf "$RUN/api/data/rl" "$RUN/api/data/log"
sleep 3
api "$J_X" GET boot ""
MARK=$(cat "$RUN/storage/cache/schema_ver.txt" 2>/dev/null); ERRS=$(grep -h "\[hata\]" "$RUN"/storage/log/*.log 2>/dev/null | head -3)
chk "güncel: ilk istek 200, imza güncel, hata yok" '[ "$CODE" = 200 ] && [ "${MARK#fail:}" = "$MARK" ] && [ -z "$ERRS" ]'
[ -z "$ERRS" ] || echo "      $ERRS"
chk "güncel: üyeler, site adı, cüzdanlar korundu" '[ "$(users_sig)" = "$USIG0" ] && [ "$(j .data.set.siteName)" = "$SITE_NAME" ] && [ "$(sq "SELECT cash FROM yp_wallets WHERE user_id=${UA#u}")" = 32145 ]'
chk "güncel: tüm göçler uygulandı" '[ "$(sq "SELECT COUNT(*) FROM yp_schema_migrations WHERE version LIKE '\''m:%'\''")" = "$(ls "$REPO"/app/migrations/[0-9][0-9][0-9][0-9]_*.php | wc -l)" ]'
login_adm
api "$J_ADM" POST admin/money/check '{}' -H "X-CSRF-Token: $CS_ADM"
chk "güncel: defter tutarlılık denetimi" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ]'
api "$J_ADM" GET admin/maint ""
chk "güncel: Bakım › sürüm durumu güncel, bekleyen göç yok" '[ "$CODE" = 200 ] && [ "$(j .data.upToDate)" = true ] && [ "$(j ".data.pending | length")" = 0 ]'

echo "=== 4. Öz-sınama yükseltilmiş veritabanında (canlı şema = taze şema) ==="
api "$J_ADM" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_ADM"; ID="$(j .data.id)"
for s in schema charset parity locks backup cleanup; do
  step "$s" "$ID"
  if [ "$s" = schema ]; then
    chk "öz-sınama schema: eksik tablo/sütun yok VE sütun türleri taze kurulumla aynı (uyarı da yok)" '[ "$(j .data.ok)" = true ] && [ "$(j "[.data.checks[] | select(.ok!=true)] | length")" = 0 ]'
  elif [ "$s" = locks ] && [ "$YPT_DB" != mysql ]; then
    chk "öz-sınama locks: SQLite'ta atlandı" '[ "$(j .data.ok)" = true ]'
  else
    chk "öz-sınama $s: geçti" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ]'
  fi
  [ "$(j .data.ok)" = true ] && [ "$(j "[.data.checks[] | select(.ok!=true)] | length")" = 0 ] || echo "      $(fails)"
done

echo "=== 5. Büyük yedek: $BIG satır (~$((BIG * 15 / 10000)) MB), memory_limit=64M ==="
api "$J_ADM" POST admin/posts '{"title":"Rehber: İğdır’da Şükrü’nün 🐉 yang ipuçları","body":"Çok **önemli**: Işık ve gölge — “tırnak” ‘tek’ 🎉👍🏽","on":true}' -H "X-CSRF-Token: $CS_ADM"
POST_ID="$(j .data.post.id)"
BYTES=$(php "$YPT_SQ" fill "$BIG")
chk "büyük tablo dolduruldu ($((BYTES / 1048576)) MB metin)" '[ "$(sq "SELECT COUNT(*) FROM yp_audit_log WHERE action='\''bigfill'\''")" = "$BIG" ]'
SIG_AUD=$(sq "SELECT COUNT(*)||':'||SUM(LENGTH(data))||':'||MAX(entity_id) FROM yp_audit_log WHERE action='bigfill'")
ROW_77=$(sq "SELECT data FROM yp_audit_log WHERE action='bigfill' AND entity_id='7777'")
SNAP_B=$(db_snapshot "yp_users,yp_settings,yp_audit_log,yp_cron_runs,yp_backups,yp_outbox,yp_idempotency_keys,yp_auth_challenges" | jq -c 'with_entries(select(.key|test("^yp_(journal|postings|wallets|accounts|posts|pages|servers|gateways|schema_migrations)$")))')
P_BODY=$(sq "SELECT body FROM yp_posts WHERE title LIKE 'Rehber: İğdır%'")
T0=$(date +%s)
api "$J_ADM" POST admin/backups '{}' -H "X-CSRF-Token: $CS_ADM"
BK="$(j .data.created.id)"; BF="$(j .data.created.file)"; T1=$(date +%s)
chk "yedek alındı (64M bellek sınırında, $((T1 - T0)) sn)" '[ "$CODE" = 200 ] && [ -f "$RUN/storage/backups/$BF" ]'
NL=$(gzip -dc "$RUN/storage/backups/$BF" | grep -c '^INSERT INTO `yp_audit_log`')
MAXL=$(gzip -dc "$RUN/storage/backups/$BF" | awk '{ if (length($0) > m) m = length($0) } END { print m }')
chk "döküm parça parça: audit_log $NL INSERT satırı (≥ $((BIG / 200))), en uzun satır $((MAXL / 1024)) KB (< 1 MB)" '[ "$NL" -ge $((BIG / 200)) ] && [ "$MAXL" -lt 1048576 ]'
chk "dökümde Türkçe + emoji UTF-8 (site adı, yazı başlığı)" 'gzip -dc "$RUN/storage/backups/$BF" | grep -q "İğdır’da Şükrü’nün 🐉" && gzip -dc "$RUN/storage/backups/$BF" | grep -q "Işık ve gölge"'
api "$J_ADM" PUT admin/settings/maint '{"on":true}' -H "X-CSRF-Token: $CS_ADM"
sqx "DELETE FROM yp_postings; DELETE FROM yp_journal; UPDATE yp_wallets SET cash=0, credit=0; DELETE FROM yp_audit_log WHERE action='bigfill'; DELETE FROM yp_posts;"
chk "felaket: defter, büyük tablo, yazılar silindi" '[ "$(sq "SELECT COUNT(*) FROM yp_journal")" = 0 ] && [ "$(sq "SELECT COUNT(*) FROM yp_audit_log WHERE action='\''bigfill'\''")" = 0 ]'
T0=$(date +%s)
api "$J_ADM" POST "admin/backups/$BK/restore" '{}' -H "X-CSRF-Token: $CS_ADM"; T1=$(date +%s)
chk "geri yüklendi ($((T1 - T0)) sn), defter denetimi geçti" '[ "$CODE" = 200 ] && [ "$(j .data.restore.check.ok)" = true ] && [ "$(j .data.restore.rows)" -gt "$BIG" ]'
SNAP_A=$(db_snapshot "yp_users,yp_settings,yp_audit_log,yp_cron_runs,yp_backups,yp_outbox,yp_idempotency_keys,yp_auth_challenges" | jq -c 'with_entries(select(.key|test("^yp_(journal|postings|wallets|accounts|posts|pages|servers|gateways|schema_migrations)$")))')
chk "defter, cüzdanlar, hesaplar, yazılar, sayfalar, serverler bayt bayt aynı" '[ "$SNAP_A" = "$SNAP_B" ] && [ "$(echo "$SNAP_A" | jq length)" -ge 8 ]'
[ "$SNAP_A" = "$SNAP_B" ] || diff <(echo "$SNAP_B" | jq .) <(echo "$SNAP_A" | jq .) | head
chk "büyük tablo aynı (satır sayısı, bayt toplamı) ve Türkçe + emoji satır aynen" '[ "$(sq "SELECT COUNT(*)||'\'':'\''||SUM(LENGTH(data))||'\'':'\''||MAX(entity_id) FROM yp_audit_log WHERE action='\''bigfill'\''")" = "$SIG_AUD" ] && [ "$(sq "SELECT data FROM yp_audit_log WHERE action='\''bigfill'\'' AND entity_id='\''7777'\''")" = "$ROW_77" ] && echo "$ROW_77" | grep -q "İıĞğŞşÇçÖöÜü 🐉🎉"'
chk "üyeler ve yazı gövdesi aynen" '[ "$(users_sig)" = "$USIG0" ] && [ "$(sq "SELECT body FROM yp_posts WHERE title LIKE '\''Rehber: İğdır%'\''")" = "$P_BODY" ]'
api "$J_ADM" PUT admin/settings/maint '{"on":false}' -H "X-CSRF-Token: $CS_ADM"
api "$J_X" GET boot ""
chk "geri yüklemeden sonra site adı (Türkçe + emoji)" '[ "$(j .data.set.siteName)" = "$SITE_NAME" ]'

echo "=== 6. Günlükler ==="
ERRS=$(grep -h "\[hata\]" "$RUN"/storage/log/*.log 2>/dev/null | head -3)
chk "uygulama günlüğünde [hata] yok" '[ -z "$ERRS" ]'
[ -z "$ERRS" ] || echo "$ERRS"
PHPERR=$(grep -E "PHP (Fatal|Warning|Parse)|Allowed memory" "$SLOG" | head -3)
chk "sunucu günlüğünde PHP hatası / bellek taşması yok" '[ -z "$PHPERR" ]'
[ -z "$PHPERR" ] || echo "$PHPERR"
echo
echo "SONUÇ (yükseltme zinciri + büyük yedek, $YPT_DB): $PASS geçti, $FAIL kaldı"
[ "$FAIL" = 0 ]
