/* ================== Yang Borsası 0.9: yönetim (demo ve prod ortak ekranlar) ==================
   Operatör ekranı adım adım (tek uzun sayfa değil):  1 Siparişi seç → 2 Bilgiler → 3 Teslim edildi
     1: teslim bekleyen / eşleşme bekleyen alımlar kısa kartlar halinde; "Kârsız / eşleşemeyen alım" uyarısı üstte.
     2: alıcının karakter adı ve teslim bilgileri, eşleşen satıcı(lar) ve oyun hesabı bilgileri, adet, fiyat, kâr.
     3: her parça için "Teslim edildi" (satıcıya kendi fiyatı × adet geçer, alıcıya bildirim) ya da "Teslim alınamadı" (emir kapanır,
        kalan yeniden eşleşir). Hepsi teslim edilince sipariş tamamlanır.
   Fiyat ve ayarlar: kur girilmez; makas, asgari kâr, referans emir sayısı, bölme hakkı, teslimat yeri, serverlar (aç/kapat, birim) ve
   server başına canlı R / AL / SAT tavanı / açık emir / uyarılar. Demo işleyicileri burada; prod (98p4-actions.js) API ile değiştirir. */
const xoNeed = o => Math.max(0, o.qty - exMatched(o));
const xoUnd = o => exOpenSt(o.status) && exUndelivered(o) > 0;
const xoWaiting = o => exOpenSt(o.status) && xoNeed(o) > 0;
const XO_WK = { stok: ['Satıcı yok', 'warn'], kar: ['Kârsız', 'bad'], bolme: ['Bölme sınırı', 'warn'], sira: ['Sırada', ''] };
const xoPct = v => String(Math.round((+v || 0) * 100) / 100).replace('.', ',');
/** eşleşemeyen alımın nedeni (prod: sunucu o.wait gönderir; demo: tarayıcıdaki kitap) */
function exWaitReason(o) { if (o.wait) return o.wait; const x = S.exchange.find(e => e.id === o.ex), c = exModel(), mx = exMaxSellK(exK(o.price), c.mp) / 100;
  const B = x ? exBook(x).filter(of => of.u !== o.u) : [];
  if (!B.length) return { k: 'stok', x: 'Satışta emir yok; yeni satış emri gelince otomatik eşleşir.', max: mx };
  if (exK(B[0].price) > exK(mx)) return { k: 'kar', x: `Kârsız: en ucuz satış emri ${TL(B[0].price)}, bu alım için en fazla ${TL(mx)} olmalı (alıcı ${TL(o.price)} ödedi, asgari kâr %${xoPct(c.mp / 100)}).`, max: mx };
  if (exParts(o) >= c.ms) return { k: 'bolme', x: `Bölme sınırı doldu (${exParts(o)} emir); kalanı tek seferde karşılayan bir emir bekleniyor.`, max: mx };
  return { k: 'sira', x: 'Sırada; bir sonraki eşleşme turunda karşılanacak.', max: mx }; }
const xoStepOf = o => (ui.exStep && ui.exStep.id === (o && o.id)) ? ui.exStep.s : 2;
function xoStepper(cur, o) { const L = [['1', 'Siparişi seç'], ['2', 'Bilgiler'], ['3', 'Teslim edildi']];
  return `<ol class="xo-steps" aria-label="Teslimat adımları">${L.map(([n, l], i) => { const k = i + 1, st = k < cur ? 'done' : k === cur ? 'cur' : '';
    const act = k < cur ? (k === 1 ? ' data-act="ex-open" data-id=""' : ` data-act="ex-step" data-s="2" data-id="${esc(o ? o.id : '')}"`) : '';
    return `<li class="${st}"${k === cur ? ' aria-current="step"' : ''}>${act ? `<button type="button"${act}>` : '<span>'}<i>${n}</i>${l}${act ? '</button>' : '</span>'}</li>`; }).join('')}</ol>`; }
/** Operatör ekranı (Yönetim › Borsa › Siparişler) */
function exOpView(P) { const o = P && P.id ? S.exOrders.find(z => z.id === P.id) : null;
  if (!o) return xoStep1(P || {});
  const s = xoStepOf(o); return s === 3 && exOpenSt(o.status) ? xoStep3(o) : xoStep2(o); }
function xoCard(o) { const s = srv(o.server) || { name: '?', c: ['#333', '#666'] }, x = S.exchange.find(e => e.id === o.ex) || { unit: '' }, U = user(o.u) || {}; const [sl, sc] = exStateOf(o);
  const nu = (o.fills || []).filter(f => (f.paidQty || 0) < f.qty).length, w = xoWaiting(o) ? exWaitReason(o) : null, wk = w ? XO_WK[w.k] || ['Bekliyor', ''] : null;
  return `<button type="button" class="xo-card${w && w.k === 'kar' ? ' bad' : ''}" data-act="ex-open" data-id="${esc(o.id)}">
    <span class="xo-c1">${logo(s, 26)}<b class="mono">#${esc(o.id)}</b><span class="xo-sv">${esc(s.name)}</span><span class="muted xo-age">${ago(o.t)}</span></span>
    <span class="xo-c2"><b>${esc(U.name || '')}</b><span class="muted">${esc(fullName(U))}${o.f && o.f.b1 && o.f.b1 !== '••••••' ? ' · karakter ' + esc(o.f.b1) : ''}</span></span>
    <span class="xo-c3"><span>${NUM(o.qty)} ${esc(x.unit || 'adet')} × <span class="mono">${TL(o.price)}</span></span><b class="mono">${TL(o.total)}</b></span>
    <span class="xo-c4"><span class="pill ${sc}">${sl}</span>${nu ? `<span class="chip ok">${nu} parça teslim bekliyor</span>` : ''}${wk ? `<span class="chip ${wk[1]}">${wk[0]}</span>` : ''}</span>
    ${w && w.k === 'kar' ? `<span class="xo-why">${esc(w.x)}</span>` : ''}<span class="xo-go" aria-hidden="true">Seç ›</span></button>`; }
function xoStep1(P) { const F = P.f && ['teslim', 'bekleyen', 'tamam', 'iptal', 'hepsi'].includes(P.f) ? P.f : 'teslim', q = sqNorm(P.q || '');
  const base = S.exOrders.filter(o => !q || sqNorm(o.id).includes(q) || [user(o.u) || {}].some(U => sqNorm(U.name).includes(q) || sqNorm(fullName(U)).includes(q) || sqNorm(U.tel).includes(q)));
  const inF = (o, f) => f === 'hepsi' || (f === 'teslim' ? xoUnd(o) : f === 'bekleyen' ? xoWaiting(o) : o.status === f);
  const L = base.filter(o => inF(o, F)).sort((a, b) => exOpenSt(a.status) ? a.t - b.t : b.t - a.t);
  const W = S.exOrders.filter(xoWaiting), kar = W.filter(o => exWaitReason(o).k === 'kar');
  const warn = W.length ? `<div class="note ${kar.length ? 'note-bad' : 'note-warn'} xo-warn" role="status"><b>⚠ Kârsız / eşleşemeyen alım: ${W.length}</b><span>${kar.length ? `${kar.length} alım asgari kâr şartı yüzünden eşleşmiyor (satış emirleri pahalı). ` : ''}Bu alımlar bekler; uygun satış emri gelince otomatik eşleşir. Gerekirse “Eşleşmeyi yeniden dene” ya da kalanı iptal edip iade edin.</span>${F !== 'bekleyen' ? '<button type="button" class="btn btn-sm" data-act="xo-f" data-f="bekleyen">Göster</button>' : ''}</div>` : '';
  const chips = aChips('xo-f', F, [['teslim', 'Teslim bekleyen', base.filter(o => inF(o, 'teslim')).length], ['bekleyen', 'Eşleşme bekleyen', base.filter(o => inF(o, 'bekleyen')).length], ['tamam', 'Tamamlanan', base.filter(o => o.status === 'tamam').length], ['iptal', 'İptal', base.filter(o => o.status === 'iptal').length], ['hepsi', 'Tümü', base.length]]);
  return `${xoStepper(1)}${warn}<div class="panel xo-list"><div class="panel-h"><h3>${F === 'teslim' ? 'Teslim edilecek alımlar' : F === 'bekleyen' ? 'Eşleşme bekleyen alımlar' : 'Alım siparişleri'}</h3><span class="muted" style="font-size:12px">Eşleşme otomatik; siparişi seçin, bilgiler görünür</span></div>
    ${aFilter({ q: P.q || '', ph: 'B-no, alıcı adı veya telefon', chips })}
    <div class="xo-cards">${L.length ? L.slice(0, 200).map(xoCard).join('') : emptyBox(F === 'teslim' ? 'Teslim bekleyen alım yok' : 'Bu filtrede sipariş yok', F === 'teslim' ? 'Yeni alım eşleştiğinde burada görünür.' : '')}</div></div>
    <details class="panel xo-power"><summary class="panel-h"><h3>Borsayı aç / kapat</h3><span class="muted" style="font-size:12px">${S.set.exOn ? 'Açık' : 'Kapalı'}</span></summary>${exSwitch()}</details>`; }
function xoBuyer(o) { const U = user(o.u) || {}, x = S.exchange.find(e => e.id === o.ex) || { unit: '' };
  const bf = (S.exFieldsBuy || []).map(f => `<div class="xo-kv"><span>${esc(f.label)}</span><b class="mono">${esc((o.f || {})[f.id] || '—')}</b></div>`).join('');
  return `<section class="xo-box"><div class="eyebrow">Alıcı</div><div class="xo-who"><b>${esc(U.name || '')}</b><span>${esc(fullName(U))}${U.tel ? ' · <span class="mono">' + esc(U.tel) + '</span>' : ''}</span></div>
    <div class="xo-kvs">${bf}<div class="xo-kv"><span>Teslim yeri / kanal</span><b>${esc(o.place || S.set.exPlace || '')}</b></div><div class="xo-kv"><span>Sipariş</span><b class="mono">${NUM(o.qty)} ${esc(x.unit || 'adet')} × ${TL(o.price)}</b></div><div class="xo-kv"><span>Alıcının ödediği</span><b class="mono">${TL(o.total)}</b></div></div>
    ${exOpenSt(o.status) && o.called ? (o.ready > o.called ? `<span class="chip ok">Alıcı hazır · ${ago(o.ready)}</span>` : `<span class="chip warn">Çağrıldı · ${ago(o.called)}</span>`) : ''}</section>`; }
function xoPart(o, f, i, mode) { const SU = user(f.u) || {}, of = S.exOffers.find(z => z.id === f.of) || { f: {} }, paid = (f.paidQty || 0) >= f.qty, rest = f.qty - (f.paidQty || 0), pid = f.fid || f.of;
  const acc = (S.exFields || []).map(fd => { const v = (of.f || {})[fd.id]; const hide = fd.secret && !ui.reveal; return `<div class="xo-kv"><span>${esc(fd.label)}</span><b class="mono">${v ? (hide ? '••••••' : esc(v)) : '—'}</b></div>`; }).join('');
  const sell = f.sell || o.price, prof = r2(f.qty * (sell - f.price));
  return `<article class="xo-part${paid ? ' done' : ''}" data-p="${esc(pid)}"><div class="xo-ph"><b>Parça ${i + 1}</b><span class="mono muted">emir #${esc(f.of)}</span><span class="pill ${paid ? 'p-tamam' : 'p-odendi'}">${paid ? 'Teslim edildi' : 'Teslim bekliyor'}</span></div>
    <div class="xo-who"><b>${esc(SU.name || '')}</b><span>${esc(fullName(SU))}${SU.tel ? ' · <span class="mono">' + esc(SU.tel) + '</span>' : ''}</span></div>
    <div class="xo-kvs"><div class="xo-kv"><span>Adet</span><b class="mono">${NUM(f.qty)}</b></div><div class="xo-kv"><span>Satıcı fiyatı</span><b class="mono">${TL(f.price)}</b></div><div class="xo-kv"><span>Satıcıya geçecek</span><b class="mono">${TL(r2(f.qty * f.price))}</b></div><div class="xo-kv"><span>Kâr</span><b class="mono pos">${TL(prof)}</b></div></div>
    ${mode === 2 && !paid ? `<div class="xo-acc"><div class="eyebrow">Satıcının oyun hesabı</div><div class="xo-kvs">${acc}</div></div>` : ''}
    ${mode === 3 && !paid ? `<div class="xo-pa"><button type="button" class="btn btn-ok btn-block xo-ok" data-act="ex-pdel" data-id="${esc(o.id)}" data-p="${esc(pid)}">Teslim edildi · ${NUM(rest)} adet</button><button type="button" class="btn btn-sm xo-fail" data-act="ex-pfail" data-id="${esc(o.id)}" data-p="${esc(pid)}">Teslim alınamadı</button></div>` : ''}</article>`; }
function xoHead(o) { const s = srv(o.server) || { name: '?' }; const [sl, sc] = exStateOf(o);
  return `<div class="xo-head"><button type="button" class="btn btn-sm" data-act="ex-open" data-id="">‹ Siparişler</button><b class="mono">#${esc(o.id)}</b><span>${esc(s.name)}</span><span class="pill ${sc}">${sl}</span></div>`; }
function xoStep2(o) { const fills = (o.fills || []).slice().sort((a, b) => a.price - b.price), open = exOpenSt(o.status), need = xoNeed(o), und = exUndelivered(o);
  const cost = r2(fills.reduce((t, f) => t + f.qty * f.price, 0)), val = r2(fills.reduce((t, f) => t + f.qty * (f.sell || o.price), 0)), w = open && need > 0 ? exWaitReason(o) : null;
  return `${xoStepper(open ? 2 : 3, o)}<div class="panel xo-flow">${xoHead(o)}<div class="panel-b stack">
    ${xoBuyer(o)}
    <div class="xo-sum"><div><span>Eşleşen</span><b>${NUM(exMatched(o))} / ${NUM(o.qty)}</b></div><div><span>Teslim edilen</span><b>${NUM(o.delivered || 0)}</b></div><div><span>Satıcılara</span><b class="mono">${TL(cost)}</b></div><div><span>Kâr</span><b class="mono pos">${TL(r2(val - cost))}</b></div></div>
    ${w ? `<div class="note ${w.k === 'kar' ? 'note-bad' : 'note-warn'}"><b>Kalan ${NUM(need)} adet eşleşme bekliyor${w.k === 'kar' ? ' (kârsız)' : ''}.</b> ${esc(w.x)}<div class="hstack" style="margin-top:8px"><button type="button" class="btn btn-sm" data-act="ex-match" data-id="${esc(o.id)}">Eşleşmeyi yeniden dene</button><button type="button" class="btn btn-sm btn-bad" data-act="ex-crest" data-id="${esc(o.id)}">Kalanı iptal et ve iade</button></div></div>` : ''}
    <div class="xo-parts-h"><div class="eyebrow">Eşleşen satıcılar (${fills.length})</div>${fills.some(f => (f.paidQty || 0) < f.qty) ? `<button type="button" class="btn btn-sm" data-act="reveal">${ui.reveal ? 'Şifreleri gizle' : 'Şifreleri göster'}</button>` : ''}</div>
    ${fills.length ? `<div class="xo-parts">${fills.map((f, i) => xoPart(o, f, i, 2)).join('')}</div>` : '<div class="muted" style="font-size:13px">Henüz eşleşen satış emri yok.</div>'}
    ${open && und > 0 ? `<button type="button" class="btn btn-primary btn-block xo-next" data-act="ex-step" data-s="3" data-id="${esc(o.id)}">Teslimata geç ›</button>` : ''}
    ${!open ? `<div class="note note-info">${o.status === 'tamam' ? 'Sipariş tamamlandı. Satıcılara ödeme yapıldı, gizli hesap bilgileri silindi.' : 'Sipariş iptal edildi; teslim edilmeyen kısım alıcıya iade edildi.'}</div>` : `
    <details class="xo-more"${ui.xoMore ? " open" : ""}><summary>Alıcıya haber ver · diğer işlemler</summary><div class="stack">
      <form class="xo-inl" data-form="excall" data-id="${esc(o.id)}"><label class="vh" for="excall_msg">Alıcıya mesaj</label><input class="inp" id="excall_msg" value="${esc(callMsg(o))}"><button class="btn btn-sm btn-primary">Alıcıyı çağır</button></form>
      <form class="xo-inl" data-form="exinfo" data-id="${esc(o.id)}"><label class="vh" for="exinfo_msg">Alıcıdan bilgi iste</label><input class="inp" id="exinfo_msg" placeholder="Alıcıdan bilgi iste: ör. karakter bulunamadı"><button class="btn btn-sm">Bilgi iste</button></form>
      <div class="hstack">${o.staff ? '' : `<button type="button" class="btn btn-sm" data-act="ex-claim" data-id="${esc(o.id)}">İşlemi üstlen</button>`}<button type="button" class="btn btn-sm btn-bad" data-act="ex-cancel" data-id="${esc(o.id)}">${o.delivered ? 'Teslim edilmeyeni iptal et ve iade' : 'Siparişi iptal et ve iade'}</button></div></div></details>`}
    <details class="exlog"><summary>İşlem geçmişi (${(o.log || []).length})</summary><div class="feed" style="margin-top:8px">${(o.log || []).slice().reverse().map(e => `<div><span>${esc(e.x)}</span><time>${dtstr(e.t)}</time></div>`).join('')}</div></details>
  </div></div>`; }
function xoStep3(o) { const fills = (o.fills || []).slice().sort((a, b) => a.price - b.price), U = user(o.u) || {}, und = fills.filter(f => (f.paidQty || 0) < f.qty), done = fills.filter(f => (f.paidQty || 0) >= f.qty);
  return `${xoStepper(3, o)}<div class="panel xo-flow">${xoHead(o)}<div class="panel-b stack">
    <div class="xo-recap"><span>Teslim edilecek karakter</span><b>${esc((o.f || {}).b1 || U.name || '')}</b><small>${esc(o.place || S.set.exPlace || '')}</small></div>
    <p class="muted" style="margin:0;font-size:13px">Satıcının hesabından yangı alıp alıcıya ticaretle verin, sonra parçayı “Teslim edildi” olarak işaretleyin: satıcının bakiyesine kendi fiyatı × adet geçer, alıcıya bildirim gider.</p>
    <div class="xo-parts">${und.map(f => xoPart(o, f, fills.indexOf(f), 3)).join('')}</div>
    ${done.length ? `<details class="xo-done"><summary>Teslim edilen parçalar (${done.length})</summary><div class="xo-parts">${done.map(f => xoPart(o, f, fills.indexOf(f), 3)).join('')}</div></details>` : ''}
    ${xoNeed(o) > 0 ? `<div class="note note-warn">Kalan ${NUM(xoNeed(o))} adet henüz eşleşmedi; eşleşince bu siparişte yeni parça olarak görünür.</div>` : ''}
    <button type="button" class="btn btn-block" data-act="ex-step" data-s="2" data-id="${esc(o.id)}">‹ Bilgilere dön</button></div></div>`; }

/* ---------- Fiyat ve ayarlar ---------- */
/** server başına canlı durum: açık satış emri, eşleşme bekleyen alım ve nedenleri, teslim bekleyen (prod: sunucu, P4.mstat) */
function exMStat(x) { const st = { offers: exBook(x).length, wait: 0, waitQty: 0, kar: 0, stok: 0, bolme: 0, teslim: 0 };
  S.exOrders.filter(o => o.ex === x.id && exOpenSt(o.status)).forEach(o => { if (exUndelivered(o) > 0) st.teslim++; const n = xoNeed(o); if (n > 0) { st.wait++; st.waitQty += n; const k = exWaitReason(o).k; if (st[k] != null) st[k]++; } }); return st; }
/** canlı örnek tablosu (ayar kutuları değiştikçe yeniden çizilir): R, AL, SAT tavanı, tavandaki emirde kalan kâr, izin verilen en yüksek tavan */
function exSetEx(sp, mp, cp, n) { const L = [15.27, 16.01, 16.92, 17.05, 17.14].slice(0, Math.max(1, n | 0)), spK = exK(sp), mpK = exK(mp), cpK = exK(cp);
  const R = exRefK(L.map(exK), n), al = exAlK(R, spK), cap = exCapK(R, cpK), mxCap = exMaxCapBp(spK, mpK), atCap = al > 0 ? (al - cap) * 100 / al : 0, bad = cpK > mxCap;
  return `<div class="note ${bad ? 'note-bad' : 'note-info'} xs-ex" id="xs_ex"><b>Canlı örnek</b> — en ucuz ${L.length} emir ${L.map(v => TL(v)).join(' / ')}
    <div class="tbl-w"><table class="tbl xs-ext"><tbody>
      <tr><td>R (referans)</td><td class="num mono"><b>${TL(R / 100)}</b></td></tr>
      <tr><td>AL — siteden alış (R × ${xoPct(100 + sp)}%)</td><td class="num mono"><b>${TL(al / 100)}</b></td></tr>
      <tr><td>SAT tavanı (R'nin %${xoPct(cp)} üstü)</td><td class="num mono"><b>${TL(cap / 100)}</b></td></tr>
      <tr><td>Tavandan satan emirle eşleşince kâr</td><td class="num mono"><b class="${bad ? 'neg' : 'pos'}">%${xoPct(Math.floor(atCap * 100) / 100)}</b></td></tr>
      <tr><td>Bu makas ve asgari kârla en yüksek tavan</td><td class="num mono">${mxCap >= 0 ? '%' + xoPct(mxCap / 100) : 'yok'}</td></tr></tbody></table></div>
    ${bad ? `<b>Kaydedilemez:</b> ${mxCap >= 0 ? `tavan en fazla %${xoPct(mxCap / 100)} olabilir.` : 'asgari kâr makasa göre çok yüksek.'}` : `Asgari kâr %${xoPct(mp)} sağlanıyor. Tavan R'nin üstünde olduğu için satıcılar biraz daha yüksek fiyat yazabilir; ucuz emirler satıldıkça R yükselir.`}</div>`; }
document.addEventListener('input', e => { const t = e.target; if (!t || !/^exm_/.test(t.id || '')) return; const w = $('#xs_ex'); if (!w) return; const v = k => +String(v_(k)).replace(',', '.') || 0;
  w.outerHTML = exSetEx(v('exm_spread'), v('exm_minProfit'), v('exm_sellCap'), v('exm_refN') || 5); });
function exSetView() { exSyncAll(); const c = exModel(), sp = c.sp / 100, mp = c.mp / 100, cp = c.cp / 100, maxMp = Math.max(0, Math.floor((1 - (1 + cp / 100) / (1 + sp / 100)) * 10000 - 0.001) / 100);
  const og = (x, sec) => `<optgroup label="${secName(sec)}">${S.servers.filter(s_ => s_.sec === sec).map(s_ => `<option value="${s_.id}" ${s_.id === x.server ? 'selected' : ''}>${esc(s_.name)}</option>`).join('')}</optgroup>`;
  const card = x => { const s = srv(x.server) || { name: '?', c: ['#333', '#666'] }, st = exMStat(x), al = exSellPrice(x), cap = exCeil(x);
    return `<article class="xs-card${x.on ? '' : ' off'}"><div class="xs-h">${logo(s, 28)}<b>${esc(s.name)}</b><label class="chk" for="xr_on_${x.id}"><input type="checkbox" id="xr_on_${x.id}" ${x.on ? 'checked' : ''}> Açık</label></div>
      <div class="xs-p"><div><span>R (referans)</span><b class="mono">${x.ref ? TL(x.ref) : '—'}</b>${x.ref && x.live === false ? '<small>son bilinen</small>' : ''}</div><div><span>AL (siteden al)</span><b class="mono">${al ? TL(al) : '—'}</b></div><div><span>SAT tavanı</span><b class="mono">${cap ? TL(cap) : 'serbest'}</b></div><div><span>Açık satış emri</span><b>${NUM(st.offers)}</b></div></div>
      ${!al ? '<div class="note note-info">Fiyat oluşmadı: ilk satış emirleri gelince fiyat kendiliğinden belirlenir. O zamana kadar AL kapalıdır.</div>' : ''}
      ${st.wait ? `<div class="note ${st.kar ? 'note-bad' : 'note-warn'}">⚠ ${st.wait} alım eşleşme bekliyor (${NUM(st.waitQty)} adet)${st.kar ? ` · <b>${st.kar} kârsız</b>` : ''}${st.stok ? ` · ${st.stok} satıcı yok` : ''}${st.bolme ? ` · ${st.bolme} bölme sınırı` : ''}. <a href="#yonetim/borsa/siparisler?f=bekleyen">Göster</a></div>` : ''}${st.teslim ? `<div class="muted" style="font-size:12.5px">${st.teslim} alım teslim bekliyor.</div>` : ''}
      <div class="xs-f"><div class="fld"><label for="xr_s_${x.id}">Server</label><select class="inp" id="xr_s_${x.id}">${og(x, 'tr')}${og(x, 'pvp')}</select></div><div class="fld"><label for="xr_u_${x.id}">Birim</label><input class="inp" id="xr_u_${x.id}" value="${esc(x.unit)}"></div></div>
      <div class="xs-del"><button type="button" class="btn btn-sm btn-bad" data-act="xr-del" data-id="${x.id}">Borsadan kaldır</button></div></article>`; };
  return `<form class="panel xs-model" data-form="exrates"><div class="panel-h"><h3>Fiyat kuralları</h3><span class="muted" style="font-size:12px">Kur elle girilmez; fiyatlar satış emirlerinden hesaplanır</span></div><div class="panel-b stack">
      <div class="xs-grid"><div class="fld"><label for="exm_spread">Makas (%)</label><input class="inp mono" id="exm_spread" type="number" inputmode="decimal" step="0.1" min="0.5" max="50" value="${sp}"><span class="muted">Siteden alış fiyatı = R × (1 + makas)</span></div>
      <div class="fld"><label for="exm_minProfit">Asgari kâr (%)</label><input class="inp mono" id="exm_minProfit" type="number" inputmode="decimal" step="0.1" min="0" max="30" value="${mp}"><span class="muted">Bunun altında kâr bırakan emirle eşleşilmez (en fazla %${xoPct(maxMp)})</span></div>
      <div class="fld"><label for="exm_refN">Referans emir sayısı</label><input class="inp mono" id="exm_refN" type="number" inputmode="numeric" step="1" min="1" max="20" value="${c.n}"><span class="muted">R = en ucuz bu kadar satış emrinin ortalaması</span></div>
      <div class="fld"><label for="exm_maxSplit">Bölme hakkı</label><input class="inp mono" id="exm_maxSplit" type="number" inputmode="numeric" step="1" min="1" max="5" value="${c.ms}"><span class="muted">Bir alım en fazla bu kadar satış emrine bölünür</span></div>
      <div class="fld"><label for="exm_sellCap">SAT tavanı: referansın % kaç üstü</label><input class="inp mono" id="exm_sellCap" type="number" inputmode="decimal" step="0.1" min="0" max="50" value="${cp}"><span class="muted">Satıcı en fazla R × (1 + bu oran) yazabilir (şu an en fazla %${xoPct(Math.max(0, exMaxCapBp(c.sp, c.mp)) / 100)})</span></div></div>
      <div class="fld"><label for="ex_pl">Teslimat yeri (tüm serverlarda)</label><input class="inp" id="ex_pl" value="${esc(S.set.exPlace || '')}"></div>
      ${exSetEx(sp, mp, cp, c.n)}
      <p class="muted" style="font-size:12.5px;margin:0">R hesaplanırken yalnız satışta olan (açık, kalanı olan) emirler sayılır; en ucuz ${c.n} emrin ortancasının yarısından ucuz bir emir (ör. biri çok ucuza bırakmışsa) ortalamaya katılmaz, fiyatı aşağı çekemez.</p></div>
    <div class="panel-h"><h3>Serverlar</h3><button type="button" class="btn btn-sm" data-act="xr-add">+ Server ekle</button></div>
    <div class="panel-b"><div class="xs-cards">${S.exchange.map(card).join('') || emptyBox('Borsada server yok', 'Aşağıdan server ekleyin.')}</div></div>${aSave('Ayarları kaydet')}</form>
    <details class="panel adet"><summary class="panel-h"><h3>Borsaya server ekle</h3><span class="muted" style="font-size:12px">Aç / kapat</span></summary><form data-form="xradd"><div class="panel-b stack">${srvPick('xa', null, { req: true, l2: 'Eklenecek server', blank: 'Server seçin', filter: s_ => !S.exchange.some(x => x.server === s_.id) })}<div><button class="btn btn-sm btn-primary">Borsaya ekle</button> <span class="muted" style="font-size:12px">Yeni satır kapalı eklenir; “Açık” işaretleyip kaydedin. Fiyat ilk satış emirlerinden oluşur.</span></div></div></form></details>`; }

/* ---------- Bugün: teslim bekleyen alım + "Kârsız / eşleşemeyen alım" uyarısı ---------- */
{ const q = admQ('borsa'); if (q) { q.l = 'Teslim bekleyen borsa alımı'; q.h = '#yonetim/borsa/siparisler?f=teslim'; q.L = () => S.exOrders.filter(xoUnd); q.meta = L => `${L.reduce((s, o) => s + (o.fills || []).filter(f => (f.paidQty || 0) < f.qty).length, 0)} parça teslim edilecek`; } }
ADM_QUEUES.push({ id: 'exwait', warn: true, l: 'Kârsız / eşleşemeyen alım', g: 'Teslimat', p: 'borsa', h: '#yonetim/borsa/siparisler?f=bekleyen', L: () => S.exOrders.filter(xoWaiting),
  meta: L => { const k = L.filter(o => exWaitReason(o).k === 'kar').length; return `${k ? `<b>${k} kârsız</b> · ` : ''}${NUM(L.reduce((s, o) => s + xoNeed(o), 0))} adet eşleşme bekliyor`; } });
ADM_OPEN.borsa = ['Teslim bekleyen borsa alımı', 'Teslim et', 'borsa']; ADM_OPEN.exwait = ['Kârsız / eşleşemeyen alım', 'İncele', 'borsa'];

/* ---------- demo işleyicileri (prod: 98p4-actions.js API ile değiştirir) ---------- */
const xoFind = id => S.exOrders.find(z => z.id === id);
const xoGuard = o => { if (!can('borsa')) { toast('Bu işlem için yetkiniz yok.', true); return false; }
  if (o && (o.u === S.cur || (o.fills || []).some(f => f.u === S.cur))) { toast('Kendi borsa işleminizde (alıcı ya da satıcı olarak) operatörlük yapamazsınız; başka bir yetkili ya da yönetici yapmalı.', true); return false; } return true; };
Object.assign(ACT, {
  'xo-f': (d) => admSet({ f: d.f, id: null }),
  'ex-step': (d) => { const id = d.id || ui.exOpen; ui.exStep = { id, s: +d.s || 2 }; render(); try { window.scrollTo(0, 0); } catch (e) { } },
  'ex-pdel': (d) => { const o = xoFind(d.id); if (!o || !xoGuard(o)) return; const amt = exDeliverPart(o, d.p); if (!amt) return toast('Bu parça zaten teslim edildi.', true);
    save(); toast(o.status === 'tamam' ? `Teslim edildi; sipariş tamamlandı, satıcıya ${TL(amt)} ödendi.` : `Teslim edildi; satıcıya ${TL(amt)} ödendi.`); if (o.status === 'tamam') ui.exStep = { id: o.id, s: 2 }; render(); },
  'ex-pfail': (d) => { const o = xoFind(d.id); if (!o || !xoGuard(o)) return;
    openConfirm({ t: 'Teslim alınamadı mı?', d: 'Satıcının hesabına girilemediyse bu parçayı kapatın: <b>satıcının emri iptal edilir</b> (satıcıya bildirim gider), alımın kalanı başka satış emirleriyle hemen yeniden eşleştirilir.', ok: 'Teslim alınamadı', danger: 1,
      onOk: () => { const n = exFailPart(o, d.p); save(); toast(n ? `${NUM(n)} adet teslim alınamadı olarak işaretlendi; kalan yeniden eşleştirildi.` : 'Bu parça zaten teslim edildi.', !n); render(); } }); },
  'ex-match': (d) => { const o = xoFind(d.id); if (!o || !xoGuard(o)) return; const n = exAutoMatch(S.exchange.find(e => e.id === o.ex)); save(); toast(n ? `${NUM(n)} adet uygun satış emirleriyle eşleşti.` : 'Şu an kârlı eşleşecek satış emri yok.', !n); render(); },
  'xr-add': () => { xrApply(); const f = S.servers.find(s_ => !S.exchange.some(x => x.server === s_.id)); if (!f) return toast('Tüm serverlar zaten borsada.', true); S.exchange.push({ id: uid('x'), server: f.id, unit: f.sec === 'tr' ? '1 Won' : '100M', on: false, refLast: null }); save(); render(); }
});
{ const f0 = ACT['ex-cancel']; ACT['ex-cancel'] = (d, e) => { const o = xoFind(d.id); if (o && !xoGuard(o)) return; return f0(d, e); }; }
FORM.exrates = () => { const v = k => +String(v_(k)).replace(',', '.'); const sp = v('exm_spread'), mp = v('exm_minProfit'), n = v('exm_refN'), ms = v('exm_maxSplit'), cp = $('#exm_sellCap') ? v('exm_sellCap') : +(S.set.exSellCap != null ? S.set.exSellCap : 5);
  if (!(sp >= 0.5 && sp <= 50)) return toast('Makas %0,5 ile %50 arasında olmalı.', true);
  if (!(mp >= 0 && mp <= 30)) return toast('Asgari kâr %0 ile %30 arasında olmalı.', true);
  if (exK(mp) * (10000 + exK(sp)) >= exK(sp) * 10000) return toast(`Asgari kâr makastan küçük olmalı: makas %${xoPct(sp)} iken en fazla %${xoPct(Math.floor(sp / (1 + sp / 100) * 100) / 100)} olabilir.`, true);
  if (!(cp >= 0 && cp <= 50)) return toast('SAT tavanı %0 ile %50 arasında olmalı.', true);
  { const mx = exMaxCapBp(exK(sp), exK(mp)); if (exK(cp) > mx) return toast(`SAT tavanı çok yüksek: makas %${xoPct(sp)} ve asgari kâr %${xoPct(mp)} iken tavan en fazla %${xoPct(mx / 100)} olabilir (yoksa tavandan satan emirle eşleşince %${xoPct(mp)} kâr kalmaz).`, true); }
  if (!(n >= 1 && n <= 20 && n === Math.floor(n))) return toast('Referans için 1 ile 20 arasında emir sayısı girin.', true);
  if (!(ms >= 1 && ms <= 5 && ms === Math.floor(ms))) return toast('Bölme hakkı 1 ile 5 arasında olmalı.', true);
  const dup = xrApply(); Object.assign(S.set, { exSpread: sp, exMinProfit: mp, exRefN: n, exMaxSplit: ms, exSellCap: cp }); exSyncAll(); const got = exAutoMatchAll(); save();
  toast(dup ? 'Kaydedildi. Uyarı: ' + dup + ' borsada birden fazla satırda var.' : 'Borsa ayarları kaydedildi.' + (got ? ` Bekleyen alımlardan ${NUM(got)} adet eşleşti.` : ''), !!dup); render(); };
/* demo açılışı: 0.9 modeline geçen veride fiyatlar kitaptan hesaplanır, bekleyen alımlar bir kez eşleştirilir (prod: sunucu yapar) */
if (window.YP_MODE !== 'prod' && S && S.set && Array.isArray(S.exchange) && S.exchange.length && !S.set.bx09m) { S.set.bx09m = 1; exSyncAll(); exAutoMatchAll(); save(); }
/* "Alıcıya haber ver · diğer işlemler" açık/kapalı durumu yeniden çizimde korunur */
document.addEventListener('toggle', e => { const d = e.target; if (d && d.classList && d.classList.contains('xo-more')) ui.xoMore = d.open; }, true);
