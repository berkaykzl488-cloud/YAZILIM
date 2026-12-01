<?php
/**
 * e-Belge entegratörü (e-Gider Pusulası) — 0.9, YALNIZ YÖNETİM. Ayrıntı: app/src/EBelge/Connectors.php
 *   GET  admin/settings/ebelge        [cekim|muhasebe]  seçili entegratör, ortam, bilgiler (gizliler maskeli), alan şeması, son test
 *   PUT  admin/settings/ebelge        YALNIZ YÖNETİCİ (P8b: API bilgileri)  {provider, env: test|canli, vals:{alan: değer}}
 *   POST admin/settings/ebelge/test   [cekim|muhasebe]  "Bağlantıyı test et"
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Auth;
use YP\Db;
use YP\EBelge\Connectors;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Money\Api;
use YP\Perm;
use YP\RateLimit;

return function (Router $r) {
    $S = function ($csrf = true) {
        return ['auth' => 'staff', 'perm' => ['cekim', 'muhasebe'], 'csrf' => $csrf];
    };
    $out = function (Db $db) {
        return ['ebelge' => Connectors::view($db), 'integrators' => Connectors::schema(), 'admin' => Perm::isAdmin(Auth::$user)];
    };

    $r->get('admin/settings/ebelge', function (Req $q, Db $db) use ($out) {
        return ['data' => $out($db)];
    }, $S(false));

    $r->put('admin/settings/ebelge', function (Req $q, Db $db) use ($out) {
        if (!Perm::isAdmin(Auth::$user)) {
            throw new HttpError(403, 'e-Belge entegratörünü ve API bilgilerini yalnız yönetici değiştirebilir.', 'admin_only');
        }
        $ch = Connectors::save($db, Auth::$user, Api::body($q));
        $v = Connectors::view($db);
        return ['msg' => 'e-Belge entegratörü kaydedildi.' . ($v['provider'] !== '' && Connectors::LIST[$v['provider']][1] !== 'manual'
            ? ($v['configured'] ? ' Şimdi "Bağlantıyı test et" ile deneyin.' : ' Zorunlu bilgiler eksik.') : ''), 'data' => $out($db) + ['changed' => $ch]];
    }, $S());

    $r->post('admin/settings/ebelge/test', function (Req $q, Db $db) use ($out) {
        RateLimit::enforce('ebelge_test:' . (int)Auth::$user['id'], 10, 300, true, 'Çok fazla deneme yaptınız. 5 dakika sonra tekrar deneyin.');
        $res = Connectors::test($db, Auth::$user);
        return ['msg' => $res['msg'], 'data' => ['ok' => $res['ok'], 'test' => $res] + $out($db)];
    }, $S());
};
