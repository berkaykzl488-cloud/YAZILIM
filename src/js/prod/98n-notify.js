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
const N9_CH = { mail: 'E-posta', wa: 'WhatsApp', sms: 'SMS' };
const n9Err = d => d && d.err ? `<div class="note note-bad">${esc(d.err)}</div>` : '';
const n9Help = t => `<span class="muted egp9-h">${t}</span>`;

/* ---------------- menü: E-posta, WhatsApp & SMS ---------------- */
{ const it = ADM_NAV.flatMap(g => g.items).find(i => i.k === 'sms');
  if (it) { it.l = 'E-posta, WhatsApp & SMS'; it.desc = 'Mesaj şablonları, e-posta / WhatsApp / SMS ayarları, bildirim kanalları, gönderim kayıtları.'; it.kw = 'sms netgsm whatsapp e-posta mail şablon doğrulama kodu cihaz';
    const S0 = it.subs || []; const has = s => S0.some(x => x.s === s);
    if (!has('sms')) { const i = S0.findIndex(x => x.s === 'whatsapp'); S0.splice(i < 0 ? S0.length : i + 1, 0, { s: 'sms', l: 'SMS (NetGSM)', kw: 'netgsm sms başlık' }); }
    if (!has('kanallar')) { const i = S0.findIndex(x => x.s === 'kayitlar'); S0.splice(i < 0 ? S0.length : i, 0, { s: 'kanallar', l: 'Bildirim kanalları', kw: 'politika sipariş doğrulama cihaz' }); }
    it.subs = S0; } }
ACT.ntab = (d) => admGo('sms', ({ tpl: 'sablonlar', mail: 'eposta', wa: 'whatsapp', sms: 'sms', ch: 'kanallar', log: 'kayitlar' })[d.t] || (d.t && d.t !== 'undefined' ? d.t : 'whatsapp'));

/* ---------------- sayfalar ---------------- */
const n9Lock = d => d.admin ? '' : '<div class="note note-info">Sağlayıcı ve hesap bilgilerini (anahtar, şifre, kullanıcı kodu) yalnız yönetici değiştirebilir; siz saatlik sınırı ve olay ayarlarını değiştirebilirsiniz.</div>';
function n9SmsForm(s, st, d) { const ready = !!(s.user && s.pass && s.header), dis = d.admin ? '' : 'disabled';
  return `<form class="stack" data-form="ngset"><div class="panel panel-b stack"><div class="hstack" style="justify-content:space-between;flex-wrap:wrap;gap:8px"><div class="eyebrow">SMS · NetGSM</div>${s.on ? '<span class="pill p-tamam">Açık</span>' : ready ? '<span class="pill p-bekliyor">Kapalı</span>' : '<span class="pill p-bekliyor">Kurulmadı</span>'}</div>
    <div class="note note-info">Doğrulama kodları ve (Bildirim kanalları'nda seçerseniz) sipariş bildirimleri NetGSM üzerinden SMS olarak gider. Bilgiler yalnız buradan girilir ve sunucuda şifreli saklanır; API şifresi yalnız son iki karakteriyle görünür. SMS ücreti NetGSM paketinizden düşer (155 karakter = 1 SMS).</div>${n9Lock(d)}
    <div class="row3"><label class="chk" for="ng_on"><input type="checkbox" id="ng_on" ${s.on ? 'checked' : ''}> SMS gönderimi açık</label><div class="fld"><label for="ng_hr">Saatlik sınır (bildirimler)</label><input class="inp" id="ng_hr" type="number" min="1" value="${+s.hourly || 60}">${n9Help('Doğrulama kodları bu sınıra takılmaz.')}</div><div></div></div>
    <div class="row3"><div class="fld"><label for="ng_u">Kullanıcı kodu (abone no)</label><input class="inp mono" id="ng_u" value="${esc(s.user || '')}" autocomplete="off" placeholder="ör. 850xxxxxxx" ${dis}>${n9Help('NetGSM paneli › Abonelik bilgileri. Ayrı bir API alt kullanıcısı açtıysanız onun kodu.')}</div>
      <div class="fld"><label for="ng_p">API şifresi</label><input class="inp mono" id="ng_p" type="password" autocomplete="new-password" value="" placeholder="${s.pass ? 'Kayıtlı · değiştirmek için yeni değeri yazın' : 'Girilmedi'}" ${dis}>${s.pass ? `<span class="muted egp9-h">Kayıtlı: <span class="mono">${esc(s.pass)}</span></span>` : n9Help('NetGSM paneli › Ayarlar › API işlemleri (alt kullanıcı şifresi).')}</div>
      <div class="fld"><label for="ng_h">SMS başlığı</label><input class="inp mono" id="ng_h" value="${esc(s.header || '')}" maxlength="11" autocomplete="off" placeholder="ör. YANGPAZAR" ${dis}>${n9Help('NetGSM\'de onaylı gönderici adı (en çok 11 karakter), harfi harfine aynı.')}</div></div>
    ${st ? `<div class="muted" style="font-size:12.5px">Son bir saatte gönderilen: <b>${NUM(st.smsLastHour || 0)}</b> SMS</div>` : ''}</div>${aSave('SMS ayarlarını kaydet')}</form>
  <form class="panel panel-b stack" data-form="ngtest"><div class="eyebrow">Test SMS gönder</div><span class="muted" style="font-size:12.5px">Kayıtlı bilgilerle bu numaraya sahte <b class="mono">123456</b> kodlu bir deneme SMS'i gönderilir. Önce kaydedin.</span><div class="row3" style="align-items:end"><div class="fld"><label for="ng_to">Telefon</label><input class="inp mono" id="ng_to" placeholder="05xx xxx xx xx" required value="${esc((me() || {}).tel || '')}" inputmode="tel"></div><button class="btn btn-sm" ${ready ? '' : 'disabled'}>Test SMS gönder</button></div></form>
  <div class="panel"><div class="panel-h"><h3>NetGSM kurulumu · adım adım</h3></div><div class="panel-b"><ol class="stack" style="margin:0;padding-left:20px;gap:8px;font-size:13.5px;line-height:1.5">
    <li><b>netgsm.com.tr</b> adresinden kurumsal hesap açın ve bir SMS paketi alın.</li>
    <li>Panelde <b>SMS başlığı</b> (gönderici adı, ör. YANGPAZAR) başvurusu yapın; onaylanınca başlığı yukarıya aynen yazın.</li>
    <li>Ayarlar › <b>API işlemleri</b>: API erişimini açın, bir alt kullanıcı oluşturun; sunucunuzun IP kısıtı varsa sitenizin sunucu IP'sini ekleyin.</li>
    <li>Kullanıcı kodunu ve API şifresini girip kaydedin, kendi numaranıza <b>Test SMS</b> gönderin. Geldiyse "SMS gönderimi açık"ı işaretleyip yeniden kaydedin.</li></ol></div></div>`; }
function n9Policy(d) { const P = d.policy || {}, C = {}; (P.channels || []).forEach(c => { C[c.id] = c; });
  const chip = c => C[c] ? (C[c].ready ? '<span class="pill p-tamam">hazır</span>' : '<span class="pill p-bekliyor">kurulmadı / kapalı</span>') : '';
  const T = d.tfa || {}, opts = (sel, name) => ['wa', 'sms', 'mail'].map(c => `<option value="${c}" ${sel === c ? 'selected' : ''}>${N9_CH[c]}</option>`).join('');
  return `<form class="panel panel-b stack" data-form="ntfpol"><div class="eyebrow">Hangi bildirim nereden gitsin?</div>
    <div class="note note-info">Kural: e-posta, WhatsApp ve SMS <b>yalnız siparişlerle ilgili</b> olaylarda ve para çekme sonucunda kullanılır. Hoş geldin, ilan onayı, bakiye yükleme, kimlik, şifre değişti gibi diğer her şey <b>yalnız site içi bildirim</b> olarak gider. E-posta ayrıca şifre yenileme bağlantısı için kullanılır.</div>
    <div class="tbl-w"><table class="tbl n9pol"><thead><tr><th>Olay grubu</th>${['mail', 'wa', 'sms'].map(c => `<th>${N9_CH[c]} ${chip(c)}</th>`).join('')}</tr></thead><tbody>
      ${(P.groups || []).map(g => `<tr><td><b>${esc(g.name)}</b><div class="muted" style="font-size:12px">${esc(g.desc)}</div></td>${['mail', 'wa', 'sms'].map(c => `<td><label class="chk" for="np_${g.id}_${c}"><input type="checkbox" id="np_${g.id}_${c}" ${g.on && g.on[c] ? 'checked' : ''}> <span class="n9m">${N9_CH[c]}</span></label></td>`).join('')}</tr>`).join('')}
      <tr><td><b>Diğer her şey</b><div class="muted" style="font-size:12px">Hoş geldin, ilan, bakiye yükleme, kimlik, şifre değişti, mesaj, çekiliş…</div></td><td colspan="3"><span class="muted">Yalnız site içi bildirim</span></td></tr></tbody></table></div>
    ${n9Help('Bir kanal "kurulmadı / kapalı" ise işaretli olsa da kullanılmaz. Tek tek olayları Mesaj şablonları sayfasından kapatabilirsiniz. SMS mesaj başına ücretlidir.')}
    <div class="row2"><div class="fld"><label for="np_tfa">Giriş doğrulama kodu — üyenin kanalı kullanılamazsa önce</label><select class="inp" id="np_tfa">${opts(P.tfa)}</select>${n9Help('Üye 2 adımlı doğrulamada kendi kanalını seçer; o kanal kapalıysa buradaki, o da yoksa diğerleri denenir.')}</div>
      <div class="fld"><label for="np_reset">Şifre sıfırlama — önce</label><select class="inp" id="np_reset">${opts(P.reset)}</select>${n9Help('E-posta seçiliyse üyeye tek kullanımlık bağlantı + kod gider (önerilir); WhatsApp / SMS\'te yalnız kod.')}</div></div>
    ${aSave('Bildirim kanallarını kaydet')}</form>
  <form class="panel panel-b stack" data-form="tfatrust"><div class="eyebrow">Giriş doğrulaması · yeni cihaz kuralı</div>
    <div class="note note-info">2 adımlı doğrulamayı açan üyeye kod <b>yalnız yeni ya da farklı bir cihazdan</b> girişte sorulur. Kod bir kez doğru girilen tarayıcı tanınır; çıkış yapsa da tekrar sorulmaz. Şifre değişince, üye "Tüm cihazlardan çık" deyince ya da cihazı listesinden kaldırınca tanıma silinir.</div>
    <label class="chk" for="tt_dev"><input type="checkbox" id="tt_dev" ${T.device !== false ? 'checked' : ''}> Yeni cihazda doğrulama (açık: kod yalnız yeni cihazda · kapalı: her girişte kod)</label>
    <div class="row3" style="align-items:end"><div class="fld"><label for="tt_days">Cihaz kaç gün hatırlansın</label><input class="inp mono" id="tt_days" type="number" min="1" max="${+T.maxDays || 730}" value="${+T.days || 365}">${n9Help('Her girişte süre yeniden başlar. 365 gün önerilir.')}</div><div><button class="btn btn-primary" type="submit">Kaydet</button></div></div></form>`; }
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

/* ---------------- mesaj şablonları: e-posta + WhatsApp + SMS ---------------- */
const n9Parts = m => { const uni = /[^\x20-\x7E]/.test(m), n = m.length; return n <= 160 && !uni ? 1 : Math.max(1, Math.ceil(n / 155)); };
function n9SmsPrev(x) { const m = smsFill(x || ''); const p = n9Parts(m); return `<div class="phone"><small>SMS · ${esc(((API.cache['adm:mail'] || {}).v || {}).sms && API.cache['adm:mail'].v.sms.header || 'BAŞLIK')}</small><p>${esc(m) || '<span class="muted">Mesaj boş</span>'}</p></div><div class="muted n9cnt" style="font-size:11.5px;margin-top:4px">${m.length} karakter · <b>${p}</b> SMS${p > 1 ? ' (uzun mesaj birden çok SMS olarak ücretlendirilir)' : ''}</div>`; }
function n9Tpl() { const d0 = P6.tpl; if (d0 && d0.templates && !(d0.templates || []).some(t => t.k === ui.tplk)) { const f = d0.templates.find(t => t.group !== 'site'); if (f) ui.tplk = f.k; }
  const r = p6TplPage(); const d = P6.tpl; if (!d || d.err || !r || !r.body) return r;
    const L = d.templates || []; const k = L.some(t => t.k === ui.tplk) ? ui.tplk : (L[0] || {}).k; const T = L.find(t => t.k === k); if (!T) return r; const ch = d.channels || {};
    let b = r.body;
    // liste rozetleri: grup ve kanal
    b = b.replace(/<button class="(on|)" data-act="tplk" data-k="([^"]+)"><b>([^<]*)<\/b><span>[\s\S]*?<\/span><\/button>/g, (m0, on, kk, nm) => { const x = L.find(t => t.k === kk) || {};
      const chips = x.group === 'site' ? '<i>Yalnız site bildirimi</i>' : [x.mail ? `<i class="${x.mail.on ? 'ok' : ''}">E-posta</i>` : '', x.wa ? `<i class="${x.wa.on ? 'ok' : ''}">WhatsApp</i>` : '', x.sms ? `<i class="${x.sms.on ? 'ok' : ''}">SMS</i>` : ''].join('');
      return `<button class="${on}" data-act="tplk" data-k="${kk}"><b>${nm}</b><span><i class="n9g">${esc(x.groupName || '')}</i>${chips}</span></button>`; });
    if (T.group === 'site') {
      b = b.replace(/<div class="panel-b stack">[\s\S]*<\/div>(<div class="asave">[\s\S]*?<\/div>)<\/form>/, `<div class="panel-b stack"><div class="note note-info"><b>Yalnız site içi bildirim.</b> 0.9 kuralı gereği bu olay için e-posta, WhatsApp ya da SMS gönderilmez; üye bildirimi sitede (zil simgesi) görür.</div></div></form>`);
      b = b.replace(/<button type="button" class="btn btn-sm" data-act="tpldef"[^>]*>Varsayılana döndür<\/button>/, '');
      return Object.assign({}, r, { body: b }); }
    const X = T.sms; if (X) { const sec = `<section class="tplsec"><div class="tplsec-h"><b>SMS (NetGSM)</b><label class="chk" for="tp_xe"><input type="checkbox" id="tp_xe" ${X.on ? 'checked' : ''} ${T.always ? 'disabled title="Her zaman gönderilir"' : ''}> ${T.always ? 'Her zaman gönderilir' : 'Gönderilsin'}</label></div>
        ${ch.sms ? '' : '<div class="note note-warn">SMS gönderimi kapalı ya da kurulmadı; metin kaydedilir ama SMS gitmez. <a href="#yonetim/sms/sms">SMS ayarları</a></div>'}
        ${X.needCode ? '<div class="note note-info">Bu SMS\'te <b class="mono">{kod}</b> değişkeni zorunludur.</div>' : ''}
        <div class="tplgrid"><div class="fld" style="min-width:0"><label for="tp_xb">SMS metni</label><textarea class="inp" id="tp_xb" rows="3" data-change="tplprev" maxlength="900">${esc(X.x)}</textarea><span class="muted" style="font-size:11.5px">Tek satır olarak gider. 155 karakteri geçerse birden çok SMS sayılır; kısa tutun.</span></div><div id="tpv_x">${n9SmsPrev(X.x)}</div></div></section>`;
      b = b.replace(/(<\/section>)(\s*<\/div><div class="asave">)/, '$1' + sec + '$2'); if (b.indexOf('id="tp_xb"') < 0) b = b.replace(/(<\/div>)(<div class="asave">)/, sec + '$1$2'); }
    b = b.replace('data-act="tpldef" data-k="' + esc(k) + '" disabled', 'data-act="tpldef" data-k="' + esc(k) + '"' + ((T.mail && T.mail.custom) || (T.wa && T.wa.custom) || (X && X.custom) ? '' : ' disabled'));
    return Object.assign({}, r, { desc: 'E-posta, WhatsApp ve SMS metinlerini olay olay düzenleyin. Bu kanallar yalnız sipariş ve para çekme sonucu olaylarında, doğrulama kodunda ve şifre sıfırlamada kullanılır; diğer olaylar yalnız site bildirimidir.', body: b }); }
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
tfaPanel = function (u) { if (!S.set.tfaOn) return ''; const m = u.tfa || ''; const wa = !!S.set.waOn, sm = !!API.smsOn;
  const sub = (on, nm) => !on ? nm + ' ile doğrulama şu an kullanılamıyor' : u.tel ? maskTel(u.tel) : 'Önce profilinize cep telefonu ekleyin';
  const O = [['', 'Kapalı', 'Sadece şifreyle giriş', false], ['wa', 'WhatsApp ile kod', sub(wa, 'WhatsApp'), !wa || !u.tel], ['sms', 'SMS ile kod', sub(sm, 'SMS'), !sm || !u.tel], ['mail', 'E-posta ile kod', u.email ? maskMail(u.email) : 'Önce e-posta ekleyin', false]]
    .filter(o => o[0] !== 'sms' || sm || m === 'sms');
  const D = m ? n9Dev() : null;
  const dev = !m ? '' : !D ? `<div class="muted" style="font-size:12.5px">Tanınan cihazlar yükleniyor…</div>` : D.err ? '' : `<div class="eyebrow" style="margin-top:6px">Tanınan cihazlar</div>
    <p class="muted" style="margin:0;font-size:12.5px">${D.deviceMode === false ? 'Şu an her girişte kod isteniyor.' : 'Bu cihazlardan girişte kod sorulmaz. Tanımadığınız bir cihaz görürseniz kaldırın ve şifrenizi değiştirin.'}</p>
    ${(D.devices || []).length ? `<div class="feed n9dev">${D.devices.map(x => `<div><span><b>${esc(x.ua)}</b>${x.current ? ' <span class="pill p-tamam">Bu cihaz</span>' : ''}<br><span class="muted" style="font-size:12px">Son giriş ${esc(dtstr(x.used))} · ilk ${esc(dtstr(x.created))}${x.ip ? ' · ' + esc(x.ip) : ''}</span></span><button type="button" class="btn btn-sm" data-act="dev-del" data-id="${esc(x.id)}">Kaldır</button></div>`).join('')}</div>` : '<span class="muted" style="font-size:12.5px">Henüz tanınan cihaz yok; bir sonraki kodlu girişte bu cihaz eklenir.</span>'}
    <div><button type="button" class="btn btn-sm btn-bad" data-act="logout-all">Tüm cihazlardan çık</button></div>`;
  return `<div class="panel panel-b stack" style="max-width:560px"><div class="eyebrow">2 adımlı doğrulama</div><p class="muted" style="margin:0;font-size:13px">Açarsanız <b>yeni ya da farklı bir cihazdan</b> girişte şifrenizden sonra 6 haneli bir kod istenir; kodu bir kez girdiğiniz cihazda (çıkış yapsanız da) tekrar sorulmaz. Şifreniz başkasının eline geçse bile hesabınıza başka cihazdan girilemez.</p>
    <div class="tfaopts">${O.map(([k, t, s, dis]) => `<label for="tf_${k || 'off'}" ${dis ? 'style="opacity:.6;cursor:not-allowed" title="' + esc(s) + '"' : ''}><input type="radio" name="tfa" id="tf_${k || 'off'}" value="${k}" ${m === k ? 'checked' : ''} ${dis && m !== k ? 'disabled' : ''}><b>${t}</b><span>${esc(s)}</span></label>`).join('')}</div>
    <div class="hstack"><button type="button" class="btn btn-primary" data-act="tfa-save">Kaydet</button><span class="chip ${m ? 'ok' : ''}">${m ? 'Açık · ' + ({ mail: 'e-posta', wa: 'WhatsApp', sms: 'SMS' })[m] : 'Kapalı'}</span></div><span class="muted" style="font-size:12px">Açarken ve kapatırken güvenliğiniz için bir doğrulama kodu istenir.${(m === 'wa' && !wa) || (m === 'sms' && !sm) ? ' ' + N9_CH[m] + ' şu an kapalı olduğu için giriş kodunuz e-postanıza gönderilir.' : ''}</span>${dev}</div>`; };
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
