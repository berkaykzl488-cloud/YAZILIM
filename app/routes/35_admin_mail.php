<?php
/**
 * E-posta, WhatsApp ve SMS ayarları (P6'dan öne çekildi: 2FA için gerekli; 0.9: NetGSM SMS geri geldi). Yetki: [sms]
 * (ekranda "E-posta & SMS"). Gizli alanlar maskeli döner; boş ya da maskeli gönderilen gizli alan mevcut değeri KORUR.
 * P8b: gönderim altyapısını (sağlayıcı, sunucu, anahtar, hesap bilgileri) yalnız yönetici değiştirir (403 admin_only).
 *   GET  admin/settings/mail      üç kanalın ayarları (maskeli), bildirim politikası, giriş doğrulaması, istatistik
 *   PUT  admin/settings/mail      e-posta
 *   PUT  admin/settings/wa        WhatsApp (wa_phone_id, wa_token, şablon adları …)   POST admin/wa/check · admin/wa/test
 *   PUT  admin/settings/sms       SMS / NetGSM (user, pass, header)                     POST admin/sms/test
 *   PUT  admin/settings/notify    bildirim politikası: hangi olay grubu hangi kanaldan (Channels)
 *   PUT  admin/settings/tfa       giriş doğrulaması: kod yalnız yeni cihazda + kaç gün hatırlansın
 *   POST admin/users/{id}/devices-reset   üyenin tanınan cihazlarını siler [uye]
 *   GET  admin/outbox?ch=mail|wa|sms
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Audit;
use YP\Auth;
use YP\Db;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Mail\Mime;
use YP\Channels;
use YP\Ids;
use YP\Mailer;
use YP\Outbox;
use YP\RateLimit;
use YP\Settings;
use YP\Sms\NetGsm;
use YP\Sms\Sms;
use YP\Sms\WhatsApp;
use YP\Templates;
use YP\V;

return function (Router $r) {
    $S = function ($perm) {
        return ['auth' => 'staff', 'perm' => $perm];
    };
    $secretMail = ['brevo_key', 'mailjet_key', 'mailjet_secret', 'smtp_pass'];
    $secretWa = ['wa_token'];
    $secretSms = ['pass'];
    $mask = function (array $s, array $secret) {
        foreach ($secret as $k) {
            $s[$k] = isset($s[$k]) && $s[$k] !== '' ? ($k === 'smtp_pass' ? '••••' : yp_mask_secret($s[$k])) : '';
        }
        return $s;
    };
    $keep = function (array $old, array $in, array $secret) {
        foreach ($secret as $k) {
            if (!isset($in[$k]) || !is_string($in[$k]) || $in[$k] === '' || yp_is_masked_input($in[$k])) {
                $in[$k] = isset($old[$k]) ? $old[$k] : '';
            }
        }
        return $in;
    };
    $evs = function ($v) {
        $out = [];
        if (is_array($v)) {
            foreach ($v as $k => $on) {
                if (is_string($k) && preg_match('/^[a-z_]{2,30}$/', $k)) {
                    $out[$k] = yp_bool($on);
                }
            }
        }
        return $out;
    };

    $page = function (Db $db) use ($mask, $secretMail, $secretWa, $secretSms) {
        $last = $db->one("SELECT status, last_error, provider, sent_at, created_at FROM {outbox} WHERE channel='mail' ORDER BY id DESC LIMIT 1");
        return [
            'mail' => $mask(Settings::get('mail', $db), $secretMail),
            'wa' => $mask(Settings::get('wa', $db), $secretWa),
            'sms' => $mask(Settings::get('sms', $db), $secretSms),
            'providers' => ['mail' => Mailer::providers(), 'phone' => Sms::providers()],
            'policy' => Channels::view($db),
            'tfa' => ['device' => \YP\Tfa::deviceMode($db), 'days' => \YP\Tfa::trustDays($db), 'maxDays' => \YP\Tfa::TRUST_MAX_DAYS],
            'admin' => \YP\Perm::isAdmin(Auth::$user),
            'stats' => [
                'mailLastHour' => Outbox::sentLastHour($db, 'mail'), 'waLastHour' => Outbox::sentLastHour($db, 'wa'),
                'smsLastHour' => Outbox::sentLastHour($db, 'sms'),
                'queued' => (int)$db->val("SELECT COUNT(*) FROM {outbox} WHERE status='queued'"), 'last' => $last,
            ],
        ];
    };

    $r->get('admin/settings/mail', function (Req $q, Db $db) use ($page) {
        return ['data' => $page($db)];
    }, $S('sms'));

    $r->put('admin/settings/mail', function (Req $q, Db $db) use ($mask, $keep, $secretMail, $evs) {
        $in = $q->body();
        $v = new V($in);
        $old = Settings::get('mail', $db);
        $new = $old;
        $new['on'] = $v->bool('on', !empty($old['on']));
        $new['provider'] = $v->oneOf('provider', array_keys(Mailer::providers()), $old['provider']);
        $new['from'] = $v->has('from') ? (string)$v->email('from', false) : $old['from'];
        $new['fromName'] = $v->has('fromName') ? $v->str('fromName', 0, 80) : $old['fromName'];
        $new['hourly'] = $v->int('hourly', 1, 100000, (int)$old['hourly']);
        $new['fallback'] = $v->bool('fallback', !empty($old['fallback']));
        $new['smtp_host'] = $v->has('smtp_host') ? $v->str('smtp_host', 0, 120, '/^[A-Za-z0-9.\-]*$/', 'Sunucu adı geçersiz.') : $old['smtp_host'];
        $new['smtp_port'] = $v->int('smtp_port', 1, 65535, (int)$old['smtp_port']);
        $new['smtp_sec'] = $v->oneOf('smtp_sec', ['tls', 'ssl', ''], $old['smtp_sec']);
        $new['smtp_user'] = $v->has('smtp_user') ? $v->str('smtp_user', 0, 190) : $old['smtp_user'];
        foreach ($secretMail as $k) {
            if (isset($in[$k]) && !is_string($in[$k])) {
                $v->err($k, 'Geçersiz değer.');
            } elseif (isset($in[$k]) && strlen($in[$k]) > 300) {
                $v->err($k, 'Çok uzun.');
            }
        }
        if ($v->has('ev')) {
            $new['ev'] = $evs($in['ev']);
        }
        $v->done();
        $new = $keep($old, array_merge($new, array_intersect_key($in, array_flip($secretMail))), $secretMail);
        // P8b: gönderim altyapısını (sağlayıcı, sunucu, anahtar, gönderen) yalnız yönetici değiştirir; aksi halde [sms] yetkilisi
        // yöneticinin şifre sıfırlama / doğrulama e-postalarını kendi sunucusuna yönlendirebilirdi.
        $transport = array_merge(['provider', 'from', 'fallback', 'smtp_host', 'smtp_port', 'smtp_sec', 'smtp_user'], $secretMail);
        if (!\YP\Perm::isAdmin(Auth::$user)) {
            foreach ($transport as $k) {
                if ((isset($old[$k]) ? $old[$k] : null) != (isset($new[$k]) ? $new[$k] : null)) {
                    throw new HttpError(403, 'E-posta sağlayıcısını, sunucusunu, anahtarlarını ve gönderen adresini yalnız yönetici değiştirebilir.', 'admin_only', ['field' => $k]);
                }
            }
        }
        if ($new['on'] && !Mime::validAddr($new['from'])) {
            throw HttpError::validation(['from' => 'E-posta gönderimini açmak için gönderen adresini yazın (sağlayıcıda doğrulanmış olmalı).']);
        }
        if ($new['on'] && $new['provider'] === '' && empty($new['fallback'])) {
            throw HttpError::validation(['provider' => 'Bir e-posta sağlayıcısı seçin (Brevo önerilir).']);
        }
        Settings::set('mail', $new, Auth::$user['id'], $db);
        Audit::log($db, Auth::$user['id'], 'settings_mail', 'settings', 'mail', ['provider' => $new['provider'], 'on' => $new['on']]);
        return ['msg' => 'E-posta ayarları kaydedildi.', 'data' => ['mail' => $mask($new, $secretMail)]];
    }, $S('ui:form:mailset'));

    $r->put('admin/settings/wa', function (Req $q, Db $db) use ($mask, $keep, $secretWa, $evs) {
        $in = $q->body();
        foreach (['wa_otp_tpl', 'wa_note_tpl', 'wa_mkt_tpl'] as $k) {
            if (isset($in[$k]) && is_string($in[$k])) {
                $in[$k] = strtolower(trim($in[$k]));
            }
        }
        $v = new V($in);
        $old = Settings::get('wa', $db);
        $new = $old;
        $tplRx = '/^[a-z0-9_]{1,512}$/';
        $tplMsg = 'Şablon adı yalnız küçük harf, rakam ve alt çizgi (_) içerebilir (ör. yangpazar_kod).';
        $langRx = '/^[a-z]{2,3}(_[A-Z]{2,4})?$/';
        $langMsg = 'Dil kodu tr, en veya en_US gibi olmalı.';
        $new['on'] = $v->bool('on', !empty($old['on']));
        $new['provider'] = 'whatsapp';
        $new['wa_phone_id'] = $v->has('wa_phone_id') ? $v->str('wa_phone_id', 0, 30, '/^\d{5,30}$/', 'Telefon numarası kimliği yalnız rakamlardan oluşur (Meta › WhatsApp › API Kurulumu).') : $old['wa_phone_id'];
        $new['wa_waba_id'] = $v->has('wa_waba_id') ? $v->str('wa_waba_id', 0, 30, '/^\d{5,30}$/', 'WhatsApp işletme hesabı kimliği yalnız rakamlardan oluşur.') : $old['wa_waba_id'];
        $new['wa_otp_tpl'] = $v->has('wa_otp_tpl') ? $v->str('wa_otp_tpl', 1, 512, $tplRx, $tplMsg) : $old['wa_otp_tpl'];
        $new['wa_otp_lang'] = $v->has('wa_otp_lang') ? $v->str('wa_otp_lang', 2, 10, $langRx, $langMsg) : $old['wa_otp_lang'];
        $new['wa_note_on'] = $v->bool('wa_note_on', !empty($old['wa_note_on']));
        $new['wa_note_tpl'] = $v->has('wa_note_tpl') ? $v->str('wa_note_tpl', 0, 512, $tplRx, $tplMsg) : $old['wa_note_tpl'];
        $new['wa_note_lang'] = $v->has('wa_note_lang') ? $v->str('wa_note_lang', 2, 10, $langRx, $langMsg) : $old['wa_note_lang'];
        $new['wa_mkt_tpl'] = $v->has('wa_mkt_tpl') ? $v->str('wa_mkt_tpl', 0, 512, $tplRx, $tplMsg) : $old['wa_mkt_tpl'];
        $new['wa_mkt_lang'] = $v->has('wa_mkt_lang') ? $v->str('wa_mkt_lang', 2, 10, $langRx, $langMsg) : $old['wa_mkt_lang'];
        $new['hourly'] = $v->int('hourly', 1, 100000, (int)$old['hourly']);
        $up = $v->has('userPrice') ? yp_money($in['userPrice']) : (float)$old['userPrice'];
        if ($up === null || $up < 0) {
            $v->err('userPrice', 'Tutar geçersiz.');
        }
        $new['userPrice'] = $up;
        if ($v->has('ev')) {
            $new['ev'] = $evs($in['ev']);
        }
        if (isset($in['wa_token']) && (!is_string($in['wa_token']) || strlen($in['wa_token']) > 1000 || preg_match('/\s/', trim($in['wa_token'])))) {
            $v->err('wa_token', 'Erişim anahtarı geçersiz (boşluk içermemeli).');
        }
        $v->done();
        if (isset($in['wa_token']) && is_string($in['wa_token'])) {
            $in['wa_token'] = trim($in['wa_token']);
        }
        $new = $keep($old, array_merge($new, array_intersect_key($in, ['wa_token' => 1])), $secretWa);
        unset($new['header'], $new['user'], $new['pass']); // eski NetGSM alanları
        if (!\YP\Perm::isAdmin(Auth::$user)) { // P8b: WhatsApp hesabını (numara kimliği, işletme hesabı, anahtar) yalnız yönetici değiştirir
            foreach (['wa_phone_id', 'wa_waba_id', 'wa_token'] as $k) {
                if ((isset($old[$k]) ? (string)$old[$k] : '') !== (isset($new[$k]) ? (string)$new[$k] : '')) {
                    throw new HttpError(403, 'WhatsApp hesap bilgilerini (numara kimliği, işletme hesabı, erişim anahtarı) yalnız yönetici değiştirebilir.', 'admin_only', ['field' => $k]);
                }
            }
        }
        if ($new['on'] && ($new['wa_phone_id'] === '' || $new['wa_token'] === '' || $new['wa_otp_tpl'] === '')) {
            throw HttpError::validation(['wa_phone_id' => 'WhatsApp\'ı açmak için Telefon numarası kimliği, erişim anahtarı ve doğrulama kodu şablonunun adı gerekli.']);
        }
        if ($new['wa_note_on'] && $new['wa_note_tpl'] === '') {
            throw HttpError::validation(['wa_note_tpl' => 'Bildirimleri WhatsApp\'tan göndermek için Meta\'da onaylı bildirim şablonunun adını yazın.']);
        }
        Settings::set('wa', $new, Auth::$user['id'], $db);
        Audit::log($db, Auth::$user['id'], 'settings_wa', 'settings', 'wa', ['provider' => 'whatsapp', 'on' => $new['on'], 'note' => $new['wa_note_on']]);
        return ['msg' => 'WhatsApp ayarları kaydedildi.', 'data' => ['wa' => $mask($new, $secretWa)]];
    }, $S('sms'));

    // SMS (NetGSM): kullanıcı kodu (abone no / API alt kullanıcısı), API şifresi, onaylı SMS başlığı
    $r->put('admin/settings/sms', function (Req $q, Db $db) use ($mask, $keep, $secretSms, $evs) {
        $in = $q->body();
        $v = new V($in);
        $old = Settings::get('sms', $db);
        $new = $old;
        $new['on'] = $v->bool('on', !empty($old['on']));
        $new['provider'] = 'netgsm';
        $new['user'] = $v->has('user') ? $v->str('user', 0, 40, '/^[A-Za-z0-9_.\-]*$/', 'Kullanıcı kodu yalnız harf, rakam, nokta, tire ve alt çizgi içerebilir (ör. 850xxxxxxx).') : (string)$old['user'];
        $new['header'] = $v->has('header') ? $v->str('header', 0, 11, '/^[\p{L}0-9 .\-]*$/u', 'SMS başlığı en çok 11 karakter; NetGSM\'de onaylı başlığınızı aynen yazın.') : (string)$old['header'];
        $new['hourly'] = $v->int('hourly', 1, 100000, (int)$old['hourly']);
        if ($v->has('ev')) {
            $new['ev'] = $evs($in['ev']);
        }
        if (isset($in['pass']) && (!is_string($in['pass']) || strlen($in['pass']) > 200 || preg_match('/[\x00-\x1F]/', $in['pass']))) {
            $v->err('pass', 'API şifresi geçersiz.');
        }
        $v->done();
        $new = $keep($old, array_merge($new, array_intersect_key($in, ['pass' => 1])), $secretSms);
        if (!\YP\Perm::isAdmin(Auth::$user)) { // P8b: SMS hesap bilgilerini yalnız yönetici değiştirir
            foreach (['user', 'pass', 'header'] as $k) {
                if ((isset($old[$k]) ? (string)$old[$k] : '') !== (isset($new[$k]) ? (string)$new[$k] : '')) {
                    throw new HttpError(403, 'SMS hesap bilgilerini (kullanıcı kodu, API şifresi, başlık) yalnız yönetici değiştirebilir.', 'admin_only', ['field' => $k]);
                }
            }
        }
        if ($new['on'] && !NetGsm::configured($new)) {
            throw HttpError::validation(['user' => 'SMS\'i açmak için NetGSM kullanıcı kodu, API şifresi ve SMS başlığı gerekli.']);
        }
        Settings::set('sms', $new, Auth::$user['id'], $db);
        Audit::log($db, Auth::$user['id'], 'settings_sms', 'settings', 'sms', ['provider' => 'netgsm', 'on' => $new['on']]);
        return ['msg' => 'SMS ayarları kaydedildi.', 'data' => ['sms' => $mask($new, $secretSms)]];
    }, $S('ui:form:smsset'));

    // Bildirim politikası: {order:{mail,wa,sms}, money:{…}, tfa:'wa'|'sms'|'mail', reset:'mail'|'wa'|'sms'}
    $r->put('admin/settings/notify', function (Req $q, Db $db) use ($page) {
        $in = $q->body();
        $p = Channels::policy($db);
        foreach (array_keys(Channels::GROUPS) as $g) {
            if (isset($in[$g]) && is_array($in[$g])) {
                foreach (array_keys(Channels::IDS) as $ch) {
                    if (array_key_exists($ch, $in[$g])) {
                        $p[$g][$ch] = yp_bool($in[$g][$ch]);
                    }
                }
            }
        }
        foreach (array_keys(Channels::CODE_DEF) as $k) {
            if (isset($in[$k])) {
                if (!is_string($in[$k]) || !isset(Channels::IDS[$in[$k]])) {
                    throw HttpError::validation([$k => 'Kanal geçersiz.']);
                }
                $p[$k] = $in[$k];
            }
        }
        Settings::set('notify', $p, Auth::$user['id'], $db);
        Audit::log($db, Auth::$user['id'], 'settings_notify', 'settings', 'notify', $p);
        return ['msg' => 'Bildirim kanalları kaydedildi.', 'data' => $page($db)];
    }, $S('sms'));

    // WhatsApp bağlantı testi: Meta'dan numaranın görünen adı ve doğrulanmış işletme adı
    $r->post('admin/wa/check', function (Req $q, Db $db) {
        RateLimit::enforce('wacheck:' . Auth::$user['id'], 10, 600);
        $s = Settings::get('wa', $db);
        if (!WhatsApp::configured($s)) {
            throw new HttpError(422, 'Önce Telefon numarası kimliğini ve erişim anahtarını yazıp kaydedin.', 'not_configured');
        }
        $p = Sms::fromSettings($s);
        $res = $p instanceof WhatsApp ? $p->check() : ['ok' => false, 'name' => '', 'number' => '', 'quality' => '', 'error' => 'WhatsApp ayarlanmamış.'];
        Audit::log($db, Auth::$user['id'], 'wa_check', 'settings', 'wa', ['ok' => $res['ok']]);
        return $res['ok']
            ? ['msg' => 'Bağlantı başarılı: ' . ($res['name'] !== '' ? $res['name'] . ' · ' : '') . $res['number'], 'data' => $res]
            : ['msg' => 'Bağlantı kurulamadı: ' . $res['error'], 'data' => $res];
    }, $S('sms'));

    // Giriş doğrulaması (0.9): {device: bool — kod yalnız yeni cihazda, days: cihaz kaç gün hatırlansın}
    // Eski istemci {trustMin} gönderirse: 0 → her girişte kod (device=false), >0 → yeni cihaz kuralı.
    $r->put('admin/settings/tfa', function (Req $q, Db $db) {
        $actor = Auth::$user;
        $in = $q->body();
        $site = Settings::get('site', $db);
        $dev = !isset($site['tfaDevice']) || !empty($site['tfaDevice']);
        $days = \YP\Tfa::trustDays($db);
        if (array_key_exists('device', $in)) {
            $dev = yp_bool($in['device']);
        } elseif (isset($in['trustMin']) && is_numeric($in['trustMin'])) {
            $dev = (int)$in['trustMin'] > 0;
        }
        if (array_key_exists('days', $in)) {
            if (!is_numeric($in['days']) || (int)$in['days'] < 1 || (int)$in['days'] > \YP\Tfa::TRUST_MAX_DAYS) {
                throw HttpError::validation(['days' => '1 ile ' . \YP\Tfa::TRUST_MAX_DAYS . ' gün arasında bir sayı yazın.']);
            }
            $days = (int)$in['days'];
        }
        $site['tfaDevice'] = $dev;
        $site['tfaTrustDays'] = $days;
        unset($site['tfaTrustMin']);
        Settings::set('site', $site, $actor['id'], $db);
        Audit::log($db, $actor['id'], 'setting_tfa_trust', 'settings', 'site', ['device' => $dev, 'days' => $days]);
        return ['msg' => $dev ? 'Doğrulama kodu yalnız yeni cihazdan girişte istenecek; cihazlar ' . $days . ' gün hatırlanacak.' : 'Doğrulama kodu her girişte istenecek.',
            'data' => ['tfa' => ['device' => $dev, 'days' => $days]], 'patch' => ['set' => ['tfaDevice' => $dev, 'tfaTrustDays' => $days]]];
    }, $S('sms'));

    // Üyenin tanınan cihazlarını sıfırla (ör. telefonu çalındı): bir sonraki girişte her cihazda kod istenir
    $r->post('admin/users/{id}/devices-reset', function (Req $q, Db $db) {
        $t = $db->one('SELECT id, name, role FROM {users} WHERE id=?', [Ids::user($q->param('id'))]);
        if (!$t) {
            throw HttpError::notFound('Üye bulunamadı.');
        }
        if ($t['role'] !== 'member' && !\YP\Perm::isAdmin(Auth::$user)) {
            throw HttpError::forbidden('Çalışan hesaplarının cihazlarını yalnız yönetici sıfırlayabilir.');
        }
        $n = \YP\Tfa::forgetAll($db, $t['id']);
        Audit::log($db, Auth::$user['id'], 'devices_reset', 'user', $t['id'], ['n' => $n]);
        return ['msg' => $t['name'] . ' için ' . $n . ' tanınan cihaz silindi; bir sonraki girişte doğrulama kodu istenecek.', 'data' => ['n' => $n]];
    }, $S('uye'));

    $r->post('admin/mail/test', function (Req $q, Db $db) {
        RateLimit::enforce('mailtest:' . Auth::$user['id'], 10, 600);
        $v = new V($q->body());
        $to = $v->email('to');
        $v->done();
        list($s, $b) = Templates::mail('test', Templates::vars(null));
        $id = Outbox::queue($db, 'mail', null, $to, 'test', $s, $b, Outbox::PRIO_OTP);
        $ok = Outbox::sendNow($db, $id);
        $row = $db->one('SELECT status, last_error, provider FROM {outbox} WHERE id=?', [$id]);
        Audit::log($db, Auth::$user['id'], 'mail_test', 'outbox', $id, ['ok' => $ok, 'provider' => $row['provider']]);
        return $ok ? ['msg' => 'Deneme e-postası gönderildi (' . $row['provider'] . ').', 'data' => ['sent' => true, 'provider' => $row['provider']]]
                   : ['msg' => 'Deneme e-postası gönderilemedi: ' . $row['last_error'], 'data' => ['sent' => false, 'error' => $row['last_error']]];
    }, $S('ui:form:mailtest'));

    // Deneme mesajı: WhatsApp'ta doğrulama kodu şablonu (Meta'da onaylı olduğunu da doğrular), SMS'te düz metin; sahte kod 123456
    $phoneTest = function ($ch) {
        return function (Req $q, Db $db) use ($ch) {
            RateLimit::enforce($ch . 'test:' . Auth::$user['id'], 5, 600);
            $v = new V($q->body());
            $to = $v->tel('to');
            $v->done();
            if (!Sms::fromSettings(Settings::get($ch, $db))) {
                throw new HttpError(422, $ch === 'sms' ? 'Önce NetGSM kullanıcı kodu, API şifresi ve SMS başlığını yazıp kaydedin.'
                    : 'Önce Telefon numarası kimliğini ve erişim anahtarını yazıp kaydedin.', 'not_configured');
            }
            $body = Templates::phone($ch, 'test', Templates::vars(null, ['kod' => '123456']));
            if (strpos($body, '123456') === false) {
                $body .= ' 123456';
            }
            $id = Outbox::queue($db, $ch, null, $to, 'test', '', $body, Outbox::PRIO_OTP);
            $ok = Outbox::sendNow($db, $id);
            $row = $db->one('SELECT status, last_error, provider, provider_id FROM {outbox} WHERE id=?', [$id]);
            Audit::log($db, Auth::$user['id'], $ch . '_test', 'outbox', $id, ['ok' => $ok]);
            $nm = $ch === 'sms' ? 'Deneme SMS\'i' : 'Deneme WhatsApp mesajı';
            return $ok ? ['msg' => $nm . ' gönderildi (kod 123456). Telefonunuzu kontrol edin.', 'data' => ['sent' => true, 'id' => $row['provider_id']]]
                       : ['msg' => $nm . ' gönderilemedi: ' . $row['last_error'], 'data' => ['sent' => false, 'error' => $row['last_error']]];
        };
    };
    $r->post('admin/wa/test', $phoneTest('wa'), $S('ui:form:smstest'));
    $r->post('admin/sms/test', $phoneTest('sms'), $S('ui:form:smstest'));

    // Gönderim kayıtları (e-posta / WhatsApp / SMS). Doğrulama kodları maskelenir.
    $r->get('admin/outbox', function (Req $q, Db $db) {
        $ch = in_array($q->q('ch'), ['wa', 'sms'], true) ? $q->q('ch') : 'mail';
        $rows = $db->all('SELECT o.*, u.name AS uname FROM {outbox} o LEFT JOIN {users} u ON u.id=o.user_id WHERE o.channel=? ORDER BY o.id DESC LIMIT 100', [$ch]);
        $st = ['queued' => 'Kuyrukta', 'sending' => 'Gönderiliyor', 'sent' => 'Gönderildi', 'failed' => 'Gönderilemedi'];
        return ['data' => ['log' => array_map(function ($o) use ($st) {
            $otp = in_array($o['ev'], ['tfa', 'reset'], true); // P6: şifre sıfırlama kodu ve bağlantısı da gizlenir
            $x = $otp ? preg_replace(['/\b\d{6}\b/', '/[a-f0-9]{64}/'], ['••••••', '••••'], $o['body']) : $o['body'];
            $sub = $otp ? preg_replace('/\b\d{6}\b/', '••••••', $o['subject']) : $o['subject'];
            return ['id' => 'm' . (int)$o['id'], 'u' => $o['user_id'] ? 'u' . (int)$o['user_id'] : null, 'uname' => $o['uname'], 'to' => $o['to_addr'],
                    'sub' => $sub, 'x' => $x, 't' => (int)$o['created_at'], 'ev' => $o['ev'],
                    'status' => $st[$o['status']] . ($o['last_error'] && $o['status'] !== 'sent' ? ' · ' . $o['last_error'] : ''),
                    'provider' => $o['provider']];
        }, $rows)]];
    }, $S('sms'));
};
