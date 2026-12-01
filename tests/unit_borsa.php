<?php
/**
 * 0.9 Yang Borsası modeli: motor (R, AL, kâr şartı, eşleşme planı) ve veritabanı üzerinde akış (alım, satış emri, otomatik eşleşme,
 * kalan bekler → yeni emirle eşleşir, kârsız → uyarı, SAT tavanı, kalanı iptal, parça teslim → satıcıya ödeme, teslim alınamadı).
 * tests/run.php içinden çağrılır (SQLite; YP_TEST_DB=mysql ile MariaDB).
 */
use YP\Db;
use YP\Exchange\Engine;
use YP\Exchange\Exchange;
use YP\Http\HttpError;
use YP\Money\Ledger;
use YP\Settings;

section('borsa-motor', function () {
    $of = function (array $L) {
        $o = [];
        foreach ($L as $i => $x) {
            $o[$i + 1] = ['id' => $i + 1, 'u' => isset($x[2]) ? $x[2] : 's' . ($i + 1), 'qty' => $x[1], 'left' => $x[1], 'price' => $x[0], 'status' => 'aktif', 't' => $i + 1];
        }
        return $o;
    };
    // sahibin örneği: en ucuz 5 emir 15,27 / 16,01 / 16,92 / 17,05 / 17,14 (+ pahalı bir 6. emir hesaba girmez)
    $O = $of([[1527, 300], [1601, 300], [1692, 300], [1705, 800], [1714, 100], [1800, 50]]);
    $R = Engine::ref($O, 5);
    ok('R = en ucuz 5 emrin ortalaması: 82,39 / 5 = 16,478 → 16,48', $R === 1648, $R);
    ok('AL = R × 1,10 = 18,128 → 18,13', Engine::alPrice($R, 1000) === 1813);
    ok('emir yoksa R yok; 5\'ten az emir: olanların ortalaması', Engine::ref([], 5) === null && Engine::ref($of([[1000, 1], [1101, 1]]), 5) === 1051);
    // 0.9.1: SAT tavanı R × 1,05; tavan ayarı denetimi; aşırı ucuz emir R'ye katılmaz; fiyat yükselebilir
    ok('SAT tavanı = R × 1,05 = 17,304 → 17,30 (aşağı)', Engine::capPrice($R, 500) === 1730 && Engine::capPrice(null, 500) === null && Engine::capPrice($R, 0) === $R);
    ok('tavandaki emir (17,30) bile %3 kârlı: alıcı 18,13', Engine::profitOk(1813, 1730, 300));
    ok('en yüksek tavan: makas %10 + kâr %3 → %6,69; makas %10 + kâr %9,5 → yok', Engine::maxCapBp(1000, 300) === 669 && Engine::maxCapBp(1000, 950) < 0 && Engine::maxCapBp(1000, 0) === 999);
    ok('outlier: 5,00 + 4 normal emir → 5,00 sayılmaz, R = (16,01+16,92+17,05+17,14)/4 = 16,78', Engine::refPrices([500, 1601, 1692, 1705, 1714], 5) === 1678);
    ok('outlier: ortancanın tam yarısı sayılır (8,46 ≥ 16,92/2)', Engine::refPrices([846, 1601, 1692, 1705, 1714], 5) === intdiv(2 * (846 + 1601 + 1692 + 1705 + 1714) + 5, 10));
    ok('outlier: 2 emirde ayıklama yok', Engine::refPrices([500, 1600], 5) === 1050);
    ok('Engine::ref outlier\'ı da ayıklar', Engine::ref($of([[500, 10], [1601, 1], [1692, 1], [1705, 1], [1714, 1]]), 5) === 1678);
    // fiyat yukarı: ucuz emirler satıldıkça yeni (tavana yakın) emirler R'yi yükseltir
    $P = [1600, 1600, 1600, 1600, 1600];
    for ($i = 0; $i < 5; $i++) {
        array_shift($P);
        $P[] = Engine::capPrice(Engine::refPrices($P + [], 5) ?: 1600, 500);
        sort($P);
    }
    ok('5 ucuz emir satılıp yerine tavandan emir gelince R 16,00 → 16,80 üstü', Engine::refPrices($P, 5) >= 1680, $P);
    ok('%3 kâr şartı: 17,58 kârlı, 17,59 değil (alıcı 18,13)', Engine::profitOk(1813, 1758, 300) && !Engine::profitOk(1813, 1759, 300) && Engine::maxSellFor(1813, 300) === 1758);
    $E = Engine::eligible($O, 1813, 300, 'b1');
    ok('uygun emirler: 18,00 kârsız → dışarıda (5 emir)', count($E) === 5);
    // 1. tamamını karşılayan en ucuz tek emir
    $p = Engine::plan($E, 250, 3);
    ok('250 adet: tamamını karşılayan en ucuz tek emir (15,27)', count($p) === 1 && $p[0]['of'] === 1 && $p[0]['qty'] === 250);
    $p = Engine::plan($E, 700, 3);
    ok('700 adet: tek emir 17,05 (800) tamamını karşılar', count($p) === 1 && $p[0]['of'] === 4 && $p[0]['qty'] === 700);
    // 2. 1000 adet: tek emir yetmez → en fazla 3 emirle tamamlayan en ucuz birleşim (15,27×300 + 16,01×300 + 17,05×400)
    $p = Engine::plan($E, 1000, 3);
    ok('1000 adet: 3 parça 300 + 300 + 400 (en ucuz tamamlayan birleşim)', count($p) === 3 && $p[0]['of'] === 1 && $p[1]['of'] === 2 && $p[2]['of'] === 4 && $p[2]['qty'] === 400, $p);
    $p = Engine::plan($E, 1000, 2);
    ok('bölme hakkı 2: 15,27×300 + 17,05×700', count($p) === 2 && $p[0]['of'] === 1 && $p[1]['of'] === 4 && $p[1]['qty'] === 700, $p);
    // 3. tamamlanamıyor: en ucuz K emirden doldurulur, kalan bekler
    $p = Engine::plan(Engine::eligible($of([[1000, 100], [1100, 100], [1200, 100], [1300, 100]]), 2000, 300, 'b'), 1000, 3);
    ok('tamamlanamıyor: en ucuz 3 emir (300 adet), kalan bekler', count($p) === 3 && array_sum(array_column($p, 'qty')) === 300 && $p[2]['of'] === 3);
    ok('bölme hakkı bitti: yalnız tamamını karşılayan tek emir', Engine::plan($E, 250, 0)[0]['qty'] === 250 && Engine::plan($E, 1000, 0) === []);
    ok('alıcının kendi emri eşleşmez', count(Engine::eligible($of([[1000, 100, 'b1'], [1100, 100]]), 2000, 300, 'b1')) === 1);
    // uygula + teslim + kalanı iptal
    $o = ['id' => 1, 'u' => 'b1', 'qty' => 1000, 'price' => 1813, 'total' => 1813000, 'paid' => ['w' => 1713000, 'nw' => 100000], 'delivered' => 0, 'cost' => 0, 'reserve' => 0, 'fills' => []];
    $offers = $O;
    list($got) = Engine::match($o, $offers, ['minBp' => 300, 'maxSplit' => 3]);
    ok('match: 1000 eşleşti, 3 parça, emir kalanları düştü', $got === 1000 && Engine::parts($o) === 3 && $offers[1]['status'] === 'satildi' && $offers[4]['left'] === 400);
    $k = array_search(4, array_column($o['fills'], 'of'), true);
    $r = Engine::deliverPart($o, $offers, $k);
    ok('parça teslim: satıcıya 400 × 17,05, kâr 400 × (18,13 − 17,05)', $r['cost'] === 682000 && $r['val'] - $r['cost'] === 43200 && $o['delivered'] === 400);
    $o2 = ['id' => 2, 'u' => 'b2', 'qty' => 50, 'price' => 1000, 'total' => 50000, 'paid' => ['w' => 30000, 'nw' => 20000], 'delivered' => 0, 'cost' => 0, 'reserve' => 0,
        'fills' => [['of' => 9, 'u' => 's', 'qty' => 20, 'price' => 900, 'sell' => 1000, 'paidQty' => 0]]];
    $c = Engine::cancelRest($o2);
    ok('kalanı iptal: 30 × 10 = 300 TL, önce kredi (200) sonra nakit (100); sipariş 20 adet', $c['n'] === 30 && $c['back'] === 30000 && $c['split'] === [10000, 20000] && $o2['qty'] === 20 && $o2['total'] === 20000);
    $offers2 = [9 => ['id' => 9, 'u' => 's', 'qty' => 20, 'left' => 0, 'price' => 900, 'status' => 'satildi', 't' => 1]];
    ok('teslim alınamadı: 20 adet siparişten çıkar, emir iptal (adet satıcıya dönmez)', Engine::failPart($o2, $offers2, 0) === 20 && !$o2['fills'] && $offers2[9]['status'] === 'iptal' && $offers2[9]['left'] === 0);
});

section('borsa-akis', function () {
    $db = freshDb();
    $now = yp_now_ms();
    $sv = (int)$db->val('SELECT id FROM {servers} ORDER BY id LIMIT 1');
    $mid = $db->insert('ex_markets', ['server_id' => $sv, 'unit' => '1 Won', 'is_on' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $mk = 'x' . $mid;
    $S1 = mkUser($db, 'Satici1');
    $S2 = mkUser($db, 'Satici2');
    $S3 = mkUser($db, 'Satici3');
    $B = mkUser($db, 'Alici1');
    $B2 = mkUser($db, 'Alici2');
    $db->exec('UPDATE {wallets} SET cash=5000000 WHERE user_id IN (?,?)', [(int)$B['id'], (int)$B2['id']]);
    $fund = function ($uid) use ($db) {
        $db->tx(function (Db $db) use ($uid) {
            Ledger::post($db, 'yukleme', ['ref_type' => 'test', 'ref_id' => 't' . $uid, 'user' => $uid, 'amount' => 5000000], [[Ledger::cash($uid), 5000000, 'test'], ['GW:test', -5000000]]);
        });
    };
    $db->exec('UPDATE {wallets} SET cash=0 WHERE user_id IN (?,?)', [(int)$B['id'], (int)$B2['id']]);
    $fund((int)$B['id']);
    $fund((int)$B2['id']);
    $f = ['f1' => 'hesap', 'f2' => 'sifre', 'f3' => 'kar', 'f6' => 'Hemen'];
    $offer = function ($u, $q, $p) use ($db, $mk, $f) {
        return $db->tx(function (Db $db) use ($u, $q, $p, $mk, $f) {
            return Exchange::placeOffer($db, $u, ['market' => $mk, 'qty' => $q, 'price' => $p, 'ok' => true, 'f' => $f]);
        });
    };
    $order = function ($u, $q) use ($db, $mk) {
        return $db->tx(function (Db $db) use ($u, $q, $mk) {
            return Exchange::placeOrder($db, $u, ['market' => $mk, 'qty' => $q, 'f' => ['b1' => 'KarakterB']]);
        });
    };
    $m = function () use ($db, $mid) {
        return Exchange::prices($db, Exchange::market($db, $mid));
    };
    $e = throws(function () use ($order, $B) {
        $order($B, 10);
    });
    ok('fiyat oluşmadan alım → 409 ex_price', $e instanceof HttpError && $e->errCode === 'ex_price');
    $offer($S1, 300, 15.27);
    ok('ilk emir: tavan yokken serbest; R = 15,27', $m()['ref'] === 1527);
    $e = throws(function () use ($offer, $S2) {
        $offer($S2, 10, 16.04);
    });
    ok('SAT tavanı: R × 1,05 = 16,03 üstünde emir (16,04) → 422', $e instanceof HttpError && $e->http === 422 && isset($e->extra['fields']['ex_price']) && $m()['cap'] === 1603);
    $offer($S2, 300, 15.0);
    ok('R güncellendi (15,135 → 15,14), AL 16,65', $m()['ref'] === 1514 && $m()['al'] === 1665, $m());
    // tamamını karşılayan en ucuz tek emir
    $o1 = $order($B, 250);
    $F = Exchange::fillsOf($db, $o1['id']);
    ok('alım 250: hemen tek emirle (15,00) eşleşti, fiyat sabit 16,65', count($F) === 1 && (int)$F[0]['price'] === 1500 && (int)$F[0]['qty'] === 250 && (int)$o1['price'] === 1665);
    // 1000 adet: kalan 50 + 300 → tamamlanamaz, en ucuz emirler doldurulur, kalan bekler
    $o2 = $order($B2, 1000);
    $mq = (int)$db->val('SELECT SUM(qty) FROM {ex_fills} WHERE order_id=?', [(int)$o2['id']]);
    ok('alım 1000: 2 parça (50 + 300) eşleşti, kalan 650 bekliyor', $mq === 350 && count(Exchange::fillsOf($db, $o2['id'])) === 2, $mq);
    ok('uyarı sayısı: 1 eşleşemeyen alım (stok yok)', Exchange::waitCount($db) === 1 && Exchange::waitReason($db, $db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$o2['id']]), 350, 2)['k'] === 'stok');
    // kârsız emir: bekleyen alım (16,65) için en fazla 16,15 → R'nin altında ama kârsız olabilecek bir fiyat yok (tavan R=son R)
    $ref = $m()['ref'];
    $offer($S3, 100, $ref / 100);
    $mq = (int)$db->val('SELECT SUM(qty) FROM {ex_fills} WHERE order_id=?', [(int)$o2['id']]);
    ok('yeni satış emri (R fiyatıyla) bekleyen alıma kendiliğinden eşleşti: 3. parça', $mq === 450 && count(Exchange::fillsOf($db, $o2['id'])) === 3, [$mq, $ref]);
    // bölme hakkı doldu (3): kalan 550 ancak tek emirle
    $offer($S1, 100, 14);
    ok('bölme hakkı dolu: 100 adetlik emir eşleşmez, uyarı nedeni "bolme"', (int)$db->val('SELECT SUM(qty) FROM {ex_fills} WHERE order_id=?', [(int)$o2['id']]) === 450
        && Exchange::waitReason($db, $db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$o2['id']]), 450, 3)['k'] === 'bolme');
    $offer($S2, 600, 14);
    ok('kalanın tamamını karşılayan tek emir gelince tamamlandı (4. parça, tamamlayıcı)', (int)$db->val('SELECT SUM(qty) FROM {ex_fills} WHERE order_id=?', [(int)$o2['id']]) === 1000
        && Exchange::waitCount($db) === 0);
    // kârsız: asgari kâr %9,5 (makas %10 iken R fiyatlı emir en çok %9,09 kâr bırakır) → hiçbir emir uygun değil
    Settings::set('ex', array_replace(Exchange::cfg($db), ['exMinProfit' => 9.5]), null, $db);
    Settings::clearCache();
    $o3 = $order($B, 10);
    $ofq = (int)$db->val("SELECT COALESCE(SUM(left_qty),0) FROM {ex_offers} WHERE market_id=? AND status='aktif'", [$mid]);
    $o3 = $db->one('SELECT * FROM {ex_orders} WHERE id=?', [(int)$o3['id']]);
    $w = Exchange::waitReason($db, $o3, 0, 0);
    ok('asgari kâr %9,5: R fiyatlı emirler kârsız → eşleşmedi, uyarı "kar"', $ofq > 0 && $w['k'] === 'kar' && (int)$db->val('SELECT COUNT(*) FROM {ex_fills} WHERE order_id=?', [(int)$o3['id']]) === 0 && Exchange::waitCount($db) === 1, [$w, $ofq]);
    Settings::set('ex', array_replace(Exchange::cfg($db), ['exMinProfit' => 3]), null, $db);
    Settings::clearCache();
    // kalanı iptal → iade
    $w0 = Ledger::wallet($db, $B['id']);
    $r = $db->tx(function (Db $db) use ($o3, $B) {
        return Exchange::cancelRest($db, $B, Exchange::lockOrderM($db, (int)$o3['id']));
    });
    $w1 = Ledger::wallet($db, $B['id']);
    $mq3 = (int)$db->val('SELECT COALESCE(SUM(qty),0) FROM {ex_fills} WHERE order_id=?', [(int)$o3['id']]);
    ok('kalanı iptal (hiç eşleşmemiş): 10 × AL iade, sipariş iptal', $r['n'] === 10 && $mq3 === 0 && $w1['cash'] - $w0['cash'] === $r['back'] && $r['back'] === 10 * (int)$o3['price'] && $db->val('SELECT status FROM {ex_orders} WHERE id=?', [(int)$o3['id']]) === 'iptal');
    // parça teslim → satıcıya ödeme, sipariş tamam
    $staff = mkUser($db, 'Operator', ['role' => 'admin']);
    $s0 = Ledger::wallet($db, $S2['id'])['cash'];
    $fl = Exchange::fillsOf($db, $o1['id'])[0];
    $res = $db->tx(function (Db $db) use ($staff, $o1, $fl) {
        return Exchange::deliverPart($db, $staff, Exchange::lockOrderM($db, (int)$o1['id']), 'p' . $fl['id']);
    });
    ok('parça teslim: satıcı S2\'ye 250 × 15,00 = 3.750 TL, sipariş tamamlandı', $res['done'] && Ledger::wallet($db, $S2['id'])['cash'] - $s0 === 375000
        && $db->val('SELECT status FROM {ex_orders} WHERE id=?', [(int)$o1['id']]) === 'tamam');
    ok('REV:borsa = 250 × (16,65 − 15,00)', Ledger::balance($db, 'REV:borsa') === 41250);
    // teslim alınamadı → emir kapanır, kalan yeniden eşleşir
    $fl2 = Exchange::fillsOf($db, $o2['id']);
    $first = $fl2[0];
    $db->tx(function (Db $db) use ($staff, $o2, $first) {
        return Exchange::failPart($db, $staff, Exchange::lockOrderM($db, (int)$o2['id']), 'p' . $first['id']);
    });
    ok('teslim alınamadı: emir iptal, alımın kalanı başka emirle yeniden eşleşti ya da bekliyor', $db->val('SELECT status FROM {ex_offers} WHERE id=?', [(int)$first['offer_id']]) === 'iptal'
        && (int)$db->val('SELECT COUNT(*) FROM {ex_fills} WHERE offer_id=? AND order_id=?', [(int)$first['offer_id'], (int)$o2['id']]) === 0);
    ok('defter tutarlı: ESCROW:EX = Σ(total − released)', Ledger::balance($db, 'ESCROW:EX') === (int)$db->val('SELECT COALESCE(SUM(total-released),0) FROM {ex_orders}'));
});
