<?php
/*
 * yangpazar.com · ana sayfa (tools/build.php --prod üretir; elle düzenlemeyin, değişiklikleri src/ içinde yapın)
 *
 * - Kurulum tamamlanmadıysa /kurulum/ sihirbazına yönlendirir.
 * - Açılış verisini (GET /api/v1/boot ile aynı: CSRF, herkese açık ayarlar, oturumdaki üye, bildirimler)
 *   sayfaya window.YP_BOOT olarak yazar; böylece ilk açılışta ayrı bir istek gerekmez.
 * - window.YP_MODE='prod': ön yüz localStorage demo yerine sunucu API'sini kullanır.
 * - <head>: YP\Seo::forRequest() başlık/meta/canonical/JSON-LD (statik <title> yerine); <main id="app">: arama motorları
 *   için önceden oluşturulmuş içerik (YP\Seo::body; uygulama açılınca kendi görünümüyle değiştirir).
 * - Adresler: /metin2-pvp/<server>/<kategori>/<ilan>-l7 (rewrite çalışıyorsa) ya da /?p=metin2-pvp/… (yedek). Eski biçimler,
 *   ?p= ↔ temiz adres ve sonda / olan adresler 301 ile kanonik adrese gider; bilinmeyen adres gerçek 404 döner.
 * - ?yp_probe=…: rewrite denetimi (Yönetim › SEO). Yanıt X-YP-Page: probe başlığı taşır; temiz adresle gelen istek kaydedilir.
 */
require __DIR__ . '/app/bootstrap.php';

// P8b: her yanıtta yeni CSP nonce'u; tüm <script> etiketleri (açılış verisi + assets/js/*) bunu taşır
$ypNonce = bin2hex(random_bytes(16));
if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store, max-age=0');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=(), payment=(self "https://www.paytr.com")');
    if (yp_is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header_remove('X-Powered-By');
}
if (!YP\Store::installed()) {
    header('Location: kurulum/', true, 302);
    exit;
}
if (isset($_GET['yp_probe'])) {
    // rewrite denetimi: buraya temiz adresle (/metin2-pvp?yp_probe=…) ulaşıldıysa rewrite çalışıyor (forRequest kaydeder)
    YP\Seo::forRequest();
    header('Content-Type: text/plain; charset=utf-8');
    header('X-YP-Page: probe');
    header('X-Robots-Tag: noindex');
    echo 'ok';
    exit;
}
$ypBoot = null;
try {
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) === 0) {
            $h[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        }
    }
    // Sayfa açılışı bir gezinmedir (Google'dan gelen ziyaretçi dahil): köken denetimi API çağrıları içindir.
    unset($h['origin'], $h['sec-fetch-site']);
    $out = YP\Http\Kernel::dispatch(new YP\Http\Req('GET', 'boot', [], null, $h, yp_client_ip()));
    if (!empty($out[1]['ok']) && isset($out[1]['data'])) {
        $ypBoot = $out[1]['data'];
    }
} catch (\Throwable $e) {
    try {
        YP\Log::write('hata', 'Ana sayfa açılış verisi: ' . get_class($e) . ': ' . $e->getMessage());
    } catch (\Throwable $e2) {
    }
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$ypBase = rtrim(str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/index.php')), '/') . '/';
$ypJ = function ($v) {
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
};
// Sunucu tarafı SEO: <title>, description, robots, canonical, Open Graph, JSON-LD, 301 ve 404. Hiçbir zaman hata fırlatmaz.
// <base>: temiz adreste açılan sayfada göreli assets/ yolları site kökünden çözülsün.
$ypSeo = YP\Seo::forRequest();
$ypM = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';
if ($ypSeo && !empty($ypSeo['redirect']) && ($ypM === 'GET' || $ypM === 'HEAD') && !headers_sent()) {
    header('Location: ' . $ypBase . ltrim((string)$ypSeo['redirect'], '/'), true, 301);
    exit;
}
if ($ypSeo && !headers_sent()) {
    if ((int)$ypSeo['status'] === 404) {
        http_response_code(404);
    }
    header('X-YP-Page: ' . preg_replace('/[^A-Za-z0-9_\/?=&.-]/', '', (string)$ypSeo['route']));
}
// P7 bakım modu: ziyaretçiye 503 + Retry-After (arama motorları sayfayı "geçici kapalı" bilir); çalışanlar siteyi normal açar
if (is_array($ypBoot) && !empty($ypBoot['set']['maint']['on']) && !headers_sent()
    && !(isset($ypBoot['me']) && is_array($ypBoot['me']) && (!empty($ypBoot['me']['staff']) || !empty($ypBoot['me']['admin'])))) {
    http_response_code(503);
    header('Retry-After: 600');
}
// ilk temiz adres isteği rewrite'ı doğrulamış olabilir: açılış verisindeki adres kipi güncel olsun
if ($ypSeo && is_array($ypBoot) && isset($ypBoot['set']) && is_array($ypBoot['set'])) {
    try {
        $ypBoot['set']['seo'] = YP\Seo::publicSeo(YP\Db::main());
    } catch (\Throwable $e) {
    }
}
// P8b Content-Security-Policy: betikler yalnız nonce ile (strict-dynamic: nonce'lu betiğin eklediği betikler — Google Analytics,
// Excel kitaplığı — da çalışır; satır içi on*= işleyicileri ve javascript: adresleri çalışmaz). Stiller satır içi (style="…")
// kullanıldığı için 'unsafe-inline'. Çerçeve: yalnız PayTR ödeme sayfası ve sitenin kendi widget önizlemesi; bu sayfa hiçbir
// siteye çerçevelenemez (frame-ancestors 'none'; /widget/ kendi başlığını gönderir).
$ypConnect = "'self'";
if (is_array($ypBoot) && !empty($ypBoot['set']['seo']['ga'])) {
    $ypConnect .= ' https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com';
}
if (!headers_sent()) {
    header("Content-Security-Policy: default-src 'self'; script-src 'nonce-" . $ypNonce . "' 'strict-dynamic' 'unsafe-inline' https:; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' data: https://fonts.gstatic.com; "
        . "img-src 'self' data: blob: https:; media-src 'self' data: blob:; connect-src " . $ypConnect . '; '
        . "frame-src 'self' https://www.paytr.com; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'; manifest-src 'self'");
}
$ypBootTag = '<script nonce="' . $ypNonce . '">window.YP_MODE="prod";window.YP_BASE=' . $ypJ($ypBase) . ';window.YP_BOOT=' . $ypJ($ypBoot) . ';</script>';
$ypHead = '<base href="' . htmlspecialchars($ypBase, ENT_QUOTES, 'UTF-8') . '">' . "\n"
    . ($ypSeo ? $ypSeo['html'] : '<title>yangpazar.com · Metin2 Yang, Won, EP ve İtem Pazaryeri</title>' . "\n");
$ypBody = '';
if ($ypSeo) {
    try {
        $ypBody = YP\Seo::body(YP\Db::main(), $ypSeo);
    } catch (\Throwable $e) {
        YP\Log::write('hata', 'SEO içerik: ' . get_class($e) . ': ' . $e->getMessage());
    }
}
?>
