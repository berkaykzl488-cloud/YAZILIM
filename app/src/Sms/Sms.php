<?php
namespace YP\Sms;

if (!defined('YP_APP')) { http_response_code(404); exit; }

/**
 * Telefon kanalları fabrikası ve numara biçimi (0.9).
 *   wa   WhatsApp Business Cloud API (Meta) — settings.wa, outbox.channel='wa', users.tfa='wa'
 *   sms  NetGSM SMS                         — settings.sms, outbox.channel='sms', users.tfa='sms'
 * (0.6.1–0.8'de iç ad "sms" WhatsApp'tı; göç 0010 ayarları, kuyruk satırlarını ve üye tercihlerini 'wa'ya taşır.)
 *
 * WhatsApp ileti türleri (Meta şablon kategorileri):
 *   otp  doğrulama kodu ve deneme mesajı → Kimlik doğrulama (Authentication) şablonu, her zaman (kanal açıksa)
 *   note diğer bildirimler            → Yardımcı program (Utility) şablonu; yalnız "bildirimler de gitsin" açık ve şablon adı varsa
 *   mkt  kampanya / geri kazanım       → Pazarlama (Marketing) şablonu; yalnız ayrı bir pazarlama şablonu adı yazılmışsa
 */
final class Sms
{
    /** Testler için: fn(array $settings): ?Provider (settings['provider'] whatsapp | netgsm) */
    public static $factory = null;

    const LABEL = 'WhatsApp';
    const OTP_EVS = ['tfa', 'test', 'reset']; // reset: şifre sıfırlama kodu (P6) — kimlik doğrulama şablonuyla
    const MKT_EVS = ['winback'];

    public static function providers()
    {
        return ['whatsapp' => 'WhatsApp Business (Meta Cloud API)', 'netgsm' => 'NetGSM (SMS)'];
    }

    /** @return Provider|null — settings.wa (WhatsApp) ya da settings.sms (NetGSM) */
    public static function fromSettings(array $s, ?callable $http = null)
    {
        if (self::$factory) {
            return call_user_func(self::$factory, $s);
        }
        if (isset($s['provider']) && $s['provider'] === 'netgsm') {
            return NetGsm::configured($s) ? new NetGsm($s, $http ?: [NetGsm::class, 'http']) : null;
        }
        if (!WhatsApp::configured($s)) {
            return null;
        }
        return new WhatsApp($s, $http ?: [WhatsApp::class, 'http']);
    }

    /** otp | note | mkt */
    public static function kind($ev)
    {
        if (in_array((string)$ev, self::OTP_EVS, true)) {
            return 'otp';
        }
        return in_array((string)$ev, self::MKT_EVS, true) ? 'mkt' : 'note';
    }

    /** WhatsApp: bu olay için ileti kuyruğa alınabilir mi? (kanal açık + o türün şablonu ayarlı). $s = settings.wa */
    public static function canSend(array $s, $ev)
    {
        if (empty($s['on'])) {
            return false;
        }
        if (isset($s['provider']) && $s['provider'] === 'netgsm') {
            return self::smsReady($s);
        }
        $k = self::kind($ev);
        if ($k === 'otp') {
            return trim((string)(isset($s['wa_otp_tpl']) ? $s['wa_otp_tpl'] : '')) !== '';
        }
        if ($k === 'mkt') {
            return trim((string)(isset($s['wa_mkt_tpl']) ? $s['wa_mkt_tpl'] : '')) !== '';
        }
        return !empty($s['wa_note_on']) && trim((string)(isset($s['wa_note_tpl']) ? $s['wa_note_tpl'] : '')) !== '';
    }

    /** NetGSM: açık ve bilgileri tam mı? $s = settings.sms */
    public static function smsReady(array $s)
    {
        return !empty($s['on']) && NetGsm::configured($s);
    }

    /** "0555 111 22 33" / "+905551112233" → "5551112233" (geçersizse '') — NetGSM bu biçimi kullanır */
    public static function normalize($tel)
    {
        $d = preg_replace('/\D/', '', (string)$tel);
        if (strlen($d) === 12 && strncmp($d, '90', 2) === 0) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 11 && $d[0] === '0') {
            $d = substr($d, 1);
        }
        return preg_match('/^5[0-9]{9}$/', $d) ? $d : '';
    }

    /** WhatsApp için E.164, + olmadan: "0555 111 22 33" → "905551112233" (geçersizse '') */
    public static function e164($tel)
    {
        $d = self::normalize($tel);
        return $d === '' ? '' : '90' . $d;
    }
}
