<?php
/**
 * HTTP test paketlerinin veritabanı yardımcısı (tests/http/_db.sh kullanır). Uygulama kodu DEĞİLDİR; canlı siteye girmez.
 *
 *   php _sq.php q   "SQL"      tek değer yazdırır (SQLite'taki fetchColumn() gibi; NULL → boş)
 *   php _sq.php x   "SQL"      çalıştırır (birden çok ifade olabilir)
 *   php _sq.php grep METİN     METİN veritabanındaki herhangi bir hücrede düz metin olarak geçiyorsa çıkış 0
 *   php _sq.php create | drop  MySQL test veritabanını oluşturur / siler (yalnız yptest* adları)
 *
 * Ortam: YPT_DB=sqlite|mysql, YPT_SQLITE=<dosya>, YPT_MY_HOST/PORT/USER/PASS/NAME.
 * Testlerdeki doğrulama sorguları SQLite lehçesiyle yazılmıştır; MySQL'de burada çevrilir (sqlite_master, pragma_table_info,
 * GROUP_CONCAT(x, 'ayraç'), CAST(… AS INTEGER), json_extract, tam sayı bölmesi, || birleştirme). Bu yalnız test sorgularıdır:
 * uygulamanın kendi SQL'i her iki lehçede de değiştirilmeden çalışır.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$mode = isset($argv[1]) ? $argv[1] : '';
$arg = isset($argv[2]) ? $argv[2] : '';
$dialect = getenv('YPT_DB') === 'mysql' ? 'mysql' : 'sqlite';

function my_cfg()
{
    $g = function ($k, $d) {
        $v = getenv($k);
        return $v === false || $v === '' ? $d : $v;
    };
    return ['host' => $g('YPT_MY_HOST', '127.0.0.1'), 'port' => (int)$g('YPT_MY_PORT', '3306'), 'user' => $g('YPT_MY_USER', 'yptest'),
        'pass' => $g('YPT_MY_PASS', 'yptest-local-pw'), 'name' => $g('YPT_MY_NAME', '')];
}

function my_pdo($withDb = true)
{
    $c = my_cfg();
    if ($withDb && !preg_match('/^yptest[A-Za-z0-9_]{0,50}$/', $c['name'])) {
        fwrite(STDERR, "YPT_MY_NAME geçersiz (yptest… olmalı)\n");
        exit(2);
    }
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . $c['port'] . ($withDb ? ';dbname=' . $c['name'] : '') . ';charset=utf8mb4';
    $p = new PDO($dsn, $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
    $p->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    // SQLite benzeri yorum: || birleştirir, "x" tanımlayıcıdır, ters bölü kaçış değildir
    $p->exec("SET SESSION sql_mode='PIPES_AS_CONCAT,ANSI_QUOTES,NO_BACKSLASH_ESCAPES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $p->exec("SET time_zone='+03:00'");
    return $p;
}

/** Parantez dengesine bakarak f( … ) çağrılarını bulur, $cb(argümanlar dizgesi) ile değiştirir */
function rewrite_call($sql, $fname, callable $cb)
{
    $out = '';
    $i = 0;
    $n = strlen($sql);
    while (preg_match('/\b' . $fname . '\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $i)) {
        $start = $m[0][1];
        $p = $start + strlen($m[0][0]);
        $depth = 1;
        $q = false;
        for ($k = $p; $k < $n && $depth > 0; $k++) {
            $ch = $sql[$k];
            if ($q) {
                if ($ch === "'") {
                    $q = false;
                }
                continue;
            }
            if ($ch === "'") {
                $q = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
        }
        $inner = substr($sql, $p, $k - 1 - $p);
        $out .= substr($sql, $i, $start - $i) . $cb($inner);
        $i = $k;
    }
    return $out . substr($sql, $i);
}

/** Üst düzey virgüllere böler */
function split_args($s)
{
    $parts = [];
    $depth = 0;
    $q = false;
    $cur = '';
    for ($k = 0; $k < strlen($s); $k++) {
        $ch = $s[$k];
        if ($q) {
            $cur .= $ch;
            if ($ch === "'") {
                $q = false;
            }
            continue;
        }
        if ($ch === "'") {
            $q = true;
        } elseif ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
        } elseif ($ch === ',' && $depth === 0) {
            $parts[] = $cur;
            $cur = '';
            continue;
        }
        $cur .= $ch;
    }
    $parts[] = $cur;
    return $parts;
}

function to_mysql($sql)
{
    $info = "(SELECT TABLE_NAME AS name, IF(TABLE_TYPE='BASE TABLE','table','view') AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE())";
    $sql = preg_replace('/\bFROM\s+sqlite_master\b/i', 'FROM ' . $info . ' sqlite_master', $sql);
    $sql = preg_replace('/^\s*PRAGMA\s+table_info\(\s*`?([a-z0-9_]+)`?\s*\)\s*$/i', 'SHOW COLUMNS FROM `$1`', $sql);
    $sql = preg_replace_callback("/\\bpragma_table_info\\(\\s*'([a-z0-9_]+)'\\s*\\)/i", function ($m) {
        return "(SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $m[1] . "') pti";
    }, $sql);
    $sql = preg_replace_callback("/\\bpragma_index_list\\(\\s*'([a-z0-9_]+)'\\s*\\)/i", function ($m) {
        return "(SELECT INDEX_NAME AS name, MAX(IF(NON_UNIQUE=0,1,0)) AS \"unique\" FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"
            . $m[1] . "' GROUP BY INDEX_NAME) pil";
    }, $sql);
    $sql = rewrite_call($sql, 'GROUP_CONCAT', function ($inner) {
        $a = split_args($inner);
        return count($a) === 2 ? 'GROUP_CONCAT(' . $a[0] . ' SEPARATOR ' . trim($a[1]) . ')' : 'GROUP_CONCAT(' . $inner . ')';
    });
    $sql = rewrite_call($sql, 'json_extract', function ($inner) {
        return 'JSON_VALUE(' . $inner . ')';
    });
    $sql = preg_replace('/\bAS\s+INTEGER\s*\)/i', 'AS SIGNED)', $sql);
    // SQLite: tam sayı / tam sayı değişmezi = tam sayı bölmesi (aşağı yuvarlanmış); MySQL'de DIV
    $parts = preg_split("/('(?:[^']|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $parts[$i] = preg_replace('#/\s*([0-9]+)(?![0-9.])#', ' DIV $1', $part);
        }
    }
    $sql = implode('', $parts);
    return alias_derived($sql);
}

/** MySQL'de FROM (SELECT …) türetilmiş tablosuna ad zorunludur; SQLite'ta değil */
function alias_derived($sql)
{
    $n = strlen($sql);
    $i = 0;
    $out = '';
    $k = 0;
    while (preg_match('/\bFROM\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $i)) {
        $p = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        $q = false;
        for ($j = $p; $j < $n && $depth > 0; $j++) {
            $ch = $sql[$j];
            if ($q) {
                $q = $ch !== "'";
                continue;
            }
            if ($ch === "'") {
                $q = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
        }
        $inner = substr($sql, $p, $j - 1 - $p);
        $rest = substr($sql, $j);
        $alias = '';
        if (!preg_match('/^\s*(AS\s+)?[A-Za-z_][A-Za-z0-9_]*/i', $rest, $am)
            || preg_match('/^\s*(WHERE|GROUP|ORDER|LIMIT|JOIN|LEFT|INNER|UNION|HAVING|ON)\b/i', $rest)) {
            $alias = ' dt' . (++$k);
        }
        $out .= substr($sql, $i, $m[0][1] - $i) . 'FROM (' . alias_derived($inner) . ')' . $alias;
        $i = $j;
    }
    return $out . substr($sql, $i);
}

/** MySQL ondalık çıktısını SQLite biçimine getirir: 12.50000 → 12.5, 12.000 → 12.0 */
function norm_val($v, $sql)
{
    if ($v === null || $v === false) {
        return '';
    }
    $v = (string)$v;
    if (preg_match('/^-?[0-9]+\.[0-9]+$/', $v)) {
        $v = rtrim($v, '0');
        if (substr($v, -1) === '.') {
            $v .= '0';
        }
    }
    if (stripos($sql, 'json_extract') !== false) {
        $v = $v === 'true' ? '1' : ($v === 'false' ? '0' : $v);
    }
    return $v;
}

/** Gerçek (öz-sınama geçici öneki olmayan) tabloların satır sayısı + içerik özeti: {tablo: "n:sha1"} */
function snapshot(PDO $p, array $tables, array $skip)
{
    $out = [];
    sort($tables);
    foreach ($tables as $t) {
        if (preg_match('/^yp_st[0-9a-f]{6}_/', $t) || in_array($t, $skip, true)) {
            continue;
        }
        $h = hash_init('sha1');
        $n = 0;
        $st = $p->query('SELECT * FROM `' . $t . '`');
        $rows = [];
        while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
            $rows[] = json_encode(array_map(function ($v) {
                return $v === null ? null : (string)$v;
            }, $r), JSON_UNESCAPED_UNICODE);
        }
        sort($rows);
        foreach ($rows as $r) {
            hash_update($h, $r . "\n");
            $n++;
        }
        $out[$t] = $n . ':' . hash_final($h);
    }
    return $out;
}

try {
    $skip = array_filter(explode(',', (string)getenv('YPT_SNAP_SKIP')));
    if ($mode === 'fill') {
        // büyük tablo: yp_audit_log'a N satır (action='bigfill', ~1,5 KB Türkçe + emoji); yedeğin akışla/parça parça yazıldığını sınamak için
        $n = max(1, (int)$arg);
        $p = $dialect === 'sqlite' ? new PDO('sqlite:' . getenv('YPT_SQLITE')) : my_pdo();
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($dialect === 'sqlite') {
            $p->exec('PRAGMA busy_timeout=8000');
        }
        $txt = str_repeat('Türkçe İıĞğŞşÇçÖöÜü 🐉🎉 büyük tablo satırı ', 30);
        $p->beginTransaction();
        $batch = 400;
        for ($i = 0; $i < $n; $i += $batch) {
            $k = min($batch, $n - $i);
            $st = $p->prepare('INSERT INTO yp_audit_log (actor_id, action, entity, entity_id, ip, data, t) VALUES ' . implode(',', array_fill(0, $k, "(NULL,'bigfill','test',?,'',?,?)")));
            $args = [];
            for ($j = 0; $j < $k; $j++) {
                array_push($args, (string)($i + $j), $txt . ($i + $j), 1795000000000 + $i + $j);
            }
            $st->execute($args);
        }
        $p->commit();
        echo strlen($txt) * $n;
        exit(0);
    }
    if ($mode === 'snapshot') {
        if ($dialect === 'sqlite') {
            $p = new PDO('sqlite:' . getenv('YPT_SQLITE'));
            $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $p->exec('PRAGMA busy_timeout=8000');
            $tables = $p->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'yp!_%' ESCAPE '!'")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $p = my_pdo();
            $tables = $p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
        }
        echo json_encode(snapshot($p, $tables, $skip), JSON_PRETTY_PRINT);
        exit(0);
    }
    if ($dialect === 'sqlite') {
        $file = (string)getenv('YPT_SQLITE');
        if ($mode === 'grep') {
            foreach ([$file, $file . '-wal'] as $f) {
                if (is_file($f) && strpos((string)file_get_contents($f), $arg) !== false) {
                    exit(0);
                }
            }
            exit(1);
        }
        if ($mode === 'create' || $mode === 'drop') {
            exit(0);
        }
        $p = new PDO('sqlite:' . $file);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->exec('PRAGMA busy_timeout=8000');
        if ($mode === 'x') {
            $p->exec($arg);
            exit(0);
        }
        $st = $p->query($arg);
        $v = $st ? $st->fetchColumn() : false;
        echo $v === false || $v === null ? '' : $v;
        exit(0);
    }

    // ---------------- MySQL / MariaDB ----------------
    if ($mode === 'create' || $mode === 'drop') {
        $c = my_cfg();
        if (!preg_match('/^yptest[A-Za-z0-9_]{0,50}$/', $c['name'])) {
            fwrite(STDERR, "YPT_MY_NAME geçersiz (yptest… olmalı)\n");
            exit(2);
        }
        $p = my_pdo(false);
        if ($mode === 'create') {
            // sunucu varsayılanı (latin1) ile açılır: canlı hostingdeki gibi; uygulama utf8mb4'e çevirir
            $p->exec('DROP DATABASE IF EXISTS `' . $c['name'] . '`');
            $p->exec('CREATE DATABASE `' . $c['name'] . '`');
        } else {
            $p->exec('DROP DATABASE IF EXISTS `' . $c['name'] . '`');
        }
        exit(0);
    }
    $p = my_pdo();
    if ($mode === 'grep') {
        foreach ($p->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $st = $p->query('SELECT * FROM `' . $t . '`');
            while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
                foreach ($r as $v) {
                    if ($v !== null && strpos((string)$v, $arg) !== false) {
                        exit(0);
                    }
                }
            }
        }
        exit(1);
    }
    $sql = to_mysql($arg);
    if (getenv('YPT_SQ_DEBUG') === '1') {
        fwrite(STDERR, "SQ: $sql\n");
    }
    if ($mode === 'x') {
        $p->exec($sql);
        exit(0);
    }
    $st = $p->query($sql);
    $v = $st && $st->columnCount() > 0 ? $st->fetchColumn() : false;
    echo norm_val($v, $arg);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'sq hata: ' . $e->getMessage() . "\n  SQL: " . ($dialect === 'mysql' && isset($sql) ? $sql : $arg) . "\n");
    exit(1);
}
