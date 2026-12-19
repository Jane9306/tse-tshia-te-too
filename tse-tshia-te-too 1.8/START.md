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

在 `.env` 填入 TDX 的 `TDX_CLIENT_ID`、`TDX_CLIENT_SECRET`（有北捷 API 帳號的話也填 `TRTC_USERNAME`、`TRTC_PASSWORD`），存檔。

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
| http://localhost:8080/api/status.php | 伺服器狀態：金鑰、資料庫、TDX 用量 |

第一次啟動時，`seed` 會自動從 TDX 下載車站、公車站牌、YouBike 站，存進 MariaDB。免費方案每分鐘只能呼叫 TDX 5 次，所以要 **10～15 分鐘**，進度在網頁「地圖」分頁下面，也可以另開一個終端機看：

```powershell
docker compose logs -f seed
```

建好以後再啟動，最近做過的步驟會自動跳過。

## 4. 關掉、重新開

- 關掉：在跑 `docker compose up` 的終端機按 `Ctrl + C`，或另開終端機輸入 `docker compose down`
- 再開：`docker compose up`（程式有更新、Dockerfile 有改的話加 `--build`）
- 改了 `image/src`、`image/lib` 裡的程式：存檔後重新整理網頁就生效，不用重新啟動

## 5. 常見問題

- **`no configuration file provided`**：終端機不在專題資料夾。先 `cd` 到有 `docker-compose.yml` 的資料夾再執行。
- **8080 或 10011 被佔用**：把 `docker-compose.yml` 裡的 `"8080:80"` 改成例如 `"8081:80"`，網址也跟著改。
- **搜尋不到車站**：資料庫還在建立，看「地圖」分頁的進度，或 `docker compose logs seed`。
- **重建整個資料庫**：`docker compose run --rm seed php /app/tools/seed.php --force`
- **程式測試**（給寫程式的人）：`docker compose run --rm -v ${PWD}/tests:/app/tests web php /app/tests/run.php`
