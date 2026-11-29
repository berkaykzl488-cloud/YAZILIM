<?php
/** Çekirdek: boot, poll, cron (PLAN §4 P0) */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Auth;
use YP\Catalog;
use YP\Cron;
use YP\Db;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Perm;
use YP\PermMap;
use YP\Present;
use YP\RateLimit;
use YP\Settings;
use YP\Store;

return function (Router $r) {
    // Sayfa açılışında gereken her şey: CSRF, sunucu saati, herkese açık ayarlar, oturumdaki üye, bildirimler.
    $r->get('boot', function (Req $q, Db $db) {
        $u = Auth::$user;
        $data = [
            'csrf' => Auth::csrf(),
            'now'  => yp_now_ms(),
            'set'  => Settings::publicSet($db),
            'me'   => $u ? Present::me($db, $u) : null,
            'cur'  => $u ? 'u' . (int)$u['id'] : null,
            'notifs' => [],
            'unread' => ['n' => 0],
        ];
        // P1 katalog: serverlar (kategori bazında aktif ilan sayılarıyla: n), hazır ilan görselleri, ilk ilan sayfası + satıcıları
        $data['servers'] = Catalog::servers($db);
        $data['covers'] = Catalog::covers($db);
        list($rows, $next) = Catalog::query($db, ['sort' => 'yeni'], 24);
        list($data['listings'], $data['users']) = Catalog::presentMany($db, $rows);
        $data['listingsNext'] = $next;
        if ($u) {
            $rows = $db->all('SELECT * FROM {notifications} WHERE user_id=? ORDER BY id DESC LIMIT 50', [(int)$u['id']]);
            $data['notifs'] = array_map([Present::class, 'notif'], $rows);
            $data['unread']['n'] = (int)$db->val('SELECT COUNT(*) FROM {notifications} WHERE user_id=? AND is_read=0', [(int)$u['id']]);
            if (Perm::isStaff($u)) {
                $data['permLabels'] = PermMap::PERMS;
                $data['permGroups'] = PermMap::GROUPS;
            }
        }
        return ['data' => YP\Hooks::run('boot', $data, $db, $u)]; // alan dosyaları ek dilim katar (ör. 50_wallet.php)
    }, ['auth' => 'none', 'csrf' => false]);

    // Kısa yoklama: ?n=<son bildirim no> → yeni bildirimler + okunmamış sayısı
    $r->get('poll', function (Req $q, Db $db) {
        $u = Auth::$user;
        // P8b: istemci 8 sn'de bir yoklar; sekme/sekme çoğaltma ya da betik ile sunucuyu yormasın (429 → istemci yavaşlar)
        RateLimit::enforce('poll:' . (int)$u['id'], 240, 60, true, 'Çok sık yenileme isteği. Lütfen biraz bekleyin.');
        $after = 0;
        $n = $q->q('n');
        if ($n !== '' && preg_match('/^n?([0-9]{1,18})$/', $n, $m)) {
            $after = (int)$m[1];
        }
        $rows = $db->all('SELECT * FROM {notifications} WHERE user_id=? AND id>? ORDER BY id DESC LIMIT 50', [(int)$u['id'], $after]);
        return ['data' => YP\Hooks::run('poll', [
            'now'    => yp_now_ms(),
            'notifs' => array_map([Present::class, 'notif'], $rows),
            'unread' => ['n' => (int)$db->val('SELECT COUNT(*) FROM {notifications} WHERE user_id=? AND is_read=0', [(int)$u['id']])],
        ], $db, $u, $q)];
    }, ['auth' => 'user', 'csrf' => false]);

    // cron-job.org gibi dış zamanlayıcılar için: /api/v1/cron?key=…
    $r->get('cron', function (Req $q, Db $db) {
        RateLimit::enforce('cron_ip:' . $q->ip, 30, 600);
        $app = Store::app();
        $key = $q->q('key');
        if ($key === '' || empty($app['cron_key']) || !hash_equals((string)$app['cron_key'], $key)) {
            throw new HttpError(403, 'Cron anahtarı hatalı.', 'bad_key');
        }
        return ['data' => Cron::run($db, 25, 'url')];
    }, ['auth' => 'none', 'csrf' => false]);
};
