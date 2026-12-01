<?php
/**
 * Mesaj şablonları (PLAN §4 P6; 0.9: WhatsApp ve SMS de) [sms]. Katalog ve varsayılanlar: app/src/TplDefaults.php;
 * kullanım: app/src/Templates.php; hangi olay hangi kanaldan gider: app/src/Channels.php.
 *   GET    admin/templates        tüm olaylar: ad, ne zaman, kime, grup (sipariş / para çekme / kod / yalnız site),
 *                                 e-posta konu+metin, WhatsApp metni, SMS metni (kayıtlı ya da varsayılan), açık/kapalı, değişkenler
 *   PUT    admin/templates/{k}    {mail:{s,b,on}, wa:{x,on}, sms:{x,on}} → settings.tpl + {mail,wa,sms}.ev
 *   DELETE admin/templates/{k}    varsayılana döndür
 * 0.9 kuralı: e-posta / WhatsApp / SMS yalnız sipariş ve para çekme sonucu olaylarında (ve doğrulama kodu / şifre sıfırlamada)
 * gider; diğer olaylar yalnız site içi bildirimdir ve burada kanal metni gösterilmez.
 * WhatsApp: doğrulama kodu ve şifre sıfırlama Meta'daki kimlik doğrulama şablonuyla gider; metni değiştirilemez. Diğer olayların
 * WhatsApp metni Meta'da onaylı bildirim (Utility) şablonunun {{1}} değişkenine yazılır. SMS metni olduğu gibi gider (karakter sayacı).
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Audit;
use YP\Auth;
use YP\Channels;
use YP\Db;
use YP\Http\HttpError;
use YP\Http\Req;
use YP\Http\Router;
use YP\Settings;
use YP\Sms\NetGsm;
use YP\Sms\Sms;
use YP\Templates;
use YP\TplDefaults;

return function (Router $r) {
    $S = ['auth' => 'staff', 'perm' => 'sms'];
    $GN = ['order' => 'Sipariş', 'money' => 'Para çekme', 'code' => 'Kod', 'site' => 'Yalnız site bildirimi'];
    $one = function (Db $db, $k) use ($GN) {
        $tpl = Settings::get('tpl', $db) ?: [];
        $mail = Settings::get('mail', $db);
        $wa = Settings::get('wa', $db);
        $sms = Settings::get('sms', $db);
        $g = Channels::group($k);
        $ext = $g !== 'site';
        $fixed = in_array($k, TplDefaults::WA_FIXED, true);
        $need = in_array($k, TplDefaults::NEED_CODE, true);
        $info = TplDefaults::EV[$k];
        $smsX = isset($tpl['sms'][$k]) ? $tpl['sms'][$k] : Templates::defSms($k);
        return [
            'k' => $k, 'name' => $info[0], 'when' => $info[1], 'to' => $info[2], 'always' => in_array($k, TplDefaults::ALWAYS, true),
            'group' => $g, 'groupName' => $GN[$g],
            'mail' => $ext ? ['s' => isset($tpl['mail'][$k]['s']) ? $tpl['mail'][$k]['s'] : Templates::defSub($k),
                'b' => isset($tpl['mail'][$k]['b']) ? $tpl['mail'][$k]['b'] : Templates::defBody($k),
                'def' => ['s' => Templates::defSub($k), 'b' => Templates::defBody($k)], 'custom' => isset($tpl['mail'][$k]), 'on' => Channels::evOn($mail, $k),
                'needCode' => $need] : null,
            'wa' => $ext ? ['x' => !$fixed && isset($tpl['wa'][$k]) ? $tpl['wa'][$k] : Templates::defWa($k), 'def' => Templates::defWa($k),
                'custom' => !$fixed && isset($tpl['wa'][$k]), 'on' => Channels::evOn($wa, $k), 'fixed' => $fixed,
                'kind' => Sms::kind($k), 'tpl' => $fixed ? (string)$wa['wa_otp_tpl'] : (string)$wa['wa_note_tpl']] : null,
            'sms' => $ext ? ['x' => $smsX, 'def' => Templates::defSms($k), 'custom' => isset($tpl['sms'][$k]), 'on' => Channels::evOn($sms, $k),
                'needCode' => $need, 'parts' => NetGsm::parts(Templates::fill($smsX, Templates::vars(null)))] : null,
        ];
    };
    $key = function (Req $q) {
        $k = $q->param('k');
        if (!isset(TplDefaults::EV[$k])) {
            throw HttpError::notFound('Şablon bulunamadı.');
        }
        return $k;
    };

    $r->get('admin/templates', function (Req $q, Db $db) use ($one) {
        $wa = Settings::get('wa', $db);
        $mail = Settings::get('mail', $db);
        return ['data' => [
            'templates' => array_map(function ($k) use ($db, $one) {
                return $one($db, $k);
            }, array_keys(TplDefaults::EV)),
            'vars' => TplDefaults::VARS,
            'policy' => Channels::view($db),
            'channels' => ['mail' => !empty($mail['on']), 'wa' => !empty($wa['on']), 'waNote' => Channels::ready($db, 'wa', 'note'),
                'sms' => Channels::ready($db, 'sms'),
                'waOtpTpl' => (string)$wa['wa_otp_tpl'], 'waNoteTpl' => (string)$wa['wa_note_tpl'], 'from' => (string)$mail['from'], 'fromName' => (string)$mail['fromName']],
        ]];
    }, $S);

    $r->put('admin/templates/{k}', function (Req $q, Db $db) use ($one, $key) {
        $k = $key($q);
        if (!Channels::external($k)) {
            throw new HttpError(422, 'Bu olay yalnız site içi bildirim olarak gider; e-posta, WhatsApp ve SMS metni yoktur.', 'site_only');
        }
        $in = $q->body();
        $tpl = Settings::get('tpl', $db) ?: [];
        $cfg = ['mail' => Settings::get('mail', $db), 'wa' => Settings::get('wa', $db), 'sms' => Settings::get('sms', $db)];
        $f = [];
        $always = in_array($k, TplDefaults::ALWAYS, true);
        $need = in_array($k, TplDefaults::NEED_CODE, true);
        $setOn = function ($ch, array $x) use (&$cfg, $k, $always) {
            if (array_key_exists('on', $x) && !$always) {
                $ev = isset($cfg[$ch]['ev']) && is_array($cfg[$ch]['ev']) ? $cfg[$ch]['ev'] : [];
                $ev[$k] = yp_bool($x['on']);
                $cfg[$ch]['ev'] = $ev;
            }
        };
        if (isset($in['mail']) && is_array($in['mail'])) {
            $m = $in['mail'];
            $s = isset($m['s']) && is_string($m['s']) ? trim($m['s']) : null;
            $b = isset($m['b']) && is_string($m['b']) ? str_replace("\r\n", "\n", trim($m['b'])) : null;
            if ($s !== null && ($s === '' || yp_strlen($s) > 200)) {
                $f['mail_s'] = 'Konu 1-200 karakter olmalı.';
            }
            if ($b !== null && ($b === '' || yp_strlen($b) > 5000)) {
                $f['mail_b'] = 'Metin 1-5000 karakter olmalı.';
            }
            if ($b !== null && $need && strpos($b, '{kod}') === false) {
                $f['mail_b'] = 'Bu e-postada {kod} değişkeni olmalı; yoksa üyeye kod gitmez.';
            }
            if (!$f) {
                if ($s !== null || $b !== null) {
                    $cur = isset($tpl['mail'][$k]) ? $tpl['mail'][$k] : [];
                    $nm = ['s' => $s !== null ? $s : (isset($cur['s']) ? $cur['s'] : Templates::defSub($k)), 'b' => $b !== null ? $b : (isset($cur['b']) ? $cur['b'] : Templates::defBody($k))];
                    if ($nm['s'] === Templates::defSub($k) && $nm['b'] === Templates::defBody($k)) {
                        unset($tpl['mail'][$k]);
                    } else {
                        $tpl['mail'][$k] = $nm;
                    }
                }
                $setOn('mail', $m);
            }
        }
        if (isset($in['wa']) && is_array($in['wa'])) {
            $w = $in['wa'];
            if (in_array($k, TplDefaults::WA_FIXED, true)) {
                if (isset($w['x']) && is_string($w['x']) && trim($w['x']) !== Templates::defWa($k)) {
                    $f['wa_x'] = 'Bu ileti Meta\'da onaylı kimlik doğrulama şablonuyla gider; metni buradan değiştirilemez.';
                }
            } else {
                $x = isset($w['x']) && is_string($w['x']) ? trim(preg_replace('/\s+/u', ' ', $w['x'])) : null;
                if ($x !== null && ($x === '' || yp_strlen($x) > 900)) {
                    $f['wa_x'] = 'WhatsApp metni 1-900 karakter olmalı (tek satır; Meta bildirim şablonu değişkeni).';
                }
                if (!$f && $x !== null) {
                    if ($x === Templates::defWa($k)) {
                        unset($tpl['wa'][$k]);
                    } else {
                        $tpl['wa'][$k] = $x;
                    }
                }
                if (!$f) {
                    $setOn('wa', $w);
                }
            }
        }
        if (isset($in['sms']) && is_array($in['sms'])) {
            $m = $in['sms'];
            $x = isset($m['x']) && is_string($m['x']) ? trim(preg_replace('/\s+/u', ' ', $m['x'])) : null;
            if ($x !== null && ($x === '' || yp_strlen($x) > NetGsm::MAX)) {
                $f['sms_x'] = 'SMS metni 1-' . NetGsm::MAX . ' karakter olmalı (155 karakteri geçen metin birden çok SMS olarak ücretlendirilir).';
            } elseif ($x !== null && $need && strpos($x, '{kod}') === false) {
                $f['sms_x'] = 'Bu SMS\'te {kod} değişkeni olmalı; yoksa üyeye kod gitmez.';
            }
            if (!$f && $x !== null) {
                if ($x === Templates::defSms($k)) {
                    unset($tpl['sms'][$k]);
                } else {
                    $tpl['sms'][$k] = $x;
                }
            }
            if (!$f) {
                $setOn('sms', $m);
            }
        }
        if ($f) {
            throw HttpError::validation($f);
        }
        Settings::set('tpl', $tpl, Auth::$user['id'], $db);
        foreach ($cfg as $ch => $c) {
            Settings::set($ch, $c, Auth::$user['id'], $db);
        }
        Audit::log($db, Auth::$user['id'], 'template_save', 'template', $k);
        return ['msg' => 'Şablon kaydedildi.', 'data' => ['template' => $one($db, $k)]];
    }, ['auth' => 'staff', 'perm' => 'ui:form:tplsave']);

    $r->delete('admin/templates/{k}', function (Req $q, Db $db) use ($one, $key) {
        $k = $key($q);
        $tpl = Settings::get('tpl', $db) ?: [];
        unset($tpl['mail'][$k], $tpl['wa'][$k], $tpl['sms'][$k]);
        Settings::set('tpl', $tpl, Auth::$user['id'], $db);
        Audit::log($db, Auth::$user['id'], 'template_default', 'template', $k);
        return ['msg' => 'Şablon varsayılana döndü.', 'data' => ['template' => $one($db, $k)]];
    }, $S);
};
