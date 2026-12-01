<?php
namespace YP;

if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Sms\Sms;

/**
 * 0.9 bildirim ve doğrulama politikası — TEK YER (sahibin kararı, docs/ISTEKLER-0.9.md §B).
 *
 * Kanallar: mail (e-posta), wa (WhatsApp Business), sms (NetGSM).
 * Olay grupları:
 *   order  siparişle ilgili olaylar (satın alma, teslimat, onay, itiraz, iptal/iade, EP kodu, Yang Borsası) → site bildirimi + dış kanallar
 *   money  para çekme sonucu (gönderildi / reddedildi)                                                    → site bildirimi + dış kanallar
 *   code   doğrulama kodu ve şifre sıfırlama (her zaman, tek kanal; Tfa / PassReset seçer)
 *   site   diğer her şey (hoş geldin, ilan onayı, bakiye yükleme, kimlik, şifre değişti, mesaj, çekiliş…) → YALNIZ site içi bildirim
 * Yönetim: grup × kanal anahtarları (settings.notify) + olay başına aç/kapat (settings.{mail,wa,sms}.ev[olay], varsayılan açık).
 * Bir dış kanal yalnız açık ve ayarlıysa (ready) ve üyenin o kanalda adresi varsa kullanılır.
 */
final class Channels
{
    const IDS = ['mail' => 'E-posta', 'wa' => 'WhatsApp', 'sms' => 'SMS'];
    const PHONE = ['wa', 'sms'];

    const GROUPS = [
        'order' => ['Siparişler', 'Satın alma, teslimat, alıcı onayı, itiraz, iptal / iade, EP kodu ve Yang Borsası'],
        'money' => ['Para çekme sonucu', '“Paranız gönderildi” ve “Çekim talebiniz reddedildi”'],
    ];
    const ORDER_EVS = ['order_new', 'sold', 'ready', 'delivered', 'autosoon', 'completed', 'confirmed', 'refund', 'cancel_s', 'dispute',
        'dispute_done', 'ep_code', 'borsa', 'call', 'borsa_off'];
    const MONEY_EVS = ['withdraw', 'withdraw_no'];
    const CODE_EVS = ['tfa', 'reset', 'test'];
    /** Doğrulama kodu / şifre sıfırlama için varsayılan kanal seçenekleri */
    const CODE_DEF = ['tfa' => 'wa', 'reset' => 'mail'];

    public static function label($ch)
    {
        return isset(self::IDS[$ch]) ? self::IDS[$ch] : (string)$ch;
    }

    /** order | money | code | site */
    public static function group($ev)
    {
        $ev = (string)$ev;
        if (in_array($ev, self::ORDER_EVS, true)) {
            return 'order';
        }
        if (in_array($ev, self::MONEY_EVS, true)) {
            return 'money';
        }
        return in_array($ev, self::CODE_EVS, true) ? 'code' : 'site';
    }

    /** Dış kanallara (e-posta / WhatsApp / SMS) gidebilen olay mı? */
    public static function external($ev)
    {
        return self::group($ev) !== 'site';
    }

    public static function cfg(Db $db, $ch)
    {
        $c = Settings::get(isset(self::IDS[$ch]) ? $ch : 'mail', $db);
        return is_array($c) ? $c : [];
    }

    /** settings.notify, varsayılanlarla birleştirilmiş */
    public static function policy(?Db $db = null)
    {
        $def = Settings::defaults()['notify'];
        $p = Settings::get('notify', $db);
        $out = $def;
        foreach (array_keys(self::GROUPS) as $g) {
            foreach (array_keys(self::IDS) as $ch) {
                if (isset($p[$g]) && is_array($p[$g]) && array_key_exists($ch, $p[$g])) {
                    $out[$g][$ch] = (bool)$p[$g][$ch];
                }
            }
        }
        foreach (self::CODE_DEF as $k => $d) {
            $out[$k] = isset($p[$k]) && isset(self::IDS[$p[$k]]) ? $p[$k] : $d;
        }
        return $out;
    }

    /** Kanal açık ve bu tür iletiyi gönderebilecek kadar ayarlı mı? */
    public static function ready(Db $db, $ch, $ev = 'note')
    {
        if ($ch === 'mail') {
            return !empty(self::cfg($db, 'mail')['on']);
        }
        if ($ch === 'wa') {
            $c = self::cfg($db, 'wa');
            return isset($c['provider']) && $c['provider'] === 'netgsm' ? false : Sms::canSend($c, $ev);
        }
        if ($ch === 'sms') {
            return Sms::smsReady(self::cfg($db, 'sms'));
        }
        return false;
    }

    /** Olay başına aç/kapat (settings.{kanal}.ev). Sipariş ve para çekme sonucu olayları varsayılan açıktır. */
    public static function evOn(array $cfg, $ev)
    {
        if (in_array($ev, self::CODE_EVS, true)) {
            return true;
        }
        if (isset($cfg['ev']) && is_array($cfg['ev']) && array_key_exists($ev, $cfg['ev'])) {
            return !empty($cfg['ev'][$ev]);
        }
        return self::external($ev);
    }

    /** Üyenin bu kanaldaki adresi ('' = yok) */
    public static function addr(array $u, $ch)
    {
        if ($ch === 'mail') {
            return (string)(isset($u['email']) ? $u['email'] : '');
        }
        return isset($u['tel']) && Sms::normalize($u['tel']) !== '' ? (string)$u['tel'] : '';
    }

    /**
     * Bir bildirim olayı hangi dış kanallardan gider? Site içi bildirim her zaman yazılır (Notify::send);
     * buradaki liste yalnız e-posta / WhatsApp / SMS içindir. 'site' grubunda her zaman boş.
     */
    public static function forEvent(Db $db, $ev, ?array $u = null)
    {
        $g = self::group($ev);
        if (!isset(self::GROUPS[$g])) {
            return [];
        }
        $pol = self::policy($db);
        $out = [];
        foreach (array_keys(self::IDS) as $ch) {
            if (empty($pol[$g][$ch]) || !self::evOn(self::cfg($db, $ch), $ev) || !self::ready($db, $ch, $ev)) {
                continue;
            }
            if ($u !== null && self::addr($u, $ch) === '') {
                continue;
            }
            $out[] = $ch;
        }
        return $out;
    }

    /**
     * Kod (giriş doğrulaması / şifre sıfırlama) için kanal sırası: önce üyenin tercihi, sonra yönetimin seçtiği varsayılan,
     * sonra kalanlar. Yalnız açık kanallar ve üyenin adresi olanlar.
     */
    public static function codeOrder(Db $db, array $u, $purpose, $pref = '')
    {
        $pol = self::policy($db);
        $ev = $purpose === 'reset' ? 'reset' : 'tfa';
        $first = $pol[$ev];
        $cand = array_unique(array_filter([(string)$pref, $first, 'mail', 'wa', 'sms']));
        $out = [];
        foreach ($cand as $ch) {
            if (isset(self::IDS[$ch]) && self::addr($u, $ch) !== '' && self::ready($db, $ch, $ev)) {
                $out[] = $ch;
            }
        }
        return $out;
    }

    /** Yönetim ekranı için özet */
    public static function view(Db $db)
    {
        $pol = self::policy($db);
        return [
            'channels' => array_map(function ($ch) use ($db) {
                return ['id' => $ch, 'name' => self::label($ch), 'ready' => self::ready($db, $ch), 'codeReady' => self::ready($db, $ch, 'tfa')];
            }, array_keys(self::IDS)),
            'groups' => array_map(function ($g) use ($pol) {
                return ['id' => $g, 'name' => self::GROUPS[$g][0], 'desc' => self::GROUPS[$g][1], 'on' => $pol[$g]];
            }, array_keys(self::GROUPS)),
            'tfa' => $pol['tfa'], 'reset' => $pol['reset'],
        ];
    }
}
