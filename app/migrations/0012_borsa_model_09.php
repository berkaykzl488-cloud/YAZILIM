<?php
/**
 * 0.9: Yang Borsası yeni çalışma modeli (docs/BORSA-MODEL-0.9.md). Kur elle girilmez; fiyat satış emirlerinden hesaplanır.
 *   - settings.ex: makas (%10), asgari kâr (%3), referans emir sayısı (5), bölme hakkı (3) eksikse eklenir (yönetimden değiştirilebilir)
 *   - ex_markets.ref ("son bilinen R") boşsa eski kurlardan doldurulur: önce satıştaki emirlerin en ucuz 5'inin ortalaması, yoksa eski
 *     SAT tavanı (max), o da yoksa eski AL fiyatı ÷ 1,10. Böylece emri olmayan serverlarda da güncellemeden sonra fiyat görünür.
 *   - eski buy / max / margin_bp sütunlarına dokunulmaz. Açık siparişler ilk eşleşme turunda (yeni emir, ayar kaydı ya da cron) eşleşir.
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Db;
use YP\Exchange\Exchange;
use YP\Settings;

return function (Db $db) {
    Settings::clearCache();
    $c = Settings::get('ex', $db);
    if (is_array($c)) {
        $ch = false;
        foreach (['exSpread' => 10, 'exMinProfit' => 3, 'exRefN' => 5, 'exMaxSplit' => 3] as $k => $v) {
            if (!array_key_exists($k, $c)) {
                $c[$k] = $v;
                $ch = true;
            }
        }
        if ($ch) {
            Settings::set('ex', $c, null, $db);
        }
    }
    $now = yp_now_ms();
    foreach ($db->all('SELECT * FROM {ex_markets} WHERE ref IS NULL') as $m) {
        list($r, $live) = Exchange::refOf($db, $m);
        if (!$live) {
            $r = (int)$m['max'] > 0 ? (int)$m['max'] : ((int)$m['buy'] > 0 ? intdiv((int)$m['buy'] * 100 + 55, 110) : null);
        }
        if ($r !== null && $r > 0) {
            $db->update('ex_markets', ['ref' => $r, 'ref_at' => $now], 'id=?', [(int)$m['id']]);
        }
    }
};
