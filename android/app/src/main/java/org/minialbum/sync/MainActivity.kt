package org.minialbum.sync

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.res.ColorStateList
import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.text.InputType
import android.text.TextUtils
import android.util.LruCache
import android.util.Size
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.*
import java.util.concurrent.Executors

class MainActivity:Activity() {
    private val background=Executors.newSingleThreadExecutor()
    private val thumbnails=Executors.newFixedThreadPool(2)
    private val cache=object:LruCache<String,Bitmap>(12*1024*1024){override fun sizeOf(key:String,value:Bitmap)=value.byteCount}
    private lateinit var s:Settings
    private lateinit var queue:Queue
    private lateinit var root:LinearLayout
    private lateinit var status:TextView
    private lateinit var counts:TextView
    private lateinit var connected:TextView
    private lateinit var permission:TextView
    private lateinit var folderText:TextView
    private lateinit var autoSwitch:Switch
    private lateinit var pauseSwitch:Switch
    private var updating=false
    private val handler=Handler(Looper.getMainLooper())
    private val green=Color.rgb(35,109,97);private val ink=Color.rgb(24,52,48);private val muted=Color.rgb(88,110,105)
    private val tick=object:Runnable{override fun run(){refresh();handler.postDelayed(this,1800)}}
    override fun onCreate(savedInstanceState:Bundle?){
        super.onCreate(savedInstanceState);s=Settings(this);queue=Queue(this)
        window.statusBarColor=Color.rgb(243,247,244);window.navigationBarColor=Color.rgb(243,247,244)
        val scroll=ScrollView(this).apply{isFillViewport=true;clipToPadding=false}
        root=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(18),dp(12),dp(18),dp(24))}
        scroll.addView(root);setContentView(scroll)
        scroll.setOnApplyWindowInsetsListener{v,i->v.setPadding(0,i.systemWindowInsetTop,0,i.systemWindowInsetBottom);i}
        render();Schedule.configure(this)
    }
    override fun onResume(){super.onResume();handler.removeCallbacks(tick);handler.post(tick)}
    override fun onPause(){handler.removeCallbacks(tick);super.onPause()}
    override fun onDestroy(){handler.removeCallbacks(tick);background.shutdown();thumbnails.shutdown();queue.close();super.onDestroy()}
    private fun dp(v:Int)=(v*resources.displayMetrics.density+.5f).toInt()
    private fun rounded(color:Int,r:Int=16,stroke:Int?=null)=GradientDrawable().apply{setColor(color);cornerRadius=dp(r).toFloat();if(stroke!=null)setStroke(dp(1),stroke)}
    private fun text(value:String,size:Int=14,bold:Boolean=false,color:Int=ink)=TextView(this).apply{text=value;textSize=size.toFloat();setTextColor(color);if(bold)setTypeface(typeface,Typeface.BOLD);setLineSpacing(dp(2).toFloat(),1f)}
    private fun add(parent:LinearLayout,view:View,top:Int=0,height:Int=ViewGroup.LayoutParams.WRAP_CONTENT){
        parent.addView(view,LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,height).apply{topMargin=dp(top)})
    }
    private fun card():LinearLayout=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;background=rounded(Color.WHITE,18,Color.rgb(225,234,229));setPadding(dp(16),dp(15),dp(16),dp(16));add(root,this,12)}
    private fun button(label:String,primary:Boolean=false,onClick:()->Unit)=Button(this).apply{
        text=label;isAllCaps=false;textSize=15f;minHeight=dp(48);setPadding(dp(12),dp(6),dp(12),dp(6));setTextColor(if(primary)Color.WHITE else green)
        background=rounded(if(primary)green else Color.rgb(232,242,236),12)
        setOnClickListener{onClick()}
    }
    private fun switchRow(parent:LinearLayout,label:String,description:String,value:Boolean,onChange:(Boolean)->Unit):Switch{
        val sw=Switch(this).apply{text=label;textSize=15f;setTextColor(ink);isChecked=value;setPadding(0,dp(10),0,dp(2));thumbTintList=ColorStateList.valueOf(green);setOnCheckedChangeListener{_,v->if(!updating)onChange(v)}}
        add(parent,sw,3);add(parent,text(description,12,false,muted));return sw
    }
    private fun render(){
        add(root,text("Mini Album Sync",26,true),4)
        add(root,text("手機照片備份 · 相簿瀏覽使用網頁",13,false,muted),3)
        val hero=card();status=text("尚未同步",20,true,green);add(hero,status)
        counts=text("待上傳 0　已完成 0　失敗 0",14,true);add(hero,counts,9)
        add(hero,button("選擇照片上傳",true){manual()},14,dp(48))
        add(hero,button("立即同步"){if(!ready())return@button;s.paused=false;Schedule.configure(this,true);refresh()},8,dp(48))
        add(hero,button("開啟網頁相簿"){openWeb()},8,dp(48))
        val account=card();add(account,text("NAS 連線",17,true))
        connected=text("未連線",13,false,muted);connected.setTextIsSelectable(true);add(account,connected,6)
        add(account,button("設定 NAS / 裝置授權"){pairDialog()},10,dp(48))
        add(account,button("中斷本機連線"){disconnect()},8,dp(48))
        val rights=card();add(rights,text("照片存取權限",17,true))
        permission=text("",13,false,muted);add(rights,permission,6)
        add(rights,button("授予或更新照片權限"){requestMedia()},9,dp(48))
        val settings=card();add(settings,text("自動備份",17,true))
        autoSwitch=switchRow(settings,"自動備份","背景偵測新增照片；Android 可能延後執行",s.auto){if(it)startAuto()else{s.auto=false;Schedule.configure(this);refresh()}}
        folderText=text("",13,false,muted);add(settings,folderText,8)
        add(settings,button("指定備份資料夾"){folders()},8,dp(48))
        pauseSwitch=switchRow(settings,"暫停所有上傳","保留待上傳佇列，恢復後繼續",s.paused){s.paused=it;Schedule.configure(this,!it);refresh()}
        switchRow(settings,"僅非計量 Wi-Fi","避免行動網路及有流量限制的 Wi-Fi",s.wifi){s.wifi=it;Schedule.configure(this,true)}
        switchRow(settings,"僅充電時上傳","充電條件也適用手動同步",s.charge){s.charge=it;Schedule.configure(this,true)}
        switchRow(settings,"手機壓縮照片","長邊 2048 px，GPS 獨立入庫；永不修改手機原檔",s.compress){s.compress=it}
        switchRow(settings,"包含影片","原始影片上傳，第一版不重新編碼影片",s.videos){s.videos=it;if(it&&!hasVideos(this))requestMedia()}
        val jobs=card();add(jobs,text("同步佇列",17,true))
        add(jobs,button("查看最近紀錄"){history()},9,dp(48))
        add(jobs,button("重試失敗項目"){val c=s.connection();if(c==null){toast("請先配對 NAS");return@button};queue.retry(c.scope);Schedule.configure(this,true);refresh()},8,dp(48))
        add(root,text("Mini Album Sync 0.1.0-alpha.1",12,false,muted),16)
        refresh()
    }
    private fun refresh() {
        if(!::status.isInitialized||isDestroyed)return
        val c=s.connection()
        connected.text=if(c==null)"未連線 · 請在網頁「手機同步」建立授權碼" else "${c.username}\n${c.base}"
        status.text=s.lastStatus+(if(s.paused)"（已暫停）" else "")
        val st=if(c==null)Stats(0,0,0)else queue.stats(c.scope)
        counts.text="待上傳 ${st.pending}　已完成 ${st.complete}　失敗 ${st.failed}"
        permission.text="照片："+(if(hasImages(this))"完整存取" else if(hasPartial(this))"僅選取的照片" else "未授權")+"\nGPS 原始資訊："+(if(hasGpsPermission(this))"已授權" else "未授權")+(if(s.videos)"\n影片："+(if(hasVideos(this))"已授權" else "未授權")else "")
        folderText.text=if(s.folders.isEmpty())"尚未設定備份資料夾" else "備份： "+s.folders.sorted().joinToString("、")
        updating=true;autoSwitch.isChecked=s.auto;pauseSwitch.isChecked=s.paused;updating=false
    }
    private fun toast(msg:String){Toast.makeText(this,msg,Toast.LENGTH_LONG).show()}
    private fun ready():Boolean{
        if(s.connection()==null){toast("請先設定 NAS 連線");pairDialog();return false}
        if((!hasImages(this)&&!hasPartial(this))||!hasGpsPermission(this)){toast("請允許照片與原始定位資訊存取");requestMedia();return false}
        return true
    }
    private fun requestMedia(){
        val perms=mutableListOf(Manifest.permission.ACCESS_MEDIA_LOCATION)
        if(Build.VERSION.SDK_INT>=33){perms.add(Manifest.permission.READ_MEDIA_IMAGES);if(s.videos)perms.add(Manifest.permission.READ_MEDIA_VIDEO);if(Build.VERSION.SDK_INT>=34)perms.add(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)}
        else perms.add(Manifest.permission.READ_EXTERNAL_STORAGE)
        requestPermissions(perms.toTypedArray(),45)
    }
    override fun onRequestPermissionsResult(requestCode:Int,permissions:Array<out String>,grantResults:IntArray){super.onRequestPermissionsResult(requestCode,permissions,grantResults);refresh()}
    private fun pairDialog(){
        val box=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(20),dp(12),dp(20),dp(4))}
        val base=EditText(this).apply{hint="https://nas.example.com/mini-album/";setText(s.baseHint());inputType=InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI;isSingleLine=true}
        val token=EditText(this).apply{hint="貼上網頁產生的 64 字元授權碼";inputType=InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD;isSingleLine=true}
        add(box,text("NAS 相簿網址",13,true));add(box,base);add(box,text("裝置授權碼",13,true),10);add(box,token);add(box,text("請先登入網頁，點選「手機同步」建立授權。重新配對會建立新的本機同步佇列，原本 NAS 照片不受影響。",12,false,muted),10)
        val d=AlertDialog.Builder(this).setTitle("連線 NAS").setView(box).setNegativeButton("取消",null).setPositiveButton("驗證連線",null).create()
        d.setOnShowListener{
            d.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener{
                val url=try{Settings.normalize(base.text.toString())}catch(e:Exception){base.error=e.message?:"網址無效";return@setOnClickListener}
                val code=token.text.toString().trim()
                if(!Regex("[a-f0-9]{64}").matches(code)){token.error="授權碼格式不符";return@setOnClickListener}
                val b=d.getButton(AlertDialog.BUTTON_POSITIVE);b.isEnabled=false
                background.execute{
                    try{
                        val r=Api(url,code).ping()
                        require(r.optInt("protocol")==1){"NAS 同步 API 版本不相容"}
                        runOnUiThread{if(isFinishing||isDestroyed||!d.isShowing)return@runOnUiThread
                            Schedule.cancel(this);s.save(url,code,r.getString("username"),r.getString("user_id"),r.getString("device_id"));d.dismiss();refresh();toast("NAS 已連線");if(!hasImages(this)||!hasGpsPermission(this))requestMedia()
                        }
                    }catch(e:Exception){runOnUiThread{if(d.isShowing){b.isEnabled=true;toast(if(e is ApiError)e.message?:"授權失敗" else "連線失敗：請確認網址、TLS 憑證與 NAS 版本")}}}
                }
            }
        };d.show()
    }
    private fun disconnect(){
        if(s.connection()==null)return
        AlertDialog.Builder(this).setTitle("中斷本機連線？").setMessage("停止備份並清除本機授權碼。NAS 上的照片不受影響；可在網頁撤銷此裝置。重新配對會使用新的同步佇列。")
            .setNegativeButton("取消",null).setPositiveButton("中斷"){_,_->Schedule.cancel(this);s.disconnect();refresh()}.show()
    }
    private fun openWeb(){
        val base=s.connection()?.base?:s.baseHint()
        try{startActivity(Intent(Intent.ACTION_VIEW,Uri.parse(Settings.normalize(base))))}catch(_:Exception){toast("請先設定 NAS 網址")}
    }
    private fun startAuto(){
        if(!ready()||!hasImages(this)||(s.videos&&!hasVideos(this))){s.auto=false;refresh();toast("自動備份需要完整照片存取，不能只選部分照片");return}
        if(s.folders.isEmpty()){s.auto=false;refresh();toast("請先指定備份資料夾");return}
        AlertDialog.Builder(this).setTitle("開始自動備份").setItems(arrayOf("只備份之後新增的照片（建議）","將所選資料夾的既有照片也加入備份")){_,i->
            s.cutoff=if(i==0)System.currentTimeMillis()/1000 else 0L;s.auto=true;s.paused=false;Schedule.configure(this,true);refresh()
        }.setOnCancelListener{refresh()}.setNegativeButton("取消"){_,_->refresh()}.show()
    }
    private fun folders(){
        if(!ready())return
        background.execute{
            try{
                val all=MediaLibrary.query(this,s.videos)
                val names=(all.map{it.folder}.filter{it.isNotBlank()}+s.folders).distinct().sorted()
                runOnUiThread{if(isDestroyed)return@runOnUiThread
                    if(names.isEmpty()){toast("沒有可讀取的資料夾");return@runOnUiThread}
                    val selected=names.map{it in s.folders}.toBooleanArray()
                    AlertDialog.Builder(this).setTitle("選擇自動備份資料夾").setMultiChoiceItems(names.toTypedArray(),selected){_,i,v->selected[i]=v}
                        .setNegativeButton("取消",null).setPositiveButton("儲存"){_,_->
                            val next=names.filterIndexed{i,_->selected[i]}.toSet()
                            if(next!=s.folders&&s.auto){s.auto=false;Schedule.configure(this);toast("資料夾已變更，請重新選擇自動備份的起始範圍")}
                            s.folders=next;refresh()
                        }.show()
                }
            }catch(_:Exception){runOnUiThread{toast("無法讀取手機資料夾，請確認權限")}}
        }
    }
    private fun manual(){
        if(!ready())return
        toast("正在讀取手機照片…")
        background.execute{
            try{val all=MediaLibrary.query(this,s.videos);runOnUiThread{if(!isDestroyed){if(all.isEmpty())toast("沒有可上傳的照片")else mediaDialog(all)}}}
            catch(_:Exception){runOnUiThread{toast("無法讀取手機照片")}}
        }
    }
    private fun mediaDialog(all:List<MediaItem>){
        val picked=LinkedHashMap<String,MediaItem>();var folder="";var limit=120
        val box=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(12),dp(4),dp(12),dp(4))}
        val names=listOf("全部")+all.map{it.folder}.filter{it.isNotBlank()}.distinct().sorted()
        val spinner=Spinner(this);spinner.adapter=ArrayAdapter(this,android.R.layout.simple_spinner_dropdown_item,names);add(box,spinner)
        val count=text("已選 0 項",12,true,green);add(box,count,4)
        val grid=GridView(this).apply{numColumns=3;horizontalSpacing=dp(5);verticalSpacing=dp(5);stretchMode=GridView.STRETCH_COLUMN_WIDTH}
        box.addView(grid,LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,dp(370)))
        val more=button("載入更多"){limit+=120}
        add(box,more,6)
        val d=AlertDialog.Builder(this).setTitle("選擇上傳照片").setView(box).setNegativeButton("取消",null).setPositiveButton("加入佇列",null).create()
        var visible:List<MediaItem> = emptyList()
        val adapter=object:BaseAdapter(){
            override fun getCount()=visible.size
            override fun getItem(position:Int)=visible[position]
            override fun getItemId(position:Int)=position.toLong()
            override fun getView(position:Int,convertView:View?,parent:ViewGroup?):View {
                val m=getItem(position)
                val cell=LinearLayout(this@MainActivity).apply{orientation=LinearLayout.VERTICAL;paddingForCell(this)}
                val image=ImageView(this@MainActivity).apply{scaleType=ImageView.ScaleType.CENTER_CROP;setBackgroundColor(Color.rgb(216,229,221));tag=m.key}
                cell.addView(image,LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT,dp(94)))
                val label=text((if(picked.containsKey(m.key))"✓ " else "")+m.name,10,picked.containsKey(m.key),ink).apply{maxLines=1;ellipsize=TextUtils.TruncateAt.END}
                add(cell,label,2);cell.background=rounded(if(picked.containsKey(m.key))Color.rgb(192,226,211)else Color.WHITE,8)
                cache.get(m.key)?.let{image.setImageBitmap(it)}?:thumbnails.execute{
                    try{val bmp=contentResolver.loadThumbnail(Uri.parse(m.uri),Size(dp(110),dp(110)),null);cache.put(m.key,bmp);runOnUiThread{if(image.tag==m.key)image.setImageBitmap(bmp)}}catch(_:Exception){}
                }
                return cell
            }
        }
        fun reload(){val matching=if(folder.isEmpty())all else all.filter{it.folder==folder};visible=matching.take(limit);adapter.notifyDataSetChanged();more.visibility=if(matching.size>visible.size)View.VISIBLE else View.GONE;count.text="已選 ${picked.size} 項 · 顯示 ${visible.size}/${matching.size}"}
        grid.adapter=adapter
        spinner.onItemSelectedListener=object:AdapterView.OnItemSelectedListener{override fun onNothingSelected(parent:AdapterView<*>?){};override fun onItemSelected(parent:AdapterView<*>?,view:View?,position:Int,id:Long){folder=if(position==0)"" else names[position];limit=120;reload()}}
        grid.setOnItemClickListener{_,_,pos,_->val m=visible[pos];if(picked.containsKey(m.key))picked.remove(m.key)else picked[m.key]=m;reload()}
        more.setOnClickListener{limit+=120;reload()}
        d.setOnShowListener{d.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener{
            if(picked.isEmpty()){toast("請至少選擇一張照片");return@setOnClickListener}
            val c=s.connection()?:return@setOnClickListener
            val n=queue.add(c.scope,picked.values.toList());d.dismiss();if(s.paused)toast("已加入 $n 項；目前暫停上傳")else{toast("已加入 $n 項，等待上傳條件");Schedule.now(this)};refresh()
        }}
        d.show();reload()
    }
    private fun paddingForCell(v:View){v.setPadding(dp(3),dp(3),dp(3),dp(3))}
    private fun history(){
        val c=s.connection()?:return toast("請先配對 NAS")
        val lines=queue.history(c.scope)
        AlertDialog.Builder(this).setTitle("最近同步紀錄").setItems((if(lines.isEmpty())listOf("尚無上傳紀錄")else lines).toTypedArray(),null).setPositiveButton("關閉",null).show()
    }
}
