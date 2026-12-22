# 第一次啟動（一步一步來）

整個 App 用 Docker 執行：你不用自己安裝 Python、Node.js、PostgreSQL，Docker 會幫你準備好。

## 1. 安裝 Docker Desktop

- **Windows**：到 <https://www.docker.com/products/docker-desktop/> 下載「Download for Windows」安裝。安裝時如果問要不要用 **WSL 2**，選要（預設就是）。裝完重新開機。第一次打開 Docker Desktop 會要你登入，可以按「Skip」跳過。
- **Mac**：同一個網址下載。M1／M2／M3 晶片選「Apple Silicon」，舊款 Intel Mac 選「Intel chip」。

裝好後打開 Docker Desktop，等左下角出現綠色的「Engine running」。之後每次要用 App，都要先打開 Docker Desktop。

## 2. 解壓縮專案

把 `taiwan-transit-map.zip` 解壓縮到一個**沒有 OneDrive 同步**的資料夾，例如 `C:\Users\你的名字\projects`（在檔案總管網址列輸入 `%USERPROFILE%`，新增一個 `projects` 資料夾）。用 VS Code 的「檔案 → 開啟資料夾」打開 `taiwan-transit-map`。

## 3. 填 TDX 金鑰（只有你自己看得到）

1. 在 VS Code 左邊的檔案列表，對 `.env.example` 按右鍵 →「複製」，再「貼上」，把複製出來的檔案改名成 **`.env`**（前面有一個點，後面沒有 `.txt`）。
2. 打開 `.env`，把 TDX 會員中心的金鑰填在等號後面：

   ```
   TDX_CLIENT_ID=你的 Client Id
   TDX_CLIENT_SECRET=你的 Client Secret
   ```

3. 存檔。

**`.env` 裡的 Client Secret 等於密碼：不要傳到群組、不要上傳 GitHub、不要貼給別人（包括 AI）。** 專案已經設定好不會把 `.env` 上傳到 GitHub。

想用 Google 地圖當底圖的話，`.env` 裡還有一格 `GOOGLE_MAPS_API_KEY` 可以填（選填，申請方式見 README 的「Google 地圖底圖」）。不填也能正常使用。

有臺北捷運公司 API 帳號的人，可以在 `.env` 的 `TRTC_USERNAME`、`TRTC_PASSWORD` 填自己的帳號密碼（選填，見 README 的「臺北捷運公司 API」）。帳號密碼不能給別人用，沒填的人北捷會用時刻表推估。

## 4. 啟動

在 VS Code 上方選單「終端機 → 新增終端機」，輸入：

```bash
docker compose up --build
```

第一次要下載很多東西，大約 **5～15 分鐘**，終端機會一直跑文字，這是正常的。看到這兩行就代表好了：

- `Uvicorn running on http://0.0.0.0:8000`（後端）
- `VITE ... ready`、`Local: http://localhost:5173/`（前端）

## 5. 打開 App

用瀏覽器打開 <http://localhost:5173>。

剛啟動時，後端會在背景**建立車站資料庫**（免費方案每分鐘只能向 TDX 要 5 筆資料，第一次大約 10 分鐘）。這段時間：

- 路線規劃、即時地圖都可以先用。
- 「地圖」分頁會顯示「車站資料庫建置中（5/20……）」。建好之後才有車站圖層、轉乘站區、公車到站時間。
- 想看詳細進度：打開 <http://localhost:8000/api/db>。

## 6. 確認一切正常

打開 <http://localhost:8000/api/status>，應該看到：

```
"tdx": true
"redis": "已連線"
"postgis": "已連線"
```

如果 `"tdx": false`，代表金鑰沒讀到：檢查檔名是不是 `.env`（不是 `.env.txt`），改完要在終端機按 `Ctrl + C` 停止，再重新 `docker compose up`。

## 7. 試試看

1. **查詢**：出發地打「公館」、目的地打「臺北車站」→ 搜尋 → 點一個方案。出發前 2 小時內的行程，每一段底下會出現即時資訊（公車幾分到、捷運下一班、臺鐵誤點）。
2. **地圖**：拉近地圖，小圓點會變成公車、捷運、臺鐵、高鐵的圖示；點一下公車，會畫出它接下來要走的路線。點「找地圖中心附近」→ 在清單按「看板」，就能看到那一站的即時看板。
3. **轉乘站區**：在地圖上台北車站附近點大圓圈，會列出站區裡的臺鐵、高鐵、捷運、公車站牌和 YouBike。

## 之後每次使用

1. 打開 Docker Desktop。
2. 在 VS Code 終端機輸入 `docker compose up`（不用再加 `--build`）。
3. 打開 <http://localhost:5173>。
4. 用完在終端機按 `Ctrl + C` 停止。

## Windows 常見狀況

- **終端機說 `docker` 不是內部或外部命令**：Docker Desktop 沒有打開，或剛裝好還沒重新開機。
- **Docker Desktop 說要更新 WSL**：照它的提示按「更新」，或在「開始」搜尋「PowerShell」→ 右鍵「以系統管理員身分執行」→ 輸入 `wsl --update`，完成後重新開機。
- **`.env` 變成 `.env.txt`**：在檔案總管上方「檢視」勾選「副檔名」，就看得到真正的檔名，把 `.txt` 刪掉。用 VS Code 改名最不會出錯。
- **改了程式碼但網頁沒有變**：Windows 的資料夾掛進 Docker 時，有時收不到存檔通知。後端執行 `docker compose restart api`，前端在瀏覽器重新整理。
- **專案放在 OneDrive 同步的資料夾（例如「文件」有時會被 OneDrive 接管）**：可能出現檔案被鎖住的錯誤，建議放在 `C:\Users\你的名字\projects` 這類沒有同步的資料夾。
- **電腦變很慢**：Docker Desktop 預設可以用很多記憶體，用完 App 記得在終端機按 `Ctrl + C`，再到 Docker Desktop 按左下角的「Stop」或直接關掉。

## 有問題的時候

請把這些資訊給我（**不要包含 `.env` 的內容**）：

- 終端機最後 30 行左右的紅字或錯誤訊息（可以截圖）
- <http://localhost:8000/api/status> 和 <http://localhost:8000/api/db> 的畫面
- 查行程出錯時：<http://localhost:8000/api/journeys/raw?from_lat=25.0173&from_lon=121.5397&to_lat=25.0478&to_lon=121.5170> 的內容（臺大到臺北車站的原始回應，用來確認 TDX 的資料格式）
