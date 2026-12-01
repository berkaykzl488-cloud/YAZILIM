/* ================== 0.9 bildirim ekranları — DEMO (yalnız --single ve --prod --demo; canlıda prod/98n-notify.js) ==================
   Canlıdaki ekranların aynısı (görünüm 63-notify-ui.js), veri sunucu yerine yerel S'de:
   - Yönetim › E-posta, WhatsApp & SMS: Mesaj şablonları (e-posta / WhatsApp / SMS), E-posta ayarları, WhatsApp (Meta Cloud API),
     SMS (NetGSM), Bildirim kanalları (grup × kanal, kod kanalı sırası, yeni cihaz kuralı), Gönderim kayıtları
   - Hesabım › 2 adımlı doğrulama: WhatsApp / SMS / e-posta, tanınan cihazlar (kaldır, tüm cihazlardan çık)
   Hiçbir şey gönderilmez: "gönderilen" iletiler Gönderim kayıtları'na yazılır. Gizli alanlar boş başlar, yalnız son iki karakter görünür.
   Durum: S.wa (WhatsApp), S.sms (NetGSM; eski demo SMS nesnesi), S.notify (politika), S.set.tfaDevice / tfaTrustDays, S.waLog, u.devs */
const N9_ORDER = ['order_new', 'sold', 'ready', 'delivered', 'autosoon', 'completed', 'confirmed', 'refund', 'cancel_s', 'dispute', 'dispute_done', 'ep_code', 'borsa', 'call', 'borsa_off'];
const N9_MONEY = ['withdraw', 'withdraw_no'], N9_CODE = ['tfa', 'reset', 'test'];
const n9Grp = k => N9_ORDER.includes(k) ? 'order' : N9_MONEY.includes(k) ? 'money' : N9_CODE.includes(k) ? 'code' : 'site';
const N9_GN = { order: 'Sipariş', money: 'Para çekme', code: 'Kod', site: 'Yalnız site bildirimi' };
const N9_GROUPS = [['order', 'Siparişler', 'Satın alma, teslimat, alıcı onayı, itiraz, iptal / iade, EP kodu ve Yang Borsası'], ['money', 'Para çekme sonucu', '“Paranız gönderildi” ve “Çekim talebiniz reddedildi”']];
const n9Mask = v => v ? '••••' + String(v).slice(-2) : '';
const n9W = (fn, p) => function () { if (!admOk(p)) return toast('Bu işlem için yetkiniz yok.', true); return fn.apply(this, arguments); };

/* eksik demo alanlarını tamamlar (eski kayıtlar, "Demo verilerini sıfırla" sonrası); her giriş noktasında çağrılır */
function n9S() {
  if (!S.wa) S.wa = { on: false, hourly: 60, wa_phone_id: '', wa_waba_id: '', wa_token: '', wa_otp_tpl: 'yangpazar_kod', wa_otp_lang: 'tr', wa_note_on: false, wa_note_tpl: '', wa_note_lang: 'tr', wa_mkt_tpl: '', wa_mkt_lang: 'tr', ev: {}, tpl: {} };
  S.wa.ev = S.wa.ev || {}; S.wa.tpl = S.wa.tpl || {};
  if (!S.sms) S.sms = { on: false, user: '', pass: '', header: '', ev: {}, tpl: {} };
  S.sms.ev = S.sms.ev || {}; S.sms.tpl = S.sms.tpl || {}; if (S.sms.hourly == null) S.sms.hourly = 60;
  if (!S.notify) S.notify = { order: { mail: true, wa: true, sms: false }, money: { mail: true, wa: true, sms: false }, tfa: 'wa', reset: 'mail' };
  if (S.set.tfaDevice == null) S.set.tfaDevice = true; if (S.set.tfaTrustDays == null) S.set.tfaTrustDays = 365;
  if (!S.mailLog) S.mailLog = []; if (!S.smsLog) S.smsLog = [];
  if (!S.waLog) { const t = now(); S.waLog = [
    { id: 'w0', u: 'u2', to: '0532 000 00 02', x: S.set.siteName + ': #S100004 siparişiniz teslime hazır! Lütfen oyunda bekleyin.', t: t - 50 * 60000, ev: 'ready', status: 'Gönderildi (demo)', provider: 'whatsapp' },
    { id: 'w1', u: 'u4', to: '0532 000 00 04', x: S.set.siteName + ': 600,00 TL IBAN\'ınıza gönderildi.', t: t - 5 * H, ev: 'withdraw', status: 'Gönderildi (demo)', provider: 'whatsapp' }]; }
  if (!S.mailLog.length && !S.set.n9mail) { S.set.n9mail = 1; S.mailLog.push({ id: 'e0', u: 'u2', to: 'deniz@example.com', sub: S.set.siteName + ' · #S100004 siparişiniz alındı', x: 'Merhaba Deniz,\n\n#S100004 siparişiniz alındı. Ödemeniz havuzda güvende; satıcı hazır olunca haber vereceğiz.', t: now() - 2 * H, ev: 'order_new', status: 'Gönderildi (demo)' }); }
  return S; }
/* kanal hazır mı (canlıdaki Channels::ready karşılığı) */
function n9Rd() { n9S(); const w = S.wa, s = S.sms; const wa = !!(w.on && w.wa_phone_id && w.wa_token);
  return { mail: !!(S.mail && S.mail.on), wa, waCode: !!(wa && w.wa_otp_tpl), waNote: !!(wa && w.wa_note_on && w.wa_note_tpl), sms: !!(s.on && s.user && s.pass && s.header) }; }
const n9LastHour = L => (L || []).filter(m => m.t > now() - H).length;

/* ---------------- menü: E-posta, WhatsApp & SMS (canlıdaki 98w + 98n menüsüyle aynı) ---------------- */
{ const it = ADM_NAV.flatMap(g => g.items).find(i => i.k === 'sms');
  if (it) { it.l = 'E-posta, WhatsApp & SMS'; it.desc = 'Mesaj şablonları, e-posta / WhatsApp / SMS ayarları, bildirim kanalları, gönderim kayıtları.'; it.kw = 'sms netgsm whatsapp e-posta mail şablon doğrulama kodu cihaz';
    it.subs = [{ s: 'sablonlar', l: 'Mesaj şablonları' }, { s: 'eposta', l: 'E-posta ayarları', kw: 'smtp mail' }, { s: 'whatsapp', l: 'WhatsApp', kw: 'whatsapp meta cloud api şablon kod' },
      { s: 'sms', l: 'SMS (NetGSM)', kw: 'netgsm sms başlık' }, { s: 'kanallar', l: 'Bildirim kanalları', kw: 'politika sipariş doğrulama cihaz' }, { s: 'kayitlar', l: 'Gönderim kayıtları' }]; } }
Object.assign(PERMS_, { sms: 'E-posta, WhatsApp & SMS' }); Object.assign(PERMS, { sms: 'E-posta, WhatsApp & SMS' });
ACT.ntab = (d) => admGo('sms', ({ tpl: 'sablonlar', mail: 'eposta', wa: 'whatsapp', sms: 'sms', ch: 'kanallar', log: 'kayitlar' })[d.t] || (d.t && d.t !== 'undefined' ? d.t : 'sablonlar'));

/* ---------------- mesaj şablonları: canlıdaki GET admin/templates biçiminde yerel veri ---------------- */
const n9Def = k => SMSDEF[k] || smsDef(k);
function n9Ch() { const R = n9Rd(); return { mail: R.mail, wa: !!S.wa.on, waNote: R.waNote, sms: R.sms, waOtpTpl: S.wa.wa_otp_tpl || '', waNoteTpl: S.wa.wa_note_tpl || '', from: S.mail.from || '', fromName: S.mail.fromName || S.set.siteName }; }
function n9DemoTpl() { n9S();
  const templates = TPLK().map(k => { const g = n9Grp(k), ext = g !== 'site', fixed = k === 'tfa' || k === 'reset', info = MAILEV[k] || SMSEV[k] || [k, '', ''];
    const on = ev => fixed ? true : ev && ev[k] != null ? !!ev[k] : ext; const T = S.mail.tpl[k] || {}, wd = n9Def(k), sx = S.sms.tpl[k];
    return { k, name: info[0], when: info[1], to: info[2], always: fixed, group: g, groupName: N9_GN[g],
      mail: ext ? { s: T.s || MAILSUB[k] || '{site}', b: T.b || mailDefBody(k), custom: !!S.mail.tpl[k], on: on(S.mail.ev), needCode: fixed } : null,
      wa: ext ? { x: !fixed && S.wa.tpl[k] != null ? S.wa.tpl[k] : wd, custom: !fixed && S.wa.tpl[k] != null, on: on(S.wa.ev), fixed } : null,
      sms: ext ? { x: sx != null ? sx : wd, custom: sx != null && sx !== wd, on: on(S.sms.ev), needCode: fixed } : null }; });
  return { templates, vars: TPLVARS, channels: n9Ch() }; }
function n9TplHtml() { const d = n9DemoTpl(), L = d.templates;
  if (!L.some(t => t.k === ui.tplk)) { const f = L.find(t => t.group !== 'site'); if (f) ui.tplk = f.k; }
  return n9TplX(p6TplView(d), d).body; }
CHG.tplprev = () => { const ch = n9Ch(); const m = $('#tpv_m'); if (m && $('#tp_ms')) m.innerHTML = mailPreview(v_('tp_ms'), $('#tp_mb').value, p6MailVars);
  const sv = $('#tpv_s'); if (sv && $('#tp_sb')) sv.innerHTML = p6WaPrev($('#tp_sb').value, false, ch); const x = $('#tpv_x'); if (x && $('#tp_xb')) x.innerHTML = n9SmsPrev($('#tp_xb').value); };
n9SmsHdr = () => (S.sms && S.sms.header) || 'BAŞLIK';
FORM.tplsave = n9W((f) => { const k = f.dataset.k, t = n9DemoTpl().templates.find(x => x.k === k); if (!t) return;
  const mb = $('#tp_mb') ? $('#tp_mb').value : null, xb = $('#tp_xb') ? $('#tp_xb').value : null;
  if (t.mail && t.mail.needCode && mb != null && mb.indexOf('{kod}') < 0) return toast('E-posta metninde {kod} değişkeni olmalı.', true);
  if (t.sms && t.sms.needCode && xb != null && xb.indexOf('{kod}') < 0) return toast('SMS metninde {kod} değişkeni olmalı.', true);
  if (mb != null) { S.mail.tpl[k] = { s: v_('tp_ms'), b: mb }; if (!t.always) S.mail.ev[k] = !!($('#tp_me') || {}).checked; }
  if ($('#tp_sb')) { S.wa.tpl[k] = $('#tp_sb').value; S.wa.ev[k] = !!($('#tp_se') || {}).checked; }
  if (xb != null) { S.sms.tpl[k] = xb; if (!t.always) S.sms.ev[k] = !!($('#tp_xe') || {}).checked; }
  save(); admDirtyClear(); toast('“' + t.name + '” · Şablon kaydedildi.'); render(); }, 'sms');
ACT.tpldef = n9W((d) => { const k = d.k; n9S(); delete S.mail.tpl[k]; delete S.wa.tpl[k]; S.sms.tpl[k] = n9Def(k); save(); admDirtyClear(); toast('Şablon varsayılana döndü.'); render(); }, 'sms');

/* ---------------- sayfalar (61-admin-tabs.js vAdmin çağırır) ---------------- */
function n9DemoPages(sub) { n9S(); const R = n9Rd(), d = { admin: !!(me() && me().admin) }, o = {};
  if (sub === 'sablonlar') o.sablonlar = n9TplHtml();
  else if (sub === 'eposta') o.eposta = mailAdmin();
  else if (sub === 'whatsapp') o.whatsapp = n9Lock(d) + pSmsForm(Object.assign({}, S.wa, { wa_token: n9Mask(S.wa.wa_token) }), { smsLastHour: n9LastHour(S.waLog) });
  else if (sub === 'sms') o.sms = n9SmsForm(Object.assign({}, S.sms, { pass: n9Mask(S.sms.pass) }), { smsLastHour: n9LastHour(S.smsLog) }, d);
  else if (sub === 'kanallar') o.kanallar = n9Policy({ policy: { channels: [{ id: 'mail', ready: R.mail }, { id: 'wa', ready: R.waNote }, { id: 'sms', ready: R.sms }],
      groups: N9_GROUPS.map(([id, name, desc]) => ({ id, name, desc, on: S.notify[id] || {} })), tfa: S.notify.tfa, reset: S.notify.reset },
    tfa: { device: S.set.tfaDevice !== false, days: S.set.tfaTrustDays, maxDays: 730 } });
  else if (sub === 'kayitlar') { const row = m => ({ t: m.t, uname: (user(m.u) || {}).name || '—', to: m.to || '', sub: m.sub || '', x: m.x || '', status: m.status || 'Gönderildi', provider: m.provider || '' });
    o.kayitlar = [['mail', S.mailLog], ['wa', S.waLog], ['sms', S.smsLog]].map(([c, L]) => `<div class="panel"><div class="panel-h"><h3>${N9_CH[c]} kayıtları</h3><span class="muted" style="font-size:12px">Son 100 · demo: hiçbir ileti gerçekten gönderilmez</span></div>${pLogTbl((L || []).slice(0, 100).map(row), c)}</div>`).join(''); }
  return o; }

/* ---------------- işleyiciler: yönetim ---------------- */
FORM.smsset = n9W(() => { n9S(); const w = S.wa;
  if (me().admin) { w.wa_phone_id = v_('sm_pid').replace(/\s/g, ''); w.wa_waba_id = v_('sm_waba').replace(/\s/g, ''); const t = v_('sm_tok').trim(); if (t) w.wa_token = t; }
  w.hourly = Math.max(1, +v_('sm_hr') || 60); w.wa_otp_tpl = v_('sm_ot').trim(); w.wa_otp_lang = v_('sm_ol').trim() || 'tr'; w.wa_note_on = $('#sm_non').checked; w.wa_note_tpl = v_('sm_nt').trim(); w.wa_note_lang = v_('sm_nl').trim() || 'tr';
  w.wa_mkt_tpl = v_('sm_mt').trim(); w.wa_mkt_lang = v_('sm_ml').trim() || 'tr'; w.on = $('#sm_on').checked; P_WACHK = null;
  if (w.on && !(w.wa_phone_id && w.wa_token)) { w.on = false; toast('WhatsApp ayarları kaydedildi; gönderim kapalı kaldı: önce Telefon numarası kimliği ve erişim anahtarını girin.', true); }
  else toast('WhatsApp ayarları kaydedildi.');
  save(); admDirtyClear(); render(); }, 'sms');
ACT['wa-check'] = n9W(() => { n9S(); const w = S.wa;
  P_WACHK = w.wa_phone_id && w.wa_token ? { ok: true, name: S.set.siteName + ' (demo)', number: 'demo numarası', quality: 'GREEN' } : { ok: false, error: 'Önce Telefon numarası kimliği ve erişim anahtarını kaydedin.' };
  toast(P_WACHK.ok ? 'Demo: bağlantı testi benzetildi. Canlı sitede Meta\'ya bağlanılır.' : P_WACHK.error, !P_WACHK.ok); render(); }, 'sms');
FORM.smstest = n9W(() => { n9S(); const w = S.wa, to = v_('st_to').trim();
  if (!(w.wa_phone_id && w.wa_token)) return toast('Önce Telefon numarası kimliği ve erişim anahtarını kaydedin.', true);
  S.waLog.unshift({ id: uid('w'), u: S.cur, to, x: `[${w.wa_otp_tpl || 'yangpazar_kod'}] 123456 doğrulama kodunuzdur.`, t: now(), ev: 'test', status: 'Gönderildi (demo)', provider: 'whatsapp' });
  save(); toast('Deneme WhatsApp mesajı gönderildi (demo: Gönderim kayıtları\'na yazıldı).'); render(); }, 'sms');
FORM.ngset = n9W(() => { n9S(); const s = S.sms; const u = $('#ng_u');
  if (u && !u.disabled) { const h = v_('ng_h').trim(); if (h.length > 11) return toast('SMS başlığı en çok 11 karakter olabilir.', true); s.user = v_('ng_u').trim(); s.header = h; const p = v_('ng_p'); if (p) s.pass = p; }
  s.on = $('#ng_on').checked; s.hourly = Math.max(1, +v_('ng_hr') || 60); s.provider = 'NetGSM'; save(); admDirtyClear(); toast('SMS ayarları kaydedildi.'); render(); }, 'sms');
FORM.ngtest = n9W(() => { n9S(); const s = S.sms; if (!(s.user && s.pass && s.header)) return toast('Önce kullanıcı kodu, API şifresi ve SMS başlığını kaydedin.', true);
  S.smsLog.unshift({ id: uid('m'), u: S.cur, to: v_('ng_to').trim(), x: smsFill('{site} deneme SMS\'i. Deneme kodu: 123456'), t: now(), ev: 'test', status: 'Gönderildi (demo)', provider: 'netgsm' });
  save(); toast('Test SMS gönderildi (demo: Gönderim kayıtları\'na yazıldı).'); render(); }, 'sms');
FORM.ntfpol = n9W(() => { n9S(); const N = S.notify; N.tfa = v_('np_tfa') || 'wa'; N.reset = v_('np_reset') || 'mail';
  ['order', 'money'].forEach(g => { N[g] = N[g] || {}; ['mail', 'wa', 'sms'].forEach(c => { const i = $('#np_' + g + '_' + c); if (i) N[g][c] = i.checked; }); });
  save(); admDirtyClear(); toast('Bildirim kanalları kaydedildi.'); render(); }, 'sms');
FORM.tfatrust = n9W(() => { const n = Math.round(+v_('tt_days')); if (!(n >= 1 && n <= 730)) return toast('1 ile 730 gün arasında bir sayı yazın.', true);
  S.set.tfaDevice = $('#tt_dev').checked; S.set.tfaTrustDays = n; save(); admDirtyClear(); toast('Giriş doğrulaması ayarı kaydedildi.'); render(); }, 'sms');

/* ---------------- tanınan cihazlar (bu tarayıcı = yerel cihaz kimliği) ---------------- */
let N9_DEV = '';
function n9DevId() { if (N9_DEV) return N9_DEV; try { N9_DEV = localStorage.getItem('yangpazar_dev') || ''; } catch (e) { N9_DEV = ''; }
  if (!N9_DEV) { N9_DEV = 'dv' + Math.random().toString(36).slice(2, 10); try { localStorage.setItem('yangpazar_dev', N9_DEV); } catch (e) {} } return N9_DEV; }
function n9Ua() { const a = navigator.userAgent || ''; const b = /Edg\//.test(a) ? 'Edge' : /Firefox\//.test(a) ? 'Firefox' : /Chrome\//.test(a) ? 'Chrome' : /Safari\//.test(a) ? 'Safari' : 'Tarayıcı';
  const o = /iPhone|iPad/.test(a) ? 'iPhone / iPad' : /Android/.test(a) ? 'Android' : /Windows/.test(a) ? 'Windows' : /Mac OS X/.test(a) ? 'macOS' : /Linux/.test(a) ? 'Linux' : 'Bilinmeyen sistem'; return b + ' · ' + o; }
const n9DevLive = u => (u.devs || []).filter(x => x.used > now() - (+S.set.tfaTrustDays || 365) * D);
const n9Known = u => n9DevLive(u).some(x => x.id === n9DevId());
function n9DevAdd(u) { if (!u || !u.id) return; const id = n9DevId(); u.devs = (u.devs || []).filter(x => x.id !== id); u.devs.unshift({ id, ua: n9Ua(), created: now(), used: now() }); save(); }
function n9DevView(u) { if (u.devs == null) { u.devs = [{ id: n9DevId(), ua: n9Ua(), created: now() - 12 * D, used: now() }, { id: 'dv_demo_' + u.id, ua: 'Safari · iPhone / iPad', created: now() - 40 * D, used: now() - 6 * D }]; save(); }
  return { deviceMode: S.set.tfaDevice !== false, devices: n9DevLive(u).sort((a, b) => b.used - a.used).map(x => ({ id: x.id, ua: x.ua, created: x.created, used: x.used, current: x.id === n9DevId() })) }; }
ACT['dev-del'] = (d) => { const u = me(); if (!u) return; u.devs = (u.devs || []).filter(x => x.id !== d.id); save(); toast('Cihaz kaldırıldı; o cihazdan girişte yeniden kod sorulur.'); render(); };
ACT['logout-all'] = (d, e) => { const u = me(); if (!u) return; const b = e && e.target && e.target.closest ? e.target.closest('[data-act]') : null;
  if (b && !b.dataset.ok) { b.dataset.ok = 1; b.textContent = 'Emin misiniz? Tekrar basın'; setTimeout(() => { if (b.isConnected) render(); }, 4000); return; }
  u.devs = []; save(); toast('Tüm cihazlardan çıkış yapıldı; tanınan cihazlar silindi. Bir sonraki girişte kod sorulur.'); render(); };

/* ---------------- Hesabım › 2 adımlı doğrulama ve giriş kodu ---------------- */
tfaPanel = function (u) { if (!S.set.tfaOn) return ''; const R = n9Rd(), m = u.tfa || ''; return n9TfaPanel(u, R.waCode, R.sms, m ? n9DevView(u) : null); };
const N9_TFAL = { wa: 'WhatsApp', sms: 'SMS', mail: 'e-posta' };
/* kod kanalı: üyenin seçtiği, o kullanılamıyorsa Bildirim kanalları'ndaki sıra, sonra kalanlar (canlıdaki Channels::codeOrder) */
function n9CodeCh(u, pref) { const R = n9Rd(); const ok = c => c === 'mail' ? !!u.email : !!u.tel && (c === 'wa' ? R.waCode : R.sms);
  const L = [pref, S.notify.tfa, 'mail', 'wa', 'sms'].filter((c, i, a) => c && a.indexOf(c) === i && ok(c)); return L[0] || pref || 'mail'; }
{ const t0 = tfaStart; tfaStart = function (uid_, m, purpose, onOk) { n9S(); const u = user(uid_); if (purpose !== 'enable') m = n9CodeCh(u, m);
    if (purpose === 'login' || purpose === 'enable') { const o = onOk; onOk = () => { n9DevAdd(user(uid_)); o(); }; }
    return t0(uid_, m, purpose, onOk); }; }
{ const s0 = tfaSend; tfaSend = function () { if (!TFA || TFA.m !== 'wa') return s0();
    const u = user(TFA.u); TFA.code = String(Math.floor(100000 + Math.random() * 900000)); TFA.exp = now() + 3 * 60000; TFA.sent = now(); TFA.tries = 0; n9S();
    S.waLog.unshift({ id: uid('w'), u: u.id, to: u.tel, x: `[${S.wa.wa_otp_tpl || 'yangpazar_kod'}] ${TFA.code} doğrulama kodunuzdur.`, t: now(), ev: 'tfa', status: 'Gönderildi (demo)', provider: 'whatsapp' }); save(); }; }
{ const m0 = mTfa; mTfa = function (err) { m0(err); if (!TFA) return; const f = document.querySelector('#modal form[data-form=tfaf]'); if (!f) return; const u = user(TFA.u);
    const n = f.querySelector('.note-info'); if (n) n.innerHTML = `${({ wa: 'WhatsApp numaranıza', sms: 'Telefonunuza SMS ile', mail: 'E-posta adresinize' })[TFA.m] || 'E-posta adresinize'} (<b>${esc(TFA.m === 'mail' ? maskMail(u.email) : maskTel(u.tel))}</b>) 6 haneli bir kod gönderdik. Kod 3 dakika geçerlidir.`;
    const sw = f.querySelector('[data-act=tfa-switch]'); if (sw) { const alt = n9TfaAlt(u); if (alt) sw.textContent = alt === 'mail' ? 'E-postaya gönder' : N9_TFAL[alt] + ' olarak gönder'; else sw.remove(); }
    const dc = f.querySelector('.demo-code'); if (dc) dc.innerHTML = dc.innerHTML.replace('SMS ve e-posta servisi', 'WhatsApp, SMS ve e-posta servisi'); }; }
function n9TfaAlt(u) { if (!TFA) return ''; if (TFA.m !== 'mail') return u.email ? 'mail' : ''; if (!u.tel) return ''; const R = n9Rd();
  return [u.tfa, S.notify.tfa, 'wa', 'sms'].find(c => c === 'wa' ? R.waCode : c === 'sms' ? R.sms : false) || ''; }
ACT['tfa-switch'] = () => { if (!TFA) return; const alt = n9TfaAlt(user(TFA.u)); if (!alt) return; TFA.m = alt; tfaSend(); mTfa(); };
ACT['tfa-save'] = () => { const u = me(); if (!u) return; const R = n9Rd(); const v = (document.querySelector('input[name=tfa]:checked') || {}).value || ''; if (v === (u.tfa || '')) return toast('Değişiklik yok.');
  if ((v === 'wa' || v === 'sms') && !u.tel) return toast('Telefonla kod için önce profilinize cep telefonunuzu ekleyin.', true);
  if (v === 'wa' && !R.waCode) return toast('WhatsApp ile doğrulama şu an kullanılamıyor.', true); if (v === 'sms' && !R.sms) return toast('SMS ile doğrulama şu an kullanılamıyor.', true);
  if (v === 'mail' && !u.email) return toast('Önce profilinize e-posta ekleyin.', true);
  if (v) return tfaStart(u.id, v, 'enable', () => { u.tfa = v; save(); notify(u.id, `2 adımlı doğrulama açıldı (${N9_TFAL[v]}).`, '#hesabim'); toast('2 adımlı doğrulama açıldı.'); render(); });
  tfaStart(u.id, u.tfa, 'disable', () => { u.tfa = ''; save(); notify(u.id, '2 adımlı doğrulama kapatıldı.', '#hesabim'); toast('2 adımlı doğrulama kapatıldı.'); render(); }); };
/* yeni cihaz kuralı: kod bir kez girilen tarayıcıda (süre dolmadıysa) tekrar sorulmaz */
{ const a0 = ACT.as; ACT.as = (d, e) => { const u = user(d.id); n9S();
    if (u && u.id && !d.ok && needTfa(u) && S.set.tfaDevice !== false && n9Known(u)) { const x = u.devs.find(y => y.id === n9DevId()); if (x) x.used = now(); return a0(Object.assign({}, d, { ok: 1 }), e); }
    return a0(d, e); }; }
