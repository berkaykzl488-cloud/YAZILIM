<?php
namespace YP;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Http\HttpError;

/**
 * 2 adımlı doğrulama (isteğe bağlı; her kullanıcı kendisi açar — sahibin kararı, PLAN §9).
 * 6 haneli kod, 3 dakika geçerli, en fazla 5 hatalı deneme. Kod veritabanında HMAC(pepper) olarak tutulur.
 * Gönderim sınırı: kanal başına 60 saniyede 1, kullanıcı başına saatte 5.
 * Kanallar (0.9): 'mail' (e-posta), 'wa' (WhatsApp kimlik doğrulama şablonu), 'sms' (NetGSM).
 *
 * 0.9 cihaz kuralı (docs/ISTEKLER-0.9.md §B): kod yalnız YENİ / tanınmayan cihazda istenir. Kod bir kez doğru girilince tarayıcıya
 * YPT çerezi yazılır ve trusted_devices tablosuna bir kayıt düşer; cihaz site.tfaTrustDays gün (her girişte uzar) güvenilir kalır,
 * çıkış yapılsa da silinmez. Geçersiz olur: şifre değişince, "tüm cihazlardan çık"ta (session_ver), üye cihazı listeden kaldırınca,
 * yönetim sıfırlayınca. Çerez = kullanıcı.cihaz_anahtarı.bitiş.imza; imza HMAC(pepper) ile kullanıcıya, cihaz anahtarına,
 * session_ver'e ve şifre özetine bağlıdır; sunucuda yalnız cihaz anahtarının özeti saklanır (kayıt silinince çerez işe yaramaz).
 * site.tfaDevice=false: 2 adımlı doğrulamayı açan üyeye her girişte kod sorulur.
 */
final class Tfa
{
    const TTL_MS = 180000;
    const MAX_TRIES = 5;
    const RESEND_SEC = 60;
    const HOURLY = 5;
    const CHANNELS = ['mail', 'wa', 'sms'];

    public static function hashCode($cid, $code)
    {
        return hash_hmac('sha256', (int)$cid . '|' . (string)$code, Store::pepper());
    }

    public static function dest(array $u, $ch)
    {
        return $ch === 'mail' ? Text::maskMail($u['email']) : Text::maskTel($u['tel']);
    }

    /** Kanal kullanılabilir mi? (e-posta: adres var; WhatsApp / SMS: numara var + kanal açık ve kod gönderebilir) */
    public static function channelOk(Db $db, array $u, $ch)
    {
        if ($ch === 'mail') {
            return (string)$u['email'] !== '';
        }
        if ($ch === 'wa' || $ch === 'sms') {
            return (string)$u['tel'] !== '' && Channels::ready($db, $ch, 'tfa');
        }
        return false;
    }

    /** "Diğer kanaldan gönder" için sıradaki kullanılabilir kanal (yoksa null) */
    private static function nextCh(Db $db, array $u, $ch)
    {
        $i = array_search($ch, self::CHANNELS, true);
        $n = count(self::CHANNELS);
        for ($k = 1; $k < $n; $k++) {
            $c = self::CHANNELS[((int)$i + $k) % $n];
            if (self::channelOk($db, $u, $c)) {
                return $c;
            }
        }
        return null;
    }

    private static function limit($uid, $ch)
    {
        RateLimit::enforce('tfa_m:' . (int)$uid . ':' . $ch, 1, self::RESEND_SEC, true,
            'Yeni kod istemeden önce biraz bekleyin.');
        RateLimit::enforce('tfa_h:' . (int)$uid, self::HOURLY, 3600, true,
            'Bir saat içinde çok fazla kod istendi. Lütfen daha sonra tekrar deneyin.');
    }

    private static function info(array $row, array $u, ?Db $db = null)
    {
        $wait = max(0, self::RESEND_SEC - (int)floor((yp_now_ms() - (int)$row['sent_at']) / 1000));
        $next = $row['purpose'] !== 'enable' ? self::nextCh($db ?: Db::main(), $u, $row['channel']) : null;
        return ['id' => (int)$row['id'], 'ch' => $row['channel'], 'dest' => self::dest($u, $row['channel']),
                'wait' => $wait, 'exp' => (int)$row['expires_at'], 'purpose' => $row['purpose'],
                // diğer kanala geçiş düğmesi: yalnız başka bir kanal da kullanılabiliyorsa
                'alt' => $next !== null, 'altCh' => $next];
    }

    private static function newCode()
    {
        return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Yeni doğrulama başlatır ve kodu gönderir. */
    public static function start(Db $db, array $u, $purpose, $ch)
    {
        if (!in_array($purpose, ['login', 'enable', 'disable', 'withdraw'], true) || !in_array($ch, self::CHANNELS, true)) {
            throw new \InvalidArgumentException('tfa');
        }
        if (!self::channelOk($db, $u, $ch)) {
            // girişte / kapatırken üyenin kanalı kullanılamıyorsa: yönetimin seçtiği varsayılan, sonra diğer kanal; en son e-posta
            $alt = [];
            if ($purpose !== 'enable') {
                foreach (array_merge(Channels::codeOrder($db, $u, 'tfa'), ['mail']) as $c) {
                    if (self::channelOk($db, $u, $c)) {
                        $alt[] = $c;
                    }
                }
            }
            if (!$alt) {
                throw new HttpError(422, $ch === 'mail' ? 'Önce profilinize e-posta ekleyin.' : Channels::label($ch) . ' ile doğrulama şu an kullanılamıyor.', 'tfa_channel');
            }
            $ch = $alt[0];
        }
        self::limit($u['id'], $ch);
        $now = yp_now_ms();
        $code = self::newCode();
        $row = $db->tx(function (Db $db) use ($u, $purpose, $ch, $now, $code) {
            $db->exec('UPDATE {auth_challenges} SET consumed_at=? WHERE user_id=? AND purpose=? AND consumed_at IS NULL', [$now, (int)$u['id'], $purpose]);
            $cid = $db->insert('auth_challenges', [
                'user_id' => (int)$u['id'], 'purpose' => $purpose, 'channel' => $ch, 'code_hash' => str_repeat('0', 64),
                'expires_at' => $now + self::TTL_MS, 'tries' => 0, 'sends' => 1, 'sent_at' => $now, 'created_at' => $now, 'ip' => yp_client_ip(),
            ]);
            $db->exec('UPDATE {auth_challenges} SET code_hash=? WHERE id=?', [self::hashCode($cid, $code), $cid]);
            return $db->one('SELECT * FROM {auth_challenges} WHERE id=?', [$cid]);
        });
        Notify::otp($db, $u, $ch, $code);
        Audit::log($db, $u['id'], 'tfa_send', 'user', $u['id'], ['purpose' => $purpose, 'ch' => $ch]);
        return self::info($row, $u, $db);
    }

    private static function open(Db $db, $cid, $uid, array $purposes)
    {
        $row = $db->one('SELECT * FROM {auth_challenges} WHERE id=? AND user_id=?', [(int)$cid, (int)$uid]);
        if (!$row || $row['consumed_at'] !== null || !in_array($row['purpose'], $purposes, true)) {
            throw new HttpError(400, 'Doğrulama isteği bulunamadı veya kullanıldı. Lütfen baştan deneyin.', 'tfa_gone');
        }
        return $row;
    }

    /** Aynı doğrulama için yeni kod (isteğe bağlı olarak diğer kanala geçerek). */
    public static function resend(Db $db, array $u, $cid, array $purposes, $switch = false)
    {
        $row = self::open($db, $cid, $u['id'], $purposes);
        $ch = $row['channel'];
        if ($switch) {
            if ($row['purpose'] === 'enable') {
                throw new HttpError(400, 'Açılan yöntem için kanal değiştirilemez.', 'tfa_switch');
            }
            $ch = self::nextCh($db, $u, $ch);
            if ($ch === null) {
                throw new HttpError(422, 'Başka bir doğrulama kanalı şu an kullanılamıyor.', 'tfa_channel');
            }
        }
        self::limit($u['id'], $ch);
        $now = yp_now_ms();
        $code = self::newCode();
        $db->exec('UPDATE {auth_challenges} SET channel=?, code_hash=?, expires_at=?, tries=0, sends=sends+1, sent_at=? WHERE id=? AND consumed_at IS NULL',
            [$ch, self::hashCode($row['id'], $code), $now + self::TTL_MS, $now, (int)$row['id']]);
        Notify::otp($db, $u, $ch, $code);
        Audit::log($db, $u['id'], $switch ? 'tfa_switch' : 'tfa_resend', 'user', $u['id'], ['ch' => $ch]);
        return self::info($db->one('SELECT * FROM {auth_challenges} WHERE id=?', [(int)$row['id']]), $u, $db);
    }

    /** Kodu doğrular; başarılıysa doğrulama satırını döndürür (tek kullanımlık). */
    public static function verify(Db $db, $cid, $uid, $code, array $purposes)
    {
        $row = self::open($db, $cid, $uid, $purposes);
        $now = yp_now_ms();
        if ((int)$row['tries'] >= self::MAX_TRIES) {
            $db->exec('UPDATE {auth_challenges} SET consumed_at=? WHERE id=?', [$now, (int)$row['id']]);
            throw new HttpError(429, 'Çok fazla hatalı deneme. Lütfen baştan deneyin.', 'tfa_locked');
        }
        if ($now > (int)$row['expires_at']) {
            throw new HttpError(400, 'Kodun süresi doldu. “Kodu tekrar gönder” ile yeni kod isteyin.', 'tfa_expired');
        }
        $code = preg_replace('/\D/', '', (string)$code);
        if (strlen($code) !== 6 || !hash_equals((string)$row['code_hash'], self::hashCode($row['id'], $code))) {
            $db->exec('UPDATE {auth_challenges} SET tries=tries+1 WHERE id=?', [(int)$row['id']]);
            $left = self::MAX_TRIES - ((int)$row['tries'] + 1);
            Audit::log($db, $uid, 'tfa_fail', 'user', $uid, ['purpose' => $row['purpose']]);
            if ($left <= 0) {
                $db->exec('UPDATE {auth_challenges} SET consumed_at=? WHERE id=?', [$now, (int)$row['id']]);
                throw new HttpError(429, 'Çok fazla hatalı deneme. Lütfen baştan deneyin.', 'tfa_locked');
            }
            throw new HttpError(400, 'Kod hatalı. Kalan deneme hakkı: ' . $left, 'tfa_bad', ['remaining' => $left]);
        }
        if (!$db->exec('UPDATE {auth_challenges} SET consumed_at=? WHERE id=? AND consumed_at IS NULL', [$now, (int)$row['id']])) {
            throw new HttpError(400, 'Doğrulama isteği bulunamadı veya kullanıldı. Lütfen baştan deneyin.', 'tfa_gone');
        }
        return $row;
    }

    /* ---------- güvenilir cihaz (0.9): kod bir kez girilen tarayıcı kalıcı olarak tanınır ---------- */

    const TRUST_COOKIE = 'YPT';
    const TRUST_DAYS = 365;
    const TRUST_MAX_DAYS = 730;
    /** Son kullanım en çok bu sıklıkla yazılır */
    const TOUCH_MS = 3600000;
    /** Üye başına en çok cihaz (fazlası: en uzun süredir kullanılmayan düşer) */
    const MAX_DEVICES = 20;

    /** Yönetim: "Kodu yalnız yeni cihazda iste" açık mı? */
    public static function deviceMode(?Db $db = null)
    {
        $s = Settings::get('site', $db);
        return !isset($s['tfaDevice']) || !empty($s['tfaDevice']);
    }

    /** Cihazın hatırlanma süresi (gün; her girişte yeniden başlar) */
    public static function trustDays(?Db $db = null)
    {
        $s = Settings::get('site', $db);
        $d = isset($s['tfaTrustDays']) && is_numeric($s['tfaTrustDays']) ? (int)$s['tfaTrustDays'] : self::TRUST_DAYS;
        return max(1, min(self::TRUST_MAX_DAYS, $d));
    }

    private static function trustSig(array $u, $tok, $exp)
    {
        return hash_hmac('sha256', 'trust2|' . (int)$u['id'] . '|' . (string)$tok . '|' . (int)$exp . '|'
            . (int)$u['session_ver'] . '|' . (string)$u['pass_hash'], Store::pepper());
    }

    public static function tokHash($tok)
    {
        return hash_hmac('sha256', 'device|' . strtolower((string)$tok), Store::pepper());
    }

    /** Tarayıcı / işletim sistemi özeti (listede yalnız bilgi olarak gösterilir) */
    public static function uaSummary($ua)
    {
        $ua = (string)$ua;
        $b = 'Tarayıcı';
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'YaBrowser' => 'Yandex', 'Firefox/' => 'Firefox',
            'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $k => $n) {
            if (stripos($ua, $k) !== false) {
                $b = $n;
                break;
            }
        }
        $os = '';
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'Macintosh' => 'macOS',
            'CrOS' => 'ChromeOS', 'Linux' => 'Linux'] as $k => $n) {
            if (stripos($ua, $k) !== false) {
                $os = $n;
                break;
            }
        }
        return yp_str($b . ($os !== '' ? ' · ' . $os : ''), 120);
    }

    /** IP'nin son kısmı gizli (listede yaklaşık konum bilgisi için) */
    public static function maskIp($ip)
    {
        $ip = (string)$ip;
        if (preg_match('/^(\d+\.\d+\.\d+)\.\d+$/', $ip, $m)) {
            return $m[1] . '.•••';
        }
        if (strpos($ip, ':') !== false) {
            return implode(':', array_slice(explode(':', $ip), 0, 3)) . ':•••';
        }
        return $ip;
    }

    private static function parse()
    {
        $c = isset($_COOKIE[self::TRUST_COOKIE]) && is_string($_COOKIE[self::TRUST_COOKIE]) ? $_COOKIE[self::TRUST_COOKIE] : '';
        return preg_match('/^(\d{1,12})\.([a-f0-9]{32})\.(\d{9,12})\.([a-f0-9]{64})$/', $c, $m) ? $m : null;
    }

    private static function cookie(array $u, $tok, $exp)
    {
        $val = (int)$u['id'] . '.' . $tok . '.' . (int)$exp . '.' . self::trustSig($u, $tok, $exp);
        $_COOKIE[self::TRUST_COOKIE] = $val;
        if (headers_sent()) {
            return;
        }
        setcookie(self::TRUST_COOKIE, $val, [
            'expires' => (int)$exp, 'path' => '/', 'domain' => '', 'secure' => yp_is_https(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    /** Başarılı kod girişinden sonra çağrılır: bu tarayıcı güvenilir cihaz olur (aynı tarayıcının eski kaydı yenilenir). */
    public static function trust(Db $db, array $u)
    {
        if (!self::deviceMode($db)) {
            return;
        }
        $now = yp_now_ms();
        $exp = time() + 86400 * self::trustDays($db);
        $m = self::parse();
        $tok = $m && (int)$m[1] === (int)$u['id'] ? $m[2] : bin2hex(random_bytes(16));
        $h = self::tokHash($tok);
        $ua = self::uaSummary(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');
        $ip = yp_str(yp_client_ip(), 45);
        if (!$db->exec('UPDATE {trusted_devices} SET last_used=?, expires_at=?, ua=?, ip=? WHERE tok_hash=? AND user_id=?',
            [$now, $exp * 1000, $ua, $ip, $h, (int)$u['id']])) {
            $tok = bin2hex(random_bytes(16)); // kaldırılmış / başkasının cihaz anahtarı yeniden kullanılmaz
            $db->insert('trusted_devices', ['user_id' => (int)$u['id'], 'tok_hash' => self::tokHash($tok), 'ua' => $ua, 'ip' => $ip,
                'created_at' => $now, 'last_used' => $now, 'expires_at' => $exp * 1000]);
            $ids = array_column($db->all('SELECT id FROM {trusted_devices} WHERE user_id=? ORDER BY last_used DESC, id DESC', [(int)$u['id']]), 'id');
            if (count($ids) > self::MAX_DEVICES) {
                $db->exec('DELETE FROM {trusted_devices} WHERE user_id=? AND id IN (' . implode(',', array_map('intval', array_slice($ids, self::MAX_DEVICES))) . ')', [(int)$u['id']]);
            }
            Audit::log($db, $u['id'], 'device_trust', 'user', $u['id'], ['ua' => $ua]);
        }
        self::cookie($u, $tok, $exp);
    }

    /**
     * Bu tarayıcı bu kullanıcı için güvenilir cihaz mı? (imza geçerli + sunucuda kayıt var + süresi dolmamış)
     * Evetse son kullanım yazılır ve süre yeniden başlar (çerez uzatılır).
     */
    public static function trusted(Db $db, array $u)
    {
        if (!self::deviceMode($db)) {
            return false;
        }
        $m = self::parse();
        if (!$m || (int)$m[1] !== (int)$u['id'] || (int)$m[3] < time()) {
            return false;
        }
        if (!hash_equals(self::trustSig($u, $m[2], (int)$m[3]), $m[4])) {
            return false;
        }
        $row = $db->one('SELECT * FROM {trusted_devices} WHERE tok_hash=? AND user_id=?', [self::tokHash($m[2]), (int)$u['id']]);
        $now = yp_now_ms();
        if (!$row || (int)$row['expires_at'] < $now) {
            return false;
        }
        if ($now - (int)$row['last_used'] >= self::TOUCH_MS) {
            $exp = time() + 86400 * self::trustDays($db);
            $db->exec('UPDATE {trusted_devices} SET last_used=?, expires_at=?, ip=? WHERE id=?', [$now, $exp * 1000, yp_str(yp_client_ip(), 45), (int)$row['id']]);
            self::cookie($u, $m[2], $exp);
        }
        return true;
    }

    /** Bu tarayıcının cihaz kaydı ("Bu cihaz" işareti) */
    public static function currentId(Db $db, array $u)
    {
        $m = self::parse();
        if (!$m || (int)$m[1] !== (int)$u['id']) {
            return null;
        }
        $id = $db->val('SELECT id FROM {trusted_devices} WHERE tok_hash=? AND user_id=?', [self::tokHash($m[2]), (int)$u['id']]);
        return $id ? (int)$id : null;
    }

    /** Üyenin güvenilir cihazları (son kullanılan önce) */
    public static function devices(Db $db, array $u)
    {
        $cur = self::currentId($db, $u);
        return array_map(function ($r) use ($cur) {
            return ['id' => 'dv' . (int)$r['id'], 'ua' => $r['ua'] !== '' ? $r['ua'] : 'Tarayıcı', 'ip' => self::maskIp($r['ip']),
                'created' => (int)$r['created_at'], 'used' => (int)$r['last_used'], 'exp' => (int)$r['expires_at'], 'current' => (int)$r['id'] === $cur];
        }, $db->all('SELECT * FROM {trusted_devices} WHERE user_id=? AND expires_at>? ORDER BY last_used DESC, id DESC', [(int)$u['id'], yp_now_ms()]));
    }

    /** Tüm güvenilir cihazları siler (şifre değişti, tüm cihazlardan çık, yönetim sıfırlaması). Dönüş: silinen sayı */
    public static function forgetAll(Db $db, $uid)
    {
        return (int)$db->exec('DELETE FROM {trusted_devices} WHERE user_id=?', [(int)$uid]);
    }
}
