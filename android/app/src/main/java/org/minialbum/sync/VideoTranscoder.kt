package org.minialbum.sync

import android.content.Context
import android.media.MediaExtractor
import android.media.MediaFormat
import android.media.MediaMetadataRetriever
import android.net.Uri
import android.os.Handler
import android.os.HandlerThread
import android.os.SystemClock
import androidx.media3.common.MediaItem as TransformerMediaItem
import androidx.media3.common.MimeTypes
import androidx.media3.common.util.UnstableApi
import androidx.media3.effect.Presentation
import androidx.media3.transformer.AudioEncoderSettings
import androidx.media3.transformer.Composition
import androidx.media3.transformer.DefaultEncoderFactory
import androidx.media3.transformer.EditedMediaItem
import androidx.media3.transformer.Effects
import androidx.media3.transformer.ExportException
import androidx.media3.transformer.ExportResult
import androidx.media3.transformer.Transformer
import androidx.media3.transformer.VideoEncoderSettings
import java.io.File
import java.io.IOException
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.min

internal data class VideoInfo(val width:Int,val height:Int,val durationMs:Long,val audio:Boolean,val location:String?)
internal data class VideoResult(val media:File,val info:VideoInfo?,val status:String)
@UnstableApi
internal object VideoTranscoder {
    private const val EDGE=1280
    private const val SKIP_MBPS=2.5
    fun inspect(file:File):VideoInfo? {
        val r=MediaMetadataRetriever()
        try{
            r.setDataSource(file.absolutePath)
            val w=r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_WIDTH)?.toIntOrNull()?:return null
            val h=r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_HEIGHT)?.toIntOrNull()?:return null
            val duration=r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_DURATION)?.toLongOrNull()?:return null
            val rotation=r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_ROTATION)?.toIntOrNull()?:0
            if(w<=0||h<=0||duration<=0)return null
            val swapped=rotation%180!=0
            return VideoInfo(if(swapped)h else w,if(swapped)w else h,duration,
                r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_HAS_AUDIO)=="yes",
                r.extractMetadata(MediaMetadataRetriever.METADATA_KEY_LOCATION))
        }catch(_:Exception){return null}finally{runCatching{r.release()}}
    }
    fun gps(info:VideoInfo?):Pair<Double,Double>? {
        val raw=info?.location?:return null
        // Android retriever reports ISO-6709 signed decimal coordinates, optional altitude.
        val m=Regex("^([+-][0-9]+(?:\\.[0-9]+)?)([+-][0-9]+(?:\\.[0-9]+)?)(?:[+-][0-9]+(?:\\.[0-9]+)?)?/?$").matchEntire(raw.trim())?:return null
        val lat=m.groupValues[1].toDoubleOrNull()?:return null
        val lon=m.groupValues[2].toDoubleOrNull()?:return null
        return if(lat.isFinite()&&lon.isFinite()&&abs(lat)<=90&&abs(lon)<=180&&(lat!=0.0||lon!=0.0))lat to lon else null
    }
    private fun simpleTracks(file:File):Boolean {
        val e=MediaExtractor()
        try{
            e.setDataSource(file.absolutePath)
            var video=0;var audio=0
            for(i in 0 until e.trackCount){
                val f=e.getTrackFormat(i);val mime=f.getString(MediaFormat.KEY_MIME)?:return false
                when{
                    mime.startsWith("video/")-> {
                        video++
                        // Avoid silently changing HDR colors or Dolby Vision.
                        if(mime=="video/dolby-vision" || (f.containsKey(MediaFormat.KEY_COLOR_TRANSFER)&&
                           f.getInteger(MediaFormat.KEY_COLOR_TRANSFER) in listOf(MediaFormat.COLOR_TRANSFER_ST2084,MediaFormat.COLOR_TRANSFER_HLG)))return false
                    }
                    mime.startsWith("audio/")->audio++
                    else->return false
                }
            }
            return video==1&&audio<=1
        }catch(_:Exception){return false}finally{runCatching{e.release()}}
    }
    fun prepare(c:Context,src:File,dir:File,compress:Boolean,stopped:()->Boolean,limitMs:Long):VideoResult {
        val input=inspect(src)
        fun keep(status:String)=VideoResult(src,input,status)
        if(!compress)return keep("video_kept_original")
        if(input==null)return keep("video_unsupported_codec")
        val mbps=src.length()*8.0/input.durationMs/1000.0
        if(mbps<=SKIP_MBPS&&max(input.width,input.height)<=EDGE)return keep("video_skipped_bitrate")
        if(!simpleTracks(src))return keep("video_unsupported_codec")
        if(stopped())throw IOException("任務已停止")
        val scale=min(1.0,EDGE.toDouble()/max(input.width,input.height))
        val w=max(2,(input.width*scale/2).toInt()*2)
        val h=max(2,(input.height*scale/2).toInt()*2)
        val output=File(dir,"encoded.mp4")
        val done=CountDownLatch(1);val success=AtomicBoolean(false);val cancelled=AtomicBoolean(false)
        val thread=HandlerThread("MiniAlbumVideo");thread.start()
        val handler=Handler(thread.looper)
        var transformer:Transformer?=null
        handler.post {
            if(cancelled.get()){done.countDown();return@post}
            try {
                val encoder=DefaultEncoderFactory.Builder(c)
                    .setRequestedVideoEncoderSettings(VideoEncoderSettings.Builder().setBitrate(1_500_000).build())
                    .setRequestedAudioEncoderSettings(AudioEncoderSettings.Builder().setBitrate(96_000).build())
                    .build()
                val effects=if(w==input.width&&h==input.height)Effects(emptyList(),emptyList())
                    else Effects(emptyList(),listOf(Presentation.createForWidthAndHeight(w,h,Presentation.LAYOUT_SCALE_TO_FIT)))
                val media=EditedMediaItem.Builder(TransformerMediaItem.fromUri(Uri.fromFile(src))).setEffects(effects).build()
                transformer=Transformer.Builder(c).setLooper(thread.looper)
                    .setEncoderFactory(encoder).setVideoMimeType(MimeTypes.VIDEO_H264).setAudioMimeType(MimeTypes.AUDIO_AAC)
                    .addListener(object:Transformer.Listener{
                        override fun onCompleted(composition:Composition,exportResult:ExportResult){success.set(true);done.countDown()}
                        override fun onError(composition:Composition,exportResult:ExportResult,exportException:ExportException){done.countDown()}
                    }).build()
                transformer!!.start(media,output.absolutePath)
            }catch(_:Exception){done.countDown()}
        }
        val until=SystemClock.elapsedRealtime()+max(1000L,min(240000L,limitMs))
        var interrupted=false
        try{
            while(!done.await(250,TimeUnit.MILLISECONDS)){
                if(stopped()||SystemClock.elapsedRealtime()>=until||output.length()>=src.length())break
            }
        }catch(_:InterruptedException){interrupted=true}
        finally{
            if(done.count>0){
                cancelled.set(true)
                val ack=CountDownLatch(1)
                handler.post{try{transformer?.cancel()}finally{ack.countDown()}}
                // Wait until the encoder releases the temporary file before cleanup.
                while(ack.count>0){try{ack.await(250,TimeUnit.MILLISECONDS)}catch(_:InterruptedException){interrupted=true}}
            }
            thread.quitSafely()
        }
        if(stopped()||interrupted)throw IOException("任務已停止")
        if(!success.get()||!output.isFile||output.length()==0L){output.delete();return keep("video_unsupported_codec")}
        if(output.length()>=src.length()){output.delete();return keep("kept_original_smaller")}
        val result=inspect(output)
        if(result==null||max(result.width,result.height)>EDGE||result.audio!=input.audio||
            abs(result.durationMs-input.durationMs)>max(1500.0,input.durationMs*0.01)){
            output.delete();return keep("video_unsupported_codec")
        }
        // GPS is sent separately from the original, even if the muxer omits the location atom.
        return VideoResult(output,result,"video_compressed_app")
    }
}
