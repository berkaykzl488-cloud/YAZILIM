<?php
namespace YP\Admin;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use PDO;
use PDOException;
use YP\Db;
use YP\Growth\Ads;
use YP\Log;
use YP\Money\InsufficientFunds;
use YP\Money\Ledger;
use YP\Money\Withdraw;
use YP\Schema;
use YP\Store;

/**
 * Sistem öz-sınaması (PLAN §5 P8): canlı veritabanında, GEÇİCİ bir tablo önekiyle (ör. yp_st3fa9c1_) çalışır.
 *   - Gerçek tablolara YAZMAZ: tüm yazmalar önekli geçici tablolara yapılır; gerçek tablolar yalnız information_schema
 *     üzerinden okunur (karakter seti, şema farkı). Sonuçlar storage/log'a yazılır (audit_log'a değil).
 *   - Adımlar ayrı isteklerde çalışır (paylaşımlı hosting süre sınırı): schema → charset → parity → locks → backup → cleanup.
 *     Her adım birkaç saniye sürer; istemci sırayla çağırır, hata olsa da cleanup çağrılır.
 *   - Eşzamanlılık denetimleri ikinci bir veritabanı bağlantısıyla (ve mysqli varsa eşzamansız sorguyla) sıralı kilit
 *     senaryoları olarak yapılır: kilit beklemesi, SKIP LOCKED, kilitten sonra okuma (READ COMMITTED), boşluksuz belge
 *     numarası, çift harcama, kilitlenme (deadlock) algılama. SQLite'ta bu adım atlanır.
 * Uçlar: GET admin/selftest, POST admin/selftest/run {step, id} (yalnız yönetici + CSRF + hız sınırı) — app/routes/94_selftest.php
 */
final class SelfTest
{
    const STEPS = [
        'schema' => 'Geçici tablolar ve şema',
        'charset' => 'Türkçe karakter ve emoji',
        'parity' => 'SQL davranışı (SQLite ile aynı sonuç)',
        'locks' => 'Eşzamanlılık ve kilitler',
        'backup' => 'Yedek → silme → geri yükleme',
        'cleanup' => 'Temizlik',
    ];
    const TTL_MS = 3600000;
    const TR = 'Iıİi Ğğ Şş Çç Öö Üü Ââ — “tırnak” ‘tek’ \\ ters bölü %_ 🐉🎉👍🏽 𝕐';
    const BIG_ROWS = 1500;

    /* ================= ortam ================= */

    private static function row($label, $value, $st, $hint = '')
    {
        return ['label' => $label, 'value' => (string)$value, 'st' => $st, 'hint' => $hint];
    }

    private static function iniBytes($v)
    {
        $v = trim((string)$v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (float)$v;
        $u = strtolower(substr($v, -1));
        return (int)($u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n)));
    }

    private static function one(Db $db, $sql)
    {
        try {
            $v = $db->pdo->query($sql)->fetchColumn();
            return $v === false || $v === null ? '' : (string)$v;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Ortam bilgisi: [['label','value','st'=>ok|warn|bad|info,'hint'], …] */
    public static function env(Db $db)
    {
        $out = [];
        $php = PHP_VERSION;
        $out[] = self::row('PHP sürümü', $php, version_compare($php, '8.1.0', '>=') ? 'ok' : 'bad', 'cPanel › MultiPHP Manager’dan PHP 8.1–8.4 seçin.');
        $ext = function ($label, $ok, $req, $hint) use (&$out) {
            $out[] = self::row($label, $ok ? 'var' : 'yok', $ok ? 'ok' : ($req ? 'bad' : 'warn'), $ok ? '' : $hint);
        };
        $ext('pdo_mysql eklentisi', extension_loaded('pdo_mysql'), $db->dialect === 'mysql', 'cPanel › Select PHP Version › Extensions: pdo_mysql');
        $ext('sodium / openssl (şifreleme)', function_exists('sodium_crypto_secretbox') || extension_loaded('openssl'), true, 'PHP sodium eklentisini açın.');
        $ext('curl eklentisi', function_exists('curl_init'), true, 'PHP curl eklentisini açın.');
        $ext('mbstring eklentisi', function_exists('mb_strtolower'), true, 'PHP mbstring eklentisini açın.');
        $ext('gd ya da imagick (görsel küçültme)', extension_loaded('gd') || extension_loaded('imagick'), false, 'PHP gd eklentisini açın.');
        $ext('zlib (gzip yedek)', function_exists('gzopen'), true, 'PHP zlib eklentisini açın.');
        $ext('zip eklentisi', class_exists('ZipArchive'), false, 'PHP zip eklentisini açın.');
        $ext('mysqli (öz-sınamada eşzamansız kilit denemesi; zorunlu değil)', extension_loaded('mysqli'), false, 'Zorunlu değil; açılırsa kilitlenme (deadlock) denemesi de yapılır.');
        $si = $db->serverInfo();
        $out[] = self::row('Veritabanı', ($db->dialect === 'mysql' ? 'MySQL/MariaDB ' : 'SQLite ') . $db->version, 'info');
        if ($db->dialect === 'mysql') {
            $dbcs = self::one($db, 'SELECT @@character_set_database') . ' / ' . self::one($db, 'SELECT @@collation_database');
            $out[] = self::row('Veritabanı karakter seti', $dbcs, stripos($dbcs, 'utf8mb4') === 0 ? 'ok' : 'warn',
                'Tablolar yine utf8mb4 açılır; phpMyAdmin › İşlemler › Harmanlama: utf8mb4_unicode_ci yapılması önerilir.');
            $srv = self::one($db, 'SELECT @@character_set_server');
            $out[] = self::row('Sunucu varsayılan karakter seti', $srv, $srv === 'utf8mb4' ? 'ok' : 'info', 'latin1 olması sorun değil: bağlantı ve tüm tablolar utf8mb4 kullanır.');
            $conn = self::one($db, 'SELECT @@character_set_connection') . ' / ' . self::one($db, 'SELECT @@character_set_client') . ' / ' . self::one($db, 'SELECT @@character_set_results');
            $out[] = self::row('Bağlantı karakter seti (bağlantı / istemci / sonuç)', $conn, $conn === 'utf8mb4 / utf8mb4 / utf8mb4' ? 'ok' : 'bad', 'SET NAMES utf8mb4 çalışmamış.');
            $sm = self::one($db, 'SELECT @@SESSION.sql_mode');
            $out[] = self::row('sql_mode (uygulama oturumu)', $sm, stripos($sm, 'STRICT_ALL_TABLES') !== false ? 'ok' : 'warn');
            $out[] = self::row('sql_mode (sunucu varsayılanı)', self::one($db, 'SELECT @@GLOBAL.sql_mode'), 'info');
            $out[] = self::row('İşlem yalıtımı (oturum)', $db->isolation, $db->isolation === 'READ-COMMITTED' ? 'ok' : 'warn',
                'İkili günlük STATEMENT kipinde; READ COMMITTED açılamadı. Hosting firmasından binlog_format=MIXED isteyin.');
            $out[] = self::row('SKIP LOCKED (EP kodu satışı)', $si['skip_locked'] ? 'destekleniyor' : 'yok (FOR UPDATE kullanılır)', $si['skip_locked'] ? 'ok' : 'warn');
            $out[] = self::row('Saat dilimi (oturum)', self::one($db, 'SELECT @@SESSION.time_zone'), 'info');
            $mp = (int)self::one($db, 'SELECT @@max_allowed_packet');
            $out[] = self::row('max_allowed_packet', round($mp / 1048576, 1) . ' MB', $mp >= 4194304 ? 'ok' : 'warn', 'Yedek satırları en çok ~1 MB; 4 MB ve üstü önerilir.');
            $out[] = self::row('İkili günlük (binlog)', self::one($db, 'SELECT @@log_bin') === '1' ? 'açık (' . self::one($db, 'SELECT @@binlog_format') . ')' : 'kapalı', 'info');
            // gerçek tabloların karakter seti (yalnız okunur)
            $like = \YP\Text::likeEscape($db->prefix) . '%';
            $bad = [];
            foreach ($db->all("SELECT TABLE_NAME AS t, TABLE_COLLATION AS c, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'", [$like]) as $r) {
                if (self::isTempTable($db, $r['t'])) {
                    continue;
                }
                if (stripos((string)$r['c'], 'utf8mb4') !== 0 || strcasecmp((string)$r['e'], 'InnoDB') !== 0) {
                    $bad[] = $r['t'] . ' (' . $r['c'] . ', ' . $r['e'] . ')';
                }
            }
            $cols = [];
            foreach ($db->all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, CHARACTER_SET_NAME AS cs FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'
                AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME<>'utf8mb4'", [$like]) as $r) {
                if (!self::isTempTable($db, $r['t'])) {
                    $cols[] = $r['t'] . '.' . $r['c'] . ' (' . $r['cs'] . ')';
                }
            }
            $out[] = self::row('Tablolar InnoDB + utf8mb4', $bad ? implode(', ', array_slice($bad, 0, 8)) : 'tümü uygun', $bad ? 'bad' : 'ok',
                'Bu tablolarda emoji/Türkçe karakter bozulabilir. Yedek alıp phpMyAdmin’de ALTER TABLE … CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci çalıştırın (destekle).');
            $out[] = self::row('Metin sütunları utf8mb4', $cols ? implode(', ', array_slice($cols, 0, 8)) . (count($cols) > 8 ? ' …' : '') : 'tümü uygun', $cols ? 'bad' : 'ok',
                'Yukarıdaki gibi CONVERT TO CHARACTER SET utf8mb4 ile düzeltilir.');
        }
        $lim = function ($k) {
            return (string)ini_get($k);
        };
        $small = false;
        foreach (['upload_max_filesize', 'post_max_size'] as $k) {
            $b = self::iniBytes($lim($k));
            $small = $small || ($b > 0 && $b < 33554432);
        }
        $out[] = self::row('Yükleme sınırı (upload_max_filesize / post_max_size)', $lim('upload_max_filesize') . ' / ' . $lim('post_max_size'),
            $small ? 'warn' : 'ok', 'Teslim videoları için en az 64M önerilir (cPanel › MultiPHP INI Editor).');
        $mem = self::iniBytes($lim('memory_limit'));
        $out[] = self::row('memory_limit', $lim('memory_limit'), $mem < 0 || $mem >= 134217728 ? 'ok' : 'warn', '128M ve üstü önerilir.');
        $met = (int)ini_get('max_execution_time');
        $out[] = self::row('max_execution_time', $met === 0 ? 'sınırsız' : $met . ' sn', $met === 0 || $met >= 30 ? 'ok' : 'warn', 'En az 30 sn önerilir (yedek ve güncelleme).');
        $cl = GoLive::cronLast();
        $age = $cl ? yp_now_ms() - $cl : null;
        $out[] = self::row('Cron son çalışma', $cl ? GoLive::ago($cl) : 'hiç çalışmadı', $cl && $age < GoLive::CRON_FRESH_MS ? 'ok' : 'warn',
            'cPanel › Cron Jobs’a 5 dakikada bir app/cron.php ekleyin (Yönetim › Yayına alma).');
        $out[] = self::row('Güvenli bağlantı (HTTPS)', yp_is_https() ? 'açık' : 'kapalı', yp_is_https() ? 'ok' : 'warn', 'cPanel › SSL/TLS Status › AutoSSL.');
        $free = @disk_free_space(YP_STORAGE);
        $out[] = self::row('storage/ boş alan', $free === false ? '?' : round($free / 1073741824, 1) . ' GB', $free === false || $free > 536870912 ? 'ok' : 'warn', 'Yedekler için en az 0,5 GB önerilir.');
        $out[] = self::row('storage/ yazılabilir', is_writable(YP_STORAGE) ? 'evet' : 'hayır', is_writable(YP_STORAGE) ? 'ok' : 'bad');
        $out[] = self::row('Uygulama sürümü', YP_APP_VERSION, 'info');
        return $out;
    }

    /* ================= çalıştırma ================= */

    public static function prefixFor(Db $db, $id)
    {
        return $db->prefix . 'st' . $id . '_';
    }

    /** Bu adın bir öz-sınama geçici tablosu olup olmadığı (gerçek tablo adlarında "st" + 6 onaltılık + "_" yoktur) */
    public static function isTempTable(Db $db, $name)
    {
        return (bool)preg_match('/^' . preg_quote($db->prefix, '/') . 'st[0-9a-f]{6}_[a-z][a-z0-9_]*$/', (string)$name);
    }

    private static function dir()
    {
        $d = YP_STORAGE . '/cache/selftest';
        yp_ensure_dir($d);
        return $d;
    }

    private static function tableNames(Db $db)
    {
        if ($db->dialect === 'mysql') {
            return $db->pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        }
        return $db->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Geçici önekli tabloları siler (yalnız isTempTable eşleşenler; $id verilirse yalnız o çalıştırmanınkiler). Dönüş: silinen sayı */
    public static function dropTemp(Db $db, $id = null)
    {
        $want = $id === null ? null : self::prefixFor($db, $id);
        $names = array_values(array_filter(self::tableNames($db), function ($t) use ($db, $want) {
            return self::isTempTable($db, $t) && ($want === null || strncmp($t, $want, strlen($want)) === 0);
        }));
        if (!$names) {
            return 0;
        }
        $my = $db->dialect === 'mysql';
        $db->pdo->exec($my ? 'SET FOREIGN_KEY_CHECKS=0' : 'PRAGMA foreign_keys=OFF');
        try {
            foreach ($names as $t) {
                Db::checkIdent($t);
                $db->pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
            }
        } finally {
            $db->pdo->exec($my ? 'SET FOREIGN_KEY_CHECKS=1' : 'PRAGMA foreign_keys=ON');
        }
        return count($names);
    }

    /** Yeni çalıştırma: eski artıkları temizler, kimlik üretir */
    public static function start(Db $db, $userId)
    {
        $old = 0;
        foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
            $j = json_decode((string)@file_get_contents($f), true);
            if (!is_array($j) || yp_now_ms() - (int)$j['t'] > self::TTL_MS) {
                $old += self::dropTemp($db, basename($f, '.json'));
                @unlink($f);
                @unlink(self::dir() . '/' . basename($f, '.json') . '.sql.gz');
            }
        }
        $id = bin2hex(random_bytes(3));
        yp_write_atomic(self::dir() . '/' . $id . '.json', json_encode(['t' => yp_now_ms(), 'u' => (int)$userId]));
        return ['id' => $id, 'prefix' => self::prefixFor($db, $id), 'steps' => self::STEPS, 'cleaned' => $old];
    }

    /** Çalıştırma kimliği geçerli mi (biçim + işaret dosyası + süre) */
    public static function valid($id)
    {
        if (!is_string($id) || !preg_match('/^[0-9a-f]{6}$/', $id)) {
            return false;
        }
        $j = json_decode((string)@file_get_contents(self::dir() . '/' . $id . '.json'), true);
        return is_array($j) && yp_now_ms() - (int)$j['t'] <= self::TTL_MS;
    }

    private static function tmp(Db $db, $id)
    {
        $t = new Db($db->pdo, $db->dialect, self::prefixFor($db, $id));
        return $t;
    }

    /** Bir adımı çalıştırır. Dönüş: ['step', 'title', 'checks' => [['n','ok'(true|false|null=atlandı),'d']], 'ok', 'ms'] */
    public static function step(Db $db, $id, $step)
    {
        if (!isset(self::STEPS[$step])) {
            throw new \InvalidArgumentException('adım');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(90);
        }
        $t0 = microtime(true);
        $checks = [];
        $add = function ($n, $ok, $d = '') use (&$checks) {
            $checks[] = ['n' => $n, 'ok' => $ok, 'd' => (string)$d];
        };
        try {
            if ($step === 'cleanup') {
                $n = self::dropTemp($db, $id);
                @unlink(self::dir() . '/' . $id . '.sql.gz');
                @unlink(self::dir() . '/' . $id . '.json');
                $left = array_values(array_filter(self::tableNames($db), function ($t) use ($db, $id) {
                    return strncmp($t, self::prefixFor($db, $id), strlen(self::prefixFor($db, $id))) === 0;
                }));
                $add('Geçici tablolar silindi (' . $n . ')', !$left, $left ? implode(', ', $left) : '');
            } else {
                $tmp = self::tmp($db, $id);
                $fn = 'step' . ucfirst($step);
                self::$fn($db, $tmp, $id, $add);
            }
        } catch (\Throwable $e) {
            $add('Beklenmeyen hata', false, get_class($e) . ': ' . yp_str($e->getMessage(), 300));
        }
        $ok = true;
        foreach ($checks as $c) {
            if ($c['ok'] === false) {
                $ok = false;
            }
        }
        $ms = (int)round((microtime(true) - $t0) * 1000);
        Log::write($ok ? 'bilgi' : 'hata', 'Öz-sınama ' . $step . ': ' . ($ok ? 'geçti' : 'BAŞARISIZ'), ['id' => $id, 'ms' => $ms,
            'hata' => array_values(array_map(function ($c) {
                return $c['n'] . ($c['d'] !== '' ? ': ' . $c['d'] : '');
            }, array_filter($checks, function ($c) {
                return $c['ok'] === false;
            })))]);
        return ['step' => $step, 'title' => self::STEPS[$step], 'checks' => $checks, 'ok' => $ok, 'ms' => $ms];
    }

    /* ---------------- 1. şema ---------------- */

    private static function colInfo(Db $db, $table)
    {
        $out = [];
        if ($db->dialect !== 'mysql') {
            foreach ($db->pdo->query('PRAGMA table_info(`' . $table . '`)')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[strtolower($r['name'])] = ['type' => strtoupper((string)$r['type']), 'null' => (int)$r['notnull'] ? 'NO' : 'YES', 'def' => $r['dflt_value'], 'cs' => null];
            }
            return $out;
        }
        foreach ($db->all('SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t, IS_NULLABLE AS n, COLUMN_DEFAULT AS d, CHARACTER_SET_NAME AS cs, COLLATION_NAME AS co
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table]) as $r) {
            $out[strtolower($r['c'])] = ['type' => strtolower((string)$r['t']), 'null' => $r['n'], 'def' => $r['d'], 'cs' => $r['cs'], 'co' => $r['co']];
        }
        return $out;
    }

    private static function stepSchema(Db $db, Db $tmp, $id, callable $add)
    {
        self::dropTemp($db, $id);
        $schema = Schema::load();
        $t0 = microtime(true);
        Schema::sync($tmp, $schema);
        $n = 0;
        foreach (array_keys($schema) as $t) {
            if ($tmp->tableExists($t)) {
                $n++;
            }
        }
        $add('Şema geçici önekle kuruldu: ' . $n . '/' . count($schema) . ' tablo (' . (int)round((microtime(true) - $t0) * 1000) . ' ms)', $n === count($schema), $tmp->prefix);
        $add('Gerçek tablolara dokunulmadı (geçici önek: ' . $tmp->prefix . ')', strpos($tmp->prefix, 'st' . $id . '_') !== false && $tmp->prefix !== $db->prefix);
        if ($db->dialect === 'mysql') {
            $like = \YP\Text::likeEscape($tmp->prefix) . '%';
            $badT = array_column($db->all("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'
                AND (TABLE_COLLATION<>'utf8mb4_unicode_ci' OR ENGINE<>'InnoDB')", [$like]), 't');
            $add('Yeni tablolar InnoDB + utf8mb4_unicode_ci (sunucu varsayılanı ' . self::one($db, 'SELECT @@character_set_server') . ')', !$badT, implode(', ', $badT));
            $badC = $db->all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, CHARACTER_SET_NAME AS cs FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'
                AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME<>'utf8mb4'", [$like]);
            $add('Yeni metin sütunları utf8mb4', !$badC, implode(', ', array_map(function ($r) {
                return $r['t'] . '.' . $r['c'] . '=' . $r['cs'];
            }, $badC)));
        }
        // canlı tablolar ↔ güncel şema (yalnız okunur): eksik tablo/sütun, farklı tür (eski sürümden kalma)
        $miss = [];
        $diff = [];
        foreach (array_keys($schema) as $t) {
            if (!$db->tableExists($t)) {
                $miss[] = $db->prefix . $t;
                continue;
            }
            $want = self::colInfo($db, $tmp->prefix . $t);
            $have = self::colInfo($db, $db->prefix . $t);
            foreach ($want as $c => $w) {
                if (!isset($have[$c])) {
                    $miss[] = $db->prefix . $t . '.' . $c;
                } elseif ($db->dialect === 'mysql' && ($have[$c]['type'] !== $w['type'] || $have[$c]['null'] !== $w['null'] || (string)$have[$c]['co'] !== (string)$w['co'])) {
                    $diff[] = $db->prefix . $t . '.' . $c . ' (' . $have[$c]['type'] . ($have[$c]['co'] ? ' ' . $have[$c]['co'] : '') . ' ≠ ' . $w['type'] . ($w['co'] ? ' ' . $w['co'] : '') . ')';
                }
            }
        }
        $add('Canlı veritabanında eksik tablo/sütun yok', !$miss, implode(', ', array_slice($miss, 0, 10)) . ($miss ? ' — Yönetim › Yedek & bakım › Güncellemeleri uygula' : ''));
        $add('Canlı sütun türleri güncel şemayla aynı', $diff ? null : true, $diff ? 'Uyarı (çalışmayı engellemez): ' . implode(', ', array_slice($diff, 0, 8)) . (count($diff) > 8 ? ' …' : '') : '');
    }

    /* ---------------- 2. karakter seti ---------------- */

    private static function seedUser(Db $tmp, $name, $extra = [])
    {
        $now = yp_now_ms();
        $id = $tmp->insert('users', array_merge(['name' => $name, 'name_norm' => \YP\Text::fold($name), 'email' => strtolower($name) . '@ornek.test', 'tel' => '',
            'ad' => 'Test', 'soyad' => 'Üye', 'pass_hash' => '!', 'role' => 'member', 'status' => 'active', 'joined_at' => $now, 'created_at' => $now,
            'ref_code' => \YP\Text::refCode($name)], $extra));
        $tmp->insert('wallets', ['user_id' => $id, 'cash' => 0, 'credit' => 0, 'updated_at' => $now]);
        return $id;
    }

    private static function stepCharset(Db $db, Db $tmp, $id, callable $add)
    {
        $s = self::TR;
        $uid = self::seedUser($tmp, 'Çağrı_Işık', ['ad' => 'İlkay Şükrü', 'soyad' => 'Öğütçü 🐉']);
        $u = $tmp->one('SELECT name, ad, soyad FROM {users} WHERE id=?', [$uid]);
        $add('VARCHAR: Türkçe ad/soyad ve emoji aynen geri okundu', $u && $u['name'] === 'Çağrı_Işık' && $u['ad'] === 'İlkay Şükrü' && $u['soyad'] === 'Öğütçü 🐉',
            $u ? $u['name'] . ' / ' . $u['ad'] . ' / ' . $u['soyad'] : 'satır yok');
        $tmp->insert('settings', ['k' => 'st_tr', 'v' => json_encode(['x' => $s], JSON_UNESCAPED_UNICODE), 'secret' => 0, 'updated_at' => yp_now_ms()]);
        $back = json_decode((string)$tmp->val("SELECT v FROM {settings} WHERE k='st_tr'"), true);
        $add('MEDIUMTEXT: JSON içinde Türkçe + emoji (4 bayt) bozulmadı', is_array($back) && $back['x'] === $s, is_array($back) ? $back['x'] : 'okunamadı');
        $nid = $tmp->insert('notifications', ['user_id' => $uid, 'x' => $s, 'link' => '', 'ev' => 'st', 't' => yp_now_ms()]);
        $len = $tmp->one('SELECT x, ' . ($db->dialect === 'mysql' ? 'CHAR_LENGTH(x) AS c, LENGTH(x) AS b' : 'LENGTH(x) AS c, LENGTH(CAST(x AS BLOB)) AS b') . ' FROM {notifications} WHERE id=?', [$nid]);
        $add('TEXT: karakter / bayt uzunluğu (' . (int)$len['c'] . ' / ' . (int)$len['b'] . ')', $len['x'] === $s && (int)$len['c'] === mb_strlen($s, 'UTF-8') && (int)$len['b'] === strlen($s));
        $lk = (int)$tmp->val("SELECT COUNT(*) FROM {notifications} WHERE x LIKE ? ESCAPE '!'", ['%' . \YP\Text::likeEscape('%_ 🐉') . '%']);
        $add('LIKE … ESCAPE \'!\': % ve _ düz karakter olarak aranır, emoji eşleşir', $lk === 1);
        if ($db->dialect === 'mysql') {
            $c = self::one($db, 'SELECT @@character_set_connection') . '/' . self::one($db, 'SELECT @@collation_connection');
            $add('Bağlantı utf8mb4 (SET NAMES)', strpos($c, 'utf8mb4/') === 0, $c);
            $hex = self::one($db, "SELECT HEX(CONVERT('🐉' USING utf8mb4))");
            $add('Sunucuya giden emoji 4 bayt (F09F9089)', strtoupper($hex) === 'F09F9089', $hex);
            // e-posta benzersizliği büyük/küçük harf duyarsız (utf8mb4_unicode_ci): uygulama e-postayı zaten küçük harfe çevirir
            $dup = false;
            try {
                self::seedUser($tmp, 'Ikinci', ['email' => 'ali.veli@ornek.test', 'name_norm' => 'ikinci']);
                self::seedUser($tmp, 'Ucuncu', ['email' => 'Ali.Veli@ornek.test', 'name_norm' => 'ucuncu']);
            } catch (PDOException $e) {
                $dup = $tmp->isDuplicate($e);
            }
            $add('Benzersiz e-posta büyük/küçük harf duyarsız (utf8mb4_unicode_ci)', $dup ? true : null, $dup ? '' : 'Uyarı: harmanlama büyük/küçük harf duyarlı');
        }
        $f = \YP\Text::fold('İSMAİL Işıl');
        $add('Türkçe katlama (kullanıcı adı benzersizliği): İSMAİL Işıl → ' . $f, $f === 'ismail isil');
    }

    /* ---------------- 3. SQL davranışı ---------------- */

    private static function throwsPdo(callable $fn)
    {
        try {
            $fn();
        } catch (PDOException $e) {
            return $e;
        }
        return null;
    }

    private static function stepParity(Db $db, Db $tmp, $id, callable $add)
    {
        $uid = self::seedUser($tmp, 'Parite_' . $id);
        $big = 9007199254740993; // 2^53 + 1: float'a çevrilirse bozulur
        $tmp->insert('journal', ['kind' => 'duzeltme', 'ref_type' => '', 'ref_id' => '', 'user_id' => $uid, 'amount' => $big, 'memo' => '', 't' => 1795882817123]);
        $r = $tmp->one('SELECT amount, t FROM {journal} WHERE user_id=?', [$uid]);
        $add('BIGINT kuruş (2^53+1) ve ms zaman damgası tam sayı olarak geri okundu', (string)$r['amount'] === (string)$big && (string)$r['t'] === '1795882817123',
            $r['amount'] . ' / ' . $r['t']);
        $sum = $tmp->val('SELECT SUM(amount) FROM {journal} WHERE user_id=?', [$uid]);
        $add('SUM(BIGINT) kesin (ondalık/float değil)', (string)$sum === (string)$big, (string)$sum);
        for ($i = 1; $i <= 5; $i++) {
            $tmp->insert('points_log', ['user_id' => $uid, 'delta' => $i, 'reason' => 'p' . $i, 't' => $i]);
        }
        $rows = $tmp->all('SELECT delta FROM {points_log} WHERE user_id=? ORDER BY id LIMIT ? OFFSET ?', [$uid, 2, 1]);
        $add('LIMIT ? OFFSET ? bağlı tam sayı parametresiyle', array_map('intval', array_column($rows, 'delta')) === [2, 3]);
        $e = self::throwsPdo(function () use ($tmp, $uid) {
            $tmp->update('users', ['ad' => str_repeat('ş', 61)], 'id=?', [$uid]);
        });
        $add('Katı kip: sütuna sığmayan metin sessizce kesilmez, reddedilir', $db->dialect !== 'mysql' ? null : $e !== null, $db->dialect !== 'mysql' ? 'SQLite: uzunluk sınırı yok (uygulama yp_str ile keser)' : ($e ? '' : 'kesildi!'));
        $e = self::throwsPdo(function () use ($tmp, $uid) {
            $tmp->update('users', ['role' => 'tanri'], 'id=?', [$uid]);
        });
        $add('Geçersiz ENUM değeri reddedilir', $e !== null);
        $e = self::throwsPdo(function () use ($tmp) {
            $tmp->insert('journal', ['kind' => 'x', 't' => 1, 'amount' => null]);
        });
        $add('NOT NULL sütuna NULL reddedilir', $e !== null);
        // UPDATE SET sırası: MySQL soldan sağa atar; uygulamadaki ifade (Orders::buy) iki lehçede de doğru sonuç vermeli
        $sid = $tmp->insert('servers', ['name' => 'Öz-sınama', 'slug' => 'oz-sinama-' . $id, 'sec' => 'tr', 'added_at' => 1]);
        $lid = $tmp->insert('listings', ['seller_id' => $uid, 'server_id' => $sid, 'title' => 'Stok 2', 'title_norm' => 'stok 2', 'cat' => 'yang', 'price' => 100, 'stock' => 2,
            'status' => 'aktif', 'bump_at' => 1, 'created_at' => 1, 'updated_at' => 1]);
        $tmp->exec("UPDATE {listings} SET status=CASE WHEN stock-?<=0 THEN 'satildi' ELSE status END, stock=stock-?, updated_at=? WHERE id=? AND stock>=? AND status='aktif'", [1, 1, 2, $lid, 1]);
        $l = $tmp->one('SELECT stock, status FROM {listings} WHERE id=?', [$lid]);
        $add('Stok 2 → 1: ilan satışta kalır (UPDATE atama sırası)', (int)$l['stock'] === 1 && $l['status'] === 'aktif', $l['stock'] . '/' . $l['status']);
        $tmp->exec("UPDATE {listings} SET status=CASE WHEN stock-?<=0 THEN 'satildi' ELSE status END, stock=stock-?, updated_at=? WHERE id=? AND stock>=? AND status='aktif'", [1, 1, 3, $lid, 1]);
        $l = $tmp->one('SELECT stock, status FROM {listings} WHERE id=?', [$lid]);
        $add('Stok 1 → 0: ilan "satıldı" olur', (int)$l['stock'] === 0 && $l['status'] === 'satildi', $l['stock'] . '/' . $l['status']);
        $n = $tmp->exec("UPDATE {listings} SET status=CASE WHEN stock-?<=0 THEN 'satildi' ELSE status END, stock=stock-?, updated_at=? WHERE id=? AND stock>=? AND status='aktif'", [1, 1, 4, $lid, 1]);
        $add('Stok 0: koşullu UPDATE 0 satır (eksi stok yok)', $n === 0);
        $tmp->upsert('settings', ['k' => 'st_up', 'v' => '1', 'secret' => 0, 'updated_at' => 1], ['k']);
        $tmp->upsert('settings', ['k' => 'st_up', 'v' => '2', 'secret' => 0, 'updated_at' => 2], ['k']);
        $add('Ekle-ya-da-güncelle (ON DUPLICATE KEY / ON CONFLICT)', $tmp->val("SELECT v FROM {settings} WHERE k='st_up'") === '2' && (int)$tmp->val("SELECT COUNT(*) FROM {settings} WHERE k='st_up'") === 1);
        $add('INSERT IGNORE: ilk true, tekrar false', $tmp->insertIgnore('cron_runs', ['task' => 'st']) === true && $tmp->insertIgnore('cron_runs', ['task' => 'st']) === false);
        $e = self::throwsPdo(function () use ($tmp) {
            $tmp->insert('cron_runs', ['task' => 'st']);
        });
        $add('Benzersiz anahtar ihlali tanınır (isDuplicate)', $e !== null && $tmp->isDuplicate($e));
        $g = $tmp->all('SELECT user_id, SUM(delta) AS s, COUNT(*) AS c FROM {points_log} GROUP BY user_id');
        $add('GROUP BY + SUM/COUNT', count($g) === 1 && (int)$g[0]['s'] === 15 && (int)$g[0]['c'] === 5);
        // defter: çift taraflı kayıt + eksi bakiye engeli + tutarlılık denetimi (geçici tablolarda)
        $tmp->tx(function (Db $t) use ($uid) {
            Ledger::post($t, 'bonus', ['user' => $uid, 'amount' => 15000], [[Ledger::cash($uid), 15000, 'Öz-sınama'], ['EXP:bonus', -15000]]);
        });
        $e = null;
        try {
            $tmp->tx(function (Db $t) use ($uid) {
                Ledger::post($t, 'duzeltme', [], [[Ledger::cash($uid), -15001], ['ADJ', 15001]]);
            });
        } catch (InsufficientFunds $x) {
            $e = $x;
        }
        $w = Ledger::wallet($tmp, $uid);
        $add('Defter: eksi bakiye reddedildi, cüzdan değişmedi (150,00 TL)', $e !== null && $w['cash'] === 15000);
        $tmp->exec('DELETE FROM {journal} WHERE user_id=? AND kind=?', [$uid, 'duzeltme']); // yukarıdaki BIGINT deneme satırı (satırsız kayıt)
        $c = Ledger::check($tmp);
        $add('Defter tutarlılık denetimi (Ledger::check)', $c['ok'], implode('; ', $c['errors']));
    }

    /* ---------------- 4. eşzamanlılık ---------------- */

    /** Aynı veritabanına ikinci bağlantı (ayrı oturum = ayrı işlem), geçici önekle */
    private static function second(Db $db, $prefix)
    {
        $cfg = Store::dbConfig();
        if (!$cfg) {
            throw new \RuntimeException('Veritabanı ayarı okunamadı.');
        }
        $cfg['prefix'] = $prefix;
        return Db::connect($cfg);
    }

    private static function lockWait(Db $b, $sql, array $p = [])
    {
        $t0 = microtime(true);
        try {
            $b->q($sql, $p)->fetchAll();
            return [false, (int)round((microtime(true) - $t0) * 1000), null];
        } catch (PDOException $e) {
            $code = is_array($e->errorInfo) && isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
            return [in_array($code, [1205, 3572], true), (int)round((microtime(true) - $t0) * 1000), $code];
        }
    }

    private static function stepLocks(Db $db, Db $tmp, $id, callable $add)
    {
        if ($db->dialect !== 'mysql') {
            $add('SQLite: tek yazıcı (BEGIN IMMEDIATE) — kilit denemeleri yalnız MySQL/MariaDB’de', null);
            return;
        }
        $a = $tmp;
        $b = self::second($db, $tmp->prefix);
        $b->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        $add('İkinci bağlantı açıldı (yalıtım: ' . $a->isolation . ' / ' . $b->isolation . ')', $a->isolation === 'READ-COMMITTED' && $b->isolation === 'READ-COMMITTED' ? true : null,
            $a->isolation === 'READ-COMMITTED' ? '' : 'Uyarı: REPEATABLE READ — kilitten önce okunan anlık görüntü');
        $cleanup = function () use ($a, $b) {
            foreach ([$a, $b] as $x) {
                try {
                    if ($x->pdo->inTransaction()) {
                        $x->pdo->rollBack();
                    }
                } catch (\Throwable $e) {
                }
            }
        };
        try {
            // a) satır kilidi bekletir
            $a->insertIgnore('ad_slots', ['type' => 'altbanner', 'cap' => 1, 'updated_at' => 1]);
            $a->pdo->beginTransaction();
            Ads::lockSlot($a, 'altbanner', 1);
            $b->pdo->beginTransaction();
            list($waited, $ms) = self::lockWait($b, 'SELECT type FROM {ad_slots} WHERE type=? FOR UPDATE', ['altbanner']);
            $b->pdo->rollBack();
            $add('FOR UPDATE: ikinci işlem kilidi bekler (' . $ms . ' ms sonra zaman aşımı)', $waited, $waited ? '' : 'beklemeden geçti!');
            // b) kilitten SONRA okunan doluluk, az önce işlenmiş rezervasyonu görür (çift rezervasyon olmaz)
            $day = Ads::dayStart(1796000000000);
            // B, uygulamadaki gibi Db::tx içinde: önce düz bir okuma (REPEATABLE READ'de anlık görüntü burada alınırdı), sonra A
            // rezervasyonu işler, sonra B alan kilidini alıp doluluğu denetler (Ads::clash → booked, gerekirse Db::freshRead)
            list($before, $after, $clash) = $b->tx(function (Db $x) use ($a, $day) {
                $before = (int)$x->val("SELECT COUNT(*) FROM {ads} WHERE type=? AND status<>'red' AND active=1 AND start_at<? AND until_at>?", ['altbanner', $day + Ads::D, $day]);
                $a->insert('ads', ['owner_id' => null, 'type' => 'altbanner', 'start_at' => $day, 'until_at' => $day + Ads::D, 'status' => 'onay', 'created_at' => 1]);
                $a->pdo->commit();
                Ads::lockSlot($x, 'altbanner', 1);
                return [$before, Ads::booked($x, 'altbanner', $day), Ads::clash($x, 'altbanner', $day, 1, 1)];
            });
            $add('Reklam alanı: kilitten sonra doluluk güncel (önce ' . $before . ', sonra ' . $after . ') → ikinci rezervasyon "dolu"', $before === 0 && $after === 1 && $clash === $day);
            // c) SKIP LOCKED: kilitli EP kodu atlanır, ikinci alıcı bir sonrakini alır
            $pid = $a->insert('ep_products', ['ep' => 100, 'price' => 1000, 'created_at' => 1]);
            foreach ([1, 2] as $i) {
                $a->insert('ep_codes', ['product_id' => $pid, 'code_enc' => 'x', 'code_hash' => hash('sha256', $id . 'kod' . $i), 'status' => 'stok', 'added_at' => 1]);
            }
            $pick = "SELECT id FROM {ep_codes} WHERE product_id=? AND status='stok' ORDER BY id LIMIT 1";
            $a->pdo->beginTransaction();
            $c1 = (int)$a->val($pick . $a->skipLocked(), [$pid]);
            $b->pdo->beginTransaction();
            if ($a->supportsSkipLocked()) {
                $t0 = microtime(true);
                $c2 = (int)$b->val($pick . $b->skipLocked(), [$pid]);
                $ms = (int)round((microtime(true) - $t0) * 1000);
                $add('SKIP LOCKED: iki alıcı iki farklı kod alır, bekleme yok (' . $ms . ' ms)', $c1 > 0 && $c2 > 0 && $c1 !== $c2 && $ms < 900, $c1 . ' / ' . $c2);
                $a->exec("UPDATE {ep_codes} SET status='satildi' WHERE id=?", [$c1]);
                $b->exec("UPDATE {ep_codes} SET status='satildi' WHERE id=?", [$c2]);
                $a->pdo->commit();
                $b->pdo->commit();
                $add('Son kod: stok bitti, üçüncü alıcı kod bulamaz', (int)$a->val($pick . $a->skipLocked(), [$pid]) === 0);
            } else {
                list($waited) = self::lockWait($b, $pick . $b->skipLocked(), [$pid]);
                $b->pdo->rollBack();
                $a->pdo->rollBack();
                $add('SKIP LOCKED desteklenmiyor: FOR UPDATE ile sıralı satış (bekler)', $waited ? null : false, 'MariaDB 10.6+ önerilir');
            }
            // d) boşluksuz belge numarası: geri alınan işlem numara harcamaz; eşzamanlı işlem bekler
            $year = 2099;
            $nums = [];
            $a->tx(function (Db $x) use (&$nums, $year) {
                $nums[] = Withdraw::nextNo($x, 'ST', $year);
            });
            try {
                $a->tx(function (Db $x) use ($year) {
                    Withdraw::nextNo($x, 'ST', $year);
                    throw new \RuntimeException('geri al');
                });
            } catch (\RuntimeException $e) {
            }
            $a->pdo->beginTransaction();
            $nums[] = self::nextNoRaw($a, 'ST', $year);
            $b->pdo->beginTransaction();
            list($waited) = self::lockWait($b, 'SELECT next_no FROM {doc_sequences} WHERE series=? AND year=? FOR UPDATE', ['ST', $year]);
            $b->pdo->rollBack();
            $a->pdo->commit();
            $b->tx(function (Db $x) use (&$nums, $year) {
                $nums[] = Withdraw::nextNo($x, 'ST', $year);
            });
            $add('e-Gider numarası boşluksuz: ' . implode(', ', $nums) . ' (geri alınan numara yeniden kullanıldı, eşzamanlı istek bekledi)', $nums === [1, 2, 3] && $waited);
            // e) çift harcama: aynı bakiyeden iki eşzamanlı çekim → biri bekler, sonra "bakiye yetersiz"
            $uid = self::seedUser($a, 'Kilit_' . $id);
            $a->tx(function (Db $x) use ($uid) {
                Ledger::post($x, 'bonus', [], [[Ledger::cash($uid), 10000], ['EXP:bonus', -10000]]);
            });
            $a->pdo->beginTransaction();
            self::postRaw($a, $uid, -8000);
            $b->pdo->beginTransaction();
            list($waited) = self::lockWait($b, 'SELECT cash FROM {wallets} WHERE user_id=? FOR UPDATE', [$uid]);
            $b->pdo->rollBack();
            $a->pdo->commit();
            $second = null;
            try {
                $b->tx(function (Db $x) use ($uid) {
                    Ledger::post($x, 'duzeltme', [], [[Ledger::cash($uid), -8000], ['ADJ', 8000]]);
                });
                $second = 'geçti';
            } catch (InsufficientFunds $e) {
                $second = 'yetersiz';
            }
            $w = Ledger::wallet($a, $uid);
            $add('Çift harcama: ikinci çekim bekledi ve "bakiye yetersiz" (kalan ' . $w['cash'] . ' kuruş)', $waited && $second === 'yetersiz' && $w['cash'] === 2000);
            $chk = Ledger::check($a);
            $add('Defter tutarlı (kilit denemelerinden sonra)', $chk['ok'], implode('; ', $chk['errors']));
            // f) kilitlenme (deadlock) algılanır ve yeniden denenebilir hata kodu döner (mysqli eşzamansız sorgu gerekir)
            $add('Kilitlenme (deadlock) algılama', ...self::deadlock($a, $b, $id));
        } finally {
            $cleanup();
            $b->pdo = null;
        }
    }

    /** nextNo'nun işlem dışı (elle açılmış işlem) kopyası: Db::tx kullanılmadan kilidi açık tutmak için */
    private static function nextNoRaw(Db $db, $series, $year)
    {
        $db->insertIgnore('doc_sequences', ['series' => $series, 'year' => (int)$year, 'next_no' => 1, 'updated_at' => 0]);
        $n = (int)$db->val('SELECT next_no FROM {doc_sequences} WHERE series=? AND year=?' . $db->forUpdate(), [$series, (int)$year]);
        $db->exec('UPDATE {doc_sequences} SET next_no=next_no+1 WHERE series=? AND year=? AND next_no=?', [$series, (int)$year, $n]);
        return $n;
    }

    /** Ledger::post'un cüzdan kilidi ve koşullu güncellemesi (elle açılmış işlemde, kilit açık kalır) */
    private static function postRaw(Db $db, $uid, $amount)
    {
        Ledger::lockWallets($db, [$uid]);
        if ($db->exec('UPDATE {wallets} SET cash=cash+? WHERE user_id=? AND cash+?>=0', [$amount, $uid, $amount]) !== 1) {
            throw new InsufficientFunds('Bakiye yetersiz.');
        }
        $jid = $db->insert('journal', ['kind' => 'duzeltme', 'ref_type' => '', 'ref_id' => '', 'amount' => -$amount, 'memo' => '', 't' => yp_now_ms()]);
        $db->insert('postings', ['journal_id' => $jid, 'account_id' => Ledger::accountId($db, Ledger::cash($uid)), 'user_id' => $uid, 'amount' => $amount, 'label' => '', 't' => yp_now_ms()]);
        $db->insert('postings', ['journal_id' => $jid, 'account_id' => Ledger::accountId($db, 'ADJ'), 'user_id' => null, 'amount' => -$amount, 'label' => '', 't' => yp_now_ms()]);
    }

    /** [ok, ayrıntı] */
    private static function deadlock(Db $a, Db $b, $id)
    {
        if (!class_exists('mysqli') || !function_exists('mysqli_poll')) {
            return [null, 'mysqli eklentisi yok; atlandı (zorunlu değil)'];
        }
        $cfg = Store::dbConfig();
        mysqli_report(MYSQLI_REPORT_OFF);
        $m = @new \mysqli((string)$cfg['host'], (string)$cfg['user'], (string)$cfg['pass'], (string)$cfg['name'], (int)(isset($cfg['port']) ? $cfg['port'] : 3306) ?: 3306);
        if ($m->connect_errno) {
            return [null, 'mysqli bağlantısı kurulamadı; atlandı'];
        }
        try {
            $m->set_charset('utf8mb4');
            $m->query('SET SESSION innodb_lock_wait_timeout=5');
            $t = $a->prefix . 'cron_runs';
            $a->exec('DELETE FROM {cron_runs} WHERE task IN (?,?)', ['dl1', 'dl2']);
            $a->insert('cron_runs', ['task' => 'dl1']);
            $a->insert('cron_runs', ['task' => 'dl2']);
            $m->query('START TRANSACTION');
            $m->query("SELECT task FROM `$t` WHERE task='dl1' FOR UPDATE");
            $b->pdo->beginTransaction();
            $b->q('SELECT task FROM {cron_runs} WHERE task=? FOR UPDATE', ['dl2'])->fetchAll();
            $m->query("SELECT task FROM `$t` WHERE task='dl2' FOR UPDATE", MYSQLI_ASYNC); // bekler
            usleep(150000);
            $bCode = 0;
            try {
                $b->q('SELECT task FROM {cron_runs} WHERE task=? FOR UPDATE', ['dl1'])->fetchAll();
            } catch (PDOException $e) {
                $bCode = (int)$e->errorInfo[1];
            }
            $mCode = 0;
            $links = $errors = $rejects = [$m];
            if (mysqli_poll($links, $errors, $rejects, 6) > 0) {
                $res = $m->reap_async_query();
                $mCode = $res === false ? (int)$m->errno : 0;
            }
            try {
                if ($b->pdo->inTransaction()) {
                    $b->pdo->rollBack();
                }
            } catch (\Throwable $e) {
            }
            $m->query('ROLLBACK');
            $victim = $bCode === 1213 ? 'ikinci bağlantı' : ($mCode === 1213 ? 'birinci bağlantı' : '');
            if ($victim === '' && ($bCode === 1205 || $mCode === 1205)) {
                return [null, 'Kilitlenme algılama kapalı (innodb_deadlock_detect); kilit zaman aşımıyla çözülür (1205, Db::tx yeniden dener)'];
            }
            return [$victim !== '' && $a->isRetryable(self::pdoErr(1213)), $victim !== '' ? 'Kurban: ' . $victim . ' (1213 → Db::tx yeniden dener)' : 'kodlar: ' . $bCode . '/' . $mCode];
        } finally {
            @$m->close();
        }
    }

    private static function pdoErr($code)
    {
        $e = new PDOException('x');
        $e->errorInfo = ['40001', $code, 'x'];
        return $e;
    }

    /* ---------------- 5. yedek ---------------- */

    /** Tablonun içerik özeti (sıralı tüm satırlar) */
    private static function digest(Db $tmp, $t, array $def)
    {
        $cols = $tmp->columns($t);
        sort($cols);
        $pk = !empty($def['pk']) ? $def['pk'] : [array_keys($def['cols'])[0]];
        $h = hash_init('sha256');
        $n = 0;
        $st = $tmp->pdo->query('SELECT `' . implode('`,`', $cols) . '` FROM `' . $tmp->prefix . $t . '` ORDER BY `' . implode('`,`', $pk) . '`');
        while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
            hash_update($h, json_encode(array_map(function ($v) {
                return $v === null ? null : (string)$v;
            }, $r), JSON_UNESCAPED_UNICODE) . "\n");
            $n++;
        }
        return [$n, hash_final($h)];
    }

    private static function stepBackup(Db $db, Db $tmp, $id, callable $add)
    {
        $schema = Schema::load();
        // büyük tablo: akışla ve parçalı yazıldığını görmek için ~1,5 MB Türkçe + emoji metin
        $txt = str_repeat('Türkçe İıĞğŞşÇçÖöÜü 🐉🎉 yedek satırı ', 25);
        $now = yp_now_ms();
        $tmp->tx(function (Db $t) use ($txt, $now) {
            $rows = [];
            for ($i = 0; $i < self::BIG_ROWS; $i++) {
                $rows[] = [null, 'selftest', 'st', (string)$i, '', $txt . $i, $now + $i];
                if (count($rows) === 250 || $i === self::BIG_ROWS - 1) {
                    $ph = implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?)'));
                    $args = [];
                    foreach ($rows as $r) {
                        foreach ($r as $v) {
                            $args[] = $v;
                        }
                    }
                    $t->q('INSERT INTO {audit_log} (actor_id, action, entity, entity_id, ip, data, t) VALUES ' . $ph, $args);
                    $rows = [];
                }
            }
        });
        $before = [];
        foreach ($schema as $t => $def) {
            if (!in_array($t, Backup::SKIP, true)) {
                $before[$t] = self::digest($tmp, $t, $def);
            }
        }
        $total = array_sum(array_map(function ($x) {
            return $x[0];
        }, $before));
        $file = self::dir() . '/' . $id . '.sql.gz';
        $m0 = memory_get_usage();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $t0 = microtime(true);
        $st = Backup::dump($tmp, $file);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        $peak = function_exists('memory_reset_peak_usage') ? max(0, memory_get_peak_usage() - $m0) : null;
        $add('Döküm alındı: ' . $st['tables'] . ' tablo, ' . $st['rows'] . ' satır, ' . round(filesize($file) / 1024) . ' KB gzip (' . $ms . ' ms)', $st['rows'] === $total, $st['rows'] . ' ≠ ' . $total);
        $lines = 0;
        $head = 'INSERT INTO `' . $tmp->prefix . 'audit_log` ';
        $gz = gzopen($file, 'rb');
        $hasTr = false;
        while (($l = gzgets($gz)) !== false) {
            if (strncmp($l, $head, strlen($head)) === 0) {
                $lines++;
                $hasTr = $hasTr || strpos($l, 'İıĞğŞşÇçÖöÜü 🐉') !== false;
            }
        }
        gzclose($gz);
        $raw = (int)$tmp->val('SELECT SUM(' . ($db->dialect === 'mysql' ? 'LENGTH(data)' : 'LENGTH(CAST(data AS BLOB))') . ') FROM {audit_log}');
        $add('Büyük tablo parçalı yazıldı: ' . self::BIG_ROWS . ' satır → ' . $lines . ' INSERT satırı (en çok ' . Backup::ROWS_PER_INSERT . ' satır / ~1 MB)', $lines >= (int)ceil(self::BIG_ROWS / Backup::ROWS_PER_INSERT));
        if ($peak !== null) {
            $add('Bellek: döküm sırasında ek kullanım ' . round($peak / 1048576, 1) . ' MB (veri ' . round($raw / 1048576, 1) . ' MB)', $peak < max(8388608, $raw), 'akışlı okuma beklenirdi');
        }
        $add('Dökümde Türkçe + emoji UTF-8 olarak duruyor', $hasTr);
        $scan = Backup::scan($file);
        $add('Dosya doğrulandı (başlık, tablo satır sayıları, son işaret)', $scan['rows'] === $total && $scan['meta']['prefix'] === $tmp->prefix);
        // felaket: geçici tablolar boşaltılır
        $my = $db->dialect === 'mysql';
        $have = [];
        foreach (array_keys($before) as $t) {
            $have[$t] = $tmp->columns($t);
        }
        $tmp->pdo->exec($my ? 'SET FOREIGN_KEY_CHECKS=0' : 'PRAGMA foreign_keys=OFF');
        try {
            $r = $tmp->tx(function (Db $t) use ($have, $file) {
                foreach (array_reverse(array_keys($have)) as $x) {
                    $t->pdo->exec('DELETE FROM `' . $t->prefix . $x . '`');
                }
                $empty = (int)$t->val('SELECT COUNT(*) FROM {audit_log}') + (int)$t->val('SELECT COUNT(*) FROM {users}');
                $r = Backup::load($t, $file, $have);
                $r['empty'] = $empty;
                return $r;
            });
        } finally {
            $tmp->pdo->exec($my ? 'SET FOREIGN_KEY_CHECKS=1' : 'PRAGMA foreign_keys=ON');
        }
        $add('Silme sonrası geri yükleme: ' . $r['rows'] . ' satır yazıldı', $r['empty'] === 0 && $r['rows'] === $total);
        $bad = [];
        foreach ($schema as $t => $def) {
            if (isset($before[$t]) && self::digest($tmp, $t, $def) !== $before[$t]) {
                $bad[] = $t;
            }
        }
        $add('Tüm tablolar bayt bayt aynı (Türkçe, emoji, BIGINT, NULL)', !$bad, implode(', ', $bad));
        $c = Ledger::check($tmp);
        $add('Geri yükleme sonrası defter tutarlılık denetimi', $c['ok'], implode('; ', $c['errors']));
        @unlink($file);
    }
}
