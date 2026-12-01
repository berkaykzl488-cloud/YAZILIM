<?php
namespace YP\Sms;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\TestMock;

/**
 * SMS — NetGSM REST v2 (0.9'da geri eklendi; 0.6.1'de kaldırılan sürümün devamı).
 *   POST https://api.netgsm.com.tr/sms/rest/v2/send   Authorization: Basic base64(kullanıcı kodu : API şifresi)
 *   gövde: {msgheader: onaylı SMS başlığı, encoding: "TR" (Türkçe karakter varsa), iysfilter: "0" (bilgilendirme), messages:[{msg, no}]}
 *   başarılı yanıt: {"code":"00","jobid":"…"}
 * Bilgiler (abone numarası / alt kullanıcı kodu, API şifresi, başlık) yalnız Yönetim › E-posta & SMS › SMS'ten girilir; settings.sms
 * bütünüyle şifreli saklanır. NOT: gerçek NetGSM hesabıyla denenmedi; yanıt kodları NetGSM belgesine göre eşlendi.
 * Testler: storage/test_mock.json {"netgsm":"ok"|"auth"|"header"|"down"} (YALNIZ YP_TEST=1 + test veritabanı) → sahte yanıt;
 * istekler storage/test_sms.jsonl dosyasına şifresiz yazılır.
 */
final class NetGsm implements Provider
{
    const URL = 'https://api.netgsm.com.tr/sms/rest/v2/send';
    /** Tek SMS: 160 karakter (Türkçe karakterli metinde 155); daha uzunu birden çok SMS olarak ücretlendirilir */
    const PART = 155;
    const MAX = 900;
    const ERRORS = [
        '20' => ['Mesaj metni hatalı ya da çok uzun.', false],
        '30' => ['NetGSM kullanıcı kodu / API şifresi hatalı ya da API erişimi kapalı (NetGSM panelinde IP kısıtını kontrol edin).', false],
        '40' => ['SMS başlığı (gönderici adı) NetGSM\'de tanımlı ya da onaylı değil.', false],
        '50' => ['İYS kontrollü gönderim hatası.', false],
        '51' => ['İYS marka bilgisi bulunamadı.', false],
        '60' => ['Hesapta tanımlı SMS paketi / kredi yok.', false],
        '70' => ['Hatalı istek (parametre eksik ya da hatalı).', false],
        '80' => ['Gönderim sınırı aşıldı; biraz sonra yeniden denenecek.', true],
        '85' => ['Aynı numaraya çok sık gönderim; biraz sonra yeniden denenecek.', true],
    ];
    private $s;
    private $http;

    public function __construct(array $settings, callable $http)
    {
        $this->s = $settings;
        $this->http = $http;
    }

    public static function configured(array $s)
    {
        foreach (['user', 'pass', 'header'] as $k) {
            if (!isset($s[$k]) || trim((string)$s[$k]) === '') {
                return false;
            }
        }
        return true;
    }

    public function name()
    {
        return 'netgsm';
    }

    /** Türkçe karakter (ğ, ş, ı …) içeren metin TR kodlamasıyla gider */
    public static function encoding($text)
    {
        return preg_match('/[^\x20-\x7E\r\n]/', (string)$text) ? 'TR' : '';
    }

    /** SMS metni: satır sonları boşluk, en çok MAX karakter */
    public static function clean($text)
    {
        $t = trim(preg_replace('/\s+/u', ' ', (string)$text));
        return mb_strlen($t, 'UTF-8') > self::MAX ? rtrim(mb_substr($t, 0, self::MAX - 1, 'UTF-8')) . '…' : $t;
    }

    public static function parts($text)
    {
        $n = mb_strlen((string)$text, 'UTF-8');
        return $n <= 160 && self::encoding($text) === '' ? 1 : max(1, (int)ceil($n / self::PART));
    }

    public function send($to, $text, array $meta = [])
    {
        $msg = self::clean($text);
        $r = call_user_func($this->http, 'POST', self::URL, [
            'headers' => ['Authorization: Basic ' . base64_encode(trim((string)$this->s['user']) . ':' . (string)$this->s['pass'])],
            'json'    => [
                'msgheader' => trim((string)$this->s['header']),
                'encoding'  => self::encoding($msg),
                'iysfilter' => '0',
                'messages'  => [['msg' => $msg, 'no' => (string)$to]],
            ],
            'timeout' => 15,
            'connect_timeout' => 8,
        ]);
        if ($r['error'] !== '') {
            return ['ok' => false, 'id' => null, 'error' => 'NetGSM sunucusuna ulaşılamadı: ' . $r['error'], 'retry' => true];
        }
        $j = is_array($r['json']) ? $r['json'] : [];
        $code = isset($j['code']) ? (string)$j['code'] : '';
        if ($r['code'] >= 200 && $r['code'] < 300 && $code === '00') {
            return ['ok' => true, 'id' => isset($j['jobid']) ? (string)$j['jobid'] : null, 'error' => '', 'retry' => false];
        }
        if (isset(self::ERRORS[$code])) {
            return ['ok' => false, 'id' => null, 'error' => self::ERRORS[$code][0] . ' (kod ' . $code . ')', 'retry' => self::ERRORS[$code][1]];
        }
        if ((int)$r['code'] === 401 || (int)$r['code'] === 403) {
            return ['ok' => false, 'id' => null, 'error' => self::ERRORS['30'][0], 'retry' => false];
        }
        $retry = $code === '' && ((int)$r['code'] === 0 || (int)$r['code'] === 429 || (int)$r['code'] >= 500);
        return ['ok' => false, 'id' => null, 'error' => 'NetGSM yanıtı (HTTP ' . (int)$r['code'] . ($code !== '' ? ', kod ' . yp_str($code, 8) : '') . ').', 'retry' => $retry];
    }

    /** Varsayılan HTTP katmanı: yp_http; testte (storage/test_mock.json "netgsm") sahte yanıt */
    public static function http($method, $url, array $o = [])
    {
        $m = TestMock::get('netgsm');
        if ($m === null) {
            return yp_http($method, $url, $o);
        }
        return self::fake($m, $method, $url, $o);
    }

    public static function fake($mode, $method, $url, array $o = [])
    {
        @file_put_contents(YP_STORAGE . '/test_sms.jsonl', json_encode(['method' => $method, 'url' => $url,
            'auth' => isset($o['headers'][0]) ? substr($o['headers'][0], 0, 21) : '', 'json' => isset($o['json']) ? $o['json'] : null],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        $res = function ($code, array $j) {
            return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => json_encode($j), 'json' => $j, 'error' => ''];
        };
        if ($mode === 'down') {
            return ['ok' => false, 'code' => 0, 'body' => '', 'json' => null, 'error' => 'Bağlantı kurulamadı (sunucu yanıt vermiyor).'];
        }
        if ($mode === 'auth') {
            return $res(200, ['code' => '30', 'description' => 'invalid credentials']);
        }
        if ($mode === 'header') {
            return $res(200, ['code' => '40', 'description' => 'invalid header']);
        }
        return $res(200, ['code' => '00', 'jobid' => 'TEST' . bin2hex(random_bytes(6)), 'description' => 'queued']);
    }
}
