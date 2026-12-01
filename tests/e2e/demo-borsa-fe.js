// DEMO derlemesi (kökteki index.html, file://) ön yüz testi: Yang Borsası kart ızgarası ve Hesabım › Özetim, 390 px ve 1280 px.
// Sunucu gerekmez; demo verisi tarayıcıdadır (S.exchange / S.exOffers / S.exOrders). Denetimler:
//   - borsa her genişlikte kart ızgarası (390: 2, 1280: 4 sütun); her kartta SAT ("en fazla" ₺) ve AL (₺ + "Satışta N" / "Şu an satıcı yok")
//   - eski iki sekmeli form yok; teslimat noktası ve "Nasıl işler?" ızgaranın altında; TR / PVP süzgeci, arama, sıralama
//   - AL penceresiyle demo alım (tek adım): sipariş oluşur, bakiye düşer, Hesabım › Borsa kartı görünür
//   - SAT penceresiyle demo satış emri (iki adım): emir satış sırasına girer, "Bekleyen işlemlerim" kartı görünür, onaylı iptal
//   - Hesabım › Özetim kartları (Yapılacaklar / Bakiyem / KPI / profil kartı), gruplu menü (mobil: ☰ Menü; masaüstü: grup başlıkları)
//   - #metin2-tr / #metin2-pvp: TR / PVP geçiş kartları (.secsw) yok
//   - üye ekranlarında e-Gider / pusula ifadesi yok; konsol / sayfa hatası yok; yatay taşma yok
//
//   node tests/e2e/demo-borsa-fe.js        (SHOTS=<klasör> ekran görüntüleri; varsayılan geçici klasör)
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path'), os = require('os');

const REPO = path.resolve(__dirname, '../..');
const HTML = 'file://' + path.join(REPO, 'index.html');
const SHOTS = process.env.SHOTS || fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'yp-demobx-'));
fs.mkdirSync(SHOTS, { recursive: true });

let PASS = 0, FAIL = 0; const fails = [];
const ok = (name, cond, info) => { if (cond) { PASS++; console.log('PASS  ' + name); } else { FAIL++; fails.push(name); console.log('FAIL  ' + name + (info ? '\n      → ' + String(info).slice(0, 900) : '')); } };
const EGP = /e-?\s?gider|gider\s*pusula|pusula|\bVUK\b|ETTN/i;

(async () => {
  const browser = await chromium.launch();
  const errs = [];
  for (const [W, H, tag] of [[390, 844, 'm'], [1280, 900, 'd']]) {
    const ctx = await browser.newContext({ viewport: { width: W, height: H }, deviceScaleFactor: 1, locale: 'tr-TR', timezoneId: 'Europe/Istanbul' });
    await ctx.route(u => !u.href.startsWith('file:'), r => r.abort());
    const P = await ctx.newPage();
    P.on('pageerror', e => errs.push(`[${tag}] pageerror: ${e.message}`));
    P.on('console', m => { if (m.type() === 'error' && !/Failed to load resource|ERR_FAILED/.test(m.text())) errs.push(`[${tag}] console: ${m.text()}`); });
    P.on('dialog', d => d.dismiss().catch(() => {}));
    const shot = (n, full) => P.screenshot({ path: path.join(SHOTS, `${tag}-${n}.png`), fullPage: !!full });
    const nav = async (h, w) => { await P.evaluate(x => go(x), h); await P.waitForTimeout(w || 400); };
    const noOverflow = () => P.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    const txt = sel => P.evaluate(s => { const e = document.querySelector(s); return e ? e.innerText : ''; }, sel);
    const fill = async (scope) => P.evaluate(sc => { document.querySelectorAll(sc + ' input[required], ' + sc + ' select[required]').forEach(el => {
      if (el.id === 'ex_qty' || el.id === 'ex_price') return; if (el.type === 'checkbox') { el.checked = true; return; }
      if (el.tagName === 'SELECT') { if (!el.value && el.options.length) el.value = el.options[el.options.length - 1].value; return; }
      if (!el.value) el.value = el.type === 'number' ? '1' : 'DemoTest1'; }); }, scope);
    const click = async sel => { const l = P.locator(sel).first(); await l.scrollIntoViewIfNeeded(); await l.click(); };
    const L = tag === 'm' ? '390 px' : '1280 px';

    await P.goto(HTML + '#metin2-tr'); await P.waitForTimeout(500); // ana sayfa değil: açılış reklam penceresi çıkmaz

    /* ---- bölüm sayfaları: TR / PVP geçiş kartı yok ---- */
    for (const r of ['metin2-tr', 'metin2-pvp']) { await nav(r);
      ok(`${L} #${r}: TR/PVP geçiş kartları yok, server listesi var`, await P.evaluate(() => !document.querySelector('.secsw') && document.querySelectorAll('#app .sgrid .scard').length > 0 && !!document.querySelector('#f_sq'))); }
    await shot('metin2-tr', false);

    /* ---- borsa: ziyaretçi ---- */
    await nav('borsa', 600);
    const g = await P.evaluate(() => { const C = [...document.querySelectorAll('#bxGrid .bx-card')];
      return { n: C.length, cols: getComputedStyle(document.querySelector('#bxGrid')).gridTemplateColumns.split(' ').length,
        priced: C.every(c => /₺/.test(c.querySelector('.bx-row.sat .bx-p').textContent) && /en fazla/.test(c.querySelector('.bx-row.sat').textContent)),
        alPriced: C.filter(c => !c.querySelector('.bx-row.al').disabled).every(c => /₺/.test(c.querySelector('.bx-row.al .bx-p').textContent) && /Satışta \d|Şu an satıcı yok/.test(c.querySelector('.bx-row.al').textContent)),
        alN: C.filter(c => !c.querySelector('.bx-row.al').disabled).length,
        old: !!document.querySelector('#app [data-act=ex-dir], #app form[data-form=exorder], #app form[data-form=exoffer], #app .exboard'),
        below: (() => { const gr = document.querySelector('#bxGrid'), pl = document.querySelector('.bx-place'), hw = document.querySelector('.bx-how');
          return !!(pl && hw) && !!(gr.compareDocumentPosition(pl) & 4) && !!(gr.compareDocumentPosition(hw) & 4); })(),
        bar: !!document.querySelector('#bx_q') && !!document.querySelector('#bx_sort') && document.querySelectorAll('.bx-chips [data-act=bx-sec]').length === 3 }; });
    ok(`${L} borsa: kart ızgarası (${tag === 'm' ? 2 : 4} sütun), eski iki sekmeli form yok`, g.n > 3 && g.cols === (tag === 'm' ? 2 : 4) && !g.old, JSON.stringify(g));
    ok(`${L} borsa: SAT fiyatı her kartta ("en fazla" ₺), AL fiyatı + Satışta N / Şu an satıcı yok`, g.priced && g.alPriced && g.alN > 0, JSON.stringify(g));
    ok(`${L} borsa: arama, TR/PVP süzgeci, sıralama üstte; teslimat ve "Nasıl işler?" ızgaranın altında`, g.bar && g.below, JSON.stringify(g));
    ok(`${L} borsa: yatay taşma yok`, await noOverflow());
    await shot('borsa', false); await shot('borsa-full', true);
    // süzgeç: PVP
    await click('.bx-chips [data-s=pvp]'); await P.waitForTimeout(250);
    const pv = await P.evaluate(() => [...document.querySelectorAll('#bxGrid .bx-card .bx-sec')].map(x => x.textContent));
    ok(`${L} borsa: PVP süzgeci yalnız PVP kartlarını gösterir`, pv.length > 0 && pv.every(x => x === 'PVP'), pv.join(','));
    await click('.bx-chips [data-s=hepsi]'); await P.waitForTimeout(250);
    // arama
    const nm = await P.evaluate(() => document.querySelector('#bxGrid .bx-card .bx-nm b').textContent);
    await P.fill('#bx_q', nm.slice(0, 4)); await P.waitForTimeout(150);
    const vis = await P.evaluate(() => [...document.querySelectorAll('#bxGrid .bx-card')].filter(c => !c.hidden).length);
    ok(`${L} borsa: arama kartları süzer`, vis >= 1 && vis < g.n, vis + '/' + g.n);
    await P.fill('#bx_q', ''); await P.waitForTimeout(150);

    /* ---- giriş: u2 ---- */
    await P.evaluate(() => ACT.as({ id: 'u2', ok: 1 })); await P.waitForTimeout(300);
    await nav('borsa', 500);
    // AL: bakiyesi yeten, fiyatı olan ilk kart
    const pick = await P.evaluate(() => { const u = me(); const x = S.exchange.filter(e => e.on).find(e => exSellPrice(e) && exSellPrice(e) * 2 <= avail(u) && S.set.exBuyOn !== false);
      return x ? { id: x.id, bp: exSellPrice(x), bal: avail(u), n0: S.exOrders.length } : null; });
    ok(`${L} demo üye u2: AL için uygun kart ve bakiye var`, !!pick, JSON.stringify(pick));
    if (pick) {
      await click(`#bxGrid .bx-card[data-id="${pick.id}"] [data-act=bx-al]`);
      await P.waitForSelector('#modal .bx-sheet.bx-al form[data-form=exorder]'); await P.waitForTimeout(400);
      const sh = await P.evaluate(() => ({ head: document.querySelector('#modal .bx-sh-h').innerText, tot: document.querySelector('#ex_tot').textContent, cnt: document.querySelectorAll('#modal form[data-form]').length }));
      ok(`${L} AL penceresi: fiyat ve "Satışta / Şu an satıcı yok" bilgisi, tek form`, /₺/.test(sh.head) && /Satışta|Şu an satıcı yok/.test(sh.head) && sh.cnt === 1, JSON.stringify(sh));
      await P.fill('#ex_qty', '2'); await P.dispatchEvent('#ex_qty', 'input'); await fill('#modal form');
      const tot = await txt('#ex_tot');
      ok(`${L} AL penceresi: toplam 2 × birim fiyat`, tot === (await P.evaluate(v => TL(v), +(pick.bp * 2).toFixed(2))), tot);
      ok(`${L} AL penceresi: yatay taşma yok`, await noOverflow());
      await shot('al-sheet', false);
      await click('#modal button.exgo'); await P.waitForTimeout(500);
      const r = await P.evaluate(p => { const o = S.exOrders[0]; return { route: route(), tab: ui.tab, n: S.exOrders.length, o: o && { u: o.u, ex: o.ex, qty: o.qty, total: o.total }, bal: avail(me()), modal: !!document.querySelector('#modal .mb'), card: !!document.querySelector(`#app .bx-o[data-id="${o.id}"]`) }; }, pick);
      ok(`${L} demo AL: sipariş oluştu, bakiye düştü, pencere kapandı, Hesabım › Borsa kartı görünür`,
        r.n === pick.n0 + 1 && r.o && r.o.u === 'u2' && r.o.ex === pick.id && r.o.qty === 2 && Math.abs(r.bal - (pick.bal - pick.bp * 2)) < 0.01 && !r.modal && r.route === 'hesabim' && r.tab === 'borsa' && r.card, JSON.stringify(r));
      await shot('hesabim-borsa', false);
    }
    // SAT: iki adım
    await nav('borsa', 500);
    const sx = await P.evaluate(() => { const x = S.exchange.filter(e => e.on)[0]; return { id: x.id, max: +x.max, f0: S.exOffers.length }; });
    await click(`#bxGrid .bx-card[data-id="${sx.id}"] [data-act=bx-sat]`);
    await P.waitForSelector('#modal .bx-sheet.bx-sat form[data-form=exoffer]'); await P.waitForTimeout(400);
    ok(`${L} SAT adım 1/2: adet + fiyat, "en fazla" fiyatı görünür; hesap alanları gizli`, await P.isVisible('#ex_price') && (await txt('#bx_stp')) === '1/2' && /En fazla/.test(await txt('#modal .bx-sh-h')) && !(await P.evaluate(() => { const e = document.querySelector('#modal section[data-step="2"]'); return e && !e.hidden; })));
    const price = Math.max(0.01, +(sx.max * 0.5).toFixed(2));
    await P.fill('#ex_qty', '3'); await P.fill('#ex_price', String(price)); await P.dispatchEvent('#ex_price', 'input');
    await shot('sat-sheet-1', false);
    await click('#modal [data-foot="1"] [data-act=bx-step]'); await P.waitForTimeout(150);
    ok(`${L} SAT adım 2/2: hesap bilgileri + onay`, (await txt('#bx_stp')) === '2/2' && await P.isVisible('#ex_ok'));
    await fill('#modal section[data-step="2"]');
    ok(`${L} SAT penceresi: yatay taşma yok`, await noOverflow());
    await shot('sat-sheet-2', false);
    await click('#modal [data-foot="2"] button.exgo'); await P.waitForTimeout(500);
    const s2 = await P.evaluate(() => { const of = S.exOffers[0]; return { n: S.exOffers.length, of: of && { u: of.u, ex: of.ex, qty: of.qty, price: of.price, status: of.status, id: of.id }, modal: !!document.querySelector('#modal .mb'), route: route(), mine: !!(of && document.querySelector(`#bxMine .bx-f[data-id="${of.id}"]`)), top: of && (exBook(S.exchange.find(e => e.id === of.ex))[0] || {}).id }; });
    ok(`${L} demo SAT: emir satışta, sıraya girdi, pencere kapandı, "Bekleyen işlemlerim" kartı görünür`,
      s2.n === sx.f0 + 1 && s2.of && s2.of.u === 'u2' && s2.of.ex === sx.id && s2.of.qty === 3 && s2.of.price === price && s2.of.status === 'aktif' && !s2.modal && s2.route === 'borsa' && s2.mine, JSON.stringify(s2));
    const ct = await P.evaluate(id => { const c = document.querySelector(`#bxGrid .bx-card[data-id="${id}"] .bx-row.sat`); return c ? c.textContent : ''; }, sx.id);
    ok(`${L} SAT kartı: "Sıra başı" en ucuz emri gösterir`, /Sıra başı/.test(ct), ct);
    await shot('borsa-mine', false);
    // iptal (onay penceresiyle)
    if (s2.of) {
      await click(`#bxMine .bx-f[data-id="${s2.of.id}"] [data-act=of-cancel]`); await P.waitForSelector('#cfm:not([hidden])');
      await click('#cfm_ok'); await P.waitForTimeout(400);
      ok(`${L} satış emri onayla iptal edildi`, await P.evaluate(id => (S.exOffers.find(o => o.id === id) || {}).status === 'iptal', s2.of.id));
    }

    /* ---- 0.9 borsa modeli: yazılı AL/SAT düğmeleri, otomatik fiyat, kuyruk listesi, kısmi eşleşme + kalanı iptal ---- */
    await nav('borsa', 500);
    const bt = await P.evaluate(() => { const C = [...document.querySelectorAll('#bxGrid .bx-card')];
      return { al: C.every(c => c.querySelector('.bx-row.al .bx-b').textContent.trim() === 'AL'), sat: C.every(c => c.querySelector('.bx-row.sat .bx-b').textContent.trim() === 'SAT'), svg: !!document.querySelector('#bxGrid .bx-b svg'),
        lbl: C.every(c => /Siteden al/.test(c.querySelector('.bx-row.al').textContent) && /Siteye sat/.test(c.querySelector('.bx-row.sat').textContent)),
        model: S.exchange.filter(x => x.on && x.ref).every(x => Math.abs(x.buy - Math.round(Math.round(x.ref * 100) * 1.1) / 100) < 0.011 && Math.abs(x.max - Math.floor(Math.round(x.ref * 100) * 10500 / 10000) / 100) < 0.001) }; });
    ok(`${L} kartlarda ok yok; yazılı AL / SAT düğmeleri, "Siteden al" / "Siteye sat"; AL = R × 1,10, SAT tavanı = R × 1,05`, bt.al && bt.sat && !bt.svg && bt.lbl && bt.model, JSON.stringify(bt));
    const qx = await P.evaluate(() => { const x = S.exchange.filter(e => e.on && exBook(e).length >= 3)[0]; return { id: x.id, n: exBook(x).length, cap: x.max }; });
    await click(`#bxGrid .bx-card[data-id="${qx.id}"] [data-act=bx-sat]`); await P.waitForSelector('#modal .bx-sheet.bx-sat'); await P.waitForTimeout(300);
    await P.evaluate(() => { document.querySelector('#bx_qd').open = true; }); await P.fill('#ex_price', String(qx.cap)); await P.dispatchEvent('#ex_price', 'input'); await P.waitForTimeout(150);
    const ql = await P.evaluate(() => ({ rows: document.querySelectorAll('#bx_qlist li').length, me: document.querySelectorAll('#bx_qlist li.me').length, pos: document.querySelector('#ex_pos').textContent,
      names: S.users.filter(u => !u.admin).some(u => u.name && document.querySelector('#bx_qlist').textContent.includes(u.name)), scroll: getComputedStyle(document.querySelector('#bx_qlist')).overflowY }));
    ok(`${L} SAT "Kuyruk sistemi": diğer satıcıların fiyatları kaydırmalı listede (kimlik yok), yeni emrin yeri işaretli`, ql.rows === qx.n + 1 && ql.me === 1 && /sıradasın/.test(ql.pos) && !ql.names && ql.scroll === 'auto', JSON.stringify(ql));
    await P.fill('#ex_price', String(+(qx.cap + 1).toFixed(2))); await P.dispatchEvent('#ex_price', 'input'); await P.waitForTimeout(100);
    ok(`${L} SAT tavanı: R üstü fiyatta uyarı`, /En fazla/.test(await txt('#ex_pos')));
    await shot('sat-kuyruk', false); await P.evaluate(() => closeModal()); await P.waitForTimeout(250);
    const big = await P.evaluate(() => { const u = me(); const x = S.exchange.filter(e => e.on && exSellPrice(e) && exStock(e) > 0).sort((a, b) => exStock(a) * a.buy - exStock(b) * b.buy)[0]; if (!x) return null; const need = r2((exStock(x) + 40) * exSellPrice(x) + 10); if (avail(u) < need) { u.bal = r2((u.bal || 0) + need); save(); } return { id: x.id, q: exStock(x) + 40, bal: avail(u), bp: exSellPrice(x) }; });
    ok(`${L} kısmi eşleşme için uygun server`, !!big, JSON.stringify(big));
    if (big) {
      await click(`#bxGrid .bx-card[data-id="${big.id}"] [data-act=bx-al]`); await P.waitForSelector('#modal .bx-sheet.bx-al'); await P.waitForTimeout(300);
      await P.fill('#ex_qty', String(big.q)); await P.dispatchEvent('#ex_qty', 'input'); await fill('#modal form'); await P.waitForTimeout(100);
      ok(`${L} AL penceresi: kaçının hemen eşleşeceği yazıyor`, /hemen eşleşir; kalan \d+ adet sırada bekler/.test(await txt('#ex_matchmsg')), await txt('#ex_matchmsg'));
      await click('#modal button.exgo'); await P.waitForTimeout(500);
      const o = await P.evaluate(() => { const o = S.exOrders[0]; return { id: o.id, qty: o.qty, m: exMatched(o), parts: exParts(o), st: (document.querySelector(`#app .bx-o[data-id="${o.id}"] .pill`) || {}).textContent || '', steps: !!document.querySelector('#app .bx-steps'), crest: !!document.querySelector(`#app .bx-o[data-id="${o.id}"] [data-act=ex-crest]`) }; });
      ok(`${L} alım: en fazla 3 parçaya bölünerek eşleşti, kart "Kısmen eşleşti — kalan X bekliyor", eski 4 adımlı çizgi yok, "Kalanı iptal et" var`, o.m > 0 && o.m < o.qty && o.parts <= 3 && /Kısmen eşleşti — kalan/.test(o.st) && !o.steps && o.crest, JSON.stringify(o));
      await shot('hesabim-kismi', false);
      const b0 = await P.evaluate(() => avail(me()));
      await click(`#app .bx-o[data-id="${o.id}"] [data-act=ex-crest]`); await P.waitForSelector('#cfm:not([hidden])'); await click('#cfm_ok'); await P.waitForTimeout(400);
      const c = await P.evaluate(id => { const x = S.exOrders.find(z => z.id === id); return { qty: x.qty, m: exMatched(x), bal: avail(me()), st: x.status }; }, o.id);
      ok(`${L} kalanı iptal: eşleşmeyen adedin tutarı bakiyeye döndü, eşleşen teslim edilmeye devam eder`, c.qty === o.m && Math.abs(c.bal - b0 - (o.qty - o.m) * big.bp) < 0.02 && c.st !== 'iptal', JSON.stringify(c));
    }
    /* ---- operatör adımları ve fiyat ayarları (yönetici) ---- */
    await P.evaluate(() => ACT.as({ id: 'admin', ok: 1 })); await P.waitForTimeout(300);
    await P.evaluate(() => { location.hash = 'yonetim/borsa/siparisler'; }); await P.waitForTimeout(600);
    const s1 = await P.evaluate(() => ({ steps: document.querySelectorAll('.xo-steps li').length, cur: (document.querySelector('.xo-steps li.cur') || {}).textContent || '', cards: document.querySelectorAll('.xo-cards .xo-card').length, tbl: !!document.querySelector('.apage .pairbox, .apage .exd') }));
    ok(`${L} operatör adım 1 "Siparişi seç": kısa kartlar, eski eşleme havuzu yok`, s1.steps === 3 && /Siparişi seç/.test(s1.cur) && s1.cards > 0 && !s1.tbl, JSON.stringify(s1));
    ok(`${L} operatör adım 1: yatay taşma yok`, await noOverflow()); await shot('op-1', false);
    await click('.xo-cards .xo-card'); await P.waitForTimeout(500);
    const o2s = await P.evaluate(() => ({ cur: (document.querySelector('.xo-steps li.cur') || {}).textContent || '', parts: document.querySelectorAll('.xo-part').length, buyer: !!document.querySelector('.xo-box .xo-who b'), acc: !!document.querySelector('.xo-part .xo-acc'), next: !!document.querySelector('[data-act=ex-step][data-s="3"]') }));
    ok(`${L} operatör adım 2 "Bilgiler": alıcı, eşleşen satıcı(lar) ve oyun hesabı bilgileri`, /Bilgiler/.test(o2s.cur) && o2s.parts > 0 && o2s.buyer && o2s.acc && o2s.next, JSON.stringify(o2s));
    ok(`${L} operatör adım 2: yatay taşma yok`, await noOverflow()); await shot('op-2', true);
    await click('[data-act=ex-step][data-s="3"]'); await P.waitForTimeout(300);
    const pd = await P.evaluate(() => { const b = document.querySelector('.xo-part [data-act=ex-pdel]'); const o = S.exOrders.find(z => z.id === b.dataset.id); const f = o.fills.find(x => x.of === b.dataset.p); return { id: o.id, p: b.dataset.p, u: f.u, bal: user(f.u).bal, amt: r2((f.qty - (f.paidQty || 0)) * f.price) }; });
    ok(`${L} operatör adım 3: "Teslim edildi" ve "Teslim alınamadı"`, await P.isVisible('.xo-part .xo-ok') && await P.isVisible('.xo-part .xo-fail'));
    await shot('op-3', false);
    await click('.xo-part .xo-ok'); await P.waitForTimeout(400);
    const pd2 = await P.evaluate(d => ({ bal: user(d.u).bal, paid: S.exOrders.find(z => z.id === d.id).fills.find(x => x.of === d.p).paidQty }), pd);
    ok(`${L} teslim edildi → satıcının bakiyesine kendi fiyatı × adet geçti`, Math.abs(pd2.bal - pd.bal - pd.amt) < 0.01 && pd2.paid > 0, JSON.stringify([pd, pd2]));
    await P.evaluate(() => { location.hash = 'yonetim/borsa/ayarlar'; }); await P.waitForTimeout(600);
    const st = await P.evaluate(() => ({ sp: (document.querySelector('#exm_spread') || {}).value, mp: (document.querySelector('#exm_minProfit') || {}).value, n: (document.querySelector('#exm_refN') || {}).value, ms: (document.querySelector('#exm_maxSplit') || {}).value,
      cards: document.querySelectorAll('.xs-card').length, rateInp: document.querySelectorAll('[id^=xr_bp_], [id^=xr_mx_]').length, ex: /16,48/.test((document.querySelector('.xs-ex') || {}).textContent || ''), cp: (document.querySelector('#exm_sellCap') || {}).value, capEx: /17,30/.test((document.querySelector('.xs-ex') || {}).textContent || '') }));
    ok(`${L} Fiyat ve ayarlar: makas 10, asgari kâr 3, referans 5, bölme 3; kur girişi yok; server kartları; örnek R 16,48, SAT tavanı %5 (17,30)`, st.sp === '10' && st.mp === '3' && st.n === '5' && st.ms === '3' && st.cards === await P.evaluate(() => S.exchange.length) && st.rateInp === 0 && st.ex && st.cp === '5' && st.capEx, JSON.stringify(st));
    ok(`${L} Fiyat ve ayarlar: yatay taşma yok`, await noOverflow()); await shot('ayarlar', true);
    await P.fill('#exm_minProfit', '9.5'); await click('form[data-form=exrates] .asave button'); await P.waitForTimeout(300);
    ok(`${L} asgari kâr makastan büyükse kaydedilmez`, await P.evaluate(() => S.set.exMinProfit === 3));
    await P.fill('#exm_minProfit', '3'); await P.fill('#exm_sellCap', '7'); await P.dispatchEvent('#exm_sellCap', 'input'); await P.waitForTimeout(100);
    ok(`${L} canlı tablo: tavan %7 kırmızı, "en fazla %6,69"`, await P.evaluate(() => { const e = document.querySelector('#xs_ex'); return !!e && e.classList.contains('note-bad') && /6,69/.test(e.textContent); }));
    await click('form[data-form=exrates] .asave button'); await P.waitForTimeout(300);
    ok(`${L} SAT tavanı %7 (en fazla %6,69) kaydedilmez`, await P.evaluate(() => S.set.exSellCap === 5));
    await P.evaluate(() => ACT.as({ id: 'u2', ok: 1 })); await P.waitForTimeout(300);

    /* ---- Hesabım › Özetim ---- */
    await P.evaluate(() => { ui.tab = 'ozet'; go('hesabim'); }); await P.waitForTimeout(400);
    const oz = await P.evaluate(() => ({ wal: !!document.querySelector('#app .hs-wallet'), kpi: document.querySelectorAll('#app .hs-kpis .hs-kpi').length, kpiVals: [...document.querySelectorAll('#app .hs-kpis .hs-kpi b')].every(b => /₺/.test(b.textContent)),
      prof: !!document.querySelector('#app .hs-prof'), todo: !!document.querySelector('#app .hs-todo'), secs: document.querySelectorAll('#app .hs-sec').length,
      top: !!document.querySelector('#app .hs-top [data-act=hs-menu]'), inl: !!document.querySelector('#app .hs-inl .mn-sec'), dnav: document.querySelectorAll('#app nav.hs-dnav .hs-navg').length, tabs: !!document.querySelector('#app nav.tabs') }));
    ok(`${L} Özetim: Bakiyem, 6 KPI kartı (₺), profil kartı, Satış / Alış özetleri`, oz.wal && oz.kpi === 6 && oz.kpiVals && oz.prof && oz.secs === 2, JSON.stringify(oz));
    ok(`${L} Özetim: Yapılacaklar (u2'nin onay bekleyen siparişi)`, oz.todo, JSON.stringify(oz));
    if (tag === 'm') ok('390 px Hesabım: şerit yok; selamlama + ☰ Menü, satır içi gruplu menü', oz.top && oz.inl && !oz.tabs, JSON.stringify(oz));
    else ok('1280 px Hesabım: soldaki sekme şeridi grup başlıklarıyla', oz.tabs && oz.dnav >= 5 && !oz.top, JSON.stringify(oz));
    ok(`${L} Özetim: yatay taşma yok`, await noOverflow());
    await shot('ozetim', false); await shot('ozetim-full', true);
    if (tag === 'm') { await click('#app [data-act=hs-menu]'); await P.waitForSelector('#modal [data-hsmenu]'); await P.waitForTimeout(300);
      ok('390 px ☰ Menü: gruplu hesap menüsü', await P.evaluate(() => document.querySelectorAll('#modal [data-hsmenu] .mn-sec').length >= 5));
      await shot('menu', false); await P.evaluate(() => closeModal()); await P.waitForTimeout(200); }
    // üye ekranlarında e-Gider / pusula yok
    let eg = [];
    for (const t of ['ozet', 'cek', 'hareket', 'borsa']) { await P.evaluate(t => { ui.tab = t; render(); }, t); await P.waitForTimeout(150); const x = await txt('#app'); if (EGP.test(x)) eg.push(t + ': ' + (x.match(EGP) || [])[0]); }
    ok(`${L} üye Hesabım ekranlarında e-Gider / pusula ifadesi yok`, !eg.length, eg.join(' | '));
    await ctx.close();
  }
  ok('konsol / sayfa hatası yok', !errs.length, errs.join('\n'));
  await browser.close();
  console.log(`\n${PASS} geçti, ${FAIL} kaldı · ekran görüntüleri: ${SHOTS}`);
  if (FAIL) { console.log('Kalanlar:\n  ' + fails.join('\n  ')); process.exit(1); }
})().catch(e => { console.error(e); process.exit(1); });
