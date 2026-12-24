package org.minialbum.sync

import android.Manifest
import android.content.ContentUris
import android.content.ContentValues
import android.content.Context
import android.content.pm.PackageManager
import android.database.Cursor
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import android.net.Uri
import android.os.Build
import android.provider.MediaStore
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.net.URI
import java.security.KeyStore
import java.util.UUID
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

internal data class Connection(val base: String, val token: String, val scope: String, val username: String)
internal class Settings(private val context: Context) {
    private val p = context.getSharedPreferences("sync_settings", Context.MODE_PRIVATE)
    var auto: Boolean
        get() = p.getBoolean("auto", false)
        set(v) { p.edit().putBoolean("auto", v).apply() }
    var paused: Boolean
        get() = p.getBoolean("paused", false)
        set(v) { p.edit().putBoolean("paused", v).apply() }
    var wifi: Boolean
        get() = p.getBoolean("wifi", true)
        set(v) { p.edit().putBoolean("wifi", v).apply() }
    var charge: Boolean
        get() = p.getBoolean("charge", false)
        set(v) { p.edit().putBoolean("charge", v).apply() }
    var compress: Boolean
        get() = p.getBoolean("compress", true)
        set(v) { p.edit().putBoolean("compress", v).apply() }
    var compressVideos: Boolean
        get() = p.getBoolean("compress_videos", true)
        set(v) { p.edit().putBoolean("compress_videos", v).apply() }
    var videos: Boolean
        get() = p.getBoolean("videos", false)
        set(v) { p.edit().putBoolean("videos", v).apply() }
    var folders: Set<String>
        get() = p.getStringSet("folders", setOf("DCIM/Camera/"))?.toSet() ?: emptySet()
        set(v) { p.edit().putStringSet("folders", v.toSet()).apply() }
    var cutoff: Long
        get() = p.getLong("cutoff", Long.MAX_VALUE)
        set(v) { p.edit().putLong("cutoff", v).apply() }
    var lastStatus: String
        get() = p.getString("status","尚未同步") ?: ""
        set(v) { p.edit().putString("status", v).apply() }
    fun baseHint() = p.getString("base","") ?: ""
    fun save(base: String, token: String, user: String, userId: String, device: String) {
        val scope = UUID.randomUUID().toString()
        val cipher=Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE,key())
        val enc=cipher.doFinal(token.toByteArray(Charsets.UTF_8))
        p.edit().putString("base",base).putString("scope",scope).putString("username",user)
            .putString("device",device).putString("uid",userId)
            .putString("secret",Base64.encodeToString(enc,Base64.NO_WRAP))
            .putString("iv",Base64.encodeToString(cipher.iv,Base64.NO_WRAP))
            .putBoolean("auto",false).putBoolean("paused",false).putLong("cutoff",Long.MAX_VALUE).putString("status","已連線").commit()
    }
    fun connection(): Connection? {
        val scope=p.getString("scope",null) ?: return null
        return try {
            val c=Cipher.getInstance("AES/GCM/NoPadding")
            c.init(Cipher.DECRYPT_MODE,key(),GCMParameterSpec(128,Base64.decode(p.getString("iv",""),Base64.NO_WRAP)))
            Connection(baseHint(),String(c.doFinal(Base64.decode(p.getString("secret",""),Base64.NO_WRAP)),Charsets.UTF_8),scope,p.getString("username","") ?: "")
        } catch (_: Exception) { null }
    }
    fun sameScope(c: Connection) = p.getString("scope",null)==c.scope
    fun disconnect() {
        p.edit().remove("scope").remove("secret").remove("iv").remove("username").remove("uid").remove("device")
            .putBoolean("auto",false).putBoolean("paused",false).putLong("cutoff",Long.MAX_VALUE).putString("status","未連線").commit()
    }
    private fun key(): SecretKey {
        val store=KeyStore.getInstance("AndroidKeyStore").apply{load(null)}
        (store.getKey("mini_album_token_v1",null) as? SecretKey)?.let{return it}
        return KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES,"AndroidKeyStore").run {
            init(KeyGenParameterSpec.Builder("mini_album_token_v1",KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build());generateKey()
        }
    }
    companion object {
        fun normalize(raw:String):String {
            val uri=URI(raw.trim())
            require(uri.scheme.equals("https",true)&&uri.host!=null&&uri.userInfo==null&&uri.query==null&&uri.fragment==null){"請輸入有效的 HTTPS 相簿網址（不含登入資訊、參數或 #）"}
            require(!uri.path.endsWith(".php",true)&&!uri.path.endsWith(".html",true)){"請輸入相簿資料夾網址"}
            return uri.toASCIIString().trimEnd('/')+"/"
        }
    }
}

internal fun Context.granted(p:String)=checkSelfPermission(p)==PackageManager.PERMISSION_GRANTED
internal fun hasImages(c:Context)=if(Build.VERSION.SDK_INT>=33)c.granted(Manifest.permission.READ_MEDIA_IMAGES) else c.granted(Manifest.permission.READ_EXTERNAL_STORAGE)
internal fun hasVideos(c:Context)=if(Build.VERSION.SDK_INT>=33)c.granted(Manifest.permission.READ_MEDIA_VIDEO) else c.granted(Manifest.permission.READ_EXTERNAL_STORAGE)
internal fun hasPartial(c:Context)=Build.VERSION.SDK_INT>=34&&c.granted(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)
internal fun hasGpsPermission(c:Context)=c.granted(Manifest.permission.ACCESS_MEDIA_LOCATION)

internal data class MediaItem(val uri:String,val name:String,val mime:String,val folder:String,
                              val added:Long,val modified:Long,val taken:Long,val size:Long) {
    val video get() = mime.startsWith("video/")
    val key get() = "$uri|$modified|$size"
}
internal object MediaLibrary {
    fun query(c:Context,videos:Boolean,folders:Set<String>?=null,cutoff:Long=0L,limit:Int=Int.MAX_VALUE):List<MediaItem> {
        val result=ArrayList<MediaItem>()
        val fields=arrayOf(android.provider.BaseColumns._ID,MediaStore.MediaColumns.DISPLAY_NAME,MediaStore.MediaColumns.MIME_TYPE,MediaStore.MediaColumns.RELATIVE_PATH,MediaStore.MediaColumns.DATE_ADDED,MediaStore.MediaColumns.DATE_MODIFIED,MediaStore.MediaColumns.DATE_TAKEN,MediaStore.MediaColumns.SIZE)
        fun scan(uri:Uri) {
            val sel=StringBuilder("${MediaStore.MediaColumns.IS_PENDING}=0 AND ${MediaStore.MediaColumns.DATE_ADDED}>=?")
            val args=mutableListOf(cutoff.toString())
            if (folders!=null) {
                if(folders.isEmpty())return
                sel.append(" AND ${MediaStore.MediaColumns.RELATIVE_PATH} IN ("+folders.joinToString(","){"?"}+")")
                args.addAll(folders)
            }
            c.contentResolver.query(uri,fields,sel.toString(),args.toTypedArray(),"${MediaStore.MediaColumns.DATE_ADDED} DESC, ${android.provider.BaseColumns._ID} DESC")?.use { cur ->
                var n=0
                while(n<limit&&cur.moveToNext()) {
                    val mime=cur.getString(2) ?: continue
                    val name=cur.getString(1) ?: continue
                    if(!supported(mime,name))continue
                    result.add(MediaItem(ContentUris.withAppendedId(uri,cur.getLong(0)).toString(),name,mime,cur.getString(3)?:"",cur.getLong(4),cur.getLong(5),cur.getLong(6),cur.getLong(7)));n++
                }
            }
        }
        if(hasImages(c)||hasPartial(c))scan(MediaStore.Images.Media.EXTERNAL_CONTENT_URI)
        if(videos&&(hasVideos(c)||hasPartial(c)))scan(MediaStore.Video.Media.EXTERNAL_CONTENT_URI)
        return result.sortedByDescending{it.added}.take(limit)
    }
    fun supported(mime:String,name:String):Boolean {
        val ext=name.substringAfterLast('.',"").lowercase()
        return if(mime.startsWith("video/")) ext in setOf("mp4","mov","m4v","mkv","webm","avi","3gp")
        else mime in setOf("image/jpeg","image/png","image/webp","image/gif","image/heic","image/heif") || ext in setOf("jpg","jpeg","png","webp","gif","heic","heif")
    }
}
internal data class Task(val id:Long,val item:MediaItem,val attempts:Int)
internal data class Stats(val pending:Int,val complete:Int,val failed:Int)
internal class Queue(context:Context): SQLiteOpenHelper(context,"upload_queue.db",null,1) {
    override fun onCreate(db:SQLiteDatabase) {
        db.execSQL("CREATE TABLE jobs(id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, media_key TEXT NOT NULL, uri TEXT NOT NULL, name TEXT NOT NULL, mime TEXT NOT NULL, folder TEXT NOT NULL, added INTEGER, modified INTEGER, taken INTEGER, size INTEGER, state TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, detail TEXT NOT NULL DEFAULT '', UNIQUE(scope,media_key))")
        db.execSQL("CREATE INDEX idx_pending ON jobs(scope,state,id)")
    }
    override fun onUpgrade(db:SQLiteDatabase,old:Int,new:Int){}
    fun add(scope:String,items:List<MediaItem>):Int {
        val db=writableDatabase;var count=0
        db.beginTransaction()
        try{
            for(m in items){
                val v=ContentValues().apply{put("scope",scope);put("media_key",m.key);put("uri",m.uri);put("name",m.name);put("mime",m.mime);put("folder",m.folder);put("added",m.added);put("modified",m.modified);put("taken",m.taken);put("size",m.size)}
                if(db.insertWithOnConflict("jobs",null,v,SQLiteDatabase.CONFLICT_IGNORE)!=-1L)count++
            }
            db.setTransactionSuccessful()
        }finally{db.endTransaction()}
        return count
    }
    fun next(scope:String):Task?=readableDatabase.rawQuery("SELECT id,uri,name,mime,folder,added,modified,taken,size,attempts FROM jobs WHERE scope=? AND state='pending' ORDER BY attempts,id LIMIT 1",arrayOf(scope)).use{ c ->
        if(!c.moveToFirst())null else Task(c.getLong(0),MediaItem(c.getString(1),c.getString(2),c.getString(3),c.getString(4),c.getLong(5),c.getLong(6),c.getLong(7),c.getLong(8)),c.getInt(9))
    }
    fun mark(id:Long,state:String,detail:String,attempts:Int){writableDatabase.execSQL("UPDATE jobs SET state=?,detail=?,attempts=? WHERE id=?",arrayOf<Any>(state,detail.take(500),attempts,id))}
    fun stats(scope:String):Stats {
        val m=mutableMapOf<String,Int>()
        readableDatabase.rawQuery("SELECT state,COUNT(*) FROM jobs WHERE scope=? GROUP BY state",arrayOf(scope)).use{while(it.moveToNext())m[it.getString(0)]=it.getInt(1)}
        return Stats(m["pending"]?:0,m["done"]?:0,m["failed"]?:0)
    }
    fun history(scope:String):List<String> = readableDatabase.rawQuery("SELECT name,state,detail FROM jobs WHERE scope=? ORDER BY id DESC LIMIT 50",arrayOf(scope)).use { c ->
        buildList {while(c.moveToNext())add("${c.getString(0)}\n"+when(c.getString(1)){"done"->"已完成";"failed"->"失敗";else->"待上傳"}+" · "+c.getString(2))}
    }
    fun retry(scope:String){writableDatabase.execSQL("UPDATE jobs SET state='pending',attempts=0,detail='' WHERE scope=? AND state='failed'",arrayOf(scope))}
}
