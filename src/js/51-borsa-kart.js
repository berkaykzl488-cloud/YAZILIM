/* ================== Yang Borsası: kart ızgarası, AL / SAT pencereleri, bekleyen işlem kartları (demo ve prod ortak) ==================
   0.9: fiyat satış emirlerinden otomatik (50-exchange.js). Her kartta iki satır, sağda yazılı düğme: "AL" (siteden satın al, R × makas
   fiyatından; "Satışta N") ve "SAT" (siteye sat, en fazla R × (1 + tavan payı); "Sıra başı"). Fiyat oluşmadıysa AL kapalı ("Fiyat oluşmadı"), SAT serbest.
   AL penceresi tek adım (hemen eşleşecek adet bilgisiyle), SAT penceresi iki adım; SAT'ta "Kuyruk sistemi" açılır listesinde diğer
   satıcıların fiyatları (sıra, fiyat, adet — kimlik yok) ve yeni emrin gireceği sıra. Bekleyen alım kartında sade durum:
   "Eşleşti — teslim ediliyor" / "Kısmen eşleşti — kalan X bekliyor" / "Tamamlandı" + eşleşmeyen kalan için "Kalanı iptal et".
   Veri ve gönderim BXD bağdaştırıcısından: varsayılan demo (tarayıcıdaki durum); prod/97x ve prod/98x API ile değiştirir.            */
const BXD = {
  /** satıştaki net adet (demo: satış sırasındaki toplam) */
  net: x => exStock(x),
  /** başlıktaki durum çipi */
  chip: () => `<span class="chip ${supportOpen() ? 'ok' : 'warn'}">● ${supportOpen() ? 'Operatörler çevrimiçi' : 'Operatörler ' + esc(nextOpen()) + ' dönüyor'}</span>`,
  /** gönderim sarmalayıcı (prod: apiBusy) — demo: bağdaştırıcı hataları ({msg}) toast'ta gösterildi, burada yutulur */
  busy: (f, p) => p.catch(e => { if (e instanceof Error) throw e; }),
  err: j => (j && j.msg) || 'İşlem tamamlanamadı.',
  /** AL: alım siparişi (fiyat sabitlenir, hemen eşleşir). Başarıda {msg}; hata: {msg, code?} fırlatır. */
  async al(f, x, q) { const u = me(); if (exClosed('al')) throw { msg: 'Siteden yang alımı şu an kapalı. ' + (S.set.exOffMsg || '') };
    exSyncAll(); const bp = exSellPrice(x); if (!bp) throw { msg: 'Bu server için fiyat henüz oluşmadı. İlk satış emirleri gelince fiyat kendiliğinden belirlenir.' };
    const total = r2(q * bp);
    if (avail(u) < total) throw { msg: `Bakiye yetersiz. ${TL(r2(total - avail(u)))} daha yükleyin.`, code: 'insufficient' };
    const fl = {}; S.exFieldsBuy.forEach(z => { fl[z.id] = v_('exb_' + z.id); });
    const paid = spend(u, total); addTx(u.id, 'Borsa alımı', -total);
    const o = { id: 'B' + (1000 + S.exOrders.length + 1), u: u.id, dir: 'al', ex: x.id, server: x.server, qty: q, price: bp, total, reserve: 0, paid, cost: 0, fills: [], delivered: 0, place: S.set.exPlace, status: 'bekliyor', t: now(), f: fl, staff: null,
      log: [{ t: now(), x: `Sipariş alındı: ${NUM(q)} adet × ${TL(bp)} = ${TL(total)} bakiyeden çekildi (fiyat sabit).` }] };
    S.exOrders.unshift(o); raffleSpend(u.id, total, 'borsa');
    const got = exAutoMatch(x, o);
    if (!got) notify(u.id, `Borsa siparişiniz #${o.id} alındı. Şu an uygun satış emri yok; gelince otomatik eşleşir. Beklemek istemezseniz dilediğiniz an iptal edip paranızı geri alabilirsiniz.`, '#hesabim', 'borsa', { no: o.id, durum: 'Eşleşme bekliyor' });
    save(); return { msg: got >= q ? `#${o.id} eşleşti, teslim ediliyor.` : got ? `#${o.id}: ${NUM(got)} adet eşleşti, kalan ${NUM(q - got)} adet bekliyor.` : `#${o.id} alındı; uygun satış emri gelince otomatik eşleşecek.` }; },
  /** SAT: satış emri (en fazla SAT tavanı). Başarıda {msg}; hata: {msg, fields?} fırlatır. */
  async sat(f, x, q) { const u = me(); if (exClosed('sat')) throw { msg: 'Satış emri verme şu an kapalı. ' + (S.set.exOffMsg || '') };
    exSyncAll(); const p = r2(+String(v_('ex_price')).replace(',', '.')), cap = exCeil(x);
    if (!(p > 0)) throw { msg: 'Geçerli bir fiyat girin.', fields: { ex_price: 1 } };
    if (cap && p > cap) throw { msg: `Bu server için en fazla ${TL(cap)} girebilirsiniz (${exCapWhy(x)}).`, fields: { ex_price: 1 } };
    const fl = {}; S.exFields.forEach(z => { fl[z.id] = v_('exf_' + z.id); });
    const of = { id: 'E' + (++S.ofSeq), u: u.id, ex: x.id, qty: q, left: q, price: p, t: now(), status: 'aktif', f: fl }; S.exOffers.unshift(of);
    const rank = exBook(x).findIndex(z => z.id === of.id) + 1;
    notify(u.id, `Satış emriniz #${of.id} yayında: ${NUM(q)} adet × ${TL(p)}.${rank ? ' Sıradaki yeriniz: ' + rank + '.' : ''}`, '#hesabim', 'borsa', { no: of.id, durum: 'Yayında' });
    exAutoMatch(x); const got = q - of.left;
    save(); return { msg: `Emriniz yayında, fiyat sıralamasında ${rank}. sıradasınız.${got ? ` ${NUM(got)} adet hemen bir alımla eşleşti.` : ''}` }; }
};
/** tavanın açıklaması: "referans fiyat ₺R'nin %5 üstü" */
const exCapWhy = x => { const cp = +(S.set.exSellCap != null ? S.set.exSellCap : 5); return x && x.ref > 0 ? (cp > 0 ? `referans fiyat ${TL(x.ref)}'nin %${String(cp).replace('.', ',')} üstü` : `referans fiyat ${TL(x.ref)}`) : 'en ucuz satış emirlerine göre'; };
const bxNet = x => Math.max(0, +BXD.net(x) || 0);
const bxTop = x => exBook(x)[0] || null;
const bxSrv = x => srv(x.server) || { name: '?', c: ['#3a4252', '#59627a'], sec: 'tr' };
const bxWon = x => /won/i.test(x.unit || '');
const bxP = v => { const t = TL(v); return `<span class="bx-p mono${t.length >= 9 ? ' long' : ''}">${t}</span>`; };
const BX_SORT = [['oner', 'Önerilen'], ['ad', 'Ada göre A–Z'], ['al', 'Alış: ucuzdan'], ['sat', 'Satış: yüksekten'], ['stok', 'Satışta: çoktan']];
try { const o = JSON.parse(localStorage.getItem('yp_bx') || '{}'); if (o.sort) ui.bxSort = o.sort; if (o.sec) ui.bxSec = o.sec; } catch (e) { }
const bxSave = () => { try { localStorage.setItem('yp_bx', JSON.stringify({ sort: ui.bxSort || 'oner', sec: ui.bxSec || 'hepsi' })); } catch (e) { } };

function bxList() { const sec = ui.bxSec || 'hepsi', k = ui.bxSort || 'oner';
  const L = S.exchange.filter(x => x.on).map((x, i) => ({ x, i, s: bxSrv(x) })).filter(o => sec === 'hepsi' || o.s.sec === sec);
  const by = { ad: (a, b) => a.s.name.localeCompare(b.s.name, 'tr'), al: (a, b) => (a.x.buy == null) - (b.x.buy == null) || (+a.x.buy || 0) - (+b.x.buy || 0),
    sat: (a, b) => (+b.x.max || 0) - (+a.x.max || 0), stok: (a, b) => bxNet(b.x) - bxNet(a.x) }[k];
  return by ? L.sort((a, b) => by(a, b) || a.i - b.i) : L; }
function bxCard({ x, s }) { const unit = x.unit || 'adet', top = bxTop(x), net = bxNet(x), sp = exSellPrice(x), cap = exCeil(x);
  const salOff = S.set.exSellOn === false, alOff = S.set.exBuyOn === false, q = sqNorm(ui.bxQ || '');
  const satL = `${s.name}: siteye sat${cap ? ', birim başına en fazla ' + TL(cap) : ', fiyatı sen belirle'}${top ? '; sıra başı ' + TL(top.price) : ''}`;
  const alL = sp ? `${s.name}: siteden satın al, birim fiyat ${TL(sp)}, ${net > 0 ? 'satışta ' + NUM(net) + ' adet' : 'şu an satıcı yok, sipariş sıraya alınır'}` : `${s.name}: fiyat henüz oluşmadı`;
  return `<article class="bx-card${ui.exPick === x.id ? ' pick' : ''}" data-id="${esc(x.id)}" data-sn="${esc(sqNorm(s.name))}"${q && !sqNorm(s.name).includes(q) ? ' hidden' : ''}>
    <div class="bx-art" style="--c1:${esc(s.c[0])};--c2:${esc(s.c[1])}"><span class="bx-wm" aria-hidden="true">${bxWon(x) ? 'WON' : 'YANG'}</span><span class="bx-sec">${s.sec === 'tr' ? 'TR' : 'PVP'}</span>${logo(s, 34)}
      <span class="bx-nm"><b>${esc(s.name)}</b><small>${bxWon(x) ? 'Metin2 Won' : 'Metin2 Yang'} · ${esc(unit)}</small></span></div>
    <button type="button" class="bx-row al" data-act="bx-al" data-id="${esc(x.id)}" aria-label="${esc(alOff ? s.name + ' alım şu an kapalı' : alL)}"${alOff || !sp ? ' disabled' : ''}>
      <span class="bx-rt"><span class="bx-k">Siteden al</span><span class="bx-pl">${sp ? bxP(sp) : '<span class="bx-p bx-na">—</span>'}</span>${alOff ? '<span class="bx-s">Alım şu an kapalı</span>' : !sp ? '<span class="bx-s">Fiyat oluşmadı</span>' : net > 0 ? `<span class="bx-s bx-ok"><i aria-hidden="true"></i>Satışta ${NUM(net)}</span>` : '<span class="bx-s bx-no"><i aria-hidden="true"></i>Şu an satıcı yok</span>'}</span>
      <span class="bx-b" aria-hidden="true">AL</span></button>
    <button type="button" class="bx-row sat" data-act="bx-sat" data-id="${esc(x.id)}" aria-label="${esc(salOff ? s.name + ' siteye satış şu an kapalı' : satL)}"${salOff ? ' disabled' : ''}>
      <span class="bx-rt"><span class="bx-k">Siteye sat</span><span class="bx-pl">${cap ? `${bxP(cap)}<span class="bx-en">en fazla</span>` : '<span class="bx-p bx-na">Serbest</span>'}</span>${salOff ? '<span class="bx-s">Satış şu an kapalı</span>' : top ? `<span class="bx-s">Sıra başı <b class="mono">${TL(top.price)}</b></span>` : '<span class="bx-s">İlk fiyatı sen belirle</span>'}</span>
      <span class="bx-b" aria-hidden="true">SAT</span></button></article>`; }
const bxGridHtml = () => { const L = bxList(); return L.length ? L.map(bxCard).join('') : ''; };
/** "Nasıl işler?": AL ve SAT adımları */
function bxHow() { const st = L => `<ol class="exflow">${L.map(s_ => `<li><b>${s_[0]}</b><span>${s_[1]}</span></li>`).join('')}</ol>`, c = exModel();
  return `<section class="bx-how" aria-labelledby="bxHowH"><h2 id="bxHowH">Nasıl işler?</h2><div class="bx-how-g">
    <div class="bx-how-c"><div class="eyebrow">AL · siteden satın al</div>${st([['Server ve adet', 'Kartta AL düğmesine bas; kaç adet istediğini ve karakter adını yaz. Fiyat sipariş anında sabitlenir.'], ['Otomatik eşleşir', 'Siparişin uygun satış emirleriyle kendiliğinden eşleşir; yetmeyen kısım sırada bekler.'], ['Teslim alırsın', `Operatör ${esc(S.set.exPlace || 'teslimat noktasında')} karakterine ticaret açar.`]])}
      <div class="rules"><div>• Hesap şifreni asla istemeyiz; teslimat yalnızca oyun içi ticaretle yapılır.</div><div>• Eşleşmeyen kısmı dilediğin an iptal edip paranı geri alabilirsin.</div></div></div>
    <div class="bx-how-c"><div class="eyebrow">SAT · siteye sat</div>${st([['Fiyatını belirle', 'Kartta SAT düğmesine bas. Kartta yazan en fazla fiyatı geçemezsin; ucuz fiyat sırada öne geçer.'], ['Sıran gelir', 'Alımlar en ucuz emirden başlayarak otomatik eşleşir; diğer satıcıların fiyatlarını SAT penceresinde görürsün.'], ['Paran bakiyende', 'Operatör hesabından yangı alıp teslim edince kendi fiyatın × adet bakiyene geçer, bilgilerin silinir.']])}</div>
  </div><p class="muted bx-model">Fiyatlar otomatik: en ucuz ${c.n} satış emrinin ortalaması siteye satış tavanıdır, siteden alış fiyatı bunun %${String(c.sp / 100).replace('.', ',')} fazlasıdır.</p></section>`; }
function bxView() { if (!S.set.exOn) return vExClosed();
  exSyncAll();
  const u = me(), xs = S.exchange.filter(x => x.on);
  if (!xs.length) return `<div class="wrap">${emptyBox('Borsada şu an açık server yok', 'Kısa süre içinde tekrar bakın.', '<a class="btn btn-primary" href="#metin2-tr">Metin2 TR ilanları</a>')}</div>`;
  const sec = ui.bxSec || 'hepsi', n = sc => xs.filter(x => bxSrv(x).sec === sc).length, k = ui.bxSort || 'oner';
  const chip = (v, l, c) => `<button type="button" class="bx-chip${sec === v ? ' on' : ''}" data-act="bx-sec" data-s="${v}" aria-pressed="${sec === v}">${l} <b>${c}</b></button>`;
  const grid = bxGridHtml(), q = sqNorm(ui.bxQ || ''), vis = bxList().filter(o => !q || sqNorm(o.s.name).includes(q)).length;
  return `<div class="wrap bxv"><div class="bx-h"><div><h1>Yang Borsası</h1><p>Siteden al ya da kendi fiyatınla siteye sat.</p></div>${BXD.chip()}</div>
    ${myCallNotes()}
    <div class="bx-top"><div class="bx-bar" role="search"><label class="vh" for="bx_q">Server ara</label><input class="inp" id="bx_q" type="search" autocomplete="off" placeholder="Server ara…" value="${esc(ui.bxQ || '')}">
      <label class="vh" for="bx_sort">Sırala</label><select class="inp bx-sort" id="bx_sort" data-change="bx-sort" aria-label="Sırala">${BX_SORT.map(([v, l]) => `<option value="${v}"${k === v ? ' selected' : ''}>${l}</option>`).join('')}</select></div>
    <div class="bx-chips" role="group" aria-label="Bölüm">${chip('hepsi', 'Tümü', xs.length)}${chip('tr', 'Metin2 TR', n('tr'))}${chip('pvp', 'Metin2 PVP', n('pvp'))}</div></div>
    <div class="bx-grid" id="bxGrid">${grid}</div><div id="bx_empty"${vis ? ' hidden' : ''}>${emptyBox('Bu aramada server yok', 'Aramayı ya da süzgeci değiştir.')}</div>
    ${u ? bxMine(u) : ''}
    ${S.set.exPlace ? `<div class="bx-place"><span>Teslimat</span><b>${esc(S.set.exPlace)}</b><small>Operatör bu noktada karakterine ticaret açar. Hesap bilgin istenmez.</small></div>` : ''}
    ${bxHow()}</div>`; }
function vExchange() { return bxView(); }
/** Bekleyen işlemlerim (borsa sayfası): açık siparişler ve aktif emirler, en fazla 5; Tümü → Hesabım › Borsa */
function bxMine(u) { const O = exSortUser(S.exOrders.filter(o => o.u === u.id && exOpenSt(o.status))), F = S.exOffers.filter(o => o.u === u.id && o.status === 'aktif').sort((a, b) => b.t - a.t);
  if (!O.length && !F.length) return '';
  return `<section class="bx-mine" id="bxMine" aria-labelledby="bxMineH"><div class="bx-mh"><h2 id="bxMineH">Bekleyen işlemlerim</h2><a href="#hesabim" data-act="tab" data-t="borsa">Tümü ›</a></div>
    ${O.length ? `<div class="bx-ml"><div class="eyebrow">Alımlarım · ${O.length}</div>${bxOrders(O.slice(0, 5))}</div>` : ''}${F.length ? `<div class="bx-ml"><div class="eyebrow">Satış emirlerim · ${F.length}</div>${bxOffers(F.slice(0, 5))}</div>` : ''}</section>`; }

/* ---------- bekleyen işlem kartları ---------- */
const bxPill = c => /^chip /.test(c) ? c : 'pill ' + c;
function bxOrders(arr) { return `<div class="bx-ol">${arr.map(o => { const s = srv(o.server) || bxSrv({}), x = S.exchange.find(e => e.id === o.ex) || { unit: '' }; const [cl, cc, k] = exStateOf(o);
    const m = exMatched(o), d = o.delivered || 0, need = Math.max(0, o.qty - m), open = exOpenSt(o.status), mp = o.qty ? Math.round(m / o.qty * 100) : 0, dp = o.qty ? Math.round(d / o.qty * 100) : 0;
    const called = open && o.called && !(o.ready > o.called);
    return `<article class="bx-o bx-st-${k}" data-id="${esc(o.id)}"><div class="bx-oh">${logo(s, 28)}<b>${esc(s.name)} · AL</b><span class="mono muted">#${esc(o.id)}</span></div>
      <div class="bx-or"><span>${NUM(o.qty)} × ${esc(x.unit || 'adet')} · <b class="mono">${TL(o.price)}</b></span><b class="mono">${TL(o.total)}</b></div>
      <div class="bx-or"><span class="${bxPill(cc)}">${cl}</span><span class="muted">${ago(o.t)}</span></div>
      ${open ? `<div class="bx-pg"><div class="prog bx-prog2" role="progressbar" aria-label="Eşleşen ve teslim edilen" aria-valuemin="0" aria-valuemax="${o.qty}" aria-valuenow="${m}"><i class="mt" style="width:${mp}%"></i><i style="width:${dp}%"></i></div><span class="muted">Eşleşen ${NUM(m)}/${NUM(o.qty)} · Teslim ${NUM(d)}/${NUM(o.qty)}</span></div>` : ''}
      ${called ? `<div class="bx-msg"><b>Operatör seni bekliyor.</b> ${esc(o.callMsg || (typeof callMsg === 'function' ? callMsg(o) : ''))}</div><button type="button" class="btn btn-primary btn-block" data-act="ex-ready" data-id="${esc(o.id)}">Geldim, hazırım</button>` : open && o.called && o.ready > o.called ? '<span class="chip ok">Hazır olduğun bildirildi</span>' : ''}
      ${o.status === 'bilgi' ? `${o.note ? `<div class="bx-msg">${esc(o.note)}</div>` : ''}<button type="button" class="btn btn-primary btn-block" data-act="ex-fix" data-id="${esc(o.id)}">Bilgileri güncelle</button>` : ''}
      ${open && need > 0 ? `<div class="muted bx-note">Kalan ${NUM(need)} adet uygun satış emri gelince otomatik eşleşir. Beklemek istemezsen iptal et, ${TL(r2(need * o.price))} bakiyene döner.</div><button type="button" class="btn btn-block bx-crest" data-act="ex-crest" data-id="${esc(o.id)}">Kalanı iptal et · ${TL(r2(need * o.price))} iade</button>` : ''}
      ${(o.log || []).length ? `<details class="bx-log"><summary>İşlem geçmişi</summary><div class="feed">${o.log.slice().reverse().map(e => `<div><span>${esc(e.x)}</span><time>${dtstr(e.t)}</time></div>`).join('')}</div></details>` : ''}</article>`; }).join('')}</div>`; }
function hsOfChip(of) { if (of.status === 'iptal') return ['İptal edildi', 'p-iade']; if (of.status === 'satildi') return ['Tamamı eşleşti · ödeme teslimde', 'p-odendi'];
  return of.left < of.qty ? ['Kısmen eşleşti', 'p-teslim'] : ['Satışta · sırada', 'p-tamam']; }
function bxOffers(arr) { return `<div class="bx-ol">${arr.map(of => { const x = S.exchange.find(e => e.id === of.ex) || { unit: '' }, s = srv(x.server) || bxSrv({}); const [cl, cc] = hsOfChip(of);
    const done = of.qty - of.left, pct = of.qty ? Math.round(done / of.qty * 100) : 0; const rk = of.status === 'aktif' && x.id ? exBook(x).findIndex(z => z.id === of.id) + 1 : 0;
    return `<article class="bx-f" data-id="${esc(of.id)}"><div class="bx-oh">${logo(s, 28)}<b>${esc(s.name)} · SAT</b><span class="mono muted">#${esc(of.id)}</span></div>
      <div class="bx-or"><span><b class="mono">${TL(of.price)}</b> / ${esc(x.unit || 'adet')}</span><span>Kalan <b class="mono">${NUM(of.left)}</b> / ${NUM(of.qty)}</span></div>
      <div class="bx-pg"><div class="prog" role="progressbar" aria-label="Eşleşen" aria-valuemin="0" aria-valuemax="${of.qty}" aria-valuenow="${done}"><i style="width:${pct}%"></i></div><span class="muted">${NUM(done)} eşleşti${rk > 0 ? ` · Sıran: ${rk}.` : ''}</span></div>
      <div class="bx-or"><span class="pill ${cc}">${cl}</span><span class="muted">${ago(of.t)}</span></div>
      ${of.status === 'aktif' ? `<div class="muted bx-note">Ödeme: yang alıcıya teslim edildikçe, teslim edilen adet × ${TL(of.price)} bakiyene geçer.</div><button type="button" class="btn btn-bad btn-block" data-act="of-cancel" data-id="${esc(of.id)}" data-bxc="1">Emri iptal et</button>` : ''}</article>`; }).join('')}</div>`; }
/* üye kart listeleri (Hesabım › Borsa ve eski çağrılar) */
function exCardsB(arr) { return bxOrders(arr); }
function exCardsO(arr) { return bxOffers(arr); }

/* ---------- AL / SAT pencereleri ---------- */
const bxQtyRow = (unit, chips) => `<div class="fld"><label for="ex_qty">Kaç adet? (${esc(unit)})</label><div class="bx-qty"><button type="button" class="btn" data-act="bx-q" data-d="-1" aria-label="Bir azalt">−</button><input class="inp mono" id="ex_qty" type="number" inputmode="numeric" min="1" max="1000000" value="1" required data-change="ex-calc" data-x="__X__" data-dir="__D__"><button type="button" class="btn" data-act="bx-q" data-d="1" aria-label="Bir artır">+</button></div>
  ${chips ? `<div class="bx-qc" role="group" aria-label="Hızlı adet">${[1, 5, 10, 20].map(v => `<button type="button" class="bx-chip" data-act="bx-qs" data-v="${v}">${v}</button>`).join('')}</div>` : ''}</div>`;
function bxAlSheet(x) { exSyncAll(); const s = bxSrv(x), u = me(), unit = x.unit || 'adet', sp = exSellPrice(x) || 0, net = bxNet(x);
  const body = `<div class="bx-sh-h">${logo(s, 36)}<div><b class="mono bx-sh-p">${TL(sp)}</b> <span class="muted">/ ${esc(unit)} · fiyat sabit</span><div class="bx-s ${net > 0 ? 'bx-ok' : 'bx-no'}"><i aria-hidden="true"></i>${net > 0 ? 'Satışta ' + NUM(net) : 'Şu an satıcı yok'}</div></div></div>
    ${exClosed('al') ? `<div class="note note-bad"><b>Siteden yang alımı şu an kapalı.</b> ${esc(S.set.exOffMsg || '')}</div>` : ''}
    ${bxQtyRow(unit, true).replace('__X__', esc(x.id)).replace('__D__', 'al')}
    ${exFieldsHtml(null, 'exb_', S.exFieldsBuy)}
    <div class="explace"><span>Teslimat yeri</span><b>${esc(S.set.exPlace || '')}</b><small>Operatör bu noktada karakterine ticaret açar. Hesap bilgin istenmez.</small></div>
    <div id="ex_match" class="note note-info bx-match" aria-live="polite"><span id="ex_matchmsg">Siparişin uygun satış emirleriyle hemen eşleşir.</span></div>
    <div class="muted bx-note">Sipariş anındaki fiyatı ödersin; sonradan fiyat değişse de etkilenmezsin. Eşleşmeyen kısmı dilediğin an iptal edip paranı geri alabilirsin. Önce “yalnız alışveriş” bakiyen kullanılır.</div>`;
  const foot = `<div class="extotal bx-tot" id="ex_sum"><div><span>Ödenecek</span><small id="bx_bal">Bakiyen ${TL(avail(u))}</small></div><b class="mono" id="ex_tot">${TL(sp)}</b></div>
    <button class="btn btn-primary btn-block exgo"${exClosed('al') ? ' disabled' : ''}>Bakiyemle satın al</button>
    <button type="button" class="btn btn-block bx-dep" data-act="deposit" hidden>Bakiye yükle</button>`;
  return sheetWrap(`${esc(s.name)} · AL`, body, { cls: 'bx-sheet bx-al', id: 'bx-al', foot, form: `data-form="exorder" data-price="${esc(String(sp))}" novalidate`, label: s.name + ' siteden satın al' }); }
/** SAT penceresindeki kuyruk listesi: diğer satıcıların açık fiyatları (sıra, fiyat, adet; kimlik yok) ve yeni emrin gireceği yer */
function bxQueue(x, p, q) { const B = exBook(x), u = S.cur; const at = p > 0 ? B.filter(o => o.price <= p).length : -1; const rows = [];
  B.forEach((o, i) => { if (i === at) rows.push(`<li class="me"><span class="rk">${i + 1}.</span><b class="mono">${TL(p)}</b><span>${NUM(q)} adet</span><em>Senin emrin</em></li>`);
    rows.push(`<li${o.u === u ? ' class="own"' : ''}><span class="rk">${i + 1 + (at >= 0 && i >= at ? 1 : 0)}.</span><b class="mono">${TL(o.price)}</b><span>${NUM(o.left)} adet</span>${o.u === u ? '<em>önceki emrin</em>' : ''}</li>`); });
  if (at >= B.length) rows.push(`<li class="me"><span class="rk">${B.length + 1}.</span><b class="mono">${TL(p)}</b><span>${NUM(q)} adet</span><em>Senin emrin</em></li>`);
  return { html: rows.length ? `<ol class="bx-q" id="bx_qlist" tabindex="0" aria-label="Satış kuyruğu">${rows.join('')}</ol>` : '<p class="muted">Bu serverda henüz satış emri yok; ilk emri sen verirsin.</p>', rank: at >= 0 ? at + 1 : 0, n: B.length }; }
function bxSatSheet(x) { exSyncAll(); const s = bxSrv(x), unit = x.unit || 'adet', top = bxTop(x), cap = exCeil(x), p0 = top ? Math.min(cap || Infinity, r2(top.price)) : (cap || 1);
  const qu = bxQueue(x, p0, 1);
  const body = `<section data-step="1" class="stack">
      <div class="bx-sh-h">${logo(s, 36)}<div>${cap ? `En fazla <b class="mono bx-sh-p">${TL(cap)}</b> <span class="muted">/ ${esc(unit)}</span>` : `<b>Fiyatı sen belirle</b> <span class="muted">/ ${esc(unit)}</span>`}<div class="bx-s">${top ? 'Sıra başı <b class="mono">' + TL(top.price) + '</b>' : 'Henüz emir yok'}</div></div></div>
      ${exClosed('sat') ? `<div class="note note-bad"><b>Siteye satış emri verme şu an kapalı.</b> ${esc(S.set.exOffMsg || '')}</div>` : ''}
      ${bxQtyRow(unit, false).replace('__X__', esc(x.id)).replace('__D__', 'sat').replace('Kaç adet?', 'Kaç adet satıyorsun?')}
      <div class="fld"><label for="ex_price">Birim fiyatın (TL)</label><input class="inp mono" id="ex_price" type="number" inputmode="decimal" min="0.01"${cap ? ` max="${esc(cap)}"` : ''} step="0.01" value="${p0}" required data-change="ex-calc" data-x="${esc(x.id)}" data-dir="sat"><span class="muted" style="font-size:12px">${cap ? `<b>En fazla ${TL(cap)} girebilirsiniz</b> (${exCapWhy(x)}). ` : 'Bu serverda henüz fiyat yok; ilk emirler fiyatı belirler. '}Satılınca birim başına bu tutar bakiyene geçer.</span></div>
      <div class="expos" id="ex_pos">${qu.rank ? `Bu fiyatla ${qu.rank}. sıradasın.` : ''}</div>
      <details class="exq bx-qd" id="bx_qd"><summary>Kuyruk sistemi · diğer satıcıların fiyatları (${qu.n})</summary><p class="muted">Alımlar en düşük fiyattan başlayarak otomatik eşleşir. Aşağıda satıştaki emirlerin fiyatları ve senin gireceğin yer var (satıcı adları gizli).</p><div id="bx_qwrap">${qu.html}</div></details></section>
    <section data-step="2" class="stack" hidden>
      <div class="note note-info bx-trust">Bilgilerin şifreli saklanır, yalnız yetkili operatör görür ve işlem bitince silinir.</div>
      <div class="exfields stack">${exFieldsHtml(null, 'exf_', S.exFields)}</div>
      <details class="exrules"><summary>Satış kuralları</summary><div class="rules">${String(S.exRules || '').split('\n').filter(Boolean).map(r => `<div>• ${esc(r)}</div>`).join('')}</div></details>
      <label class="chk" for="ex_ok"><input type="checkbox" id="ex_ok" required> Kuralları okudum, emrim eşlendiğinde hesabıma giriş yapılmasını onaylıyorum.</label></section>`;
  const foot = `<div class="extotal bx-tot" id="ex_sum"><div><span>Satılırsa bakiyene</span><small id="bx_sum">1 × ${TL(p0)} · emrini dilediğin an iptal edebilirsin</small></div><b class="mono" id="ex_tot">${TL(p0)}</b></div>
    <div data-foot="1"><button type="button" class="btn btn-ok btn-block" data-act="bx-step" data-s="2"${exClosed('sat') ? ' disabled' : ''}>Devam</button></div>
    <div data-foot="2" class="bx-f2" hidden><button type="button" class="btn" data-act="bx-step" data-s="1">‹ Geri</button><button class="btn btn-ok exgo"${exClosed('sat') ? ' disabled' : ''}>Satış emri ver</button></div>`;
  return sheetWrap(`${esc(s.name)} · SAT <small class="bx-stp" id="bx_stp">1/2</small>`, body, { cls: 'bx-sheet bx-sat', id: 'bx-sat', foot, form: 'data-form="exoffer" data-step="1" novalidate', label: s.name + ' siteye sat' }); }
