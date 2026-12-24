'use strict';
const $ = id => document.getElementById(id);
const show = (id, visible) => $(id).classList.toggle('hidden', !visible);
const put = (id, text) => { $(id).textContent = text; };
const element = (tag, cls, text) => {
  const el = document.createElement(tag); if (cls) el.className = cls;
  if (text !== undefined) el.textContent = text; return el;
};
const button = (label, cls, fn) => { const el = element('button', 'btn '+cls, label); el.type='button'; el.onclick=fn; return el; };
// 首頁只請求預覽，不使用完整影像。進入視窗附近才排入最多 4 個請求。
const previewUrl = id => API+'?action=preview&id='+encodeURIComponent(id);
const PREVIEW_PARALLEL = 4;
const PAGE_SIZE = 120;
const previewJobs = new Map();
const previewPending = new Set();
let previewActive = 0;
const previewObserver = typeof IntersectionObserver === 'function' ? new IntersectionObserver(entries=>{
  for (const entry of entries) {
    if (!previewJobs.has(entry.target)) continue;
    if (entry.isIntersecting) previewPending.add(entry.target);
    else previewPending.delete(entry.target);
  }
  pumpPreviews();
},{rootMargin:'220px 0px'}) : null;
function finishPreview(img,removeSource=false) {
  const job=previewJobs.get(img);
  if (!job) return;
  previewObserver?.unobserve(img); previewPending.delete(img); previewJobs.delete(img);
  clearTimeout(job.timer); img.onload=null;img.onerror=null;
  if(job.running)previewActive=Math.max(0,previewActive-1);
  if(removeSource)img.removeAttribute('src');
}
function resetPreviewJobs() {
  for(const img of previewJobs.keys())finishPreview(img,true);
  previewPending.clear();
}
function pumpPreviews() {
  while(previewActive<PREVIEW_PARALLEL && previewPending.size) {
    const img=previewPending.values().next().value;previewPending.delete(img);
    const job=previewJobs.get(img);
    if(!job||job.running)continue;
    if(!img.isConnected){finishPreview(img);continue;}
    job.running=true;previewActive++;
    previewObserver?.unobserve(img);
    img.onload=()=>{img.classList.add('preview-ready');finishPreview(img);pumpPreviews();};
    img.onerror=()=>{finishPreview(img);job.fallback();pumpPreviews();};
    job.timer=setTimeout(()=>{finishPreview(img,true);job.fallback();pumpPreviews();},20000);
    img.src=previewUrl(job.id);
  }
}
function attachPreview(parent,id,alt,fallbackText,fallbackClass='video-placeholder') {
  const img=element('img','preview-image');img.alt=alt;img.decoding='async';
  img.dataset.previewId=id;
  const fallback=()=>{
    if(!img.isConnected)return;
    const ph=element('span',fallbackClass+' preview-missing',fallbackText);
    ph.dataset.previewId=id;ph.dataset.previewAlt=alt;
    ph.dataset.previewText=fallbackText;ph.dataset.previewClass=fallbackClass;img.replaceWith(ph);
  };
  parent.prepend(img);
  if(previewObserver){previewJobs.set(img,{id,fallback,running:false,timer:null});previewObserver.observe(img);}
  else {img.loading='lazy';img.onload=()=>img.classList.add('preview-ready');img.onerror=fallback;img.src=previewUrl(id);}
  return img;
}
function refreshMissingPreview(id) {
  document.querySelectorAll('.preview-missing').forEach(ph=>{
    if(ph.dataset.previewId!==id)return;
    const parent=ph.parentElement;
    attachPreview(parent,id,ph.dataset.previewAlt||'',ph.dataset.previewText||'尚無預覽',ph.dataset.previewClass);
    ph.remove();
  });
}
async function previewBlobFromSource(source) {
  const w=source.videoWidth||source.naturalWidth||source.width;
  const h=source.videoHeight||source.naturalHeight||source.height;
  if(!w||!h)return null;
  const scale=Math.min(1,PREVIEW_MAX_LONG/Math.max(w,h));
  const canvas=document.createElement('canvas');canvas.width=Math.max(1,Math.round(w*scale));canvas.height=Math.max(1,Math.round(h*scale));
  const ctx=canvas.getContext('2d');if(!ctx)return null;
  ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(source,0,0,canvas.width,canvas.height);
  let blob=await canvasToBlob(canvas,'image/jpeg',PREVIEW_JPEG_QUALITY);
  if(blob&&blob.size>128*1024)blob=await canvasToBlob(canvas,'image/jpeg',0.48);
  return blob&&blob.size<=128*1024?blob:null;
}
async function previewBlobFromThumb(blob) {
  if(!blob)return null;
  let bmp;
  try {bmp=await createImageBitmap(blob);return await previewBlobFromSource(bmp);}
  catch(_){return null;}finally{bmp?.close();}
}
const previewSaving=new Set();
function prepareLightboxPreview(asset) {
  if(asset.has_preview||previewSaving.has(asset.id))return;
  const isVideo=asset.media_type==='video';
  const media=$(isVideo?'lbVideo':'lbImg'), event=isVideo?'loadeddata':'load';
  const run=async()=>{
    if(photoEditId!==asset.id||currentIndex<0||previewSaving.has(asset.id))return;
    previewSaving.add(asset.id);
    try {
      // 只使用使用者已打開的照片或已載入的影片畫格，不另外下載完整檔案。
      const blob=await previewBlobFromSource(media);
      if(!blob||photoEditId!==asset.id)return;
      const fd=new FormData();fd.append('preview',blob,'preview.jpg');
      const r=await fetch(API+'?action=save_preview&id='+encodeURIComponent(asset.id),{method:'POST',headers:{'X-Mini-Album-Preview':'1'},body:fd});
      if(r.ok){asset.has_preview=true;refreshMissingPreview(asset.id);}
    }catch(_){}finally{previewSaving.delete(asset.id);}
  };
  if(isVideo?media.readyState>=2:media.complete&&media.naturalWidth)run();
  else media.addEventListener(event,run,{once:true});
}
let view = 'photos', detail = null, albums = [], collections = [];
let requestVersion = 0, pageOffset = 0, pageTotal = 0, loadingPage = false, searchTerm = '';
let selecting = false, selected = new Set(), dialogSubmit = null, dialogOpen = false, albumDialogBusy = false;
let pendingRefresh=false;
let photoEditId = null, savedNote = '', editorBusy = false, locationChanged = false, noteReady = false;
let map = null, markers = null, basemap = null, mapItems = [], mapGroup = [], mapScope = '', mapLayerErrors = 0;
let messageTimer;
function message(text, error=false) {
  put('statusMessage',text); show('statusMessage',!!text);
  $('statusMessage').classList.toggle('error',error);
  clearTimeout(messageTimer);
  if (text && !error) messageTimer = setTimeout(()=>show('statusMessage',false),4500);
}
async function callApi(action, params={}, body) {
  const qs = new URLSearchParams({action,...params});
  const res = await fetch(API+'?'+qs.toString(), body===undefined?{}:{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
  let data; try { data=await res.json(); } catch (_) { throw new Error('伺服器回應異常，請確認 PHP 設定。'); }
  if (!res.ok || !data.ok) throw new Error(data.error || '操作失敗');
  return data;
}
async function catalog() {
  const [a,c]=await Promise.all([callApi('albums'),callApi('collections')]);
  albums=a.albums; collections=c.collections;
}
function updateStats(data) {
  put('statCount',data.stats.total_photos); put('statOrig',fmtBytes(data.stats.total_orig_size));
  put('statComp',fmtBytes(data.stats.total_comp_size)); put('statSaved',data.stats.saved_percent+'%');
}
function scopeParams() { return detail ? {[detail.kind==='albums'?'album':'collection']:detail.id} : {}; }
function resetSelection() { selecting=false; selected.clear(); repaintSelection(); }
function repaintSelection() {
  show('selectionBar',selecting); put('selectToggle',selecting?'取消多選':'多選'); put('selectionCount','已選 '+selected.size+' 項');
  $('addToAlbum').disabled=!selected.size;
  show('removeFromAlbum',detail?.kind==='albums'); $('removeFromAlbum').disabled=!selected.size;
  document.querySelectorAll('#timeline .tile').forEach(tile=>{
    const checked=selected.has(tile.dataset.id);
    tile.classList.toggle('selected',selecting&&checked);
    let badge=tile.querySelector('.tile-check');
    if (selecting) { if (!badge) { badge=element('span','tile-check'); tile.appendChild(badge); } badge.textContent=checked?'✓':''; }
    else badge?.remove();
    tile.setAttribute('aria-pressed',String(selecting&&checked));
  });
  document.querySelectorAll('.day-select').forEach(btn=>{
    btn.classList.toggle('hidden',!selecting);
    const ids=[...btn.closest('.day-group').querySelectorAll('.tile')].map(t=>t.dataset.id);
    btn.textContent=ids.every(id=>selected.has(id))?'取消本日選取':'選取本日已載入';
  });
}
function toggleItem(id) { if (selected.has(id)) selected.delete(id); else if(selected.size<5000)selected.add(id); else message('每次最多選取 5000 項。',true); repaintSelection(); }
function tileFor(item, click, allowSelect=false) {
  const tile=element('button','tile'); tile.type='button'; tile.dataset.id=item.id;
  tile.title=item.filename; tile.setAttribute('aria-label',item.filename);
  tile.onclick=()=>{ if (allowSelect&&selecting)toggleItem(item.id); else click(); };
  // 即使舊索引沒有縮圖欄位，也讓預覽 API 嘗試修復；失敗則顯示可點擊的占位。
  attachPreview(tile,item.id,item.filename,item.filename);
  if (item.media_type==='video') {
    tile.appendChild(element('span','play-icon','▶'));
    if (item.duration!=null) tile.appendChild(element('span','tile-badge-left',fmtDuration(item.duration)));
  }
  if(Number(item.has_note))tile.appendChild(element('span','note-badge','備註'));
  return tile;
}
function updateHeading() {
  document.querySelectorAll('.nav-btn').forEach(b=>{b.classList.toggle('active',b.dataset.view===view); b.setAttribute('aria-current',b.dataset.view===view?'page':'false');});
  const actions=$('viewActions');actions.replaceChildren();
  show('breadcrumbs',!!detail); show('photoView',view==='photos'||!!detail); show('libraryView',!detail&&(view==='albums'||view==='collections')); show('mapView',view==='map');
  show('scrubber',false); show('stickyDate',false);
  put('viewSubtitle','');
  if(detail) {
    const isAlbum=detail.kind==='albums';
    put('viewTitle',detail.title);
    put('backView',isAlbum?'相簿':'相簿集');
    actions.append(button('編輯名稱'+(isAlbum?'':'與成員'),'btn-ghost',()=>showEditDialog(detail.kind,detail)));
    if(isAlbum) actions.append(button('從照片加入','btn-ghost',()=>{const dest=detail.id; changeView('photos').then(()=>{selecting=true; repaintSelection(); preferredAlbum=dest; message('選取照片後，按「加入相簿」。');});}));
    actions.append(button('刪除'+(isAlbum?'相簿':'相簿集'),'btn-danger',deleteDetail));
    if(!isAlbum) {
      const names=albums.filter(a=>detail.album_ids?.includes(a.id)).map(a=>a.title);
      put('viewSubtitle',names.length?'包含 '+names.join('、'):'尚未加入相簿');
    }
  } else if(view==='photos') put('viewTitle','所有照片');
  else if(view==='albums') { put('viewTitle','相簿');put('viewSubtitle','將照片整理成主題相簿。');actions.append(button('＋ 建立相簿','btn-primary',()=>showEditDialog('albums'))); }
  else if(view==='collections') { put('viewTitle','相簿集');put('viewSubtitle','將多本相簿組合在一起瀏覽。');actions.append(button('＋ 建立相簿集','btn-primary',()=>showEditDialog('collections'))); }
  else { put('viewTitle','照片地圖');put('viewSubtitle','依拍攝位置瀏覽照片，縮放地圖可展開附近群組。'); }
}
let preferredAlbum='';
async function changeView(next, nextDetail=null) {
  ++requestVersion; resetPreviewJobs(); loadingPage=false; view=next; detail=nextDetail;
  pageOffset=0; pageTotal=0; searchTerm=''; $('searchInput').value=''; $('monthFilter').value='';
  resetSelection(); preferredAlbum=''; message(''); window.scrollTo(0,0);
  updateHeading();
  if(!detail&&(view==='albums'||view==='collections'))$('libraryGrid').replaceChildren(element('div','empty','正在讀取…'));
  await loadTimeline();
}
async function loadTimeline() {
  const token=++requestVersion;
  loadingPage=false;
  if(view==='photos'||detail) return loadPhotoPage(false,token);
  try {
    const stats=await callApi('timeline',{limit:1});
    if(token!==requestVersion)return;
    updateStats(stats);
    await catalog();
    if(token!==requestVersion)return;
    updateHeading();
    if(view==='map') await loadMap(token);
    else renderLibrary();
  } catch(e){if(token===requestVersion)message(e.message,true);}
}
async function loadPhotoPage(append=false,token=++requestVersion) {
  loadingPage=true; $('loadMore').disabled=true;
  if(!append) {
    resetPreviewJobs();
    pageOffset=0; pageTotal=0; flatList=[]; daySections=[];
    $('timeline').replaceChildren(element('div','empty','正在讀取照片…')); show('moreWrap',false); show('scrubber',false); show('stickyDate',false);
  }
  try {
    const data=await callApi('timeline',{...scopeParams(),month:$('monthFilter').value,q:searchTerm,limit:PAGE_SIZE,offset:pageOffset});
    if(token!==requestVersion)return;
    updateStats(data);
    const oldMonth=$('monthFilter').value;
    $('monthFilter').replaceChildren(new Option('所有月份',''));
    for(const m of data.months) $('monthFilter').append(new Option(m.year_month+'（'+m.cnt+'）',m.year_month));
    if([...$('monthFilter').options].some(o=>o.value===oldMonth))$('monthFilter').value=oldMonth;
    if(!append)$('timeline').replaceChildren();
    for(const [day,items] of Object.entries(data.days||{})) {
      let sec=daySections.find(s=>s.day===day)?.el;
      if(!sec) {
        sec=element('section','day-group');sec.dataset.day=day;sec.dataset.ym=day.slice(0,7);
        const title=element('h3','day-title',fmtDayLabel(day)),count=element('small','day-count','0 項');
        const dayBtn=element('button','text-btn day-select hidden','選取本日已載入');dayBtn.type='button';
        dayBtn.onclick=()=>{const ids=[...sec.querySelectorAll('.tile')].map(t=>t.dataset.id); const all=ids.every(id=>selected.has(id)); for(const id of ids){if(all)selected.delete(id);else if(selected.size<5000)selected.add(id);}repaintSelection();};
        title.append(count,dayBtn);sec.append(title,element('div','grid'));$('timeline').append(sec);
        daySections.push({day,ym:day.slice(0,7),el:sec});
      }
      const grid=sec.querySelector('.grid');
      for(const item of items) { const idx=flatList.length; flatList.push(item);grid.append(tileFor(item,()=>openLightbox(idx),true)); }
      sec.querySelector('.day-count').textContent=grid.children.length+' 項';
    }
    pageTotal=data.total; pageOffset=data.next_offset;
    if(!flatList.length) $('timeline').replaceChildren(element('div','empty',detail?'這個相簿目前沒有符合條件的照片。':(searchTerm||oldMonth?'沒有符合條件的照片。':'還沒有照片。點選右上方上傳開始收藏。')));
    show('stickyDate',!!flatList.length);buildScrubber(daySections); updateStickyDate();
    show('moreWrap',pageTotal>0);show('loadMore',pageOffset<pageTotal);
    put('pageInfo','已顯示 '+flatList.length+' / '+pageTotal+' 項');
    if(detail?.kind==='albums'||view==='photos') put('viewSubtitle',pageTotal+' 項照片與影片');
    repaintSelection();
  } catch(e) {
    if(token===requestVersion) { message(e.message,true); if(!append)$('timeline').replaceChildren(element('div','empty','讀取失敗，請重新整理。')); }
  } finally { if(token===requestVersion){loadingPage=false;$('loadMore').disabled=false;} }
}
function renderLibrary() {
  resetPreviewJobs();
  const grid=$('libraryGrid');grid.replaceChildren();
  const items=view==='albums'?albums:collections;
  if(!items.length){grid.append(element('div','empty',view==='albums'?'還沒有相簿，可以建立空相簿，或選取照片後建立。':'還沒有相簿集。建立相簿集並勾選想收錄的相簿。'));return;}
  for(const item of items) {
    const card=element('button','album-card');card.type='button';
    const cover=element('span','album-cover');
    const placeholder=()=>cover.replaceChildren(element('span','cover-placeholder',view==='albums'?'▧':'▤'));
    if(item.cover_id)attachPreview(cover,item.cover_id,'',view==='albums'?'▧':'▤','cover-placeholder');else placeholder();
    const info=element('span','album-info');info.append(element('span','album-name',item.title),element('span','album-count',(view==='collections'?item.album_count+' 本相簿 · ':'')+item.item_count+' 項'));
    card.append(cover,info);const kind=view;card.onclick=()=>changeView(kind,{...item,kind});grid.append(card);
  }
}
function beginDialog(title, name, submit, nameVisible=true) {
  dialogOpen=true;dialogSubmit=submit;albumDialogBusy=false;put('organizeTitle',title); put('organizeError','');
  $('organizeOptions').before($('organizeNameWrap')); show('organizeNameWrap',nameVisible);$('organizeName').value=name||'';$('organizeName').required=nameVisible;
  $('organizeOptions').replaceChildren(); $('organizeSave').disabled=false;show('organizeModal',true);
  if(nameVisible)$('organizeName').focus();
}
function closeDialog(force=false){if(albumDialogBusy&&force!==true)return;dialogOpen=false;dialogSubmit=null;show('organizeModal',false);}
function optionRow(type, name, val, label, checked=false, count) {
  const row=element('label','member-choice');const input=element('input');input.type=type;input.name=name;input.value=val;input.checked=checked;
  row.append(input,element('span','',label));if(count!==undefined)row.append(element('small','',count)); return row;
}
async function showEditDialog(kind,item=null) {
  try { await catalog(); } catch(e) {message(e.message,true);return;}
  const isAlbum=kind==='albums'; const current=item&&(isAlbum?albums:collections).find(x=>x.id===item.id);
  if(item&&!current){message('找不到該項目，可能已被刪除。',true);return;}
  beginDialog((item?'編輯':'建立')+(isAlbum?'相簿':'相簿集'),current?.title||'',async()=>{
    const title=$('organizeName').value.trim();if(!title)throw new Error('請輸入名稱。');
    const payload={title};if(current)payload.id=current.id;
    if(!isAlbum)payload.album_ids=[...$('organizeOptions').querySelectorAll('input:checked')].map(x=>x.value);
    await callApi(isAlbum?'save_album':'save_collection',{},payload);
    closeDialog(true); if(detail&&current?.id===detail.id){detail.title=title;if(!isAlbum)detail.album_ids=payload.album_ids;updateHeading();}
    await loadTimeline();message('已儲存。');
  });
  if(!isAlbum) {
    const list=element('div','member-list');
    list.append(...albums.map(a=>optionRow('checkbox','albumMembers',a.id,a.title,!!current?.album_ids?.includes(a.id),a.item_count+' 項')));
    if(!albums.length) list.append(element('p','', '目前沒有相簿，請先建立相簿。'));
    $('organizeOptions').append(element('div','meta-label','選擇要收錄的相簿'),list);
  }
}
async function addDialog(ids) {
  if(!ids.length)return;
  try { await catalog(); } catch(e){message(e.message,true);return;}
  const list=element('div','member-list');
  beginDialog('加入相簿（'+ids.length+' 項）','',async()=>{
    const checked=list.querySelector('input:checked')?.value;
    if(!checked)throw new Error('請選擇相簿。');
    if(checked==='new'){
      const title=$('organizeName').value.trim();if(!title)throw new Error('請輸入相簿名稱。');
      await callApi('save_album',{},{title,asset_ids:ids});
    }else await callApi('album_items',{},{id:checked,asset_ids:ids,mode:'add'});
    closeDialog(true);resetSelection();preferredAlbum='';message('已加入相簿。');
    if(currentIndex<0&&detail)await loadTimeline();
    if(currentIndex>=0){put('noteStatus','已加入相簿');}
  },false);
  list.append(optionRow('radio','targetAlbum','new','建立新相簿',!albums.some(a=>a.id===preferredAlbum)));
  for(const a of albums)list.append(optionRow('radio','targetAlbum',a.id,a.title,a.id===preferredAlbum,a.item_count+' 項'));
  $('organizeOptions').append(list);
  // 新建相簿名稱放在選單下方
  $('organizeOptions').after($('organizeNameWrap'));
  const sync=()=>{const creating=list.querySelector('input:checked')?.value==='new'; show('organizeNameWrap',creating);$('organizeName').required=creating;};
  list.onchange=sync;sync();
}
async function deleteDetail() {
  if(!detail)return; const target={...detail};
  if(!confirm('確定刪除「'+target.title+'」？原始照片與影片不會被刪除。'))return;
  try{await callApi(target.kind==='albums'?'delete_album':'delete_collection',{},{id:target.id});await changeView(target.kind);message('已刪除，原始照片仍保留。');}catch(e){message(e.message,true);}
}
$('organizeForm').onsubmit=async e=>{
  e.preventDefault(); if(albumDialogBusy||!dialogSubmit)return;
  albumDialogBusy=true;$('organizeSave').disabled=true;put('organizeError','');
  try{await dialogSubmit();}catch(err){put('organizeError',err.message);}finally{albumDialogBusy=false;$('organizeSave').disabled=false;}
};
$('organizeClose').onclick=()=>closeDialog();
document.querySelectorAll('.nav-btn').forEach(b=>b.onclick=()=>changeView(b.dataset.view));
$('backView').onclick=()=>changeView(view);
$('monthFilter').onchange=()=>loadPhotoPage(false);
$('searchForm').onsubmit=e=>{e.preventDefault();searchTerm=$('searchInput').value.trim();loadPhotoPage(false);};
$('loadMore').onclick=()=>{if(!loadingPage&&pageOffset<pageTotal)loadPhotoPage(true);};
$('selectToggle').onclick=()=>{if(selecting)resetSelection();else{selecting=true;repaintSelection();}};
$('selectPage').onclick=()=>{for(const item of flatList){if(selected.size>=5000)break;selected.add(item.id);}repaintSelection();};
$('clearSelection').onclick=()=>{selected.clear();repaintSelection();};
$('cancelSelection').onclick=resetSelection;
$('addToAlbum').onclick=()=>addDialog([...selected]);
$('removeFromAlbum').onclick=async()=>{
  if(!detail||detail.kind!=='albums'||!selected.size||!confirm('將選取項目移出相簿？原始照片不會刪除。'))return;
  try{await callApi('album_items',{},{id:detail.id,asset_ids:[...selected],mode:'remove'});resetSelection();await loadTimeline();message('已移出相簿。');}catch(e){message(e.message,true);}
};
$('openUpload').onclick=()=>show('uploadPanel',true);
$('closeUpload').onclick=()=>show('uploadPanel',false);
// 手機上預設滿版看圖，只有按詳細才將同一份桌面側欄顯示為底部面板。
function setLightboxDetails(open){
  $('lightbox').classList.toggle('details-open',!!open);
  $('lbDetailsToggle').setAttribute('aria-expanded',String(!!open));
  $('lbDetailsToggle').textContent=open?'收起詳細':'詳細';
  if(open){$('photoMetaDetails').open=true;$('lbSide').scrollTop=0;}
}
$('lbDetailsToggle').onclick=()=>setLightboxDetails(!$('lightbox').classList.contains('details-open'));
$('lbDetailsClose').onclick=()=>setLightboxDetails(false);
let lightboxSwipe=null;
$('lightbox').querySelector('.lb-main').addEventListener('touchstart',e=>{
  if(window.innerWidth>820||e.touches.length!==1||e.target.closest('button,video')||$('lightbox').classList.contains('details-open')){lightboxSwipe=null;return;}
  lightboxSwipe={x:e.touches[0].clientX,y:e.touches[0].clientY,t:Date.now()};
},{passive:true});
$('lightbox').querySelector('.lb-main').addEventListener('touchmove',e=>{if(e.touches.length!==1)lightboxSwipe=null;},{passive:true});
$('lightbox').querySelector('.lb-main').addEventListener('touchend',e=>{
  if(!lightboxSwipe||e.changedTouches.length!==1)return;
  const s=lightboxSwipe;lightboxSwipe=null;
  const dx=e.changedTouches[0].clientX-s.x,dy=e.changedTouches[0].clientY-s.y;
  if(Date.now()-s.t<1000&&Math.abs(dx)>65&&Math.abs(dx)>Math.abs(dy)*1.5)
    openLightbox(currentIndex+(dx<0?1:-1));
},{passive:true});
$('lightbox').querySelector('.lb-main').addEventListener('touchcancel',()=>{lightboxSwipe=null;},{passive:true});

function gpsSourceLabel(source,lat,lon){
  const labels={'embedded-exif':'NAS 影像 EXIF 已入庫','original-video':'原始影片 GPS 獨立入庫','original-exif':'原始照片 EXIF 獨立入庫','original-xmp':'原始照片 XMP 獨立入庫','original':'原始照片座標入庫','stored-exif':'重新讀取 NAS 檔案 EXIF','repaired-original':'從原始照片補登','manual':'手動指定','removed':'使用者已移除定位','missing':'選取檔案未找到 GPS（Android Chrome 可能遮蔽）','invalid':'來源 GPS 不完整或無效','zero':'來源 GPS 全零（可能遭 Android 遮蔽）','unreadable':'來源 GPS 無法讀取','unknown':'未確認來源 GPS'};
  if(source&&labels[source])return labels[source];
  return lat!=null&&lon!=null?'舊版 GPS 索引':'舊版檔案未索引，可嘗試重讀或從原始檔補登';
}
function updateGpsDetails(lat,lon,source){
  $('photoLat').value=lat??'';$('photoLon').value=lon??'';
  for(const [name,text] of [['GPS 座標',lat!=null&&lon!=null?lat+', '+lon:'未記錄'],['GPS 狀態',gpsSourceLabel(source,lat,lon)]]){
    const label=[...$('lbMeta').querySelectorAll('.meta-label')].find(el=>el.textContent===name);
    if(label&&label.nextElementSibling)label.nextElementSibling.textContent=text;
    else $('lbMeta').append(element('span','meta-label',name),element('span','meta-val',text));
  }
}
async function singleGpsFile(file){
  if(!file)throw new Error('請選擇照片。');
  if(!isZipFile(file))return file;
  const entries=(await readZipMedia(file)).filter(x=>/\.(jpe?g|png|webp|gif)$/i.test(x.name));
  if(entries.length!==1)throw new Error('定位檢查／單張補登請選擇只含一張照片的 ZIP。');
  return entries[0].getFile();
}
$('pickOriginal').onclick=()=>fileInput.click();
$('pickGallery').onclick=()=>$('galleryInput').click();
$('galleryInput').onchange=e=>{const files=Array.from(e.target.files);e.target.value='';handleFiles(files);};
$('inspectGps').onclick=()=>$('gpsInspectInput').click();
$('gpsInspectInput').onchange=async e=>{
  const f=e.target.files[0];e.target.value='';if(!f)return;
  put('gpsInspectStatus','正在本機檢查（不會上傳照片）…');
  try{const original=await singleGpsFile(f),info=await inspectFileGps(original);
    put('gpsInspectStatus',original.name+'：'+gpsInputLabel(info.status)+(info.gps?'（'+info.gps.lat+', '+info.gps.lon+'）':'。請改從檔案管理員選擇原始檔，或用 ZIP 匯入。'));
  }catch(err){put('gpsInspectStatus',err.message);}
};
$('rescanPhotoGps').onclick=async()=>{
  if(!noteReady||editorBusy)return;
  editorBusy=true;$('rescanPhotoGps').disabled=true;put('locationStatus','正在讀取 NAS 已存檔案…');
  try{
    const r=await callApi('rescan_gps',{},{id:photoEditId});
    updateGpsDetails(r.lat,r.lon,r.source);if(r.updated)locationChanged=true;
    put('locationStatus',r.updated?'成功從 NAS 原檔補登 GPS':r.source==='removed'?'此照片定位曾手動移除，未自動復原。':r.lat!=null&&r.lon!=null?'已有位置，未覆蓋。':'NAS 已存檔案沒有可讀 GPS，請選擇原始照片或 ZIP 補登。');
  }catch(e){put('locationStatus',e.message);}finally{editorBusy=false;$('rescanPhotoGps').disabled=false;}
};
$('supplementPhotoGps').onclick=()=>{if(noteReady&&!editorBusy)$('supplementGpsInput').click();};
$('supplementGpsInput').onchange=async e=>{
  const f=e.target.files[0];e.target.value='';const id=photoEditId;if(!f||!noteReady||editorBusy)return;
  editorBusy=true;$('supplementPhotoGps').disabled=true;put('locationStatus','正在本機讀取來源檔…');
  try{
    const original=await singleGpsFile(f),info=await inspectFileGps(original);
    if(!info.gps){put('locationStatus',gpsInputLabel(info.status)+'，請使用含完整 EXIF 的原始檔／ZIP。');return;}
    if(!confirm('請確認「'+original.name+'」對應目前開啟的照片。將以其 GPS 座標補登／更新位置，不會重新上傳照片。'))return;
    if(photoEditId!==id)return;
    const r=await callApi('save_location',{},{id,lat:info.gps.lat,lon:info.gps.lon,source:'original-file'});
    if(photoEditId===id){updateGpsDetails(r.lat,r.lon,r.source);locationChanged=true;put('locationStatus','原始照片 GPS 已補登入庫');}
  }catch(e){put('locationStatus',e.message);}finally{editorBusy=false;$('supplementPhotoGps').disabled=false;}
};
$('rescanAllGps').onclick=async()=>{
  if(!confirm('掃描帳號中缺少定位的舊照片，只讀取 NAS 已存 EXIF，不會覆蓋已有座標。新版手動移除的位置會略過；舊版未記錄移除狀態，若有意移除的位置仍可能補回。繼續？'))return;
  const b=$('rescanAllGps');b.disabled=true;let after='',checked=0,updated=0;
  try{
    while(true){
      const r=await callApi('rescan_gps',{},{after});checked+=r.checked;updated+=r.updated;
      b.textContent='掃描中 '+checked+' / 補登 '+updated;
      if(r.done)break;
      if(r.next===after)throw new Error('掃描游標沒有前進。');after=r.next;
    }
    if(view==='map')await loadTimeline();
    message('已掃描 '+checked+' 張，補登 '+updated+' 張。其餘若原檔曾被手機遮蔽，請從原始檔或 ZIP 補登。');
  }catch(e){message('掃描已停止：'+e.message,true);}finally{b.disabled=false;b.textContent='補登既有 GPS';}
};

$('uploadZone').onkeydown=e=>{if(e.target===$('uploadZone')&&(e.key==='Enter'||e.key===' ')){e.preventDefault();fileInput.click();}};
let uploading=false;
const originalHandleFiles=handleFiles;
handleFiles=async files=>{if(uploading){message('目前有上傳工作正在進行。',true);return;}uploading=true;$('logoutBtn').disabled=true;try{await originalHandleFiles(files);}finally{uploading=false;$('logoutBtn').disabled=false;}};

// 照片備註和座標（SQLite 中編輯，不改動原始檔）
function canLeaveNote(){if(editorBusy)return false; return !noteReady||$('photoNote').value===savedNote||confirm('備註尚未儲存，確定放棄變更？');}
function startPhotoEditor(item){
  photoEditId=item.id;noteReady=false; savedNote='';$('photoNote').value='';$('photoNote').disabled=true;$('saveNote').disabled=true;put('noteStatus','讀取中…');
  $('photoLat').value='';$('photoLon').value='';$('locationDetails').open=false;
  $('saveLocation').disabled=true;$('clearLocation').disabled=true;$('rescanPhotoGps').disabled=true;$('supplementPhotoGps').disabled=true;put('locationStatus','');
}
function populatePhotoEditor(a){
  if(photoEditId!==a.id)return;
  savedNote=a.note||'';$('photoNote').value=savedNote;$('photoNote').disabled=false;noteReady=true;$('saveNote').disabled=true;put('noteStatus',savedNote?'已儲存':'');
  $('photoLat').value=a.gps_lat??'';$('photoLon').value=a.gps_lon??'';$('saveLocation').disabled=false;$('clearLocation').disabled=false;$('rescanPhotoGps').disabled=false;$('supplementPhotoGps').disabled=false;
}
$('photoNote').oninput=()=>{const dirty=$('photoNote').value!==savedNote;$('saveNote').disabled=!dirty||editorBusy;put('noteStatus',dirty?'尚未儲存':'已儲存');};
$('saveNote').onclick=async()=>{
  if(!noteReady||editorBusy)return;editorBusy=true;$('saveNote').disabled=true;$('photoNote').disabled=true;
  const id=photoEditId,note=$('photoNote').value;
  try{const data=await callApi('save_note',{},{id,note});savedNote=data.note;put('noteStatus','已儲存');
    const item=flatList.find(i=>i.id===id);if(item)item.has_note=note?1:0;
    document.querySelectorAll('.tile').forEach(t=>{if(t.dataset.id!==id)return;t.querySelector('.note-badge')?.remove();if(note)t.append(element('span','note-badge','備註'));});
  }catch(e){put('noteStatus',e.message);}finally{editorBusy=false;$('photoNote').disabled=false;$('saveNote').disabled=$('photoNote').value===savedNote;}
};
async function savePhotoLocation(remove=false){
  if(!noteReady||editorBusy)return;
  if(remove&&!confirm('確定移除此照片在相簿中的位置標記？不會修改原始檔的 EXIF。'))return;
  const a=$('photoLat').value,b=$('photoLon').value;
  if(!remove&&(!a||!b||!$('photoLat').checkValidity()||!$('photoLon').checkValidity())){put('locationStatus','請輸入有效的緯度及經度。');return;}
  editorBusy=true;$('saveLocation').disabled=true;$('clearLocation').disabled=true;
  try{const data=await callApi('save_location',{},{id:photoEditId,lat:remove?null:Number(a),lon:remove?null:Number(b)});$('photoLat').value=data.lat??'';$('photoLon').value=data.lon??'';locationChanged=true;put('locationStatus',remove?'已移除位置':'位置已儲存');
    updateGpsDetails(data.lat,data.lon,data.source);
  }catch(e){put('locationStatus',e.message);}finally{editorBusy=false;$('saveLocation').disabled=false;$('clearLocation').disabled=false;}
}
$('saveLocation').onclick=()=>savePhotoLocation(false);
$('clearLocation').onclick=()=>savePhotoLocation(true);
$('lbAddAlbum').onclick=()=>{if(photoEditId)addDialog([photoEditId]);};
function afterPhotoClose(){photoEditId=null;noteReady=false;if(pendingRefresh||(locationChanged&&view==='map'))loadTimeline();pendingRefresh=false;locationChanged=false;}

// 地圖：Leaflet 隨附本機檔案。群組採用目前縮放層級的像素網格，無需額外伺服器運算。
const safeLat=n=>Math.max(-85.05112878,Math.min(85.05112878,Number(n)));
function point(a){return L.latLng(safeLat(a.gps_lat),Number(a.gps_lon));}
function ensureMap(){
  if(map)return;
  if(typeof L==='undefined')throw new Error('地圖程式未載入，請確認 vendor/leaflet 資料夾完整。');
  map=L.map('photoMap',{minZoom:2,maxZoom:19,maxBounds:[[-85.05,-180],[85.05,180]],maxBoundsViscosity:0.8}).setView([23.7,120.9],7);
  markers=L.layerGroup().addTo(map);
  basemap=L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,maxNativeZoom:19,noWrap:true,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'});
  basemap.on('tileerror',()=>{if(++mapLayerErrors>=2)show('tileNotice',true);});
  basemap.on('tileload',()=>{mapLayerErrors=0;show('tileNotice',false);});
  map.on('moveend zoomend',renderMarkers);
  if($('mapTiles').checked)basemap.addTo(map);
}
function setMapFilter(){
  const prev=mapScope;$('mapFilter').replaceChildren(new Option('全部照片',''));
  const ag=element('optgroup');ag.label='相簿';for(const a of albums)ag.append(new Option(a.title,'a:'+a.id));$('mapFilter').append(ag);
  const cg=element('optgroup');cg.label='相簿集';for(const c of collections)cg.append(new Option(c.title,'c:'+c.id));$('mapFilter').append(cg);
  mapScope=[...$('mapFilter').options].some(o=>o.value===prev)?prev:'';$('mapFilter').value=mapScope;
}
async function loadMap(token=++requestVersion){
  if(token!==requestVersion||view!=='map')return;
  setMapFilter();ensureMap();
  const [kind,id]=mapScope.split(':');
  const data=await callApi('map_assets',kind?{[kind==='a'?'album':'collection']:id}:{});
  if(token!==requestVersion||view!=='map')return;
  mapItems=data.items;put('mapStats',data.located+' 項有位置 · '+(data.total-data.located)+' 項未標記');
  resetPreviewJobs();mapGroup=[];flatList=[];put('groupTitle','照片群組');put('groupSummary','');show('zoomGroup',false);
  $('groupGrid').replaceChildren(element('div','empty',mapItems.length?'點選地圖上的數字群組查看照片。':'目前沒有位置資料。可按「補登既有 GPS」重讀 NAS 檔案，或在照片詳細資料從原始檔／ZIP 補登。'));
  requestAnimationFrame(()=>{if(view==='map'&&token===requestVersion){map.invalidateSize();fitMap();renderMarkers();}});
}
function fitMap(){
  if(!map)return;
  if(!mapItems.length){map.setView([23.7,120.9],7);return;}
  if(mapItems.length===1){map.setView(point(mapItems[0]),14);return;}
  map.fitBounds(L.latLngBounds(mapItems.map(point)),{padding:[36,36],maxZoom:14});
}
function renderMarkers(){
  if(!map||view!=='map')return;
  markers.clearLayers();const bounds=map.getBounds().pad(.2), zoom=map.getZoom(), bins=new Map(), gridSize=72;
  for(const a of mapItems){
    const ll=point(a);if(!bounds.contains(ll))continue;
    const p=map.project(ll,zoom), key=Math.floor(p.x/gridSize)+':'+Math.floor(p.y/gridSize);
    if(!bins.has(key))bins.set(key,{items:[],x:0,y:0});
    const bin=bins.get(key);bin.items.push(a);bin.x+=p.x;bin.y+=p.y;
  }
  for(const bin of bins.values()){
    const count=bin.items.length;
    const size=count>99?48:count>9?42:34;
    const icon=L.divIcon({className:'map-pin',html:String(count),iconSize:[size,size],iconAnchor:[size/2,size/2]});
    const marker=L.marker(map.unproject([bin.x/count,bin.y/count],zoom),{icon,title:count+' 項照片',alt:count+' 項照片'}).addTo(markers);
    marker.on('click',()=>{document.querySelectorAll('.map-pin.pin-active').forEach(el=>el.classList.remove('pin-active'));marker.getElement()?.classList.add('pin-active');showMapGroup(bin.items);});
  }
}
function showMapGroup(items){
  resetPreviewJobs();mapGroup=items;flatList=items;put('groupTitle',items.length+' 項照片');show('zoomGroup',items.length>1);
  const center=items.reduce((p,a)=>[p[0]+Number(a.gps_lat),p[1]+Number(a.gps_lon)],[0,0]).map(v=>(v/items.length).toFixed(4));
  put('groupSummary','群組中心：約 '+center.join(', '));
  const box=$('groupGrid');box.replaceChildren();
  const grid=element('div','grid');box.append(grid);
  let rendered=0;const more=button('載入更多','btn-ghost btn-sm',()=>append());
  function append(){const end=Math.min(rendered+120,items.length);for(let i=rendered;i<end;i++)grid.append(tileFor(items[i],()=>openLightbox(i)));rendered=end;more.classList.toggle('hidden',rendered>=items.length);}
  append();box.append(more);
  if(window.innerWidth<=640)$('groupTitle').scrollIntoView({block:'nearest',behavior:'smooth'});
}
$('fitMap').onclick=fitMap;
$('zoomGroup').onclick=()=>{if(mapGroup.length){map.fitBounds(L.latLngBounds(mapGroup.map(point)),{padding:[40,40],maxZoom:19});}};
$('mapFilter').onchange=async()=>{mapScope=$('mapFilter').value;try{await loadMap();}catch(e){message(e.message,true);}};
$('mapTiles').onchange=()=>{if(!map)return;if($('mapTiles').checked){mapLayerErrors=0;basemap.addTo(map);}else{map.removeLayer(basemap);show('tileNotice',false);}};
function resetAlbumApp(){
  ++requestVersion;resetPreviewJobs();view='photos';detail=null;flatList=[];daySections=[];albums=[];collections=[];selected.clear();selecting=false;
  mapItems=[];mapGroup=[];mapScope='';markers?.clearLayers();$('timeline').replaceChildren();$('groupGrid').replaceChildren();$('libraryGrid').replaceChildren();$('searchInput').value='';$('monthFilter').value='';searchTerm='';show('uploadProgress',false);message('');updateHeading();
}
document.addEventListener('keydown',e=>{if(e.key!=='Escape')return;if(dialogOpen){e.stopImmediatePropagation();closeDialog();}else if(!$('uploadPanel').classList.contains('hidden'))show('uploadPanel',false);},true);
boot().catch(e=>{show('authView',true);put('authErr','無法連線後端：'+e.message);});
