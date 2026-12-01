<?php
namespace YP\Exchange;

if (!defined('YP_APP')) { http_response_code(404); exit; }

/**
 * Yang Borsası motoru (0.9 modeli, docs/BORSA-MODEL-0.9.md). Saf işlevler (veritabanı yok, para tamsayı kuruş);
 * YP\Exchange\Exchange bunları kilitli satırlar üzerinde çalıştırır. Ön yüzdeki karşılıkları src/js/50-exchange.js'te
 * (exRefK / exAlK / exOkK / exPlanK); parite testi tests/http/p4-parity.php ikisini aynı örneklerde karşılaştırır.
 *
 * Fiyat:  R  = en ucuz N açık satış emrinin birim fiyat ortalaması (yarım yukarı yuvarlanır)
 *         AL = R × (1 + makas)  — alıcının ödediği, sipariş anında sabitlenir
 *         SAT tavanı = R × (1 + tavan payı) — yeni satış emri bundan pahalı olamaz (varsayılan %5; fiyat yukarı da gidebilsin)
 *         R'de aşırı ucuz emir (ortancanın yarısından ucuz) sayılmaz: refPrices()
 * Eşleşme: (alıcı fiyatı − satış fiyatı) / alıcı fiyatı ≥ asgari kâr olan emirlerle (kendi emri hariç):
 *         1. kalan miktarın tamamını karşılayan EN UCUZ tek emir;
 *         2. yoksa (bölme hakkı varsa) kalanı en fazla "kalan parça" emirle TAMAMLAYAN en ucuz birleşim;
 *         3. o da yoksa en ucuz emirlerden (en fazla kalan parça kadar) doldurulur; kalan miktar bekler.
 *
 * Veri şekilleri:
 *   teklif  ['id', 'u', 'qty', 'left', 'price', 'status' (aktif|satildi|iptal), 't']
 *   sipariş ['id', 'u', 'qty', 'price', 'total', 'paid' => ['w' => nakit, 'nw' => kredi], 'delivered', 'cost', 'reserve',
 *            'fills' => [['id'?, 'of', 'u', 'qty', 'price', 'sell', 'paidQty'], …]]   (sell = alıcı birim fiyatı)
 * Teklifler $offers dizisinde kimliğe göre tutulur (referansla değiştirilir).
 */
final class Engine
{
    /** Bileşim aramasında aday sayısı (bölme hakkı ≤ 3: 40 en ucuz, daha fazlası: 20) + en büyük 8 emir */
    const CAND_CHEAP = 40;
    const CAND_CHEAP_BIG = 20;
    const CAND_LARGE = 8;

    /** aktif ve kalanı olan emirler: ucuzdan pahalıya, aynı fiyatta eskiden yeniye, sonra kimlik */
    public static function book(array $offers)
    {
        $L = array_values(array_filter($offers, function ($o) {
            return $o['status'] === 'aktif' && (int)$o['left'] > 0;
        }));
        usort($L, function ($a, $b) {
            return ((int)$a['price'] <=> (int)$b['price']) ?: (((int)$a['t'] <=> (int)$b['t']) ?: ((int)$a['id'] <=> (int)$b['id']));
        });
        return $L;
    }

    public static function stock(array $offers)
    {
        $n = 0;
        foreach (self::book($offers) as $o) {
            $n += (int)$o['left'];
        }
        return $n;
    }

    /** R: en ucuz $n açık emrin birim fiyat ortalaması (kuruş, yarım yukarı); aşırı ucuz emirler (outlier) hariç. Emir yoksa null. */
    public static function ref(array $offers, $n)
    {
        return self::refPrices(array_map(function ($o) {
            return (int)$o['price'];
        }, self::book($offers)), $n);
    }

    /**
     * R, ucuzdan pahalıya sıralı fiyat listesinden: ilk $n fiyat alınır; en az 3 fiyat varsa bunların ortancasının (medyan) YARISINDAN
     * ucuz olanlar ortalamaya katılmaz (tek bir "çöpe atılmış" emir fiyatı aşağı çekemesin; o emir yine satışta kalır ve ilk o eşleşir).
     * Ortanca: tek sayıda fiyatta ortadaki, çift sayıda alttaki orta değer. Ortalama yarım yukarı yuvarlanır. Liste boşsa null.
     */
    public static function refPrices(array $prices, $n)
    {
        $L = array_map('intval', array_slice(array_values($prices), 0, max(1, (int)$n)));
        $c = count($L);
        if (!$c) {
            return null;
        }
        if ($c >= 3) {
            $med = $L[intdiv($c - 1, 2)];
            $L = array_values(array_filter($L, function ($p) use ($med) {
                return 2 * $p >= $med;
            }));
            $c = count($L);
        }
        $s = array_sum($L);
        return intdiv(2 * $s + $c, 2 * $c);
    }

    /** SAT tavanı: R × (1 + tavan payı), aşağı yuvarlanır (kuruş) */
    public static function capPrice($ref, $capBp)
    {
        if ($ref === null) {
            return null;
        }
        return intdiv((int)$ref * (10000 + max(0, (int)$capBp)), 10000);
    }

    /**
     * Ayar tutarlılığı: tavandaki satış emri bile asgari kârı bırakmalı → (1 + tavan) < (1 + makas) × (1 − asgari kâr).
     * İzin verilen en yüksek tavan payı (baz puan, 0,01%); negatifse tavan 0 bile olmaz (asgari kâr makasa göre fazla).
     */
    public static function maxCapBp($spreadBp, $minBp)
    {
        $x = (10000 + (int)$spreadBp) * (10000 - (int)$minBp); // (1+makas)(1−kâr) × 10^8
        return intdiv($x + 9999, 10000) - 10000 - 1;
    }

    /** AL fiyatı: R × (1 + makas), yarım yukarı (kuruş) */
    public static function alPrice($ref, $spreadBp)
    {
        if ($ref === null) {
            return null;
        }
        return intdiv(2 * (int)$ref * (10000 + max(0, (int)$spreadBp)) + 10000, 20000);
    }

    /** Asgari kâr şartı: (alıcı − satış) / alıcı ≥ asgari kâr */
    public static function profitOk($buyPrice, $sellPrice, $minBp)
    {
        $b = (int)$buyPrice;
        return $b > 0 && ((int)$buyPrice - (int)$sellPrice) * 10000 >= max(0, (int)$minBp) * $b;
    }

    /** Asgari kârı sağlayan en yüksek satış fiyatı (kuruş): alıcı × (1 − asgari kâr), aşağı yuvarlanır */
    public static function maxSellFor($buyPrice, $minBp)
    {
        return intdiv((int)$buyPrice * (10000 - max(0, (int)$minBp)), 10000);
    }

    /** exMatched(o) */
    public static function matched(array $o)
    {
        $n = 0;
        foreach ($o['fills'] as $f) {
            $n += (int)$f['qty'];
        }
        return $n;
    }

    /** Siparişin kullandığı farklı satış emri sayısı (parça) */
    public static function parts(array $o)
    {
        $s = [];
        foreach ($o['fills'] as $f) {
            if ((int)$f['qty'] > 0) {
                $s[(string)$f['of']] = 1;
            }
        }
        return count($s);
    }

    public static function costOf(array $o)
    {
        $c = 0;
        foreach ($o['fills'] as $f) {
            $c += (int)$f['qty'] * (int)$f['price'];
        }
        return $c;
    }

    /** Bu siparişle eşleşebilecek emirler (kitap sırasıyla): kârlı ve alıcının kendi emri değil */
    public static function eligible(array $offers, $buyPrice, $minBp, $buyerU)
    {
        return array_values(array_filter(self::book($offers), function ($o) use ($buyPrice, $minBp, $buyerU) {
            return (string)$o['u'] !== (string)$buyerU && self::profitOk($buyPrice, $o['price'], $minBp);
        }));
    }

    /** $E (kitap sırasıyla) içinden seçilen indislerle $need adedi ucuzdan doldurur: [maliyet, fills] */
    private static function fillOf(array $E, array $idx, $need)
    {
        $left = (int)$need;
        $cost = 0;
        $fl = [];
        foreach ($idx as $i) {
            if ($left <= 0) {
                break;
            }
            $o = $E[$i];
            $n = min($left, (int)$o['left']);
            $fl[] = ['of' => $o['id'], 'u' => $o['u'], 'qty' => $n, 'price' => (int)$o['price']];
            $cost += $n * (int)$o['price'];
            $left -= $n;
        }
        return [$cost, $fl];
    }

    /**
     * Eşleşme planı. $E: eligible() çıktısı. $partsLeft: siparişin daha kullanabileceği emir sayısı (bölme hakkı − kullanılan).
     * Dönüş: [['of', 'u', 'qty', 'price'], …] (boş: eşleşme yok)
     */
    public static function plan(array $E, $need, $partsLeft)
    {
        $need = (int)$need;
        if ($need <= 0 || !$E) {
            return [];
        }
        // 1. tamamını karşılayan en ucuz tek emir (bölme hakkı bitmiş olsa da: siparişi tamamlar)
        foreach ($E as $o) {
            if ((int)$o['left'] >= $need) {
                return [['of' => $o['id'], 'u' => $o['u'], 'qty' => $need, 'price' => (int)$o['price']]];
            }
        }
        $K = min((int)$partsLeft, count($E));
        if ($K <= 0) {
            return [];
        }
        // 2. en fazla K emirle tamamlayan en ucuz birleşim (adaylar: en ucuzlar + en büyükler)
        $nc = min(count($E), $K <= 3 ? self::CAND_CHEAP : self::CAND_CHEAP_BIG);
        $cand = range(0, $nc - 1);
        $byLeft = range(0, count($E) - 1);
        usort($byLeft, function ($a, $b) use ($E) {
            return ((int)$E[$b]['left'] <=> (int)$E[$a]['left']) ?: ($a <=> $b);
        });
        foreach (array_slice($byLeft, 0, self::CAND_LARGE) as $i) {
            if (!in_array($i, $cand, true)) {
                $cand[] = $i;
            }
        }
        sort($cand, SORT_NUMERIC);
        $best = null;
        $bestCost = 0;
        $m = count($cand);
        for ($size = 2; $size <= $K && $size <= $m; $size++) {
            $ix = range(0, $size - 1);
            while (true) {
                $sum = 0;
                foreach ($ix as $j) {
                    $sum += (int)$E[$cand[$j]]['left'];
                }
                if ($sum >= $need) {
                    $sel = [];
                    foreach ($ix as $j) {
                        $sel[] = $cand[$j];
                    }
                    list($c) = self::fillOf($E, $sel, $need);
                    if ($best === null || $c < $bestCost) {
                        $best = $sel;
                        $bestCost = $c;
                    }
                }
                // sonraki birleşim (sözlük sırası)
                $p = $size - 1;
                while ($p >= 0 && $ix[$p] === $m - $size + $p) {
                    $p--;
                }
                if ($p < 0) {
                    break;
                }
                $ix[$p]++;
                for ($q = $p + 1; $q < $size; $q++) {
                    $ix[$q] = $ix[$q - 1] + 1;
                }
            }
        }
        if ($best !== null) {
            return self::fillOf($E, $best, $need)[1];
        }
        // 3. tamamlanamıyor: en ucuz K emirden doldur, kalan bekler
        return self::fillOf($E, range(0, $K - 1), $need)[1];
    }

    /** Siparişin eksik miktarı için plan (ayarlar: ['minBp', 'maxSplit']) */
    public static function planFor(array $o, array $offers, array $cfg)
    {
        $need = (int)$o['qty'] - self::matched($o);
        if ($need <= 0) {
            return [];
        }
        $E = self::eligible($offers, $o['price'], $cfg['minBp'], $o['u']);
        return self::plan($E, $need, (int)$cfg['maxSplit'] - self::parts($o));
    }

    private static function sortFills(array &$o)
    {
        usort($o['fills'], function ($a, $b) {
            return (int)$a['price'] <=> (int)$b['price']; // PHP 8 usort kararlı: eşitlerde sıra korunur
        });
    }

    /**
     * Planı uygular: teklif kalanları düşer (0 → satildi); aynı teklif + aynı fiyattaki eşleme birleştirilir. Alıcı fiyatı (sell) siparişin
     * birim fiyatıdır. Dönüş: eşleşen [teklif kimliği => adet]
     */
    public static function applyFills(array &$o, array &$offers, array $fills)
    {
        $hit = [];
        foreach ($fills as $fl) {
            $of = &$offers[$fl['of']];
            $of['left'] = (int)$of['left'] - (int)$fl['qty'];
            if ($of['left'] <= 0) {
                $of['left'] = 0;
                $of['status'] = 'satildi';
            }
            unset($of);
            $hit[$fl['of']] = (isset($hit[$fl['of']]) ? $hit[$fl['of']] : 0) + (int)$fl['qty'];
            $sell = isset($fl['sell']) ? (int)$fl['sell'] : (int)$o['price'];
            $merged = false;
            foreach ($o['fills'] as &$ex) {
                if ($ex['of'] == $fl['of'] && (int)$ex['price'] === (int)$fl['price']) {
                    $ex['qty'] = (int)$ex['qty'] + (int)$fl['qty'];
                    $merged = true;
                    break;
                }
            }
            unset($ex);
            if (!$merged) {
                $o['fills'][] = ['of' => $fl['of'], 'u' => $fl['u'], 'qty' => (int)$fl['qty'], 'price' => (int)$fl['price'], 'sell' => $sell, 'paidQty' => 0];
            }
        }
        self::sortFills($o);
        $o['cost'] = self::costOf($o);
        return $hit;
    }

    /** Otomatik eşleşme (tek sipariş). Dönüş: [eşlenen adet, plan] */
    public static function match(array &$o, array &$offers, array $cfg)
    {
        $pl = self::planFor($o, $offers, $cfg);
        if (!$pl) {
            return [0, []];
        }
        self::applyFills($o, $offers, $pl);
        $got = 0;
        foreach ($pl as $f) {
            $got += (int)$f['qty'];
        }
        return [$got, $pl];
    }

    /** Teslim edilmemiş adet */
    public static function undelivered(array $o)
    {
        $n = 0;
        foreach ($o['fills'] as $f) {
            $n += (int)$f['qty'] - (int)$f['paidQty'];
        }
        return $n;
    }

    private static function payOut(array &$o, array &$offers, array $items)
    {
        $out = ['d' => 0, 'val' => 0, 'cost' => 0, 'pay' => [], 'wipe' => []];
        foreach ($items as $k => $n) {
            if ($n <= 0) {
                continue;
            }
            $fl = &$o['fills'][$k];
            $fl['paidQty'] = (int)$fl['paidQty'] + $n;
            $amt = $n * (int)$fl['price'];
            $out['val'] += $n * ((int)$fl['sell'] ?: (int)$fl['price']);
            $out['cost'] += $amt;
            $out['d'] += $n;
            $out['pay'][] = [$fl['u'], $fl['of'], $n, $amt];
            if (isset($offers[$fl['of']]) && $offers[$fl['of']]['status'] !== 'aktif' && (int)$fl['paidQty'] >= (int)$fl['qty']) {
                $out['wipe'][] = $fl['of'];
            }
            unset($fl);
        }
        $o['delivered'] = (int)$o['delivered'] + $out['d'];
        return $out;
    }

    /**
     * Tek parçanın (eşlemenin) tamamı teslim edildi: satıcıya ödenir. $key: fills dizisindeki sıra.
     * Dönüş: ['d', 'val' (alıcı değeri), 'cost' (satıcıya), 'pay' => [[u, of, n, amt]], 'wipe' => [teklif]]
     */
    public static function deliverPart(array &$o, array &$offers, $key)
    {
        if (!isset($o['fills'][$key])) {
            return ['d' => 0, 'val' => 0, 'cost' => 0, 'pay' => [], 'wipe' => []];
        }
        $f = $o['fills'][$key];
        return self::payOut($o, $offers, [$key => (int)$f['qty'] - (int)$f['paidQty']]);
    }

    /** Toplam teslim edilen adedi $to'ya çıkarır (eski yöntem; eşlemeler ucuzdan sırayla ödenir) */
    public static function deliver(array &$o, array &$offers, $to)
    {
        $to = max(0, min((int)$to, self::matched($o)));
        $add = $to - (int)$o['delivered'];
        if ($add <= 0) {
            return ['d' => 0, 'val' => 0, 'cost' => 0, 'pay' => [], 'wipe' => []];
        }
        $items = [];
        foreach ($o['fills'] as $k => $fl) {
            if ($add <= 0) {
                break;
            }
            $n = min($add, (int)$fl['qty'] - (int)$fl['paidQty']);
            if ($n > 0) {
                $items[$k] = $n;
                $add -= $n;
            }
        }
        return self::payOut($o, $offers, $items);
    }

    /**
     * Parça teslim edilemedi (satıcı hesabına girilemedi): teslim edilmeyen adet siparişten çıkar, satış emri kapanır (adet satıcıya
     * geri dönmez; emir iptal). Dönüş: siparişten çıkan adet
     */
    public static function failPart(array &$o, array &$offers, $key)
    {
        if (!isset($o['fills'][$key])) {
            return 0;
        }
        $fl = $o['fills'][$key];
        $rest = (int)$fl['qty'] - (int)$fl['paidQty'];
        if ($rest <= 0) {
            return 0;
        }
        if (isset($offers[$fl['of']])) {
            $offers[$fl['of']]['status'] = 'iptal';
        }
        $o['fills'][$key]['qty'] = (int)$fl['paidQty'];
        $o['fills'] = array_values(array_filter($o['fills'], function ($f) {
            return (int)$f['qty'] > 0;
        }));
        $o['cost'] = self::costOf($o);
        return $rest;
    }

    /** refundPart(u,o,amt): önce kredi kısmı. Dönüş [nakit, kredi] ve $o['paid'] güncellenir */
    public static function refundPart(array &$o, $amt)
    {
        $amt = (int)$amt;
        if ($amt <= 0) {
            return [0, 0];
        }
        $nw = min($amt, (int)$o['paid']['nw']);
        $o['paid']['nw'] = (int)$o['paid']['nw'] - $nw;
        $o['paid']['w'] = (int)$o['paid']['w'] - ($amt - $nw);
        return [$amt - $nw, $nw];
    }

    /**
     * Alıcı eşleşmemiş kalanı iptal eder: sipariş adedi eşleşen kadar olur, kalanın tutarı iade (önce kredi).
     * Dönüş: ['n' => iptal edilen adet, 'back', 'split' => [nakit, kredi]]
     */
    public static function cancelRest(array &$o)
    {
        $n = (int)$o['qty'] - self::matched($o);
        if ($n <= 0) {
            return ['n' => 0, 'back' => 0, 'split' => [0, 0]];
        }
        $back = $n * (int)$o['price'];
        $back = min($back, (int)$o['total']);
        $split = self::refundPart($o, $back);
        $o['qty'] = (int)$o['qty'] - $n;
        $o['total'] = (int)$o['total'] - $back;
        return ['n' => $n, 'back' => $back, 'split' => $split];
    }

    /** Eşlemelerin alıcı değeri: Σ qty × (sell||price) */
    public static function actual(array $o)
    {
        $a = 0;
        foreach ($o['fills'] as $f) {
            $a += (int)$f['qty'] * ((int)$f['sell'] ?: (int)$f['price']);
        }
        return $a;
    }

    /** Bitiş: ödenenle eşlemelerin alıcı değeri arasındaki fark (normalde 0) iade. Dönüş: ['back', 'split' => [nakit, kredi]] */
    public static function finish(array &$o)
    {
        $actual = self::actual($o);
        $back = (int)$o['total'] - $actual;
        $split = [0, 0];
        if ($back > 0) {
            $split = self::refundPart($o, $back);
            $o['total'] = $actual;
        } else {
            $back = 0;
        }
        $o['reserve'] = 0;
        return ['back' => $back, 'split' => $split];
    }

    /**
     * Siparişin tamamen iptali (yönetim / borsa kapatma): teslim edilmeyen eşlemeler satış emirlerine döner, kalan tutar iade.
     * Dönüş: ['back', 'split', 'returned' => [teklif => adet]]
     */
    public static function cancel(array &$o, array &$offers)
    {
        $delVal = 0;
        $ret = [];
        foreach ($o['fills'] as &$fl) {
            $pq = (int)$fl['paidQty'];
            $delVal += $pq * ((int)$fl['sell'] ?: (int)$fl['price']);
            $rest = (int)$fl['qty'] - $pq;
            if ($rest > 0) {
                if (isset($offers[$fl['of']])) {
                    $offers[$fl['of']]['left'] = (int)$offers[$fl['of']]['left'] + $rest;
                    if ($offers[$fl['of']]['status'] === 'satildi') {
                        $offers[$fl['of']]['status'] = 'aktif';
                    }
                }
                $ret[$fl['of']] = (isset($ret[$fl['of']]) ? $ret[$fl['of']] : 0) + $rest;
                $fl['qty'] = $pq;
            }
        }
        unset($fl);
        $o['fills'] = array_values(array_filter($o['fills'], function ($f) {
            return (int)$f['qty'] > 0;
        }));
        $back = (int)$o['total'] - $delVal;
        $split = [0, 0];
        if ($back > 0) {
            $split = self::refundPart($o, $back);
        } else {
            $back = 0;
        }
        $o['total'] = $delVal;
        $o['reserve'] = 0;
        return ['back' => $back, 'split' => $split, 'returned' => $ret];
    }
}
