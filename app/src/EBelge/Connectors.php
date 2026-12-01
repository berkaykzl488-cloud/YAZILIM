<?php
namespace YP\EBelge;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Audit;
use YP\Db;
use YP\Http\HttpError;
use YP\Integrations;
use YP\Settings;
use YP\TestMock;

/**
 * e-Belge (e-Gider Pusulası) entegratörleri — 0.9 (docs/ISTEKLER-0.9.md §C). YALNIZ YÖNETİM; üyeye hiçbir yerde görünmez.
 *
 * Her entegratör için: ekranda sorulacak API alanları (şema), test / canlı servis adresi, "Bağlantıyı test et" yöntemi.
 * Bilgiler settings.ebelge'de BÜTÜNÜYLE ŞİFRELİ saklanır: {provider, env: test|canli, vals: {entegratör: {alan: değer}}}.
 * Entegratör değiştirilince öncekinin bilgileri silinmez (geri dönülürse yeniden yazmak gerekmez). Gizli alanlar yalnız maskeli
 * döner; boş ya da maskeli gönderilen gizli alan eski değeri korur. Sırlar hiçbir kayda (audit, günlük) yazılmaz.
 *
 * Test yöntemleri (kind):
 *   login  gerçek giriş denemesi (kullanıcı adı / şifre doğrulanır): İzibiz AuthenticationWS Login, Mysoft OAuth (password grant)
 *   reach  servis adresine erişim (WSDL alınır); kullanıcı adı / şifre bu firmalarda ilk belge gönderiminde doğrulanır
 *   reuse  Paraşüt / Bizim Hesap: bilgiler Yönetim › Entegrasyonlar'daki kayıttan; o servisin bağlantı testi çalışır
 *   manual GİB portalı / entegratör yok: API bağlantısı yoktur, açıklama gösterilir
 * Servis adresleri entegratörlerin yayımladığı varsayılanlardır; firmanız farklı bir adres verdiyse "Servis adresi" alanına yazılır
 * (yalnız https ve yalnız o firmanın alan adı kabul edilir — sunucu başka adrese istek atmaz).
 * Testler: storage/test_mock.json {"ebelge":"ok"|"auth"|"down"} (YALNIZ YP_TEST=1 + test veritabanı) → ağa çıkılmaz.
 */
final class Connectors
{
    /** Alan sözlüğü: anahtar → [etiket, tür (text|secret|url), açıklama] */
    const F = [
        'user'   => ['Kullanıcı adı', 'text', 'Entegratörün size verdiği web servis (API) kullanıcı adı; çoğu firmada portal kullanıcısından ayrıdır.'],
        'pass'   => ['Şifre', 'secret', 'Web servis (API) şifresi. Kaydedildikten sonra yalnız son iki karakteri görünür.'],
        'apikey' => ['API anahtarı', 'secret', 'Entegratör panelinde "API anahtarı / token" bölümünden oluşturulur.'],
        'sube'   => ['Şube / birim kodu (varsa)', 'text', 'Firmanız birden çok şube tanımladıysa pusulanın kesileceği şubenin kodu; yoksa boş bırakın.'],
        'etiket' => ['Gönderici etiketi (varsa)', 'text', 'e-Belge gönderici birim etiketi (ör. urn:mail:defaultgb@…). Entegratör istemiyorsa boş bırakın.'],
        'tenant' => ['Firma (hesap) kodu (varsa)', 'text', 'Entegratör birden çok firma hesabı veriyorsa hesap / tenant kodu; yoksa boş bırakın.'],
        'url'    => ['Servis adresi (isteğe bağlı)', 'url', 'Boş bırakın; firmanız farklı bir adres verdiyse buraya yazın. Yalnız o firmanın https adresi kabul edilir.'],
    ];

    /**
     * id → [ad, test yöntemi, alanlar, zorunlu alanlar, [test adresi, canlı adres], izinli alan adı soneki, açıklama]
     */
    const LIST = [
        'none' => ['Entegratör yok (şimdilik yalnız bu sitede numaralansın)', 'manual', [], [], ['', ''], '',
            'Pusulalar bu sitede numaralanır ve saklanır; GİB\'e gönderim yapılmaz. Şirket kurulup entegratörle anlaşınca buradan seçin.'],
        'gib' => ['GİB e-Belge Portalı (elle düzenleme)', 'manual', [], [], ['', ''], '',
            'Küçük işletmeler pusulayı GİB\'in ücretsiz portalında (ebelge.gib.gov.tr) elle düzenleyebilir. API bilgisi gerekmez: pusula bilgileri bu sitede hazırlanır, siz portala kopyalarsınız.'],
        'uyumsoft' => ['Uyumsoft', 'reach', ['user', 'pass', 'sube', 'url'], ['user', 'pass'],
            ['https://efatura-test.uyumsoft.com.tr/Services/Integration', 'https://efatura.uyumsoft.com.tr/Services/Integration'], 'uyumsoft.com.tr',
            'Uyumsoft web servis kullanıcısı (portal › Ayarlar › Web servis kullanıcısı). Test ortamı için Uyumsoft\'un verdiği test kullanıcısını kullanın.'],
        'efinans' => ['QNB eSolutions (eFinans)', 'reach', ['user', 'pass', 'sube', 'etiket', 'url'], ['user', 'pass'],
            ['https://erpefaturatest.cs.com.tr:8043/efatura/ws/connectorService', 'https://erpefatura.cs.com.tr:8443/efatura/ws/connectorService'], 'cs.com.tr',
            'QNB eFinans "connector" (ERP entegrasyon) kullanıcısı. Şube kodunu ve gönderici etiketini eFinans portalında görebilirsiniz.'],
        'elogo' => ['Logo eLogo', 'reach', ['user', 'pass', 'url'], ['user', 'pass'],
            ['https://pb-demo.elogo.com.tr/PostBoxService.svc', 'https://pb.elogo.com.tr/PostBoxService.svc'], 'elogo.com.tr',
            'eLogo PostBox web servis kullanıcısı (genellikle VKN) ve şifresi.'],
        'sovos' => ['Sovos (Foriba)', 'reach', ['user', 'pass', 'sube', 'url'], ['user', 'pass'],
            ['https://efaturawstest.fitbulut.com/ClientEArsivServicesPort.svc', 'https://efaturaws.fitbulut.com/ClientEArsivServicesPort.svc'], 'fitbulut.com',
            'Sovos / Foriba web servis kullanıcısı; birden çok şube varsa şube kodu.'],
        'izibiz' => ['İzibiz', 'login', ['user', 'pass', 'url'], ['user', 'pass'],
            ['https://efaturatest.izibiz.com.tr/AuthenticationWS', 'https://efatura.izibiz.com.tr/AuthenticationWS'], 'izibiz.com.tr',
            'İzibiz web servis kullanıcısı. "Bağlantıyı test et" gerçek bir giriş denemesi yapar.'],
        'mysoft' => ['Mysoft', 'login', ['user', 'pass', 'tenant', 'url'], ['user', 'pass'],
            ['https://edocumentapi-test.mysoft.com.tr', 'https://edocumentapi.mysoft.com.tr'], 'mysoft.com.tr',
            'Mysoft e-Dönüşüm API kullanıcısı. "Bağlantıyı test et" gerçek bir giriş (token) denemesi yapar.'],
        'nes' => ['NES Bilgi', 'reach', ['apikey', 'url'], ['apikey'],
            ['https://apitest.nes.com.tr', 'https://api.nes.com.tr'], 'nes.com.tr',
            'NES portalında oluşturduğunuz API anahtarı.'],
        'parasut' => ['Paraşüt', 'reuse', [], [], ['', ''], '',
            'Paraşüt bilgileri Yönetim › Entegrasyonlar › Paraşüt bölümünden girilir; burada yalnız seçilir ve test edilir. e-Gider Pusulası desteğini Paraşüt hesabınızda açtırın.'],
        'bizimhesap' => ['Bizim Hesap', 'reuse', [], [], ['', ''], '',
            'Bizim Hesap bilgileri Yönetim › Entegrasyonlar › Bizim Hesap bölümünden girilir. e-Gider Pusulası desteğini Bizim Hesap\'a sorun.'],
    ];

    /** Testler: fn(string $id, array $cfg): ['ok'=>bool,'msg'=>string] */
    public static $testFn = null;

    public static function exists($id)
    {
        return is_string($id) && isset(self::LIST[$id]);
    }

    /** Kayıtlı ayar: {provider, env, vals} (şifreli saklanır) */
    public static function cfg(?Db $db = null)
    {
        $c = Settings::get('ebelge', $db);
        $c = is_array($c) ? $c : [];
        return ['provider' => isset($c['provider']) && self::exists($c['provider']) ? $c['provider'] : '',
            'env' => isset($c['env']) && $c['env'] === 'canli' ? 'canli' : 'test',
            'vals' => isset($c['vals']) && is_array($c['vals']) ? $c['vals'] : []];
    }

    /** Ön yüz şeması (tüm entegratörler) */
    public static function schema()
    {
        $out = [];
        foreach (self::LIST as $id => $x) {
            $out[] = ['id' => $id, 'name' => $x[0], 'kind' => $x[1], 'note' => $x[6], 'urls' => ['test' => $x[4][0], 'canli' => $x[4][1]],
                'fields' => array_map(function ($k) use ($x) {
                    return ['k' => $k, 'label' => self::F[$k][0], 'type' => self::F[$k][1], 'hint' => self::F[$k][2], 'required' => in_array($k, $x[3], true)];
                }, $x[2])];
        }
        return $out;
    }

    private static function mask($v)
    {
        return yp_mask_secret((string)$v);
    }

    /** Yönetim görünümü (gizli alanlar maskeli) */
    public static function view(?Db $db = null)
    {
        $c = self::cfg($db);
        $vals = [];
        foreach (self::LIST as $id => $x) {
            foreach ($x[2] as $k) {
                $v = isset($c['vals'][$id][$k]) ? (string)$c['vals'][$id][$k] : '';
                $vals[$id][$k] = self::F[$k][1] === 'secret' ? self::mask($v) : $v;
            }
        }
        $st = Settings::get('ebelge_status', $db);
        return ['provider' => $c['provider'], 'env' => $c['env'], 'vals' => (object)$vals, 'configured' => self::configured($db),
            'lastTest' => is_array($st) && isset($st[$c['provider']]) ? $st[$c['provider']] : null];
    }

    /** Seçili entegratörün zorunlu alanları dolu mu? (none / gib: her zaman; reuse: Entegrasyonlar'daki kayıt) */
    public static function configured(?Db $db = null)
    {
        $c = self::cfg($db);
        $id = $c['provider'];
        if ($id === '') {
            return false;
        }
        $x = self::LIST[$id];
        if ($x[1] === 'reuse') {
            return Integrations::configured($id, $db);
        }
        foreach ($x[3] as $k) {
            if (!isset($c['vals'][$id][$k]) || trim((string)$c['vals'][$id][$k]) === '') {
                return false;
            }
        }
        return true;
    }

    /** Kullanılacak servis adresi (kayıtlı özel adres ya da ortamın varsayılanı) */
    public static function url(array $c, $id)
    {
        $x = self::LIST[$id];
        $u = isset($c['vals'][$id]['url']) ? trim((string)$c['vals'][$id]['url']) : '';
        return $u !== '' ? $u : $x[4][$c['env'] === 'canli' ? 1 : 0];
    }

    /** Özel servis adresi yalnız https ve yalnız o entegratörün alan adı (SSRF önlemi) */
    public static function urlOk($id, $u)
    {
        $suf = self::LIST[$id][5];
        $p = parse_url((string)$u);
        if (!$p || !isset($p['scheme'], $p['host']) || strtolower($p['scheme']) !== 'https' || isset($p['user']) || isset($p['pass']) || $suf === '') {
            return false;
        }
        $h = strtolower($p['host']);
        return $h === $suf || substr($h, -strlen('.' . $suf)) === '.' . $suf;
    }

    /**
     * Kaydet: {provider, env, vals:{alan:değer}} — vals seçili entegratörün alanlarıdır. Dönüş: değişen alan adları (audit için; değer yok)
     */
    public static function save(Db $db, array $staff, array $in)
    {
        $c = self::cfg($db);
        $id = isset($in['provider']) && is_string($in['provider']) ? $in['provider'] : $c['provider'];
        if ($id !== '' && !self::exists($id)) {
            throw HttpError::validation(['eb_provider' => 'Entegratör listede yok.']);
        }
        $changed = [];
        if ($id !== $c['provider']) {
            $changed[] = 'provider';
        }
        $c['provider'] = $id;
        if (isset($in['env'])) {
            $env = $in['env'] === 'canli' ? 'canli' : 'test';
            if ($env !== $c['env']) {
                $changed[] = 'env';
            }
            $c['env'] = $env;
        }
        $vals = isset($in['vals']) && is_array($in['vals']) ? $in['vals'] : [];
        $err = [];
        if ($id !== '') {
            foreach (self::LIST[$id][2] as $k) {
                if (!array_key_exists($k, $vals)) {
                    continue;
                }
                $v = is_scalar($vals[$k]) ? trim((string)$vals[$k]) : '';
                $type = self::F[$k][1];
                if ($type === 'secret' && ($v === '' || yp_is_masked_input($v))) {
                    continue; // boş / maskeli: eski değer korunur
                }
                if (strlen($v) > ($type === 'url' ? 300 : 200) || preg_match('/[\x00-\x1F\x7F]/', $v)) {
                    $err['eb_' . $k] = self::F[$k][0] . ': geçersiz değer.';
                    continue;
                }
                if ($type === 'url' && $v !== '' && !self::urlOk($id, $v)) {
                    $err['eb_' . $k] = 'Servis adresi https ile başlamalı ve ' . self::LIST[$id][5] . ' alan adında olmalı.';
                    continue;
                }
                $old = isset($c['vals'][$id][$k]) ? (string)$c['vals'][$id][$k] : '';
                if ($old !== $v) {
                    $changed[] = $k;
                }
                $c['vals'][$id][$k] = $v;
            }
        }
        if ($err) {
            throw HttpError::validation($err);
        }
        Settings::set('ebelge', $c, $staff['id'], $db);
        if ($changed) {
            $st = Settings::get('ebelge_status', $db);
            $st = is_array($st) ? $st : [];
            unset($st[$id]);
            Settings::set('ebelge_status', $st, null, $db);
        }
        Audit::log($db, $staff['id'], 'ebelge_save', 'settings', 'ebelge', ['provider' => $id, 'env' => $c['env'], 'fields' => array_values(array_unique($changed))]);
        return $changed;
    }

    /** "Bağlantıyı test et". Dönüş: ['ok' => bool|null (null = bu firmada kullanıcı bilgisi canlı gönderimde doğrulanır), 'msg' => …] */
    public static function test(Db $db, array $staff)
    {
        $c = self::cfg($db);
        $id = $c['provider'];
        if ($id === '') {
            throw new HttpError(422, 'Önce bir e-Belge entegratörü seçip kaydedin.', 'not_configured');
        }
        $x = self::LIST[$id];
        if ($x[1] === 'manual') {
            return self::done($db, $staff, $id, ['ok' => null, 'msg' => $x[6]]);
        }
        if ($x[1] === 'reuse') {
            if (!Integrations::configured($id, $db)) {
                throw new HttpError(422, $x[0] . ' bilgileri girilmemiş: Yönetim › Entegrasyonlar › ' . $x[0] . ' bölümünden girip kaydedin.', 'not_configured');
            }
            $r = Integrations::test($db, $staff, $id, '127.0.0.1', '');
            return self::done($db, $staff, $id, ['ok' => (bool)$r['ok'], 'msg' => $r['msg']]);
        }
        if (!self::configured($db)) {
            throw new HttpError(422, 'Önce ' . $x[0] . ' için zorunlu bilgileri (' . implode(', ', array_map(function ($k) {
                return self::F[$k][0];
            }, $x[3])) . ') yazıp kaydedin.', 'not_configured');
        }
        $v = $c['vals'][$id];
        $url = self::url($c, $id);
        $envTxt = $c['env'] === 'canli' ? 'canlı' : 'test';
        if (self::$testFn) {
            $r = call_user_func(self::$testFn, $id, $c);
        } elseif ($x[1] === 'login' && $id === 'izibiz') {
            $r = self::izibiz($url, (string)$v['user'], (string)$v['pass']);
        } elseif ($x[1] === 'login') {
            $r = self::mysoft($url, (string)$v['user'], (string)$v['pass'], isset($v['tenant']) ? (string)$v['tenant'] : '');
        } else {
            $r = self::reach($id, $url, $id === 'nes' ? (string)$v['apikey'] : '');
        }
        $r['msg'] = $x[0] . ' (' . $envTxt . ' ortamı): ' . $r['msg'];
        return self::done($db, $staff, $id, $r);
    }

    private static function done(Db $db, array $staff, $id, array $r)
    {
        $st = Settings::get('ebelge_status', $db);
        $st = is_array($st) ? $st : [];
        $st[$id] = ['ok' => $r['ok'], 'msg' => yp_str($r['msg'], 400), 't' => yp_now_ms()];
        Settings::set('ebelge_status', $st, null, $db);
        Audit::log($db, $staff['id'], 'ebelge_test', 'settings', 'ebelge', ['provider' => $id, 'ok' => $r['ok']]);
        return ['ok' => $r['ok'], 'msg' => $r['msg']];
    }

    /* ---------------- HTTP ---------------- */

    /** Ham gövdeli istek (SOAP). Yalnız https, yönlendirme izlenmez. $o: headers[], body, timeout */
    public static function http($method, $url, array $o = [])
    {
        $m = TestMock::get('ebelge');
        if ($m !== null) {
            return self::fake($m, $method, $url, $o);
        }
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'body' => '', 'error' => 'Sunucuda PHP cURL eklentisi yok.'];
        }
        $ch = curl_init();
        $opt = [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => isset($o['timeout']) ? (int)$o['timeout'] : 15,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => isset($o['headers']) ? $o['headers'] : [],
            CURLOPT_USERAGENT => 'yangpazar-ebelge/' . YP_VERSION];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $opt[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($method === 'POST') {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = isset($o['body']) ? (string)$o['body'] : '';
        }
        curl_setopt_array($ch, $opt);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $errno) {
            return ['code' => $code, 'body' => '', 'error' => function_exists('yp_curl_error_tr') ? yp_curl_error_tr($errno) : 'bağlantı hatası (' . $errno . ')'];
        }
        return ['code' => $code, 'body' => (string)$body, 'error' => ''];
    }

    /** Test sahtesi: istekler storage/test_ebelge.jsonl'e yazılır (şifre / anahtar YAZILMAZ) */
    public static function fake($mode, $method, $url, array $o = [])
    {
        $body = isset($o['body']) ? (string)$o['body'] : '';
        @file_put_contents(YP_STORAGE . '/test_ebelge.jsonl', json_encode(['method' => $method, 'url' => $url,
            'hasBody' => $body !== '', 'len' => strlen($body)], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        if ($mode === 'down') {
            return ['code' => 0, 'body' => '', 'error' => 'Bağlantı kurulamadı (sunucu yanıt vermiyor).'];
        }
        if ($mode === 'auth') {
            if (strpos($url, 'oauth') !== false) {
                return ['code' => 400, 'body' => '{"error":"invalid_grant"}', 'error' => ''];
            }
            if (stripos($body, 'LoginRequest') !== false) {
                return ['code' => 500, 'body' => '<soap:Envelope><soap:Body><soap:Fault><faultstring>Kullanici adi veya sifre hatali</faultstring></soap:Fault></soap:Body></soap:Envelope>', 'error' => ''];
            }
            return ['code' => 401, 'body' => '', 'error' => ''];
        }
        if (strpos($url, 'oauth') !== false) {
            return ['code' => 200, 'body' => '{"access_token":"TEST","token_type":"bearer","expires_in":3600}', 'error' => ''];
        }
        if (stripos($body, 'LoginRequest') !== false) {
            return ['code' => 200, 'body' => '<soap:Envelope><soap:Body><LoginResponse><SESSION_ID>TEST-SESSION</SESSION_ID></LoginResponse></soap:Body></soap:Envelope>', 'error' => ''];
        }
        return ['code' => 200, 'body' => '<?xml version="1.0"?><wsdl:definitions name="Test"></wsdl:definitions>', 'error' => ''];
    }

    private static function x($s)
    {
        return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** İzibiz AuthenticationWS Login: başarılıysa SESSION_ID döner (oturum hemen kapatılmaz; kısa sürede kendiliğinden düşer) */
    public static function izibiz($url, $user, $pass)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:wsdl="http://schemas.i2i.com/ei/wsdl">'
            . '<soapenv:Header/><soapenv:Body><wsdl:LoginRequest><REQUEST_HEADER><SESSION_ID>-1</SESSION_ID><APPLICATION_NAME>yangpazar</APPLICATION_NAME></REQUEST_HEADER>'
            . '<USER_NAME>' . self::x($user) . '</USER_NAME><PASSWORD>' . self::x($pass) . '</PASSWORD></wsdl:LoginRequest></soapenv:Body></soapenv:Envelope>';
        $r = self::http('POST', $url, ['headers' => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: ""'], 'body' => $xml]);
        if ($r['error'] !== '') {
            return ['ok' => false, 'msg' => 'Servise ulaşılamadı: ' . $r['error']];
        }
        if (preg_match('/<(?:\w+:)?SESSION_ID>\s*([^<\s]{4,})\s*</', $r['body'], $m) && $m[1] !== '-1') {
            return ['ok' => true, 'msg' => 'Giriş başarılı; kullanıcı adı ve şifre doğru.'];
        }
        $f = preg_match('/<(?:\w+:)?(?:faultstring|ERROR_SHORT_DES|ERROR_LONG_DES)>([^<]{1,200})</', $r['body'], $m) ? trim($m[1]) : '';
        return ['ok' => false, 'msg' => 'Giriş yapılamadı (HTTP ' . (int)$r['code'] . ')' . ($f !== '' ? ': ' . $f : '. Kullanıcı adını, şifreyi ve ortamı (test / canlı) kontrol edin.')];
    }

    /** Mysoft: OAuth password grant ile token alınabiliyor mu? */
    public static function mysoft($base, $user, $pass, $tenant)
    {
        $form = ['grant_type' => 'password', 'username' => $user, 'password' => $pass];
        if ($tenant !== '') {
            $form['tenantId'] = $tenant;
        }
        $r = self::http('POST', rtrim($base, '/') . '/oauth/token', ['headers' => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            'body' => http_build_query($form, '', '&')]);
        if ($r['error'] !== '') {
            return ['ok' => false, 'msg' => 'Servise ulaşılamadı: ' . $r['error']];
        }
        $j = json_decode($r['body'], true);
        if ($r['code'] >= 200 && $r['code'] < 300 && is_array($j) && !empty($j['access_token'])) {
            return ['ok' => true, 'msg' => 'Giriş başarılı; kullanıcı adı ve şifre doğru.'];
        }
        if (in_array($r['code'], [400, 401, 403], true)) {
            return ['ok' => false, 'msg' => 'Kullanıcı adı / şifre kabul edilmedi. Bilgileri ve ortamı (test / canlı) kontrol edin.'];
        }
        return ['ok' => false, 'msg' => 'Beklenmeyen yanıt (HTTP ' . (int)$r['code'] . '). Servis adresini entegratörünüze doğrulatın.'];
    }

    /** Servis adresine erişim: SOAP'ta WSDL, REST'te kök adres. Kullanıcı bilgisi bu firmalarda ilk gönderimde doğrulanır (ok = null). */
    public static function reach($id, $url, $apikey = '')
    {
        $h = $apikey !== '' ? ['Authorization: Bearer ' . $apikey, 'Accept: application/json'] : [];
        $r = self::http('GET', $id === 'nes' ? rtrim($url, '/') . '/' : $url . '?wsdl', ['headers' => $h]);
        if ($r['error'] !== '') {
            return ['ok' => false, 'msg' => 'Servise ulaşılamadı: ' . $r['error'] . '. Servis adresini ve sunucunuzun dış bağlantı iznini kontrol edin.'];
        }
        if ($id === 'nes' && ($r['code'] === 401 || $r['code'] === 403)) {
            return ['ok' => false, 'msg' => 'API anahtarı kabul edilmedi (HTTP ' . (int)$r['code'] . ').'];
        }
        if ($r['code'] >= 200 && $r['code'] < 500) {
            return ['ok' => null, 'msg' => 'Servis adresine ulaşıldı. Bu firmada kullanıcı adı ve şifre canlı test için ilk pusula gönderiminde doğrulanır; '
                . 'bilgileri girdikten sonra entegratörünüzle birlikte bir deneme pusulası gönderin.'];
        }
        return ['ok' => false, 'msg' => 'Servis yanıt vermedi (HTTP ' . (int)$r['code'] . ').'];
    }
}
