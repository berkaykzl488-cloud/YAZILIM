<?php
/**
 * P8b güvenlik testleri: SQLite veritabanının "iş durumu" özeti (IDOR/CSRF denemelerinden önce ve sonra aynı olmalı).
 *   php tests/http/_dbhash.php <db.sqlite> [--dump]
 * Hariç: denetim kaydı, cron kilitleri, e-posta/WhatsApp kuyruğu, 2FA doğrulama satırları (yan kayıtlar) ve users.last_seen
 * (her istekte güncellenebilen "son görülme") ve listings.views (ilan sayfası sayacı). Diğer tüm yp_ tabloları (cüzdanlar, defter, siparişler, medya …) satır satır özetlenir.
 * --dump: tablo başına satır sayısı + özet (fark ararken).
 */
if (PHP_SAPI !== 'cli' || $argc < 2) {
    fwrite(STDERR, "kullanım: php _dbhash.php <db.sqlite> [--dump]\n");
    exit(2);
}
$skip = ['yp_audit_log', 'yp_cron_runs', 'yp_outbox', 'yp_auth_challenges'];
$skipCols = ['yp_users' => ['last_seen'], 'yp_listings' => ['views']]; // views: herkese açık ilan sayfası görüntülenme sayacı
$p = new PDO('sqlite:' . $argv[1]);
$p->exec('PRAGMA busy_timeout=8000');
$tables = $p->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'yp_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$all = hash_init('sha256');
$dump = in_array('--dump', $argv, true);
foreach ($tables as $t) {
    if (in_array($t, $skip, true)) {
        continue;
    }
    $h = hash_init('sha256');
    $n = 0;
    foreach ($p->query('SELECT * FROM "' . $t . '" ORDER BY rowid') as $row) {
        $row = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        foreach (isset($skipCols[$t]) ? $skipCols[$t] : [] as $c) {
            unset($row[$c]);
        }
        hash_update($h, json_encode($row) . "\n");
        $n++;
    }
    $d = hash_final($h);
    hash_update($all, $t . ':' . $d . "\n");
    if ($dump) {
        echo $t, ' ', $n, ' ', substr($d, 0, 12), "\n";
    }
}
if (!$dump) {
    echo hash_final($all), "\n";
}
