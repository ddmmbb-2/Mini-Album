package org.minialbum.sync

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Matrix
import android.media.MediaMetadataRetriever
import android.net.Uri
import android.provider.MediaStore
import androidx.exifinterface.media.ExifInterface
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.UUID
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt

internal class ApiError(val code:Int,message:String):IOException(message)
internal class Permanent(message:String):IOException(message)
internal class Api(private val base:String,private val token:String) {
    private fun open(action:String,method:String):HttpURLConnection {
        val c=URL(base+"api.php?action="+action).openConnection() as HttpURLConnection
        c.instanceFollowRedirects=false
        c.requestMethod=method;c.connectTimeout=20000;c.readTimeout=120000
        if(token.isNotEmpty())c.setRequestProperty("X-Mini-Album-Token",token)
        c.setRequestProperty("Accept","application/json")
        c.useCaches=false
        return c
    }
    private fun response(c:HttpURLConnection):JSONObject {
        val status=c.responseCode
        val raw=(if(status in 200..299)c.inputStream else c.errorStream)?.bufferedReader()?.use{it.readText()} ?: ""
        val json=try{JSONObject(raw)}catch(_:Exception){null}
        if(status !in 200..299||json?.optBoolean("ok")!=true)throw ApiError(status,json?.optString("error")?.takeIf{it.isNotBlank()}?:"伺服器回應異常（HTTP $status）")
        return json ?: throw ApiError(status,"伺服器回應異常")
    }
    fun post(action:String,body:JSONObject=JSONObject()):JSONObject {
        val data=body.toString().toByteArray(Charsets.UTF_8)
        val c=open(action,"POST")
        try{c.doOutput=true;c.setRequestProperty("Content-Type","application/json");c.setFixedLengthStreamingMode(data.size);c.outputStream.use{it.write(data)};return response(c)}
        finally{c.disconnect()}
    }
    fun ping():JSONObject { val c=open("sync_ping","GET");try{return response(c)}finally{c.disconnect()} }
    fun exists(hash:String):Boolean{
        val data=JSONObject().put("hashes",JSONArray().put(hash)).toString().toByteArray(Charsets.UTF_8)
        val c=open("check","POST")
        try{c.doOutput=true;c.setRequestProperty("Content-Type","application/json");c.setFixedLengthStreamingMode(data.size);c.outputStream.use{it.write(data)}
            return response(c).getJSONArray("missing").length()==0
        }finally{c.disconnect()}
    }
    fun upload(p:Prepared):JSONObject {
        val c=open("upload","POST");val boundary="MiniAlbum"+UUID.randomUUID().toString().replace("-","")
        val parts=ArrayList<Pair<ByteArray,File?>>()
        fun bytes(s:String)=s.toByteArray(Charsets.UTF_8)
        for((k,v) in p.fields)parts.add(bytes("--$boundary\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n") to null)
        fun file(k:String,f:File?,name:String,type:String){
            if(f==null)return
            val safe=name.replace(Regex("[\\r\\n\\\"\\\\]"),"_")
            parts.add(bytes("--$boundary\r\nContent-Disposition: form-data; name=\"$k\"; filename=\"$safe\"\r\nContent-Type: $type\r\n\r\n") to f)
        }
        file("file",p.media,p.uploadName,p.mime);file("thumb",p.thumb,"thumb.jpg","image/jpeg");file("preview",p.preview,"preview.jpg","image/jpeg")
        val tail=bytes("--$boundary--\r\n")
        val length=parts.sumOf{(a,f)->a.size.toLong()+(f?.let{it.length()+2}?:0L)}+tail.size
        try {
            c.doOutput=true;c.setRequestProperty("Content-Type","multipart/form-data; boundary=$boundary");c.setFixedLengthStreamingMode(length)
            c.outputStream.buffered(65536).use{out->for((a,f) in parts){out.write(a);if(f!=null){f.inputStream().use{it.copyTo(out,65536)};out.write(bytes("\r\n"))}};out.write(tail)}
            return response(c)
        }finally{c.disconnect()}
    }
}

internal data class Source(val path:File,val hash:String,val originalSize:Long,val item:MediaItem)
internal data class Prepared(val media:File,val uploadName:String,val mime:String,val thumb:File?,val preview:File?,val fields:Map<String,String>)
internal object Processor {
    private const val MAX=500L*1024*1024
    private const val MAX_VIDEO_SOURCE=2L*1024*1024*1024
    fun original(c:Context,m:MediaItem,dir:File,stopped:()->Boolean,compressVideos:Boolean=false):Source {
        val limit=if(m.video&&compressVideos)MAX_VIDEO_SOURCE else MAX
        if(m.size>limit)throw Permanent("原檔超過本機處理上限")
        if(m.size>0&&dir.usableSpace<m.size+64L*1024*1024)throw IOException("本機暫存空間不足")
        val uri=Uri.parse(m.uri)
        val originalUri=if(m.video&&!hasGpsPermission(c))uri else {
            if(!hasGpsPermission(c))throw Permanent("未授予原始照片定位資訊權限")
            MediaStore.setRequireOriginal(uri)
        }
        val suffix=m.name.substringAfterLast('.',"").lowercase().takeIf{Regex("[a-z0-9]{1,8}").matches(it)}
        val f=File(dir,if(suffix!=null)"source."+suffix else "source")
        val md=MessageDigest.getInstance("SHA-256")
        var n=0L
        try{
            c.contentResolver.openInputStream(originalUri)?.use{input->
                f.outputStream().buffered().use{out->val buf=ByteArray(65536);while(true){
                    if(stopped())throw IOException("任務已停止")
                    val count=input.read(buf);if(count<0)break;n+=count;if(n>limit)throw Permanent("原檔超過本機處理上限")
                    md.update(buf,0,count);out.write(buf,0,count)
                }}
            } ?: throw Permanent("無法開啟原始檔")
        }catch(e:SecurityException){throw Permanent("無法讀取原始檔或定位權限，請重新允許完整照片存取")}
        catch(e:java.io.FileNotFoundException){throw Permanent("原始檔已移除或無法取得")}
        if(n<=0)throw Permanent("原始檔為空")
        return Source(f,md.digest().joinToString(""){"%02x".format(it.toInt() and 255)},n,m)
    }
    @androidx.media3.common.util.UnstableApi
    fun prepare(src:Source,dir:File,compress:Boolean,c:Context,compressVideos:Boolean,stopped:()->Boolean,encodeBudget:Long):Prepared {
        val m=src.item
        val fields=linkedMapOf("orig_filename" to m.name,"orig_hash" to src.hash,"orig_size" to src.originalSize.toString())
        val time=if(m.taken>0)m.taken else m.modified*1000
        if(time>0)fields["taken_at"]=SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss",Locale.US).format(Date(time))
        if(m.video){
            var thumb:File?=null;var preview:File?=null
            val originalInfo=VideoTranscoder.inspect(src.path)
            VideoTranscoder.gps(originalInfo)?.let{(lat,lon)->fields["gps_lat"]=lat.toString();fields["gps_lon"]=lon.toString();fields["gps_input_status"]="video"}
            val result=VideoTranscoder.prepare(c,src.path,dir,compressVideos,stopped,encodeBudget)
            if(result.media.length()>MAX)throw Permanent("影片超過 NAS 500 MiB，無法有效壓縮至上限內")
            result.info?.let{fields["width"]=it.width.toString();fields["height"]=it.height.toString();fields["duration"]=(it.durationMs/1000.0).toString()}
            val retr=MediaMetadataRetriever()
            try {
                retr.setDataSource(result.media.absolutePath)
                retr.getScaledFrameAtTime(0,MediaMetadataRetriever.OPTION_CLOSEST_SYNC,420,420)?.let{b->
                    try{thumb=jpeg(b,File(dir,"thumb.jpg"),420,76);preview=jpeg(b,File(dir,"preview.jpg"),256,66)}finally{b.recycle()}
                }
            }catch(_:Exception){}finally{runCatching{retr.release()}}
            fields["compression_status"]=result.status
            return if(result.media!=src.path)Prepared(result.media,m.name.substringBeforeLast('.')+".mp4","video/mp4",thumb,preview,fields)
            else Prepared(src.path,m.name,m.mime,thumb,preview,fields)
        }
        val exif=try{ExifInterface(src.path)}catch(_:Exception){null}
        val geo=try{exif?.latLong}catch(_:Exception){null}
        val gps=geo?.takeIf{it.size==2&&it[0].isFinite()&&it[1].isFinite()&&kotlin.math.abs(it[0])<=90&&kotlin.math.abs(it[1])<=180&&!(it[0]==0.0&&it[1]==0.0)}
        if(gps!=null){fields["gps_lat"]=gps[0].toString();fields["gps_lon"]=gps[1].toString();fields["gps_input_status"]="exif"}
        else fields["gps_input_status"]=if(geo!=null)"invalid" else if(exif?.getAttribute(ExifInterface.TAG_GPS_LATITUDE)!=null)"invalid" else "missing"
        exif?.getAttribute(ExifInterface.TAG_DATETIME_ORIGINAL)?.let{d->if(Regex("[0-9]{4}:[0-9]{2}:[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}").matches(d))fields["taken_at"]=d.substring(0,10).replace(':','-')+"T"+d.substring(11)}
        val header=BitmapFactory.Options().apply{inJustDecodeBounds=true}
        BitmapFactory.decodeFile(src.path.absolutePath,header)
        if(header.outWidth<=0||header.outHeight<=0)throw Permanent("無法解碼照片")
        val originalLong=max(header.outWidth,header.outHeight)
        val bpp=src.originalSize*8.0/(header.outWidth.toLong()*header.outHeight)
        fields["bpp"]=String.format(Locale.US,"%.3f",bpp)
        val mime=header.outMimeType?:m.mime
        val originalSupported=mime in setOf("image/jpeg","image/png","image/webp","image/gif")
        val isGif=mime=="image/gif"
        var sample=1;while(originalLong/sample>4096)sample*=2
        val decoded=BitmapFactory.decodeFile(src.path.absolutePath,BitmapFactory.Options().apply{inSampleSize=sample;inPreferredConfig=Bitmap.Config.ARGB_8888}) ?: throw Permanent("無法解碼照片")
        val oriented=orient(decoded,exif?.getAttributeInt(ExifInterface.TAG_ORIENTATION,ExifInterface.ORIENTATION_NORMAL)?:ExifInterface.ORIENTATION_NORMAL)
        if(oriented!==decoded)decoded.recycle()
        try {
            val thumb=jpeg(oriented,File(dir,"thumb.jpg"),420,76)
            val preview=jpeg(oriented,File(dir,"preview.jpg"),256,66)
            var media=src.path;var outputMime=mime;var outputName=m.name
            fields["compression_status"]=if(compress&&!isGif)"skipped_low_bpp" else "client_uploaded"
            fields["exif_preserved"]=if(exif!=null)"1" else "0"
            if(!originalSupported || (compress&&!isGif&&bpp>0.80)){
                val candidate=jpeg(oriented,File(dir,"output.jpg"),2048,82)
                val outExif=ExifInterface(candidate)
                if(exif!=null){
                    for(tag in arrayOf(ExifInterface.TAG_MAKE,ExifInterface.TAG_MODEL,ExifInterface.TAG_DATETIME,ExifInterface.TAG_DATETIME_ORIGINAL,ExifInterface.TAG_DATETIME_DIGITIZED,ExifInterface.TAG_LENS_MODEL,ExifInterface.TAG_FOCAL_LENGTH,ExifInterface.TAG_F_NUMBER,ExifInterface.TAG_EXPOSURE_TIME,ExifInterface.TAG_PHOTOGRAPHIC_SENSITIVITY,ExifInterface.TAG_WHITE_BALANCE,ExifInterface.TAG_FLASH,ExifInterface.TAG_GPS_DATESTAMP,ExifInterface.TAG_GPS_TIMESTAMP,ExifInterface.TAG_GPS_ALTITUDE,ExifInterface.TAG_GPS_ALTITUDE_REF)){
                        exif.getAttribute(tag)?.let{value->runCatching{outExif.setAttribute(tag,value)}}
                    }
                }
                outExif.setAttribute(ExifInterface.TAG_ORIENTATION,ExifInterface.ORIENTATION_NORMAL.toString())
                if(gps!=null)outExif.setLatLong(gps[0],gps[1])
                outExif.saveAttributes()
                if(!originalSupported||candidate.length()<src.originalSize){
                    media=candidate;outputMime="image/jpeg";outputName=m.name.substringBeforeLast('.')+".jpg";fields["compression_status"]="compressed"
                    fields["exif_preserved"]=if(exif!=null)"1" else "0"
                }
            }
            return Prepared(media,outputName,outputMime,thumb,preview,fields)
        }finally{oriented.recycle()}
    }
    private fun orient(b:Bitmap,value:Int):Bitmap {
        val m=Matrix()
        when(value){
            ExifInterface.ORIENTATION_FLIP_HORIZONTAL->m.setScale(-1f,1f)
            ExifInterface.ORIENTATION_ROTATE_180->m.setRotate(180f)
            ExifInterface.ORIENTATION_FLIP_VERTICAL->m.setScale(1f,-1f)
            ExifInterface.ORIENTATION_TRANSPOSE->{m.setRotate(90f);m.postScale(-1f,1f)}
            ExifInterface.ORIENTATION_ROTATE_90->m.setRotate(90f)
            ExifInterface.ORIENTATION_TRANSVERSE->{m.setRotate(-90f);m.postScale(-1f,1f)}
            ExifInterface.ORIENTATION_ROTATE_270->m.setRotate(-90f)
            else->return b
        }
        return Bitmap.createBitmap(b,0,0,b.width,b.height,m,true)
    }
    private fun jpeg(b:Bitmap,file:File,edge:Int,quality:Int):File {
        val factor=min(1.0,edge.toDouble()/max(b.width,b.height))
        val w=max(1,(b.width*factor).roundToInt());val h=max(1,(b.height*factor).roundToInt())
        val dst=Bitmap.createBitmap(w,h,Bitmap.Config.ARGB_8888)
        try {
            val canvas=Canvas(dst);canvas.drawColor(Color.WHITE)
            canvas.drawBitmap(b,null,android.graphics.Rect(0,0,w,h),android.graphics.Paint(android.graphics.Paint.FILTER_BITMAP_FLAG))
            file.outputStream().use{if(!dst.compress(Bitmap.CompressFormat.JPEG,quality,it))throw IOException("JPEG 壓縮失敗")}
        }finally{dst.recycle()}
        return file
    }
}
