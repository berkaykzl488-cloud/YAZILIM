<?php
namespace YP;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Http\HttpError;

/**
 * Dosya tabanlı kayan pencere hız sınırı (api/_lib.php yp_rl ile aynı algoritma), storage/rl altında.
 * Anahtar serbesttir: 'login_ip:1.2.3.4', 'login_acc:42', 'tfa_h:42' …
 */
final class RateLimit
{
    private static function file($key)
    {
        return YP_STORAGE . '/rl/' . hash('sha256', self::key($key)) . '.json';
    }

    /**
     * P8b: IPv6 adresleri /64 ağına indirgenir (tek bir abone genelde /64 alır; adres değiştirerek sınırı aşamasın).
     * Anahtar biçimi 'önek:<ip>' (IP en sonda; ek bilgi önekte, ör. 'view_12:<ip>'); IPv4 ve kullanıcı anahtarları olduğu gibi kalır.
     */
    public static function key($key)
    {
        $key = (string)$key;
        $p = strpos($key, ':');
        if ($p === false || substr_count($key, ':') < 3) {
            return $key;
        }
        return substr($key, 0, $p + 1) . self::ipGroup(substr($key, $p + 1));
    }

    /** IPv6 → /64 öneki ('2001:db8:1:2::/64'); IPv4 ve IPv4'e eşlenmiş IPv6 (::ffff:1.2.3.4) → IPv4; IP değilse olduğu gibi. */
    public static function ipGroup($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return inet_ntop(substr($bin, 12));
        }
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** Dönüş: ['allowed'=>bool, 'retry'=>saniye, 'count'=>int] */
    public static function hit($key, $limit, $window, $add = true)
    {
        yp_ensure_dir(YP_STORAGE . '/rl');
        if (mt_rand(1, 200) === 1) {
            self::gc();
        }
        $fh = @fopen(self::file($key), 'c+');
        if (!$fh) {
            return ['allowed' => true, 'retry' => 0, 'count' => 0];
        }
        flock($fh, LOCK_EX);
        rewind($fh);
        $d = json_decode((string)stream_get_contents($fh), true);
        $now = time();
        $hits = [];
        if (is_array($d)) {
            foreach ($d as $t) {
                if (is_int($t) && $t > $now - $window) {
                    $hits[] = $t;
                }
            }
        }
        $allowed = count($hits) < $limit;
        if ($add && $allowed) {
            $hits[] = $now;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($hits));
        flock($fh, LOCK_UN);
        fclose($fh);
        $retry = $allowed || !$hits ? 0 : max(1, min($hits) + $window - $now);
        return ['allowed' => $allowed, 'retry' => $retry, 'count' => count($hits)];
    }

    public static function enforce($key, $limit, $window, $add = true, $msg = null)
    {
        $r = self::hit($key, $limit, $window, $add);
        if (!$r['allowed']) {
            $min = max(1, (int)ceil($r['retry'] / 60));
            throw new HttpError(429, $msg ?: ('Çok fazla deneme yapıldı. Lütfen ' . ($r['retry'] < 60 ? $r['retry'] . ' saniye' : $min . ' dakika') . ' sonra tekrar deneyin.'),
                'rate_limit', ['retry_after' => $r['retry']], ['Retry-After' => (string)$r['retry']]);
        }
        return $r;
    }

    public static function add($key, $window)
    {
        return self::hit($key, PHP_INT_MAX, $window, true);
    }

    public static function reset($key)
    {
        @unlink(self::file($key));
    }

    public static function gc()
    {
        foreach ((array)@glob(YP_STORAGE . '/rl/*.json') as $f) {
            if ($f && @filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}
