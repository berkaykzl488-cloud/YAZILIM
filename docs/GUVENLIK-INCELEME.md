# Güvenlik incelemesi (P8b) — yayına alma öncesi

Tarih: 2026-11-28 · Kapsam: `app/src/Http`, `app/src/*`, `app/routes/*.php` (288 rota), eski `api/*.php`, `kurulum/`, `widget/`,
`.htaccess` dosyaları, `src/index-head.php.tpl` + `tools/build.php` (canlı `index.php`), tek sayfa ön yüz (`src/js`).

## 1. Özet

Çekirdek sağlam: her değiştiren rota CSRF + köken denetimi altında (otomatik test: 0 istisna), tüm SQL parametreli, özel dosyalar
`storage/` altında ve yetki denetimli, para işlemleri satır kilidi + Idempotency-Key ile. Bulunan açıkların çoğu **çalışan yetkisinin
kötüye kullanımı** (görevler ayrılığı) ve **yetki yükseltme** türündendir; hepsi kapatıldı. Üye → üye IDOR bulunmadı (otomatik tarama
dahil). CSP artık nonce tabanlı.

| # | Önem | Bulgu | Düzeltme | Dosya |
|---|---|---|---|---|
| Y1 | Yüksek | [bakiye] yetkilisi **kendi** bakiyesine çekilebilir para ekleyip çekebilirdi; [odeme] kendi havale bildirimini, [cekim] kendi çekimini onaylayabilir, [siparis] taraf olduğu itiraza, [borsa] alıcı/satıcısı olduğu borsa siparişine karar verebilir, [uye]/[cekim] kendi kimliğini onaylayabilirdi | `Perm::notSelf` → 403 `self_action` (yönetici hariç) | `app/src/Perm.php`, `65_admin_money.php`, `70_withdraw.php`, `55_orders.php`, `82_exchange.php`, `30_admin.php` |
| Y2 | Yüksek | [sms] yetkilisi e-posta sağlayıcısı/SMTP sunucusu/anahtarı/gönderen ve WhatsApp hesabını değiştirip yöneticinin **şifre sıfırlama ve 2FA iletilerini** kendi sunucusuna yönlendirebilirdi (hesap ele geçirme) | Altyapı alanları yalnız yönetici (403 `admin_only`); saat sınırı, gönderen adı, olay anahtarları çalışanda kalır | `app/routes/35_admin_mail.php` |
| O1 | Orta | [ayar] yetkilisi site adresini (`siteUrl`) değiştirerek şifre sıfırlama bağlantılarını kendi alan adına yönlendirebilir, köken izin listesine kendi alanını ekleyebilirdi | `siteUrl` değişikliği yalnız yönetici | `app/routes/92_site.php` |
| O2 | Orta | Canlı `index.php`'de CSP yoktu (satır içi betikler) | Nonce'lu `script-src 'nonce-…' 'strict-dynamic'`, `frame-ancestors 'none'`, COOP, Permissions-Policy, HSTS (https); 2 satır içi `onerror=` canlı pakette dinleyiciyle değiştirildi | `src/index-head.php.tpl`, `tools/build.php`, `src/js/prod/98s-csp.js` |
| O3 | Orta | Üyelik denemeleri yalnız BAŞARILI kayıtta sayılıyordu: "bu e-posta kayıtlı" yanıtıyla sınırsız hesap taraması | `reg_try` 30 / saat / IP (başarısızlar da sayılır) | `app/routes/10_auth.php` |
| O4 | Orta | IP hız sınırları IPv6'da tam adresle tutuluyordu (/64 içinde adres değiştirerek aşılabilir) | `RateLimit::key` IPv6'yı /64'e indirger (IPv4 ve ::ffff: eşlemesi aynen) | `app/src/RateLimit.php` |
| D1 | Düşük | Yoklama (poll), ilan metin araması, borsa fiyat sorgusu, 2FA doğrulama için IP/kullanıcı sınırı yoktu | 240/dk/üye, 120/dk/IP, 120/dk/IP, 30/15 dk/IP | `00_core.php`, `40_catalog.php`, `82_exchange.php`, `10_auth.php` |
| D2 | Düşük | Başkasının bildirim kimliğiyle `POST me/notifications/{id}/read` 200 dönüyordu (değişiklik yoktu ama varlık ayırt edilemiyordu) | 404 | `app/routes/20_me.php` |
| D3 | Düşük | Yedek yüklemede açılmış boyut sınırsızdı (sıkıştırma bombası diski doldurabilir; yalnız yönetici) | 1 GB sınırı | `app/src/Admin/Backup.php` |

Doğrulanan ve sorun bulunmayanlar: oturum kimliği girişte yenileniyor (fixation yok), anonim CSRF belirteci girişte değişiyor;
`session_ver` her istekte denetleniyor (şifre değişimi, yasaklama, çalışanlıktan çıkarma oturumları düşürüyor); 2FA'lı girişte kod
girilmeden oturum açılmıyor, Google ile girişte de 2FA soruluyor, kod 5 hatada kilitleniyor; güvenilir cihaz çerezi (YPT) kullanıcı,
süre, 2FA kanalı, `session_ver` ve şifre özetine HMAC ile bağlı; şifreler bcrypt (`PASSWORD_DEFAULT`, maliyet 10); giriş/şifremi
unuttum yanıtları hesabın varlığını ele vermiyor; tüm SQL parametreli (dinamik parçalar yalnız sabit sütun adları); yükleme türü
içerikten (finfo) belirleniyor, görseller GD ile yeniden kodlanıyor (EXIF atılıyor), SVG/HTML/PHP polyglot reddediliyor, ad rastgele;
özel türler (teslim kanıtı, itiraz, destek, dekont) `storage/media` altında, yalnız API'den, yetki denetimiyle ve `sandbox` CSP ile
sunuluyor; yedek indirme/geri yükleme/yükleme yalnız yönetici, yedek SQL olarak çalıştırılmıyor (ayrıştırılıp sütun izin listesiyle
parametreli yazılıyor), yedek ve medya yolları desenle doğrulanıyor (yol aşma yok); dış HTTP çağrıları yalnız sabit https adreslerine
(PayTR, Paraşüt, Bizim Hesap, Google, Meta) ve yönlendirme izlenmeden; ayarlar şifreli, tüm yönetim GET'lerinde gizli alanlar maskeli,
denetim kaydı `yp_redact`'tan geçiyor; beklenmeyen hatada genel Türkçe ileti (yığın/yol/SQL yok); eski `api/*.php` uçları 404.

## 2. Demo verisi

Canlı kurulum sahte üye/ilan/sipariş/defter kaydı **üretmez**: göçler yalnız server listesini (0002; 16 Metin2 TR + örnek PVP
serverları), ödeme yöntemlerini (0003) ve borsa alanlarını/ayarlarını (0005) boş tablolara yazar. Kurulumdaki "Demo verileriyle kur"
yalnız `demo_mode=1` yapar (hesap değiştirici). Bu yüzden ayrı bir "demo verisini sil" eylemi eklenmedi. Yayın öncesi yapılacaklar:
Yönetim › Ayarlar › Yayına alma'da **demo modu kapalı** (yayına hazırlık listesinde denetlenir; `demo/as` canlıda 403) ve
Yönetim › Serverlar'da örnek PVP serverlarından gerçekte olmayanları silmek.

## 3. CSP (canlı `index.php`)

```
default-src 'self'; script-src 'nonce-<128 bit>' 'strict-dynamic' 'unsafe-inline' https:;
style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' data: https://fonts.gstatic.com;
img-src 'self' data: blob: https:; media-src 'self' data: blob:; connect-src 'self' [+ Google Analytics kökenleri, GA kimliği girilmişse];
frame-src 'self' https://www.paytr.com; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self';
frame-ancestors 'none'; manifest-src 'self'
```
- Nonce her yanıtta yeni; `tools/build.php --prod` her `<script>` etiketine, açılış verisi etiketine `index.php` ekler.
  `'strict-dynamic'`: nonce'lu betiğin eklediği betikler (Google Analytics, Excel kitaplığı) çalışır; `'unsafe-inline' https:` yalnız
  CSP 1/2 tarayıcılar için yedektir (nonce destekleyen tarayıcı yok sayar).
- `style-src 'unsafe-inline'`: ön yüzde yüzlerce `style="…"` özniteliği var (PLAN §1.7'deki karar).
- Google ile giriş ve `wa.me` bağlantıları üst düzey gezinmedir (CSP etkilemez). `/widget/` kendi CSP'sini (`frame-ancestors *`) gönderir.
- Demo `index.html` (tek dosya) değişmedi; CSP yalnız canlı pakette.
- `tests/e2e/sec-fe.js`: ziyaretçi, alıcı, satıcı ve yönetici olarak 66 görünümde `securitypolicyviolation` olayı yok.

## 4. Testler

- `tests/http/idor.sh` (124 denetim): A/B/C üyeleri + 17 tek yetkili çalışan; elle seçilmiş sahiplik denetimleri, yönlendiriciden
  otomatik: kimlikli her üye rotası rastgele kimlikle (4xx), her yönetim rotası × ziyaretçi (401) / üye (403) / yetkisiz çalışan
  (403, ~3100 istek); bu sırada veritabanı iş durumu özeti ve tüm cüzdanlar değişmez; görevler ayrılığı, yetki yükseltme, toplu atama.
- `tests/http/sec.sh` (111): başlıklar/CSP, her değiştiren rotada CSRF/Origin/Sec-Fetch-Site (otomatik), XSS (sunucu HTML),
  yükleme, yol aşma, hız sınırları, oturum/2FA, sırlar, hata yanıtları.
- `tests/e2e/sec-fe.js` (18): CSP ihlali yok + saklanan XSS yükleri hiçbir ekranda çalışmıyor.

## 5. Sahibe kalanlar

1. Kurulum paketini **zip ile** yükleyin (içinde tek kullanımlık kurulum kodu var). Git/FTP ile kod yüklenip `storage/kurulum_kodu.php`
   yoksa, kurulum bitene kadar sihirbazı ilk açan kişi kurabilir.
2. `demo_mode` kapalı olmalı; örnek PVP serverlarını gözden geçirin.
3. Yönetici hesabında 2FA'yı açın (zorunlu değil — sahip kararı §9). Para yetkili çalışanlara da önerin.
4. Çalışan yetkilerini dar tutun: [bakim] yedek alıp silebilir; [sms] şablonları ve "kod tekrar sorulmasın" süresini değiştirebilir;
   [ayar] Google ile giriş ayarlarını değiştirebilir.
5. Hosting'de `mod_headers` açık olmalı (`.htaccess` HSTS ve `uploads/` sandbox başlıkları). SSL sertifikası yenilenmesini takip edin.

## 6. Bilinen eksikler

- Çalışanın **başka bir üye hesabıyla** (tanıdığıyla) işbirliği görevler ayrılığıyla engellenemez; denetim kaydı (audit_log) tutulur.
- `api/durum.php` PHP sürümünü gösterir (düşük; dosya demo kitine gömülü olduğu için bu turda değiştirilmedi).
- SMTP sunucusu olarak iç ağ adresi girilebilir (yalnız yönetici artık; paylaşımlı hostingde `localhost` meşru kullanım olduğu için engellenmedi).
- Yedek tarama (`Backup::scan`) çok uzun tek satırlı dosyada bellek tüketebilir (yalnız yönetici).
- Şifre özeti maliyeti 10 (varsayılan); paylaşımlı hostingde CPU için artırılmadı.
- `tests/e2e/p0b-fe.js` e-posta ayarları adımında (`#ml_bk`) zamanlamaya bağlı ara sıra takılıyor; değişiklik öncesi HEAD'de de görüldü.

## 7. Rota tablosu (otomatik: `php tests/http/_routes.php .` ile aynı kaynak)

| Yöntem | Rota | Giriş | Yetki | CSRF | Sahiplik / ek kural |
|---|---|---|---|---|---|
| GET | `boot` | herkes | – | – |  |
| GET | `poll` | üye | – | – |  |
| GET | `cron` | herkes | – | – |  |
| POST | `auth/register` | herkes | – | evet |  |
| POST | `auth/login` | herkes | – | evet |  |
| POST | `auth/tfa/verify` | herkes | – | evet |  |
| POST | `auth/tfa/resend` | herkes | – | evet |  |
| POST | `auth/tfa/switch` | herkes | – | evet |  |
| POST | `auth/logout` | herkes | – | evet |  |
| POST | `auth/forgot` | herkes | – | evet |  |
| POST | `auth/reset` | herkes | – | evet |  |
| GET | `auth/google/start` | herkes | – | – |  |
| GET | `auth/google/callback` | herkes | – | – |  |
| GET | `auth/google/pending` | herkes | – | – |  |
| POST | `auth/google/register` | herkes | – | evet |  |
| POST | `auth/google/link` | herkes | – | evet |  |
| POST | `me/google/unlink` | üye | – | evet | oturumdaki üye (user_id=?) |
| GET | `admin/integrations/google` | çalışan | muhasebe \| odeme \| ayar | – |  |
| PUT | `admin/integrations/google` | çalışan | ayar | evet |  |
| POST | `admin/integrations/google/test` | çalışan | ayar | evet |  |
| PUT | `me/profile` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `me/tfa` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `me/ibans` | üye | – | evet | oturumdaki üye (user_id=?) |
| DELETE | `me/ibans/{id}` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `me/notifications/read-all` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `me/notifications/{id}/read` | üye | – | evet | oturumdaki üye (user_id=?) |
| DELETE | `me/notifications/read` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `demo/as` | herkes | – | evet | yalnız demo_mode=1; çalışan hesabına yalnız yönetici |
| GET | `me/summary` | üye | – | – | oturumdaki üye (user_id=?) |
| GET | `admin/staff` | çalışan | calisan | – | Perm::grant: yalnız sahip olduğu yetkiler; yöneticiye dokunulmaz; üst yetkili kaldırılamaz |
| POST | `admin/staff` | çalışan | calisan | evet | Perm::grant: yalnız sahip olduğu yetkiler; yöneticiye dokunulmaz; üst yetkili kaldırılamaz |
| PUT | `admin/staff/{id}` | çalışan | calisan | evet | Perm::grant: yalnız sahip olduğu yetkiler; yöneticiye dokunulmaz; üst yetkili kaldırılamaz |
| DELETE | `admin/staff/{id}` | çalışan | calisan | evet | Perm::grant: yalnız sahip olduğu yetkiler; yöneticiye dokunulmaz; üst yetkili kaldırılamaz |
| GET | `admin/users` | çalışan | uye \| ara | – |  |
| GET | `admin/users/{id}` | çalışan | uye | – |  |
| POST | `admin/users/{id}/verify` | çalışan | uye | evet | P8b: kendisi değil |
| POST | `admin/users/{id}/ban` | çalışan | uye | evet | kendisi/yönetici değil; çalışanı yalnız yönetici |
| GET | `admin/today` | çalışan | staff | – |  |
| GET | `admin/search` | çalışan | ara | – |  |
| GET | `admin/settings/mail` | çalışan | sms | – | P8b: altyapı alanları yalnız yönetici |
| PUT | `admin/settings/mail` | çalışan | sms | evet | P8b: altyapı alanları yalnız yönetici |
| PUT | `admin/settings/sms` | çalışan | sms | evet | P8b: WhatsApp hesabı yalnız yönetici |
| POST | `admin/sms/check` | çalışan | sms | evet |  |
| PUT | `admin/settings/tfa` | çalışan | sms | evet |  |
| POST | `admin/mail/test` | çalışan | sms | evet |  |
| POST | `admin/sms/test` | çalışan | sms | evet |  |
| GET | `admin/outbox` | çalışan | sms | – |  |
| GET | `admin/templates` | çalışan | sms | – |  |
| PUT | `admin/templates/{k}` | çalışan | sms | evet |  |
| DELETE | `admin/templates/{k}` | çalışan | sms | evet |  |
| GET | `servers` | herkes | – | – |  |
| GET | `servers/{id}` | herkes | – | – |  |
| GET | `listings` | herkes | – | – |  |
| GET | `listings/{id}` | herkes | – | – | satıcı (seller_id); taslak/kaldırılan yalnız sahip + [ilan] |
| GET | `search/suggest` | herkes | – | – |  |
| GET | `users/{id}` | herkes | – | – |  |
| GET | `me/listings` | üye | – | – | oturumdaki üye (user_id=?) |
| POST | `listings` | üye | – | evet |  |
| PUT | `listings/{id}` | üye | – | evet | satıcı (seller_id); taslak/kaldırılan yalnız sahip + [ilan] |
| POST | `listings/{id}/unlist` | üye | – | evet | satıcı (seller_id); taslak/kaldırılan yalnız sahip + [ilan] |
| POST | `listings/{id}/free-bump` | üye | – | evet | satıcı (seller_id); taslak/kaldırılan yalnız sahip + [ilan] |
| GET | `admin/listings` | çalışan | ilan | – |  |
| POST | `admin/listings/{id}/approve` | çalışan | ilan | evet |  |
| POST | `admin/listings/{id}/remove` | çalışan | ilan | evet |  |
| PUT | `admin/settings/moderation` | çalışan | ilan | evet |  |
| PUT | `admin/covers/{k}` | çalışan | ilan | evet |  |
| DELETE | `admin/covers/{k}` | çalışan | ilan | evet |  |
| GET | `admin/servers` | çalışan | server | – |  |
| POST | `admin/servers` | çalışan | server | evet |  |
| PUT | `admin/servers/{id}` | çalışan | server | evet |  |
| DELETE | `admin/servers/{id}` | çalışan | server | evet |  |
| POST | `media` | üye | – | evet |  |
| GET | `media/{id}` | herkes | – | – | herkese açık tür ya da sahip / itiraz tarafı / ilgili yetkili |
| GET | `seo/sitemap.xml` | herkes | – | – |  |
| GET | `seo/robots.txt` | herkes | – | – |  |
| GET | `seo/meta` | herkes | – | – |  |
| GET | `admin/system/update` | çalışan | bakim | – |  |
| POST | `admin/system/update` | çalışan | bakim | evet |  |
| GET | `admin/settings/seo` | çalışan | seo | – |  |
| PUT | `admin/settings/seo` | çalışan | seo | evet |  |
| POST | `admin/seo/probe` | çalışan | seo | evet |  |
| GET | `me/tx` | üye | – | – | oturumdaki üye (user_id=?) |
| GET | `me/deposits` | üye | – | – | oturumdaki üye (user_id=?) |
| POST | `me/points/convert` | üye | – | evet | oturumdaki üye (user_id=?) |
| GET | `coupons/check` | üye | – | – |  |
| POST | `listings/{id}/dope` | üye | – | evet | satıcı (seller_id); taslak/kaldırılan yalnız sahip + [ilan] |
| POST | `orders` | üye | – | evet |  |
| GET | `orders/{id}` | üye | – | – | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| GET | `me/orders` | üye | – | – | oturumdaki üye (user_id=?) |
| POST | `orders/{id}/ready` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| POST | `orders/{id}/deliver` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| POST | `orders/{id}/confirm` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| POST | `orders/{id}/guarantee` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| POST | `orders/{id}/dispute` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| POST | `orders/{id}/messages` | üye | – | evet | alıcı/satıcı ya da [siparis] (Orders::canView/party) |
| GET | `admin/orders` | çalışan | siparis | – |  |
| POST | `admin/orders/{id}/resolve` | çalışan | siparis | evet | P8b: taraf olan çalışan karar veremez |
| POST | `deposits/paytr` | üye | – | evet |  |
| GET | `deposits/{oid}` | üye | – | – | user_id = oturum (yoksa 404) |
| POST | `deposits/manual` | üye | – | evet |  |
| GET | `admin/deposits` | çalışan | odeme | – |  |
| POST | `admin/deposits/{id}/approve` | çalışan | odeme | evet | P8b: kendi yüklemesi değil |
| POST | `admin/deposits/{id}/reject` | çalışan | odeme | evet | P8b: kendi yüklemesi değil |
| POST | `admin/balance` | çalışan | bakiye | evet | P8b: kendi bakiyesi değil |
| GET | `admin/coupons` | çalışan | kampanya | – |  |
| POST | `admin/coupons` | çalışan | kampanya | evet |  |
| POST | `admin/coupons/{id}/toggle` | çalışan | kampanya | evet |  |
| DELETE | `admin/coupons/{id}` | çalışan | kampanya | evet |  |
| GET | `admin/gateways` | çalışan | odeme | – |  |
| PUT | `admin/gateways` | çalışan | odeme | evet |  |
| POST | `admin/gateways/{id}/toggle` | çalışan | odeme | evet |  |
| POST | `admin/banks` | çalışan | odeme | evet |  |
| DELETE | `admin/banks/{id}` | çalışan | odeme | evet |  |
| GET | `admin/crypto-nets` | çalışan | odeme | – |  |
| POST | `admin/crypto-nets` | çalışan | odeme | evet |  |
| PUT | `admin/crypto-nets/{id}` | çalışan | odeme | evet |  |
| POST | `admin/crypto-nets/{id}/toggle` | çalışan | odeme | evet |  |
| DELETE | `admin/crypto-nets/{id}` | çalışan | odeme | evet |  |
| PUT | `admin/dopings` | çalışan | ilan | evet |  |
| GET | `admin/ledger` | çalışan | muhasebe | – |  |
| GET | `admin/money/summary` | çalışan | muhasebe | – |  |
| POST | `admin/money/check` | çalışan | muhasebe | evet |  |
| POST | `me/tc/verify` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `me/tc/confirm` | üye | – | evet | oturumdaki üye (user_id=?) |
| POST | `withdrawals` | üye | – | evet |  |
| GET | `me/withdrawals` | üye | – | – | oturumdaki üye (user_id=?) |
| GET | `admin/withdrawals` | çalışan | cekim \| muhasebe | – |  |
| POST | `admin/withdrawals/{id}/approve` | çalışan | cekim | evet | P8b: kendi çekimi değil |
| POST | `admin/withdrawals/{id}/reject` | çalışan | cekim | evet | P8b: kendi çekimi değil |
| POST | `admin/withdrawals/{id}/egp` | çalışan | cekim | evet | P8b: kendi çekimi değil |
| GET | `admin/withdrawals/{id}/egp` | çalışan | cekim \| muhasebe | – | P8b: kendi çekimi değil |
| GET | `admin/egp` | çalışan | cekim \| muhasebe | – |  |
| GET | `admin/users/{id}/tc-full` | çalışan | cekim \| muhasebe | – | P8b: kendi kimliği değil |
| POST | `admin/users/{id}/tc-full` | çalışan | cekim \| muhasebe | evet | P8b: kendi kimliği değil |
| POST | `admin/users/{id}/tc-reset` | çalışan | uye | evet | P8b: kendi kimliği değil |
| POST | `admin/users/{id}/tc-ask` | çalışan | cekim \| muhasebe | evet | P8b: kendi kimliği değil |
| POST | `admin/users/{id}/tc-approve` | çalışan | cekim \| uye | evet | P8b: kendi kimliği değil |
| GET | `admin/settings/withdraw` | çalışan | cekim \| muhasebe | – |  |
| PUT | `admin/settings/tc` | çalışan | cekim | evet |  |
| PUT | `admin/settings/wdfee` | çalışan | cekim | evet |  |
| PUT | `admin/settings/egp` | çalışan | cekim | evet |  |
| GET | `admin/reports/daily` | çalışan | muhasebe | – |  |
| GET | `admin/reports/monthly` | çalışan | muhasebe | – |  |
| GET | `admin/reports/export` | çalışan | muhasebe | – |  |
| GET | `admin/accounting/jobs` | çalışan | muhasebe | – |  |
| POST | `admin/accounting/jobs/{id}/retry` | çalışan | muhasebe | evet |  |
| POST | `admin/accounting/run` | çalışan | muhasebe | evet |  |
| GET | `admin/integrations` | çalışan | muhasebe \| odeme | – |  |
| PUT | `admin/integrations/etbis` | çalışan | muhasebe \| odeme | evet |  |
| PUT | `admin/integrations/{svc}` | çalışan | muhasebe \| odeme | evet |  |
| POST | `admin/integrations/{svc}/test` | çalışan | muhasebe \| odeme | evet |  |
| GET | `exchange` | herkes | – | – |  |
| GET | `exchange/quote` | herkes | – | – |  |
| POST | `exchange/orders` | üye | – | evet |  |
| POST | `exchange/offers` | üye | – | evet |  |
| POST | `exchange/offers/{id}/cancel` | üye | – | evet | emir sahibi ya da [borsa] |
| PUT | `exchange/orders/{id}/fields` | üye | – | evet | sipariş sahibi (user_id) |
| POST | `exchange/orders/{id}/ready` | üye | – | evet | sipariş sahibi (user_id) |
| GET | `me/exchange` | üye | – | – | oturumdaki üye (user_id=?) |
| GET | `admin/ex/orders` | çalışan | borsa | – |  |
| GET | `admin/ex/orders/{id}` | çalışan | borsa | – |  |
| GET | `admin/ex/offers` | çalışan | borsa | – |  |
| POST | `admin/ex/orders/{id}/claim` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/pair` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/unpair` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/unpair-all` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/match` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/deliver` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/done` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/cancel` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/call` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/orders/{id}/info` | çalışan | borsa | evet | P8b: alıcı/satıcısı olduğu sipariş değil |
| POST | `admin/ex/power` | çalışan | borsa | evet |  |
| PUT | `admin/ex/switch` | çalışan | borsa | evet |  |
| PUT | `admin/ex/offmsg` | çalışan | borsa | evet |  |
| GET | `admin/ex/settings` | çalışan | borsa_ayar \| borsa | – |  |
| PUT | `admin/ex/markets` | çalışan | borsa_ayar | evet |  |
| POST | `admin/ex/markets` | çalışan | borsa_ayar | evet |  |
| DELETE | `admin/ex/markets/{id}` | çalışan | borsa_ayar | evet |  |
| PUT | `admin/ex/fields/{set}` | çalışan | borsa_ayar | evet |  |
| POST | `admin/ex/fields/{set}` | çalışan | borsa_ayar | evet |  |
| DELETE | `admin/ex/fields/{set}/{key}` | çalışan | borsa_ayar | evet |  |
| POST | `admin/ex/fields/{set}/{key}/up` | çalışan | borsa_ayar | evet |  |
| PUT | `admin/ex/notify` | çalışan | borsa_ayar | evet |  |
| GET | `ep/products` | herkes | – | – |  |
| POST | `ep/orders` | üye | – | evet |  |
| GET | `me/ep-orders` | üye | – | – | oturumdaki üye (user_id=?) |
| GET | `admin/ep/products` | çalışan | ep | – |  |
| POST | `admin/ep/products` | çalışan | ep | evet |  |
| PUT | `admin/ep/products/{id}` | çalışan | ep | evet |  |
| POST | `admin/ep/products/{id}/toggle` | çalışan | ep | evet |  |
| DELETE | `admin/ep/products/{id}` | çalışan | ep | evet |  |
| DELETE | `admin/ep/codes/{id}` | çalışan | ep | evet |  |
| PUT | `admin/settings/hh` | çalışan | ep | evet |  |
| GET | `admin/ep/log` | çalışan | ep | – |  |
| GET | `admin/ep/orders/{id}/code` | çalışan | ep | – |  |
| GET | `ads/availability` | herkes | – | – |  |
| POST | `ads` | üye | – | evet |  |
| GET | `me/ads` | üye | – | – | oturumdaki üye (user_id=?) |
| POST | `ads/events` | herkes | – | evet |  |
| GET | `admin/ads` | çalışan | reklam | – |  |
| GET | `admin/ads/{id}` | çalışan | reklam | – |  |
| POST | `admin/ads/{id}/approve` | çalışan | reklam | evet |  |
| POST | `admin/ads/{id}/reject` | çalışan | reklam | evet |  |
| POST | `admin/ads/{id}/toggle` | çalışan | reklam | evet |  |
| POST | `admin/ads/{id}/extend` | çalışan | reklam | evet |  |
| POST | `admin/ads/{id}/media` | çalışan | reklam | evet |  |
| DELETE | `admin/ads/{id}/media` | çalışan | reklam | evet |  |
| DELETE | `admin/ads/{id}` | çalışan | reklam | evet |  |
| PUT | `admin/packs` | çalışan | reklam | evet |  |
| GET | `admin/slides` | çalışan | reklam | – |  |
| POST | `admin/slides` | çalışan | reklam | evet |  |
| POST | `admin/slides/{id}/toggle` | çalışan | reklam | evet |  |
| POST | `admin/slides/{id}/media` | çalışan | reklam | evet |  |
| DELETE | `admin/slides/{id}/media` | çalışan | reklam | evet |  |
| DELETE | `admin/slides/{id}` | çalışan | reklam | evet |  |
| GET | `campaigns` | herkes | – | – |  |
| POST | `spin` | üye | – | evet |  |
| POST | `raffles/{id}/free-ticket` | üye | – | evet | üyenin kendi bileti |
| GET | `me/referrals` | üye | – | – | oturumdaki üye (user_id=?) |
| PUT | `me/marketing` | üye | – | evet | oturumdaki üye (user_id=?) |
| GET | `admin/raffles` | çalışan | kampanya | – |  |
| POST | `admin/raffles` | çalışan | kampanya | evet |  |
| POST | `admin/raffles/{id}/draw` | çalışan | kampanya | evet |  |
| GET | `admin/raffles/{id}/verify` | çalışan | kampanya | – |  |
| DELETE | `admin/raffles/{id}` | çalışan | kampanya | evet |  |
| GET | `admin/wheel` | çalışan | kampanya | – |  |
| PUT | `admin/settings/wheel` | çalışan | kampanya | evet |  |
| POST | `admin/spins/reset` | çalışan | kampanya | evet |  |
| PUT | `admin/vip` | çalışan | vip | evet |  |
| PUT | `admin/settings/referral` | çalışan | vip | evet |  |
| GET | `admin/referrals` | çalışan | vip | – |  |
| POST | `admin/referrals/flags/{id}/seen` | çalışan | vip | evet |  |
| GET | `admin/winback` | çalışan | uye | – |  |
| POST | `admin/winback` | çalışan | uye | evet |  |
| GET | `support/ticket` | üye | – | – | üyenin kendi talebi |
| POST | `support/messages` | üye | – | evet | üyenin kendi talebi |
| POST | `support/escalate` | üye | – | evet | üyenin kendi talebi |
| POST | `support/rate` | üye | – | evet | üyenin kendi talebi |
| GET | `admin/tickets` | çalışan | destek | – |  |
| GET | `admin/tickets/{id}` | çalışan | destek | – |  |
| POST | `admin/tickets/{id}/claim` | çalışan | destek | evet |  |
| POST | `admin/tickets/{id}/reply` | çalışan | destek | evet |  |
| POST | `admin/tickets/{id}/close` | çalışan | destek | evet |  |
| POST | `admin/tickets/{id}/transfer` | çalışan | destek | evet |  |
| GET | `admin/settings/support` | çalışan | destek | – |  |
| PUT | `admin/settings/support` | çalışan | destek | evet |  |
| GET | `dm` | üye | – | – | konuşma = oturumdaki üye + karşı taraf |
| GET | `dm/{peer}` | üye | – | – | konuşma = oturumdaki üye + karşı taraf |
| POST | `dm/{peer}` | üye | – | evet | konuşma = oturumdaki üye + karşı taraf |
| GET | `admin/flagged` | çalışan | mesaj | – |  |
| POST | `admin/flagged/seen-all` | çalışan | mesaj | evet |  |
| POST | `admin/flagged/{id}/seen` | çalışan | mesaj | evet |  |
| GET | `posts` | herkes | – | – |  |
| GET | `posts/{slug}` | herkes | – | – |  |
| GET | `pages/{k}` | herkes | – | – |  |
| POST | `partner-apps` | herkes | – | evet |  |
| GET | `admin/posts` | çalışan | seo | – |  |
| POST | `admin/posts` | çalışan | seo | evet |  |
| PUT | `admin/posts/{id}` | çalışan | seo | evet |  |
| DELETE | `admin/posts/{id}` | çalışan | seo | evet |  |
| GET | `admin/backlinks` | çalışan | seo | – |  |
| POST | `admin/backlinks` | çalışan | seo | evet |  |
| PUT | `admin/backlinks/{id}` | çalışan | seo | evet |  |
| DELETE | `admin/backlinks/{id}` | çalışan | seo | evet |  |
| POST | `admin/partner-apps/{id}/approve` | çalışan | seo | evet |  |
| POST | `admin/partner-apps/{id}/reject` | çalışan | seo | evet |  |
| GET | `admin/pages` | çalışan | ayar | – |  |
| PUT | `admin/pages/{k}` | çalışan | ayar | evet |  |
| POST | `admin/pages/{k}/reset` | çalışan | ayar | evet |  |
| GET | `admin/settings/site` | çalışan | ayar | – | P8b: siteUrl yalnız yönetici |
| PUT | `admin/settings/site` | çalışan | ayar | evet | P8b: siteUrl yalnız yönetici |
| PUT | `admin/settings/company` | çalışan | ayar | evet |  |
| PUT | `admin/settings/etbis` | çalışan | ayar | evet |  |
| POST | `admin/settings/etbis/img` | çalışan | ayar | evet |  |
| DELETE | `admin/settings/etbis/img` | çalışan | ayar | evet |  |
| GET | `admin/golive` | çalışan | ayar \| bakim | – |  |
| PUT | `admin/settings/golive` | çalışan | ayar | evet | yalnız yönetici |
| GET | `admin/maint` | çalışan | bakim | – |  |
| PUT | `admin/settings/maint` | çalışan | bakim | evet |  |
| GET | `admin/backups` | çalışan | bakim | – |  |
| POST | `admin/backups` | çalışan | bakim | evet |  |
| GET | `admin/backups/{id}/download` | çalışan | bakim | – | yalnız yönetici |
| DELETE | `admin/backups/{id}` | çalışan | bakim | evet |  |
| POST | `admin/backups/{id}/restore` | çalışan | bakim | evet | yalnız yönetici |
| POST | `admin/backups/upload` | çalışan | bakim | evet | yalnız yönetici |
| PUT | `admin/settings/backup` | çalışan | bakim | evet |  |
| POST | `admin/update` | çalışan | bakim | evet |  |

## Appendix (English)

High: staff self-dealing (own balance, own deposit/withdrawal approval, resolving own dispute/exchange order, own KYC) → `Perm::notSelf`
(403 `self_action`, admin exempt); `sms` staff could re-point mail/WhatsApp transport and intercept the admin's password-reset/2FA
messages → transport fields admin-only. Medium: `ayar` staff could change `siteUrl` (reset links, origin allowlist) → admin-only;
no CSP on prod `index.php` → nonce + `strict-dynamic`; registration enumeration unlimited on failures → 30/h/IP; IPv6 rate-limit keys
grouped to /64. Low: missing limits on poll/search/quote/2FA verify; notification id probing; gzip-bomb backup upload.
No member-to-member IDOR, SQL injection, stored XSS execution or path traversal found. Prod seeds no fake data (see §2).
