#!/usr/bin/env bash
# P8 sistem öz-sınaması (GET admin/selftest, POST admin/selftest/run, /kurulum/selftest/) HTTP testleri.
#   - yalnız yönetici + CSRF + hız sınırı; [bakim] çalışanı ve üye 403
#   - ortam bilgisi (PHP, eklentiler, veritabanı, karakter seti, sql_mode, sınırlar, cron, HTTPS)
#   - tüm adımlar geçer; MySQL/MariaDB'de kilit denemeleri de (SQLite'ta "atlandı")
#   - gerçek tablolar DEĞİŞMEZ (satır sayısı + içerik özeti öncesi/sonrası aynı), geçici tablolar silinir
#   - eski artık geçici tablolar temizlenir; geçici öneke benzemeyen tablolara dokunulmaz
# Kullanım: bash tests/http/selftest.sh                (SQLite)
#           YP_TEST_DB=mysql bash tests/http/selftest.sh (yerel MariaDB/MySQL; bkz. tests/http/_db.sh)
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
PORT="${PORT:-$((30000 + RANDOM % 1500))}"
RUN="$(mktemp -d "${TMPDIR:-/tmp}/yp-st-XXXXXX")"
B="http://127.0.0.1:$PORT"
SLOG="$RUN/server.log"

mkdir -p "$RUN/storage" "$RUN/uploads"
cp -a "$REPO/app" "$REPO/api" "$REPO/kurulum" "$RUN/"
cp "$REPO/storage/.htaccess" "$REPO/storage/index.php" "$RUN/storage/"; cp "$REPO/uploads/.htaccess" "$REPO/uploads/index.php" "$RUN/uploads/"
rm -rf "$RUN/api/data/rl" "$RUN/api/data/log"
. "$REPO/tests/http/_db.sh"
YP_TEST=1 PHP_CLI_SERVER_WORKERS=4 php -d display_errors=0 -d log_errors=1 -d sendmail_path=/bin/true -S 127.0.0.1:$PORT -t "$RUN" "$REPO/tests/http/router.php" >"$SLOG" 2>&1 &
SRV=$!
cleanup() { kill $SRV 2>/dev/null; wait $SRV 2>/dev/null; [ "${KEEP:-0}" = 1 ] && echo "çalışma klasörü: $RUN" || rm -rf "$RUN"; db_drop; }
trap cleanup EXIT
for i in $(seq 1 60); do curl -s -o /dev/null "$B/api/durum.php" && break; sleep 0.1; done

PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "PASS  $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL  $1"; [ -n "${2:-}" ] && echo "      → ${2:0:1500}"; }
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
reg() { local jar="$1" name="$2" mail="$3" tel="$4"; local cs; cs=$(csrf_of "$jar")
  api "$jar" POST auth/register "{\"name\":\"$name\",\"email\":\"$mail\",\"tel\":\"$tel\",\"ad\":\"Şükrü\",\"soyad\":\"Çağlayan\",\"password\":\"Uye-Sifre-123\"}" -H "X-CSRF-Token: $cs"; }
step() { api "$J_ADM" POST admin/selftest/run "{\"step\":\"$1\",\"id\":\"$2\"}" -H "X-CSRF-Token: $CS_ADM"; }
fails() { echo "$BODY" | jq -r '[.data.checks[] | select(.ok==false) | (.n + ": " + .d)] | join(" | ")' 2>/dev/null; }

J_K="$RUN/k.jar"; J_ADM="$RUN/adm.jar"; J_A="$RUN/a.jar"; J_S="$RUN/s.jar"; J_X="$RUN/x.jar"

echo "=== 1. Kurulum, üye, [bakim] çalışanı ==="
kur "$J_K" action=env
kur "$J_K" action=dbsave "${DB_KUR[@]}"
kur "$J_K" action=schema
kur "$J_K" action=site site_name="Yang Öz-Sınama 🐉" site_url="http://127.0.0.1:$PORT"
APW='Yonetici-Sifre-2026'
kur "$J_K" action=admin name=Yonetici email=admin@yangpazar.com "password=$APW" "password2=$APW"
kur "$J_K" action=finish
chk "kurulum tamam" '[ -f "$RUN/storage/kurulum_tamam.php" ]'
CS_ADM=$(csrf_of "$J_ADM"); api "$J_ADM" POST auth/login "{\"login\":\"yonetici\",\"password\":\"$APW\"}" -H "X-CSRF-Token: $CS_ADM"; CS_ADM="$(j .data.csrf)"
chk "yönetici girişi" '[ "$(j .data.me.admin)" = true ]'
reg "$J_A" Uye_Sukru a@ornek.com "0555 111 44 01"; CS_A="$(j .data.csrf)"
api "$J_ADM" POST admin/balance '{"user":"Uye_Sukru","amount":250,"w":true,"note":"Havale (test)"}' -H "X-CSRF-Token: $CS_ADM"
api "$J_ADM" POST admin/staff '{"name":"BakimCalisan","email":"bk@yangpazar.com","ad":"Bakım","soyad":"Ci","password":"Calisan-Sifre-9","perms":["bakim"]}' -H "X-CSRF-Token: $CS_ADM"
CS_S=$(csrf_of "$J_S"); api "$J_S" POST auth/login '{"login":"BakimCalisan","password":"Calisan-Sifre-9"}' -H "X-CSRF-Token: $CS_S"; CS_S="$(j .data.csrf)"
chk "üye (250 TL) ve [bakim] çalışanı hazır" '[ "$(sq "SELECT cash FROM yp_wallets w JOIN yp_users u ON u.id=w.user_id WHERE u.name='\''Uye_Sukru'\''")" = 25000 ] && [ -n "$CS_S" ] && [ "$CS_S" != null ]'

echo "=== 2. Sayfa: /kurulum/selftest/ ==="
H=$(curl -s -D - -o "$RUN/page.html" "$B/kurulum/selftest/")
NONCE=$(echo "$H" | grep -i '^content-security-policy:' | grep -o "nonce-[A-Za-z0-9_-]*" | head -1 | sed 's/nonce-//')
chk "sayfa 200, Türkçe, noindex, CSP nonce'lu betik" 'echo "$H" | head -1 | grep -q " 200" && grep -q "Sistem öz-sınaması" "$RUN/page.html" && echo "$H" | grep -qi "^x-robots-tag: noindex" && [ -n "$NONCE" ] && grep -q "<script nonce=\"$NONCE\">" "$RUN/page.html" && echo "$H" | grep -qi "frame-ancestors '\''none'\''"'
chk "sayfa veri içermez (veritabanı / sürüm / e-posta yok)" '! grep -q -e "admin@yangpazar.com" -e "yptest" -e "$DB_PLAIN" "$RUN/page.html"'

echo "=== 3. Yetki: yalnız yönetici + CSRF ==="
api "$J_X" GET admin/selftest ""
chk "ziyaretçi → 401/403" '[ "$CODE" = 401 ] || [ "$CODE" = 403 ]'
api "$J_A" GET admin/selftest ""
chk "üye → 403" '[ "$CODE" = 403 ]'
api "$J_S" GET admin/selftest ""
chk "[bakim] çalışanı ortamı göremez → 403 (yalnız yönetici)" '[ "$CODE" = 403 ]'
api "$J_S" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_S"
chk "[bakim] çalışanı başlatamaz → 403" '[ "$CODE" = 403 ]'
api "$J_ADM" POST admin/selftest/run '{"step":"start"}'
chk "CSRF başlığı yok → 403" '[ "$CODE" = 403 ] && [ "$(j .code)" = csrf ]'
api "$J_ADM" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_ADM" -H "Origin: https://kotu.example"
chk "başka köken → 403" '[ "$CODE" = 403 ]'

echo "=== 4. Ortam bilgisi ==="
api "$J_ADM" GET admin/selftest ""
envv() { j "[.data.env[] | select(.label==\"$1\")][0].$2"; }
chk "ortam: PHP, pdo_mysql, sodium/openssl, curl, mbstring, gd/imagick, sınırlar, cron, HTTPS" '[ "$CODE" = 200 ] && [ "$(envv "PHP sürümü" st)" = ok ] && [ "$(envv "PHP sürümü" value)" = "$(php -r "echo PHP_VERSION;")" ] && [ "$(envv "curl eklentisi" st)" = ok ] && [ "$(envv "mbstring eklentisi" st)" = ok ] && [ "$(envv "sodium / openssl (şifreleme)" st)" = ok ] && [ "$(envv "gd ya da imagick (görsel küçültme)" value)" = var ] && [ "$(envv "memory_limit" value)" != null ] && [ "$(envv "max_execution_time" value)" != null ] && [ "$(envv "Cron son çalışma" value)" != null ] && [ "$(envv "Güvenli bağlantı (HTTPS)" value)" = kapalı ] && [ "$(envv "Yükleme sınırı (upload_max_filesize / post_max_size)" value)" != null ]'
chk "ortam: sır yok (veritabanı şifresi / anahtar)" '! echo "$BODY" | grep -qF "$DB_PLAIN" || [ "$YPT_DB" = sqlite ]'
ISO="${YP_TEST_DB_ISOLATION:-READ-COMMITTED}"; NNULL=0; [ "$ISO" = READ-COMMITTED ] || NNULL=1   # REPEATABLE-READ: geri dönüş yolu (uyarı 1)
if [ "$YPT_DB" = mysql ]; then
  chk "MariaDB: sürüm, utf8mb4 bağlantı, STRICT sql_mode, $ISO, SKIP LOCKED, tablolar utf8mb4" '[ "$(envv "Veritabanı" value | grep -c "MariaDB\|MySQL")" = 1 ] && [ "$(envv "Bağlantı karakter seti (bağlantı / istemci / sonuç)" value)" = "utf8mb4 / utf8mb4 / utf8mb4" ] && envv "sql_mode (uygulama oturumu)" value | grep -q STRICT_ALL_TABLES && [ "$(envv "İşlem yalıtımı (oturum)" value)" = "$ISO" ] && [ "$(envv "SKIP LOCKED (EP kodu satışı)" st)" = ok ] && [ "$(envv "Tablolar InnoDB + utf8mb4" st)" = ok ] && [ "$(envv "Metin sütunları utf8mb4" st)" = ok ] && [ "$(envv "pdo_mysql eklentisi" st)" = ok ]'
  chk "MariaDB: sunucu varsayılanı latin1 görünür (bilgi)" '[ "$(envv "Sunucu varsayılan karakter seti" value)" = "$(mariadb -N -e "SELECT @@character_set_server" 2>/dev/null || echo latin1)" ]'
else
  chk "SQLite: veritabanı satırı" 'envv "Veritabanı" value | grep -q "^SQLite 3\."'
fi

echo "=== 5. Artık temizliği (süresi dolmuş geçici tablolar; benzemeyenlere dokunulmaz) ==="
sqx "CREATE TABLE yp_stabcdef_users (a INT)"
sqx "CREATE TABLE yp_stabcdeg_kalsin (a INT)"
mkdir -p "$RUN/storage/cache/selftest"; echo '{"t":0,"u":1}' > "$RUN/storage/cache/selftest/abcdef.json"
SNAP0=$(db_snapshot "yp_stabcdeg_kalsin")

echo "=== 6. Öz-sınama: başlat → adımlar → temizlik ==="
api "$J_ADM" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_ADM"
ID="$(j .data.id)"; PFX="$(j .data.prefix)"
chk "başlat: kimlik, geçici önek yp_st<id>_, 6 adım; eski artık temizlendi" '[ "$CODE" = 200 ] && [[ "$ID" =~ ^[0-9a-f]{6}$ ]] && [ "$PFX" = "yp_st${ID}_" ] && [ "$(j ".data.steps | length")" = 6 ] && [ "$(j .data.cleaned)" = 1 ] && ! db_has_table stabcdef_users && db_has_table stabcdeg_kalsin'
step schema "$ID"
chk "şema: tüm tablolar geçici önekle; canlı şemada eksik yok$( [ "$YPT_DB" = mysql ] && echo '; yeni tablolar utf8mb4')" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && db_has_table "st${ID}_users" && db_has_table "st${ID}_journal"' ; [ "$(j .data.ok)" = true ] || echo "      $(fails)"
N_TMP=$(sq "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'yp!_st${ID}!_%' ESCAPE '!'")
N_REAL=$(sq "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'yp!_%' ESCAPE '!' AND name NOT LIKE 'yp!_st%' ESCAPE '!'")
chk "geçici tablo sayısı = gerçek tablo sayısı ($N_TMP)" '[ "$N_TMP" = "$N_REAL" ] && [ "$N_TMP" -ge 60 ]'
step charset "$ID"
chk "Türkçe / emoji: VARCHAR, TEXT, MEDIUMTEXT, LIKE, katlama" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && [ "$(j "[.data.checks[] | select(.ok==false)] | length")" = 0 ]'; [ "$(j .data.ok)" = true ] || echo "      $(fails)"
step parity "$ID"
chk "SQL davranışı: BIGINT, LIMIT ?, katı kip, ENUM, UPDATE sırası, upsert, defter" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && [ "$(j "[.data.checks[] | select(.ok==true)] | length")" -ge 14 ]'; [ "$(j .data.ok)" = true ] || echo "      $(fails)"
step locks "$ID"
if [ "$YPT_DB" = mysql ]; then
  chk "kilitler (MariaDB): bekleme, kilitten sonra okuma, SKIP LOCKED, boşluksuz numara, çift harcama, deadlock — hepsi geçti" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && [ "$(j "[.data.checks[] | select(.ok==true)] | length")" -ge $((9 - NNULL)) ] && [ "$(j "[.data.checks[] | select(.ok==null)] | length")" = "$NNULL" ]'; [ "$(j .data.ok)" = true ] || echo "      $(fails)"
else
  chk "kilitler (SQLite): atlandı, hata yok" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && [ "$(j ".data.checks | length")" = 1 ] && [ "$(j .data.checks[0].ok)" = null ]'
fi
step backup "$ID"
chk "yedek: döküm (parçalı), silme, geri yükleme, bayt bayt aynı, defter denetimi" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && j ".data.checks[].n" | grep -q "INSERT satırı" && j ".data.checks[].n" | grep -q "bayt bayt aynı"'; [ "$(j .data.ok)" = true ] || echo "      $(fails)"
chk "yedek dosyası storage/backups'a değil geçici klasöre yazıldı ve silindi" '[ ! -f "$RUN/storage/cache/selftest/$ID.sql.gz" ] && [ "$(ls "$RUN/storage/backups" 2>/dev/null | grep -c sql.gz)" = 0 ]'
step cleanup "$ID"
chk "temizlik: geçici tablolar silindi" '[ "$CODE" = 200 ] && [ "$(j .data.ok)" = true ] && [ "$(sq "SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '\''yp!_st${ID}!_%'\'' ESCAPE '\''!'\''")" = 0 ] && [ ! -f "$RUN/storage/cache/selftest/$ID.json" ]'
SNAP1=$(db_snapshot "yp_stabcdeg_kalsin")
chk "gerçek tablolar değişmedi (her tablonun satır sayısı + içerik özeti aynı)" '[ "$SNAP0" = "$SNAP1" ] && [ "$(echo "$SNAP0" | jq length)" -ge 60 ]'
[ "$SNAP0" = "$SNAP1" ] || diff <(echo "$SNAP0") <(echo "$SNAP1") | head -10
chk "geçici öneke benzemeyen tablo yerinde (yp_stabcdeg_kalsin)" 'db_has_table stabcdeg_kalsin'
sqx "DROP TABLE yp_stabcdeg_kalsin"
api "$J_X" GET boot ""
chk "site adı (Türkçe + emoji) bozulmadı" '[ "$(j .data.set.siteName)" = "Yang Öz-Sınama 🐉" ]'

echo "=== 7. Geçersiz istekler ve hız sınırı ==="
step schema "$ID"
chk "biten oturumun kimliği → 422" '[ "$CODE" = 422 ]'
step schema "zzzzzz"
chk "geçersiz kimlik → 422" '[ "$CODE" = 422 ]'
api "$J_ADM" POST admin/selftest/run '{"step":"drop_all"}' -H "X-CSRF-Token: $CS_ADM"
chk "geçersiz adım → 422" '[ "$CODE" = 422 ]'
for i in 2 3 4 5 6; do api "$J_ADM" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_ADM"; done
chk "6 başlatma serbest" '[ "$CODE" = 200 ]'
api "$J_ADM" POST admin/selftest/run '{"step":"start"}' -H "X-CSRF-Token: $CS_ADM"
chk "7. başlatma (saatte 6) → 429" '[ "$CODE" = 429 ] && [ "$(j .code)" = rate_limit ]'

echo "=== 8. Günlükler ==="
chk "storage/log: öz-sınama adımları yazıldı, [hata] yok" 'grep -q "Öz-sınama backup: geçti" "$RUN"/storage/log/*.log && ! grep -q "\[hata\]" "$RUN"/storage/log/*.log'
grep "\[hata\]" "$RUN"/storage/log/*.log 2>/dev/null | head -5
PHPERR=$(grep -E "PHP (Fatal|Warning|Parse|Notice|Deprecated)" "$SLOG" | head -3)
chk "sunucu günlüğünde PHP hatası yok" '[ -z "$PHPERR" ]'
[ -z "$PHPERR" ] || echo "$PHPERR"
echo
echo "SONUÇ (öz-sınama HTTP, $YPT_DB): $PASS geçti, $FAIL kaldı"
[ "$FAIL" = 0 ]
