# 開始使用（PHP 版）

這一版照上課的方法寫：網頁是 HTML、CSS、JavaScript（jQuery）、OpenLayers，後端是 PHP，資料庫是 MariaDB（可以用 phpMyAdmin 看），全部用 Docker 跑。

## 1. 放到電腦上

把 zip 解壓縮到 `C:\Users\你的帳號\projects`（**不要放在 OneDrive 裡**，OneDrive 會擋 Docker 寫檔案），
會得到一個資料夾 `tse-tshia-te-too-php`。用 VS Code 的「File → Open Folder」打開它。

## 2. 準備 .env（金鑰）

在 VS Code 的終端機（Terminal → New Terminal）輸入：

```powershell
Copy-Item .env.example .env
code .env
```

在 `.env` 填入：

- TDX 的 `TDX_CLIENT_ID`、`TDX_CLIENT_SECRET`（必填）
  - 選填：同一個 TDX 帳號在會員中心可以再建 2 組金鑰，填進 `TDX_CLIENT_ID_2`／`TDX_CLIENT_SECRET_2`、`TDX_CLIENT_ID_3`／`TDX_CLIENT_SECRET_3`，程式會自動輪流用，每分鐘額度變成兩、三倍。最多可以放 12 組（`TDX_CLIENT_ID_4` … `TDX_CLIENT_ID_12`）；注意 TDX 每月點數是「每個帳號」一份，同帳號的金鑰共用，所以放別的帳號的金鑰時，在 `TDX_ACCOUNT_N` 寫上是誰的帳號（例如 `TDX_ACCOUNT_4=承祐`），詳見 `docs/金鑰與點數-r11.md`。
- 北捷 API 帳號 `TRTC_USERNAME`、`TRTC_PASSWORD`（有的話；車廂擁擠度要用）
- 後台密碼 `ADMIN_PASSWORD`（自己取一個，不要跟其他地方一樣）

存檔。

舊版（Python 版）的 `.env` 欄位名稱一樣，也可以直接複製過來，例如：

```powershell
Copy-Item ..\taiwan-transit-map\.env .
```

**`.env` 裡的金鑰、密碼不要傳到群組、不要上傳 GitHub、不要貼給別人（包括 AI）。** 專案已經設定好不會把 `.env` 上傳到 GitHub。

## 3. 啟動

```powershell
docker compose up --build
```

第一次會下載 PHP、MariaDB、phpMyAdmin 的映像檔，大約要幾分鐘。看到 `web-1` 那幾行出現 `Development Server (http://0.0.0.0:80) started` 就好了。

| 網址 | 是什麼 |
|---|---|
| http://localhost:8080 | 坐車地圖 |
| http://localhost:10011 | phpMyAdmin（帳號 `transit`，密碼是 `.env` 的 `DB_PASSWORD`，預設 `transit`） |
| http://localhost:8080/admin.html | 後台：資料庫、下載進度、TDX 用量、背景記錄（密碼是 `.env` 的 `ADMIN_PASSWORD`） |
| http://localhost:8080/api/status.php | 伺服器狀態：金鑰、資料庫、TDX 用量 |

第一次啟動時，`seed` 會自動從 TDX 下載全台的車站、公車站牌、公路客運、公共自行車站、機場、港口，存進 MariaDB。
免費方案每分鐘只能呼叫 TDX 幾次，全台要 **40～60 分鐘**；**雙北會先下載好**（約 10 分鐘），網站可以先用。
進度在後台的「資料下載」，也可以另開一個終端機看：

```powershell
docker compose logs -f seed
```

建好以後再啟動，最近做過的步驟會自動跳過。

`recorder`（背景記錄）會一直執行：每 10 分鐘記下雙北公共自行車每站的車數、每 3 分鐘記下北捷車廂擁擠度。
記越久，「這個時段容易沒車的站」「平常這時候多擠」越準（大約一兩週就有參考價值）。電腦關機時不會記。
要記其他縣市，改 `.env` 的 `RECORD_CITIES`。

只想要雙北（下載比較快）：`.env` 寫 `DB_CITIES=Taipei,NewTaipei`、`DB_INTERCITY=0`。

## 4. 關掉、重新開

- 關掉：在跑 `docker compose up` 的終端機按 `Ctrl + C`，或另開終端機輸入 `docker compose down`
- 再開：`docker compose up`（程式有更新、Dockerfile 有改的話加 `--build`）
- 改了 `image/src`、`image/lib` 裡的程式：存檔後重新整理網頁就生效，不用重新啟動

## 4-1. 更新到新版（Windows PowerShell）

資料庫和快取存在 Docker 的資料卷（`tse-tshia-te-too_dbdata`、`tse-tshia-te-too_cache`），換資料夾不會不見。

```powershell
# 1. 先確認舊版的 .env 和資料卷都在（只看名稱，不要把 .env 內容貼給別人）
Test-Path "C:\Users\你的名字\Projects\舊資料夾\.env"
docker volume ls | Select-String tse-tshia-te-too

# 2. 新版解壓到新資料夾，把 .env 複製過去
Copy-Item "C:\Users\你的名字\Projects\舊資料夾\.env" "C:\Users\你的名字\Projects\新資料夾\.env"

# 3. 在新資料夾重新建置、啟動
cd "C:\Users\你的名字\Projects\新資料夾"
docker compose up -d --build
docker compose ps
```

瀏覽器按 `Ctrl + F5`。手機已經加到主畫面的話：關掉 App 再打開一次（會自動換成新版）。

**回到舊版**：在新資料夾 `docker compose down`，再到舊資料夾 `docker compose up -d --build`。資料庫、快取共用，不用重新下載。
不要用 `docker compose down -v`（`-v` 會刪掉資料庫）。

## 4-2. 新的設定（選填，寫在 `.env`）

| 設定 | 用途 |
|---|---|
| `CARTO_API_KEY=` | CARTO 淺色、彩色高解析度底圖（carto.com/basemaps/apikey 免費申請）。不填就不顯示這兩個底圖 |
| `TDX_TOTAL_PER_MINUTE=0` | 全部 TDX 金鑰加起來每分鐘最多幾次。0 = 每把上限 × 金鑰數；TDX 核准的總額度比較少時再填 |

改了 `.env` 要重新建立容器才會讀到：`docker compose up -d --force-recreate web recorder`

## 4-3. 跑測試

```powershell
docker compose run --rm -v ${PWD}/tests:/app/tests web php /app/tests/run.php   # PHP 測試（容器裡沒有 node，前端規則測試會跳過）
node tests/js/test_rules.js                         # 電腦上有裝 Node.js 的話，跑前端規則測試
```

## 5. 放到網路上、裝到手機

網站本身就是一個 App：用 HTTPS 網址打開時，手機瀏覽器可以「加到主畫面」，打開來是全螢幕、沒有網址列。

### 先讓別人連得到（臨時網址，最簡單）

1. 下載 Cloudflare 的 `cloudflared`（Windows 版是一個 .exe）。
2. 網站照常用 `docker compose up` 開著，另外開一個終端機執行：
   ```
   cloudflared tunnel --url http://localhost:8080
   ```
3. 畫面會印出一個 `https://xxxx.trycloudflare.com` 網址，手機、組員、老師都能用這個網址打開。

注意：
- 這台電腦要一直開著，關掉 `cloudflared` 網址就失效；下次開會是新的網址。
- 網址公開後，任何人都能用：`.env` 的 `ADMIN_PASSWORD` 一定要設一個夠長的密碼。
- 所有人共用伺服器的快取，看的人變多，TDX 的呼叫次數不會跟著變多很多。
- 要固定網址、24 小時開著，就要租雲端主機（例如 Google Cloud、Oracle Cloud 的免費主機）跑同一份 `docker compose`。

### 固定網址（每次都一樣）

推薦 Tailscale Funnel（免費、不用買網域、沒有警告頁）：
1. 到 https://tailscale.com 註冊，在這台電腦安裝 Tailscale 並登入。
2. 網站照常開著，在終端機執行（Windows 用「以系統管理員身分」開的終端機）：
   ```
   tailscale funnel 8080
   ```
   第一次會跳出網址請你同意開啟 HTTPS 和 Funnel，同意後再執行一次。
3. 畫面會印出 `https://電腦名稱.xxxx.ts.net`，這個網址之後都不會變。
4. 不想公開時：`tailscale funnel reset`

其他做法：
- ngrok：免費帳號有一個固定網址（`xxx.ngrok-free.app`），但第一次打開會先出現 ngrok 的警告頁。
- Cloudflare Tunnel：可以用自己的網域（例如 `map.你的網域.com`），要先買網域。
- 以上都是「從這台電腦轉出去」，電腦關機網站就連不到。要 24 小時開著就要租雲端主機。

### 手機：加到主畫面

用手機打開 HTTPS 網址：
- iPhone（Safari）：分享 →「加入主畫面」
- Android（Chrome）：選單 →「安裝應用程式」或「加到主畫面」

### 做成 APK

APK 只是「打開你網站的外殼」，資料還是從你的伺服器來，所以要先有固定的 HTTPS 網址。
1. 到 https://www.pwabuilder.com 輸入網址。
2. 選 Android → 下載，裡面有 APK 和簽章檔。
3. 照 PWABuilder 給的說明，把 `assetlinks.json` 放到網站的 `/.well-known/` 底下（放在 `image/src/.well-known/`），打開時才不會出現瀏覽器網址列。

## 6. 常見問題

- **`no configuration file provided`**：終端機不在專題資料夾。先 `cd` 到有 `docker-compose.yml` 的資料夾再執行。
- **8080 或 10011 被佔用**：把 `docker-compose.yml` 裡的 `"127.0.0.1:8080:80"` 改成例如 `"127.0.0.1:8081:80"`，網址也跟著改。
- **後台說「還沒啟用」**：`.env` 沒有設定 `ADMIN_PASSWORD`，設定後重新 `docker compose up`。
- **換電腦、更新版本**：資料庫存在 Docker 的 volume 裡，用新版資料夾 `docker compose up --build` 就好，已經下載的資料、記錄都還在。
- **搜尋不到車站**：資料庫還在建立，看「地圖」分頁的進度，或 `docker compose logs seed`。
- **重建整個資料庫**：`docker compose run --rm seed php /app/tools/seed.php --force`
- **程式測試**（給寫程式的人）：`docker compose run --rm -v ${PWD}/tests:/app/tests web php /app/tests/run.php`
