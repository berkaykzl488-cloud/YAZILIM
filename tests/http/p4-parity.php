<?php
/**
 * Borsa parite testi (0.9.1 modeli): src/js/50-exchange.js'teki ASIL exRefK / exAlK / exCapK / exMaxCapBp / exOkK / exMaxSellK / exPlanK işlevleri
 * (Node'da) ile YP\Exchange\Engine (ref [aşırı ucuz emir ayıklamalı] / alPrice / capPrice / maxCapBp / profitOk / maxSellFor / eligible + plan) aynı rastgele örneklerde (tohumlu) karşılaştırılır.
 * Kuruş tamsayıları; eşleşme planı (hangi emirden kaç adet) birebir aynı olmalı.
 * Kullanım: php tests/http/p4-parity.php [örnek sayısı]   (çıkış: "PARITE <ad> <geçen>/<toplam>" satırları; hata varsa çıkış 1)
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$TMP = sys_get_temp_dir() . '/yp-p4par-' . getmypid();
@mkdir($TMP, 0700, true);
define('YP_STORAGE', $TMP);
require dirname(__DIR__, 2) . '/app/bootstrap.php';
register_shutdown_function(function () use ($TMP) {
    exec('rm -rf ' . escapeshellarg($TMP));
});

use YP\Exchange\Engine;

$N = isset($argv[1]) ? max(10, (int)$argv[1]) : 300;
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "PARITE atlandı (node yok)\n";
    exit(0);
}
$ex = file_get_contents(dirname(__DIR__, 2) . '/src/js/50-exchange.js');
function jsDef($src, $name)
{
    if (preg_match('/^const ' . preg_quote($name, '/') . ' = .*$/m', $src, $m)) {
        return $m[0];
    }
    if (preg_match('/^function ' . preg_quote($name, '/') . '\(/m', $src, $m, PREG_OFFSET_CAPTURE)) {
        $start = $m[0][1];
        $depth = 0;
        for ($i = strpos($src, '{', $start); $i < strlen($src); $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}' && --$depth === 0) {
                return substr($src, $start, $i - $start + 1);
            }
        }
    }
    fwrite(STDERR, "JS tanımı bulunamadı: $name\n");
    exit(2);
}
$defs = [];
foreach (['exRefK', 'exAlK', 'exCapK', 'exMaxCapBp', 'exOkK', 'exMaxSellK', 'exPlanK'] as $f) {
    $defs[] = jsDef($ex, $f);
}

/* ---------------- örnekler ---------------- */
mt_srand(20261128);
$F = [];
for ($i = 0; $i < $N; $i++) {
    $n = mt_rand(0, $i % 7 === 0 ? 60 : 9);
    $offers = [];
    for ($k = 1; $k <= $n; $k++) {
        $qty = mt_rand(1, $i % 3 ? 400 : 60);
        $st = mt_rand(0, 9) < 8 ? 'aktif' : (mt_rand(0, 1) ? 'satildi' : 'iptal');
        $offers[$k] = ['id' => $k, 'u' => 's' . mt_rand(1, 5), 'qty' => $qty, 'left' => $st === 'aktif' ? mt_rand(1, $qty) : 0, 'price' => mt_rand(100, 2400),
            'status' => $st, 't' => mt_rand(1, 50)];
    }
    $F[] = ['offers' => $offers, 'refN' => mt_rand(1, 8), 'sp' => [0, 500, 1000, 1250, 2000][mt_rand(0, 4)], 'mp' => [0, 100, 300, 500, 900][mt_rand(0, 4)],
        'cp' => [0, 300, 500, 669, 1000][mt_rand(0, 4)], 'buyer' => 's' . mt_rand(1, 6), 'need' => $i % 2 ? mt_rand(1, 260) : mt_rand(1, 1200), 'parts' => mt_rand(0, 5), 'buy' => mt_rand(100, 3000)];
}

/* ---------------- PHP ---------------- */
$P = [];
foreach ($F as $f) {
    $book = Engine::book($f['offers']);
    $r = Engine::ref($f['offers'], $f['refN']);
    $al = Engine::alPrice($r, $f['sp']);
    $buy = $al !== null ? $al : $f['buy'];
    $E = Engine::eligible($f['offers'], $buy, $f['mp'], $f['buyer']);
    $ok = array_map(function ($o) use ($buy, $f) {
        return Engine::profitOk($buy, $o['price'], $f['mp']) ? 1 : 0;
    }, $book);
    $plan = array_map(function ($x) {
        return [(int)$x['of'], (int)$x['qty'], (int)$x['price']];
    }, Engine::plan($E, $f['need'], $f['parts']));
    $P[] = ['ref' => $r, 'al' => $al, 'cap' => Engine::capPrice($r, $f['cp']), 'mcap' => Engine::maxCapBp($f['sp'], $f['mp']), 'ok' => $ok, 'max' => Engine::maxSellFor($buy, $f['mp']), 'plan' => $plan];
}

/* ---------------- JS (asıl işlevler) ---------------- */
$cases = array_map(function ($f) {
    $book = Engine::book($f['offers']); // kitap sırası iki tarafta aynı (fiyat, zaman, kimlik)
    return ['book' => array_map(function ($o) {
        return ['id' => $o['id'], 'u' => $o['u'], 'left' => (int)$o['left'], 'price' => (int)$o['price']];
    }, $book), 'refN' => $f['refN'], 'sp' => $f['sp'], 'mp' => $f['mp'], 'cp' => $f['cp'], 'buyer' => $f['buyer'], 'need' => $f['need'], 'parts' => $f['parts'], 'buy' => $f['buy']];
}, $F);
$js = implode("\n", $defs) . "\nconst C = JSON.parse(require('fs').readFileSync(0, 'utf8'));\n" . <<<'JS'
const out = C.map(c => { const r = exRefK(c.book.map(o => o.price), c.refN), al = exAlK(r, c.sp), buy = al != null ? al : c.buy;
  const E = c.book.filter(o => o.u !== c.buyer && exOkK(buy, o.price, c.mp));
  return { ref: r, al, cap: exCapK(r, c.cp), mcap: exMaxCapBp(c.sp, c.mp), ok: c.book.map(o => exOkK(buy, o.price, c.mp) ? 1 : 0), max: exMaxSellK(buy, c.mp), plan: exPlanK(E, c.need, c.parts).map(x => [x.of, x.qty, x.price]) }; });
process.stdout.write(JSON.stringify(out));
JS;
$jf = $TMP . '/par.js';
file_put_contents($jf, $js);
$pr = proc_open([$node, $jf], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
fwrite($pp[0], json_encode($cases));
fclose($pp[0]);
$J = json_decode(stream_get_contents($pp[1]), true);
$err = stream_get_contents($pp[2]);
proc_close($pr);
if (!is_array($J) || count($J) !== count($P)) {
    echo "PARITE hata: JS çıktısı okunamadı\n" . $err . "\n";
    exit(1);
}
$names = ['exRefK' => 'ref', 'exAlK' => 'al', 'exCapK' => 'cap', 'exMaxCapBp' => 'mcap', 'exOkK' => 'ok', 'exMaxSellK' => 'max', 'exPlanK' => 'plan'];
$fail = 0;
$plans = ['tek' => 0, 'bolme' => 0, 'kismi' => 0, 'yok' => 0];
foreach ($names as $fn => $k) {
    $okN = 0;
    foreach ($P as $i => $p) {
        if (json_encode($p[$k]) === json_encode($J[$i][$k])) {
            $okN++;
        } elseif ($fail++ < 5) {
            echo "  fark $fn #$i: PHP " . json_encode($p[$k]) . " ≠ JS " . json_encode($J[$i][$k]) . "\n";
        }
    }
    echo "PARITE $fn $okN/" . count($P) . "\n";
}
foreach ($P as $i => $p) {
    $q = array_sum(array_column($p['plan'], 1));
    $plans[!$p['plan'] ? 'yok' : (count($p['plan']) === 1 && $q === $F[$i]['need'] ? 'tek' : ($q === $F[$i]['need'] ? 'bolme' : 'kismi'))]++;
}
echo 'örnek dağılımı: ' . json_encode($plans) . "\n";
exit($fail ? 1 : 0);
