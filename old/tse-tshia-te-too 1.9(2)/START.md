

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

## 5. 常見問題

- **`no configuration file provided`**：終端機不在專題資料夾。先 `cd` 到有 `docker-compose.yml` 的資料夾再執行。
- **8080 或 10011 被佔用**：把 `docker-compose.yml` 裡的 `"127.0.0.1:8080:80"` 改成例如 `"127.0.0.1:8081:80"`，網址也跟著改。
- **後台說「還沒啟用」**：`.env` 沒有設定 `ADMIN_PASSWORD`，設定後重新 `docker compose up`。
- **換電腦、更新版本**：資料庫存在 Docker 的 volume 裡，用新版資料夾 `docker compose up --build` 就好，已經下載的資料、記錄都還在。
- **搜尋不到車站**：資料庫還在建立，看「地圖」分頁的進度，或 `docker compose logs seed`。
- **重建整個資料庫**：`docker compose run --rm seed php /app/tools/seed.php --force`
- **程式測試**（給寫程式的人）：`docker compose run --rm -v ${PWD}/tests:/app/tests web php /app/tests/run.php`
