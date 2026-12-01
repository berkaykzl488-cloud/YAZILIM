<?php
/**
 * Yang Borsası (PLAN §4 P4). Para işlemleri YP\Exchange\Exchange + Ledger üzerinden, satır kilitli.
 *
 * Üye:
 *   GET  exchange                         pazarlar, satış sırası (satıcılar maskeli), stok, net stok (net: satışta − eşlenmemiş açık sipariş); girişliyse kendi siparişleri ve emirleri
 *   GET  exchange/quote?m=&qty=           AL fiyatı (R × (1 + makas)), tutar, hemen eşleşebilecek adet (0.9 eşleşme planı)
 *   POST exchange/orders                  {market, qty, f, price?}  alım siparişi (Idempotency-Key ZORUNLU) — tutar ESCROW:EX'e, hemen eşleşir
 *   POST exchange/offers                  {market, qty, price ≤ R, f, ok}  satış emri (gizli alanlar şifreli); bekleyen alımlarla eşleşir
 *   POST exchange/offers/{id}/cancel      sahibi ya da [borsa]
 *   POST exchange/orders/{id}/cancel-rest eşleşmeyen kalanı iptal et, tutarı iade (alıcı)
 *   PUT  exchange/orders/{id}/fields      {f}  bilgi istenen siparişte bilgileri güncelle
 *   POST exchange/orders/{id}/ready       "Geldim, hazırım"
 *   GET  me/exchange                      Hesabım › Borsa işlemlerim
 * Operatör [borsa] (kendi alım/satışında işlem yapamaz — P8b):
 *   GET  admin/ex/orders?f=&srv=&q=       sipariş listesi (f: teslim | bekleyen | tamam | iptal | acik) · GET admin/ex/orders/{id}[?reveal=1]
 *   GET  admin/ex/offers?hist=            satış emirleri
 *   POST admin/ex/orders/{id}/parts/{p}/deliver   parça teslim edildi → satıcıya ödeme   ·   …/parts/{p}/fail  teslim alınamadı → yeniden eşle
 *   POST admin/ex/orders/{id}/claim | match (yeniden eşle) | deliver {qty} | done | cancel | cancel-rest | call {msg} | info {msg}
 *   POST admin/ex/power {on}  ·  PUT admin/ex/switch {k}  ·  PUT admin/ex/offmsg {msg}
 * Ayarlar [borsa_ayar]:
 *   GET  admin/ex/settings · PUT admin/ex/markets {place, model:{spread,minProfit,refN,maxSplit,sellCap}, markets:[{id,on,server,unit}]}
 *   POST admin/ex/markets · DELETE admin/ex/markets/{id}   (0.9: fiyat elle girilmez)
 *   PUT|POST admin/ex/fields/{set} (set: buy|sell) · DELETE admin/ex/fields/{set}/{key} · POST admin/ex/fields/{set}/{key}/up
 *   PUT  admin/ex/notify {mail:{borsa,call,…}, sms:{…}}  borsa / EP e-posta ve WhatsApp (iç ad sms) bildirimleri
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Audit;
use YP\Auth;
use YP\Db;
use YP\Exchange\Ep;
use YP\Exchange\Exchange;
use YP\Exchange\Engine;
use YP\Hooks;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Ids;
use YP\Money\Api;
use YP\Money\IdemTx;
use YP\Money\Rules;
use YP\Perm;
use YP\RateLimit;
use YP\Settings;
use YP\Text;

return function (Router $r) {
    $S = function ($perm, $csrf = true) {
        return ['auth' => 'staff', 'perm' => $perm, 'csrf' => $csrf];
    };
    $fieldsOut = function (Db $db) {
        return ['exFieldsBuy' => array_map([Exchange::class, 'presentField'], Exchange::fields($db, 'buy')),
            'exFields' => array_map([Exchange::class, 'presentField'], Exchange::fields($db, 'sell')), 'exRules' => (string)Exchange::cfg($db)['rules']];
    };

    // açılış: borsa ayarları + açık pazarlar + bilgi alanları, EP paketleri ve Happy Hour
    Hooks::on('boot', function (array $data, Db $db, $u) use ($fieldsOut) {
        if (!$db->tableExists('ex_markets')) {
            return $data;
        }
        $data['set'] = array_merge(isset($data['set']) ? $data['set'] : [], Exchange::publicCfg($db), ['hh' => Ep::hh($db)]);
        $data['exchange'] = Exchange::presentMarkets($db, Exchange::markets($db, true));
        $data += $fieldsOut($db);
        $data['epProducts'] = Ep::publicProducts($db);
        return $data;
    }, 'exchange');
    // yoklama: üyenin borsa kayıtları değiştiyse (imza) ön yüz yeniden yükler; [borsa] için açık sipariş sayısı
    Hooks::on('poll', function (array $data, Db $db, $u) {
        if ($u && $db->tableExists('ex_orders')) {
            $data['exSig'] = Exchange::memberSig($db, $u['id']);
            if (Perm::has($u, 'borsa')) {
                $data['exStaff'] = Exchange::staffSig($db);
            }
        }
        return $data;
    }, 'exchange');
    // Yönetim › Bugün: açık borsa siparişi, stoğu azalan EP paketi
    Hooks::on('admin_queues', function (array $q, Db $db, $u) {
        if (Perm::has($u, 'borsa')) {
            $q['borsa'] = Exchange::deliverCount($db);   // eşleşmiş, teslim bekleyen alım
            $q['exwait'] = Exchange::waitCount($db);     // "Kârsız / eşleşemeyen alım" uyarısı
        }
        if (Perm::has($u, 'ep')) {
            $q['eplow'] = (int)$db->val("SELECT COUNT(*) FROM {ep_products} p WHERE p.is_on=1 AND p.deleted_at IS NULL AND (SELECT COUNT(*) FROM {ep_codes} c WHERE c.product_id=p.id AND c.status='stok')<3");
        }
        return $q;
    }, 'exchange');

    /* ---------------- üye ---------------- */

    $mine = function (Db $db, $uid) {
        $o = $db->all('SELECT * FROM {ex_orders} WHERE user_id=? ORDER BY id DESC LIMIT 100', [(int)$uid]);
        $f = $db->all('SELECT * FROM {ex_offers} WHERE user_id=? ORDER BY id DESC LIMIT 100', [(int)$uid]);
        return ['orders' => Exchange::presentOrders($db, $o, 'owner', true), 'offers' => Exchange::presentOffers($db, $f, 'owner', $uid)];
    };

    $r->get('exchange', function (Req $q, Db $db) use ($mine) {
        $u = Auth::$user;
        $mk = Exchange::markets($db, true);
        $book = [];
        $stock = [];
        foreach ($mk as $m) {
            $rows = $db->all("SELECT * FROM {ex_offers} WHERE market_id=? AND status='aktif' AND left_qty>0 ORDER BY price, created_at, id LIMIT 60", [(int)$m['id']]);
            $book = array_merge($book, $rows);
            $stock[Exchange::xid($m['id'])] = (int)$db->val("SELECT COALESCE(SUM(left_qty),0) FROM {ex_offers} WHERE market_id=? AND status='aktif' AND left_qty>0", [(int)$m['id']]);
        }
        // net: satıştaki adet − açık alım siparişlerinin henüz eşlenmemiş adedi (önce sıradaki siparişler alır). Tek GROUP BY sorgusu.
        $net = [];
        $dem = [];
        foreach ($db->all("SELECT o.market_id AS m, SUM(o.qty - (SELECT COALESCE(SUM(f.qty),0) FROM {ex_fills} f WHERE f.order_id=o.id)) AS d
            FROM {ex_orders} o WHERE o.status IN ('bekliyor','islemde','bilgi','kismen') GROUP BY o.market_id") as $row) {
            $dem[(int)$row['m']] = max(0, (int)$row['d']);
        }
        foreach ($mk as $m) {
            $x = Exchange::xid($m['id']);
            $net[$x] = max(0, $stock[$x] - (isset($dem[(int)$m['id']]) ? $dem[(int)$m['id']] : 0));
        }
        $out = ['markets' => Exchange::presentMarkets($db, $mk), 'stock' => (object)$stock, 'net' => (object)$net, 'set' => Exchange::publicCfg($db),
            'book' => Exchange::presentOffers($db, $book, 'public', $u ? $u['id'] : null), 'users' => Exchange::maskedSellers($db, $book, $u ? $u['id'] : null)];
        if ($u) {
            $out['mine'] = $mine($db, $u['id']);
        }
        return ['data' => $out];
    }, ['auth' => 'none', 'csrf' => false]);

    $r->get('exchange/quote', function (Req $q, Db $db) {
        RateLimit::enforce('exq_ip:' . $q->ip, 120, 60); // P8b
        $m = Exchange::market($db, Exchange::parseMarket($q->q('m')));
        if (!$m || !(int)$m['is_on']) {
            throw HttpError::notFound('Bu server şu an borsada değil.');
        }
        $qty = max(1, min(Exchange::MAX_QTY, (int)$q->q('qty', '1')));
        $offers = [];
        foreach ($db->all("SELECT * FROM {ex_offers} WHERE market_id=? AND status='aktif' AND left_qty>0", [(int)$m['id']]) as $x) {
            $offers[(int)$x['id']] = Exchange::engOffer($x);
        }
        $cfg = Exchange::model($db);
        $pr = Exchange::prices($db, $m, $cfg);
        $stock = Engine::stock($offers);
        $now = 0;
        $parts = 0;
        if ($pr['al'] !== null) {
            $me = Auth::$user ? (int)Auth::$user['id'] : 0;
            foreach (Engine::plan(Engine::eligible($offers, $pr['al'], $cfg['minBp'], $me), $qty, $cfg['maxSplit']) as $f) {
                $now += (int)$f['qty'];
                $parts++;
            }
        }
        return ['data' => ['m' => Exchange::xid($m['id']), 'qty' => $qty, 'price' => $pr['al'] === null ? null : Text::tl($pr['al']),
            'ref' => $pr['ref'] === null ? null : Text::tl($pr['ref']), 'total' => $pr['al'] === null ? null : Text::tl($pr['al'] * $qty), 'stock' => $stock,
            'now' => $now, 'parts' => $parts, 'wait' => max(0, $qty - $now), 'miss' => max(0, $qty - $stock), 'ok' => $now >= $qty]];
    }, ['auth' => 'none', 'csrf' => false]);

    $r->post('exchange/orders', function (Req $q, Db $db) {
        $u = Auth::$user;
        $key = IdemTx::key($q, true);
        $in = Api::body($q);
        RateLimit::enforce('exbuy:' . (int)$u['id'], 30, 60, true, 'Çok hızlı işlem yapıyorsunuz. Lütfen biraz bekleyin.');
        return IdemTx::run($db, $u['id'], $key, 'POST exchange/orders', function (Db $db) use ($u, $in) {
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            $o = Exchange::placeOrder($db, $me, $in);
            $p = Exchange::presentOrders($db, [$o], 'owner', true)[0];
            $m = 0;
            foreach ($p['fills'] as $f) {
                $m += (int)$f['qty'];
            }
            $msg = $m >= $p['qty'] ? '#' . $p['id'] . ' eşleşti, teslim ediliyor.' : ($m > 0 ? '#' . $p['id'] . ': ' . Rules::num($m) . ' adet eşleşti, kalan ' . Rules::num($p['qty'] - $m)
                . ' adet bekliyor.' : '#' . $p['id'] . ' alındı; uygun satış emri gelince otomatik eşleşecek.');
            return ['msg' => $msg, 'data' => ['order' => $p, 'matched' => $m], 'patch' => ['upsert' => ['exOrders' => [$p]], 'me' => Api::me($db)]];
        });
    }, ['auth' => 'user']);

    $r->post('exchange/offers', function (Req $q, Db $db) {
        $u = Auth::$user;
        $key = IdemTx::key($q, false);
        $in = Api::body($q);
        RateLimit::enforce('exoffer:' . (int)$u['id'], 30, 3600, true, 'Bir saatte en fazla 30 satış emri verebilirsiniz.');
        return IdemTx::run($db, $u['id'], $key, 'POST exchange/offers', function (Db $db) use ($u, $in) {
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            list($of, $rank, $got) = Exchange::placeOffer($db, $me, $in);
            $p = Exchange::presentOffers($db, [$of], 'owner', $u['id'])[0];
            return ['msg' => 'Emriniz yayında' . ($rank ? ', fiyat sıralamasında ' . $rank . '. sıradasınız' : '') . '.' . ($got > 0 ? ' ' . Rules::num($got) . ' adet hemen bir alımla eşleşti.' : ''),
                'data' => ['offer' => $p, 'rank' => $rank, 'matched' => $got],
                'patch' => ['upsert' => ['exOffers' => [$p]]]];
        });
    }, ['auth' => 'user']);

    $r->post('exchange/offers/{id}/cancel', function (Req $q, Db $db) {
        $u = Auth::$user;
        return $db->tx(function (Db $db) use ($q, $u) {
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            $of = Exchange::cancelOffer($db, $me, $q->param('id'));
            $p = Exchange::presentOffers($db, [$of], Perm::has($me, 'borsa') && (int)$of['user_id'] !== (int)$me['id'] ? 'staff' : 'owner', $me['id'])[0];
            return ['msg' => 'Emir iptal edildi.', 'data' => ['offer' => $p], 'patch' => ['upsert' => ['exOffers' => [$p]]]];
        });
    }, ['auth' => 'user']);

    $own = function (Req $q, Db $db, callable $fn) {
        $u = Auth::$user;
        return $db->tx(function (Db $db) use ($q, $u, $fn) {
            $o = Exchange::lockOrder($db, $q->param('id'));
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            $msg = $fn($db, $me, $o, Api::body($q));
            $p = Exchange::presentOrders($db, [$db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$o['id']])], 'owner', true)[0];
            return ['msg' => $msg, 'data' => ['order' => $p], 'patch' => ['upsert' => ['exOrders' => [$p]]]];
        });
    };
    $r->put('exchange/orders/{id}/fields', function (Req $q, Db $db) use ($own) {
        return $own($q, $db, function (Db $db, $me, $o, $in) {
            Exchange::fixFields($db, $me, $o, isset($in['f']) ? $in['f'] : $in);
            return 'Bilgiler güncellendi, sipariş tekrar sırada.';
        });
    }, ['auth' => 'user']);
    // eşleşmeyen kalanı iptal (alıcı): kalan adedin tutarı iade edilir; eşleşen kısım teslim edilmeye devam eder
    $r->post('exchange/orders/{id}/cancel-rest', function (Req $q, Db $db) {
        $u = Auth::$user;
        $key = IdemTx::key($q, false);
        return IdemTx::run($db, $u['id'], $key, 'POST ' . $q->path, function (Db $db) use ($q, $u) {
            $o = Exchange::lockOrderM($db, $q->param('id'));
            if ((int)$o['user_id'] !== (int)$u['id']) {
                throw HttpError::forbidden('Bu sipariş size ait değil.');
            }
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            $r = Exchange::cancelRest($db, $me, $o);
            $p = Exchange::presentOrders($db, [$db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$o['id']])], 'owner', true)[0];
            return ['msg' => 'Kalan ' . Rules::num($r['n']) . ' adet iptal edildi, ' . Rules::tl($r['back']) . ' bakiyenize iade edildi.', 'data' => ['order' => $p, 'back' => Text::tl($r['back'])],
                'patch' => ['upsert' => ['exOrders' => [$p]], 'me' => Api::me($db)]];
        });
    }, ['auth' => 'user']);
    $r->post('exchange/orders/{id}/ready', function (Req $q, Db $db) use ($own) {
        return $own($q, $db, function (Db $db, $me, $o) {
            Exchange::ready($db, $me, $o);
            return 'Operatöre hazır olduğunuz bildirildi.';
        });
    }, ['auth' => 'user']);

    $r->get('me/exchange', function (Req $q, Db $db) use ($mine) {
        return ['data' => $mine($db, Auth::$user['id'])];
    }, ['auth' => 'user', 'csrf' => false]);

    /* ---------------- operatör [borsa] ---------------- */

    /** Sipariş ayrıntısı: sipariş (geçmişiyle), eşlenen + pazardaki aktif satış emirleri, üyeler. $reveal: gizli alanlar (audit) */
    $detail = function (Db $db, $orderId, $reveal = false) {
        $o = $db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$orderId]);
        if (!$o) {
            throw HttpError::notFound('Borsa siparişi bulunamadı.');
        }
        $fills = Exchange::fillsOf($db, $o['id']);
        $fillIds = array_values(array_unique(array_map('intval', array_column($fills, 'offer_id'))));
        $book = $db->all("SELECT * FROM {ex_offers} WHERE market_id=? AND status='aktif' AND left_qty>0 ORDER BY price, created_at, id LIMIT 200", [(int)$o['market_id']]);
        $bookIds = array_map('intval', array_column($book, 'id'));
        $fo = $fillIds ? $db->all('SELECT * FROM {ex_offers} WHERE id IN (' . implode(',', array_fill(0, count($fillIds), '?')) . ')', $fillIds) : [];
        $offers = Exchange::presentOffers($db, $fo, 'staff', null, $reveal);
        $rest = array_values(array_filter($book, function ($b) use ($fillIds) {
            return !in_array((int)$b['id'], $fillIds, true);
        }));
        $offers = array_merge($offers, Exchange::presentOffers($db, $rest, 'staff'));
        $uids = array_merge([(int)$o['user_id']], array_map('intval', array_column($fills, 'seller_id')), array_map('intval', array_column($book, 'user_id')),
            $o['staff_id'] ? [(int)$o['staff_id']] : []);
        return ['order' => Exchange::presentOrders($db, [$o], 'staff', true)[0], 'offers' => $offers, 'users' => Exchange::staffUsers($db, $uids),
            'revealed' => (bool)$reveal, 'bookIds' => array_map([Exchange::class, 'ofid'], $bookIds)];
    };

    $r->get('admin/ex/orders', function (Req $q, Db $db) {
        $w = ['1=1'];
        $p = [];
        $f = $q->q('f', 'hepsi');
        $grp = ['bekliyor' => "o.status IN ('bekliyor','islemde','bilgi')", 'kismen' => "o.status='kismen'", 'tamam' => "o.status='tamam'", 'iptal' => "o.status='iptal'",
            'acik' => "o.status IN ('bekliyor','islemde','bilgi','kismen')",
            // 0.9 operatör adım 1: teslim bekleyen (eşleşmiş parçası teslim edilmemiş) / eşleşme bekleyen (kalanı var)
            'teslim' => "o.status IN ('bekliyor','islemde','bilgi','kismen') AND EXISTS (SELECT 1 FROM {ex_fills} f WHERE f.order_id=o.id AND f.paid_qty<f.qty)",
            'bekleyen' => "o.status IN ('bekliyor','islemde','bilgi','kismen') AND o.qty > (SELECT COALESCE(SUM(f.qty),0) FROM {ex_fills} f WHERE f.order_id=o.id)"];
        if (isset($grp[$f])) {
            $w[] = $grp[$f];
        }
        if ($q->q('srv') !== '' && $q->q('srv') !== 'hepsi') {
            $w[] = 'o.server_id=?';
            $p[] = Ids::server($q->q('srv'));
        }
        $s = trim($q->q('q'));
        if ($s !== '') {
            if (preg_match('/^#?B([0-9]{4,12})$/i', $s, $m) && (int)$m[1] > 1000) {
                $w[] = 'o.id=?';
                $p[] = (int)$m[1] - 1000;
            } else {
                $like = '%' . Text::likeEscape(Text::fold(yp_str($s, 60))) . '%';
                $w[] = "EXISTS (SELECT 1 FROM {users} x WHERE x.id=o.user_id AND (x.name_norm LIKE ? ESCAPE '!' OR x.tel LIKE ? ESCAPE '!'))";
                array_push($p, $like, '%' . Text::likeEscape(yp_str($s, 30)) . '%');
            }
        }
        $wh = implode(' AND ', $w);
        // açık siparişlerin hepsi + kapanmışlardan son 200
        $open = $db->all("SELECT o.* FROM {ex_orders} o WHERE $wh AND o.status IN ('bekliyor','islemde','bilgi','kismen') ORDER BY o.id LIMIT 1000", $p);
        $closed = $db->all("SELECT o.* FROM {ex_orders} o WHERE $wh AND o.status IN ('tamam','iptal') ORDER BY o.id DESC LIMIT " . Api::limit($q, 200, 500), $p);
        $rows = array_merge($open, $closed);
        $counts = [];
        foreach ($db->all('SELECT status, COUNT(*) AS n FROM {ex_orders} GROUP BY status') as $c) {
            $counts[$c['status']] = (int)$c['n'];
        }
        $counts['_teslim'] = Exchange::deliverCount($db);
        $counts['_bekleyen'] = Exchange::waitCount($db);
        return ['data' => ['orders' => Exchange::presentOrders($db, $rows, 'staff', false), 'counts' => $counts,
            'users' => Exchange::staffUsers($db, array_merge(array_column($rows, 'user_id'), array_column($rows, 'staff_id'))),
            'escrow' => Text::tl(\YP\Money\Ledger::balance($db, 'ESCROW:EX'))]];
    }, $S('borsa', false));

    $r->get('admin/ex/orders/{id}', function (Req $q, Db $db) use ($detail) {
        $id = Exchange::parseOrder($q->param('id'));
        $rev = $q->q('reveal') === '1';
        $d = $detail($db, $id, $rev);
        if ($rev) {
            Audit::log($db, Auth::$user['id'], 'ex_reveal', 'ex_order', Exchange::oid($id), ['offers' => array_values(array_map(function ($f) {
                return $f['of'];
            }, $d['order']['fills']))]);
        }
        return ['data' => $d];
    }, $S('borsa', false));

    $r->get('admin/ex/offers', function (Req $q, Db $db) {
        $hist = $q->q('hist') === '1';
        $rows = $hist ? $db->all("SELECT * FROM {ex_offers} WHERE status<>'aktif' ORDER BY id DESC LIMIT " . Api::limit($q, 200, 500))
            : $db->all("SELECT * FROM {ex_offers} WHERE status='aktif' ORDER BY market_id, price, created_at, id LIMIT 2000");
        return ['data' => ['offers' => Exchange::presentOffers($db, $rows, 'staff'), 'users' => Exchange::staffUsers($db, array_column($rows, 'user_id'))]];
    }, $S('borsa', false));

    $op = function (Req $q, Db $db, callable $fn) use ($detail) {
        $u = Auth::$user;
        $key = IdemTx::key($q, false);
        $in = Api::body($q);
        return IdemTx::run($db, $u['id'], $key, $q->method . ' ' . $q->path, function (Db $db) use ($q, $u, $in, $fn, $detail) {
            $o = Exchange::lockOrderM($db, $q->param('id')); // kilit sırası: pazar → sipariş (eşleşmeyle aynı)
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            // P8b: operatör, alıcısı ya da (eşlenen/eşlenecek) satıcısı olduğu borsa siparişinde işlem yapamaz
            $parties = array_merge([$o['user_id']], array_column(Exchange::fillsOf($db, $o['id']), 'seller_id'));
            if (!empty($in['offer']) && is_scalar($in['offer'])) {
                try {
                    $parties[] = $db->val('SELECT user_id FROM {ex_offers} WHERE id=?', [Exchange::parseOffer($in['offer'])]);
                } catch (HttpError $e) {
                }
            }
            Perm::notSelf($me, $parties, 'Kendi borsa işleminizde (alıcı ya da satıcı olarak) operatörlük yapamazsınız; başka bir yetkili ya da yönetici yapmalı.');
            $msg = $fn($db, $me, $o, $in);
            $d = $detail($db, $o['id']);
            return ['msg' => $msg, 'data' => $d, 'patch' => ['upsert' => ['exOrders' => [$d['order']], 'exOffers' => $d['offers']]]];
        });
    };
    $r->post('admin/ex/orders/{id}/claim', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) {
            Exchange::claim($db, $me, $o);
            return 'İşlemi üstlendiniz.';
        });
    }, $S('borsa'));
    // 0.9 operatör adım 3: parça (eşleşme) teslim edildi → satıcıya ödeme; teslim alınamadı → emir kapanır, kalan yeniden eşleşir
    $r->post('admin/ex/orders/{id}/parts/{p}/deliver', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) use ($q) {
            $res = Exchange::deliverPart($db, $me, $o, $q->param('p'));
            return $res['done'] ? 'Teslim edildi; sipariş tamamlandı, satıcıya ' . Rules::tl($res['paid']) . ' ödendi.'
                : 'Teslim edildi; satıcıya ' . Rules::tl($res['paid']) . ' ödendi.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/parts/{p}/fail', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) use ($q) {
            $n = Exchange::failPart($db, $me, $o, $q->param('p'));
            return Rules::num($n) . ' adet teslim alınamadı olarak işaretlendi; satıcının emri kapatıldı, kalan yeniden eşleştirildi.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/match', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) {
            $n = Exchange::rematch($db, $me, $o);
            return $n ? Rules::num($n) . ' adet uygun satış emirleriyle eşleşti.' : 'Şu an kârlı eşleşecek satış emri yok.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/cancel-rest', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) {
            $r = Exchange::cancelRest($db, $me, $o);
            Audit::log($db, $me['id'], 'ex_cancel_rest', 'ex_order', Exchange::oid($o['id']), ['qty' => $r['n'], 'refund' => $r['back']]);
            return 'Eşleşmeyen ' . Rules::num($r['n']) . ' adet iptal edildi, ' . Rules::tl($r['back']) . ' alıcıya iade edildi.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/deliver', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o, $in) {
            $res = Exchange::deliver($db, $me, $o, isset($in['qty']) ? $in['qty'] : null);
            if (!empty($res['same'])) {
                return 'Teslim edilen adet değişmedi.';
            }
            return $res['done'] ? 'Sipariş tamamlandı, satıcılara ödeme yapıldı.' . ($res['back'] ? ' ' . Rules::tl($res['back']) . ' fiyat farkı alıcıya iade edildi.' : '')
                : 'Kısmi teslim kaydedildi.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/done', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) {
            $res = Exchange::deliver($db, $me, $o, (int)$o['qty']);
            return 'Sipariş tamamlandı, satıcılara ödeme yapıldı.' . (!empty($res['back']) ? ' ' . Rules::tl($res['back']) . ' fiyat farkı alıcıya iade edildi.' : '');
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/cancel', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o) {
            $b = Exchange::cancel($db, $me, $o);
            Audit::log($db, $me['id'], 'ex_cancel', 'ex_order', Exchange::oid($o['id']), ['refund' => $b]);
            return 'Sipariş iptal edildi, ' . Rules::tl($b) . ' alıcıya iade edildi.';
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/call', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o, $in) {
            Exchange::call($db, $me, $o, isset($in['msg']) ? $in['msg'] : '');
            return \YP\Channels::forEvent($db, 'call') ? 'Alıcıya bildirim ve mesaj gönderildi.' : 'Alıcıya bildirim gönderildi.'; // 0.9: kanal politikası
        });
    }, $S('borsa'));
    $r->post('admin/ex/orders/{id}/info', function (Req $q, Db $db) use ($op) {
        return $op($q, $db, function (Db $db, $me, $o, $in) {
            Exchange::info($db, $me, $o, isset($in['msg']) ? $in['msg'] : '');
            return 'Üyeden bilgi istendi.';
        });
    }, $S('borsa'));

    $r->post('admin/ex/power', function (Req $q, Db $db) {
        $in = Api::body($q);
        $u = Auth::$user;
        return $db->tx(function (Db $db) use ($in, $u) {
            $me = $db->one('SELECT * FROM {users} WHERE id=?', [(int)$u['id']]);
            $on = !empty(Exchange::cfg($db)['exOn']);
            $want = array_key_exists('on', $in) ? yp_bool($in['on']) : !$on;
            if ($want === $on) {
                return ['msg' => $on ? 'Borsa zaten açık.' : 'Borsa zaten kapalı.', 'data' => ['set' => Exchange::publicCfg($db)], 'patch' => ['set' => Exchange::publicCfg($db)]];
            }
            if (!$want) {
                $res = Exchange::shutdown($db, $me);
                return ['msg' => 'Borsa kapatıldı. ' . $res['orders'] . ' sipariş ve ' . $res['offers'] . ' satış emri iptal edildi, üyelere bilgi verildi.',
                    'data' => ['shutdown' => $res + ['refundedTl' => Text::tl($res['refunded'])], 'set' => Exchange::publicCfg($db)], 'patch' => ['set' => Exchange::publicCfg($db)]];
            }
            $n = Exchange::powerOn($db, $me);
            return ['msg' => 'Borsa açıldı.', 'data' => ['notified' => $n, 'set' => Exchange::publicCfg($db)], 'patch' => ['set' => Exchange::publicCfg($db)]];
        });
    }, $S('borsa'));

    $r->put('admin/ex/switch', function (Req $q, Db $db) {
        $in = Api::body($q);
        $k = isset($in['k']) ? $in['k'] : '';
        if (!in_array($k, ['exBuyOn', 'exSellOn'], true)) {
            throw HttpError::validation(['k' => 'Geçersiz anahtar.']);
        }
        $c = Exchange::cfg($db);
        $v = array_key_exists('on', $in) ? yp_bool($in['on']) : empty($c[$k]);
        Exchange::setCfg($db, [$k => $v], Auth::$user['id']);
        Audit::log($db, Auth::$user['id'], 'ex_switch', 'settings', 'ex', [$k => $v]);
        return ['msg' => ($k === 'exBuyOn' ? 'Siteden yang alımı ' : 'Siteye satış emri ') . ($v ? 'açıldı.' : 'kapatıldı.'), 'patch' => ['set' => Exchange::publicCfg($db)]];
    }, $S('borsa'));

    $r->put('admin/ex/offmsg', function (Req $q, Db $db) {
        $in = Api::body($q);
        $m = isset($in['msg']) && is_scalar($in['msg']) ? trim((string)$in['msg']) : '';
        if (mb_strlen($m, 'UTF-8') > 300) {
            throw HttpError::validation(['exoff_msg' => 'Mesaj en fazla 300 karakter olabilir.']);
        }
        Exchange::setCfg($db, ['exOffMsg' => $m], Auth::$user['id']);
        return ['msg' => 'Mesaj kaydedildi.', 'patch' => ['set' => Exchange::publicCfg($db)]];
    }, $S('borsa'));

    /* ---------------- ayarlar [borsa_ayar] ---------------- */

    $settingsOut = function (Db $db) use ($fieldsOut) {
        $mail = Settings::get('mail', $db);
        $sms = Settings::get('wa', $db); // 0.9: WhatsApp ayarı 'wa' anahtarında (bu ekrandaki "sms" sütunu = WhatsApp)
        $ev = function ($c, $k, $def) {
            return isset($c['ev'][$k]) ? (bool)$c['ev'][$k] : $def;
        };
        $stock = [];
        foreach ($db->all("SELECT market_id, COALESCE(SUM(left_qty),0) AS n, MIN(price) AS p FROM {ex_offers} WHERE status='aktif' AND left_qty>0 GROUP BY market_id") as $x) {
            $stock[Exchange::xid($x['market_id'])] = ['n' => (int)$x['n'], 'min' => Text::tl($x['p'])];
        }
        // canlı durum: pazar başına açık satış emri, eşleşme bekleyen alım ve nedenleri (kârsız / stok yok / bölme sınırı), teslim bekleyen
        $cfg = Exchange::model($db);
        $mstat = [];
        foreach (Exchange::markets($db) as $m) {
            $st = ['offers' => (int)$db->val("SELECT COUNT(*) FROM {ex_offers} WHERE market_id=? AND status='aktif' AND left_qty>0", [(int)$m['id']]),
                'wait' => 0, 'waitQty' => 0, 'kar' => 0, 'stok' => 0, 'bolme' => 0, 'teslim' => 0];
            foreach ($db->all('SELECT o.*, (SELECT COALESCE(SUM(f.qty),0) FROM {ex_fills} f WHERE f.order_id=o.id) AS mq, (SELECT COUNT(DISTINCT f.offer_id) FROM {ex_fills} f WHERE f.order_id=o.id) AS np,'
                . ' (SELECT COUNT(*) FROM {ex_fills} f WHERE f.order_id=o.id AND f.paid_qty<f.qty) AS nd FROM {ex_orders} o WHERE o.market_id=? AND o.status IN ' . Exchange::OPEN_SQL, [(int)$m['id']]) as $o) {
                if ((int)$o['nd'] > 0) {
                    $st['teslim']++;
                }
                if ((int)$o['mq'] < (int)$o['qty']) {
                    $st['wait']++;
                    $st['waitQty'] += (int)$o['qty'] - (int)$o['mq'];
                    $k = Exchange::waitReason($db, $o, (int)$o['mq'], (int)$o['np'], $cfg)['k'];
                    if (isset($st[$k])) {
                        $st[$k]++;
                    }
                }
            }
            $mstat[Exchange::xid($m['id'])] = $st;
        }
        return array_merge(['markets' => Exchange::presentMarkets($db, Exchange::markets($db)), 'place' => (string)Exchange::cfg($db)['exPlace'],
            'model' => ['spread' => $cfg['spreadBp'] / 100, 'minProfit' => $cfg['minBp'] / 100, 'refN' => $cfg['refN'], 'maxSplit' => $cfg['maxSplit'], 'sellCap' => $cfg['capBp'] / 100,
                'maxCap' => max(0, Engine::maxCapBp($cfg['spreadBp'], $cfg['minBp'])) / 100],
            'mstat' => (object)$mstat, 'stock' => (object)$stock,
            'notify' => ['mail' => ['borsa' => $ev($mail, 'borsa', false), 'call' => $ev($mail, 'call', false), 'ep_code' => $ev($mail, 'ep_code', false), 'borsa_off' => $ev($mail, 'borsa_off', false)],
                'sms' => ['borsa' => $ev($sms, 'borsa', false), 'call' => $ev($sms, 'call', false), 'ep_code' => $ev($sms, 'ep_code', false), 'borsa_off' => $ev($sms, 'borsa_off', false)],
                'mailOn' => !empty($mail['on']), 'smsOn' => \YP\Sms\Sms::canSend($sms, 'call')]], $fieldsOut($db));
    };
    $r->get('admin/ex/settings', function (Req $q, Db $db) use ($settingsOut) {
        return ['data' => $settingsOut($db)];
    }, $S(['borsa_ayar', 'borsa'], false));

    $setsResp = function (Db $db, $msg) use ($settingsOut) {
        $d = $settingsOut($db);
        return ['msg' => $msg, 'data' => $d, 'patch' => ['replace' => ['exFields' => $d['exFields'], 'exFieldsBuy' => $d['exFieldsBuy'], 'exRules' => $d['exRules']],
            'set' => Exchange::publicCfg($db)]];
    };

    /*
     * Borsa ayarları (0.9): {place, model:{spread, minProfit, refN, maxSplit}, markets:[{id, on, server, unit}]}. Fiyat elle girilmez
     * (eski buy / max / margin alanları yok sayılır). Kayıttan sonra tüm açık pazarlarda eşleşme yeniden denenir (ör. asgari kâr düştüyse).
     */
    $r->put('admin/ex/markets', function (Req $q, Db $db) use ($setsResp) {
        $in = Api::body($q);
        return $db->tx(function (Db $db) use ($in, $setsResp) {
            $err = [];
            $place = isset($in['place']) && is_scalar($in['place']) ? trim((string)$in['place']) : null;
            if ($place !== null && ($place === '' || mb_strlen($place, 'UTF-8') > 160)) {
                $err['ex_pl'] = 'Teslimat yerini yazın (en fazla 160 karakter).';
            }
            $patch = [];
            if (isset($in['model']) && is_array($in['model'])) {
                $md = $in['model'];
                $num = function ($k, $min, $max, $msg, $int = false) use ($md, &$err, &$patch) {
                    if (!array_key_exists($k, $md)) {
                        return null;
                    }
                    $v = is_scalar($md[$k]) ? str_replace(',', '.', trim((string)$md[$k])) : '';
                    if (!is_numeric($v) || (float)$v < $min || (float)$v > $max || ($int && (int)$v != (float)$v)) {
                        $err['exm_' . $k] = $msg;
                        return null;
                    }
                    return $int ? (int)$v : round((float)$v, 2);
                };
                $sp = $num('spread', 0.5, 50, 'Makas %0,5 ile %50 arasında olmalı.');
                $mp = $num('minProfit', 0, 30, 'Asgari kâr %0 ile %30 arasında olmalı.');
                $rn = $num('refN', 1, 20, 'Referans için 1 ile 20 arasında emir sayısı girin.', true);
                $ms = $num('maxSplit', 1, 5, 'Bölme hakkı 1 ile 5 arasında olmalı.', true);
                $cp = $num('sellCap', 0, 50, 'SAT tavanı %0 ile %50 arasında olmalı.');
                $cur = Exchange::cfg($db);
                $spE = $sp !== null ? $sp : (float)$cur['exSpread'];
                $mpE = $mp !== null ? $mp : (float)$cur['exMinProfit'];
                $cpE = $cp !== null ? $cp : (float)(isset($cur['exSellCap']) ? $cur['exSellCap'] : 0);
                $pc = function ($v) {
                    return str_replace('.', ',', rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'));
                };
                // tavandaki satış emri bile asgari kârı bırakmalı: (1 + tavan) < (1 + makas) × (1 − asgari kâr)
                if (!isset($err['exm_spread']) && !isset($err['exm_minProfit']) && !isset($err['exm_sellCap'])) {
                    $mx = Engine::maxCapBp(Rules::bp($spE), Rules::bp($mpE));
                    if ($mx < 0) {
                        $lim = floor($spE / (1 + $spE / 100) * 100) / 100;
                        $err['exm_minProfit'] = 'Asgari kâr makastan küçük olmalı: makas %' . $pc($spE) . ' iken en fazla %'
                            . $pc($lim) . ' olabilir (yoksa tavandaki satış emirleri hiç eşleşmez).';
                    } elseif (Rules::bp($cpE) > $mx) {
                        $err['exm_sellCap'] = 'SAT tavanı çok yüksek: makas %' . $pc($spE) . ' ve asgari kâr %' . $pc($mpE) . ' iken tavan en fazla %'
                            . $pc($mx / 100) . ' olabilir (yoksa tavandan satan emirle eşleşince %' . $pc($mpE) . ' kâr kalmaz).';
                    }
                }
                foreach (['exSpread' => $sp, 'exMinProfit' => $mp, 'exRefN' => $rn, 'exMaxSplit' => $ms, 'exSellCap' => $cp] as $k => $v) {
                    if ($v !== null) {
                        $patch[$k] = $v;
                    }
                }
            }
            $L = isset($in['markets']) && is_array($in['markets']) ? $in['markets'] : [];
            $seen = [];
            $up = [];
            foreach ($L as $x) {
                if (!is_array($x)) {
                    continue;
                }
                $id = Exchange::parseMarket(isset($x['id']) ? $x['id'] : '');
                $m = Exchange::market($db, $id);
                if (!$m) {
                    throw HttpError::notFound('Borsa satırı bulunamadı.');
                }
                $set = [];
                if (isset($x['server']) && $x['server'] !== '') {
                    $sid = Ids::server($x['server']);
                    if (!$db->val('SELECT id FROM {servers} WHERE id=?', [$sid])) {
                        $err['xr_s_' . Exchange::xid($id)] = 'Server bulunamadı.';
                        continue;
                    }
                    $set['server_id'] = $sid;
                }
                $sid = isset($set['server_id']) ? $set['server_id'] : (int)$m['server_id'];
                if (isset($seen[$sid])) {
                    $err['xr_s_' . Exchange::xid($id)] = 'Bu server birden fazla satırda var.';
                }
                $seen[$sid] = true;
                if (isset($x['unit'])) {
                    $u = trim((string)$x['unit']);
                    $set['unit'] = yp_str($u !== '' ? $u : $m['unit'], 40);
                }
                if (array_key_exists('on', $x)) {
                    $set['is_on'] = yp_bool($x['on']) ? 1 : 0; // fiyatı henüz oluşmamış server da açılabilir: ilk satış emirleri fiyatı belirler
                }
                $up[$id] = $set;
            }
            if ($err) {
                throw HttpError::validation($err);
            }
            foreach ($up as $id => $set) {
                if (isset($set['server_id'])) {
                    $dup = $db->val('SELECT id FROM {ex_markets} WHERE server_id=? AND id<>?', [$set['server_id'], $id]);
                    if ($dup && !isset($up[(int)$dup]['server_id'])) {
                        throw HttpError::validation(['xr_s_' . Exchange::xid($id) => 'Bu server zaten borsada.']);
                    }
                }
            }
            // benzersiz server_id çakışmasın: önce geçici değerler
            foreach ($up as $id => $set) {
                if (isset($set['server_id'])) {
                    $db->update('ex_markets', ['server_id' => -$id], 'id=?', [$id]);
                }
            }
            foreach ($up as $id => $set) {
                $set['updated_at'] = yp_now_ms();
                $db->update('ex_markets', $set, 'id=?', [$id]);
            }
            if ($place !== null) {
                $patch['exPlace'] = yp_str($place, 160);
            }
            if ($patch) {
                Exchange::setCfg($db, $patch, Auth::$user['id']);
                Settings::clearCache();
            }
            Audit::log($db, Auth::$user['id'], 'ex_rates', 'ex_market', '', ['n' => count($up), 'place' => $place, 'model' => array_diff_key($patch, ['exPlace' => 1])]);
            $n = Exchange::autoMatchAll($db, Auth::$user['id']);
            return $setsResp($db, 'Borsa ayarları kaydedildi.' . ($n ? ' Bekleyen alımlardan ' . Rules::num($n) . ' adet eşleşti.' : ''));
        });
    }, $S('borsa_ayar'));


    $r->post('admin/ex/markets', function (Req $q, Db $db) use ($setsResp) {
        $in = Api::body($q);
        return $db->tx(function (Db $db) use ($in, $setsResp) {
            $sv = null;
            if (isset($in['server']) && $in['server'] !== '') {
                try {
                    $sv = $db->one('SELECT * FROM {servers} WHERE id=?', [Ids::server($in['server'])]);
                } catch (HttpError $e) {
                    $sv = null;
                }
                if (!$sv) {
                    throw HttpError::validation(['xa_srv' => 'Önce server seçin.']);
                }
                if ($db->val('SELECT id FROM {ex_markets} WHERE server_id=?', [(int)$sv['id']])) {
                    throw HttpError::validation(['xa_srv' => $sv['name'] . ' zaten borsada.']);
                }
            } else {
                $sv = $db->one('SELECT * FROM {servers} s WHERE NOT EXISTS (SELECT 1 FROM {ex_markets} m WHERE m.server_id=s.id) ORDER BY s.sec DESC, s.sort, s.id LIMIT 1');
                if (!$sv) {
                    throw HttpError::conflict('Tüm serverlar zaten borsada.');
                }
            }
            $now = yp_now_ms();
            $id = $db->insert('ex_markets', ['server_id' => (int)$sv['id'], 'unit' => $sv['sec'] === 'tr' ? '1 Won' : '100M', 'max' => 0, 'buy' => null, 'margin_bp' => null,
                'is_on' => 0, 'sort' => (int)$db->val('SELECT COALESCE(MAX(sort),0)+1 FROM {ex_markets}'), 'created_at' => $now, 'updated_at' => $now]);
            Audit::log($db, Auth::$user['id'], 'ex_market_add', 'ex_market', Exchange::xid($id), ['server' => Ids::sv($sv['id'])]);
            return $setsResp($db, $sv['name'] . ' borsaya eklendi. Açık işaretleyip kaydedin; fiyat ilk satış emirlerinden oluşur.');
        });
    }, $S('borsa_ayar'));

    $r->delete('admin/ex/markets/{id}', function (Req $q, Db $db) use ($setsResp) {
        return $db->tx(function (Db $db) use ($q, $setsResp) {
            $id = Exchange::parseMarket($q->param('id'));
            $m = $db->one('SELECT * FROM {ex_markets} WHERE id=?' . $db->forUpdate(), [$id]);
            if (!$m) {
                throw HttpError::notFound('Borsa satırı bulunamadı.');
            }
            $no = (int)$db->val("SELECT COUNT(*) FROM {ex_orders} WHERE market_id=? AND status IN ('bekliyor','islemde','bilgi','kismen')", [$id]);
            $nf = (int)$db->val("SELECT COUNT(*) FROM {ex_offers} WHERE market_id=? AND status='aktif'", [$id]);
            if ($no || $nf) {
                throw HttpError::conflict('Bu serverda ' . $no . ' açık sipariş ve ' . $nf . ' aktif satış emri var. Önce bunları tamamlayın ya da iptal edin; satırı kapatabilirsiniz.');
            }
            $db->exec('DELETE FROM {ex_markets} WHERE id=?', [$id]);
            Audit::log($db, Auth::$user['id'], 'ex_market_del', 'ex_market', Exchange::xid($id), ['server' => Ids::sv($m['server_id'])]);
            return $setsResp($db, 'Satır silindi.');
        });
    }, $S('borsa_ayar'));

    $setOf = function ($s) {
        $s = (string)$s;
        $map = ['buy' => 'buy', 'sell' => 'sell', 'exFieldsBuy' => 'buy', 'exFields' => 'sell'];
        if (!isset($map[$s])) {
            throw HttpError::notFound('Alan grubu bulunamadı.');
        }
        return $map[$s];
    };

    // exfields: {fields:[{id,label,type,opts,note,req,secret}], rules?}
    $r->put('admin/ex/fields/{set}', function (Req $q, Db $db) use ($setOf, $setsResp) {
        $set = $setOf($q->param('set'));
        $in = Api::body($q);
        return $db->tx(function (Db $db) use ($set, $in, $setsResp) {
            $L = isset($in['fields']) && is_array($in['fields']) ? array_values($in['fields']) : [];
            $err = [];
            foreach ($L as $i => $x) {
                if (!is_array($x) || !isset($x['id'])) {
                    continue;
                }
                $f = $db->one('SELECT * FROM {ex_fields} WHERE fset=? AND fkey=?', [$set, (string)$x['id']]);
                if (!$f) {
                    continue;
                }
                $row = ['pos' => $i, 'updated_at' => yp_now_ms()];
                if (isset($x['label'])) {
                    $l = trim((string)$x['label']);
                    if ($l === '' || mb_strlen($l, 'UTF-8') > 120) {
                        $err['f_' . $f['fkey']] = 'Alan adı 1–120 karakter olmalı.';
                    }
                    $row['label'] = yp_str($l, 120);
                }
                if (isset($x['type'])) {
                    $row['type'] = in_array($x['type'], Exchange::TYPES, true) ? $x['type'] : 'text';
                }
                foreach (['opts' => 500, 'note' => 255] as $k => $n) {
                    if (isset($x[$k])) {
                        $row[$k] = yp_str(trim((string)$x[$k]), $n);
                    }
                }
                foreach (['req', 'secret'] as $k) {
                    if (array_key_exists($k, $x)) {
                        $row[$k] = yp_bool($x[$k]) ? 1 : 0;
                    }
                }
                if ((isset($row['type']) ? $row['type'] : $f['type']) === 'select' && trim(isset($row['opts']) ? $row['opts'] : $f['opts']) === '') {
                    $err['f_' . $f['fkey']] = 'Seçenek türündeki alana virgülle ayrılmış seçenekler yazın.';
                }
                $db->update('ex_fields', $row, 'id=?', [(int)$f['id']]);
            }
            if ($err) {
                throw HttpError::validation($err);
            }
            $patch = [];
            if ($set === 'sell' && isset($in['rules']) && is_scalar($in['rules'])) {
                $lines = array_filter(array_map(function ($l) {
                    return yp_str($l, 400);
                }, preg_split('/\R/u', (string)$in['rules'])), 'strlen');
                $patch['rules'] = mb_substr(implode("\n", array_slice($lines, 0, 30)), 0, 4000, 'UTF-8');
            }
            if ($patch) {
                Exchange::setCfg($db, $patch, Auth::$user['id']);
            }
            Audit::log($db, Auth::$user['id'], 'ex_fields', 'ex_fields', $set, ['n' => count($L)]);
            return $setsResp($db, 'Bilgi alanları kaydedildi.');
        });
    }, $S('borsa_ayar'));

    $r->post('admin/ex/fields/{set}', function (Req $q, Db $db) use ($setOf, $setsResp) {
        $set = $setOf($q->param('set'));
        $in = Api::body($q);
        return $db->tx(function (Db $db) use ($set, $in, $setsResp) {
            if ((int)$db->val('SELECT COUNT(*) FROM {ex_fields} WHERE fset=?', [$set]) >= 20) {
                throw HttpError::conflict('En fazla 20 alan eklenebilir.');
            }
            $p = $set === 'buy' ? 'b' : 'f';
            $n = 1;
            while ($db->val('SELECT id FROM {ex_fields} WHERE fset=? AND fkey=?', [$set, $p . $n])) {
                $n++;
            }
            $label = isset($in['label']) && trim((string)$in['label']) !== '' ? yp_str(trim((string)$in['label']), 120) : 'Yeni alan';
            $db->insert('ex_fields', ['fset' => $set, 'fkey' => $p . $n, 'label' => $label, 'type' => 'text', 'opts' => '', 'note' => '', 'req' => 0, 'secret' => 0,
                'pos' => (int)$db->val('SELECT COALESCE(MAX(pos),0)+1 FROM {ex_fields} WHERE fset=?', [$set]), 'updated_at' => yp_now_ms()]);
            Audit::log($db, Auth::$user['id'], 'ex_field_add', 'ex_fields', $set, ['key' => $p . $n]);
            return $setsResp($db, 'Alan eklendi.');
        });
    }, $S('borsa_ayar'));

    $r->delete('admin/ex/fields/{set}/{key}', function (Req $q, Db $db) use ($setOf, $setsResp) {
        $set = $setOf($q->param('set'));
        return $db->tx(function (Db $db) use ($set, $q, $setsResp) {
            $n = $db->exec('DELETE FROM {ex_fields} WHERE fset=? AND fkey=?', [$set, $q->param('key')]);
            if (!$n) {
                throw HttpError::notFound('Alan bulunamadı.');
            }
            Audit::log($db, Auth::$user['id'], 'ex_field_del', 'ex_fields', $set, ['key' => $q->param('key')]);
            return $setsResp($db, 'Alan silindi.');
        });
    }, $S('borsa_ayar'));

    $r->post('admin/ex/fields/{set}/{key}/up', function (Req $q, Db $db) use ($setOf, $setsResp) {
        $set = $setOf($q->param('set'));
        return $db->tx(function (Db $db) use ($set, $q, $setsResp) {
            $L = Exchange::fields($db, $set);
            $i = array_search($q->param('key'), array_column($L, 'fkey'), true);
            if ($i === false) {
                throw HttpError::notFound('Alan bulunamadı.');
            }
            if ($i > 0) {
                $tmp = $L[$i - 1];
                $L[$i - 1] = $L[$i];
                $L[$i] = $tmp;
                foreach ($L as $pos => $f) {
                    $db->update('ex_fields', ['pos' => $pos], 'id=?', [(int)$f['id']]);
                }
            }
            return $setsResp($db, 'Sıra güncellendi.');
        });
    }, $S('borsa_ayar'));

    // borsa / EP bildirimleri: {mail:{borsa:true,…}, sms:{call:true,…}} — yalnız bu olay anahtarları değişir
    $r->put('admin/ex/notify', function (Req $q, Db $db) use ($settingsOut) {
        $in = Api::body($q);
        $keys = ['borsa', 'call', 'ep_code', 'borsa_off'];
        foreach (['mail', 'sms'] as $ch) {
            if (!isset($in[$ch]) || !is_array($in[$ch])) {
                continue;
            }
            $c = Settings::get($ch === 'sms' ? 'wa' : $ch, $db); // 0.9: ekrandaki "sms" sütunu WhatsApp'tır
            $ev = isset($c['ev']) && is_array($c['ev']) ? $c['ev'] : [];
            foreach ($keys as $k) {
                if (array_key_exists($k, $in[$ch])) {
                    $ev[$k] = yp_bool($in[$ch][$k]);
                }
            }
            $c['ev'] = $ev;
            Settings::set($ch === 'sms' ? 'wa' : $ch, $c, Auth::$user['id'], $db);
        }
        Audit::log($db, Auth::$user['id'], 'ex_notify', 'settings', 'ev', array_intersect_key($in, ['mail' => 1, 'sms' => 1]));
        return ['msg' => 'Bildirim ayarları kaydedildi.', 'data' => $settingsOut($db)];
    }, $S('borsa_ayar'));
};
