'use strict';
(()=>{
 const el=id=>document.getElementById(id),wrap=el('syncTokenWrap'),token=el('syncToken'),error=el('syncDeviceError');
 let busy=false, generation=0;
 const clear=()=>{token.value='';wrap.classList.add('hidden');};
 async function refresh(gen=generation){
  const r=await callApi('sync_devices');if(gen!==generation)return;
  const list=el('syncDeviceList');list.replaceChildren();
  if(!r.devices.length){const p=document.createElement('p');p.className='sync-hint';p.textContent='尚未建立同步裝置';list.append(p);}
  for(const d of r.devices){
   const row=document.createElement('div');row.className='sync-device-row';
   const info=document.createElement('div'),name=document.createElement('strong'),last=document.createElement('small');
   name.textContent=d.name; last.textContent=d.last_used_at?'最後連線：'+new Date(d.last_used_at).toLocaleString():'尚未連線';last.textContent += Number(d.web_login)===1?' · 可開啟網頁相簿':' · 僅上傳';
   info.append(name,last);const b=document.createElement('button');b.type='button';b.className='btn btn-ghost btn-sm';b.textContent='撤銷';
   b.onclick=async()=>{if(!confirm('撤銷此裝置的上傳及網頁登入權限？'))return;b.disabled=true;try{await callApi('sync_device_revoke',{},{id:d.id});clear();await refresh(gen);}catch(e){error.textContent=e.message;}finally{b.disabled=false;}};
   row.append(info,b);list.append(row);
  }
 }
 el('syncDevicesBtn').onclick=async()=>{generation++;clear();error.textContent='';el('syncDevicesModal').classList.remove('hidden');try{await refresh();}catch(e){error.textContent=e.message;}};
 el('syncDevicesClose').onclick=()=>{generation++;clear();el('syncDevicesModal').classList.add('hidden');};
 el('syncDeviceForm').onsubmit=async e=>{e.preventDefault();if(busy)return;busy=true;const gen=generation;el('syncDeviceCreate').disabled=true;error.textContent='';clear();
  try{const r=await callApi('sync_device_create',{},{name:el('syncDeviceName').value});if(gen!==generation)return;token.value=r.token;wrap.classList.remove('hidden');el('syncDeviceName').value='';await refresh(gen);}catch(e){error.textContent=e.message;}finally{busy=false;el('syncDeviceCreate').disabled=false;}
 };
 el('syncTokenCopy').onclick=async()=>{try{await navigator.clipboard.writeText(token.value);error.textContent='已複製授權碼';}catch(_){token.select();error.textContent='請長按並複製授權碼';}};
})();
