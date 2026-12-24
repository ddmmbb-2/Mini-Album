"""Run privacy/auth regression checks against a temporary PHP 8.2 server/database."""
import http.client
import json
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import time
from http.cookies import SimpleCookie

with tempfile.TemporaryDirectory() as tmp:
    site=pathlib.Path(tmp)/"site"
    shutil.copytree(pathlib.Path(__file__).resolve().parents[1]/"server",site,ignore=shutil.ignore_patterns("album.sqlite*","users"))
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0))
        port=sock.getsockname()[1]
    log=pathlib.Path(tmp)/"php.log"
    with log.open("w") as f:
        proc=subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t",str(site)],stdout=f,stderr=f)
        try:
            def call(action, body=None, token=None, session=None, status=200):
                conn=http.client.HTTPConnection("127.0.0.1",port,timeout=10)
                headers={"X-Forwarded-Proto":"https"}
                if session:headers["Cookie"]="MINI_ALBUM_SESS="+session
                if token:headers["X-Mini-Album-Token"]=token
                if body is not None:headers["Content-Type"]="application/json"
                conn.request("POST" if body is not None else "GET","/api.php?action="+action,None if body is None else json.dumps(body),headers)
                res=conn.getresponse();raw=res.read()
                cookie=SimpleCookie()
                for k,v in res.getheaders():
                    if k.lower()=="set-cookie":cookie.load(v)
                conn.close()
                assert res.status==status,(action,res.status,raw[:300])
                return json.loads(raw),cookie["MINI_ALBUM_SESS"].value if "MINI_ALBUM_SESS" in cookie else session
            for _ in range(30):
                try:
                    call("health");break
                except OSError:time.sleep(.2)
            _,web=call("setup",{"username":"owner","password":"test-password"})
            legacy,_=call("sync_device_create",{"name":"migration"},session=web)
            token=legacy["token"]
            call("sync_ping",token=token)
            call("sync_web_ticket",{},token=token,status=403)
            pending,_=call("sync_pair_start",{"name":"Android test"})
            req,secret=pending["request_id"],pending["secret"]
            call("sync_ping",token=secret,status=401)
            call("sync_pair_info",{"id":req},status=401)
            p,_=call("sync_pair_status",{"id":req},token=secret)
            assert not p["approved"]
            info,_=call("sync_pair_info",{"id":req},session=web)
            assert info["username"]=="owner" and info["code"]==req[:6].upper()
            call("sync_pair_approve",{"id":req},session=web)
            call("sync_pair_approve",{"id":req},session=web,status=404)
            p,_=call("sync_pair_status",{"id":req},token=secret)
            assert p["approved"] and p["username"]=="owner"
            call("sync_ping",token=secret)
            j,_=call("sync_web_ticket",{},token=secret)
            _,app_web=call("sync_web_login",{"ticket":j["ticket"]})
            call("sync_web_login",{"ticket":j["ticket"]},status=401)
            j,_=call("auth_status",session=app_web)
            assert j["logged_in"] and j["device_session"] and j["user"]["username"]=="owner"
            call("sync_device_revoke",{"id":req},session=web)
            j,_=call("auth_status",session=app_web)
            assert not j["logged_in"]
            call("sync_ping",token=secret,status=401)
            call("sync_ping",token=token)
            print("PASS: browser approval, upload-only legacy token, single-use ticket, revocation")
        finally:
            proc.terminate();proc.wait(timeout=10)
            if proc.returncode not in (0,-15):print(log.read_text())
