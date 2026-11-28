/* ================== P8b: CSP uyumu (yalnız canlı paket) ==================
   Canlı index.php "script-src 'nonce-…' 'strict-dynamic'" gönderir: satır içi on*= işleyicileri çalışmaz ve CSP ihlali olarak
   raporlanır. Demo derlemesindeki (index.html) iki satır içi onerror= burada ayrı bir dinleyiciyle değiştirilir:
     - skinArt(l,style): CS2 skin görseli yüklenemezse görsel gizlenir, yanındaki SVG çizimi gösterilir
     - CHG.skinpick: yönetim/ilan formunda Steam önizlemesi yüklenemezse açıklama yazısı gösterilir
   Görsel 'error' olayı kabarcıklanmaz; bu yüzden document üzerinde yakalama (capture) aşamasında dinlenir. */
document.addEventListener('error', (e) => {
  const im = e.target;
  if (!im || im.tagName !== 'IMG') return;
  if (im.hasAttribute('data-skfb')) { im.hidden = true; if (im.nextElementSibling) im.nextElementSibling.hidden = false; return; }
  if (im.hasAttribute('data-skfb2')) im.replaceWith(Object.assign(document.createElement('span'), { className: 'muted', textContent: 'Önizleme bu ortamda engellendi; kendi sitenizde Steam görseli gösterilir.' }));
}, true);

function skinArt(l, style) {
  const k = l.skin || {}; const svg = wsvg(WSVG[k.w] ? k.w : (k.w === 'smg' || k.w === 'heavy' ? 'rifle' : k.w === 'gloves' ? 'knife' : 'rifle'));
  if (!l.img) return style ? svg.replace('<svg', `<svg style="${style}"`) : svg;
  return `<img class="skimg" src="${esc(l.img)}" alt="${esc(l.title)}" loading="lazy" ${style ? `style="${style}"` : ''} data-skfb="1">${svg.replace('<svg', '<svg hidden' + (style ? ` style="${style}"` : ''))}`;
}

if (typeof CHG === 'object' && CHG && CHG.skinpick) {
  CHG.skinpick = (el) => {
    const c = catFind(el.value); const p = $('#skinPrev');
    if (!c) { if (p) p.innerHTML = '<span class="muted">Katalogda bulunamadı. Kendi görselinizi yükleyebilirsiniz.</span>'; return; }
    $('#s_rar').value = RARK[c[2]]; if (WT[c[3]]) $('#s_wt').value = c[3]; const ti = $('#s_title'); if (ti && !ti.value) ti.value = c[0];
    if (!p) return;
    p.innerHTML = `<img class="skimg" src="${esc(STEAM_IMG + c[1])}" alt="" data-skfb2="1"><span><b>${esc(c[0])}</b><br><span style="color:${RAR[RARK[c[2]]]}">● ${RARK[c[2]]}</span> · ${WT[c[3]] || ''}</span>`;
  };
}
