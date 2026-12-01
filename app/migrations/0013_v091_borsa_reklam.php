<?php
/**
 * 0.9.1:
 *   - Borsa: settings.ex'e "SAT tavanı: referansın % kaç üstü" (exSellCap, varsayılan 5) eksikse eklenir → tavan = R × 1,05.
 *   - Reklam paketleri (docs/BORSA-MODEL-0.9.md değil; Reklam Ver sayfası): "Site Giriş Reklamı" (960 × 930), "Pop-up Reklam" (650 × 450),
 *     "Site Sol/Sağ" (230 × 950) — sabit süreli (7 gün), tek fiyatlı, dönüşümlü (en fazla 5 reklam) paketler. Kayıtlı paket ayarı varsa:
 *       · popup / yan: ad ve açıklama yenilenir, fiyat = eski 7 günlük fiyat (yönetimin girdiği değer korunur), süre 7 gün,
 *         aynı anda en fazla = en az 5 (dönüşümlü). Yayındaki / onay bekleyen popup ve yan reklamları aynen devam eder.
 *       · giris: kodda varsayılan (fiyat 0 = "fiyat yönetimden belirlenir", satılmaz).
 *       · diğer alanlar (slider, banner, alt banner, metin, premium) aynen kalır, "on" (satışta) bayrağı eklenir; yönetim kapatabilir.
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Db;
use YP\Growth\Ads;
use YP\Settings;

return function (Db $db) {
    Settings::clearCache();
    $c = Settings::get('ex', $db);
    if (is_array($c) && !array_key_exists('exSellCap', $c)) {
        $c['exSellCap'] = 5;
        Settings::set('ex', $c, null, $db);
    }
    $p = Settings::get('packs', $db);
    if (is_array($p)) {
        foreach (['popup', 'yan'] as $k) {
            if (!isset($p[$k]) || !is_array($p[$k]) || array_key_exists('price', $p[$k])) {
                continue;
            }
            $old = isset($p[$k]['p']) && is_array($p[$k]['p']) ? array_values($p[$k]['p']) : [];
            $p[$k]['price'] = isset($old[1]) ? max(0, round((float)$old[1], 2)) : 0;
            $p[$k]['days'] = 7;
            $p[$k]['cap'] = max(5, isset($p[$k]['cap']) ? (int)$p[$k]['cap'] : 1);
            $p[$k]['name'] = Ads::PACKS0[$k]['name'];
            $p[$k]['desc'] = Ads::PACKS0[$k]['desc'];
        }
        foreach ($p as $k => $v) {
            if (is_array($v) && !array_key_exists('on', $v)) {
                $p[$k]['on'] = true;
            }
        }
        Settings::set('packs', $p, null, $db);
    }
};
