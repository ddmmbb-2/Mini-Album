'use strict';
// ZIP 只在使用者裝置上解壓。以中央目錄及 Blob.slice 逐檔讀取，不解壓路徑至 NAS。
const ZIP_MAX_FILE = 100 * 1024 * 1024;
const ZIP_MAX_TOTAL = 2 * 1024 * 1024 * 1024;
const ZIP_MAX_ARCHIVE = 512 * 1024 * 1024;
const ZIP_MAX_ENTRIES = 2000;
const ZIP_TYPES={jpg:'image/jpeg',jpeg:'image/jpeg',png:'image/png',webp:'image/webp',gif:'image/gif',mp4:'video/mp4',mov:'video/quicktime',m4v:'video/mp4',mkv:'video/x-matroska',webm:'video/webm',avi:'video/x-msvideo','3gp':'video/3gpp'};
const ZIP_CRC_TABLE=Uint32Array.from({length:256},(_,i)=>{let c=i;for(let j=0;j<8;j++)c=(c&1)?0xedb88320^(c>>>1):c>>>1;return c>>>0;});
const zipCrcChunk=(crc,chunk)=>{for(const n of chunk)crc=ZIP_CRC_TABLE[(crc^n)&255]^(crc>>>8);return crc>>>0;};
const isZipFile=f=>/\.zip$/i.test(f.name)||['application/zip','application/x-zip-compressed'].includes(f.type);
const isMediaFile=f=>/^(image|video)\//i.test(f.type)||/\.(jpe?g|png|webp|gif|mp4|mov|m4v|mkv|webm|avi|3gp)$/i.test(f.name);
async function blobView(blob,start,end){return new DataView(await blob.slice(start,end).arrayBuffer());}
function zipTime(date,time){
  const year=1980+(date>>>9),month=(date>>>5)&15,day=date&31;
  if(month<1||month>12||day<1||day>31)return Date.now();
  const ms=new Date(year,month-1,day,time>>>11,(time>>>5)&63,(time&31)*2).getTime();
  return Number.isFinite(ms)?ms:Date.now();
}
async function readZipMedia(file){
  if(file.size<22||file.size>ZIP_MAX_ARCHIVE)throw new Error('ZIP 大小需在 512 MB 以內，建議拆成數批。');
  const tailStart=Math.max(0,file.size-65557),tail=await blobView(file,tailStart,file.size);let e=-1;
  for(let p=tail.byteLength-22;p>=0;p--)if(tail.getUint32(p,true)===0x06054b50&&p+22+tail.getUint16(p+20,true)===tail.byteLength){e=p;break;}
  if(e<0)throw new Error('無法辨識 ZIP 結構。');
  const disk=tail.getUint16(e+4,true),cdDisk=tail.getUint16(e+6,true),diskCount=tail.getUint16(e+8,true),count=tail.getUint16(e+10,true),cdSize=tail.getUint32(e+12,true),cdOffset=tail.getUint32(e+16,true);
  if(disk||cdDisk||diskCount!==count||count===65535||cdOffset===0xffffffff||cdSize===0xffffffff)throw new Error('不支援分卷或 ZIP64 壓縮檔。');
  if(count>ZIP_MAX_ENTRIES||cdSize>16*1024*1024||cdOffset+cdSize>tailStart+e)throw new Error('ZIP 項目過多或目錄異常。');
  const cd=await blobView(file,cdOffset,cdOffset+cdSize);let p=0,total=0;
  const entries=[],decoder=new TextDecoder('utf-8');
  for(let i=0;i<count;i++){
    if(p+46>cd.byteLength||cd.getUint32(p,true)!==0x02014b50)throw new Error('ZIP 中央目錄損壞。');
    const flags=cd.getUint16(p+8,true),method=cd.getUint16(p+10,true),time=cd.getUint16(p+12,true),date=cd.getUint16(p+14,true);
    const crc=cd.getUint32(p+16,true),packed=cd.getUint32(p+20,true),size=cd.getUint32(p+24,true),nl=cd.getUint16(p+28,true),xl=cd.getUint16(p+30,true),cl=cd.getUint16(p+32,true);
    const diskNum=cd.getUint16(p+34,true),localOffset=cd.getUint32(p+42,true),end=p+46+nl+xl+cl;
    if(end>cd.byteLength||diskNum||[packed,size,localOffset].includes(0xffffffff))throw new Error('ZIP64 或異常的壓縮資料。');
    const fullName=decoder.decode(new Uint8Array(cd.buffer,cd.byteOffset+p+46,nl));p=end;
    if(/[\\\/]$/.test(fullName)||fullName.startsWith('__MACOSX/')||fullName.includes('\u0000'))continue;
    const name=fullName.split(/[\\/]/).pop(),ext=name?.split('.').pop()?.toLowerCase(),type=ZIP_TYPES[ext];
    if(!name||!type||name.startsWith('._'))continue;
    if(flags&1)throw new Error('不支援加密 ZIP。');
    if(method!==0&&method!==8)throw new Error('不支援此 ZIP 壓縮方式（僅支援 Store／Deflate）。');
    if(size<1||size>ZIP_MAX_FILE||packed>ZIP_MAX_ARCHIVE)throw new Error('ZIP 內單檔需在 100 MB 以內。');
    total+=size;if(total>ZIP_MAX_TOTAL)throw new Error('ZIP 內可匯入媒體總大小超過 2 GB。');
    entries.push({name,type,size,packed,crc,method,flags,localOffset,lastModified:zipTime(date,time),file,cdOffset});
  }
  return entries.map(entry=>({name:entry.name,zip:true,getFile:()=>extractZipMedia(entry)}));
}
async function extractZipMedia(e){
  if(e.localOffset+30>e.cdOffset)throw new Error('ZIP 檔頭異常。');
  const h=await blobView(e.file,e.localOffset,e.localOffset+30);
  if(h.getUint32(0,true)!==0x04034b50||h.getUint16(8,true)!==e.method||(h.getUint16(6,true)&1))throw new Error('ZIP 檔頭不符。');
  const start=e.localOffset+30+h.getUint16(26,true)+h.getUint16(28,true),end=start+e.packed;
  if(end>e.cdOffset||(e.method===0&&e.packed!==e.size))throw new Error('ZIP 檔案長度異常。');
  let stream=e.file.slice(start,end).stream();
  if(e.method===8){
    try{stream=stream.pipeThrough(new DecompressionStream('deflate-raw'));}
    catch(_){throw new Error('此瀏覽器不支援 ZIP 解壓，請更新 Chrome 或使用檔案管理員解壓後選取。');}
  }
  const reader=stream.getReader(),chunks=[];let n=0,crc=0xffffffff;
  try{
    while(true){const {done,value}=await reader.read();if(done)break;n+=value.byteLength;
      if(n>e.size||n>ZIP_MAX_FILE){await reader.cancel();throw new Error('ZIP 解壓後長度超限。');}
      crc=zipCrcChunk(crc,value);chunks.push(value);
    }
  }finally{reader.releaseLock();}
  if(n!==e.size||((crc^0xffffffff)>>>0)!==e.crc)throw new Error('ZIP 完整性檢查失敗。');
  return new File(chunks,e.name,{type:e.type,lastModified:e.lastModified});
}
async function prepareUploadItems(list){
  const items=[],errors=[];
  for(const f of Array.from(list)){
    if(isZipFile(f)){
      try{const entries=await readZipMedia(f);if(entries.length)items.push(...entries);else errors.push(f.name+'：ZIP 內沒有支援的照片或影片。');}
      catch(e){errors.push(f.name+'：'+e.message);}
    }else if(isMediaFile(f))items.push({name:f.name,zip:false,getFile:async()=>f});
    else errors.push(f.name+'：不支援的檔案格式。');
  }
  return {items,errors};
}
