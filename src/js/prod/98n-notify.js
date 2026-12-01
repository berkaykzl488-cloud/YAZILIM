/* ================== 0.9: bildirim / doğrulama politikası, SMS (NetGSM), WhatsApp + SMS şablonları, e-Gider ayarları (yalnız --prod) ==================
   Kanallar: mail (e-posta), wa (WhatsApp Business), sms (NetGSM). E-posta / WhatsApp / SMS yalnız sipariş ve para çekme sonucu olaylarında,
   doğrulama kodunda ve şifre sıfırlamada kullanılır; diğer her şey site içi bildirimdir (sunucu: app/src/Channels.php).
   - Yönetim › E-posta, WhatsApp & SMS: E-posta · WhatsApp · SMS (NetGSM) · Bildirim kanalları (politika + giriş doğrulaması) · Gönderim kayıtları
   - Mesaj şablonları: e-posta, WhatsApp ve SMS metni (SMS karakter / mesaj sayacı)
   - Hesabım › Güvenlik: doğrulama kanalı (WhatsApp / SMS / e-posta), tanınan cihazlar (kaldır), tüm cihazlardan çık
   - Para çekme › Ayarlar › e-Gider Pusulası kartı: sunucuya bağlı (64-egp-set.js çizer)
   CSP: satır içi işleyici yok; hepsi data-act / data-form / data-change.                                                             */
if (YP_PROD) {
const n9A = (k, fn, perm) => { ACT[k] = (d, e) => { if (perm && !admOk(perm)) return toast('Bu işlem için yetkiniz yok.', true); const el = e && e.target && e.target.closest ? e.target.closest('[data-act]') : null; return apiBusy(el, fn(d, e, el)); }; };
const n9F = (k, fn, perm) => { FORM[k] = (f) => { if (perm && !admOk(perm)) return toast('Bu işlem için yetkiniz yok.', true); return apiBusy(f, fn(f)); }; };
const n9Err = d => d && d.err ? `<div class="note note-bad">${esc(d.err)}</div>` : '';

/* ---------------- menü: E-posta, WhatsApp & SMS ---------------- */
{ const it = ADM_NAV.flatMap(g => g.items).find(i => i.k === 'sms');
  if (it) { it.l = 'E-posta, WhatsApp & SMS'; it.desc = 'Mesaj şablonları, e-posta / WhatsApp / SMS ayarları, bildirim kanalları, gönderim kayıtları.'; it.kw = 'sms netgsm whatsapp e-posta mail şablon doğrulama kodu cihaz';
    const S0 = it.subs || []; const has = s => S0.some(x => x.s === s);
    if (!has('sms')) { const i = S0.findIndex(x => x.s === 'whatsapp'); S0.splice(i < 0 ? S0.length : i + 1, 0, { s: 'sms', l: 'SMS (NetGSM)', kw: 'netgsm sms başlık' }); }
    if (!has('kanallar')) { const i = S0.findIndex(x => x.s === 'kayitlar'); S0.splice(i < 0 ? S0.length : i, 0, { s: 'kanallar', l: 'Bildirim kanalları', kw: 'politika sipariş doğrulama cihaz' }); }
    it.subs = S0; } }
ACT.ntab = (d) => admGo('sms', ({ tpl: 'sablonlar', mail: 'eposta', wa: 'whatsapp', sms: 'sms', ch: 'kanallar', log: 'kayitlar' })[d.t] || (d.t && d.t !== 'undefined' ? d.t : 'whatsapp'));

/* ---------------- sayfalar ---------------- */
function n9Page(sub) {
  if (sub === 'sablonlar') return n9Tpl();
  if (sub === 'kayitlar') { const L = ['mail', 'wa', 'sms'].map(c => [c, p1AdmLoad('adm:outbox:' + c, 'admin/outbox?ch=' + c, null, 10000)]);
    return { actions: '<button type="button" class="btn btn-sm" data-act="p-outbox">Yenile</button>', body: L.map(([c, x]) => `<div class="panel"><div class="panel-h"><h3>${N9_CH[c]} kayıtları</h3><span class="muted" style="font-size:12px">Son 100 · doğrulama kodları gizli</span></div>${x ? (x.err ? n9Err(x) : pLogTbl(x.log || [], c)) : pLoading()}</div>`).join('') }; }
  const d = p1AdmLoad('adm:mail', 'admin/settings/mail', null, 60000); if (!d) return { body: pLoading() }; if (d.err) return { body: n9Err(d) };
  if (sub === 'whatsapp') return { body: n9Lock(d) + pSmsForm(d.wa || {}, Object.assign({}, d.stats || {}, { smsLastHour: (d.stats || {}).waLastHour })) };
  if (sub === 'sms') return { body: n9SmsForm(d.sms || {}, d.stats, d) };
  if (sub === 'kanallar') return { body: n9Policy(d) };
  return { body: n9Lock(d) + pMailForm(d.mail || {}, d.stats) }; };


/* ---------------- işleyiciler: yönetim ---------------- */
const n9Set = (b, k, id) => { const v = v_(id); if (v !== '') b[k] = v; };
n9F('smsset', async (f) => { const b = { on: $('#sm_on').checked, hourly: +v_('sm_hr') || 60, wa_phone_id: v_('sm_pid').replace(/\s/g, ''), wa_waba_id: v_('sm_waba').replace(/\s/g, ''),
    wa_otp_tpl: v_('sm_ot').trim(), wa_otp_lang: v_('sm_ol').trim() || 'tr', wa_note_on: $('#sm_non').checked, wa_note_tpl: v_('sm_nt').trim(), wa_note_lang: v_('sm_nl').trim() || 'tr', wa_mkt_tpl: v_('sm_mt').trim(), wa_mkt_lang: v_('sm_ml').trim() || 'tr' };
  n9Set(b, 'wa_token', 'sm_tok');
  const j = await call('PUT', 'admin/settings/wa', b, { key: formKey(f) }); P_WACHK = null; if (j && j.data && j.data.wa) S.set.waOn = !!j.data.wa.on; needDrop('adm:mail'); admDirtyClear(); render(); }, 'sms');
n9A('wa-check', async () => { const j = await call('POST', 'admin/wa/check', {}, { silent: true }); P_WACHK = j.data || null; toast(j.msg, !(j.data && j.data.ok)); render(); }, 'sms');
n9F('smstest', async () => { const j = await call('POST', 'admin/wa/test', { to: v_('st_to').trim() }, { silent: true }); toast(j.msg, !(j.data && j.data.sent)); needDrop('adm:outbox', 'adm:mail'); }, 'sms');
n9F('ngset', async (f) => { const b = { on: $('#ng_on').checked, hourly: +v_('ng_hr') || 60 }; const u = $('#ng_u'); if (u && !u.disabled) { b.user = v_('ng_u').trim(); b.header = v_('ng_h').trim(); n9Set(b, 'pass', 'ng_p'); }
  const j = await call('PUT', 'admin/settings/sms', b, { key: formKey(f) }); if (j && j.data && j.data.sms) API.smsOn = !!j.data.sms.on; needDrop('adm:mail'); admDirtyClear(); render(); }, 'sms');
n9F('ngtest', async () => { const j = await call('POST', 'admin/sms/test', { to: v_('ng_to').trim() }, { silent: true }); toast(j.msg, !(j.data && j.data.sent)); needDrop('adm:outbox', 'adm:mail'); }, 'sms');
n9F('ntfpol', async (f) => { const b = { tfa: v_('np_tfa'), reset: v_('np_reset') }; ['order', 'money'].forEach(g => { b[g] = {}; ['mail', 'wa', 'sms'].forEach(c => { const i = $('#np_' + g + '_' + c); if (i) b[g][c] = i.checked; }); });
  await call('PUT', 'admin/settings/notify', b, { key: formKey(f) }); needDrop('adm:mail'); P6.tpl = null; admDirtyClear(); render(); }, 'sms');
n9F('tfatrust', async (f) => { const n = Math.round(+v_('tt_days')); if (!(n >= 1 && n <= 730)) { toast('1 ile 730 gün arasında bir sayı yazın.', true); return; }
  await call('PUT', 'admin/settings/tfa', { device: $('#tt_dev').checked, days: n }, { key: formKey(f) }); needDrop('adm:mail'); admDirtyClear(); render(); }, 'sms');
n9A('u-devreset', async (d) => { await call('POST', 'admin/users/' + encodeURIComponent(d.id) + '/devices-reset', {}); }, 'uye');

/* ---------------- mesaj şablonları: e-posta + WhatsApp + SMS (görünüm n9TplX / n9SmsPrev: 63-notify-ui.js) ---------------- */
function n9Tpl() { const d0 = P6.tpl; if (d0 && d0.templates && !(d0.templates || []).some(t => t.k === ui.tplk)) { const f = d0.templates.find(t => t.group !== 'site'); if (f) ui.tplk = f.k; }
  const r = p6TplPage(); const d = P6.tpl; if (!d || d.err || !r || !r.body) return r; return n9TplX(r, d); }
/* 97-p0b-views / 97p6-comm işlevleri blok içinde tanımlı: sayfa, vAdmin sarmalayıcısıyla buradan çizilir */
{ const v0 = vAdmin; vAdmin = function (P) { P = P || admParse('yonetim'); if (!isPanel()) return v0(P); const it = admItem(P.k);
    if (it && it.k === 'sms' && admVis(it)) return pAdmPage(P, it, sub => n9Page(sub)); return v0(P); }; }
{ const c0 = CHG.tplprev; CHG.tplprev = (el) => { if (c0) c0(el); const x = $('#tpv_x'); if (x && $('#tp_xb')) x.innerHTML = n9SmsPrev($('#tp_xb').value); }; }
n9F('tplsave', async (f) => { const k = f.dataset.k, b = {};
  if ($('#tp_ms')) b.mail = { s: v_('tp_ms'), b: $('#tp_mb').value, on: !!($('#tp_me') || {}).checked };
  if ($('#tp_sb')) b.wa = { x: $('#tp_sb').value, on: !!($('#tp_se') || {}).checked };
  if ($('#tp_xb')) b.sms = { x: $('#tp_xb').value, on: !!($('#tp_xe') || {}).checked };
  const j = await call('PUT', 'admin/templates/' + encodeURIComponent(k), b, { key: formKey(f) }); delete f.dataset.ikey;
  const t = j.data.template; if (t && P6.tpl && P6.tpl.templates) { const i = P6.tpl.templates.findIndex(x => x.k === t.k); if (i >= 0) P6.tpl.templates[i] = t; } admDirtyClear(); render(); }, 'sms');

/* ---------------- Hesabım › doğrulama kanalı ve tanınan cihazlar ---------------- */
const n9Dev = () => need('me:devices', () => call('GET', 'me/devices', null, { quiet: true }).then(j => j.data || {}), 30000);
tfaPanel = function (u) { if (!S.set.tfaOn) return ''; const m = u.tfa || ''; return n9TfaPanel(u, !!S.set.waOn, !!API.smsOn, m ? n9Dev() : null); };
n9A('tfa-save', async () => { const u = me(); const v = (document.querySelector('input[name=tfa]:checked') || {}).value || ''; if (v === (u.tfa || '')) return toast('Değişiklik yok.');
  if ((v === 'wa' || v === 'sms') && !u.tel) return toast('Telefonla kod için önce profilinize cep telefonunuzu ekleyin.', true);
  if (v === 'wa' && !S.set.waOn) return toast('WhatsApp ile doğrulama şu an kullanılamıyor.', true); if (v === 'sms' && !API.smsOn) return toast('SMS ile doğrulama şu an kullanılamıyor.', true);
  if (v === 'mail' && !u.email) return toast('Önce profilinize e-posta ekleyin.', true);
  const j = await call('POST', 'me/tfa', { tfa: v }, { silent: true }); needDrop('me:devices'); pTfa(Object.assign({ purpose: v ? 'enable' : 'disable' }, j.tfa)); });
n9A('dev-del', async (d) => { await call('DELETE', 'me/devices/' + encodeURIComponent(d.id)); needDrop('me:devices'); render(); });
n9A('logout-all', async (d, e, b) => { if (b && !b.dataset.ok) { b.dataset.ok = 1; b.textContent = 'Emin misiniz? Tekrar basın'; setTimeout(() => { if (b.isConnected) render(); }, 4000); return; }
  await call('POST', 'me/logout-all', {}); needDrop('me:devices'); render(); });

/* ---------------- e-Gider Pusulası kartı (sunucu) ---------------- */
egpSrc = function () { const c = API.cache['adm:wdset']; const x = c && c.v; if (!x || x.err) return null;
  return { egp: x.egp || {}, issuer: x.issuer || {}, ebelge: x.ebelge || {}, integrators: x.integrators || [], admin: !!x.admin, canCompany: can('ayar'), issued: +x.egpIssued || 0, missing: x.egpMissing || [] }; };
n9F('egpset', async (f) => { const b = egpFormBody(); if (!can('ayar')) delete b.issuer;
  await call('PUT', 'admin/settings/egp', b, { key: formKey(f) }); needDrop('adm:wdset', 'adm:wd'); admDirtyClear(); render(); }, 'cekim');
n9F('ebset', async (f) => { const b = ebFormBody(); if (!b.provider) return toast('Önce bir entegratör seçin.', true);
  await call('PUT', 'admin/settings/ebelge', b, { key: formKey(f) }); needDrop('adm:wdset'); admDirtyClear(); render(); }, ['cekim', 'muhasebe']);
n9A('eb-test', async () => { const j = await call('POST', 'admin/settings/ebelge/test', {}, { silent: true }); const ok = j.data && j.data.ok; toast(j.msg, ok === false); needDrop('adm:wdset'); render(); }, ['cekim', 'muhasebe']);
}
