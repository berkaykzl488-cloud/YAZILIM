#!/usr/bin/env bash
# P8b IDOR / yetki testleri (canlı paket, SQLite). Kurulum → yönetici, üyeler A (satıcı), B (alıcı), C (yabancı) ve TEK yetkili çalışanlar.
# A ve B gerçek kayıtlar üretir: ilan (görselli), sipariş, teslim kanıtı, itiraz kanıtı, IBAN, bildirim, havale bildirimi (dekontlu),
# destek görseli, DM, TC doğrulama + çekim talebi, borsa satış emri ve siparişi, EP kodu.
#   1. Elle seçilmiş sahiplik denetimleri: C (ve ziyaretçi) A/B'nin kimlikleriyle → 403/404; özel dosyalar yalnız sahibine/taraflara/yetkiliye
#   2. Yönlendiricideki HER kimlikli rota (otomatik liste): C rastgele kimlikle → 4xx (2xx/5xx yok)
#   3. Her yönetim rotası (otomatik): ziyaretçi 401, üye 403, yetkisi olmayan tek yetkili çalışan 403
#   → 1–3 boyunca veritabanı iş durumu özeti (tests/http/_dbhash.php) ve tüm cüzdanlar AYNI kalmalı.
#   4. Çalışanın kendi hesabı üzerinde para/güven kararı (bakiye, yükleme, çekim, itiraz, borsa, kimlik) → 403 self_action
#   5. Yetki yükseltme: sahip olmadığı yetkiyi verme, üst yetkiliyi kaldırma, yöneticiye dokunma, gönderim altyapısı / site adresi
#   6. Toplu atama (mass assignment): rol, durum, yetki, bakiye, satıcı, görüntülenme, fiyat alanları yok sayılır
# Kullanım: bash tests/http/idor.sh      (gerekenler: php 8.1+ gd sqlite, curl, jq)   KEEP=1: çalışma klasörü silinmez
source "$(dirname "$0")/_seclib.sh"

echo "=== 0. Kurulum, kullanıcılar ==="
install_site
J_A="$RUN/a.jar"; J_B="$RUN/b.jar"; J_C="$RUN/c.jar"
reg "$J_A" Satici_A a@ornek.com "0555 111 22 01"; CS_A="$REG_CS"; UA="$REG_ID"
reg "$J_B" Alici_B b@ornek.com "0555 111 22 02"; CS_B="$REG_CS"; UB="$REG_ID"
reg "$J_C" Yabanci_C c@ornek.com "0555 111 22 03"; CS_C="$REG_CS"; UC="$REG_ID"
chk "A, B, C kayıtlı" '[ -n "$UA" ] && [ "$UA" != null ] && [ -n "$UB" ] && [ "$UB" != null ] && [ -n "$UC" ] && [ "$UC" != null ]'
declare -A SJ SC SI
for p in odeme siparis destek cekim bakiye borsa uye ilan sms ayar calisan bakim ep muhasebe seo reklam kampanya; do
  staff "S_$p" "$p"; SJ[$p]="$STF_JAR"; SC[$p]="$STF_CS"; SI[$p]="$STF_ID"
done
chk "tek yetkili çalışanlar giriş yaptı (17)" '[ "${#SJ[@]}" = 17 ] && [ -n "${SC[odeme]}" ] && [ "${SC[odeme]}" != null ] && [ -n "${SC[kampanya]}" ] && [ "${SC[kampanya]}" != null ]'
fund() { api "$J_ADM" POST admin/balance "{\"user\":\"$1\",\"amount\":${2:-1000},\"w\":true,\"note\":\"test bakiyesi\"}" -H "X-CSRF-Token: $CS_ADM"; }
for u in "$UA" "$UB" "$UC" "${SI[siparis]}" "${SI[borsa]}" "${SI[cekim]}" "${SI[odeme]}"; do fund "$u"; done
chk "üyeler ve çalışanlar bakiyeli" '[ "$(wal "$UB")" = "100000/0" ] && [ "$(wal "${SI[borsa]}")" = "100000/0" ]'

echo "=== 1. A ve B kayıt üretir ==="
img "$RUN/l.png"; img "$RUN/p1.png"; img "$RUN/p2.png"; img "$RUN/d.png"; img "$RUN/r.png"; img "$RUN/s.png"
api "$J_X" GET servers ""
SV=$(j '[.data.servers[] | select(.sec=="pvp")][0].id'); SVT=$(j '[.data.servers[] | select(.sec=="tr")][0].id')
up "$J_A" "$CS_A" "$RUN/l.png" listing; ML="$(j .data.media.id)"
LJ() { echo "{\"game\":\"metin2\",\"server\":\"$SV\",\"cat\":\"item\",\"title\":\"$1\",\"price\":${2:-50},\"stock\":5,\"del\":\"15 dk\",\"desc\":\"Test ilanı açıklaması\"${3:-}}"; }
api "$J_A" POST listings "$(LJ 'Efsunlu Kılıç +9' 50 ",\"media\":[\"$ML\"]")" -H "X-CSRF-Token: $CS_A"; L1="$(j .data.listing.id)"
api "$J_A" POST listings "$(LJ 'Kaldırılacak ilan +5' 30)" -H "X-CSRF-Token: $CS_A"; L2="$(j .data.listing.id)"
api "$J_A" POST "listings/$L2/unlist" '{}' -H "X-CSRF-Token: $CS_A"
chk "A: ilan L1 (görselli) + kaldırılmış L2" '[ -n "$L1" ] && [ "$L1" != null ] && [ "$(sq "SELECT status FROM yp_listings WHERE id=${L2#l}")" = kaldirildi ]'
api "$J_B" POST orders "{\"listing\":\"$L1\",\"qty\":1,\"info\":\"KarakterB\",\"ch\":\"2\",\"place\":\"Pazar alanı depocu\"}" -H "X-CSRF-Token: $CS_B" -H "Idempotency-Key: $(ik)"; O1="$(j .data.order.id)"
api "$J_A" POST "orders/$O1/ready" '{}' -H "X-CSRF-Token: $CS_A"
up "$J_A" "$CS_A" "$RUN/p1.png" proof; MP1="$(j .data.media.id)"; MP1U="$(j .data.media.url)"
up "$J_A" "$CS_A" "$RUN/p2.png" proof; MP2="$(j .data.media.id)"
api "$J_A" POST "orders/$O1/deliver" "{\"dpre\":[\"$MP1\"],\"dpost\":[\"$MP2\"],\"note\":\"verildi\"}" -H "X-CSRF-Token: $CS_A"
up "$J_B" "$CS_B" "$RUN/d.png" dispute; MD="$(j .data.media.id)"
api "$J_B" POST "orders/$O1/dispute" "{\"r\":\"Ürün teslim edilmedi\",\"d\":\"Satıcı oyuna gelmedi\",\"media\":[\"$MD\"]}" -H "X-CSRF-Token: $CS_B"
chk "sipariş O1: teslim kanıtlı, itirazlı (kanıtlı)" '[ "$(sq "SELECT status FROM yp_orders WHERE id=$(( ${O1#S} - 100000 ))")" = itiraz ] && [ "$(sq "SELECT COUNT(*) FROM yp_order_proofs")" = 3 ]'
api "$J_A" POST me/ibans '{"bank":"Ziraat Bankası","name":"Test Uye","iban":"TR330006100519786457841326"}' -H "X-CSRF-Token: $CS_A"; IBA="$(j '.patch.me.ibans[0].id')"
NA="n$(sq "SELECT id FROM yp_notifications WHERE user_id=${UA#u} ORDER BY id LIMIT 1")"
up "$J_A" "$CS_A" "$RUN/r.png" receipt; MR="$(j .data.media.id)"
api "$J_A" POST deposits/manual "{\"gw\":\"havale\",\"amount\":100,\"txAt\":$(( $(nowms) - 60000 )),\"note\":\"dekont\",\"receipt\":\"$MR\"}" -H "X-CSRF-Token: $CS_A" -H "Idempotency-Key: $(ik)"; DA="$(j .data.deposit.id)"
up "$J_A" "$CS_A" "$RUN/s.png" support; MS="$(j .data.media.id)"
api "$J_A" POST support/messages "{\"x\":\"Merhaba, siparişim hakkında\",\"media\":\"$MS\"}" -H "X-CSRF-Token: $CS_A"
api "$J_A" POST "dm/$UB" '{"x":"Selam B, ilan hakkında"}' -H "X-CSRF-Token: $CS_A"
mock '{"nvi":"ok"}'
api "$J_A" POST me/tc/verify '{"tc":"10000000146","dt":"1990-05-05"}' -H "X-CSRF-Token: $CS_A"
api "$J_A" POST withdrawals '{"amount":100,"iban":"TR330006100519786457841326","bank":"Ziraat Bankası","name":"Test Uye"}' -H "X-CSRF-Token: $CS_A" -H "Idempotency-Key: $(ik)"; WA="$(j .data.withdrawal.id)"
chk "A: IBAN, bildirim, dekontlu havale bildirimi, destek görseli, DM, çekim talebi" '[ "$IBA" != null ] && [ "$NA" != n ] && [ "$DA" != null ] && [ -n "$DA" ] && [ "$WA" != null ] && [ -n "$WA" ] && [ "$(sq "SELECT COUNT(*) FROM yp_dm_messages")" = 1 ] && [ "$(sq "SELECT COUNT(*) FROM yp_ticket_messages WHERE media_id IS NOT NULL")" = 1 ]'
# borsa: pazar + satış emri (A) + alım siparişi (B)
api "$J_ADM" POST admin/ex/markets "{\"server\":\"$SV\"}" -H "X-CSRF-Token: $CS_ADM"; X1="$(j '.data.markets[0].id')"
api "$J_ADM" PUT admin/ex/markets "{\"markets\":[{\"id\":\"$X1\",\"on\":true}]}" -H "X-CSRF-Token: $CS_ADM"
api "$J_ADM" POST admin/ex/power '{"on":true}' -H "X-CSRF-Token: $CS_ADM"
api "$J_A" POST exchange/offers "{\"market\":\"$X1\",\"qty\":30,\"price\":9,\"ok\":true,\"f\":{\"f1\":\"hesap_a\",\"f2\":\"GizliSifre-A\",\"f3\":\"KarakterA\",\"f6\":\"Hemen\"}}" -H "X-CSRF-Token: $CS_A"; EA="$(j .data.offer.id)"
api "$J_B" POST exchange/orders "{\"market\":\"$X1\",\"qty\":5,\"f\":{\"b1\":\"KarakterB\"}}" -H "X-CSRF-Token: $CS_B" -H "Idempotency-Key: $(ik)"; XB="$(j .data.order.id)"
api "$J_ADM" POST admin/ep/products '{"srv":"","ep":1000,"price":5,"codes":"EPKOD-AAAA-1111\nEPKOD-BBBB-2222"}' -H "X-CSRF-Token: $CS_ADM"; EPP="$(j '.data.epProducts[0].id')"
api "$J_B" POST ep/orders "{\"product\":\"$EPP\"}" -H "X-CSRF-Token: $CS_B" -H "Idempotency-Key: $(ik)"; EPB="$(j .data.order.id)"; EPCODE="$(j .data.order.code)"
chk "borsa: A satış emri + B siparişi; EP: B kodu aldı" '[ -n "$EA" ] && [ "$EA" != null ] && [ -n "$XB" ] && [ "$XB" != null ] && [ -n "$EPB" ] && [ "$EPB" != null ] && echo "$EPCODE" | grep -q EPKOD'
chk "özel dosyalar storage/ altında, uploads/ altında değil" '[ "$(sq "SELECT COUNT(*) FROM yp_media WHERE kind IN ('\''proof'\'','\''dispute'\'','\''support'\'','\''receipt'\'') AND (vis<>'\''private'\'' OR path LIKE '\''uploads/%'\'')")" = 0 ] && [ "$(sq "SELECT COUNT(*) FROM yp_media WHERE vis='\''private'\''")" = 5 ] && ! ls -R "$SITE/uploads" | grep -q "$(sq "SELECT substr(path,-20) FROM yp_media WHERE id=${MP1#m}")"'
PRIV="$(sq "SELECT path FROM yp_media WHERE id=${MP1#m}")"; PUBL="$(sq "SELECT path FROM yp_media WHERE id=${ML#m}")"
raw "$B/storage/$PRIV"; chk "özel dosya doğrudan adresle (storage/…) → 403" '[ "$CODE" = 403 ]'
raw "$B/$PUBL"; chk "ilan görseli herkese açık (uploads/…) → 200" '[ "$CODE" = 200 ]'

H0=$(dbhash); dbdump > "$RUN/db0.txt"; W0=$(sq "SELECT GROUP_CONCAT(user_id||':'||cash||'/'||credit) FROM (SELECT * FROM yp_wallets ORDER BY user_id)")
echo "=== 2. Sahiplik denetimleri (C, ziyaretçi, yanlış yetkili) ==="
# exp JAR CS METHOD PATH BODY BEKLENEN…   (birden çok kabul edilen kod: "403|404")
exp() { local jar="$1" cs="$2" m="$3" p="$4" d="$5" want="$6" tag="${7:-}"
  api "$jar" "$m" "$p" "$d" -H "X-CSRF-Token: $cs" -H "Idempotency-Key: $(ik)"
  chk "${tag:+$tag }$m $p → $want" '[[ "$CODE" =~ ^($want)$ ]]'; }
CS_X=$(csrf_of "$J_X")
for spec in \
  "GET|orders/$O1|" "POST|orders/$O1/ready|{}" "POST|orders/$O1/deliver|{\"dpre\":[],\"dpost\":[]}" "POST|orders/$O1/confirm|{\"stars\":5}" \
  "POST|orders/$O1/guarantee|{}" "POST|orders/$O1/dispute|{\"r\":\"Diğer\",\"d\":\"başkasının siparişi\"}" "POST|orders/$O1/messages|{\"x\":\"merhaba\"}" \
  "PUT|listings/$L1|{\"price\":1,\"title\":\"Ele geçirilmiş ilan\"}" "POST|listings/$L1/unlist|{}" "POST|listings/$L1/free-bump|{}" "POST|listings/$L1/dope|{\"k\":\"vitrin\",\"days\":1}" \
  "PUT|listings/$L2|{\"stock\":3}" "DELETE|me/ibans/$IBA|" "POST|me/notifications/$NA/read|{}" "GET|deposits/$DA|" \
  "POST|exchange/offers/$EA/cancel|{}" "PUT|exchange/orders/$XB/fields|{\"f\":{\"b1\":\"Hack\"}}" "POST|exchange/orders/$XB/ready|{}" \
  "GET|media/$MP1|" "GET|media/$MP2|" "GET|media/$MD|" "GET|media/$MR|" "GET|media/$MS|" "GET|admin/ep/orders/$EPB/code|" "GET|admin/users/$UA|" \
  "GET|admin/users/$UA/tc-full|" "GET|admin/withdrawals/$WA/egp|" "POST|admin/withdrawals/$WA/approve|{}" "POST|admin/deposits/$DA/approve|{}" \
  "GET|admin/tickets/t1|" "GET|admin/ex/orders/$XB?reveal=1|" "POST|admin/orders/$O1/resolve|{\"to\":\"buyer\"}"; do
  IFS='|' read -r M P D <<< "$spec"
  exp "$J_C" "$CS_C" "$M" "$P" "$D" "403|404" "C"
done
api "$J_C" GET "listings/$L2" ""; chk "C: kaldırılmış ilan (L2) → 404" '[ "$CODE" = 404 ]'
api "$J_C" GET "listings/$L1" ""; chk "C: yayındaki ilan herkese açık (200), satıcı alanları herkese açık olanlar" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -q -e a@ornek.com -e "0555 111 22 01" -e Test\ Uye'
for m in "$MP1" "$MD" "$MR" "$MS"; do api "$J_X" GET "media/$m" ""; chk "ziyaretçi: özel dosya $m → 401" '[ "$CODE" = 401 ]'; done
api "$J_B" GET "media/$MP1" ""; chk "B (alıcı): teslim kanıtı → 403 (yalnız satıcı ve [siparis])" '[ "$CODE" = 403 ]'
api "$J_B" GET "media/$MD" ""; chk "B: kendi itiraz kanıtı → 200" '[ "$CODE" = 200 ]'
api "$J_A" GET "media/$MD" ""; chk "A (satıcı): itiraz kanıtı (sipariş tarafı) → 200" '[ "$CODE" = 200 ]'
api "$J_A" GET "media/$MP1" ""; chk "A: kendi teslim kanıtı → 200, özel önbellek + sandbox CSP" '[ "$CODE" = 200 ] && echo "$HDRS" | grep -qi "^cache-control: private" && echo "$HDRS" | grep -qi "^content-security-policy:.*sandbox"'
api "${SJ[siparis]}" GET "media/$MP1" ""; chk "[siparis]: teslim kanıtı → 200" '[ "$CODE" = 200 ]'
for spec in "destek|$MP1" "odeme|$MD" "siparis|$MR" "odeme|$MS" "uye|$MR" "ilan|$MP1"; do
  IFS='|' read -r p m <<< "$spec"; api "${SJ[$p]}" GET "media/$m" ""; chk "[$p]: ilgisiz özel dosya $m → 403" '[ "$CODE" = 403 ]'
done
api "${SJ[odeme]}" GET "media/$MR" ""; chk "[odeme]: dekont → 200" '[ "$CODE" = 200 ]'
api "${SJ[destek]}" GET "media/$MS" ""; chk "[destek]: destek görseli → 200" '[ "$CODE" = 200 ]'
api "$J_C" GET dm ""; chk "C: DM kutusunda A–B konuşması yok" '[ "$CODE" = 200 ] && [ "$(j ".data.dms | length")" = 0 ]'
api "$J_C" GET "dm/$UA" ""; chk "C: A ile kendi (boş) konuşması; A–B iletisi yok" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -q "Selam B"'
api "$J_C" GET support/ticket ""; chk "C: destek talebi kendi (A'nın mesajı yok)" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -q "siparişim hakkında"'
api "$J_C" GET me/orders ""; chk "C: siparişlerim boş" '[ "$(j ".data.orders | length")" = 0 ]'
api "$J_C" GET me/withdrawals ""; chk "C: çekimlerim boş, A'nın IBAN'ı yok" '[ "$(j ".data.wd | length")" = 0 ] && ! echo "$BODY" | grep -q 7841326'
api "$J_C" GET me/ep-orders ""; chk "C: EP kodlarım boş" '[ "$(j ".data.epOrders | length")" = 0 ] && ! echo "$BODY" | grep -q EPKOD'
api "$J_C" GET me/exchange ""; chk "C: borsa kayıtlarım boş" '[ "$(j ".data.orders | length")" = 0 ] && [ "$(j ".data.offers | length")" = 0 ]'
api "$J_C" GET exchange ""; chk "C: borsa defterinde satıcı maskeli, gizli alan yok" '! echo "$BODY" | grep -q -e GizliSifre -e hesap_a -e Satici_A'
api "$J_B" GET "orders/$O1" ""; chk "B: kendi siparişi (200), A'nın e-postası/telefonu yok" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -q -e a@ornek.com -e "0555 111 22 01"'
api "${SJ[borsa]}" GET "admin/ex/orders/$XB" ""; chk "[borsa]: gizli alan açılmadan maskeli" '[ "$CODE" = 200 ] && ! echo "$BODY" | grep -q GizliSifre'

echo "=== 3. Otomatik: kimlikli her rota, rastgele kimlikle (C) ==="
RID=987654321
N=0; BADL=""
while IFS=$'\t' read -r M P AU PERM CS XS; do
  case "$P" in *'{'*) ;; *) continue;; esac
  [ "$AU" = staff ] && continue
  path=$(echo "$P" | sed -E "s/\{[a-z_]+\}/$RID/g")
  d=""; [ "$M" != GET ] && d='{}'
  api "$J_C" "$M" "$path" "$d" -H "X-CSRF-Token: $CS_C" -H "Idempotency-Key: $(ik)"; N=$((N+1))
  [[ "$CODE" =~ ^4[0-9][0-9]$ ]] || BADL="$BADL $M:$path=$CODE"
done < <(routes)
chk "kimlikli $N üye/herkese açık rota: rastgele kimlik → 4xx (2xx/5xx yok)" '[ -z "$BADL" ]'; [ -n "$BADL" ] && echo "      → $BADL"
rl_reset

echo "=== 4. Otomatik: her yönetim rotası × ziyaretçi / üye / yetkisiz tek yetkili çalışan ==="
NA_=0; NM=0; NS=0; BADA=""; BADM=""; BADS=""
while IFS=$'\t' read -r M P AU PERM CS XS; do
  [ "$AU" = staff ] || continue
  path=$(echo "$P" | sed -E "s/\{[a-z_]+\}/1/g"); d=""; [ "$M" != GET ] && d='{}'
  api "$J_X" "$M" "$path" "$d" -H "X-CSRF-Token: $CS_X"; NA_=$((NA_+1)); [ "$CODE" = 401 ] || BADA="$BADA $M:$path=$CODE"
  api "$J_C" "$M" "$path" "$d" -H "X-CSRF-Token: $CS_C"; NM=$((NM+1)); [ "$CODE" = 403 ] || BADM="$BADM $M:$path=$CODE"
  [ "$PERM" = - ] || [ "$PERM" = staff ] && continue
  for p in "${!SJ[@]}"; do
    case "|$PERM|" in *"|$p|"*) continue;; esac
    api "${SJ[$p]}" "$M" "$path" "$d" -H "X-CSRF-Token: ${SC[$p]}"; NS=$((NS+1))
    [ "$CODE" = 403 ] && [ "$(j .code)" = forbidden ] || BADS="$BADS [$p]$M:$path=$CODE"
  done
done < <(routes)
chk "yönetim rotaları: ziyaretçi → 401 ($NA_ istek)" '[ -z "$BADA" ]'; [ -n "$BADA" ] && echo "      → ${BADA:0:800}"
chk "yönetim rotaları: üye → 403 ($NM istek)" '[ -z "$BADM" ]'; [ -n "$BADM" ] && echo "      → ${BADM:0:800}"
chk "yönetim rotaları: yetkisi olmayan çalışan → 403 forbidden ($NS istek)" '[ -z "$BADS" ]'; [ -n "$BADS" ] && echo "      → ${BADS:0:800}"
rl_reset

H1=$(dbhash); dbdump > "$RUN/db1.txt"; W1=$(sq "SELECT GROUP_CONCAT(user_id||':'||cash||'/'||credit) FROM (SELECT * FROM yp_wallets ORDER BY user_id)")
chk "2–4 boyunca veritabanı iş durumu değişmedi (özet aynı)" '[ "$H0" = "$H1" ]'; [ "$H0" = "$H1" ] || diff "$RUN/db0.txt" "$RUN/db1.txt" | sed 's/^/      /' | head -10
chk "2–4 boyunca hiçbir cüzdan değişmedi" '[ "$W0" = "$W1" ]'

echo "=== 5. Görevler ayrılığı: çalışan kendi hesabında karar veremez ==="
api "${SJ[bakiye]}" POST admin/balance "{\"user\":\"${SI[bakiye]}\",\"amount\":500,\"w\":true,\"note\":\"kendime\"}" -H "X-CSRF-Token: ${SC[bakiye]}"
chk "[bakiye] kendi bakiyesine ekleme → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ] && [ "$(wal "${SI[bakiye]}")" = "0/0" ]'
api "${SJ[bakiye]}" POST admin/balance "{\"user\":\"$UC\",\"amount\":1,\"w\":false,\"note\":\"telafi\"}" -H "X-CSRF-Token: ${SC[bakiye]}"
chk "[bakiye] başka üyeye → 200 (kural yalnız kendisi için)" '[ "$CODE" = 200 ]'
api "${SJ[odeme]}" POST deposits/manual "{\"gw\":\"havale\",\"amount\":100,\"txAt\":$(( $(nowms) - 60000 )),\"note\":\"kendi yüklemem\"}" -H "X-CSRF-Token: ${SC[odeme]}" -H "Idempotency-Key: $(ik)"; DS="$(j .data.deposit.id)"
api "${SJ[odeme]}" POST "admin/deposits/$DS/approve" '{}' -H "X-CSRF-Token: ${SC[odeme]}"
chk "[odeme] kendi havale bildirimini onaylama → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ] && [ "$(sq "SELECT status FROM yp_deposits WHERE id=${DS#d}")" = bekliyor ]'
api "${SJ[odeme]}" POST "admin/deposits/$DA/approve" '{}' -H "X-CSRF-Token: ${SC[odeme]}"
chk "[odeme] üyenin bildirimini onaylama → 200" '[ "$CODE" = 200 ]'
api "${SJ[siparis]}" POST orders "{\"listing\":\"$L1\",\"qty\":1,\"info\":\"KarS\"}" -H "X-CSRF-Token: ${SC[siparis]}" -H "Idempotency-Key: $(ik)"; OS="$(j .data.order.id)"
api "${SJ[siparis]}" POST "orders/$OS/dispute" '{"r":"Diğer","d":"kendi itirazım"}' -H "X-CSRF-Token: ${SC[siparis]}"
api "${SJ[siparis]}" POST "admin/orders/$OS/resolve" '{"to":"buyer"}' -H "X-CSRF-Token: ${SC[siparis]}"
chk "[siparis] taraf olduğu itiraza karar → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ] && [ "$(sq "SELECT status FROM yp_orders WHERE id=$(( ${OS#S} - 100000 ))")" = itiraz ]'
api "${SJ[siparis]}" POST "admin/orders/$O1/resolve" '{"to":"buyer"}' -H "X-CSRF-Token: ${SC[siparis]}"
chk "[siparis] üyeler arası itiraza karar → 200" '[ "$CODE" = 200 ]'
api "${SJ[borsa]}" POST exchange/orders "{\"market\":\"$X1\",\"qty\":2,\"f\":{\"b1\":\"KarS\"}}" -H "X-CSRF-Token: ${SC[borsa]}" -H "Idempotency-Key: $(ik)"; XS="$(j .data.order.id)"
for a in claim match done cancel; do
  api "${SJ[borsa]}" POST "admin/ex/orders/$XS/$a" '{}' -H "X-CSRF-Token: ${SC[borsa]}"
  chk "[borsa] kendi borsa siparişinde $a → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ]'
done
api "${SJ[borsa]}" POST exchange/offers "{\"market\":\"$X1\",\"qty\":5,\"price\":8,\"ok\":true,\"f\":{\"f1\":\"h\",\"f2\":\"s\",\"f3\":\"k\",\"f6\":\"Hemen\"}}" -H "X-CSRF-Token: ${SC[borsa]}"; ES="$(j .data.offer.id)"
# 0.9: eşleşme otomatik — üyenin alımı çalışanın (en ucuz) satış emriyle eşleşir; çalışan o parçayı teslim edemez
api "$J_B" POST exchange/orders "{\"market\":\"$X1\",\"qty\":5,\"f\":{\"b1\":\"KarakterB\"}}" -H "X-CSRF-Token: $CS_B" -H "Idempotency-Key: $(ik)"; XB2="$(j .data.order.id)"
api "$J_ADM" GET "admin/ex/orders/$XB2" ""; PS="$(j .data.order.fills[0].fid)"
chk "üyenin alımı çalışanın emriyle eşleşti" '[ -n "$PS" ] && [ "$PS" != null ] && [ "$(j .data.order.fills[0].of)" = "$ES" ]'
api "${SJ[borsa]}" POST "admin/ex/orders/$XB2/parts/$PS/deliver" '{}' -H "X-CSRF-Token: ${SC[borsa]}"
chk "[borsa] satıcısı olduğu parçayı teslim edildi işaretleme → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ]'
api "$J_ADM" GET "admin/ex/orders/$XB" ""; PA="$(j .data.order.fills[0].fid)"
api "${SJ[borsa]}" POST "admin/ex/orders/$XB/parts/$PA/deliver" '{}' -H "X-CSRF-Token: ${SC[borsa]}"
chk "[borsa] üyeler arası parça teslimi → 200" '[ "$CODE" = 200 ]'
mock '{"nvi":"ok"}'
api "${SJ[cekim]}" POST me/tc/verify '{"tc":"12345678950","dt":"1991-01-01"}' -H "X-CSRF-Token: ${SC[cekim]}"
api "${SJ[cekim]}" POST withdrawals '{"amount":100,"iban":"TR330006100519786457841326","bank":"Ziraat Bankası","name":"Calisan Test"}' -H "X-CSRF-Token: ${SC[cekim]}" -H "Idempotency-Key: $(ik)"; WS="$(j .data.withdrawal.id)"
chk "[cekim] çalışan kendi çekim talebini açtı" '[ -n "$WS" ] && [ "$WS" != null ]'
for a in approve reject egp; do
  api "${SJ[cekim]}" POST "admin/withdrawals/$WS/$a" '{"why":"x"}' -H "X-CSRF-Token: ${SC[cekim]}"
  chk "[cekim] kendi çekiminde $a → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ]'
done
api "${SJ[uye]}" POST "admin/users/${SI[uye]}/verify" '{"verified":true}' -H "X-CSRF-Token: ${SC[uye]}"
chk "[uye] kendine doğrulanmış rozeti → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ]'
api "${SJ[uye]}" POST "admin/users/${SI[uye]}/tc-reset" '{}' -H "X-CSRF-Token: ${SC[uye]}"
chk "[uye] kendi kimlik kaydını sıfırlama → 403 self_action" '[ "$CODE" = 403 ] && [ "$(j .code)" = self_action ]'
api "$J_ADM" POST "admin/withdrawals/$WS/reject" '{"why":"test"}' -H "X-CSRF-Token: $CS_ADM"
chk "yönetici (site sahibi) için kural yok: çalışanın çekimini reddedebilir" '[ "$CODE" = 200 ]'

echo "=== 6. Yetki yükseltme ==="
api "${SJ[calisan]}" POST admin/staff '{"name":"YeniCal","email":"yc@yangpazar.com","ad":"Yeni","soyad":"Cal","password":"Calisan-Sifre-9","perms":["cekim"]}' -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] sahip olmadığı yetkiyle (cekim) çalışan ekleme → 403 perm_grant" '[ "$CODE" = 403 ] && [ "$(j .code)" = perm_grant ] && [ -z "$(sq "SELECT id FROM yp_users WHERE name='\''YeniCal'\''")" ]'
api "${SJ[calisan]}" PUT "admin/staff/${SI[calisan]}" '{"perms":["calisan","bakiye"]}' -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] kendine yetki ekleme → 403 perm_grant" '[ "$CODE" = 403 ] && [ "$(j .code)" = perm_grant ] && [ "$(sq "SELECT perms FROM yp_users WHERE id=${SI[calisan]#u}")" = "[\"calisan\"]" ]'
api "${SJ[calisan]}" PUT "admin/staff/${SI[bakiye]}" '{"perms":[]}' -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] başkasının sahip olmadığı yetkisini (bakiye) kaldıramaz" '[ "$CODE" = 200 ] && [ "$(sq "SELECT perms FROM yp_users WHERE id=${SI[bakiye]#u}")" = "[\"bakiye\"]" ]'
api "${SJ[calisan]}" DELETE "admin/staff/${SI[bakiye]}" "" -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] kendisinde olmayan yetkili çalışanı kaldıramaz → 403" '[ "$CODE" = 403 ] && [ "$(sq "SELECT role FROM yp_users WHERE id=${SI[bakiye]#u}")" = staff ]'
api "${SJ[calisan]}" PUT "admin/staff/$UADM" '{"perms":[]}' -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] yöneticinin yetkilerine dokunamaz → 403" '[ "$CODE" = 403 ]'
api "${SJ[calisan]}" DELETE "admin/staff/$UADM" "" -H "X-CSRF-Token: ${SC[calisan]}"
chk "[calisan] yöneticiyi çalışanlıktan çıkaramaz → 403" '[ "$CODE" = 403 ] && [ "$(sq "SELECT role FROM yp_users WHERE id=${UADM#u}")" = admin ]'
api "${SJ[uye]}" POST "admin/users/$UADM/ban" '{"banned":true}' -H "X-CSRF-Token: ${SC[uye]}"
chk "[uye] yöneticiyi askıya alamaz → 403" '[ "$CODE" = 403 ] && [ "$(sq "SELECT status FROM yp_users WHERE id=${UADM#u}")" = active ]'
api "${SJ[uye]}" POST "admin/users/${SI[bakiye]}/ban" '{"banned":true}' -H "X-CSRF-Token: ${SC[uye]}"
chk "[uye] çalışanı askıya alamaz (yalnız yönetici) → 403" '[ "$CODE" = 403 ]'
api "${SJ[sms]}" PUT admin/settings/mail '{"provider":"smtp","smtp_host":"mail.saldirgan.example","smtp_port":25,"smtp_user":"x"}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] e-posta sunucusunu değiştiremez → 403 admin_only" '[ "$CODE" = 403 ] && [ "$(j .code)" = admin_only ]'
api "${SJ[sms]}" PUT admin/settings/mail '{"brevo_key":"xkeysib-saldirgan-anahtari-123456"}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] e-posta API anahtarını değiştiremez → 403" '[ "$CODE" = 403 ]'
api "${SJ[sms]}" PUT admin/settings/mail '{"hourly":77,"fromName":"Yang Destek"}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] saatlik sınır ve gönderen adı → 200" '[ "$CODE" = 200 ] && [ "$(j .data.mail.hourly)" = 77 ]'
api "${SJ[sms]}" PUT admin/settings/wa '{"wa_phone_id":"1234567890","wa_token":"EAAsaldirgan"}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] WhatsApp hesabını değiştiremez → 403 admin_only" '[ "$CODE" = 403 ] && [ "$(j .code)" = admin_only ]'
api "${SJ[sms]}" PUT admin/settings/sms '{"user":"8509999999","pass":"saldirgan-sifre","header":"SAHTE"}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] 0.9 NetGSM hesap bilgilerini değiştiremez → 403 admin_only" '[ "$CODE" = 403 ] && [ "$(j .code)" = admin_only ]'
api "${SJ[sms]}" PUT admin/settings/sms '{"hourly":55}' -H "X-CSRF-Token: ${SC[sms]}"
chk "[sms] NetGSM saatlik sınırı değiştirebilir → 200" '[ "$CODE" = 200 ] && [ "$(j .data.sms.hourly)" = 55 ]'
api "${SJ[ayar]}" PUT admin/settings/site '{"siteUrl":"https://saldirgan.example"}' -H "X-CSRF-Token: ${SC[ayar]}"
chk "[ayar] site adresini değiştiremez (şifre sıfırlama bağlantıları) → 403" '[ "$CODE" = 403 ] && [ "$(j .code)" = admin_only ]'
api "${SJ[ayar]}" PUT admin/settings/golive '{"demoMode":true}' -H "X-CSRF-Token: ${SC[ayar]}"
chk "[ayar] demo modunu açamaz → 403" '[ "$CODE" = 403 ] && [ "$(sq "SELECT v FROM yp_settings WHERE k='\''demo_mode'\''")" != "1" ]'
api "${SJ[bakim]}" POST admin/backups '{}' -H "X-CSRF-Token: ${SC[bakim]}"; BK="$(j .data.created.id)"
api "${SJ[bakim]}" GET "admin/backups/$BK/download" ""
chk "[bakim] yedek indiremez (yalnız yönetici) → 403" '[ "$CODE" = 403 ]'
api "${SJ[bakim]}" POST "admin/backups/$BK/restore" '{}' -H "X-CSRF-Token: ${SC[bakim]}"
chk "[bakim] yedek geri yükleyemez (yalnız yönetici) → 403" '[ "$CODE" = 403 ]'
OUT=$(curl -s -b "${SJ[bakim]}" -X POST -H "X-CSRF-Token: ${SC[bakim]}" -F "file=@$RUN/l.png;filename=x.sql.gz" -w '\n%{http_code}' "$(url admin/backups/upload)")
chk "[bakim] yedek dosyası yükleyemez (yalnız yönetici) → 403" '[ "${OUT##*$'\''\n'\''}" = 403 ]'

echo "=== 7. Toplu atama (mass assignment) ==="
api "$J_C" PUT me/profile '{"role":"admin","status":"active","perms":["calisan","bakiye"],"verified":1,"tc_ok":1,"session_ver":99,"bal":99999,"cash":99999,"rating":5,"sales":999,"ref_by":1}' -H "X-CSRF-Token: $CS_C"
chk "profil: rol/yetki/doğrulama/bakiye/puan alanları yok sayılır" '[ "$CODE" = 200 ] && [ "$(sq "SELECT role||'\''/'\''||COALESCE(perms,'\''-'\'')||'\''/'\''||verified||'\''/'\''||tc_ok||'\''/'\''||sales||'\''/'\''||COALESCE(ref_by,'\''-'\'') FROM yp_users WHERE id=${UC#u}")" = "member/-/0/0/0/-" ] && [ "$(wal "$UC")" = "100000/100" ]'
api "$J_C" GET me/summary ""; chk "profil sonrası C hâlâ üye (yönetim yetkisi yok)" '[ "$CODE" = 200 ]' ; api "$J_C" GET admin/today ""; chk "C yönetime giremez" '[ "$CODE" = 403 ]'
api "$J_C" POST listings "$(LJ 'Toplu atama denemesi' 40 ",\"seller_id\":${UA#u},\"seller\":\"$UA\",\"status\":\"aktif\",\"views\":99999,\"no\":7,\"dop_vitrin\":99999999999999,\"removed_by\":1,\"free_bump_at\":99999999999999")" -H "X-CSRF-Token: $CS_C"; LC="$(j .data.listing.id)"
chk "ilan: satıcı/görüntülenme/ilan no/doping alanları sunucuda belirlenir" '[ "$CODE" = 200 ] && [ "$(sq "SELECT seller_id||'\''/'\''||views||'\''/'\''||no||'\''/'\''||dop_vitrin||'\''/'\''||free_bump_at FROM yp_listings WHERE id=${LC#l}")" = "${UC#u}/0/$((100000 + ${LC#l}))/0/0" ]'
api "$J_C" PUT "listings/$LC" "{\"seller_id\":${UA#u},\"views\":5,\"status\":\"beklemede\",\"no\":1,\"price\":41}" -H "X-CSRF-Token: $CS_C"
chk "ilan düzenleme: yalnız izinli alanlar (fiyat) değişir" '[ "$CODE" = 200 ] && [ "$(sq "SELECT seller_id||'\''/'\''||views||'\''/'\''||status||'\''/'\''||price FROM yp_listings WHERE id=${LC#l}")" = "${UC#u}/0/aktif/4100" ]'
api "$J_C" POST orders "{\"listing\":\"$L1\",\"qty\":1,\"info\":\"KarC\",\"price\":0.01,\"total\":0.01,\"rate_bp\":0,\"status\":\"tamam\",\"buyer_id\":${UB#u}}" -H "X-CSRF-Token: $CS_C" -H "Idempotency-Key: $(ik)"; OC="$(j .data.order.id)"
chk "sipariş: fiyat/tutar/komisyon/durum/alıcı sunucuda belirlenir" '[ "$CODE" = 200 ] && [ "$(sq "SELECT buyer_id||'\''/'\''||total||'\''/'\''||status FROM yp_orders WHERE id=$(( ${OC#S} - 100000 ))")" = "${UC#u}/5000/odendi" ] && [ "$(sq "SELECT cash+credit FROM yp_wallets WHERE user_id=${UC#u}")" = 95100 ]'
rl_reset; J_R="$RUN/r.jar"; CS_R=$(csrf_of "$J_R")
api "$J_R" POST auth/register '{"name":"Kayit_R","email":"r@ornek.com","tel":"05551112299","ad":"Test","soyad":"Uye","password":"Uye-Sifre-123","role":"admin","perms":["calisan"],"status":"active","verified":1,"session_ver":5}' -H "X-CSRF-Token: $CS_R"
chk "üyelik: rol/yetki/doğrulama alanları yok sayılır" '[ "$CODE" = 200 ] && [ "$(sq "SELECT role||'\''/'\''||COALESCE(perms,'\''-'\'')||'\''/'\''||verified||'\''/'\''||session_ver FROM yp_users WHERE name='\''Kayit_R'\''")" = "member/-/0/1" ]'
api "$J_ADM" POST admin/staff '{"name":"RolCal","email":"rc@yangpazar.com","ad":"Rol","soyad":"Cal","password":"Calisan-Sifre-9","perms":["ara"],"role":"admin"}' -H "X-CSRF-Token: $CS_ADM"
chk "çalışan ekleme: rol alanı yok sayılır (staff)" '[ "$(sq "SELECT role FROM yp_users WHERE name='\''RolCal'\''")" = staff ]'
api "$J_C" POST me/ibans '{"bank":"Ziraat","name":"Test Uye","iban":"TR330006100519786457841326","user_id":2}' -H "X-CSRF-Token: $CS_C"
chk "IBAN: user_id alanı yok sayılır (C'ye kaydedilir)" '[ "$(sq "SELECT COUNT(*) FROM yp_user_ibans WHERE user_id=${UC#u}")" = 1 ] && [ "$(sq "SELECT COUNT(*) FROM yp_user_ibans WHERE user_id=${UA#u}")" = 1 ]'

summary
