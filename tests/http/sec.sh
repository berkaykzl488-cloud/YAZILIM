#!/usr/bin/env bash
# P8b güvenlik testleri (canlı paket, SQLite): başlıklar ve CSP, her değiştiren rotada CSRF/köken (yönlendiriciden OTOMATİK liste),
# saklanan XSS yükleri sunucu HTML'inde kaçışlı, dosya yükleme denetimi, yol aşma (path traversal), hız sınırları, oturum/2FA,
# sırların maskelenmesi ve hata yanıtlarında iç ayrıntı olmaması.
# Kullanım: bash tests/http/sec.sh      (gerekenler: php 8.1+ gd sqlite, curl, jq)   KEEP=1: çalışma klasörü silinmez
source "$(dirname "$0")/_seclib.sh"

echo "=== 0. Kurulum ==="
install_site
J_A="$RUN/a.jar"; J_B="$RUN/b.jar"
reg "$J_A" Uye_A a@ornek.com "0555 111 22 01"; CS_A="$REG_CS"; UA="$REG_ID"
reg "$J_B" Uye_B b@ornek.com "0555 111 22 02"; CS_B="$REG_CS"; UB="$REG_ID"
chk "üyeler A, B" '[ -n "$UA" ] && [ "$UA" != null ] && [ -n "$UB" ] && [ "$UB" != null ]'
staff S_seo seo; J_SE="$STF_JAR"; CS_SE="$STF_CS"

echo "=== 1. Güvenlik başlıkları ve CSP (canlı index.php) ==="
raw "$B/"
NONCE=$(echo "$HDRS" | tr -d '\r' | grep -i '^content-security-policy:' | grep -oE "'nonce-[0-9a-f]{32}'" | head -1 | sed "s/'nonce-//;s/'//")
CSP=$(echo "$HDRS" | tr -d '\r' | grep -i '^content-security-policy:' | head -1)
chk "ana sayfa 200 + CSP başlığı, 128 bit nonce" '[ "$CODE" = 200 ] && [ ${#NONCE} = 32 ]'
chk "CSP: script-src nonce + strict-dynamic, object-src none, base-uri self, frame-ancestors none" 'echo "$CSP" | grep -q "script-src '\''nonce-$NONCE'\'' '\''strict-dynamic'\''" && echo "$CSP" | grep -q "object-src '\''none'\''" && echo "$CSP" | grep -q "base-uri '\''self'\''" && echo "$CSP" | grep -q "frame-ancestors '\''none'\''"'
chk "CSP: izinli kökenler yalnız Google Fonts ve PayTR çerçevesi; connect-src self" 'echo "$CSP" | grep -q "style-src '\''self'\'' '\''unsafe-inline'\'' https://fonts.googleapis.com;" && echo "$CSP" | grep -q "font-src '\''self'\'' data: https://fonts.gstatic.com;" && echo "$CSP" | grep -q "frame-src '\''self'\'' https://www.paytr.com;" && echo "$CSP" | grep -q "connect-src '\''self'\'';" && echo "$CSP" | grep -q "form-action '\''self'\''"'
NS=$(echo "$BODY" | grep -o '<script[^>]*>' | grep -vc "type=\"application/ld+json\"")
NN=$(echo "$BODY" | grep -o '<script[^>]*>' | grep -v "type=\"application/ld+json\"" | grep -c "nonce=\"$NONCE\"")
chk "sayfadaki her çalıştırılabilir <script> nonce'lu ($NN/$NS)" '[ "$NS" -gt 50 ] && [ "$NS" = "$NN" ]'
chk "satır içi on*= işleyicisi ve javascript: adresi yok (sunucu HTML)" '! echo "$BODY" | grep -qiE "<[a-z][^>]* on(click|error|load|mouseover|focus)=" && ! echo "$BODY" | grep -qi "href=\"javascript:"'
H=$(echo "$HDRS" | tr -d '\r')
chk "X-Frame-Options DENY, nosniff, Referrer-Policy, COOP, Permissions-Policy" 'echo "$H" | grep -qi "^x-frame-options: DENY" && echo "$H" | grep -qi "^x-content-type-options: nosniff" && echo "$H" | grep -qi "^referrer-policy: strict-origin-when-cross-origin" && echo "$H" | grep -qi "^cross-origin-opener-policy: same-origin" && echo "$H" | grep -qi "^permissions-policy: camera=()"'
chk "http üzerinden HSTS gönderilmez" '! echo "$H" | grep -qi "^strict-transport-security"'
raw -H "X-Forwarded-Proto: https" "$B/"
chk "https (vekil başlığı) → HSTS 1 yıl" 'echo "$HDRS" | tr -d "\r" | grep -qi "^strict-transport-security: max-age=31536000"'
N1="$NONCE"; raw "$B/"; N2=$(echo "$HDRS" | tr -d '\r' | grep -i '^content-security-policy:' | grep -oE "nonce-[0-9a-f]{32}" | head -1)
chk "nonce her yanıtta yeni" '[ -n "$N2" ] && [ "nonce-$N1" != "$N2" ]'
raw "$B/?p=metin2-pvp"; chk "alt sayfa (?p=) da CSP'li" '[ "$CODE" = 200 ] && echo "$HDRS" | grep -qi "^content-security-policy:.*strict-dynamic"'
api "$J_X" GET boot ""
chk "API: nosniff, DENY, no-store, default-src none" 'echo "$HDRS" | grep -qi "^x-content-type-options: nosniff" && echo "$HDRS" | grep -qi "^x-frame-options: DENY" && echo "$HDRS" | grep -qi "^cache-control: no-store" && echo "$HDRS" | grep -qi "^content-security-policy: default-src '\''none'\''"'
chk "API: CORS izni yok (Access-Control-Allow-*)" '! echo "$HDRS" | grep -qi "^access-control-allow"'
raw "$B/widget/yang/"
chk "widget: başka sitelere çerçevelenebilir tek bölüm (frame-ancestors *), betik yok" 'echo "$HDRS" | grep -qi "^content-security-policy:.*frame-ancestors \*" && ! echo "$HDRS" | grep -qi "^x-frame-options" && ! echo "$BODY" | grep -qi "<script"'
raw "$B/kurulum/"; chk "kurulum kilitli (403) ve CSP'li" '[ "$CODE" = 403 ] && echo "$HDRS" | grep -qi "^content-security-policy:.*frame-ancestors '\''none'\''"'
chk ".htaccess: kök HSTS (yalnız https), X-Frame-Options DENY, gizli klasörler kapalı" 'grep -q "Strict-Transport-Security \"max-age=31536000\" env=HTTPS" "$SITE/.htaccess" && grep -q "X-Frame-Options \"DENY\"" "$SITE/.htaccess" && grep -qF "RewriteRule ^(app|storage|tests|tools|docs|node_modules)(/|\$) - [F,L]" "$SITE/.htaccess"'
chk ".htaccess: uploads/ betik/HTML/SVG çalıştırmaz, CSP sandbox; storage/ ve app/ tamamen kapalı" 'grep -q "php\[0-9\]?|phtml|phar" "$SITE/uploads/.htaccess" && grep -q "svgz?" "$SITE/uploads/.htaccess" && grep -q "sandbox" "$SITE/uploads/.htaccess" && grep -q "Require all denied" "$SITE/storage/.htaccess" && grep -q "Require all denied" "$SITE/app/.htaccess" && grep -q "Require all denied" "$SITE/api/data/.htaccess"'
chk "demo index.html (tek dosya) etkilenmedi: nonce/CSP meta yok" '! grep -q "nonce=" "$REPO/index.html" && ! grep -qi "http-equiv=\"Content-Security-Policy\"" "$REPO/index.html"'

echo "=== 2. CSRF ve köken: yönlendiricideki HER değiştiren rota (otomatik) ==="
NB=$(routes | awk -F'\t' '$1!="GET" && $5!=1' | wc -l)
NX=$(routes | awk -F'\t' '$6==1' | wc -l)
chk "CSRF'siz değiştiren rota yok (0); başka siteden gezinmeye açık tek rota Google dönüşü (GET)" '[ "$NB" = 0 ] && [ "$NX" = 1 ] && routes | awk -F"\t" '\''$6==1'\'' | grep -q "^GET	auth/google/callback"'
H0=$(dbhash)
NC=0; BC=""; BO=""; BS=""
while IFS=$'\t' read -r M P AU PERM CS XS; do
  [ "$M" = GET ] && continue
  path=$(echo "$P" | sed -E "s/\{[a-z_]+\}/1/g")
  api "$J_ADM" "$M" "$path" '{}'; NC=$((NC+1))
  [ "$CODE" = 403 ] && [ "$(j .code)" = csrf ] || BC="$BC $M:$path=$CODE"
  api "$J_ADM" "$M" "$path" '{}' -H "X-CSRF-Token: yanlis-$CS_ADM"
  [ "$CODE" = 403 ] && [ "$(j .code)" = csrf ] || BC="$BC wrong:$M:$path=$CODE"
  api "$J_ADM" "$M" "$path" '{}' -H "X-CSRF-Token: $CS_ADM" -H "Origin: https://kotu-site.example"
  [ "$CODE" = 403 ] && [ "$(j .code)" = origin ] || BO="$BO $M:$path=$CODE"
  api "$J_ADM" "$M" "$path" '{}' -H "X-CSRF-Token: $CS_ADM" -H "Sec-Fetch-Site: cross-site"
  [ "$CODE" = 403 ] && [ "$(j .code)" = origin ] || BS="$BS $M:$path=$CODE"
done < <(routes)
chk "$NC değiştiren rota: CSRF başlığı yok / yanlış → 403 csrf (yönetici oturumuyla bile)" '[ -z "$BC" ]'; [ -n "$BC" ] && echo "      → ${BC:0:800}"
chk "$NC değiştiren rota: başka köken (Origin) → 403 origin" '[ -z "$BO" ]'; [ -n "$BO" ] && echo "      → ${BO:0:800}"
chk "$NC değiştiren rota: Sec-Fetch-Site: cross-site → 403 origin" '[ -z "$BS" ]'; [ -n "$BS" ] && echo "      → ${BS:0:800}"
chk "CSRF/köken denemeleri veritabanını değiştirmedi" '[ "$H0" = "$(dbhash)" ]'
api "$J_X" GET boot "" -H "Origin: https://kotu-site.example"; chk "başka kökenli GET (boot: CSRF belirteci) → 403" '[ "$CODE" = 403 ]'
J_F="$RUN/f.jar"; CSF0=$(csrf_of "$J_F"); rl_reset
api "$J_F" POST auth/login '{"login":"Uye_A","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CSF0"; CSF1="$(j .data.csrf)"
api "$J_F" PUT me/profile '{"tel":"05551112201"}' -H "X-CSRF-Token: $CSF0"
chk "girişten önceki (anonim) CSRF belirteci girişten sonra geçersiz (yenilenir)" '[ "$CODE" = 403 ] && [ "$(j .code)" = csrf ] && [ "$CSF0" != "$CSF1" ]'
api "$J_F" POST auth/logout '{}' -H "X-CSRF-Token: $CSF1"
api "$J_F" PUT me/profile '{"tel":"05551112201"}' -H "X-CSRF-Token: $CSF1"
chk "çıkıştan sonra eski belirteç geçersiz" '[ "$CODE" = 403 ] || [ "$CODE" = 401 ]'

echo "=== 3. Saklanan XSS yükleri: sunucu HTML'inde kaçışlı ==="
XT='<script>window.__xss=1</script><img src=x onerror=alert(1)>'
XD='"><svg/onload=alert(2)> <iframe src=javascript:alert(3)> javascript:alert(4)'
api "$J_X" GET servers ""; SV=$(j '[.data.servers[] | select(.sec=="pvp")][0].id')
api "$J_A" POST listings "$(jq -nc --arg sv "$SV" --arg t "Kılıç $XT" --arg d "Açıklama $XD" '{game:"metin2",server:$sv,cat:"item",title:$t,price:10,stock:1,del:"15 dk",desc:$d}')" -H "X-CSRF-Token: $CS_A"
LX="$(j .data.listing.id)"
chk "XSS başlıklı ilan kaydedildi (metin olarak)" '[ "$CODE" = 200 ] && [ -n "$LX" ] && [ "$LX" != null ] && [ "$(j .data.listing.title)" = "Kılıç $XT" ]'
raw -L "$B/?p=ilan/x-$LX"
chk "ilan sayfası (sunucu HTML): başlık/açıklama kaçışlı, ham <script>/<img onerror>/<svg onload>/<iframe> yok" '[ "$CODE" = 200 ] && echo "$BODY" | grep -q "&lt;script&gt;window.__xss" && ! echo "$BODY" | grep -q "<script>window.__xss" && ! echo "$BODY" | grep -qi "<img src=x onerror" && ! echo "$BODY" | grep -qi "<svg/onload" && ! echo "$BODY" | grep -qi "<iframe src=javascript"'
chk "JSON-LD bloğu </script> ile kırılamaz (\\u003C kaçışı)" '! echo "$BODY" | sed -n "/ld+json/,/<\/script>/p" | grep -q "<script>window"'
api "$J_SE" POST admin/posts "$(jq -nc --arg b "## Başlık"$'\n\n'"Metin $XT [tıkla](javascript:alert(5)) <a href=\"javascript:alert(6)\">a</a>" '{title:"XSS rehber denemesi",on:true,body:$b}')" -H "X-CSRF-Token: $CS_SE"
PS="$(j .data.post.slug)"; api "$J_SE" GET "posts/$PS" ""; PH="$(j .data.post.html)"
chk "rehber yazısı: güvenli HTML (script/onerror/javascript: yok)" '[ -n "$PH" ] && [ "$PH" != null ] && ! echo "$PH" | grep -qiE "<script|onerror|javascript:|<img|<iframe"'
api "$J_A" POST "dm/$UB" "$(jq -nc --arg x "Selam $XT" '{x:$x}')" -H "X-CSRF-Token: $CS_A"
api "$J_B" GET "dm/$UA" ""; chk "DM: metin olarak saklanır/döner (ön yüz esc() ile basar; e2e sec-fe.js çalışmadığını doğrular)" '[ "$CODE" = 200 ] && echo "$BODY" | grep -q "window.__xss"'

echo "=== 4. Dosya yükleme denetimi ==="
img "$RUN/ok.png"
printf '<?php system($_GET["c"]); ?>' > "$RUN/sh.jpg"
printf '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script></svg>' > "$RUN/x.svg"
cp "$RUN/ok.png" "$RUN/poly.png"; printf '<script>alert(1)</script>' >> "$RUN/poly.png"
printf 'GIF89a<html><body><script>alert(1)</script></body></html>' > "$RUN/poly.gif"
head -c 11534336 /dev/urandom > "$RUN/big.bin"; php -r '$im=imagecreatetruecolor(16,16); imagepng($im,$argv[1]);' "$RUN/bighead.png"; cat "$RUN/bighead.png" "$RUN/big.bin" > "$RUN/big.png"
: > "$RUN/empty.png"
printf '\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom' > "$RUN/v.mp4"; head -c 2048 /dev/zero >> "$RUN/v.mp4"
php -r '$im=imagecreatetruecolor(40,30); imagefill($im,0,0,imagecolorallocate($im,200,10,10)); imagejpeg($im,$argv[1],90);' "$RUN/plain.jpg"
# EXIF (GPS) bölümü eklenmiş JPEG: APP1 "Exif" + kimlik metni
php -r '$j=file_get_contents($argv[1]); $p="Exif\0\0MM\0*\0\0\0\x08\0\0GPS-GIZLI-KONUM-41.0082N"; $app1="\xFF\xE1".pack("n",strlen($p)+2).$p; file_put_contents($argv[2], substr($j,0,2).$app1.substr($j,2));' "$RUN/plain.jpg" "$RUN/exif.jpg"
up "$J_A" "$CS_A" "$RUN/sh.jpg" listing; chk "JPG uzantılı PHP → 422" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/x.svg" listing; chk "SVG (betikli) → 422" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/poly.png" listing; chk "PNG + gömülü <script> (polyglot) → 422" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/poly.gif" listing; chk "GIF başlıklı HTML → 422" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/big.png" listing; chk "10 MB sınırını aşan ilan görseli → 413/422" '[ "$CODE" = 422 ] || [ "$CODE" = 413 ]'
up "$J_A" "$CS_A" "$RUN/empty.png" listing; chk "boş dosya → 422" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/v.mp4" listing; chk "ilan türüne video → 422 (yalnız görsel)" '[ "$CODE" = 422 ]'
up "$J_A" "$CS_A" "$RUN/ok.png" cover; chk "üye 'cover' türü yükleyemez ([ilan] gerekir) → 403" '[ "$CODE" = 403 ]'
up "$J_A" "$CS_A" "$RUN/ok.png" backup; chk "bilinmeyen tür → 422" '[ "$CODE" = 422 ]'
up "$J_X" "x" "$RUN/ok.png" listing; chk "ziyaretçi yükleyemez → 403/401" '[ "$CODE" = 403 ] || [ "$CODE" = 401 ]'
cp "$RUN/ok.png" "$RUN/kabuk.php"; up "$J_A" "$CS_A" "$RUN/kabuk.php" listing; MK="$(j .data.media.id)"; MKU="$(j .data.media.url)"
chk "uzantısı .php olan gerçek PNG: kabul, rastgele ad + .webp/.jpg (uzantı istemciden alınmaz)" '[ "$CODE" = 200 ] && echo "$MKU" | grep -qE "/uploads/[0-9]{4}/[0-9]{2}/[0-9a-f]{32}\.(webp|jpg)$"'
up "$J_A" "$CS_A" "$RUN/exif.jpg" listing; ME="$(j .data.media.id)"; MEP="$(sq "SELECT path FROM yp_media WHERE id=${ME#m}")"
chk "EXIF'li JPEG yeniden kodlanır: üst veri (GPS) atıldı" '[ "$CODE" = 200 ] && [ -f "$SITE/$MEP" ] && ! grep -aq "GPS-GIZLI-KONUM" "$SITE/$MEP" && grep -aq "GPS-GIZLI-KONUM" "$RUN/exif.jpg"'
raw "$B/uploads/x.php"; chk "uploads/ altında .php → 403" '[ "$CODE" = 403 ]'
raw "$B/uploads/x.svg"; chk "uploads/ altında .svg/.html → 403" '[ "$CODE" = 403 ]'
J_AD2="$RUN/adm2.jar"; cp "$J_ADM" "$J_AD2"
printf 'GIF89a' > "$RUN/notsql.gz"
OUT=$(curl -s -b "$J_ADM" -X POST -H "X-CSRF-Token: $CS_ADM" -F "file=@$RUN/notsql.gz;filename=yedek.php" -w '\n%{http_code}' "$(url admin/backups/upload)")
chk "yedek yükleme: .php adlı dosya → 422 (yalnız .sql/.sql.gz)" '[ "${OUT##*$'\''\n'\''}" = 422 ]'
OUT=$(curl -s -b "$J_ADM" -X POST -H "X-CSRF-Token: $CS_ADM" -F "file=@$RUN/notsql.gz;filename=yedek.sql.gz" -w '\n%{http_code}' "$(url admin/backups/upload)")
chk "yedek yükleme: geçersiz içerik → 422, dosya listeye eklenmez" '[ "${OUT##*$'\''\n'\''}" = 422 ] && [ "$(sq "SELECT COUNT(*) FROM yp_backups WHERE kind='\''upload'\''")" = 0 ]'
chk "yedek dosyaları SQL olarak ÇALIŞTIRILMAZ: satırlar ayrıştırılıp sütun izin listesiyle parametreli yazılır (exec/shell yok)" 'grep -q "array_fill(0, count(\$idx), '\''?'\'')" "$SITE/app/src/Admin/Backup.php" && ! grep -vE "^\s*(\*|//)" "$SITE/app/src/Admin/Backup.php" | grep -qE -e "exec\(\\\$(line|sql|buf|s)\b" -e "shell_exec|passthru|proc_open|popen\(|mysqldump|\bsystem\("'

echo "=== 5. Yol aşma (path traversal) ==="
H0=$(dbhash)
for p in "media/..%2F..%2Fstorage%2Fdb.php" "media/m1%2F..%2F..%2Fdb" "pages/..%2F..%2Fapp%2Fbootstrap" "posts/..%2F..%2Fstorage" "admin/backups/..%2F..%2Fdb/download" "admin/templates/..%2Fx" "users/..%2Fu1"; do
  raw -b "$J_ADM" "$B/api/v1/index.php?r=$p"
  chk "r=$p → 404/400 (JSON, dosya içeriği yok)" '[[ "$CODE" =~ ^(400|404)$ ]] && ! echo "$BODY" | grep -q -e "<?php" -e "return '\''"'
done
raw "$B/api/v1/index.php?r=../../storage/db.php"; chk "r=../../storage/db.php → 404" '[ "$CODE" = 404 ]'
api "$J_ADM" POST admin/backups '{}' -H "X-CSRF-Token: $CS_ADM"; BK="$(j .data.created.id)"
sqx "UPDATE yp_backups SET file='../../storage/db.php' WHERE id=${BK#bk}"
api "$J_ADM" GET "admin/backups/$BK/download" ""; chk "veritabanındaki yedek adı kurcalansa bile (../) indirilmez → 404" '[ "$CODE" = 404 ] && ! echo "$BODY" | grep -q "return '\''"'
sqx "UPDATE yp_media SET path='../storage/db.php' WHERE id=${MK#m}"
api "$J_A" GET "media/$MK" ""; chk "medya yolu kurcalansa bile herkese açık dosya API'den sunulmaz/okunmaz (kayıt herkese açık → doğrudan adres)" '! echo "$BODY" | grep -q "return '\''"'
for f in storage/db.php storage/anahtar.php storage/test.sqlite storage/app.php app/bootstrap.php app/src/Store.php api/_lib.php .git/config .htaccess tests/http/sec.sh docs/PLAN-gercek-surum.md; do
  raw "$B/$f"; chk "doğrudan erişim kapalı: /$f → 403/404" '[[ "$CODE" =~ ^(403|404)$ ]]'
done

echo "=== 6. Hız sınırları ==="
rl_reset; J_L="$RUN/l.jar"; CSL=$(csrf_of "$J_L")
for i in 1 2 3 4 5; do api "$J_L" POST auth/login '{"login":"Uye_A","password":"yanlis-sifre"}' -H "X-CSRF-Token: $CSL"; done
chk "5 hatalı giriş → 401 (hesap var mı belli değil: aynı ileti)" '[ "$CODE" = 401 ] && [ "$(j .error)" = "Kullanıcı adı veya şifre hatalı." ]'
api "$J_L" POST auth/login '{"login":"Uye_A","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CSL"
chk "6. deneme (doğru şifre bile) → 429 + Retry-After" '[ "$CODE" = 429 ] && echo "$HDRS" | grep -qi "^retry-after: [0-9]"'
rl_reset
api "$J_L" POST auth/login '{"login":"Boyle_Biri_Yok","password":"x"}' -H "X-CSRF-Token: $CSL"; E1="$(j .error)"
api "$J_L" POST auth/login '{"login":"Uye_A","password":"x"}' -H "X-CSRF-Token: $CSL"; E2="$(j .error)"
chk "giriş: olmayan hesap ile yanlış şifre aynı yanıt" '[ "$E1" = "$E2" ]'
rl_reset
for i in 1 2 3 4 5 6; do api "$J_L" POST auth/forgot "{\"login\":\"kim$i@ornek.com\"}" -H "X-CSRF-Token: $CSL"; done
chk "şifremi unuttum: IP başına 5 / 15 dk → 6. istek 429" '[ "$CODE" = 429 ]'
rl_reset
api "$J_L" POST auth/forgot '{"login":"Boyle_Biri_Yok"}' -H "X-CSRF-Token: $CSL"; F1="$(j .msg)"
api "$J_L" POST auth/forgot '{"login":"Uye_A"}' -H "X-CSRF-Token: $CSL"; F2="$(j .msg)"
chk "şifremi unuttum: hesap varlığı belli olmaz (aynı ileti)" '[ -n "$F1" ] && [ "$F1" = "$F2" ]'
rl_reset; RC=0
for i in $(seq 1 31); do api "$J_L" POST auth/register '{"name":"Uye_A","email":"a@ornek.com","tel":"05551112201","ad":"Test","soyad":"Uye","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CSL"; [ "$CODE" = 422 ] && RC=$((RC+1)); done
chk "üyelik denemeleri (e-posta taraması): 30 / saat → 31. istek 429" '[ "$RC" = 30 ] && [ "$CODE" = 429 ]'
rl_reset; SC=0
for i in $(seq 1 121); do api "$J_X" GET "listings?q=kilic$i" ""; [ "$CODE" = 200 ] && SC=$((SC+1)); done
chk "ilan metin araması: IP başına 120 / dk → 121. istek 429" '[ "$SC" = 120 ] && [ "$CODE" = 429 ]'
rl_reset
chk "IPv6: aynı /64 ağı tek anahtar, IPv4 ve kullanıcı anahtarları değişmez" '[ "$(php -r '\''require $argv[1]; echo YP\RateLimit::key("login_ip:2001:db8:a:b:1:2:3:4"), "|", YP\RateLimit::key("login_ip:2001:db8:a:b:ffff::9"), "|", YP\RateLimit::key("login_ip:203.0.113.7"), "|", YP\RateLimit::key("tfa_m:42:mail"), "|", YP\RateLimit::key("login_ip:::ffff:10.0.0.1");'\'' "$SITE/app/bootstrap.php")" = "login_ip:2001:db8:a:b::/64|login_ip:2001:db8:a:b::/64|login_ip:203.0.113.7|tfa_m:42:mail|login_ip:10.0.0.1" ]'

echo "=== 7. Oturum ve 2FA ==="
raw -X POST -H "X-Forwarded-Proto: https" -H "Content-Type: application/json" -H "X-CSRF-Token: x" --data '{}' "$(url auth/login)"
api "$RUN/fresh.jar" GET boot "" -H "X-Forwarded-Proto: https"
SC_=$(echo "$HDRS" | tr -d '\r' | grep -i "^set-cookie: YPS=" | head -1)
chk "oturum çerezi: HttpOnly, SameSite=Lax, https'te Secure" 'echo "$SC_" | grep -qi httponly && echo "$SC_" | grep -qi "samesite=lax" && echo "$SC_" | grep -qi "secure"'
chk "şifre özeti bcrypt (PASSWORD_DEFAULT, maliyet ≥ 10)" '[[ "$(sq "SELECT pass_hash FROM yp_users WHERE name='\''Uye_A'\''")" =~ ^\$2y\$(1[0-9]|[2-9][0-9])\$ ]]'
rl_reset; J_T="$RUN/t.jar"; CST=$(csrf_of "$J_T")
api "$J_T" POST auth/login '{"login":"Uye_B","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CST"; CST="$(j .data.csrf)"
api "$J_T" POST me/tfa '{"tfa":"mail"}' -H "X-CSRF-Token: $CST"; TID="$(j .tfa.id)"
CODE6=$(curl -s "$B/api/v1/_test/outbox?to=b@ornek.com" | jq -r '[.data.rows[] | select(.ev=="tfa")][0].body' | grep -oE '[0-9]{6}' | head -1)
api "$J_T" POST auth/tfa/verify "{\"id\":$TID,\"code\":\"$CODE6\"}" -H "X-CSRF-Token: $CST"
chk "B için 2FA (e-posta) açıldı" '[ "$CODE" = 200 ] && [ "$(sq "SELECT tfa FROM yp_users WHERE name='\''Uye_B'\''")" = mail ]'
J_T2="$RUN/t2.jar"; CS2=$(csrf_of "$J_T2"); rl_reset
api "$J_T2" POST auth/login '{"login":"Uye_B","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CS2"; TID2="$(j .tfa.id)"
chk "2FA'lı giriş: şifre sonrası oturum AÇILMAZ, kod istenir" '[ "$CODE" = 200 ] && [ -n "$TID2" ] && [ "$TID2" != null ] && [ "$(j .data.me)" = null ]'
api "$J_T2" GET me/summary ""; chk "kod girilmeden korumalı uç → 401" '[ "$CODE" = 401 ]'
api "$J_T2" PUT me/profile '{"tel":"05551112202"}' -H "X-CSRF-Token: $CS2"; chk "kod girilmeden değiştiren uç → 401" '[ "$CODE" = 401 ]'
for i in 1 2 3 4 5; do api "$J_T2" POST auth/tfa/verify "{\"id\":$TID2,\"code\":\"000000\"}" -H "X-CSRF-Token: $CS2"; done
chk "5 hatalı kod → doğrulama kilitlenir (429 tfa_locked)" '[ "$CODE" = 429 ] && [ "$(j .code)" = tfa_locked ]'
api "$J_T2" POST auth/tfa/verify "{\"id\":$TID2,\"code\":\"$CODE6\"}" -H "X-CSRF-Token: $CS2"; chk "kilitli doğrulama doğru kodla bile açılmaz" '[ "$CODE" != 200 ]'
rl_reset; J_T3="$RUN/t3.jar"; CS3=$(csrf_of "$J_T3")
echo -e "127.0.0.1\tFALSE\t/\tFALSE\t0\tYPT\t${UB#u}.9999999999.$(printf 'a%.0s' $(seq 1 64))" >> "$J_T3"
api "$J_T3" POST auth/login '{"login":"Uye_B","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CS3"
chk "sahte güvenilir cihaz çerezi (YPT, imzasız) 2FA'yı atlatamaz" '[ "$(j .tfa.id)" != null ] && [ "$(j .data.me)" = null ]'
rl_reset; J_T4="$RUN/t4.jar"; CS4=$(csrf_of "$J_T4"); grep YPT "$J_T" | head -1 | sed "s/\t${UB#u}\./\t${UA#u}./" >> "$J_T4"
api "$J_T4" POST auth/login '{"login":"Uye_B","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CS4"
chk "başka kullanıcının kimliğine yazılmış güvenilir cihaz çerezi geçersiz" '[ "$(j .tfa.id)" != null ]'
J_P1="$RUN/p1.jar"; J_P2="$RUN/p2.jar"; rl_reset
CP1=$(csrf_of "$J_P1"); api "$J_P1" POST auth/login '{"login":"Uye_A","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CP1"; CP1="$(j .data.csrf)"
CP2=$(csrf_of "$J_P2"); api "$J_P2" POST auth/login '{"login":"Uye_A","password":"Uye-Sifre-123"}' -H "X-CSRF-Token: $CP2"; CP2="$(j .data.csrf)"
api "$J_P1" PUT me/profile '{"current_password":"Uye-Sifre-123","password":"Yeni-Sifre-456"}' -H "X-CSRF-Token: $CP1"
api "$J_P2" GET me/summary ""; chk "şifre değişince diğer oturum düşer (session_ver) → 401" '[ "$CODE" = 401 ]'
api "$J_P1" GET me/summary ""; chk "şifreyi değiştiren oturum açık kalır" '[ "$CODE" = 200 ]'
api "$J_ADM" POST "admin/users/$UA/ban" '{"banned":true}' -H "X-CSRF-Token: $CS_ADM"
api "$J_P1" GET me/summary ""; chk "askıya alınan üyenin oturumu hemen düşer" '[ "$CODE" = 401 ]'
api "$J_ADM" POST "admin/users/$UA/ban" '{"banned":false}' -H "X-CSRF-Token: $CS_ADM"
api "$J_X" POST demo/as "{\"id\":\"$UB\"}" -H "X-CSRF-Token: $(csrf_of "$J_X")"
chk "demo hesap değiştirici canlıda kapalı (demo_mode=0) → 403" '[ "$CODE" = 403 ] && [ "$(j .code)" = demo_off ]'

echo "=== 8. Sırlar maskeli; günlük/denetim kaydında sır yok; hata yanıtında iç ayrıntı yok ==="
BK_="xkeysib-GIZLI0123456789abcdefABCDEF-zz99"; WT="EAAGizliWhatsAppToken1234567890xyz"; MK_="GizliMerchantKey987654"; MS_="GizliMerchantSalt123456"; GS="GOCSPX-GizliGoogleSecret_abcdef12"
api "$J_ADM" PUT admin/settings/mail "{\"on\":true,\"provider\":\"brevo\",\"from\":\"noreply@yangpazar.test\",\"brevo_key\":\"$BK_\",\"smtp_pass\":\"GizliSmtpSifre99\"}" -H "X-CSRF-Token: $CS_ADM"
api "$J_ADM" PUT admin/settings/sms "{\"wa_phone_id\":\"106540352242922\",\"wa_token\":\"$WT\",\"wa_otp_tpl\":\"kod\"}" -H "X-CSRF-Token: $CS_ADM"
api "$J_ADM" PUT admin/integrations/paytr "{\"values\":{\"merchant_id\":\"123456\",\"merchant_key\":\"$MK_\",\"merchant_salt\":\"$MS_\"}}" -H "X-CSRF-Token: $CS_ADM"
api "$J_ADM" PUT admin/integrations/google "{\"on\":false,\"client_id\":\"123456789012-abcdefghij0123456789klmnopqrstuv.apps.googleusercontent.com\",\"client_secret\":\"$GS\"}" -H "X-CSRF-Token: $CS_ADM"
SECRETS="$BK_|$WT|$MK_|$MS_|$GS|GizliSmtpSifre99"
for g in admin/settings/mail admin/integrations admin/integrations/google admin/templates admin/outbox admin/settings/site admin/golive admin/maint boot; do
  api "$J_ADM" GET "$g" ""; chk "GET $g (yönetici): sırlar maskeli" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -qE "$SECRETS"'
done
api "$J_X" GET boot ""; chk "ziyaretçi boot: sır yok" '! echo "$BODY" | grep -qE "$SECRETS|pepper|cron_key"'
raw "$B/"; chk "ana sayfa HTML (YP_BOOT): sır yok" '! echo "$BODY" | grep -qE "$SECRETS|cron_key|pepper"'
chk "veritabanı ayarları şifreli (düz metin sır yok)" '[ "$(sq "SELECT COUNT(*) FROM yp_settings WHERE v LIKE '\''%GizliMerchant%'\'' OR v LIKE '\''%xkeysib-GIZLI%'\'' OR v LIKE '\''%EAAGizli%'\'' OR v LIKE '\''%GOCSPX-Gizli%'\''")" = 0 ]'
chk "denetim kaydında (audit_log) sır yok" '[ "$(sq "SELECT COUNT(*) FROM yp_audit_log WHERE data LIKE '\''%GizliMerchant%'\'' OR data LIKE '\''%xkeysib-GIZLI%'\'' OR data LIKE '\''%EAAGizli%'\'' OR data LIKE '\''%GOCSPX-Gizli%'\'' OR data LIKE '\''%GizliSmtp%'\'' OR data LIKE '\''%Yeni-Sifre-456%'\'' OR data LIKE '\''%Uye-Sifre-123%'\''")" = 0 ]'
chk "storage/ dosyalarında (günlük, oturum, depo) düz metin sır/şifre yok" '! grep -rqE "$SECRETS|Yeni-Sifre-456|Uye-Sifre-123" "$SITE/storage" 2>/dev/null'
cat > "$SITE/app/routes/99_boom.php" <<'PHPEOF'
<?php
if (!defined('YP_APP')) { http_response_code(404); exit; }
return function (YP\Http\Router $r) {
    if (!yp_test_mode()) { return; }
    $r->get('_test/boom', function () { throw new RuntimeException('GIZLI-IC-AYRINTI /home/x/app/src/Db.php SQLSTATE[42000] parola=xyz'); }, ['auth' => 'none', 'csrf' => false]);
};
PHPEOF
api "$J_X" GET _test/boom ""
chk "beklenmeyen hata → 500, genel Türkçe ileti; yığın/dosya yolu/SQL/ileti metni yok" '[ "$CODE" = 500 ] && [ "$(j .code)" = server_error ] && ! echo "$BODY" | grep -qiE "GIZLI-IC|\.php|SQLSTATE|stack|#0 |parola"'
chk "hata günlüğe yazıldı (storage/, dışarı kapalı)" 'grep -rq "GIZLI-IC-AYRINTI" "$SITE/storage/log" 2>/dev/null || grep -rq "GIZLI-IC-AYRINTI" "$SITE/storage" 2>/dev/null'
rm -f "$SITE/app/routes/99_boom.php"
api "$J_X" POST auth/login '{bozuk json' -H "X-CSRF-Token: $(csrf_of "$J_X")"
chk "bozuk JSON → 400 bad_json (iç ayrıntı yok)" '[ "$CODE" = 400 ] && [ "$(j .code)" = bad_json ] && ! echo "$BODY" | grep -qi "\.php"'
raw "$B/api/durum.php"; chk "api/durum.php: sır, oturum, servis ayarı yok" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -qE "$SECRETS|merchant|key"'

summary
