<?php
/**
 * 0.9 bildirim / doğrulama / e-Gider göçü (docs/ISTEKLER-0.9.md §B, §C). Şema (enum'lara 'wa', trusted_devices) önce Schema::sync ile gelir.
 *   1. Kanal adları: 0.6.1–0.8'de "sms" = WhatsApp idi. Kayıtlı settings.sms (WhatsApp bilgileri) → settings.wa; settings.sms artık NetGSM
 *      (kapalı başlar). users.tfa, bekleyen doğrulama / şifre sıfırlama satırları ve outbox satırları 'sms' → 'wa'
 *      (0.6.1 öncesi gerçek NetGSM satırları — provider='netgsm' — 'sms' olarak kalır). Şablonlardaki WhatsApp metinleri tpl.sms → tpl.wa.
 *   2. Giriş doğrulaması: site.tfaTrustMin (dakika) → tfaDevice (0 = her girişte kod, aksi halde yalnız yeni cihazda) + tfaTrustDays (365).
 *      Eski YPT çerezleri yeni biçime uymadığı için bir kez daha kod istenir; sonra cihaz kalıcı tanınır.
 *   3. e-Gider: örnek (demo) şirket bilgileri — "YangPazar Bilişim…", "Muğla Vergi Dairesi", 9340812450, 0934081245000001 — ayarlardan
 *      silinir; henüz hiç pusula kesilmediyse örnek seri "YGP" de boşaltılır. Entegratör adı settings.ebelge'ye taşınır.
 */
if (!defined('YP_APP')) { http_response_code(404); exit; }

use YP\Db;
use YP\Settings;

return function (Db $db) {
    Settings::clearCache();
    $raw = function ($k) use ($db) {
        $row = $db->one('SELECT v, secret FROM {settings} WHERE k=?', [$k]);
        if (!$row) {
            return null;
        }
        $v = json_decode((int)$row['secret'] ? yp_decrypt($row['v']) : $row['v'], true);
        return is_array($v) ? $v : null;
    };

    // 1. WhatsApp ayarı → settings.wa
    $old = $raw('sms');
    $isWa = is_array($old) && ((isset($old['provider']) && $old['provider'] === 'whatsapp') || isset($old['wa_phone_id']) || isset($old['wa_token']));
    if ($isWa) {
        $cur = $raw('wa');
        if ($cur === null || (empty($cur['wa_token']) && !empty($old['wa_token']))) {
            unset($old['user'], $old['pass'], $old['header']);
            $old['provider'] = 'whatsapp';
            Settings::set('wa', $old, null, $db);
        }
        $db->exec("DELETE FROM {settings} WHERE k='sms'"); // NetGSM varsayılanları (kapalı)
    }
    $db->exec("UPDATE {users} SET tfa='wa' WHERE tfa='sms'");
    $db->exec("UPDATE {auth_challenges} SET channel='wa' WHERE channel='sms'");
    if ($db->tableExists('password_resets')) {
        $db->exec("UPDATE {password_resets} SET channel='wa' WHERE channel='sms'");
    }
    $db->exec("UPDATE {outbox} SET channel='wa' WHERE channel='sms' AND (provider IS NULL OR provider<>'netgsm')");
    $tpl = $raw('tpl');
    if (is_array($tpl) && isset($tpl['sms']) && is_array($tpl['sms']) && !isset($tpl['wa'])) {
        $tpl['wa'] = $tpl['sms'];
        unset($tpl['sms']);
        Settings::set('tpl', $tpl, null, $db);
    }

    // 2. giriş doğrulaması
    $site = $raw('site');
    if (is_array($site) && array_key_exists('tfaTrustMin', $site)) {
        $site['tfaDevice'] = (int)$site['tfaTrustMin'] > 0;
        $site['tfaTrustDays'] = 365;
        unset($site['tfaTrustMin']);
        Settings::set('site', $site, null, $db);
    }

    // 3. e-Gider: örnek şirket bilgisi ve seri
    $demo = ['YangPazar Bilişim ve Dijital Oyun Hizmetleri Ltd. Şti.', 'YangPazar Bilişim Ltd. Şti.', 'Muğla Vergi Dairesi', '9340812450', '0934081245000001'];
    $egp = $raw('egp');
    $prov = '';
    if (is_array($egp)) {
        foreach (['company', 'vd', 'vkn', 'mersis', 'addr'] as $k) {
            if (isset($egp[$k]) && in_array(trim((string)$egp[$k]), $demo, true)) {
                $egp[$k] = '';
            }
        }
        $prov = isset($egp['provider']) ? (string)$egp['provider'] : '';
        unset($egp['provider']);
        if (isset($egp['seri']) && strtoupper((string)$egp['seri']) === 'YGP' && !$db->val("SELECT COUNT(*) FROM {doc_sequences} WHERE series='EGP:YGP'")
            && !$db->val('SELECT COUNT(*) FROM {withdrawals} WHERE egp_no IS NOT NULL')) {
            $egp['seri'] = '';
        }
        Settings::set('egp', $egp, null, $db);
    }
    $co = $raw('company');
    if (is_array($co)) {
        $ch = false;
        foreach ($co as $k => $v) {
            if (is_string($v) && in_array(trim($v), $demo, true)) {
                $co[$k] = '';
                $ch = true;
            }
        }
        if ($ch) {
            Settings::set('company', $co, null, $db);
        }
    }
    if ($raw('ebelge') === null && $prov !== '') {
        $map = ['Uyumsoft' => 'uyumsoft', 'QNB' => 'efinans', 'eFinans' => 'efinans', 'Logo' => 'elogo', 'Sovos' => 'sovos', 'Foriba' => 'sovos',
            'Paraşüt' => 'parasut', 'İzibiz' => 'izibiz', 'Mysoft' => 'mysoft', 'NES' => 'nes', 'Bizim' => 'bizimhesap', 'Portal' => 'gib'];
        foreach ($map as $needle => $id) {
            if (stripos($prov, $needle) !== false) {
                Settings::set('ebelge', ['provider' => $id, 'env' => 'test', 'vals' => []], null, $db);
                break;
            }
        }
    }
    Settings::clearCache();
};
