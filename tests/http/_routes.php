<?php
/**
 * P8b güvenlik testleri: yönlendiricideki TÜM rotaları listeler (elle tutulan liste yok; yeni rota eklenince testler kendiliğinden kapsar).
 *   php tests/http/_routes.php <site kökü>
 * Satır: YÖNTEM<TAB>desen<TAB>auth<TAB>yetkiler(| ile; yoksa -)<TAB>csrf(1|0)<TAB>xsite(1|0)
 * 90_test.php (YP_TEST + SQLite) burada yüklenmez: Db::main yokken kendini kaydetmez.
 */
if (PHP_SAPI !== 'cli' || $argc < 2) {
    fwrite(STDERR, "kullanım: php _routes.php <site kökü>\n");
    exit(2);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
foreach (YP\Http\Router::loadDir()->all() as $r) {
    $o = $r['opt'];
    $perm = $o['perm'] === null ? '-' : implode('|', (array)YP\Perm::resolve($o['perm']));
    echo $r['method'], "\t", $r['pattern'], "\t", $o['auth'], "\t", $perm, "\t", $o['csrf'] ? 1 : 0, "\t", !empty($o['xsite']) ? 1 : 0, "\n";
}
