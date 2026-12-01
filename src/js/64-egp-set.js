/* ================== 0.9: e-Gider Pusulası ayar kartı (Yönetim › Para çekme › Ayarlar) — YALNIZ YÖNETİM ==================
   Pusulaya girecek bütün bilgiler tek kartta, gruplu ve sade Türkçe: 1) şirket (düzenleyen) bilgileri — yasal sayfalardaki şirket
   bilgisiyle aynı kayıt, 2) belge numarası, 3) tutar / kesinti / açıklama, 4) alıcı (üye) bilgileri — otomatik, 5) e-Belge entegratörü
   ve API bilgileri ("Bağlantıyı test et"). Şirket bilgisi boşken "Şirket bilgileri girilmedi — pusula oluşturulamaz" uyarısı çıkar ve
   otomatik pusula çalışmaz. Demo (index.html) yerel durumla, canlı paket 98n-notify.js ile sunucuya bağlıdır. Üye ekranlarında yok.   */
const EGP_ISSUER = [
  ['unvan', 'Şirket unvanı', 'Ticaret sicilindeki tam unvan (şahıs işletmesinde ad soyad)', true],
  ['vkn', 'VKN / TCKN', 'Şirketin 10 haneli vergi kimlik no (şahıs işletmesinde 11 haneli T.C. kimlik no)', true],
  ['vd', 'Vergi dairesi', 'Ör. Kadıköy Vergi Dairesi', true],
  ['adres', 'Şirket adresi', 'Mahalle, cadde, no, ilçe / il', true],
  ['mersis', 'MERSİS no', '16 hane (şahıs işletmesinde yok)', false],
  ['sicil', 'Ticaret sicil no', 'Ör. İstanbul 123456', false],
  ['tel', 'Telefon', '', false],
  ['email', 'E-posta', '', false],
  ['kep', 'KEP adresi', '', false]];
/* entegratör listesi (canlıda sunucudan gelir: admin/settings/withdraw › integrators); demo için aynı şema */
var EGP_INT = [
  { id: 'none', name: 'Entegratör yok (şimdilik yalnız bu sitede numaralansın)', kind: 'manual', note: 'Pusulalar bu sitede numaralanır ve saklanır; GİB\'e gönderim yapılmaz. Şirket kurulup entegratörle anlaşınca buradan seçin.', fields: [] },
  { id: 'gib', name: 'GİB e-Belge Portalı (elle düzenleme)', kind: 'manual', note: 'Pusulayı GİB\'in ücretsiz portalında elle düzenleyebilirsiniz. API bilgisi gerekmez.', fields: [] },
  { id: 'uyumsoft', name: 'Uyumsoft', kind: 'reach', note: 'Uyumsoft web servis kullanıcısı.', fields: [{ k: 'user', label: 'Kullanıcı adı', type: 'text', required: true }, { k: 'pass', label: 'Şifre', type: 'secret', required: true }, { k: 'sube', label: 'Şube / birim kodu (varsa)', type: 'text' }, { k: 'url', label: 'Servis adresi (isteğe bağlı)', type: 'url' }] },
  { id: 'izibiz', name: 'İzibiz', kind: 'login', note: 'İzibiz web servis kullanıcısı.', fields: [{ k: 'user', label: 'Kullanıcı adı', type: 'text', required: true }, { k: 'pass', label: 'Şifre', type: 'secret', required: true }, { k: 'url', label: 'Servis adresi (isteğe bağlı)', type: 'url' }] }];
/* veri kaynağı: demo — yerel S.set; canlı — 98n-notify.js bu işlevi değiştirir */
var egpSrc = function () { const E = egpCfg(); const eb = S.set.ebelge || (S.set.ebelge = { provider: '', env: 'test', vals: {} });
  const iss = { unvan: E.company || '', vkn: E.vkn || '', vd: E.vd || '', adres: E.addr || '', mersis: E.mersis || '', sicil: E.sicil || '', tel: E.tel || '', email: E.email || '', kep: E.kep || '' };
  return { egp: E, issuer: iss, ebelge: eb, integrators: EGP_INT, admin: true, canCompany: true, issued: (S.wd || []).filter(w => w.egp).length }; };
function egpMissingOf(d) { const m = EGP_ISSUER.filter(f => f[3] && !String(d.issuer[f[0]] || '').trim()).map(f => f[1]);
  if (!/^[A-Za-z]{3}$/.test(String(d.egp.seri || '').trim())) m.push('Belge seri kodu (3 harf)'); return m; }
const egpBlockedTxt = m => m.length ? 'Şirket bilgileri girilmedi — pusula oluşturulamaz. Eksik: ' + m.join(', ') + '.' : '';
function egpSetCard() { const d = egpSrc(); if (!d) return ''; const E = d.egp || {}, I = d.issuer || {}, miss = d.missing || egpMissingOf(d);
  const yr = new Date().getFullYear(), seri = String(E.seri || '').toUpperCase(), lockSeri = false;
  const f = (k, l, h, req, val, dis) => `<div class="fld"><label for="egp_i_${k}">${l}${req ? ' <span class="egp9-req">zorunlu</span>' : ''}</label><input class="inp" id="egp_i_${k}" value="${esc(val || '')}" ${k === 'vkn' ? 'inputmode="numeric" maxlength="11"' : ''} ${dis ? 'disabled' : ''} autocomplete="off">${h ? `<span class="muted egp9-h">${esc(h)}</span>` : ''}</div>`;
  return `<form class="panel panel-b stack egp9" data-form="egpset">
    <div class="egp9-top"><div><h3 class="ph3">e-Gider Pusulası ayarları</h3><span class="muted" style="font-size:12.5px">Vergi mükellefi olmayan üyeye IBAN'dan ödeme yapıldığında kesilen e-Gider Pusulası (VUK Md. 234) için gereken bütün bilgiler. Bu bölüm yalnız yönetimde görünür; üyeler pusula görmez.</span></div></div>
    ${miss.length ? `<div class="note note-warn egp9-warn" role="alert"><b>Şirket bilgileri girilmedi — pusula oluşturulamaz.</b> Eksik: ${esc(miss.join(', '))}. Şirket kurulunca bu alanları doldurun; o zamana kadar ödemeler onaylanabilir ama pusula kesilmez.</div>` : '<div class="note note-ok">Pusula bilgileri tamam. Ödeme onaylanınca pusula kesilebilir.</div>'}
    <fieldset class="egp9-sec"><legend>1. Şirket (pusulayı düzenleyen) bilgileri</legend>
      <span class="muted egp9-h">Yasal sayfalardaki (Künye, KVKK…) şirket bilgisiyle aynı kayıttır; burada değiştirirseniz orada da değişir.${d.canCompany ? '' : ' Değiştirmek için "Site ayarları" yetkisi gerekir.'}</span>
      <div class="egp9-grid">${EGP_ISSUER.map(x => f(x[0], x[1], x[2], x[3], I[x[0]], !d.canCompany)).join('')}</div></fieldset>
    <fieldset class="egp9-sec"><legend>2. Belge numarası</legend>
      <div class="egp9-grid"><div class="fld"><label for="egp_seri">Belge seri kodu (3 harf) <span class="egp9-req">zorunlu</span></label><input class="inp mono" id="egp_seri" maxlength="3" value="${esc(seri)}" placeholder="ör. ABC" style="text-transform:uppercase" ${lockSeri ? 'disabled' : ''} autocomplete="off"><span class="muted egp9-h">${lockSeri ? '' : 'Entegratörünüzde tanımlı seriyle aynı olmalı. Seri değişirse numara o seride 1\'den başlar. Numara biçimi: ' + esc(seri || 'ABC') + yr + '000000001 (seri + yıl + 9 haneli sıra).'}</span></div></div></fieldset>
    <fieldset class="egp9-sec"><legend>3. Tutar, kesinti ve açıklama</legend>
      <div class="egp9-grid"><div class="fld"><label for="egp_stopaj">Gelir vergisi stopaj oranı (%)</label><input class="inp mono" id="egp_stopaj" type="number" min="0" max="40" step="0.5" value="${+E.stopaj || 0}"><span class="muted egp9-h">%0 = kesintisiz. Uygulanırsa üyeye gönderilen net tutardan düşülür; oranı mali müşavirinize sorun.</span></div>
        <div class="fld"><label for="egp_unit">Birim</label><input class="inp" id="egp_unit" maxlength="20" value="${esc(E.unit || 'Adet')}"><span class="muted egp9-h">Pusuladaki mal / hizmet satırının birimi.</span></div></div>
      <div class="fld"><label for="egp_desc">Mal / hizmet açıklaması (şablon)</label><textarea class="inp" id="egp_desc" rows="3" maxlength="500">${esc(E.descTpl || '')}</textarea><span class="muted egp9-h">{banka}, {iban}, {uye} yazdığınız yere ödemenin bilgileri gelir.</span></div>
      <div class="fld"><label for="egp_note">Pusula altı notu (isteğe bağlı)</label><input class="inp" id="egp_note" maxlength="300" value="${esc(E.note || '')}"></div></fieldset>
    <fieldset class="egp9-sec"><legend>4. Alıcı (ödeme yapılan üye) bilgileri — otomatik</legend>
      <ul class="egp9-ul"><li><b>Ad soyad ve T.C. kimlik no:</b> üyenin NVİ ile doğrulanmış kimliğinden</li><li><b>Telefon ve e-posta:</b> üyelik bilgilerinden</li><li><b>Banka, IBAN, tutar, kesinti, net ödenen:</b> çekim talebinden</li><li><b>Tarih, belge no, ETTN:</b> ödeme onaylanınca otomatik</li></ul>
      <span class="muted egp9-h">Bu bölümde girilecek bir şey yok. Tam T.C. kimlik no kayıtlı olmayan üyede pusula kesilmez; talepte uyarı görünür.</span></fieldset>
    <label class="chk" for="egp_auto"><input type="checkbox" id="egp_auto" ${E.autoOnApprove !== false ? 'checked' : ''}> Ödeme "Gönderildi" onaylanınca pusulayı otomatik oluştur${miss.length ? ' <span class="muted">(bilgiler tamamlanana kadar çalışmaz)</span>' : ''}</label>
    <div><button class="btn btn-primary">e-Gider Pusulası ayarlarını kaydet</button></div></form>
  ${egpIntCard(d)}`; }
function egpIntCard(d) { const eb = d.ebelge || {}, L = d.integrators || EGP_INT, cur = eb.provider || '', vals = eb.vals || {}, dis = !d.admin;
  const field = (it, x) => { const id = 'eb_' + it.id + '_' + x.k, v = (vals[it.id] || {})[x.k] || '';
    if (x.type === 'secret') return `<div class="fld"><label for="${id}">${esc(x.label)}${x.required ? ' <span class="egp9-req">zorunlu</span>' : ''}</label><input class="inp mono" id="${id}" type="password" autocomplete="new-password" value="" placeholder="${v ? 'Kayıtlı · değiştirmek için yeni değeri yazın' : 'Girilmedi'}" ${dis ? 'disabled' : ''}>${v ? `<span class="muted egp9-h">Kayıtlı: <span class="mono">${esc(v)}</span></span>` : x.hint ? `<span class="muted egp9-h">${esc(x.hint)}</span>` : ''}</div>`;
    const ph = x.type === 'url' ? ((it.urls || {})[eb.env === 'canli' ? 'canli' : 'test'] || '') : '';
    return `<div class="fld"><label for="${id}">${esc(x.label)}${x.required ? ' <span class="egp9-req">zorunlu</span>' : ''}</label><input class="inp${x.type === 'url' ? ' mono' : ''}" id="${id}" value="${esc(v)}" ${ph ? `placeholder="${esc(ph)}"` : ''} autocomplete="off" spellcheck="false" ${dis ? 'disabled' : ''}>${x.hint ? `<span class="muted egp9-h">${esc(x.hint)}</span>` : ''}</div>`; };
  const t = eb.lastTest;
  return `<form class="panel panel-b stack egp9" data-form="ebset"><div><h3 class="ph3">e-Belge entegratörü (pusulanın GİB'e iletilmesi)</h3><span class="muted" style="font-size:12.5px">Anlaştığınız entegratörü seçin; o firmanın API bilgileri hemen altında açılır. Bilgiler sunucuda şifreli saklanır, şifreler yalnız son iki karakteriyle görünür.</span></div>
    ${dis ? '<div class="note note-info">Entegratörü ve API bilgilerini yalnız yönetici değiştirebilir; siz bağlantıyı test edebilirsiniz.</div>' : ''}
    <div class="egp9-grid"><div class="fld"><label for="eb_prov">Entegratör</label><select class="inp" id="eb_prov" data-change="ebprov" ${dis ? 'disabled' : ''}><option value="" ${cur ? '' : 'selected'}>Seçin…</option>${L.map(i => `<option value="${esc(i.id)}" ${cur === i.id ? 'selected' : ''}>${esc(i.name)}</option>`).join('')}</select></div>
      <div class="fld"><span class="egp9-lbl">Ortam</span><div class="hstack egp9-env"><label class="chk" for="eb_env_t"><input type="radio" name="eb_env" id="eb_env_t" value="test" ${eb.env !== 'canli' ? 'checked' : ''} ${dis ? 'disabled' : ''}> Test</label><label class="chk" for="eb_env_c"><input type="radio" name="eb_env" id="eb_env_c" value="canli" ${eb.env === 'canli' ? 'checked' : ''} ${dis ? 'disabled' : ''}> Canlı</label></div><span class="muted egp9-h">Önce test ortamında deneyin; entegratör onay verince Canlı'ya geçin.</span></div></div>
    ${L.map(it => `<div class="egp9-int stack" data-ebp="${esc(it.id)}" ${cur === it.id ? '' : 'hidden'}><div class="note note-info" style="font-size:12.5px">${esc(it.note || '')}</div>${it.fields && it.fields.length ? `<div class="egp9-grid">${it.fields.map(x => field(it, x)).join('')}</div>` : ''}</div>`).join('')}
    ${t && cur ? `<div class="note ${t.ok === true ? 'note-ok' : t.ok === false ? 'note-bad' : 'note-info'}" id="eb_last">Son test (${esc(dtstr(t.t))}): ${esc(t.msg || '')}</div>` : ''}
    <div class="hstack" style="flex-wrap:wrap">${dis ? '' : '<button class="btn btn-primary">Entegratör bilgilerini kaydet</button>'}<button type="button" class="btn" data-act="eb-test" ${cur ? '' : 'disabled'}>Bağlantıyı test et</button></div></form>`; }
CHG.ebprov = (el) => { const f = el.closest('form'); if (!f) return; f.querySelectorAll('[data-ebp]').forEach(g => { g.hidden = g.dataset.ebp !== el.value; }); const b = f.querySelector('[data-act="eb-test"]'); if (b) b.disabled = true; };
/* formdan okunan değerler (demo ve canlı ortak) */
function egpFormBody() { const b = { seri: v_('egp_seri').trim().toUpperCase(), stopaj: Math.max(0, Math.min(40, +String(v_('egp_stopaj')).replace(',', '.') || 0)), unit: v_('egp_unit').trim(),
    descTpl: ($('#egp_desc') || {}).value || '', note: v_('egp_note').trim(), autoOnApprove: !!($('#egp_auto') || {}).checked, issuer: {} };
  EGP_ISSUER.forEach(x => { const i = $('#egp_i_' + x[0]); if (i && !i.disabled) b.issuer[x[0]] = i.value.trim(); }); if ($('#egp_seri') && $('#egp_seri').disabled) delete b.seri; return b; }
function ebFormBody() { const p = v_('eb_prov'); const env = (document.querySelector('input[name=eb_env]:checked') || {}).value || 'test'; const vals = {};
  document.querySelectorAll('[data-ebp="' + p + '"] input').forEach(i => { const k = i.id.slice(('eb_' + p + '_').length); if (i.type === 'password' && !i.value) return; vals[k] = i.value.trim(); });
  return { provider: p, env, vals }; }

if (typeof YP_PROD === 'undefined' || !YP_PROD) {
  /* demo: yerel kayıt */
  FORM.egpset = () => { const b = egpFormBody(), E = egpCfg(); if (b.seri != null) { if (b.seri && !/^[A-Z]{3}$/.test(b.seri)) return toast('Belge seri kodu tam 3 harf olmalı.', true); E.seri = b.seri; }
    Object.assign(E, { stopaj: b.stopaj, unit: b.unit || 'Adet', descTpl: b.descTpl, note: b.note, autoOnApprove: b.autoOnApprove });
    const I = b.issuer; E.company = I.unvan; E.vkn = I.vkn; E.vd = I.vd; E.addr = I.adres; E.mersis = I.mersis; E.sicil = I.sicil; E.tel = I.tel; E.email = I.email; E.kep = I.kep;
    save(); const m = egpMissingOf(egpSrc()); toast(m.length ? 'Kaydedildi. ' + egpBlockedTxt(m) : 'e-Gider Pusulası ayarları kaydedildi.', !!m.length); render(); };
  FORM.ebset = () => { const b = ebFormBody(), eb = egpSrc().ebelge; eb.provider = b.provider; eb.env = b.env; eb.vals[b.provider] = Object.assign({}, eb.vals[b.provider] || {}, b.vals);
    Object.keys(eb.vals[b.provider]).forEach(k => { const x = (EGP_INT.find(i => i.id === b.provider) || { fields: [] }).fields.find(y => y.k === k); if (x && x.type === 'secret' && eb.vals[b.provider][k] && b.vals[k]) eb.vals[b.provider][k] = '••••••' + String(b.vals[k]).slice(-2); });
    eb.lastTest = null; save(); toast('Entegratör bilgileri kaydedildi (demo).'); render(); };
  ACT['eb-test'] = () => { const eb = egpSrc().ebelge; eb.lastTest = { ok: null, t: now(), msg: 'Demo: gerçek bağlantı yapılmaz. Canlı sitede seçilen entegratörün servisine bağlanılır.' }; save(); render(); };
  /* şirket bilgisi yokken pusula kesilmez */
  { const ok0 = ACT['wd-ok']; if (ok0) ACT['wd-ok'] = (d) => { const m = egpMissingOf(egpSrc()); if (!m.length) return ok0(d); const E = egpCfg(), a = E.autoOnApprove; E.autoOnApprove = false;
      try { ok0(d); } finally { E.autoOnApprove = a; save(); } toast('Ödeme onaylandı ancak e-Gider Pusulası kesilmedi: ' + egpBlockedTxt(m), true); }; }
  { const f0 = FORM.egpissue; if (f0) FORM.egpissue = (f) => { const w = S.wd.find(x => x.id === f.dataset.id), m = egpMissingOf(egpSrc()); if (m.length && !(w && w.egp)) return toast(egpBlockedTxt(m), true); return f0(f); }; }
}
