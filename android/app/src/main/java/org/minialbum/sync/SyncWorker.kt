package org.minialbum.sync

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.Worker
import androidx.work.WorkerParameters
import java.io.File
import java.util.concurrent.TimeUnit
import java.util.concurrent.locks.ReentrantLock

internal object Schedule {
    private const val PERIODIC="mini_album_periodic"
    private const val MANUAL="mini_album_pending"
    private fun constraints(s:Settings)=Constraints.Builder()
        .setRequiredNetworkType(if(s.wifi)NetworkType.UNMETERED else NetworkType.CONNECTED)
        .setRequiresCharging(s.charge).setRequiresBatteryNotLow(true).build()
    fun configure(c:Context, rescheduleNow:Boolean=false) {
        val s=Settings(c);val wm=WorkManager.getInstance(c)
        if(s.paused||s.connection()==null){wm.cancelUniqueWork(PERIODIC);wm.cancelUniqueWork(MANUAL);return}
        if(s.auto){
            val req=PeriodicWorkRequestBuilder<SyncWorker>(15,TimeUnit.MINUTES).setConstraints(constraints(s))
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL,30,TimeUnit.SECONDS).build()
            wm.enqueueUniquePeriodicWork(PERIODIC,ExistingPeriodicWorkPolicy.UPDATE,req)
        }else wm.cancelUniqueWork(PERIODIC)
        if(rescheduleNow)now(c,true)
    }
    fun now(c:Context,replace:Boolean=false) {
        val s=Settings(c);if(s.connection()==null||s.paused)return
        val req=OneTimeWorkRequestBuilder<SyncWorker>().setConstraints(constraints(s))
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL,30,TimeUnit.SECONDS).build()
        WorkManager.getInstance(c).enqueueUniqueWork(MANUAL,if(replace)ExistingWorkPolicy.REPLACE else ExistingWorkPolicy.KEEP,req)
    }
    fun cancel(c:Context){val wm=WorkManager.getInstance(c);wm.cancelUniqueWork(PERIODIC);wm.cancelUniqueWork(MANUAL)}
}

@androidx.media3.common.util.UnstableApi
class SyncWorker(context:Context,params:WorkerParameters):Worker(context,params) {
    override fun doWork():Result {
        if(!lock.tryLock())return Result.retry()
        try{return runSync()}finally{lock.unlock()}
    }
    private fun runSync():Result {
        val c=applicationContext;val s=Settings(c);val conn=s.connection() ?: return Result.success()
        if(s.paused)return Result.success()
        if(s.wifi){
            val cm=c.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
            val caps=cm.getNetworkCapabilities(cm.activeNetwork)
            // Metered or non-Wi-Fi paths must not silently use mobile data.
            if(caps==null||!caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)||!caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_METERED)){s.lastStatus="等待非計量 Wi-Fi";return Result.retry()}
        }
        fun stopped()=isStopped||s.paused||!s.sameScope(conn)
        val api=Api(conn.base,conn.token)
        Queue(c).use { q ->
            try {
                if(stopped())return Result.success()
                api.ping()
                if(s.auto){
                    if(!hasImages(c)||!hasGpsPermission(c)||(s.videos&&!hasVideos(c))){
                        s.lastStatus="自動備份需要完整媒體與原始定位資訊權限"
                    }else {
                        val cutoff=s.cutoff
                        val media=MediaLibrary.query(c,s.videos,s.folders,cutoff)
                        if(stopped())return Result.success()
                        val n=q.add(conn.scope,media)
                        // Preserve a small overlap; the durable queue's unique key handles duplicates.
                        if(media.isNotEmpty())s.cutoff=maxOf(cutoff,media.maxOf{it.added}-5)
                        s.lastStatus="已掃描，新增 $n 項"
                    }
                }
                val begin=System.currentTimeMillis()
                while(!stopped()&&System.currentTimeMillis()-begin<7*60*1000){
                    val t=q.next(conn.scope)?:break
                    if(t.item.video&&s.compressVideos&&System.currentTimeMillis()-begin>2*60*1000)return Result.retry()
                    val dir=File(c.cacheDir,"album-upload-${t.id}").apply{deleteRecursively();mkdirs()}
                    try{
                        s.lastStatus="正在處理：${t.item.name}"
                        val source=Processor.original(c,t.item,dir,::stopped,s.compressVideos)
                        if(stopped())return Result.success()
                        if(api.exists(source.hash)){q.mark(t.id,"done","NAS 已存在",t.attempts);continue}
                        if(t.item.video&&s.compressVideos)s.lastStatus="正在檢查／壓縮影片：${t.item.name}"
                        val p=Processor.prepare(source,dir,s.compress,c,s.compressVideos,::stopped, maxOf(1000L,6*60*1000-(System.currentTimeMillis()-begin)))
                        if(stopped())return Result.success()
                        val r=api.upload(p)
                        val detail=if(r.optBoolean("duplicate"))"NAS 已存在" else if(t.item.video){when(p.fields["compression_status"]){"video_compressed_app"->"影片已壓縮上傳 · ${source.originalSize/1024/1024}→${p.media.length()/1024/1024} MiB";"video_skipped_bitrate"->"低碼率影片 · 保留原檔";else->"影片已上傳 · 保留原檔"}} else if(r.optJSONObject("asset")?.optBoolean("gps_saved")==true)"已上傳 · GPS 已入庫" else "已上傳 · 未找到 GPS"
                        q.mark(t.id,"done",detail,t.attempts)
                    }catch(e:Permanent){
                        q.mark(t.id,"failed",e.message?:"原始檔無法讀取",t.attempts+1)
                    }catch(e:ApiError){
                        if(e.code==401||e.code==403){s.lastStatus="授權無效，請重新配對";s.paused=true;return Result.success()}
                        if(e.code in listOf(400,413,415,422))q.mark(t.id,"failed",e.message?:"上傳遭拒",t.attempts+1)
                        else {
                            q.mark(t.id,if(t.attempts>=4)"failed" else "pending",e.message?:"伺服器暫時無法上傳",t.attempts+1);s.lastStatus="上傳暫停，稍後重試";return Result.retry()
                        }
                    }catch(e:Exception){
                        if(stopped())return Result.success()
                        q.mark(t.id,if(t.attempts>=4)"failed" else "pending","讀取或連線失敗，請確認網路與原始檔",t.attempts+1)
                        s.lastStatus="上傳暫停，稍後重試";return Result.retry()
                    }finally{dir.deleteRecursively()}
                }
                val stats=q.stats(conn.scope)
                if(!stopped())s.lastStatus=if(stats.pending>0)"尚有 ${stats.pending} 項待處理" else if(stats.failed>0)"同步結束，${stats.failed} 項需處理" else "已完成同步"
                return if(stats.pending>0&&!stopped())Result.retry() else Result.success()
            }catch(e:ApiError){
                if(e.code==401||e.code==403){s.lastStatus="裝置授權已撤銷或無效，請重新配對";s.paused=true;return Result.success()}
                s.lastStatus="NAS 連線失敗，稍後重試";return Result.retry()
            }catch(e:Exception){
                s.lastStatus="掃描或連線暫時失敗，稍後重試";return Result.retry()
            }
        }
    }
    companion object {private val lock=ReentrantLock()}
}
