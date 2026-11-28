<?php
/**
 * yangpazar.com · sistem öz-sınaması — /kurulum/selftest/
 *
 * Yalnız arayüz: hiçbir veri içermez, veritabanına bağlanmaz. Sınamaları yönetici oturumuyla API çalıştırır
 * (GET admin/selftest, POST admin/selftest/run — yalnız yönetici + CSRF + hız sınırı; app/routes/94_selftest.php).
 * Sınama gerçek tablolara yazmaz: geçici önekli (ör. yp_st3fa9c1_) tablolar kurulur, denenir ve silinir.
 */
$nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, max-age=0');
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header_remove('X-Powered-By');
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Sistem öz-sınaması · yangpazar</title>
<style>
:root{--bg:#f5f6f8;--fg:#1b1f27;--mut:#5d6675;--card:#fff;--bd:#dfe3ea;--pri:#0f6e70;--bad:#b42318;--good:#137333;--warn:#9a6700}
@media (prefers-color-scheme:dark){:root{--bg:#12151b;--fg:#e8ebf0;--mut:#9aa3b2;--card:#1b1f27;--bd:#2c323d;--pri:#45bde4;--bad:#ff8a80;--good:#7ee2a8;--warn:#f2cc60}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:860px;margin:0 auto;padding:24px 16px 60px}h1{font-size:22px;margin:8px 0 6px}h2{font-size:17px;margin:22px 0 8px}
.card{background:var(--card);border:1px solid var(--bd);border-radius:12px;padding:14px 16px;margin:12px 0;overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:14px}td{padding:6px 4px;border-bottom:1px solid var(--bd);vertical-align:top}td.k{width:42%;color:var(--mut)}
td.s{width:28px;font-weight:700}.ok{color:var(--good)}.bad{color:var(--bad)}.warn{color:var(--warn)}.info{color:var(--mut)}
.hint{color:var(--mut);font-size:12.5px;margin-top:2px}.d{color:var(--mut);font-size:12.5px;word-break:break-word}
button{margin-top:8px;padding:10px 18px;border-radius:8px;border:1px solid var(--pri);background:var(--pri);color:#fff;font:inherit;font-weight:600;cursor:pointer}
button[disabled]{opacity:.55;cursor:default}.note{border-left:4px solid var(--pri);padding:10px 12px;background:var(--card);border-radius:6px;margin:10px 0}
.note.bad{border-color:var(--bad)}.note.good{border-color:var(--good)}code{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px}
a{color:var(--pri)}
</style>
</head>
<body>
<main>
<h1>Sistem öz-sınaması</h1>
<p class="hint">Canlı veritabanında, <b>geçici tablolarla</b> çalışır (ör. <code>yp_st…_</code>): şema, Türkçe karakter ve emoji, SQL davranışı,
eşzamanlı işlemler ve kilitler, yedek → silme → geri yükleme denenir; sonunda geçici tablolar silinir. Gerçek tablolara yazılmaz.
Yalnız yönetici çalıştırabilir. Toplam süre genellikle 10–30 saniyedir.</p>
<div id="msg"></div>
<div id="envBox" hidden><h2>Ortam</h2><div class="card"><table id="env"></table></div></div>
<div id="runBox" hidden>
  <h2>Sınama</h2>
  <button id="go">Öz-sınamayı başlat</button>
  <div id="res"></div>
</div>
<p><a href="../../">Siteye dön</a></p>
</main>
<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>">
(function () {
  'use strict';
  var API = '../../api/v1/index.php?r=';
  var csrf = '';
  var $ = function (id) { return document.getElementById(id); };
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = String(text); return e; }
  function note(text, cls) { var m = $('msg'); m.textContent = ''; if (text) { m.appendChild(el('div', 'note ' + (cls || ''), text)); } }
  function call(method, path, body) {
    var o = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body) { o.headers['Content-Type'] = 'application/json'; o.headers['X-CSRF-Token'] = csrf; o.body = JSON.stringify(body); }
    return fetch(API + path, o).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı (HTTP ' + r.status + ').' }; }).then(function (j) {
        if (j && j.data && j.data.csrf) { csrf = j.data.csrf; }
        if (!r.ok || !j.ok) { var e = new Error((j && j.error) || ('HTTP ' + r.status)); e.status = r.status; throw e; }
        return j.data;
      });
    });
  }
  var MARK = { ok: '✓', bad: '✗', warn: '!', info: '·' };
  function envRow(x) {
    var tr = el('tr'); tr.appendChild(el('td', 's ' + x.st, MARK[x.st] || '·'));
    tr.appendChild(el('td', 'k', x.label));
    var v = el('td', null, x.value);
    if (x.hint && (x.st === 'bad' || x.st === 'warn')) { v.appendChild(el('div', 'hint', x.hint)); }
    tr.appendChild(v); return tr;
  }
  function stepCard(r) {
    var c = el('div', 'card');
    c.appendChild(el('b', r.ok ? 'ok' : 'bad', (r.ok ? '✓ ' : '✗ ') + r.title));
    c.appendChild(el('span', 'd', '  (' + r.ms + ' ms)'));
    var t = el('table');
    r.checks.forEach(function (k) {
      var st = k.ok === true ? 'ok' : (k.ok === false ? 'bad' : 'warn');
      var tr = el('tr'); tr.appendChild(el('td', 's ' + st, k.ok === true ? '✓' : (k.ok === false ? '✗' : '!')));
      var td = el('td', null, k.n); if (k.d) { td.appendChild(el('div', 'd', k.d)); }
      tr.appendChild(td); t.appendChild(tr);
    });
    c.appendChild(t); return c;
  }
  function run() {
    var go = $('go'), res = $('res'); go.disabled = true; res.textContent = ''; note('Sınama sürüyor… Sayfayı kapatmayın.');
    var fails = 0, warns = 0, id = '';
    call('POST', 'admin/selftest/run', { step: 'start' }).then(function (s) {
      id = s.id;
      var steps = Object.keys(s.steps).filter(function (k) { return k !== 'cleanup'; });
      var chain = Promise.resolve();
      steps.forEach(function (k) {
        chain = chain.then(function () {
          return call('POST', 'admin/selftest/run', { step: k, id: id }).then(function (r) {
            r.checks.forEach(function (c) { if (c.ok === false) fails++; if (c.ok === null) warns++; });
            res.appendChild(stepCard(r));
          }, function (e) { fails++; res.appendChild(stepCard({ title: s.steps[k], ok: false, ms: 0, checks: [{ n: 'Adım çalıştırılamadı', ok: false, d: e.message }] })); });
        });
      });
      return chain;
    }).then(function () {
      if (!id) return;
      return call('POST', 'admin/selftest/run', { step: 'cleanup', id: id }).then(function (r) { res.appendChild(stepCard(r)); if (!r.ok) fails++; });
    }).then(function () {
      note(fails ? fails + ' denetim BAŞARISIZ. Ayrıntılar aşağıda; storage/log günlüğüne de yazıldı.' : 'Tüm denetimler geçti' + (warns ? ' (' + warns + ' uyarı/atlanan)' : '') + '.', fails ? 'bad' : 'good');
    }).catch(function (e) { note(e.message, 'bad'); }).then(function () { go.disabled = false; });
  }
  call('GET', 'boot').then(function (b) {
    if (!b.me || !b.me.admin) { note('Bu sayfayı yalnız yönetici kullanabilir. Önce siteye yönetici hesabınızla giriş yapın, sonra bu sayfayı yenileyin.', 'bad'); return; }
    return call('GET', 'admin/selftest').then(function (d) {
      var t = $('env'); d.env.forEach(function (x) { t.appendChild(envRow(x)); });
      $('envBox').hidden = false; $('runBox').hidden = false;
      if (d.dialect !== 'mysql') { note('Veritabanı SQLite (test ortamı): kilit denemeleri atlanır.', ''); }
    });
  }).catch(function (e) { note(e.message, 'bad'); });
  $('go').addEventListener('click', run);
})();
</script>
</body>
</html>
