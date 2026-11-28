# P8b güvenlik testlerinin ortak kısmı (tests/http/idor.sh ve tests/http/sec.sh "source" eder; tek başına çalıştırılmaz).
# CANLI PAKET (php tools/build.php --prod) geçici klasöre derlenir: index.php (CSP nonce'lu), app/, api/, kurulum/, uploads/ ve
# storage/ korumaları. php -S (4 işçi) + tests/http/router.php, YP_TEST=1 + SQLite. Kurulum sihirbazı curl ile; ardından
# yönetici + üyeler + tek yetkili çalışanlar. Tüm API istekleri /api/v1/index.php?r=<yol> biçiminde (rewrite gerekmez).
set -u
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PORT="${PORT:-$((25000 + RANDOM % 3000))}"
RUN="$(mktemp -d "${TMPDIR:-/tmp}/yp-sec-XXXXXX")"
SITE="$RUN/site"
B="http://127.0.0.1:$PORT"
SLOG="$RUN/server.log"
DBF="$SITE/storage/test.sqlite"

php "$REPO/tools/build.php" --prod --out="$SITE" >"$RUN/build.log" 2>&1 || { cat "$RUN/build.log"; exit 1; }
rm -rf "$SITE/api/data/rl" "$SITE/api/data/log"

YP_TEST=1 PHP_CLI_SERVER_WORKERS=4 php -d display_errors=0 -d log_errors=1 -d upload_max_filesize=32M -d post_max_size=40M -d sendmail_path=/bin/true \
  -S 127.0.0.1:$PORT -t "$SITE" "$REPO/tests/http/router.php" >"$SLOG" 2>&1 &
SRV=$!
cleanup() { kill $SRV 2>/dev/null; wait $SRV 2>/dev/null; [ "${KEEP:-0}" = 1 ] && echo "çalışma klasörü: $RUN" || rm -rf "$RUN"; }
trap cleanup EXIT
for i in $(seq 1 80); do curl -s -o /dev/null "$B/api/durum.php" && break; sleep 0.1; done

PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); [ "${QUIET:-0}" = 1 ] || echo "PASS  $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL  $1"; [ -n "${2:-}" ] && echo "      → ${2:0:600}"; }
chk() { if eval "$2"; then ok "$1"; else bad "$1" "${BODY:-}"; fi; }
j()   { echo "$BODY" | jq -r "$1" 2>/dev/null; }
url() { local p="$1" q=""; case "$p" in *\?*) q="&${p#*\?}"; p="${p%%\?*}";; esac; echo "$B/api/v1/index.php?r=$p$q"; }
# api JAR METHOD PATH [json] [ek curl argümanları…] → CODE, BODY, HDRS
api() {
  local jar="$1" m="$2" p="$3" d="${4:-}"; shift 4 2>/dev/null || shift $#
  local out args=(-s -b "$jar" -c "$jar" -X "$m" -D "$RUN/h.txt" -w '\n%{http_code}')
  [ -n "$d" ] && args+=(-H 'Content-Type: application/json' --data "$d")
  out=$(curl "${args[@]}" "$@" "$(url "$p")")
  CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"; HDRS="$(cat "$RUN/h.txt" 2>/dev/null)"
}
# up JAR CSRF DOSYA [tür] → CODE, BODY (POST media, multipart)
up() {
  local out; out=$(curl -s -b "$1" -c "$1" -X POST -H "X-CSRF-Token: $2" -F "file=@$3" -F "kind=${4:-listing}" -w '\n%{http_code}' "$(url media)")
  CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}
# raw [curl argümanları…] URL → CODE, BODY, HDRS (API dışı adresler: /, /uploads/…, /storage/…)
raw() { local out; out=$(curl -s -D "$RUN/h.txt" -w '\n%{http_code}' "$@"); CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"; HDRS="$(cat "$RUN/h.txt" 2>/dev/null)"; }
kur() {
  local jar="$1"; shift
  local csrf; csrf=$(curl -s -b "$jar" -c "$jar" "$B/kurulum/" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')
  local args=(-s -L -b "$jar" -c "$jar" -w '\n%{http_code}' --data-urlencode "csrf=$csrf")
  for kv in "$@"; do args+=(--data-urlencode "$kv"); done
  local out; out=$(curl "${args[@]}" "$B/kurulum/")
  CODE="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}
csrf_of() { api "$1" GET boot ""; j .data.csrf; }
rl_reset() { rm -f "$SITE"/storage/rl/*.json; }
sq() { php -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA busy_timeout=8000"); $s=$p->query($argv[2]); $v=$s?$s->fetchColumn():false; echo $v===false?"":$v;' "$DBF" "$1"; }
sqx() { php -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA busy_timeout=8000"); $p->exec($argv[2]);' "$DBF" "$1"; }
dbhash() { php "$REPO/tests/http/_dbhash.php" "$DBF"; }
dbdump() { php "$REPO/tests/http/_dbhash.php" "$DBF" --dump; }
mock() { echo "$1" > "$SITE/storage/test_mock.json"; }
ik() { echo "k$(date +%s%N)$RANDOM"; }
nowms() { echo $(( $(date +%s%N) / 1000000 )); }
routes() { php "$REPO/tests/http/_routes.php" "$SITE"; }
wal() { sq "SELECT cash||'/'||credit FROM yp_wallets WHERE user_id=${1#u}"; }
# test görseli (GD): img DOSYA [png|jpg] [genişlik] [yükseklik]
img() { php -r '$w=(int)($argv[3]??64);$h=(int)($argv[4]??48);$im=imagecreatetruecolor($w,$h);imagefill($im,0,0,imagecolorallocate($im,30,120,200));if(($argv[2]??"png")==="jpg")imagejpeg($im,$argv[1],90);else imagepng($im,$argv[1]);' "$1" "${2:-png}" "${3:-64}" "${4:-48}"; }

APW='Yonetici-Sifre-2026'
J_K="$RUN/k.jar"; J_ADM="$RUN/adm.jar"; J_X="$RUN/x.jar"

# Kurulum (kurulum kodu dosyası yok: --prod çıktısı) + yönetici girişi → CS_ADM
install_site() {
  kur "$J_K" action=env
  kur "$J_K" action=dbsave driver=sqlite "sqlite_path=$DBF"
  kur "$J_K" action=schema
  kur "$J_K" action=site site_name="Yang Guvenlik" site_url="http://127.0.0.1:$PORT"
  kur "$J_K" action=admin name=Yonetici email=admin@yangpazar.com "password=$APW" "password2=$APW"
  kur "$J_K" action=finish
  chk "kurulum tamamlandı (canlı paket)" '[ -f "$SITE/storage/kurulum_tamam.php" ] && [ -f "$SITE/index.php" ]'
  CS_ADM=$(csrf_of "$J_ADM"); api "$J_ADM" POST auth/login "{\"login\":\"yonetici\",\"password\":\"$APW\"}" -H "X-CSRF-Token: $CS_ADM"; CS_ADM="$(j .data.csrf)"
  UADM="$(j .data.me.id)"
  chk "yönetici girişi" '[ "$(j .data.me.admin)" = true ]'
}

# reg JAR AD EPOSTA TEL → CS, UID (yeni oturum)
reg() {
  local jar="$1" name="$2" mail="$3" tel="$4" cs; rl_reset; cs=$(csrf_of "$jar")
  api "$jar" POST auth/register "{\"name\":\"$name\",\"email\":\"$mail\",\"tel\":\"$tel\",\"ad\":\"Test\",\"soyad\":\"Uye\",\"password\":\"Uye-Sifre-123\"}" -H "X-CSRF-Token: $cs"
  REG_CS="$(j .data.csrf)"; REG_ID="$(j .data.me.id)"
}
# staff AD YETKİ… → çalışan oluşturulur ve kendi oturum dosyasında giriş yapar: STF_JAR, STF_CS, STF_ID
staff() {
  local name="$1"; shift; local perms; perms=$(printf '"%s",' "$@"); perms="[${perms%,}]"
  local mail; mail="$(echo "$name" | tr 'A-Z' 'a-z')@yangpazar.com"
  api "$J_ADM" POST admin/staff "{\"name\":\"$name\",\"email\":\"$mail\",\"ad\":\"Calisan\",\"soyad\":\"Test\",\"password\":\"Calisan-Sifre-1\",\"perms\":$perms}" -H "X-CSRF-Token: $CS_ADM"
  STF_ID="$(j .data.user.id)"; STF_JAR="$RUN/st_$name.jar"; rl_reset
  local cs; cs=$(csrf_of "$STF_JAR"); api "$STF_JAR" POST auth/login "{\"login\":\"$name\",\"password\":\"Calisan-Sifre-1\"}" -H "X-CSRF-Token: $cs"
  STF_CS="$(j .data.csrf)"
}
summary() {
  echo; echo "SONUÇ: $PASS geçti, $FAIL kaldı"
  if grep -qE "PHP (Fatal|Parse|Warning|Notice|Deprecated)" "$SLOG"; then echo "SUNUCU GÜNLÜĞÜ:"; grep -E "PHP (Fatal|Parse|Warning|Notice|Deprecated)" "$SLOG" | head -5; FAIL=$((FAIL+1)); fi
  [ "$FAIL" = 0 ]
}
