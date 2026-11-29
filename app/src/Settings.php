<?php
namespace YP;

if (!defined('YP_APP')) { http_response_code(404); exit; }

/**
 * settings tablosu: k → JSON. Gizli anahtarlar bütünüyle yp_encrypt ile şifrelenir.
 * 0.9 kanal adları: mail = e-posta, wa = WhatsApp Business (Meta), sms = NetGSM SMS (0.6.1'de "sms" WhatsApp'tı; göç 0010 taşır).
 */
final class Settings
{
    private static $cache = [];

    /** Bütünüyle şifreli saklanan anahtarlar. paytr/parasut/bizimhesap/google: Yönetim › Entegrasyonlar (P3, tek kaynak) */
    const SECRET_KEYS = ['mail', 'sms', 'wa', 'paytr', 'parasut', 'bizimhesap', 'google', 'ebelge'];

    /** Varsayılan Mal / Hizmet açıklaması (yalnız iç muhasebe; üye görmez). {banka} {iban} {uye} değişkenleri */
    const EGP_DESC = '213 Sayılı VUK Md. 234 kapsamında vergi mükellefi olmayan gerçek kişiden dijital oyun içi varlık / yang / item tedariki ve bakiye ödemesi ({banka} - {iban})';

    public static function defaults()
    {
        return [
            'site' => [
                'siteName' => 'yangpazar.com', 'slogan' => 'Oyuncu pazaryeri', 'siteUrl' => '', 'commission' => 8, 'popupOn' => true,
                'popupDelay' => 1.5, 'autoConfirm' => 24, 'minWithdraw' => 50, 'moderation' => false, 'whatsapp' => '',
                'supportHours' => '7/24', 'wheelOn' => true, 'ptRate' => 100, 'refOn' => true, 'refBonus' => 25, 'refFriend' => 10,
                // 0.9: giriş kodu yalnız yeni / tanınmayan cihazda istenir; cihaz tfaTrustDays gün (her girişte uzar) hatırlanır.
                // tfaDevice=false: 2 adımlı doğrulamayı açan üyeye her girişte kod sorulur.
                'tfaOn' => true, 'tfaDevice' => true, 'tfaTrustDays' => 365,
                // P3: üye başına günlük çekim üst sınırı (TL, 0 = sınırsız; açılış haftası sınırı için)
                'wdDailyMax' => 0,
            ],
            // P3 para çekme
            'tc' => ['req' => true],
            'wdFee' => ['on' => false, 'type' => 'sabit', 'val' => 0, 'min' => 0, 'max' => 0],
            // e-Gider Pusulası (yalnız yönetim). Düzenleyen (şirket) bilgileri tek kaynaktan gelir: settings.company.
            // Seri ve şirket bilgisi girilmeden pusula oluşturulmaz (0.9: örnek değerler kaldırıldı). Entegratör: settings.ebelge (şifreli).
            'egp' => [
                'on' => true, 'autoOnApprove' => true, 'seri' => '', 'stopaj' => 0, 'unit' => 'Adet', 'note' => '',
                'descTpl' => self::EGP_DESC,
            ],
            // e-Belge entegratörü (app/src/EBelge/Connectors.php): seçilen firma, ortam ve her firmanın API bilgileri
            'ebelge' => ['provider' => '', 'env' => 'test', 'vals' => []],
            // 0.9 bildirim politikası (app/src/Channels.php): dış kanallar yalnız sipariş ve para çekme sonucu için
            'notify' => [
                'order' => ['mail' => true, 'wa' => true, 'sms' => false],
                'money' => ['mail' => true, 'wa' => true, 'sms' => false],
                'tfa' => 'wa', 'reset' => 'mail',
            ],
            'etbis' => ['on' => false, 'url' => '', 'code' => '', 'date' => '', 'img' => ''],
            'mail' => [
                'on' => false, 'provider' => '', 'from' => '', 'fromName' => '', 'hourly' => 80, 'fallback' => false,
                'brevo_key' => '', 'mailjet_key' => '', 'mailjet_secret' => '',
                'smtp_host' => '', 'smtp_port' => 587, 'smtp_sec' => 'tls', 'smtp_user' => '', 'smtp_pass' => '',
                'ev' => [],
            ],
            // WhatsApp Business Cloud API (Meta). Ayrıntı: app/src/Sms/WhatsApp.php
            'wa' => [
                'on' => false, 'provider' => 'whatsapp', 'wa_phone_id' => '', 'wa_waba_id' => '', 'wa_token' => '',
                'wa_otp_tpl' => 'yangpazar_kod', 'wa_otp_lang' => 'tr',
                'wa_note_on' => false, 'wa_note_tpl' => 'yangpazar_bildirim', 'wa_note_lang' => 'tr',
                'wa_mkt_tpl' => '', 'wa_mkt_lang' => 'tr',
                'hourly' => 60, 'userPrice' => 0, 'ev' => [],
            ],
            // SMS (NetGSM). Ayrıntı: app/src/Sms/NetGsm.php. Bilgiler yalnız panelden girilir, şifreli saklanır.
            'sms' => [
                'on' => false, 'provider' => 'netgsm', 'user' => '', 'pass' => '', 'header' => '', 'hourly' => 60, 'ev' => [],
            ],
            'demo_mode' => 0,
        ];
    }

    public static function clearCache()
    {
        self::$cache = [];
    }

    public static function get($k, ?Db $db = null)
    {
        if (array_key_exists($k, self::$cache)) {
            return self::$cache[$k];
        }
        $db = $db ?: Db::main();
        $row = $db->one('SELECT v, secret FROM {settings} WHERE k=?', [$k]);
        $def = self::defaults();
        $val = isset($def[$k]) ? $def[$k] : null;
        if ($row) {
            $json = (int)$row['secret'] ? yp_decrypt($row['v']) : $row['v'];
            $v = json_decode($json, true);
            if (is_array($val) && is_array($v)) {
                $val = array_replace($val, $v);
            } elseif ($v !== null) {
                $val = $v;
            }
        }
        self::$cache[$k] = $val;
        return $val;
    }

    public static function set($k, $value, $byId = null, ?Db $db = null)
    {
        $db = $db ?: Db::main();
        $secret = in_array($k, self::SECRET_KEYS, true);
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db->upsert('settings', [
            'k' => $k, 'v' => $secret ? yp_encrypt($json) : $json, 'secret' => $secret ? 1 : 0,
            'updated_at' => yp_now_ms(), 'updated_by' => $byId,
        ], ['k']);
        unset(self::$cache[$k]);
    }

    /** Herkese açık ayarlar (boot.set) — sır içermez */
    public static function publicSet(?Db $db = null)
    {
        $s = self::get('site', $db);
        $mail = self::get('mail', $db);
        $out = $s;
        unset($out['tfaTrustMin']);
        $out['mailOn'] = !empty($mail['on']);
        // 0.9: doğrulama kodu gönderilebilen telefon kanalları
        $out['waOn'] = Channels::ready($db, 'wa', 'tfa');
        $out['smsOn'] = Channels::ready($db, 'sms', 'tfa');
        $out['demoMode'] = (bool)self::get('demo_mode', $db);
        // P3: para çekme ücreti ve kesinti oranı (üyeye yalnız "İşlem ücreti" ve "Vergi kesintisi" olarak gösterilir)
        $out['wdFee'] = self::get('wdFee', $db);
        $egp = self::get('egp', $db);
        $out['wdTax'] = !empty($egp['on']) ? max(0, (float)$egp['stopaj']) : 0;
        $tc = self::get('tc', $db);
        $out['tc'] = ['req' => !empty($tc['req']), 'url' => ''];
        $out['etbis'] = self::get('etbis', $db);
        $out['googleOn'] = Google::enabled($db); // "Google ile devam et" düğmesi (Client ID/Secret girilmiş ve açık)
        return $out;
    }
}
