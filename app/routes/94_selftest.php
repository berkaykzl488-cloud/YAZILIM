<?php
/**
 * P8 sistem öz-sınaması (yalnız YÖNETİCİ). Sayfa: /kurulum/selftest/ (bu uçları çağırır). Ayrıntı: YP\Admin\SelfTest
 *   GET  admin/selftest        ortam bilgisi (PHP, eklentiler, veritabanı sürümü, karakter seti, sql_mode, sınırlar, cron, HTTPS)
 *   POST admin/selftest/run    {step: start|schema|charset|parity|locks|backup|cleanup, id}
 *                              start → {id, prefix, steps}; diğerleri geçici önekli tablolarda çalışır, gerçek tablolara yazmaz.
 * Hız sınırı: saatte 6 başlatma, 80 adım (kullanıcı başına). CSRF zorunlu (POST).
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Admin\SelfTest;
use YP\Auth;
use YP\Db;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Perm;
use YP\RateLimit;

return function (Router $r) {
    $admin = function () {
        if (!Perm::isAdmin(Auth::$user)) {
            throw HttpError::forbidden('Öz-sınamayı yalnız yönetici (site sahibi) çalıştırabilir.');
        }
    };
    $opt = ['auth' => 'staff', 'perm' => 'bakim'];

    $r->get('admin/selftest', function (Req $q, Db $db) use ($admin) {
        $admin();
        return ['data' => ['env' => SelfTest::env($db), 'steps' => SelfTest::STEPS, 'dialect' => $db->dialect]];
    }, $opt);

    $r->post('admin/selftest/run', function (Req $q, Db $db) use ($admin) {
        $admin();
        $in = $q->body();
        $step = isset($in['step']) && is_string($in['step']) ? $in['step'] : '';
        $uid = (int)Auth::$user['id'];
        if ($step === 'start') {
            RateLimit::enforce('selftest_start:' . $uid, 6, 3600, true, 'Öz-sınama bir saatte en çok 6 kez başlatılabilir. Lütfen biraz sonra tekrar deneyin.');
            return ['data' => SelfTest::start($db, $uid)];
        }
        if (!isset(SelfTest::STEPS[$step])) {
            throw HttpError::validation(['step' => 'Geçersiz adım.']);
        }
        $id = isset($in['id']) ? $in['id'] : '';
        if (!SelfTest::valid($id)) {
            throw HttpError::validation(['id' => 'Öz-sınama oturumu bulunamadı ya da süresi doldu. Yeniden başlatın.']);
        }
        RateLimit::enforce('selftest_step:' . $uid, 80, 3600);
        return ['data' => SelfTest::step($db, $id, $step)];
    }, $opt);
};
