# Mini Album / Mini Album Sync

PHP 8.2 + SQLite 私人相簿（Synology NAS），Android APK 專職手動上傳及自動備份。照片瀏覽、地圖、相簿、備註繼續使用網頁。

## 安裝順序

1. **NAS 停止寫入並備份原有 data/（包含 SQLite WAL/SHM 與照片）**。將 `server/` 內的程式覆蓋到原有網站資料夾，保持所有原有資料。不得刪除 data 或替換資料庫。
2. 登入網頁 →「手機同步」→ 新增裝置名稱 → 產生 64 字元授權碼。
3. 從本專案 Actions → Build Mini Album Sync → 完成的工作 → Artifacts 下載 APK 與 NAS 更新 ZIP，解壓後在 Android 10 以上安裝。
4. APK 輸入 HTTPS 網頁相簿網址與授權碼，允許完整照片及原始定位資訊存取。不支援 HTTP 或無效 TLS 憑證。
5. 先手動選一張含 GPS 的照片上傳，確認網頁地圖與照片詳細資訊。再設定備份資料夾並啟用自動上傳。

## Android 0.1.0-alpha.1

- 原始照片透過 MediaStore.setRequireOriginal() 讀取；若無法取得原始定位權限，工作明確失敗而非默默使用被遮蔽的照片。
- SHA-256 原圖去重、照片手機端 JPEG 壓縮、420px 縮圖及 256px 預覽。
- 使用原圖 GPS 並獨立送 PHP；壓縮 JPEG 寫回 GPS、日期與常用相機 EXIF。不是完整保留所有私有 MakerNote、XMP 欄位；未壓縮檔保留原始內容。
- Android 本機持久 SQLite 佇列；預設自動備份關閉，開啟時預設只同步之後新增照片；也可手動匯入既有選定資料夾。
- WorkManager 15 分鐘週期檢查（非精準計時），條件不符延後。可設定只在非計量 Wi-Fi、充電時、暫停上傳及重試。強制停止 App、省電限制或取消媒體權限會阻礙背景工作。
- 影片可選；第一版僅傳原始影片，不做影片重編碼或影片 GPS 解析。
- 不會刪除或改寫手機原始媒體。去重只檢查相同 NAS 帳號，網頁刪除媒體不會由已完成的本機佇列自動重新上傳。
- 原生 App 沒有完整相簿瀏覽器，按「開啟網頁相簿」開啟系統瀏覽器，瀏覽器登入仍獨立。
- APK 使用 Android Keystore 加密裝置 token；NAS 只保存 token hash，token 僅有 sync_ping/check/upload 權限，不可以讀取或刪除相簿。可在網頁撤銷裝置。
- 單檔最大 500 MiB，仍受 NAS/PHP 限制；無分片續傳，大檔失敗會重新傳送該檔。
- 初版 alpha，Android 實機權限與背景省電行為需確認。

## 自動編譯與簽署

GitHub Actions 使用 Gradle 8.10.2、JDK 17、Android SDK 35。預設無簽署祕密時輸出 **test APK**，不同 CI runner 的 debug 金鑰可能不相同，不能保證跨版本覆蓋安裝。

正式版請由專案擁有者建立並備份自己的固定簽署金鑰，將 Base64 keystore 與密碼用 GitHub Actions Repository secrets 設定：
`ANDROID_KEYSTORE_B64`、`ANDROID_KEYSTORE_PASSWORD`、`ANDROID_KEY_ALIAS`（預設 minialbum）、`ANDROID_KEY_PASSWORD`（未設定則同 store password）。
不得把 keystore、密碼、NAS 授權碼或照片提交到公開 repository。正式簽署後同一 app id 與金鑰可直接更新安裝。

## 原始碼

- `server/`：Mini Album PHP 8.2 v4.3.0。
- `android/`：Kotlin 原生 Android 上傳助手。
- `.github/workflows/android.yml`：自動編譯與交付。
