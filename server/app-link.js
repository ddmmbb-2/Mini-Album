'use strict';
(()=>{
 const el=id=>document.getElementById(id);
 const params=new URLSearchParams(location.hash.slice(1));
 const pair=params.get('pair'),ticket=params.get('login');
 history.replaceState(null,'',location.pathname);
 async function call(action,body){
   const r=await fetch('api.php?action='+action,{method:body===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',headers:body===undefined?{}:{'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body)});
   const j=await r.json();if(!r.ok||!j.ok)throw new Error(j.error||'連線失敗');return j;
 }
 function error(e){el('error').textContent=e.message||'連線失敗';}
 function loginForm(){el('approve').hidden=true;el('login').hidden=false;el('status').textContent='請登入網頁帳號以核准手機裝置。';}
 async function check(){
   const auth=await call('auth_status');
   if(!auth.logged_in||auth.device_session){loginForm();return;}
   const p=await call('sync_pair_info',{id:pair});
   el('account').textContent=p.username;el('device').textContent=p.name;el('code').textContent=p.code;
   el('login').hidden=true;el('approve').hidden=false;el('status').textContent='請確認這是你正在配對的手機。';
 }
 el('login').onsubmit=async e=>{
   e.preventDefault();const b=el('login').querySelector('button');b.disabled=true;el('error').textContent='';
   try{await call('login',{username:el('username').value,password:el('password').value});el('password').value='';await check();}
   catch(e){el('password').value='';error(e);}finally{b.disabled=false;}
 };
 el('switchAccount').onclick=loginForm;
 el('allow').onclick=async()=>{
   el('allow').disabled=true;el('error').textContent='';
   try{await call('sync_pair_approve',{id:pair});el('approve').hidden=true;el('title').textContent='裝置已允許';el('status').textContent='請切回 Mini Album Sync APP，即可完成配對。';el('home').hidden=false;}
   catch(e){error(e);el('allow').disabled=false;}
 };
 (async()=>{try{
   if(ticket&&/^[a-f0-9]{64}$/.test(ticket)){
     await call('sync_web_login',{ticket});location.replace('./');return;
   }
   if(pair&&/^[a-f0-9-]{36}$/.test(pair)){el('title').textContent='允許手機裝置';await check();return;}
   throw new Error('連線已失效，請由 APP 重新開啟。');
 }catch(e){el('status').textContent='無法完成連線';error(e);el('home').hidden=false;}})();
})();
