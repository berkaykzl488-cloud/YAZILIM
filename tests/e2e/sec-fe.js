// P8b güvenlik ön yüz testi: CANLI PAKET (--prod --zip) geçici klasöre açılır, php -S + tests/http/router.php, YP_TEST=1 + SQLite.
//   1. CSP: canlı index.php nonce'lu "script-src 'nonce-…' 'strict-dynamic'" gönderir; ziyaretçi, üye, satıcı ve yönetici olarak
//      ~60 görünüm gezilir, HİÇBİR sayfada securitypolicyviolation olayı olmamalı (satır içi on*= / nonce'suz betik / izinsiz köken).
//   2. Saklanan XSS: üyelerin ve çalışanın yazdığı her serbest metne (ilan başlığı/açıklaması, sipariş bilgisi, sipariş mesajı, itiraz,
//      DM, destek mesajı, borsa alanı, ortaklık başvurusu, rehber yazısı, server adı) <script>, <img onerror>, <svg onload>, javascript:
//      yükleri yazılır; bu metinlerin göründüğü her ekranda hiçbir yük ÇALIŞMAMALI (window.__xss tanımsız, alert penceresi yok) ve
//      DOM'a öğe olarak girmemeli (nonce'suz <script>, yük içeren on* özniteliği yok).
//   Konsol/sayfa hatası yok. Dış ağ yok (Google Fonts dahil istekler kesilir).
//
//   node tests/e2e/sec-fe.js          (SHOTS=<klasör> ekran görüntüleri; KEEP=1 çalışma klasörü silinmez)
const { chromium, request } = require('playwright');
const fs = require('fs'), path = require('path'), os = require('os'), cp = require('child_process');

const REPO = path.resolve(__dirname, '../..');
const RUN = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'yp-secfe-'));
const SITE = path.join(RUN, 'site');
const SHOTS = process.env.SHOTS || path.join(RUN, 'shots');
const PORT = +(process.env.PORT || 20300 + Math.floor(Math.random() * 600));
const B = `http://127.0.0.1:${PORT}`;
fs.mkdirSync(SHOTS, { recursive: true });

let PASS = 0, FAIL = 0; const fails = [];
const ok = (name, cond, info) => { if (cond) { PASS++; console.log('PASS  ' + name); } else { FAIL++; fails.push(name); console.log('FAIL  ' + name + (info ? '\n      → ' + String(info).slice(0, 900) : '')); } };
const sleep = ms => new Promise(r => setTimeout(r, ms));
const sh = (cmd, args, o) => cp.execFileSync(cmd, args, Object.assign({ encoding: 'utf8' }, o || {}));
const DBF = () => path.join(SITE, 'storage/test.sqlite');
const sq = (sql) => sh('php', ['-r', '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA busy_timeout=8000"); $s=$p->query($argv[2]); $v=$s?$s->fetchColumn():false; echo $v===false?"":$v;', DBF(), sql]).trim();
const ik = () => 'k' + Date.now() + Math.random().toString(36).slice(2, 10);

/* ---------- 1. paket ---------- */
const BUILD = path.join(RUN, 'build');
const out = sh('php', [path.join(REPO, 'tools/build.php'), '--prod', '--zip', '--out=' + BUILD]);
const CODE = (out.match(/KURULUM KODU: ([A-Z0-9]+)/) || [])[1];
const ZIP = fs.readdirSync(BUILD).find(f => /^yangpazar-site-.*\.zip$/.test(f));
ok('derleme: zip ve kurulum kodu', !!CODE && !!ZIP, out);
sh('php', ['-r', '$z=new ZipArchive; if($z->open($argv[1])!==true) exit(1); $z->extractTo($argv[2]); $z->close();', path.join(BUILD, ZIP), SITE]);
fs.copyFileSync(path.join(BUILD, 'app/routes/90_test.php'), path.join(SITE, 'app/routes/90_test.php'));
const idx = fs.readFileSync(path.join(SITE, 'index.php'), 'utf8');
const html = idx.slice(idx.indexOf('<!doctype'));
const tags = html.split('<script').slice(1).map(t => '<script' + t.slice(0, 60));
ok('index.php: her <script> etiketi nonce taşır, açılış verisi nonce\'lu, CSP başlığı nonce + strict-dynamic', tags.length > 50 && tags.every(t => t.startsWith('<script nonce="<?php echo $ypNonce; ?>"'))
  && /\$ypBootTag = '<script nonce="' \. \$ypNonce/.test(idx) && /'nonce-" \. \$ypNonce \. "' 'strict-dynamic'/.test(idx) && /frame-ancestors 'none'/.test(idx), tags.filter(t => !t.includes('nonce=')).slice(0, 3).join(' '));

/* ---------- 2. sunucu ---------- */
const srv = cp.spawn('php', ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'sendmail_path=/bin/true', '-S', `127.0.0.1:${PORT}`, '-t', SITE, path.join(REPO, 'tests/http/router.php')],
  { env: Object.assign({}, process.env, { YP_TEST: '1', PHP_CLI_SERVER_WORKERS: '4' }), stdio: ['ignore', fs.openSync(path.join(RUN, 'server.log'), 'a'), fs.openSync(path.join(RUN, 'server.log'), 'a')] });
const rlReset = () => { const d = path.join(SITE, 'storage/rl'); if (fs.existsSync(d)) for (const f of fs.readdirSync(d)) fs.rmSync(path.join(d, f), { force: true }); };

// XSS yükleri: hepsi çalışırsa window.__xss'i ayarlar ya da alert açar
const X = (k) => `<script>window.__xss='${k}'</script><img src=x onerror="window.__xss='${k}i'"><svg onload="window.__xss='${k}s'"></svg>`;
const XL = `javascript:window.__xss='link'`;

(async () => {
  for (let i = 0; i < 80; i++) { try { await fetch(B + '/api/durum.php'); break; } catch (e) { await sleep(100); } }
  const browser = await chromium.launch();
  const errs = [], csp = [], dialogs = [];
  const mk = async (name, vw) => {
    const ctx = await browser.newContext({ viewport: vw || { width: 1280, height: 900 }, locale: 'tr-TR', timezoneId: 'Europe/Istanbul' });
    await ctx.route(u => !u.href.startsWith(B), r => r.abort()); // dış ağ yok (Google Fonts kesilir)
    await ctx.addInitScript(() => {
      window.__cspv = [];
      document.addEventListener('securitypolicyviolation', e => window.__cspv.push(`${e.violatedDirective} ${e.blockedURI || ''} ${e.sourceFile || ''}:${e.lineNumber || ''} ${(e.sample || '').slice(0, 60)}`));
    });
    const page = await ctx.newPage();
    page.on('pageerror', e => errs.push(`[${name}] pageerror: ${e.message}`));
    page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource|ERR_FAILED|status of 4\d\d|net::ERR/.test(m.text())) errs.push(`[${name}] console: ${m.text()}`); });
    page.on('dialog', d => { dialogs.push(`[${name}] ${d.type()}: ${d.message()}`); d.dismiss().catch(() => {}); });
    page._name = name;
    return page;
  };
  const ready = p => p.waitForFunction(() => typeof S !== 'undefined' && S && typeof API !== 'undefined' && API.live && document.querySelector('#hdr'), null, { timeout: 15000 });
  const go = async (p, h, w) => { await p.evaluate(x => { location.hash = x; }, h); await p.waitForTimeout(w || 450); };
  const shot = (p, n) => p.screenshot({ path: path.join(SHOTS, n + '.png'), fullPage: false }).catch(() => {});
  const seen = { views: 0 };
  /** Görünümdeki XSS ve CSP denetimi (her gezinmede) */
  const probe = async (p, tag) => {
    const r = await p.evaluate(() => {
      const bad = [];
      for (const s of document.querySelectorAll('script')) if (!s.nonce && s.type !== 'application/ld+json') bad.push('nonce\'suz script: ' + (s.src || s.textContent.slice(0, 60)));
      for (const el of document.querySelectorAll('*')) for (const a of el.attributes) if (/^on/i.test(a.name) && /__xss/.test(a.value)) bad.push(`<${el.tagName.toLowerCase()} ${a.name}>`);
      for (const a of document.querySelectorAll('a[href^="javascript:"], iframe[src^="javascript:"]')) bad.push('javascript: ' + a.outerHTML.slice(0, 80));
      const cv = window.__cspv.splice(0);
      return { xss: window.__xss || null, bad, csp: cv };
    });
    seen.views++;
    if (r.csp.length) csp.push(`[${p._name} ${tag}] ` + r.csp.join(' | '));
    return r;
  };
  const xssBad = [];
  const visit = async (p, h, tag, w) => {
    await go(p, h, w); const r = await probe(p, tag || h);
    if (r.xss || r.bad.length) xssBad.push(`[${p._name} ${tag || h}] xss=${r.xss} ${r.bad.slice(0, 3).join(' ; ')}`);
    return r;
  };

  try {
    /* ---------- 3. kurulum ---------- */
    const K = await request.newContext({ baseURL: B });
    const kur = async (form) => { const h = await (await K.get('/kurulum/')).text(); const csrf = (h.match(/name="csrf" value="([^"]*)"/) || [])[1] || ''; return (await K.post('/kurulum/', { form: Object.assign({ csrf }, form) })).text(); };
    const APW = 'Yonetici-Sifre-2026';
    await kur({ action: 'code', install_code: CODE }); await kur({ action: 'env' });
    await kur({ action: 'dbsave', driver: 'sqlite', sqlite_path: DBF() }); await kur({ action: 'schema' });
    await kur({ action: 'site', site_name: 'Yang Guvenlik', site_url: B });
    await kur({ action: 'admin', name: 'Yonetici', email: 'admin@yangpazar.com', password: APW, password2: APW });
    const fin = await kur({ action: 'finish' });
    ok('kurulum tamamlandı', /Kurulum tamamlandı/.test(fin));
    await K.dispose();

    /* ---------- 4. API oturumları (tohum verisi) ---------- */
    const sess = async () => {
      const c = await request.newContext({ baseURL: B, extraHTTPHeaders: { Origin: B } }); let csrf = (await (await c.get('/api/v1/index.php?r=boot')).json()).data.csrf;
      const call = async (m, p, body, h) => { const [r, q] = p.split('?'); const res = await c.fetch('/api/v1/index.php?r=' + r + (q ? '&' + q : ''), { method: m, headers: Object.assign({ 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' }, h || {}), data: body === undefined ? undefined : JSON.stringify(body) });
        let j = null; try { j = await res.json(); } catch (e) { } if (j && j.data && j.data.csrf) csrf = j.data.csrf; return { code: res.status(), j: j || {} }; };
      return { c, call, cookies: async () => (await c.storageState()).cookies };
    };
    const reg = async (name, mail, tel) => { rlReset(); const s = await sess(); const r = await s.call('POST', 'auth/register', { name, email: mail, tel, ad: 'Test', soyad: 'Uye', password: 'Uye-Sifre-123' }); s.id = r.j.data && r.j.data.me && r.j.data.me.id; return s; };
    const ADM = await sess(); const al = await ADM.call('POST', 'auth/login', { login: 'Yonetici', password: APW });
    ok('yönetici API oturumu', al.code === 200, JSON.stringify(al.j));
    const A = await reg('Satici_A', 'a@ornek.com', '0555 111 22 01'), Bm = await reg('Alici_B', 'b@ornek.com', '0555 111 22 02');
    ok('üyeler A, B', !!A.id && !!Bm.id);
    for (const u of [A.id, Bm.id]) await ADM.call('POST', 'admin/balance', { user: u, amount: 1000, w: true, note: 'test bakiyesi' });
    const srvs = (await ADM.call('GET', 'servers')).j.data.servers; const SV = srvs.find(s => s.sec === 'pvp').id;
    const sa = await ADM.call('POST', 'admin/servers', { sec: 'pvp', name: 'Xss Srv ' + X('srv').slice(0, 40), type: 'PVP', lv: '1-99', c1: '#112233', c2: '#445566' });
    const L = await A.call('POST', 'listings', { game: 'metin2', server: SV, cat: 'item', title: 'Kılıç ' + X('lt').slice(0, 80), price: 25, stock: 5, del: '15 dk', desc: 'Açıklama ' + X('ld') + ' ' + XL });
    const L1 = L.j.data && L.j.data.listing && L.j.data.listing.id;
    ok('XSS yüklü ilan kaydedildi (metin)', L.code === 200 && !!L1, JSON.stringify(L.j).slice(0, 300));
    const O = await Bm.call('POST', 'orders', { listing: L1, qty: 1, info: 'Kar' + X('oi').slice(0, 40), ch: '2', place: 'Pazar alanı depocu' }, { 'Idempotency-Key': ik() });
    const O1 = O.j.data && O.j.data.order && O.j.data.order.id;
    ok('XSS yüklü teslim bilgisiyle sipariş', O.code === 200 && !!O1, JSON.stringify(O.j).slice(0, 300));
    await Bm.call('POST', `orders/${O1}/messages`, { x: 'Mesaj ' + X('om') });
    await A.call('POST', `orders/${O1}/messages`, { x: 'Yanıt ' + X('om2') });
    const D = await Bm.call('POST', `orders/${O1}/dispute`, { r: 'Diğer', d: 'İtiraz ' + X('od') });
    ok('XSS yüklü sipariş mesajları ve itiraz', D.code === 200, JSON.stringify(D.j).slice(0, 300));
    await A.call('POST', `dm/${Bm.id}`, { x: 'DM ' + X('dm') + ' ' + XL, listing: L1 });
    await Bm.call('POST', `dm/${A.id}`, { x: 'DM yanıt ' + X('dm2') });
    await A.call('POST', 'support/messages', { x: 'Destek ' + X('sp') });
    const PUB = await sess();
    const paj = await PUB.call('POST', 'partner-apps', { n: 'Ekip javascript', s: 'Ejder2', u: XL, l: XL, c: 'iletisim@ornek.com', x: 'x' });
    ok('ortaklık başvurusu: javascript: adresi reddedilir (422)', paj.code === 422, JSON.stringify(paj.j).slice(0, 200));
    rlReset();
    const paX = await PUB.call('POST', 'partner-apps', { n: 'Ekip ' + X('pn').slice(0, 40), s: 'Ejder2', u: 'https://ornek-site.com/yazi', c: 'iletisim@ornek.com', x: 'x' });
    ok('ortaklık başvurusu: < > içeren metin reddedilir (422, sunucuda ek savunma)', paX.code === 422, JSON.stringify(paX.j).slice(0, 200));
    // öznitelikten taşma denemesi (< > olmadan)
    const pa = await PUB.call('POST', 'partner-apps', { n: `Ekip" onmouseover="window.__xss='pn'`, s: 'Ejder2', u: 'https://ornek-site.com/yazi', l: '', c: 'iletisim@ornek.com', x: `Not' autofocus onfocus='window.__xss="px"` });
    const post = await ADM.call('POST', 'admin/posts', { title: 'Rehber XSS denemesi', on: true, ozet: 'Özet ' + X('po').slice(0, 60), body: '## Başlık\n\nMetin ' + X('pb') + ' [tıkla](' + XL + ') <a href="' + XL + '">a</a>' });
    const SLUG = post.j.data && post.j.data.post && post.j.data.post.slug;
    await ADM.call('POST', 'admin/ex/markets', { server: SV }); const mk_ = (await ADM.call('GET', 'admin/ex/settings')).j.data;
    const X1 = mk_ && mk_.markets && mk_.markets[0] && mk_.markets[0].id;
    await ADM.call('PUT', 'admin/ex/markets', { markets: [{ id: X1, on: true, buy: 12.5, max: 10 }] }); await ADM.call('POST', 'admin/ex/power', { on: true });
    await A.call('POST', 'exchange/offers', { market: X1, qty: 30, price: 9, ok: true, f: { f1: 'hesap_' + X('f1').slice(0, 30), f2: 'Sifre', f3: 'Kar' + X('f3').slice(0, 30), f6: 'Hemen' } });
    const XO = await Bm.call('POST', 'exchange/orders', { market: X1, qty: 5, f: { b1: 'Kar' + X('xb').slice(0, 40) } }, { 'Idempotency-Key': ik() });
    ok('XSS yüklü DM, destek, ortaklık başvurusu, rehber yazısı, server, borsa kayıtları', pa.code === 200 && post.code === 200 && !!SLUG && sa.code === 200 && XO.code === 200,
      [pa.code, post.code, sa.code, XO.code, JSON.stringify(XO.j).slice(0, 200)].join(' '));

    /* ---------- 5. tarayıcı: ziyaretçi ---------- */
    const V = await mk('ziyaretci');
    await V.goto(B + '/'); await ready(V); let r0 = await probe(V, 'acilis');
    ok('ziyaretçi: açılışta CSP ihlali yok', !r0.csp.length, r0.csp.join(' | '));
    for (const h of ['home', 'metin2-pvp', 'metin2-tr', 'ilan-' + L1, 'borsa', 'rehber', 'rehber-' + SLUG, 'ep', 'cekilis', 'reklam-ver', 'destek']) await visit(V, h);
    await V.goto(B + '/?p=ilan/x-' + L1); await ready(V); await V.waitForTimeout(500); await probe(V, 'ilan-ssr');
    await V.goto(B + '/?p=rehber/' + SLUG); await ready(V); await V.waitForTimeout(500); await probe(V, 'rehber-ssr');
    await shot(V, 'ziyaretci-ilan');

    /* ---------- 6. tarayıcı: üyeler (API oturum çerezleri tarayıcıya aktarılır) ---------- */
    const asUser = async (s, name) => { const p = await mk(name); await p.context().addCookies(await s.cookies()); await p.goto(B + '/'); await ready(p); return p; };
    const PB = await asUser(Bm, 'alici-B');
    for (const h of ['ilan-' + L1, 'siparis-' + O1, 'mesajlar', 'bildirimler', 'hesabim', 'hesabim/satis', 'hesabim/ilan', 'hesabim/profil', 'hesabim/cek', 'borsa', 'destek']) await visit(PB, h);
    await PB.evaluate(id => { try { ACT['dm-open'] && ACT['dm-open']({ u: id }); } catch (e) { } }, A.id); await PB.waitForTimeout(500); await probe(PB, 'dm-acik');
    await shot(PB, 'alici-siparis');
    const PA = await asUser(A, 'satici-A');
    for (const h of ['siparis-' + O1, 'ilan-' + L1, 'mesajlar', 'hesabim', 'hesabim/satis', 'hesabim/ilan', 'destek', 'borsa']) await visit(PA, h);

    /* ---------- 7. tarayıcı: yönetici (çalışan ekranları üye metinlerini gösterir) ---------- */
    const PM = await asUser(ADM, 'yonetici');
    for (const h of ['yonetim', 'yonetim/siparis', 'yonetim/siparis?f=itiraz', 'siparis-' + O1, 'yonetim/ilan/moderasyon', 'yonetim/mesaj', 'yonetim/destek/talepler', 'yonetim/uye/uyeler',
      'yonetim/uye/bakiye', 'yonetim/seo', 'yonetim/seo/backlink', 'yonetim/seo/rehber', 'yonetim/server/pvp', 'yonetim/borsa/siparisler', 'yonetim/borsa/emirler', 'yonetim/borsa/ayarlar',
      'yonetim/odeme/yuklemeler', 'yonetim/cekim/talepler', 'yonetim/muhasebe/rapor', 'yonetim/sms/eposta', 'yonetim/sms/kayitlar', 'yonetim/sms/sablonlar', 'yonetim/entegrasyon',
      'yonetim/ayar/genel', 'yonetim/ayar/yayin', 'yonetim/bakim', 'yonetim/bakim/yedekler', 'yonetim/calisan', 'yonetim/kampanya/kupon', 'yonetim/reklam/tum', 'yonetim/ep/paketler', 'yonetim/vip/davet']) await visit(PM, h, h, 600);
    await shot(PM, 'yonetim-siparis');

    ok(`hiçbir görünümde CSP ihlali yok (${seen.views} görünüm)`, !csp.length, csp.slice(0, 8).join('\n      '));
    ok('saklanan XSS yükleri hiçbir görünümde çalışmadı ve DOM\'a öğe olarak girmedi', !xssBad.length, xssBad.slice(0, 8).join('\n      '));
    ok('alert/confirm penceresi açılmadı', !dialogs.length, dialogs.join(' | '));
    await go(PA, 'siparis-' + O1, 700);
    ok('XSS metinleri ekranda düz metin olarak görünüyor (kaçışlı: sipariş mesajı / itiraz)', /<script>window\.__xss='om/.test(await PA.evaluate(() => document.body.innerText)));
    ok('konsol / sayfa hatası yok', !errs.length, errs.slice(0, 6).join(' | '));
    const slog = fs.readFileSync(path.join(RUN, 'server.log'), 'utf8');
    ok('sunucu günlüğünde PHP hatası yok', !/PHP (Fatal|Parse|Warning|Notice|Deprecated)/.test(slog), (slog.match(/PHP (Fatal|Parse|Warning|Notice|Deprecated).*/) || [])[0]);
  } catch (e) {
    ok('beklenmeyen hata: ' + e.message, false, e.stack);
  } finally {
    await browser.close().catch(() => {});
    srv.kill();
    console.log(`\nSONUÇ: ${PASS} geçti, ${FAIL} kaldı${FAIL ? ' → ' + fails.join(' | ') : ''}`);
    console.log('ekran görüntüleri: ' + SHOTS);
    if (process.env.KEEP !== '1') { try { fs.rmSync(RUN, { recursive: true, force: true }); } catch (e) { } } else console.log('çalışma klasörü: ' + RUN);
    process.exit(FAIL ? 1 : 0);
  }
})();
