/* ================== Arayüz 0.9 (docs/ISTEKLER-0.9.md §D) ==================
   Demo ve canlı pakette ortak parçalar (canlı paketteki prod/ dosyalarından SONRA yüklenir; onların işleyicilerini de sarar):
     - ordList: Aldıklarım / Sattıklarım — masaüstünde tablo, ≤760 px'te kart (yatay kaydırma yok, Onayla düğmesi tam görünür)
     - wdWizard: Para çek — 1 Tutar · 2 Banka hesabı · 3 Kontrol ve onay; tek <form data-form="withdraw"> (alan kimlikleri aynı,
       FORM.withdraw değişmedi), adımlar arasında yeniden çizim yok. wdReqs: çekim taleplerim, durum zaman çizelgesiyle
     - admWdTalepler: Yönetim › Para çekme › Talepler — sade liste → "İncele" → 1 Bilgileri kontrol et · 2 Parayı gönder · 3 Sonucu kaydet
     - alt bilgi parçaları: sosyal medya simgeleri (yönetimden; boşsa gizli), ödeme logoları (çizim, görsel dosyası yok), şirket künyesi
       (yalnız dolu alanlar)
   Üye ekranlarında e-Gider / pusula ifadesi YOKTUR (yalnız "İşlem ücreti" ve "Vergi kesintisi"). Satır içi on*= işleyicisi yok (CSP). */
const UI9_PROD = typeof YP_PROD !== 'undefined' && !!YP_PROD;
const UI9_SV = p => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${p}</svg>`;

/* ================= üst satır: marka yazısı (dar ekranda ".com" gizlenir, logo hiç bozulmaz) ================= */
function brandName() { const n = String(S.set.siteName || ''); const m = n.match(/^(.+?)(\.[a-z]{2,6}(?:\.[a-z]{2})?)$/i);
  return m ? `<span class="bn">${esc(m[1])}</span><span class="bn-tld">${esc(m[2])}</span>` : `<span class="bn">${esc(n)}</span>`; }

/* ================= siparişler: tablo + mobil kart ================= */
const ordHot = (role, o) => (role === 's' && o.status === 'odendi') || (role === 'b' && o.status === 'teslim');
const ordBtn = (role, o) => `<a class="btn btn-sm ${ordHot(role, o) ? 'btn-primary' : ''}" href="#siparis-${esc(o.id)}">${role === 's' && o.status === 'odendi' ? 'Teslim et' : role === 'b' && o.status === 'teslim' ? 'Onayla' : 'Detay'}</a>`;
/** L: siparişler, role: 'b' (aldıklarım) | 's' (sattıklarım). opt.extra(o): durumun altına ek satır (geri sayım), opt.amount(o) */
function ordList(L, role, opt) { opt = opt || {};
  const amt = opt.amount || (o => role === 'b' ? o.total : (o.net != null ? o.net : o.total * (1 - (o.rate || 0) / 100)));
  const ex = opt.extra || (() => ''); const who = o => esc((user(role === 'b' ? o.seller : o.buyer) || {}).name || '—');
  const pill = o => `<span class="pill p-${esc(o.status)}">${esc(ST[o.status] || o.status)}</span>`;
  const qty = o => o.qty > 1 ? ` <span class="muted">×${NUM(o.qty)}</span>` : '';
  const amtL = role === 'b' ? 'Tutar' : 'Size geçecek', whoL = role === 'b' ? 'Satıcı' : 'Alıcı';
  return `<div class="olist"><div class="tbl-w olist-t"><table class="tbl otbl${opt.cls ? ' ' + opt.cls : ''}"><thead><tr><th>Sipariş</th><th>Ürün</th><th>${whoL}</th><th>Durum</th><th class="num">${amtL}</th><th><span class="vh">İşlem</span></th></tr></thead><tbody>${L.map(o => `<tr data-oid="${esc(o.id)}"${ordHot(role, o) ? ' class="hot"' : ''}><td class="mono ot-no">#${esc(o.id)}${o.t ? `<div class="muted ot-d">${dtstr(o.t)}</div>` : ''}</td><td class="ot-t">${esc(o.title)}${qty(o)}</td><td>${who(o)}</td><td>${pill(o)}${ex(o)}</td><td class="num">${TL(amt(o))}</td><td class="ot-a">${ordBtn(role, o)}</td></tr>`).join('')}</tbody></table></div>
  <ul class="ocards">${L.map(o => `<li class="ocard${ordHot(role, o) ? ' hot' : ''}" data-ocard="${esc(o.id)}"><div class="oc-h"><span class="mono">#${esc(o.id)}</span>${pill(o)}</div><a class="oc-t" href="#siparis-${esc(o.id)}">${esc(o.title)}${qty(o)}</a><div class="oc-m"><span>${whoL}: <b>${who(o)}</b></span>${o.t ? `<span>${dtstr(o.t)}</span>` : ''}</div>${ex(o)}<div class="oc-f"><span class="oc-p"><small>${amtL}</small><b class="mono">${TL(amt(o))}</b></span>${ordBtn(role, o)}</div></li>`).join('')}</ul></div>`; }

/* ================= para çek: adım adım (üye) ================= */
const WD_STEPS = ['Tutar', 'Banka hesabı', 'Kontrol ve onay'];
const wdNum = s => { const x = String(s == null ? '' : s).trim().replace(/\s/g, ''); return +(x.includes(',') ? x.replace(/\./g, '').replace(',', '.') : x) || 0; };
const wdNorm = s => String(s || '').toLocaleLowerCase('tr-TR').replace(/\s+/g, ' ').trim();
function wdD(u) { if (!ui.wdD || ui.wdD.u !== (u && u.id)) ui.wdD = { u: u && u.id, step: 1, amt: '' }; return ui.wdD; }
function wdWizard(u) { const IB = u.ibans || [], D = wdD(u), st = D.step || 1;
  const sel = D.sel && (D.sel === '_new' || IB.some(b => b.id === D.sel)) ? D.sel : (IB[0] ? IB[0].id : '_new');
  const fee = S.set.wdFee && S.set.wdFee.on, nm = fullName(u);
  const nav = (back, next) => `<div class="wd-nav">${back ? '<button type="button" class="btn" data-act="wd-back">Geri</button>' : '<span></span>'}${next}</div>`;
  return `<div class="panel wdwiz"><form class="wdf" data-form="withdraw" data-step="${st}" novalidate>
  <ol class="wdst">${WD_STEPS.map((t, i) => `<li data-n="${i + 1}" class="${i + 1 < st ? 'done' : i + 1 === st ? 'on' : ''}"${i + 1 === st ? ' aria-current="step"' : ''}><i>${i + 1}</i><span>${t}</span></li>`).join('')}</ol>
  <section class="wds" data-s="1"${st !== 1 ? ' hidden' : ''} aria-label="1. adım: tutar">
    <div class="wd-bal"><span><small>Çekilebilir bakiyeniz</small><b class="mono">${TL(u.bal || 0)}</b></span><span class="muted">En az ${TL(S.set.minWithdraw)} · İşlem ücreti ${esc(wdFeeTxt())}${+u.bonus > 0 ? `<br>Yalnız alışverişte kullanılan ${TL(u.bonus)} çekilemez` : ''}</span></div>
    <div class="fld"><label for="w_amt">Çekmek istediğiniz tutar (TL)</label><div class="wd-amt"><input class="inp mono" id="w_amt" type="number" min="${+S.set.minWithdraw || 0}" max="${+u.bal || 0}" step="0.01" inputmode="decimal" required data-change="wdcalc" value="${esc(D.amt || '')}" placeholder="0,00" autocomplete="off"><button type="button" class="btn" data-act="wd-all">Tümü</button></div></div>
    <div class="sum wdsum" id="wdsum"><div><span class="muted">Çekilecek tutar</span><b class="mono" id="wd_a">${TL(0)}</b></div><div><span class="muted">İşlem ücreti</span><b class="mono" id="wd_f">${fee ? TL(0) : 'Ücretsiz'}</b></div>${wdTaxPct() ? `<div><span class="muted">Vergi kesintisi (%${wdTaxPct()})</span><b class="mono" id="wd_st">${TL(0)}</b></div>` : ''}<div class="tot"><span>IBAN'ınıza gönderilecek net tutar</span><b class="mono" id="wd_n">${TL(0)}</b></div></div>
    <div class="wd-err" role="alert" hidden></div>
    ${nav(false, '<button type="button" class="btn btn-primary" data-act="wd-next">Devam</button>')}
  </section>
  <section class="wds" data-s="2"${st !== 2 ? ' hidden' : ''} aria-label="2. adım: banka hesabı">
    <div class="fld"><span class="lbl">Para hangi hesaba gönderilsin?</span><div class="ibl">${IB.map(b => `<label for="wi_${esc(b.id)}"><input type="radio" name="wiban" id="wi_${esc(b.id)}" value="${esc(b.id)}" ${sel === b.id ? 'checked' : ''} data-change="wiban"><b>${esc(b.bank)}</b><span class="mono">${esc(maskIban(b.iban))}</span><span class="muted">${esc(b.name)}</span></label>`).join('')}<label for="wi_new"><input type="radio" name="wiban" id="wi_new" value="_new" ${sel === '_new' ? 'checked' : ''} data-change="wiban"><b>Yeni IBAN</b><span class="muted">Banka hesabı ekle</span></label></div></div>
    <div class="stack" id="wNew"${sel === '_new' ? '' : ' hidden'}><div class="row2"><div class="fld"><label for="w_bank">Banka</label><select class="inp" id="w_bank">${TRBANKS.map(b => `<option${D.nb === b ? ' selected' : ''}>${esc(b)}</option>`).join('')}</select></div><div class="fld"><label for="w_name">Hesap sahibi adı soyadı</label><input class="inp" id="w_name" value="${esc(D.nn != null ? D.nn : nm)}" maxlength="80" autocomplete="name"></div></div>
      <div class="fld"><label for="w_iban">IBAN</label><input class="inp mono" id="w_iban" placeholder="TR00 0000 0000 0000 0000 0000 00" autocomplete="off" value="${esc(D.ni || '')}"></div>${IB.length < 5 ? `<label class="chk" for="w_save"><input type="checkbox" id="w_save"${D.save === false ? '' : ' checked'}> Bu IBAN'ı sonraki çekimler için kaydet</label>` : '<span class="muted fs12">En fazla 5 IBAN kaydedilebilir; bu IBAN yalnız bu talep için kullanılır.</span>'}</div>
    <div class="note note-info">IBAN ${nm ? `<b>${esc(nm)}</b> adına` : 'kendi adınıza'} kayıtlı olmalı. Başkasının hesabına gönderim yapılmaz.</div>
    <div class="wd-err" role="alert" hidden></div>
    ${nav(true, '<button type="button" class="btn btn-primary" data-act="wd-next">Devam</button>')}
  </section>
  <section class="wds" data-s="3"${st !== 3 ? ' hidden' : ''} aria-label="3. adım: kontrol ve onay">
    <div class="wd-rev" id="wdRev">${st === 3 ? wdReview(u) : ''}</div>
    <div class="note note-info">Talepler mesai saatlerinde 2–6 saat içinde IBAN'ınıza gönderilir. Talep incelenirken tutar bakiyenizden düşülmüş görünür; reddedilirse aynen geri yüklenir.</div>
    <div class="wd-err" role="alert" hidden></div>
    ${nav(true, '<button type="submit" class="btn btn-primary">Talebi onayla</button>')}
  </section></form></div>`; }
/** 3. adımın özeti: formdaki (ya da saklanan) değerlerden */
function wdReview(u) { const D = wdD(u), a = wdNum(D.amt), b = wdBreakdown(a, true);
  let bank, iban, name; if (D.sel && D.sel !== '_new') { const x = (u.ibans || []).find(i => i.id === D.sel) || {}; bank = x.bank; iban = maskIban(x.iban); name = x.name; }
  else { bank = D.nb; iban = fmtIban(D.ni); name = D.nn; }
  const row = (k, v, c) => `<div${c ? ` class="${c}"` : ''}><dt>${k}</dt><dd>${v}</dd></div>`;
  return `<dl class="wd-kv">${row('Çekilecek tutar', `<b class="mono">${TL(a)}</b>`)}${row('İşlem ücreti', `<span class="mono">${S.set.wdFee && S.set.wdFee.on ? '− ' + TL(b.fee) : 'Ücretsiz'}</span>`)}${b.stopajPct ? row(`Vergi kesintisi (%${b.stopajPct})`, `<span class="mono">− ${TL(b.stopaj)}</span>`) : ''}${row('IBAN\'ınıza gönderilecek', `<b class="mono">${TL(b.net)}</b>`, 'tot')}</dl>
  <dl class="wd-kv">${row('Banka', esc(bank || '—'))}${row('IBAN', `<span class="mono">${esc(iban || '—')}</span>`)}${row('Hesap sahibi', esc(name || '—'))}</dl>`; }
function wdSave(f) { const u = me(), D = wdD(u); const g = id => { const e = f.querySelector('#' + id); return e ? e.value : undefined; };
  D.amt = g('w_amt'); const r = f.querySelector('input[name=wiban]:checked'); D.sel = r ? r.value : '_new';
  if (g('w_bank') !== undefined) D.nb = g('w_bank'); if (g('w_name') !== undefined) D.nn = g('w_name'); if (g('w_iban') !== undefined) D.ni = g('w_iban');
  const sv = f.querySelector('#w_save'); D.save = sv ? sv.checked : false; return D; }
/** n. adımın denetimi: hata metni ya da '' (sunucu yine her şeyi denetler) */
function wdCheck(f, n) { const u = me(), D = wdSave(f);
  if (n === 1) { const a = wdNum(D.amt);
    if (!(a > 0)) return 'Çekmek istediğiniz tutarı yazın.';
    if (a < +S.set.minWithdraw) return 'En az ' + TL(S.set.minWithdraw) + ' çekebilirsiniz.';
    if (a > +u.bal) return `Çekilebilir bakiyeniz ${TL(u.bal)}. Kart, mobil ödeme ve cüzdanla yüklenen bakiye ile bonuslar çekilemez, sadece alışverişte kullanılır.`;
    if (wdBreakdown(a, true).net <= 0) return 'Tutar işlem ücreti ve kesintilerden büyük olmalı.'; }
  if (n === 2) { if (D.sel && D.sel !== '_new') return (u.ibans || []).some(b => b.id === D.sel) ? '' : 'Bir banka hesabı seçin.';
    if (!/^TR\d{24}$/.test(String(D.ni || '').replace(/\s/g, '').toUpperCase())) return 'IBAN TR ile başlamalı ve 26 karakter olmalı.';
    if (!String(D.nn || '').trim()) return 'Hesap sahibinin adını yazın.';
    if (fullName(u) && wdNorm(D.nn) !== wdNorm(fullName(u))) return `IBAN hesap sahibi üyelik bilgilerinizdeki ad soyadla (${fullName(u)}) aynı olmalı.`; }
  return ''; }
function wdErr(f, n, m) { const e = f.querySelector(`.wds[data-s="${n}"] .wd-err`); if (e) { e.textContent = m || ''; e.hidden = !m; } if (m) toast(m, true); }
function wdGo(f, n) { const u = me(), D = wdD(u); D.step = n; f.dataset.step = n;
  f.querySelectorAll('.wds').forEach(s => { s.hidden = +s.dataset.s !== n; });
  f.querySelectorAll('.wdst li').forEach(li => { const k = +li.dataset.n; li.className = k < n ? 'done' : k === n ? 'on' : ''; if (k === n) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current'); });
  if (n === 3) { const r = f.querySelector('#wdRev'); if (r) r.innerHTML = wdReview(u); }
  const top = f.getBoundingClientRect().top; if (top < 70) window.scrollBy(0, top - 80);
  const fc = f.querySelector(`.wds[data-s="${n}"] input:not([type=radio]):not([type=checkbox]):not([hidden]), .wds[data-s="${n}"] button[type=submit]`);
  if (fc && n !== 1 && fc.offsetParent) try { fc.focus({ preventScroll: true }); } catch (e) { } }
ACT['wd-next'] = (d, e) => { const f = e.target.closest('form[data-form=withdraw]'); if (!f) return; const n = +f.dataset.step || 1; const m = wdCheck(f, n); wdErr(f, n, m); if (!m) wdGo(f, Math.min(3, n + 1)); };
ACT['wd-back'] = (d, e) => { const f = e.target.closest('form[data-form=withdraw]'); if (!f) return; wdSave(f); wdGo(f, Math.max(1, (+f.dataset.step || 1) - 1)); };
ACT['wd-all'] = () => { const u = me(), i = $('#w_amt'); if (!u || !i) return; i.value = String(r2(+u.bal || 0)); if (CHG.wdcalc) CHG.wdcalc(i); };
/* Enter 1. / 2. adımda "Devam" gibi davranır; 3. adımda talebi gönderir (asıl FORM.withdraw: demo ya da canlı) */
{ const f0 = FORM.withdraw; if (f0) FORM.withdraw = function (f) { const n = +f.dataset.step || 3;
    if (f.querySelector('.wds') && n < 3) { const m = wdCheck(f, n); wdErr(f, n, m); if (!m) wdGo(f, n + 1); return; }
    const u = me(); if (u && f.querySelector('.wds')) { wdSave(f); const D = wdD(u); ui.wdD = { u: u.id, step: 1, amt: '', sel: D.sel === '_new' ? null : D.sel }; }
    return f0.apply(this, arguments); }; }

/* çekim taleplerim: durum zaman çizelgesi (Talep alındı → İnceleniyor → Gönderildi / Reddedildi) */
function wdTimeline(w) { const s = w.status, bad = s === 'reddedildi', sent = s === 'onaylandı';
  const L = [['Talep alındı', dtstr(w.t), 'done'], ['İnceleniyor', s === 'bekliyor' ? 'Ekibimiz bilgileri kontrol ediyor' : '', s === 'bekliyor' ? 'on' : 'done'],
    bad ? ['Reddedildi', (w.why || 'Tutar bakiyenize iade edildi') + (w.why ? ' · tutar bakiyenize iade edildi' : ''), 'bad'] : ['Gönderildi', sent ? (w.pt ? dtstr(w.pt) + ' · ' : '') + 'banka saatlerine göre hesabınıza geçer' : 'Onaydan sonra 2–6 saat', sent ? 'done' : '']];
  return `<ol class="wdtl">${L.map(([t, d, c]) => `<li class="${c}"><i aria-hidden="true"></i><span><b>${t}</b>${d ? `<small>${esc(d)}</small>` : ''}</span></li>`).join('')}</ol>`; }
/** L: çekim talepleri, pill(status): durum etiketi */
function wdReqs(L, pill) { const net = w => w.net != null ? w.net : w.amount;
  return `<div class="panel"><div class="panel-h"><h3>Çekim taleplerim</h3><span class="muted fs12">${L.length} talep</span></div><div class="wdreqs" id="userWdTbl">${L.map(w => `<article class="wdreq" data-wid="${esc(w.id)}"><div class="wr-h"><span><b class="mono">${TL(w.amount)}</b>${r2(net(w)) !== r2(w.amount) ? `<small class="muted">Net gönderilen <b class="mono">${TL(net(w))}</b>${[w.fee ? ' · işlem ücreti ' + TL(w.fee) : '', w.stopaj ? ' · vergi kesintisi ' + TL(w.stopaj) : ''].join('')}</small>` : ''}</span>${pill(w.status)}</div>
    <div class="wr-m muted">${esc(w.bank || '')} · <span class="mono">${esc(maskIban(w.iban))}</span></div>${wdTimeline(w)}</article>`).join('')}</div></div>`; }

/* ================= Yönetim › Para çekme › Talepler: liste → incele → adım adım ================= */
const UI9_CP = (w, k, v, l, big) => `<button type="button" class="cpy${big ? ' big' : ''}${ui.cpd && ui.cpd[w.id + ':' + k] ? ' done' : ''}" data-act="copy" data-ck="${esc(w.id)}:${k}" data-v="${esc(v)}">${l}</button>`;
const wdNet = w => w.net != null ? w.net : w.amount;
const wdPill = s => `<span class="pill p-${s === 'bekliyor' ? 'bekliyor' : s === 'onaylandı' ? 'onay' : 'iade'}">${s === 'bekliyor' ? 'Bekliyor' : s === 'onaylandı' ? 'Gönderildi' : 'Reddedildi'}</span>`;
const wdMism = (w, U) => !!(fullName(U) && wdNorm(w.name) !== wdNorm(fullName(U)));
function admWdTalepler(P_) { const F = P_.f || 'bekliyor'; const wg = w => w.status === 'bekliyor' ? 'bekliyor' : w.status === 'onaylandı' ? 'onaylandı' : 'reddedildi';
  const sel = P_.id ? S.wd.find(w => w.id === P_.id) : null; if (sel) return admWdDetail(sel, F);
  const WL = S.wd.filter(w => F === 'tumu' || wg(w) === F).sort((a, b) => F === 'bekliyor' ? a.t - b.t : b.t - a.t); const pend = S.wd.filter(w => w.status === 'bekliyor');
  const today = S.wd.filter(w => w.status === 'onaylandı' && dkey(w.pt || w.t) === dkey(now()));
  return `<div class="panel">${aSum([['Bekleyen talep', pend.length], ['Gönderilecek toplam', TL(r2(pend.reduce((s, w) => s + wdNet(w), 0))), 1], ['En eski talep', pend.length ? ageTxt(now() - Math.min(...pend.map(w => w.t))) : '—'], ['Bugün gönderilen', TL(r2(today.reduce((s, w) => s + wdNet(w), 0))) + ` (${today.length})`]])}
    <div class="afbar"><div class="afq">${ADM_ICO.q}<input class="inp mono" id="egp_q" type="search" placeholder="Belge no (YGP…), ETTN, isim veya IBAN" value="${esc(ui.egpQ || '')}" aria-label="Belge no, ETTN, isim veya IBAN ara" autocomplete="off">${ui.egpQ ? `<button type="button" class="afq-x" data-act="egp-q-clear" aria-label="Aramayı temizle">${ADM_ICO.x}</button>` : ''}</div>
      ${aChips('wdf', F, [['bekliyor', 'Bekleyen'], ['onaylandı', 'Onaylanan'], ['reddedildi', 'Reddedilen'], ['tumu', 'Tümü']].map(([k, l]) => [k, l, S.wd.filter(w => k === 'tumu' || wg(w) === k).length]))}<div class="afbar-r"><span id="egp_cnt" class="muted fs12">${WL.length} talep</span></div></div>
    <div class="note note-info wd-how">Bir talebi açmak için <b>İncele</b>'ye basın: önce bilgileri kontrol edin, sonra parayı bankadan gönderin, en son sonucu kaydedin.</div>
    <div class="tbl-w"><table class="tbl wdtbl wdlist mcards"><thead><tr><th>Tarih</th><th>Üye</th><th>Banka / hesap sahibi</th><th class="num">Gönderilecek net</th><th>Durum</th><th><span class="vh">İşlem</span></th></tr></thead><tbody>${WL.map(w => {
      const U = user(w.u) || {}; const g = w.egp || {};
      const hay = sqNorm([g.no, g.ettn, w.id, w.name, U.name, fullName(U), w.iban, w.bank, U.tc && U.tc.mask].filter(Boolean).join(' '));
      const hide = !ui.egpQ || hay.includes(sqNorm(ui.egpQ)) ? '' : 'hidden';
      return `<tr data-hay="${esc(hay)}" ${hide} data-wid="${esc(w.id)}" class="${w.status === 'bekliyor' ? 'pend' : ''}"><td><span class="nowrap">${dtstr(w.t)}</span>${w.status === 'bekliyor' ? `<div class="muted fs12">${ageTxt(now() - w.t)} önce</div>` : ''}</td><td><b>${esc(U.name || '—')}</b><div class="muted fs12">${esc(fullName(U))}</div></td>
        <td>${esc(w.bank || '—')}<div class="muted fs12">${esc(w.name || '')}${wdMism(w, U) ? ' <span class="pill p-itiraz mm">İsim uyuşmuyor</span>' : ''}</div></td><td class="num"><b>${TL(wdNet(w))}</b></td>
        <td>${wdPill(w.status)}${w.egp ? `<div class="egp-badge">${esc(w.egp.no)}</div>` : ''}</td><td class="wl-a"><button type="button" class="btn btn-sm${w.status === 'bekliyor' ? ' btn-primary' : ''}" data-act="wd-open" data-id="${esc(w.id)}">${w.status === 'bekliyor' ? 'İncele' : 'Aç'}</button></td></tr>`; }).join('')}</tbody></table>${WL.length ? '' : emptyBox(F === 'bekliyor' ? 'Bekleyen çekim talebi yok' : 'Bu filtrede talep yok', '')}<div id="egp_empty" class="empty" hidden>Aramanıza uygun e-Gider Pusulası veya çekim talebi bulunamadı.</div></div></div>`; }
function admWdDetail(w, F) { const U = user(w.u) || {}; const net = wdNet(w), mism = wdMism(w, U), desc = egpDescFor(w), ibRaw = String(w.iban || '').replace(/\s/g, '');
  const own = w.u === S.cur && !(me() || {}).admin, pend = w.status === 'bekliyor', err = ui.wdErr && ui.wdErr.id === w.id ? ui.wdErr.m : '';
  const kv = (k, v, c) => `<div${c ? ` class="${c}"` : ''}><dt>${k}</dt><dd>${v}</dd></div>`;
  const tc = tcOk(U) ? `<span class="chip ok">Kimlik doğrulandı</span>${U.tc && U.tc.mask ? ` <span class="mono muted fs12">${esc(U.tc.mask)}</span>` : ''}` : '<span class="chip warn">Kimlik doğrulanmadı</span>';
  const step = (n, t, body, c) => `<li class="wda-s${c ? ' ' + c : ''}"><h4><i>${n}</i>${t}</h4>${body}</li>`;
  const s1 = `<dl class="wd-kv wda-kv">${kv('Üye', `<b>${esc(U.name || '—')}</b>${U.tel ? ` <span class="muted fs12">${esc(U.tel)}</span>` : ''}`)}${kv('Kimlikteki ad soyad', `${esc(fullName(U) || '—')} ${tc}`)}${kv('IBAN hesap sahibi', `${esc(w.name || '—')} ${mism ? '<span class="pill p-itiraz mm">İsim uyuşmuyor</span>' : fullName(U) ? '<span class="chip ok">Ad eşleşiyor</span>' : ''}`)}${kv('Banka', esc(w.bank || '—'))}${kv('IBAN', `<span class="mono">${esc(fmtIban(w.iban))}</span>`)}${kv('Çekilen tutar', `<span class="mono">${TL(w.amount)}</span>`)}${kv('İşlem ücreti', `<span class="mono">${w.fee ? '− ' + TL(w.fee) : 'Yok'}</span>`)}${w.stopaj ? kv(`Stopaj (%${w.stopajPct || ''})`, `<span class="mono">− ${TL(w.stopaj)}</span>`) : ''}${kv('Gönderilecek net', `<b class="mono">${TL(net)}</b>`, 'tot')}</dl>
    ${mism ? '<div class="note note-bad">Hesap sahibi adı üyenin kimliğindeki adla aynı değil. Göndermeden önce üyeyle görüşün ya da talebi reddedin.</div>' : ''}${tcOk(U) ? '' : '<div class="note note-warn">Üyenin kimliği doğrulanmamış. Kimlik doğrulanmadan para göndermeyin.</div>'}`;
  const s2 = `<p class="muted wda-p">Banka uygulamanızda havale / EFT ekranını açın. Aşağıdaki bilgileri sırayla kopyalayıp yapıştırın.</p>
    <div class="wda-cp">${UI9_CP(w, 'ad', w.name, 'Alıcı adı')}${UI9_CP(w, 'iban', ibRaw, 'IBAN')}${UI9_CP(w, 'net', net.toFixed(2).replace('.', ','), 'Tutar ' + TL(net))}</div>
    <div class="wda-desc"><span class="lbl">Açıklama (mal / hizmet)</span><div class="wdesc wddesc">${esc(desc)}</div>${UI9_CP(w, 'desc', desc, 'Açıklamayı Kopyala', 1)}</div>`;
  let s3;
  if (pend && own) s3 = '<div class="note note-warn"><b>Bu talep size ait.</b> Kendi çekim talebinizi onaylayamaz ya da reddedemezsiniz; başka bir yetkili ya da yönetici sonuçlandırmalı.</div>';
  else if (pend) s3 = `<div class="wda-act"><button type="button" class="btn btn-ok" data-act="wd-ok" data-id="${esc(w.id)}">Gönderildi & Pusula Kes</button><button type="button" class="btn" data-act="egp-modal" data-id="${esc(w.id)}">Önizle / Düzenle</button><button type="button" class="btn btn-bad" data-act="wd-no" data-id="${esc(w.id)}">Reddet</button></div><p class="muted wda-p">“Gönderildi”yi yalnız para bankadan gerçekten gönderildikten sonra işaretleyin. Reddederseniz tutar üyenin bakiyesine iade edilir ve gerekçe üyeye bildirilir.</p>`;
  else if (w.status === 'onaylandı') s3 = `<div class="note note-ok"><b>Gönderildi</b>${w.pt ? ' · ' + dtstr(w.pt) : ''}.${w.egp ? ` Belge: <span class="egp-badge">${esc(w.egp.no)}</span>` : ''}</div><div class="wda-act">${w.egp ? `<button type="button" class="btn" data-act="egp-view" data-id="${esc(w.id)}">Belgeyi gör</button><button type="button" class="btn" data-act="egp-modal" data-id="${esc(w.id)}">Düzenle</button>` : !w.taxpayer ? `<button type="button" class="btn btn-primary" data-act="egp-modal" data-id="${esc(w.id)}">e-Gider Pusulası Kes</button>` : ''}</div>`;
  else s3 = `<div class="note note-bad"><b>Reddedildi.</b> ${esc(w.why || w.note || '')} Tutar üyenin bakiyesine iade edildi.</div>`;
  if (err) s3 = `<div class="note note-bad" role="alert">${esc(err)}</div>` + s3;
  return `<div class="panel wdadm" data-wid="${esc(w.id)}"><div class="wda-h"><button type="button" class="btn btn-sm" data-act="wd-close">‹ Tüm talepler</button><span class="wda-id">Talep <span class="mono">#${esc(w.id)}</span> · ${dtstr(w.t)}${pend ? ` · ${ageTxt(now() - w.t)} önce` : ''}</span>${wdPill(w.status)}</div>
    <div class="wda-sum"><div><small>Üye</small><b>${esc(U.name || '—')}</b><span class="muted">${esc(fullName(U))}</span></div><div><small>Banka</small><b>${esc(w.bank || '—')}</b><span class="mono muted">${esc(maskIban(w.iban))}</span></div><div class="acc"><small>Gönderilecek net</small><b class="mono">${TL(net)}</b></div></div>
    <ol class="wda-steps">${step(1, 'Bilgileri kontrol et', s1, mism || !tcOk(U) ? 'warn' : '')}${step(2, 'Parayı bankadan gönderin', s2)}${step(3, 'Sonucu kaydedin', s3, pend ? 'cur' : 'done')}</ol></div>`; }
ACT['wd-open'] = d => { ui.wdErr = null; admSet({ id: d.id }); window.scrollTo(0, 0); };
ACT['wd-close'] = () => { ui.wdErr = null; admSet({ id: null }); };
/* canlı: kendi talebini onaylama / reddetme (403 self_action) adımın içinde açıkça gösterilir */
if (UI9_PROD && typeof p2A === 'function') {
  p2A('wd-ok', async (d) => { ui.wdErr = null;
    try { await call('POST', 'admin/withdrawals/' + encodeURIComponent(d.id) + '/approve', {}, { quiet: true }); }
    catch (e) { closeConfirm(false); ui.wdErr = { id: d.id, m: apiErr(e) }; if (!(e && e.code === 'self_action')) toast(apiErr(e), true); render(); return; }
    if (typeof p3Drop === 'function') p3Drop(); closeConfirm(false); render(); });
}

/* ================= alt bilgi parçaları ================= */
const SOC = { facebook: ['Facebook', '<path d="M15 3h-2.5A3.5 3.5 0 0 0 9 6.5V10H7v3.5h2V21h3.5v-7.5H15l.5-3.5h-3V7a1 1 0 0 1 1-1H15z"/>'],
  instagram: ['Instagram', '<rect x="3.5" y="3.5" width="17" height="17" rx="5"/><circle cx="12" cy="12" r="3.8"/><path d="M17.2 6.8h.01"/>'],
  x: ['X', '<path d="M4.5 4h4L19.5 20h-4z"/><path d="M19 4l-6.2 7M11.2 13L5 20"/>'],
  tiktok: ['TikTok', '<path d="M14 3.5v11a3.6 3.6 0 1 1-3.6-3.6"/><path d="M14 3.5c.4 2.6 2.4 4.6 5 4.8"/>'],
  youtube: ['YouTube', '<rect x="2.8" y="5.5" width="18.4" height="13" rx="4"/><path d="M10.2 9.4v5.2l4.4-2.6z"/>'],
  discord: ['Discord', '<path d="M8.6 7.6a13 13 0 0 1 6.8 0"/><path d="M7.3 16.6a13 13 0 0 0 9.4 0"/><path d="M9 6.8L7.8 5.2C6.2 5.5 4.8 6.1 3.8 7 2.4 10 2 13.3 2.4 16.6c1.3 1 2.8 1.7 4.3 2l1-1.6"/><path d="M15 6.8l1.2-1.6c1.6.3 3 .9 4 1.8 1.4 3 1.8 6.3 1.4 9.6-1.3 1-2.8 1.7-4.3 2l-1-1.6"/><circle cx="9.2" cy="12.4" r="1.1"/><circle cx="14.8" cy="12.4" r="1.1"/>'] };
const socLinks = () => { const s = S.set.social || {}; return Object.keys(SOC).filter(k => typeof s[k] === 'string' && /^https:\/\/[^\s"'<>]+$/i.test(s[k])).map(k => [k, s[k]]); };
const socHtml = () => { const L = socLinks(); return L.length ? `<ul class="ft-soc" aria-label="Sosyal medya">${L.map(([k, u]) => `<li><a href="${esc(u)}" target="_blank" rel="noopener me" aria-label="${SOC[k][0]}" title="${SOC[k][0]}">${UI9_SV(SOC[k][1])}</a></li>`).join('')}</ul>` : ''; };
/* ödeme logoları: marka dosyası kullanılmaz; sade, tek renk yazı / şekil çizimleri */
const PAYLOGO = '<ul class="ft-pay" aria-label="Ödeme yöntemleri">'
  + '<li title="Visa"><svg viewBox="0 0 48 20" role="img" aria-label="Visa"><text x="24" y="15" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="14" font-weight="700" font-style="italic" letter-spacing=".5" fill="#1a1f71">VISA</text></svg></li>'
  + '<li title="Mastercard"><svg viewBox="0 0 48 20" role="img" aria-label="Mastercard"><circle cx="19.5" cy="10" r="7" fill="#eb001b"/><circle cx="28.5" cy="10" r="7" fill="#f79e1b" fill-opacity=".9"/></svg></li>'
  + '<li title="Troy"><svg viewBox="0 0 48 20" role="img" aria-label="Troy"><text x="24" y="14.5" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="13.5" font-weight="700" fill="#14303f">troy</text></svg></li>'
  + '<li title="PayTR"><svg viewBox="0 0 48 20" role="img" aria-label="PayTR"><text x="24" y="14.5" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="12" font-weight="800" fill="#16325c">PayTR</text></svg></li></ul>';
/** şirket künyesi: yalnız dolu alanlar (şirket kurulana kadar boş → hiç görünmez) */
function ftCompany() { const c = S.set.company || {}; const v = k => typeof c[k] === 'string' && c[k].trim() ? esc(c[k].trim()) : '';
  const L = [v('unvan') && `<b>${v('unvan')}</b>`, v('adres'), (v('vd') || v('vkn')) && [v('vd') && 'Vergi dairesi: ' + v('vd'), v('vkn') && 'VKN: <span class="mono">' + v('vkn') + '</span>'].filter(Boolean).join(' · '),
    v('mersis') && 'MERSİS: <span class="mono">' + v('mersis') + '</span>', v('tel') && 'Tel: ' + v('tel'), v('email') && 'E-posta: ' + v('email'), v('kep') && 'KEP: ' + v('kep')].filter(Boolean);
  return L.length ? `<address class="ft-co">${L.map(x => `<span>${x}</span>`).join('')}</address>` : ''; }

/* ================= yönetim: sosyal medya hesapları (Site ayarları › Genel) ================= */
function socForm() { const s = S.set.social || {};
  return `<form class="panel" data-form="social"><div class="panel-h"><h3>Sosyal medya hesapları</h3><span class="muted fs12">Sitenin alt kısmında simge olarak görünür; boş bırakılan gizlenir</span></div><div class="panel-b"><div class="socgrid">${Object.entries(SOC).map(([k, [l]]) => `<div class="fld"><label for="so_${k}">${l}</label><input class="inp mono" id="so_${k}" type="url" inputmode="url" maxlength="200" value="${esc(s[k] || '')}" placeholder="https://${k === 'x' ? 'x.com' : k === 'discord' ? 'discord.gg' : k + '.com'}/…"></div>`).join('')}</div></div>${aSave('Hesapları kaydet')}</form>`; }
FORM.social = (f) => { const body = {}; Object.keys(SOC).forEach(k => { const e = $('#so_' + k); if (e) body[k] = e.value.trim(); });
  if (!UI9_PROD) { const bad = Object.entries(body).find(([, v]) => v && !/^https:\/\/[^\s"'<>]+$/i.test(v)); if (bad) return toast(SOC[bad[0]][0] + ' adresi https:// ile başlamalı.', true);
    S.set.social = Object.fromEntries(Object.entries(body).filter(([, v]) => v)); save(); toast('Sosyal medya hesapları kaydedildi.'); return render(); }
  return apiBusy(f, (async () => { try { const j = await call('PUT', 'admin/settings/social', body, { key: formKey(f) }); delete f.dataset.ikey;
      if (j.patch && j.patch.set && j.patch.set.social) S.set.social = Array.isArray(j.patch.set.social) ? {} : j.patch.set.social; needDrop('adm:site'); render(); }
    catch (e) { delete f.dataset.ikey; } })()); };

ACT['home-vit-all'] = () => { ui.homeVitAll = true; render(); };
