/* ================== 0.9.1 reklam paketleri (demo ve prod ortak) ==================
   Site Giriş Reklamı (960 × 930, tam ekran açılış), Pop-up Reklam (650 × 450), Site Sol/Sağ (230 × 950, yalnız ≥ 1700 px).
   Dönüşüm: aynı alanda yayında en fazla N reklam (paket "cap"); sayfa her yenilendiğinde (sol/sağda her sayfa geçişinde de) sıradaki
   reklam gösterilir — ziyaretçi başına sayaç localStorage'da (yoksa rastgele). Gösterimler adImp ile sayılır (prod: ads/events).
   Giriş reklamı: oturumda bir kez ya da yönetimin girdiği saatte bir; yöneticiye/çalışana, arama motoru botlarına, bakımda ve
   widget sayfalarında gösterilmez; kapat düğmesi her ekranda görünür, görsel oranı korunarak küçülür (asla esnemez).
   "Sitede Göster": yerinde canlı önizleme (tam ölçü yer tutucu). Yönetim › Reklam › Paket fiyatları: packsAdminHtml / packsRead. */
const AD_BOT = /bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|lighthouse|prerender|yandex|baidu/i;
/** yayındaki reklamlar sabit sırada (başlangıç, kimlik) — dönüşüm sırası her ziyaretçide aynı */
const adLiveSorted = t => liveAds(t).slice().sort((a, b) => (a.start || 0) - (b.start || 0) || String(a.id).localeCompare(String(b.id), 'en', { numeric: true }));
/** sıradaki reklamın sırası: ziyaretçi sayacı her çağrıda bir ilerler (localStorage yoksa rastgele) */
function adRotNext(t, n) { if (n <= 1) return 0; try { const k = 'yp_rot_' + t, i = parseInt(localStorage.getItem(k), 10) || 0; localStorage.setItem(k, String((i + 1) % 1e6)); return i % n; } catch (e) { return Math.floor(Math.random() * n); } }
/** sıklık sınırı: freqH > 0 ise son gösterimden bu yana o kadar saat geçmiş olmalı; 0 ise tarayıcı oturumunda bir kez */
function adFreqOk(t) { const h = +((S.packs[t] || {}).freqH) || 0;
  try { if (!h) return sessionStorage.getItem('yp_adf_' + t) !== '1'; return now() - (+localStorage.getItem('yp_adf_' + t) || 0) >= h * 3600000; } catch (e) { return true; } }
function adFreqMark(t) { try { sessionStorage.setItem('yp_adf_' + t, '1'); localStorage.setItem('yp_adf_' + t, String(now())); } catch (e) { } }
const adHref = (a, s) => a && a.link ? safeUrl(a.link) : (s && s.id ? '#server-' + s.id : '#home');
const adTgt = a => a && a.link ? ' target="_blank" rel="noopener sponsored"' : '';
const adSrvOf = a => srv(a.server) || { name: a.title || 'Reklam', c: ['#333', '#777'], id: '', lv: '', type: '' };
/** tam ölçü yer tutucu (önizleme): "960 × 930 px · Reklam görseliniz" */
const adPh = t => { const z = AD_SIZE[t] || { w: 0, h: 0 }; return `<div class="adph"><b>${z.w} × ${z.h} px</b><span>Reklam görseliniz burada görünür</span></div>`; };

/* ---------- Site Sol/Sağ: iki yanda dönüşümlü kule reklam ---------- */
function sideHtml(a) { if (!a) return ''; if (a.prev) return `<div class="sidead-in sa-img sa-prev">${adPh('yan')}<span class="sponsor">Önizleme</span><button type="button" class="sa-x" data-act="side-prev-x" aria-label="Önizlemeyi kapat">×</button></div>`;
  const s = adSrvOf(a); adImp(a); const img = a.media && a.media.length;
  return img ? `<a href="${esc(adHref(a, s))}"${adTgt(a)} data-adc="${esc(a.id)}" class="sidead-in sa-img" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}" aria-label="Reklam: ${esc(a.title || s.name)}">${adMedia(a)}<span class="sponsor">Reklam</span></a>`
    : `<a href="${esc(adHref(a, s))}"${adTgt(a)} data-adc="${esc(a.id)}" class="sidead-in" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}"><span class="sponsor">Reklam</span>${logo(s, 46)}<b>${esc(a.title || s.name)}</b><p>${esc(a.text || '')}</p><span class="sa-cta">İncele →</span></a>`; }
function renderSide(r) { let EL = $('#sideL'), ER = $('#sideR'); if (!EL) { document.body.insertAdjacentHTML('beforeend', '<aside id="sideL" class="sidead l" aria-label="Reklam"></aside><aside id="sideR" class="sidead r" aria-label="Reklam"></aside>'); EL = $('#sideL'); ER = $('#sideR'); }
  if (window.YANGPAZAR_API || (r || '').startsWith('widget-') || (maintOn() && !isPanel()) || !S.packs.yan) { EL.innerHTML = ER.innerHTML = ''; return; }
  if (ui.sidePrev) { EL.innerHTML = ER.innerHTML = sideHtml({ prev: 1 }); return; }
  const P = S.packs.yan, L = adLiveSorted('yan'), n = L.length;
  if (!n) { if (P.on === false) { EL.innerHTML = ER.innerHTML = ''; return; } const z = AD_SIZE.yan, pr = adPriceOf('yan');
    const e = `<a href="#reklam-ver" class="sidead-in sa-empty" data-act="ad-pick" data-type="yan"><span class="sponsor">${z.w} × ${z.h}</span><b>Reklam alanı</b><small>Sol / Sağ · dönüşümlü</small><span class="sa-p">${pr > 0 ? `${adDaysOf('yan')} gün<br><b>${TL(pr)}</b>` : 'Fiyat için<br><b>Reklam Ver</b>'}</span><span class="btn btn-sm btn-primary">Reklam Ver</span></a>`; EL.innerHTML = e; ER.innerHTML = e; return; }
  // her sayfa açılışında ve sayfa geçişinde sıradaki reklam; aynı sayfada yeniden çizimde değişmez
  if (ui.sideR !== r || ui.sideI == null) { ui.sideR = r; ui.sideI = adRotNext('yan', n); }
  const i = ui.sideI % n; EL.innerHTML = sideHtml(L[i]); ER.innerHTML = sideHtml(L[n > 1 ? (i + 1) % n : i]); hydrateMedia(); }

/* ---------- Pop-up Reklam (650 × 450) ---------- */
function popHtml(a, force) { const s = adSrvOf(a), img = a.prev || (a.media && a.media.length);
  if (img) return `<div class="pop pimg" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}" role="dialog" aria-label="Reklam">${a.prev ? adPh('popup') : `<a class="pimg-a" href="${esc(adHref(a, s))}"${adTgt(a)} data-adc="${force ? '' : esc(a.id)}"${a.link ? '' : ' data-act="close"'}>${adMedia(a)}</a>`}<span class="sponsor">${a.prev ? 'Önizleme' : 'Sponsorlu'}</span><button type="button" class="pop-x" data-act="pop-x" id="popX"${a.prev ? '' : ' disabled'} aria-label="Kapat">${a.prev ? '×' : '3 sn'}</button></div>`;
  return `<div class="pop" data-adc="${force ? '' : esc(a.id)}" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}" role="dialog" aria-label="Reklam"><span class="sponsor">Sponsorlu</span><button type="button" class="pop-x" data-act="pop-x" id="popX" disabled aria-label="Kapat">3 sn</button>
    <div class="pop-in">${logo(s, 96)}<div class="chips" style="justify-content:center"><span class="chip" style="background:rgba(0,0,0,.28);color:#fff">${esc(s.lv || '')}</span><span class="chip" style="background:rgba(0,0,0,.28);color:#fff">${esc(s.type || '')}</span></div><h2>${esc(s.name)}</h2><p><b>${esc(a.title)}</b><br>${esc(a.text)}</p>
    <div class="hstack" style="justify-content:center;margin-top:6px"><a class="btn btn-primary" href="${esc(adHref(a, s))}"${adTgt(a)} data-act="close">Hemen İncele</a><a class="btn" style="background:rgba(0,0,0,.3);color:#fff;border-color:rgba(255,255,255,.5)" href="${esc(safeUrl(s.url || '#'))}" target="_blank" rel="noopener">Web sitesi ↗</a></div></div></div>`; }
function showPopup(force) {
  const ads = adLiveSorted('popup'); if (!ads.length) { if (force) toast('Yayında popup reklam yok.', true); return; }
  if (!force && $('#ygiris')) { ui.popAfter = 1; return; } // giriş reklamı açıkken sıraya alınır, kapanınca gösterilir
  if (!force && +((S.packs.popup || {}).freqH) > 0 && !adFreqOk('popup')) return;
  const a = ads[adRotNext('popup', ads.length)]; if (!force) { adImp(a); adFreqMark('popup'); save(); }
  modal(popHtml(a, force), true); let n = 3;
  if (popTimer) clearInterval(popTimer);
  popTimer = setInterval(() => { n--; const x = $('#popX'); if (!x) { clearInterval(popTimer); popTimer = null; return; }
    if (n <= 0) { x.disabled = false; x.textContent = '×'; const mb = $('.mb'); if (mb) mb.dataset.lock = '0'; clearInterval(popTimer); popTimer = null; x.focus(); }
    else x.textContent = n + ' sn'; }, 1000); }

/* ---------- Site Giriş Reklamı (960 × 930, tam ekran) ---------- */
function girisShow(a) { girisClose(true); const s = adSrvOf(a), img = a.prev || (a.media && a.media.length);
  const inner = a.prev ? adPh('giris') : img ? adMedia(a) : `<div class="ygr-fb">${logo(s, 110)}<h2>${esc(a.title || s.name)}</h2>${a.text ? `<p>${esc(a.text)}</p>` : ''}<span class="btn btn-primary">Hemen İncele</span></div>`;
  document.body.insertAdjacentHTML('beforeend', `<div id="ygiris" class="ygr${a.prev ? ' prev' : ''}" role="dialog" aria-modal="true" aria-label="${a.prev ? 'Site giriş reklamı önizlemesi' : 'Site giriş reklamı'}">
    <div class="ygr-box${img ? ' img' : ''}" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}">${a.prev ? inner : `<a class="ygr-a" href="${esc(adHref(a, s))}"${adTgt(a)} data-adc="${esc(a.id)}"${a.link ? '' : ' data-act="ygr-x"'}>${inner}</a>`}<span class="sponsor">${a.prev ? 'Önizleme · Site Giriş Reklamı' : 'Reklam'}</span></div>
    <button type="button" class="ygr-x" data-act="ygr-x" aria-label="Reklamı kapat">Kapat <span aria-hidden="true">✕</span></button></div>`);
  document.body.classList.add('ygr-on'); hydrateMedia(); const x = $('.ygr-x'); if (x) try { x.focus({ preventScroll: true }); } catch (e) { } }
function girisClose(quiet) { const g = $('#ygiris'); if (!g) return; g.remove(); document.body.classList.remove('ygr-on'); if (!quiet && ui.popAfter) { ui.popAfter = 0; setTimeout(() => { if (!$('.mb')) showPopup(); }, 300); } }
function girisMaybe(r) { if (ui.girisDone) return; if (typeof API !== 'undefined' && API.booting) return; ui.girisDone = true;
  if (window.YANGPAZAR_API || (r || '').startsWith('widget-') || maintOn() || isPanel() || AD_BOT.test(navigator.userAgent || '') || ui.noGiris) return;
  const L = adLiveSorted('giris'); if (!L.length || !adFreqOk('giris')) return;
  const a = L[adRotNext('giris', L.length)]; adFreqMark('giris');
  setTimeout(() => { if ($('#ygiris')) return; adImp(a); save(); girisShow(a); }, 500); }
document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('#ygiris')) girisClose(); });
document.addEventListener('click', e => { const g = e.target && e.target.closest && e.target.closest('#ygiris'); if (g && !e.target.closest('.ygr-box') && !e.target.closest('.ygr-x')) girisClose(); });
{ const f = renderSide; renderSide = function (r) { f.apply(this, arguments); try { girisMaybe(r); } catch (e) { } }; }

/* ---------- "Sitede Göster" önizleme ve "Paketi Seç" ---------- */
function adShow(t) { if (t === 'giris') return girisShow({ prev: 1 });
  if (t === 'popup') { modal(popHtml({ prev: 1, server: '', title: '' }, true)); return; }
  if (t === 'yan') { const z = AD_SIZE.yan;
    if (window.innerWidth >= 1700) { ui.sidePrev = true; renderSide(route()); toast('Sol ve sağ sütunda önizleme gösteriliyor (230 × 950 px). Kapatmak için ✕.'); return; }
    modal(`<div class="md adprv" role="dialog" aria-label="Site Sol/Sağ önizleme"><div class="md-h"><h3>Site Sol/Sağ · önizleme</h3><button class="md-x" data-act="close" aria-label="Kapat">×</button></div><div class="md-b stack">
      <div class="adprv-m" aria-hidden="true"><i class="sd l"><span>${z.w} × ${z.h}</span></i><i class="pg"><i class="hd"></i><i class="ct"></i><i class="ct"></i><i class="ct s"></i></i><i class="sd r"><span>${z.w} × ${z.h}</span></i></div>
      <p class="muted" style="margin:0;font-size:13px">Reklamınız geniş ekranlarda (1700 px ve üstü) sayfanın solunda ve sağında, içeriğin dışında sabit durur; sayfa kaydırılsa da görünür kalır. Telefonda ve tablette gösterilmez. Ekranın yüksekliği yetmezse oranı korunarak küçülür.</p></div></div>`); return; } }
Object.assign(ACT, {
  'ad-show': (d) => adShow(d.type),
  'ad-pick': (d, e) => { if (e && e.preventDefault) e.preventDefault(); ui.adType = d.type; ui.adStart = null; ui.adMediaBad = '';
    const go_ = () => { const f = $('#adForm'); if (f) try { f.scrollIntoView({ block: 'start', behavior: 'smooth' }); } catch (x) { f.scrollIntoView(); } };
    if (route() !== 'reklam-ver') { go('reklam-ver'); setTimeout(go_, 350); } else { render(); setTimeout(go_, 30); } },
  'ygr-x': () => girisClose(),
  'side-prev-x': () => { ui.sidePrev = false; renderSide(route()); }
});
/* görsel seçilince oran denetimi: paketin ölçüsüyle aynı oranda değilse açık uyarı ve gönderim engeli */
{ const f0 = CHG.admediaprev; CHG.admediaprev = (el) => { if (f0) f0(el); ui.adMediaBad = ''; const t = ui.adType, z = AD_SIZE[t], box = $('#adMediaChk'); if (!z || !box) return; box.innerHTML = '';
  [...(el.files || [])].filter(f => /^image\//.test(f.type)).forEach(f => { const url = URL.createObjectURL(f), im = new Image();
    im.onload = () => { const w = im.naturalWidth, h = im.naturalHeight, ok = Math.abs(w / h - z.w / z.h) / (z.w / z.h) <= 0.02; URL.revokeObjectURL(url);
      const msg = ok ? `${esc(f.name)}: ${w} × ${h} px — ölçü uygun.` : `${esc(f.name)}: ${w} × ${h} px. Bu alan için ${z.w} × ${z.h} px (ya da aynı oranda, ör. ${z.w * 2} × ${z.h * 2}) olmalı; görsel esnetilmez.`;
      if (!ok && adFix(t)) ui.adMediaBad = `Görsel ölçüsü uygun değil: ${w} × ${h} px. ${S.packs[t].name} için ${z.w} × ${z.h} px (ya da aynı oranda) bir görsel seçin.`;
      box.insertAdjacentHTML('beforeend', `<div class="note ${ok ? 'note-ok' : adFix(t) ? 'note-bad' : 'note-warn'}">${msg}</div>`); };
    im.src = url; }); }; }

/* ---------- Yönetim › Reklam › Paketler ---------- */
function packsAdminHtml() { const E = Object.entries(S.packs), FIX = E.filter(([k, p]) => p.fix), OTH = E.filter(([k, p]) => !p.fix);
  const sz = k => AD_SIZE[k] ? `Görsel ${AD_SIZE[k].w} × ${AD_SIZE[k].h} px (${AD_SIZE[k].r})` : k === 'premium' ? 'Görsel yok' : 'Yalnız metin';
  const onB = (k, p) => `<label class="chk" for="pk_${k}_on"><input type="checkbox" id="pk_${k}_on" ${p.on !== false ? 'checked' : ''}> Satışta</label>`;
  return `<form class="panel pkadm" data-form="packs"><div class="panel-h"><h3>Reklam paketleri</h3><span class="muted" style="font-size:12px">Fiyatları siz belirlersiniz · fiyatı 0 olan paket satılmaz</span></div><div class="panel-b stack">
    ${FIX.map(([k, p]) => `<div class="pkrow fix"><div class="pkn"><b>${esc(p.name)}</b><small class="muted adsz-n">${sz(k)} · dönüşümlü</small>${onB(k, p)}</div>
      <div class="fld"><label for="pk_${k}_price">Fiyat (TL)</label><input class="inp mono" type="number" id="pk_${k}_price" value="${+p.price || 0}" min="0" step="0.01" inputmode="decimal"></div>
      <div class="fld"><label for="pk_${k}_days">Süre (gün)</label><input class="inp mono" type="number" id="pk_${k}_days" value="${+p.days || 7}" min="1" max="90" step="1"></div>
      <div class="fld"><label for="pk_${k}_cap">En fazla reklam (dönüşümlü)</label><input class="inp mono" type="number" id="pk_${k}_cap" value="${p.cap || 5}" min="1" max="50" step="1"></div>
      ${k === 'yan' ? '<div class="fld"><span class="lbl">Gösterim</span><span class="muted" style="font-size:12.5px">Her sayfada, 1700 px ve üstü ekranlarda</span></div>' : `<div class="fld"><label for="pk_${k}_freq">Aynı kişiye en sık (saat)</label><input class="inp mono" type="number" id="pk_${k}_freq" value="${+p.freqH || 0}" min="0" max="720" step="1"><span class="muted" style="font-size:11.5px">0 = tarayıcı oturumunda bir kez</span></div>`}</div>`).join('')}
    ${OTH.length ? `<div class="eyebrow" style="margin-top:6px">Diğer reklam alanları · 1 gün / 7 gün / 30 gün</div>${OTH.map(([k, p]) => `<div class="pkrow"><div class="pkn"><b>${esc(p.name)}</b><small class="muted adsz-n">${sz(k)}</small>${onB(k, p)}</div><div class="fld"><label for="pk_${k}_cap">Aynı anda en fazla</label><input class="inp mono" type="number" id="pk_${k}_cap" value="${p.cap || 1}" min="1" max="50"></div>${(p.p || [0, 0, 0]).map((v, i) => `<div class="fld"><label for="pk_${k}_${i}">${[1, 7, 30][i]} gün</label><input class="inp mono" type="number" id="pk_${k}_${i}" value="${v}" min="0" step="0.01"></div>`).join('')}</div>`).join('')}` : ''}
    <div class="note note-info" style="font-size:12.5px">Dönüşümlü paketlerde sayfa her yenilendiğinde sıradaki reklam gösterilir; "en fazla reklam" kadar reklamveren aynı alanı paylaşır, hepsi doluysa paket "Dolu" görünür ve ilk boş tarih yazar. Satıştan kaldırdığınız alan Reklam Ver sayfasında görünmez; yayındaki reklamlar süresi bitene kadar gösterilmeye devam eder.</div></div>
    <div class="panel-f"><button class="btn btn-primary btn-sm">Paketleri kaydet</button></div></form>`; }
function packsRead() { const num = id => { const el = $('#' + id); return el ? +String(el.value).replace(',', '.') : NaN; }; const out = {};
  for (const [k, p] of Object.entries(S.packs)) { const x = { on: !!($('#pk_' + k + '_on') || {}).checked }, cap = num('pk_' + k + '_cap');
    if (!(cap >= 1 && cap <= 50 && cap === Math.floor(cap))) return { err: `${p.name}: en fazla reklam sayısı 1 ile 50 arasında olmalı.` }; x.cap = cap;
    if (p.fix) { const pr = num('pk_' + k + '_price'), dy = num('pk_' + k + '_days'), fq = $('#pk_' + k + '_freq') ? num('pk_' + k + '_freq') : 0;
      if (!(pr >= 0)) return { err: `${p.name}: fiyatı kontrol edin (0 ya da daha büyük).` };
      if (!(dy >= 1 && dy <= 90 && dy === Math.floor(dy))) return { err: `${p.name}: süre 1 ile 90 gün arasında olmalı.` };
      if (!(fq >= 0 && fq <= 720 && fq === Math.floor(fq))) return { err: `${p.name}: gösterim sıklığı 0 ile 720 saat arasında olmalı.` };
      Object.assign(x, { price: Math.round(pr * 100) / 100, days: dy, freqH: fq }); }
    else { const pp = [0, 1, 2].map(i => num('pk_' + k + '_' + i)); if (pp.some(v => !(v >= 0))) return { err: `${p.name}: fiyatları kontrol edin.` }; x.p = pp; }
    out[k] = x; }
  return { packs: out }; }
