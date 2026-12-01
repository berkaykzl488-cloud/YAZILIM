/* ================== yang borsası (0.9 modeli — docs/BORSA-MODEL-0.9.md) ==================
   Kur elle girilmez. R = en ucuz N açık satış emrinin birim fiyat ortalaması; AL = R × (1 + makas) (alıcı öder, sipariş anında sabit);
   SAT tavanı = R × (1 + tavan payı, varsayılan %5) — fiyat yukarı da gidebilsin. R'de aşırı ucuz emir (en ucuz N'in ortancasının yarısından ucuz)
   sayılmaz; o emir satışta kalır, ilk o eşleşir. Eşleşme otomatik: kalanın tamamını karşılayan en ucuz tek emir; yoksa en fazla "bölme hakkı" kadar emirle tamamlayan
   en ucuz birleşim; o da yoksa en ucuz emirlerden doldurulur, kalan bekler. Asgari kârı sağlamayan emirle eşleşilmez.
   exRefK / exAlK / exCapK / exMaxCapBp / exOkK / exPlanK: kuruş üzerinde saf işlevler (sunucudaki YP\Exchange\Engine ile birebir; tests/http/p4-parity.php).
   exSyncAll / exAutoMatch / exDeliverPart / exFailPart / exCancelRest: demo durumunda (tarayıcı) aynı kurallar; prod sunucudan alır. */
const EXS={bekliyor:'Eşleşme bekleniyor',islemde:'Teslim ediliyor',bilgi:'Bilgi istendi',kismen:'Kısmen teslim edildi',tamam:'Tamamlandı',iptal:'İptal edildi'};
const EXP={bekliyor:'p-bekliyor',islemde:'p-odendi',bilgi:'p-itiraz',kismen:'p-teslim',tamam:'p-tamam',iptal:'p-iade'};
const OFS={aktif:'Satışta',satildi:'Tamamı eşleşti',iptal:'İptal edildi'};
const exBook = x => S.exOffers.filter(o=>o.ex===x.id&&o.status==='aktif'&&o.left>0).sort((a,b)=>a.price-b.price||a.t-b.t);
const exStock = x => exBook(x).reduce((s,o)=>s+o.left,0);
const exSellPrice = x => x&&x.buy>0 ? r2(x.buy) : null;
const exCeil = x => x&&x.max>0 ? r2(x.max) : null;
const exMatched = o => (o.fills||[]).reduce((s,f)=>s+f.qty,0);
const exUndelivered = o => (o.fills||[]).reduce((s,f)=>s+f.qty-(f.paidQty||0),0);
const exParts = o => new Set((o.fills||[]).filter(f=>f.qty>0).map(f=>f.of)).size;
const exOpenSt = st => ['bekliyor','islemde','bilgi','kismen'].includes(st);
const exGroup = st => st==='tamam'?'tamam':st==='iptal'?'iptal':st==='kismen'?'kismen':'bekliyor';
/* ---------- saf işlevler (kuruş) ---------- */
const exK = v => Math.round((+v||0)*100);
function exRefK(prices,n){ let L=prices.slice(0,Math.max(1,n|0)).map(v=>v|0); if(!L.length) return null; if(L.length>=3){ const med=L[(L.length-1)>>1]; L=L.filter(p=>2*p>=med); }
  const s=L.reduce((a,b)=>a+b,0), c=L.length; return Math.floor((2*s+c)/(2*c)); }
function exCapK(r,cp){ return r==null?null:Math.floor(r*(10000+Math.max(0,cp))/10000); }
/** izin verilen en yüksek SAT tavanı payı (baz puan): (1 + tavan) < (1 + makas)(1 − asgari kâr) */
function exMaxCapBp(sp,mp){ const x=(10000+sp)*(10000-mp); return Math.ceil(x/10000)-10000-1; }
function exAlK(r,sp){ return r==null?null:Math.floor((2*r*(10000+Math.max(0,sp))+10000)/20000); }
function exOkK(b,s,mp){ return b>0&&(b-s)*10000>=Math.max(0,mp)*b; }
function exMaxSellK(b,mp){ return Math.floor(b*(10000-Math.max(0,mp))/10000); }
/** E: uygun emirler kitap sırasıyla [{id,u,left,price(kuruş)}]; dönüş [{of,u,qty,price}] */
function exPlanK(E,need,partsLeft){ need=need|0; if(need<=0||!E.length) return [];
  for(const o of E) if(o.left>=need) return [{of:o.id,u:o.u,qty:need,price:o.price}];
  const K=Math.min(partsLeft|0,E.length); if(K<=0) return [];
  const fill=(idx)=>{ let left=need, cost=0; const fl=[]; for(const i of idx){ if(left<=0) break; const o=E[i], n=Math.min(left,o.left); fl.push({of:o.id,u:o.u,qty:n,price:o.price}); cost+=n*o.price; left-=n; } return [cost,fl]; };
  const nc=Math.min(E.length,K<=3?40:20); const cand=[...Array(nc).keys()];
  const byLeft=[...E.keys()].sort((a,b)=>(E[b].left-E[a].left)||(a-b)); byLeft.slice(0,8).forEach(i=>{ if(!cand.includes(i)) cand.push(i); }); cand.sort((a,b)=>a-b);
  let best=null, bestCost=0; const m=cand.length;
  for(let size=2; size<=K&&size<=m; size++){ const ix=[...Array(size).keys()];
    while(true){ let sum=0; for(const j of ix) sum+=E[cand[j]].left;
      if(sum>=need){ const sel=ix.map(j=>cand[j]); const c=fill(sel)[0]; if(best===null||c<bestCost){ best=sel; bestCost=c; } }
      let p=size-1; while(p>=0&&ix[p]===m-size+p) p--; if(p<0) break; ix[p]++; for(let q=p+1;q<size;q++) ix[q]=ix[q-1]+1; } }
  if(best!==null) return fill(best)[1];
  return fill([...Array(K).keys()])[1]; }
/* ---------- ayarlar ve fiyatlar ---------- */
const exModel = () => ({ sp:exK(S.set.exSpread!=null?S.set.exSpread:10), mp:exK(S.set.exMinProfit!=null?S.set.exMinProfit:3), n:Math.max(1,+S.set.exRefN||5), ms:Math.max(1,+S.set.exMaxSplit||3), cp:exK(S.set.exSellCap!=null?S.set.exSellCap:5) });
/** demo: pazarın R / AL / tavan değerleri kitaptan (kitap boşsa son bilinen R: x.refLast) */
function exPriceOf(x){ const c=exModel(), B=exBook(x); let r=exRefK(B.map(o=>exK(o.price)),c.n), live=r!=null; if(!live&&x.refLast>0) r=exK(x.refLast);
  return {ref:r==null?null:r/100, al:r==null?null:exAlK(r,c.sp)/100, cap:r==null?null:exCapK(r,c.cp)/100, live, n:B.length}; }
/** demo: tüm pazarlarda buy (AL) / max (SAT tavanı) / ref alanlarını kitaba göre günceller. Prod (97p4) sunucu değerlerini kullanır. */
function exSyncAll(){ (S.exchange||[]).forEach(x=>{ const p=exPriceOf(x); if(p.live) x.refLast=p.ref; x.ref=p.ref; x.buy=p.al; x.max=p.cap; x.live=p.live; x.n=p.n; }); }
/** sipariş için uygun emirler (kâr şartı, kendi emri hariç) kuruşla */
const exEligible = (x,o) => { const c=exModel(), b=exK(o.price); return exBook(x).filter(of=>of.u!==o.u&&exOkK(b,exK(of.price),c.mp)).map(of=>({id:of.id,u:of.u,left:of.left,price:exK(of.price)})); };
/** üye penceresi: şu fiyatla q adetten ne kadarı hemen eşleşir (kendi emirleri hariç) */
function exNowQty(x,q,u){ const al=exSellPrice(x); if(!al) return 0; const c=exModel(); return exPlanK(exEligible(x,{price:al,u:u||S.cur}),q,c.ms).reduce((s,f)=>s+f.qty,0); }
/** Üyeye/operatöre görünen durum: [metin, sınıf, kısa anahtar] */
function exStateOf(o){ const m=exMatched(o), need=Math.max(0,o.qty-m);
  if(o.status==='tamam') return ['Tamamlandı','p-tamam','tamam'];
  if(o.status==='iptal') return [o.delivered?'Kalanı iptal edildi · iade bakiyende':'İptal edildi · iade bakiyende','p-iade','iptal'];
  if(o.status==='bilgi') return ['Bilgi istendi','p-itiraz','bilgi'];
  if(need<=0) return ['Eşleşti — teslim ediliyor','p-odendi','eslesti'];
  if(m>0) return [`Kısmen eşleşti — kalan ${NUM(need)} bekliyor`,'p-teslim','kismi'];
  return [`Eşleşme bekleniyor — ${NUM(need)} adet`,'p-bekliyor','bekliyor']; }
/* ---------- demo işlemleri (tarayıcıdaki durum) ---------- */
function exApplyFills(o,fills){ o.fills=o.fills||[]; fills.forEach(fl=>{ const of=S.exOffers.find(z=>z.id===fl.of); of.left-=fl.qty; if(of.left<=0){ of.left=0; of.status='satildi'; }
    const p=fl.price/100; const ex=o.fills.find(f=>f.of===fl.of&&f.price===p); if(ex) ex.qty+=fl.qty; else o.fills.push({of:fl.of,u:fl.u,qty:fl.qty,price:p,sell:o.price,paidQty:0}); });
  o.fills.sort((a,b)=>a.price-b.price); o.cost=r2(o.fills.reduce((s,f)=>s+f.qty*f.price,0)); }
/** otomatik eşleşme: onlyO verilirse yalnız o sipariş, değilse pazarın kalanı bekleyenleri eskiden yeniye (kuyruk). Dönüş: eşlenen adet */
function exAutoMatch(x,onlyO){ if(!x) return 0; const c=exModel(); let n=0; const hit={};
  const L=onlyO?[onlyO]:S.exOrders.filter(o=>o.ex===x.id&&exOpenSt(o.status)&&exMatched(o)<o.qty).sort((a,b)=>a.t-b.t);
  L.forEach(o=>{ if(!exOpenSt(o.status)) return; const need=o.qty-exMatched(o); if(need<=0) return; const pl=exPlanK(exEligible(x,o),need,c.ms-exParts(o)); if(!pl.length) return;
    exApplyFills(o,pl); const got=pl.reduce((s,f)=>s+f.qty,0), rest=o.qty-exMatched(o); n+=got; pl.forEach(f=>{ hit[f.of]=(hit[f.of]||0)+f.qty; });
    o.log.push({t:now(),x:`Otomatik eşleşti: ${pl.map(f=>`${NUM(f.qty)} adet (emir #${f.of}, ${TL(f.price/100)})`).join(', ')}.${rest>0?` Kalan ${NUM(rest)} adet bekliyor.`:' Siparişin tamamı eşleşti, teslim ediliyor.'}`});
    notify(o.u,`Borsa siparişiniz #${o.id}: ${NUM(got)} ${x.unit||'adet'} eşleşti.${rest>0?` Kalan ${NUM(rest)} adet bekliyor; uygun satış emri gelince otomatik eşleşir.`:' Siparişin tamamı eşleşti, operatör teslim edecek.'}`,'#hesabim','borsa',{no:o.id,durum:rest>0?'Kısmen eşleşti':'Eşleşti — teslim ediliyor'}); });
  Object.entries(hit).forEach(([id,q])=>{ const of=S.exOffers.find(z=>z.id===id); notify(of.u,`Satış emriniz #${id}: ${NUM(q)} adet eşleşti. Operatör hesabınıza girip yangı alacak; teslim edilince ${TL(r2(q*of.price))} bakiyenize geçer.`,'#hesabim','borsa',{no:id,durum:'Eşleşti'}); });
  exSyncAll(); return n; }
function exAutoMatchAll(){ let n=0; (S.exchange||[]).filter(x=>x.on).forEach(x=>{ n+=exAutoMatch(x); }); return n; }
/** parça (eşleşme) teslim edildi: satıcıya kendi fiyatı × adet, kâr deftere; hepsi bittiyse sipariş tamam */
function exDeliverPart(o,ofId){ const x=S.exchange.find(e=>e.id===o.ex)||{unit:''}; const fl=(o.fills||[]).find(f=>f.of===ofId&&(f.paidQty||0)<f.qty); if(!fl) return 0;
  const n=fl.qty-(fl.paidQty||0); fl.paidQty=fl.qty; const amt=r2(n*fl.price), val=r2(n*(fl.sell||o.price)); const SU=user(fl.u); SU.bal=r2((SU.bal||0)+amt); addTx(SU.id,`Borsa satışı (emir #${fl.of})`,amt);
  notify(SU.id,`Satış emrinizden ${NUM(n)} adet satıldı, ${TL(amt)} bakiyenize geçti.`,'#hesabim','borsa',{no:fl.of,durum:'Ödendi'});
  const of=S.exOffers.find(z=>z.id===fl.of); if(of&&of.status!=='aktif') wipeOffer(of);
  o.delivered=(o.delivered||0)+n; addRev('borsa',r2(val-amt)); ledger('borsa',o.u,val,{cost:amt,profit:r2(val-amt),ref:o.id,m:n+' '+x.unit}); o.staff=o.staff||S.cur;
  o.log.push({t:now(),x:`${me().name} parçayı teslim etti: ${NUM(n)} adet (emir #${fl.of}), satıcıya ${TL(amt)} ödendi.`});
  const need=o.qty-exMatched(o); if(need<=0&&exUndelivered(o)===0){ wipeSecrets(o); exStatus(o,'tamam',`Siparişin tamamı teslim edildi (${NUM(o.qty)} adet), satıcılara ödeme yapıldı.`,`Yang karakterinize teslim edildi (${NUM(o.qty)} ${x.unit||'adet'}). İyi oyunlar!`); }
  else exStatus(o,'kismen',`Teslim edilen: ${NUM(o.delivered)} / ${NUM(o.qty)} adet.`,`${NUM(n)} ${x.unit||'adet'} karakterinize teslim edildi (${NUM(o.delivered)} / ${NUM(o.qty)}).${need>0?` Kalan ${NUM(need)} adet eşleşme bekliyor.`:' Kalan parçalar teslim ediliyor.'}`);
  return amt; }
/** parça teslim alınamadı: adet siparişten çıkar, satıcının emri kapanır, kalan yeniden eşleşir */
function exFailPart(o,ofId){ const fl=(o.fills||[]).find(f=>f.of===ofId&&(f.paidQty||0)<f.qty); if(!fl) return 0; const n=fl.qty-(fl.paidQty||0); fl.qty=fl.paidQty||0; o.fills=o.fills.filter(f=>f.qty>0);
  o.cost=r2(o.fills.reduce((t,f)=>t+f.qty*f.price,0)); const of=S.exOffers.find(z=>z.id===ofId); if(of){ of.status='iptal'; wipeOffer(of); }
  notify(fl.u,`Satış emriniz #${ofId}: hesabınıza giriş yapılamadığı için ${NUM(n)} adet teslim alınamadı ve emriniz kapatıldı. Bilgilerinizi kontrol edip borsada yeni emir verebilirsiniz.`,'#hesabim','borsa',{no:ofId,durum:'Teslim alınamadı'});
  o.log.push({t:now(),x:`${me().name}: emir #${ofId} teslim alınamadı (${NUM(n)} adet). Emir kapatıldı, kalan yeniden eşleştiriliyor.`});
  exAutoMatch(S.exchange.find(e=>e.id===o.ex),o); return n; }
/** eşleşmeyen kalanı iptal: tutarı iade (önce alışveriş bakiyesi); hiç eşleşme yoksa sipariş iptal */
function exCancelRest(o){ const m=exMatched(o), n=o.qty-m; if(!(n>0)) return 0; const back=Math.min(r2(n*o.price),o.total); const U=user(o.u); refundPart(U,o,back); addTx(U.id,`Borsa #${o.id} kalan iadesi`,back); ledger('iade',U.id,back,{ref:o.id,m:'Borsa kalan iptali'});
  o.qty=m; o.total=r2(o.total-back); const who=S.cur===o.u?'Alıcı':me().name; const msg=`${who} eşleşmeyen ${NUM(n)} adedi iptal etti, ${TL(back)} iade edildi.`;
  if(m===0){ wipeSecrets(o); exStatus(o,'iptal',msg,`Sipariş iptal edildi, ${TL(back)} bakiyenize iade edildi.`); }
  else if(exUndelivered(o)===0){ exStatus(o,'tamam',msg+` Eşleşen ${NUM(m)} adet teslim edilmişti; sipariş tamamlandı.`,`Kalan ${NUM(n)} adet iptal edildi, ${TL(back)} iade edildi. Sipariş tamamlandı.`); }
  else { o.log.push({t:now(),x:msg+` Eşleşen ${NUM(m)} adet teslim ediliyor.`}); notify(o.u,`Borsa siparişiniz #${o.id}: kalan ${NUM(n)} adet iptal edildi, ${TL(back)} bakiyenize iade edildi. Eşleşen ${NUM(m)} adet teslim ediliyor.`,'#hesabim','borsa',{no:o.id,durum:'Kalan iptal edildi'}); }
  return back; }
function exCancelOrder(o,why,quiet){ const U=user(o.u); let delVal=0, ret=0; (o.fills||[]).forEach(fl=>{ const pq=fl.paidQty||0; delVal+=pq*(fl.sell||fl.price); const rest=fl.qty-pq; if(rest>0){ const of=S.exOffers.find(z=>z.id===fl.of); if(of){ of.left+=rest; if(of.status==='satildi') of.status='aktif'; ret+=rest; } fl.qty=pq; } }); o.fills=(o.fills||[]).filter(f=>f.qty>0);
  const back=r2(o.total-delVal); if(back>0){ refundPart(U,o,back); addTx(U.id,`Borsa iadesi #${o.id}`,back); ledger('iade',U.id,back,{ref:o.id,m:'Borsa iptali'}); } o.total=r2(delVal); o.reserve=0;
  const msg=`${why||(me().name+' '+(o.delivered?'kalan miktarı':'siparişi')+' iptal etti')}, ${TL(back)} iade edildi.`; if(quiet){ o.status='iptal'; o.log.push({t:now(),x:msg}); } else { exStatus(o,'iptal',msg,`Sipariş ${o.delivered?'kalan kısmı ':''}iptal edildi, ${TL(back)} iade edildi.`); if(ret) exAutoMatch(S.exchange.find(e=>e.id===o.ex)); } return back; }
function exShutdown(){ const aff={}; const A=id=>aff[id]||(aff[id]={o:0,f:0,back:0});
  S.exOrders.filter(o=>exOpenSt(o.status)).forEach(o=>{ const b=exCancelOrder(o,'Yang Borsası geçici olarak kapatıldığı için sipariş iptal edildi',true); const x=A(o.u); x.o++; x.back=r2(x.back+b); });
  S.exOffers.filter(of=>of.status==='aktif').forEach(of=>{ of.status='iptal'; wipeOffer(of); A(of.u).f++; });
  Object.entries(aff).forEach(([uid_,x])=>{ const U=user(uid_); const parts=[x.o?`${x.o} alım siparişiniz`:'',x.f?`${x.f} satış emriniz`:''].filter(Boolean).join(' ve ');
    notify(uid_,`Yang Borsası kısa bir süreliğine hizmet vermiyor. ${parts} iptal edildi${x.back?` ve ${TL(x.back)} bakiyenize iade edildi`:''}. Hizmet yeniden açıldığında kolayca yeniden oluşturabilirsiniz. Anlayışınız için teşekkür ederiz.`,'#borsa');
    if(S.sms.on&&U.tel) S.smsLog.unshift({id:uid('m'),u:uid_,to:U.tel,x:`${S.set.siteName}: Yang Borsasi kisa sureligine kapandi. Acik siparisleriniz iptal edildi${x.back?', odemeniz bakiyenize iade edildi':''}. Hizmet acilinca yeniden olusturabilirsiniz.`,t:now(),ev:'borsa',status:'Gönderildi'}); });
  S.set.exOn=false; S.set.exOffAt=now(); S.set.exAffected=Object.keys(aff); exSyncAll(); return Object.values(aff).reduce((s,x)=>[s[0]+x.o,s[1]+x.f],[0,0]); }
function vExClosed(){ const u=me(); const had=u&&S.exOrders.some(o=>o.u===u.id&&o.status==='iptal'&&S.set.exOffAt&&o.log.some(l=>l.t>=S.set.exOffAt-60000));
  return `<div class="wrap"><div class="exclosed"><div class="mi">Y</div><div class="eyebrow">Yang Borsası</div><h1>Kısa bir moladayız</h1><p>${esc(S.set.exOffMsg||'Yang Borsası şu an hizmet vermiyor.')}</p>${had?`<div class="note note-info" style="text-align:left">İptal edilen siparişleriniz ve iadeleriniz <b>Hesabım › Borsa işlemlerim</b> bölümünde. Ödemeniz bakiyenizde, dilediğiniz ilanda kullanabilirsiniz.</div>`:''}
    <div class="hstack" style="justify-content:center">${u?'<a class="btn" href="#hesabim" data-act="tab" data-t="borsa">Borsa işlemlerim</a>':''}<a class="btn btn-primary" href="#metin2-tr">Metin2 TR ilanları</a><a class="btn" href="#metin2-pvp">PVP serverlar</a></div>${isPanel()?'<span class="muted" style="font-size:12px">Yönetim: borsayı Yönetim Paneli › Borsa siparişleri bölümünden açabilirsiniz.</span>':''}</div></div>`; }
const exSortUser = arr => [...arr].sort((a,b)=>(exGroup(a.status)==='tamam'||a.status==='iptal')-(exGroup(b.status)==='tamam'||b.status==='iptal')||b.t-a.t);
const maskU = n => { n=String(n||''); return n.slice(0,2)+'***'; };
/** Alım siparişi tablosu (masaüstü Hesabım ve yönetim araması): durum sade (exStateOf), operatör için "Aç" */
function exTable(arr,staff){
  return `<div class="tbl-w"><table class="tbl ${staff?'mcards':''}"><thead><tr><th>No</th><th>İşlem</th>${staff?'<th>Alıcı</th>':''}<th>Server</th><th class="num">Miktar</th><th class="num">Tutar</th><th>Durum</th><th></th></tr></thead><tbody>${arr.map(o=>{const s=srv(o.server)||{name:'?'}; const U=user(o.u)||{}; const [sl,sc]=exStateOf(o); const need=Math.max(0,o.qty-exMatched(o));
    return `<tr><td class="mono">#${o.id}</td><td><span class="pill p-odendi">Siteden alım</span><div class="muted" style="font-size:11.5px">${ago(o.t)}</div></td>${staff?`<td><b>${esc(U.name||'')}</b><div class="muted" style="font-size:12px">${esc(fullName(U))} · ${esc(U.tel||'')}</div></td>`:''}<td>${esc(s.name)}</td><td class="num">${NUM(o.qty)} adet<div class="muted" style="font-size:11.5px">Teslim ${NUM(o.delivered||0)}/${NUM(o.qty)}</div></td><td class="num">${TL(o.total)}</td><td><span class="pill ${sc}">${sl}</span>${o.note&&o.status==='bilgi'?`<div class="muted" style="font-size:12px;max-width:220px">${esc(o.note)}</div>`:''}</td>
    <td>${staff?`<button class="btn btn-sm ${exOpenSt(o.status)?'btn-primary':''}" data-act="ex-open" data-id="${o.id}">${exOpenSt(o.status)?'Aç':'Detay'}</button>`:o.status==='bilgi'?`<button class="btn btn-sm btn-primary" data-act="ex-fix" data-id="${o.id}">Bilgileri güncelle</button>`:exOpenSt(o.status)&&need>0?`<button class="btn btn-sm" data-act="ex-crest" data-id="${o.id}">Kalanı iptal et</button>`:''}</td></tr>`}).join('')}</tbody></table></div>`;
}
function adminBook(forceFilter){ const xs=S.exchange;
  let f=forceFilter||ui.bkSrv||'hepsi';
  if(f&&f!=='hepsi'&&!xs.some(e=>e.id===f)){ const matchEx=xs.find(e=>e.server===f); if(matchEx) f=matchEx.id; }
  const hist=!!ui.bkHist;
  const act=S.exOffers.filter(o=>o.status==='aktif'&&(f==='hepsi'||o.ex===f)); const L=hist?S.exOffers.filter(o=>o.status!=='aktif'&&(f==='hepsi'||o.ex===f)).sort((a,b)=>b.t-a.t):act.slice().sort((a,b)=>{const sa=(srv((xs.find(e=>e.id===a.ex)||{}).server)||{}).name||'', sb=(srv((xs.find(e=>e.id===b.ex)||{}).server)||{}).name||''; return sa.localeCompare(sb,'tr')||a.price-b.price||a.t-b.t;});
  const rank={};
  return `<div class="panel"><div class="panel-h" style="flex-wrap:wrap"><h3>Satış emirleri</h3><div class="hstack"><select class="inp" style="width:auto" data-change="bksrv" aria-label="Server"><option value="hepsi">Tüm serverlar</option>${xs.map(e=>`<option value="${e.id}" ${f===e.id?'selected':''}>${esc((srv(e.server)||{}).name)} (${S.exOffers.filter(o=>o.ex===e.id&&o.status==='aktif').length})</option>`).join('')}</select><span class="afchips"><button type="button" class="afchip ${hist?'':'on'}" data-act="bkhist" data-v="">Satışta <b>${act.length}</b></button><button type="button" class="afchip ${hist?'on':''}" data-act="bkhist" data-v="1">Geçmiş</button></span></div></div>
  <div class="panel-b" style="padding-bottom:0"><span class="muted" style="font-size:12px">Her serverda emirler fiyata göre sıralıdır; alımlar bu sıradan otomatik eşleşir (en ucuz üstte).</span></div>
  ${L.length?`<div class="tbl-w"><table class="tbl mcards"><thead><tr>${hist?'':'<th>Sıra</th>'}<th>Server</th><th>Emir</th><th>Satıcı</th><th class="num">Birim fiyat</th><th class="num">Kalan / adet</th><th>Durum</th><th></th></tr></thead><tbody>${L.map(o=>{ const x=xs.find(e=>e.id===o.ex)||{}; const sn=(srv(x.server)||{}).name||'?'; const U=user(o.u)||{}; rank[o.ex]=(rank[o.ex]||0)+1;
    return `<tr class="${!hist&&rank[o.ex]===1?'nextrow':''}">${hist?'':`<td class="mono"><b>${rank[o.ex]}</b>${rank[o.ex]===1?' <span class="chip ok">en ucuz</span>':''}</td>`}<td><b>${esc(sn)}</b></td><td class="mono">#${o.id}<div class="muted" style="font-size:11.5px">${ago(o.t)}</div></td><td><b>${esc(U.name||'')}</b><div class="muted" style="font-size:12px">${esc(fullName(U))} · ${esc(U.tel||'')}</div></td><td class="num"><b>${TL(o.price)}</b></td><td class="num">${NUM(o.left)} / ${NUM(o.qty)}</td><td><span class="pill ${o.status==='aktif'?'p-tamam':o.status==='satildi'?'p-odendi':'p-iade'}">${OFS[o.status]}</span></td><td>${o.status==='aktif'?`<button class="btn btn-sm btn-bad" data-act="of-cancel" data-id="${o.id}">İptal</button>`:''}</td></tr>`}).join('')}</tbody></table></div>`:emptyBox(hist?'Geçmiş emir yok':'Satışta emir yok','')}</div>`; }
function offerTable(arr,staff,own){
  return `<div class="tbl-w"><table class="tbl"><thead><tr><th>Emir</th>${staff?'<th>Satıcı</th>':''}<th>Server</th><th class="num">Birim fiyat</th><th class="num">Kalan / adet</th><th>Durum</th><th></th></tr></thead><tbody>${arr.map(o=>{const x=S.exchange.find(e=>e.id===o.ex)||{unit:'',server:''}; const s=srv(x.server)||{name:'?'}; const U=user(o.u)||{};
    return `<tr><td class="mono">#${o.id}<div class="muted" style="font-size:11.5px">${ago(o.t)}</div></td>${staff?`<td><b>${esc(U.name||'')}</b><div class="muted" style="font-size:12px">${esc(fullName(U))} · ${esc(U.tel||'')}</div></td>`:''}<td>${esc(s.name)}</td><td class="num">${TL(o.price)}</td><td class="num">${NUM(o.left)} / ${NUM(o.qty)}</td><td><span class="pill ${o.status==='aktif'?'p-tamam':o.status==='satildi'?'p-odendi':'p-iade'}">${OFS[o.status]}</span></td><td>${o.status==='aktif'&&(own||staff)?`<button class="btn btn-sm btn-bad" data-act="of-cancel" data-id="${o.id}">Emri iptal et</button>`:''}</td></tr>`}).join('')}</tbody></table></div>`;
}
function exFieldsHtml(vals,prefix,set){
  return (set||S.exFields).map(f=>{const id=(prefix||'exf_')+f.id, v=vals?(vals[f.id]||''):'';
    const inp = f.type==='select' ? `<select class="inp" id="${id}" ${f.req?'required':''}>${(f.opts||'').split(',').map(o=>o.trim()).filter(Boolean).map(o=>`<option ${o===v?'selected':''}>${esc(o)}</option>`).join('')}</select>`
      : `<input class="inp ${f.secret?'mono':''}" id="${id}" type="${f.type==='password'?'password':f.type==='number'?'number':'text'}" ${f.req?'required':''} value="${esc(v==='••••••'||v==='••••'?'':v)}" autocomplete="off">`;
    return `<div class="fld"><label for="${id}">${esc(f.label)}${f.req?' *':''}</label>${inp}${f.note?`<span class="muted" style="font-size:11.5px">${esc(f.note)}</span>`:''}</div>`;}).join('');
}
const exSet = dir => dir==='al' ? S.exFieldsBuy : S.exFields;
/* üye kartları ve borsa sayfası: 51-borsa-kart.js · operatör adımları ve borsa ayarları: 86-borsa-admin.js */

/* ================== aranıyor ================== */
(function(){ try{ const q=new URLSearchParams(location.search).get('odeme'); if(q) setTimeout(()=>toast(q==='basarili'?'Ödemeniz alındı, bakiyeniz yüklendi.':'Ödeme tamamlanamadı. Kartınızdan çekim yapıldıysa canlı destekle görüşün.',q!=='basarili'),600); }catch(e){} })();
