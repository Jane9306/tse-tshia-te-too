# tse tshia te too 坐車地圖

（台語「坐車地圖」；專題名稱：即時大眾運輸轉乘地圖）

網際網路地理資訊系統期末專題。以德國 DB Navigator 為藍本的台灣公共運輸導航 App：輸入出發地和目的地，比較幾個跨運具行程（公車、捷運、輕軌、臺鐵、高鐵、YouBike），看轉乘時間軸，再搭配即時車輛地圖。手機可以「加入主畫面」當成 App 使用。

| 分頁 | 功能 |
|---|---|
| 查詢 | 輸入起訖點（車站、地址、地標、目前位置，或在地圖上點選）、選出發或抵達時間、**選項**（搭哪些交通工具、頭尾騎 YouBike、轉乘至少留幾分鐘）→ 行程比較（時間、即時誤點、轉乘次數、票價、行程色帶、更早／更晚的班次）→ 行程詳細時間軸，**每一段都有即時資訊**：公車幾分到站、捷運下一班、臺鐵誤點、YouBike 剩幾台；沿途停靠站；轉乘時間；**前一班誤點可能趕不上時提醒並一鍵找替代方案**；從任何一個轉乘站重新查；各種票價；停駛、異常通知 |
| 地圖 | 公車、捷運、臺鐵、高鐵、YouBike 的即時或推估位置（拉遠是有方向箭頭的小圓點，拉近是車子形狀的圖示）；**點公車畫出接下來的路線，點臺鐵、高鐵畫出整班車的路線和每站時刻**；車站圖層（PostGIS 查畫面範圍）；點任何一站看即時看板；轉乘站區 |
| 行程 | 儲存的行程（存在手機裡，沒網路也看得到）、常用地點（住家、學校、自訂） |

**第一次使用請看 [START.md](START.md)：一步一步的啟動說明。**

## 系統架構

```
手機／電腦瀏覽器（React + TypeScript + MapLibre GL，PWA）
        │  /api/...
        ▼
後端 API（Python FastAPI）── 金鑰只放在這裡
  ├─ 路線規劃 ─────→ TDX 公共運輸旅運規劃 API（全國、跨運具）＋ 資料庫票價表補票價
  ├─ 車站資料庫 ───→ PostgreSQL + PostGIS（依 ER 圖設計：各運具車站、路線、時刻表、班距、票價、轉乘站區）
  │                   └→ 地點搜尋找不到再查 TDX 地理編碼、OpenStreetMap Nominatim
  ├─ 站點即時看板、行程即時資訊 → 時刻表＋臺鐵誤點、捷運班距、公車預估到站、YouBike 車數
  ├─ 即時車輛位置 ──→ TDX 公車、臺鐵、捷運、YouBike（推算列車位置），順手存進資料庫（弱實體）
  └─ 快取 ─────────→ Redis（TDX 的靜態資料、查詢結果）
底圖：內政部國土測繪中心 臺灣通用電子地圖（WMTS）
```

全部用 Docker Compose 管理，一個指令啟動五個服務：

| 服務 | 用途 | 網址 |
|---|---|---|
| `web` | 前端開發伺服器（Vite），改程式會自動更新 | <http://localhost:5173> |
| `api` | 後端 API | <http://localhost:8000/docs> |
| `db` | PostGIS 車站資料庫 | （只給 api 用） |
| `redis` | 快取 | （只給 api 用） |

## 第一次啟動

### 需要準備

1. **Docker Desktop**
2. **TDX 金鑰（必要）**：到 [TDX 網站](https://tdx.transportdata.tw/)註冊會員、完成 Email 驗證，管理員審核通過後，在「會員中心 → 資料服務 → API 金鑰」取得 Client Id 和 Client Secret。

### 步驟

1. 解壓縮後，用 VS Code 打開 `taiwan-transit-map` 資料夾。
2. 把 `.env.example` 複製一份、改名成 `.env`，填入 TDX 金鑰。（從舊版升級：把舊的 `.env` 複製過來就好）
3. 在 VS Code 的終端機輸入：

   ```bash
   docker compose up --build
   ```

   第一次會下載 PostGIS、Redis、Node.js 的映像檔和前端套件，大約 3～10 分鐘。
4. 看到 `VITE ... ready` 和 `Uvicorn running` 之後，用瀏覽器打開 <http://localhost:5173>。
5. 打開 <http://localhost:8000/api/status>，確認 `"tdx": true`、`"redis": "已連線"`、`"postgis": "已連線"`。

要停止就在終端機按 `Ctrl + C`。之後再啟動只要 `docker compose up`（改了 `requirements.txt` 或 Dockerfile 才需要加 `--build`）。

**第一次啟動時**，後端會在背景建立車站資料庫（見下面「車站資料庫」），大約 45 次 TDX 呼叫，免費方案要排隊 **10 分鐘左右**。進度在 <http://localhost:8000/api/db>，網頁「地圖」分頁也會顯示。這段時間地點搜尋先用記憶體裡的車站清單，公車到站時間、轉乘站區要等資料庫建好才有。資料都有存檔，之後重新啟動只要幾秒。

### 組員各自執行

每個人都要自己準備 `.env`，建議各自申請 TDX 金鑰（免費額度是每把金鑰分開算）。`.env` 不要傳到群組或 GitHub。

## 路線規劃

### 我們自己補上的功能（TDX 旅運規劃沒有的）

| 功能 | 怎麼做的 | 程式 |
|---|---|---|
| 多運具組合（YouBike／走路 → 捷運、臺鐵 → 公車） | TDX 常常只給公車方案。所有方案都沒有軌道運具時，找出發地 3.5 公里內的軌道車站，700 公尺內走路、更遠就騎 YouBike（兩端都要有站），再請 TDX 規劃「車站 → 目的地」，兩段接起來 | `multimodal.py` |
| 行程路線照實際路線畫 | TDX 只給上下車站和沿途站牌，國道客運、長程列車中間沒停站就變成直線。打開行程時再補：公車用 TDX 公車路線線型（市區公車、公路客運）切出上下車站之間那段；臺鐵、高鐵、捷運沿著軌道線型一站一站接起來 | `shapes.py` |
| 進站、出站時間 | TDX 把「從出口走到月台」列成一段沒有路線名稱的大眾運輸，改成「進站 1 分」「出站 2 分」，不算搭車、也不算轉乘 | `maas.mark_station_legs` |
| 路線動態（公車）、列車時刻表 | 像「台灣等公車」：一條公車路線兩個方向、每一站還有幾分鐘、車子開到哪（TDX 預估到站一次拿整條路線）；臺鐵、高鐵整班車每一站的時刻與誤點後預估時間。從行程詳細或地圖上的車子打開 | `transit.bus_timetable`、`RouteSheet.tsx` |
| 點公車看每一站的時間 | TDX 預估到站裡找這台車（車牌）到後面每一站要幾秒；沒有列到的站，從前一站依距離（平均時速 18 公里、每站停 20 秒）推估 | `transit.plate_etas`、`MapView.busStopTimes` |
| 同名公車站牌合成一站 | TDX 每條路線、每個方向的站牌各一個代碼；同名、400 公尺內的合成一站，看板一次列出所有路線 | `places.group_records` |
| 一次看到更多方案 | TDX 每次給的方案有上限，自動接著問更晚的班次再合併 | `maas.plan` |
| 更早／更晚的班次 | 更晚：從最後一班出發後 1 分鐘再查；更早：改用「在最早那班抵達前到」查 | `App.tsx` |
| 轉乘至少留幾分鐘 | 算出每個方案最緊的一次轉乘（兩班車之間扣掉走路），太趕的濾掉 | `maas.transfer_slack` |
| 轉乘可能來不及 | 前一班（臺鐵）現在誤點，扣掉走路後剩不到 1 分鐘就提醒，一鍵從下車站、用預估抵達時間重新查 | `JourneyDetail.tsx` |
| 從這站重新查 | 錯過車時，從行程中的任何轉乘站用現在的時間重新規劃 | `App.tsx` 的 `replan` |
| 沿途停靠站 | 解析 TDX 回應裡的 intermediateStops，去掉重複的上車站 | `maas._via` |
| 列車停靠站與路線 | 點地圖上的臺鐵、高鐵，用當天時刻表＋即時誤點算出每站預估時間，沿軌道畫出整條路線 | `rail.train` |


路線規劃用 **TDX 公共運輸旅運規劃 API**（`https://tdx.transportdata.tw/api/maas/routing`），涵蓋全國的公車、臺鐵、高鐵、捷運、輕軌、纜車、渡輪和公共自行車。官方文件寫明呼叫次數和流量都不計入會員額度。

後端（`backend/app/maas.py`）把 TDX 的回應整理成前端用的格式：每個方案有出發、抵達時間、轉乘次數、步行距離、票價，以及每一段的運具、路線、往哪裡、上下車站、路線形狀。臺鐵的段落會再用臺鐵即時動態補上誤點分鐘數。

### 第一次跑起來要檢查的事

TDX 旅運規劃的完整參數文件在 TDX 網站的 Swagger 頁面，我們是依照找到的實際使用案例寫的。第一次查詢後如果出錯或結果怪怪的：

1. 打開除錯網址看 TDX 的原始回應，例如（臺大 → 臺中車站）：
   <http://localhost:8000/api/journeys/raw?from_lat=25.0173&from_lon=121.5397&to_lat=24.1372&to_lon=120.6858>
2. 對照 `backend/app/maas.py` 開頭說明的欄位（`routes`、`sections`、`departure`、`transport`……）。欄位名稱不一樣，就改 `parse_leg`、`parse_journey` 這幾個函式。
3. 常見錯誤：
   - 出發時間太接近現在會被拒絕：把 `.env` 的 `MAAS_DEPART_MARGIN_MIN` 調大。
   - 想只查某些運具：到 TDX 網站的旅運規劃 API 說明查運具代碼，填在 `MAAS_TRANSIT`。
   - 「指定抵達」如果 TDX 不支援，會顯示錯誤訊息，改用「指定出發」。
   - 想一次看到更多方案：TDX 每次給的方案有上限，程式會接著問更晚出發的班次再合併。`.env` 的 `MAAS_QUERIES` 是一次搜尋最多問幾次（預設 2，每次都佔用「每分鐘 5 次」的速度上限），`MAAS_TOP_MAX` 是每次要幾個（最多 10）。

測試資料在 `backend/tests/test_maas.py`，改了解析方式記得一起更新。

### 地點搜尋

輸入框邊打字邊查 PostGIS 裡的車站與站點（臺→台、「車站」「站」不影響結果，例如打「台北車站」會找到臺鐵臺北、高鐵台北、捷運台北車站）。車站裡找不到時，按 Enter 或選「查地址或地標」：

- 看起來像地址（有路、街、號或數字）→ 先問 TDX 地理編碼（免費）
- 看起來像地標（例如「臺灣大學」）→ 先問 OpenStreetMap 的 Nominatim（志工維護的免費服務，規定每秒最多 1 次，所以只在按下搜尋時才呼叫）

想加更多縣市的公車、YouBike：在 `.env` 改 `DB_CITIES`（例如 `Taipei,NewTaipei,Taoyuan`），重新啟動。公車資料很大（免費方案每 150 MB 流量算 1 點），一次加一兩個縣市就好。

## 車站資料庫（依 ER 圖設計）

資料表定義在 `backend/app/schema.sql`，由 `docs/er-model.png` 的 ER 圖轉換而來，對照表見 [docs/database.md](docs/database.md)。
資料由 `backend/app/catalog.py` 從 TDX 下載、整理後存入：

| 範圍 | 內容 |
|---|---|
| 全台 | 臺鐵、高鐵車站；時刻表（每天自動更新，主鍵是「車次＋營運日」，保留 8 天）；高鐵各車廂、票種票價 |
| 雙北（`DB_CITIES`、`DB_METRO_OPERATORS`） | 臺北捷運、新北環狀線、淡海輕軌、安坑輕軌、機場捷運的車站、路線、站序、各方向班距、首末班、出口（含電梯）、各票種票價；臺北市、新北市的公車路線、站牌、首末班、YouBike 站 |
| 自動計算 | **轉乘站區**：軌道車站距離 250 公尺內的連成同一區（例如臺北站區＝臺鐵臺北、高鐵台北、捷運 BL12、R10），再把 300 公尺內的公車站牌、YouBike 站歸到最近的站區；**轉乘路徑**：站區裡兩兩軌道車站的步行時間（捷運同站換線用 TDX 官方時間） |
| 即時紀錄（弱實體） | 公車位置、YouBike 車數（最近 `LIVE_HISTORY_HOURS` 小時）、臺鐵即時動態（跟著時刻表保留 8 天）、公車預估到站、營運通阻 |

手動重建：`docker compose exec api python -m app.seed`。想直接看資料表，可以用 `docker compose exec db psql -U transit -d transit`，例如 `SELECT name_zh, member_count FROM transfer_hub ORDER BY member_count DESC LIMIT 10;`。

## 站點即時看板

點地圖上的車站（或「附近站點」的「看板」）會打開即時看板：

| 站點 | 看板內容 | TDX 用量 |
|---|---|---|
| 臺鐵 | 接下來 4 小時的班次、預定時間、目前誤點 | 不另外花（和地圖共用時刻表、即時動態） |
| 高鐵 | 接下來的班次（只有時刻表） | 不另外花 |
| 捷運、輕軌 | 每個方向下一班大約幾分鐘、班距、首末班；出口清單（標出有電梯的） | 不另外花（和地圖共用班距資料） |
| 公車站牌 | 每條路線還有幾分鐘到站、尚未發車、末班已過、起點首末班 | 每個站牌每 30～60 秒 1 次 |
| YouBike | 可借、可還、電輔車，加上資料庫記錄的最近 6 小時可借車數曲線 | 不另外花（和地圖共用） |
| 轉乘站區 | 站區裡每個車站的看板、站內轉乘步行時間，加上公車站牌、YouBike 清單和步行時間 | 同上 |

臺鐵、高鐵、捷運有停駛或異常時，看板和行程最上面會顯示**營運通阻**（只在打開看板、行程時查，5～15 分鐘更新一次）。

行程詳細也會在每一段底下顯示即時資訊（出發前 2 小時內才查，避免浪費額度）。

## 即時地圖

| 圖層 | 位置是怎麼來的 | 更新 |
|---|---|---|
| 公車 | 車上 GPS，真的即時位置。雙北用市政府的公車開放資料（不花 TDX 額度），其他縣市用 TDX | 雙北約 20 秒；其他縣市免費方案約 1 分鐘 |
| YouBike | 站點位置＋即時可借、可還數量 | 免費方案約 2 分鐘 |
| 捷運輕軌 | 臺北捷運有設定會員 API 時，用它的秒級「列車到站資訊」推回每一台車；其他系統用 TDX 逐班時刻表（車站時刻表）推出每一班車，沒有時刻表的用班距；高雄捷運、高雄輕軌再用「到站看板」校正 | 位置每 15 秒重算；北捷 API 每 20 秒抓一次 |
| 臺鐵 | 即時動態（在哪一站、誤點幾分）加上時刻表推算 | 位置每 15 秒重算 |
| 高鐵 | 只有時刻表，完全是推算 | 位置每 15 秒重算 |

地圖拉遠時，每台車是一個小圓點；拉近之後換成車子的樣子（高鐵是尖頭的高鐵、臺鐵是電聯車、捷運是方頭列車、輕軌有集電弓、公車是公車），車頭朝著行進方向；再拉近，圖示旁會標出路線或車次（例如「307」「自強 172」「板南線」）。顏色比較淡的車代表沒有即時資料可以校正，只靠時刻表或班距推估。開了臺鐵、高鐵或捷運圖層，地圖也會畫出那幾條路線。

**點一下公車**，地圖會畫出這台車接下來要走的路線（綠色）和沿途站牌，已經開過的部分變成灰色；彈出框會寫「往哪裡」「下一站」和「還有幾站到終點」。站牌來自車站資料庫的 BUS_ROUTE_STOP，路線形狀來自 TDX 公車路線線型（每條路線抓一次，存檔 30 天）。

車子的剪影定義在 `frontend/src/lib/vehicles.ts`，地圖圖示和行程卡片上的小車子用的是同一組。

公車、YouBike、捷運只抓「縣市」選單選的那一區；查詢行程後會自動切到出發地的縣市。

### 臺鐵、捷運有沒有真正的即時位置？

查過的結果（2026 年 12 月）：

- **臺鐵**：沒有公開的列車 GPS。TDX 的「臺鐵列車即時位置動態」是車站層級的資料：列車在哪一站、進站中／在站上／已離站、誤點幾分，約 30 秒更新。我們用的就是這份（`v3/Rail/TRA/TrainLiveBoard`）。
- **臺北捷運**：已經接上臺北捷運公司的會員 API（見下面「臺北捷運公司 API」）。
- **高鐵**：沒有即時位置，只有時刻表。

軌島（railisland.tw）也是同樣的做法：臺鐵用時刻表加上 TDX 即時誤點，捷運用官方到站看板校正。

### 其他可以接的資料（參考軌島的資料來源）

| 資料 | 現在 | 說明 |
|---|---|---|
| TDX 捷運車站時刻表（逐班） | ✅ 已接 | 北捷、機捷、新北捷、中捷、高捷都有；捷運列車改成依這份推估 |
| 臺北捷運會員 API（列車到站資訊，秒級倒數） | ✅ 已接 | 見下一節「臺北捷運公司 API」 |
| 雙北公車開放資料（`tcgbusfs.blob.core.windows.net` 的 `blobbus`、`ntpcbus`） | ✅ 已接 | 見下一節 |
| 新北捷運官網列車動態、桃捷擁擠度 | 先不接 | 是官網網頁，不是正式 API，格式隨時可能改 |
| OpenStreetMap 鐵道線型（Overpass） | 先不接 | TDX 的 Shape 已經沿著軌道畫，差別不大 |
| OpenFreeMap、Esri 衛星影像底圖 | ✅ 已接 | 底圖選單裡的「OpenFreeMap 街道圖」「OpenFreeMap 淺色」「Esri 衛星影像」，都不用金鑰 |

### 推估怎麼做得更準

1. **誤點校正**：臺鐵即時動態說「晚 5 分」，就拿 5 分鐘前的時間去對時刻表；說「已離開 A 站」就一定在 A 站之後。
2. **沿著軌道走**：兩站之間的位置吸附在 TDX 的鐵路線型上，不是畫直線（`geo.py` 的 `TrackSnapper`）。
3. **加減速曲線**（`motion.py`）：列車出站要加速、進站要減速，不是等速前進。用梯形速度曲線（高鐵 0.5、臺鐵 0.6、捷運 0.9 公尺/秒²）把「時間過了幾成」換成「距離走了幾成」，剛出站和快進站時的位置會準很多。
4. **方向**：箭頭和圖示的方向是軌道在列車所在位置的切線方向，彎道上也會跟著轉。
5. **捷運看板校正**：見下一節。

### 臺北捷運公司 API

臺北捷運公司的會員 API 要申請帳號密碼（申請表、企劃書寄 api@metro.taipei）。我們用的是「列車到站資訊」（`TrackInfo.asmx` 的 `getTrackInfo`）：一次呼叫就有北捷每一站、每個方向下一班車的終點和「還有幾分幾秒到」。

程式每 20 秒抓一次，把每一筆倒數換回「這台車現在在哪裡」：每一台在跑的車，一定是它前方那一站的「下一班車」，所以全部的車都推得回來。北捷有了這份資料，地圖上就只畫這些車，不再用時刻表補；車站看板也改用秒級的倒數。抓不到（帳號密碼錯、服務暫停）時，自動改回 TDX 時刻表推估。

站名對車站代碼用的是北捷提供的「車站代碼表」（和 TDX 的 BL12、R10 這套代碼一樣）。忠孝復興站往南港展覽館的車，文湖線、板南線都有，資料裡沒有寫哪一條線，程式看前後幾筆（同一條線會排在一起）判斷。

**設定**：在 `.env` 填

```
TRTC_USERNAME=申請時填的 email
TRTC_PASSWORD=通知信裡的密碼
```

存檔後重新 `docker compose up`，打開 `http://localhost:8000/api/trtc/check`：`ok` 是 true、`mapped` 接近 `rows` 就是成功；`unknown_names` 會列出對不到代碼的站名。這個頁面不會顯示帳號密碼。

**使用規範**：帳號密碼不得提供第三方使用，所以只放在申請人自己電腦的 `.env`，不要傳給組員、不要上傳 GitHub、不要貼給 AI。組員的電腦沒有填也能跑，北捷會改用時刻表推估。依通知信，**完成開發後要寄信到 api@metro.taipei，回饋成果網址、App 名稱和功能截圖**。

同一份 API 文件裡還有車廂擁擠度（板南線、文湖線、高運量各線）、車站 YouBike、停車場、置物櫃等，之後可以再接。

### 雙北公車開放資料

臺北市、新北市政府把整個縣市的公車動態放成檔案，不用金鑰、不算 TDX 的額度，一次下載就是全部的車：

| 檔案 | 內容 | 我們拿來做什麼 |
|---|---|---|
| `GetBusData.gz` | 每台公車的 GPS、時速、方向 | 即時地圖的公車（約 20 秒更新） |
| `GetEstimateTime.gz` | 每一站還有幾秒到 | 站牌看板、轉乘站區看板、行程即時資訊 |
| `GetBusEvent.gz` | 每台公車在哪一站、進站或離站 | 公車路線動態頁的車子位置 |
| `GetStop.gz`、`GetRoute.gz` | 站牌（屬於哪條路線、方向、站序）、路線名稱 | 把上面的代碼對成站名、路線名（半天重抓一次） |

網址是 `https://tcgbusfs.blob.core.windows.net/blobbus/檔名`（臺北市）和 `…/ntpcbus/檔名`（新北市），欄位說明見臺北市公共運輸處的「Data.Taipei 平台 API 說明文件」。

TDX 的雙北公車資料就是從這裡轉過去的，站牌、路線代碼一樣，只差前面的 `TPE`、`NWT`。程式第一次下載時，會拿資料庫裡（TDX）的站名跟開放資料同代碼的站名比對；一樣的不到八成，就自動停用、全部改回 TDX。下載失敗時也會自動改問 TDX。比對結果看 `http://localhost:8000/api/status` 的 `city_bus_open`。不想用的話，在 `.env` 設 `CITY_BUS_OPEN=0`。

只有「點一台公車看它到後面每一站的時間」還是問 TDX，因為開放資料的預估到站沒有車牌。

### 即時地圖的捷運位置怎麼推估

捷運沒有公開的列車 GPS。TDX 有三種資料可以用：「站間行駛時間」、「班距」（例如 07:00–09:00 每 3 分鐘一班），和「車站時刻表」（每一站、每個方向、每一班車幾點開）。

- **依逐班時刻表推估（有時刻表的系統）**：TDX 的車站時刻表是「一站一站」列的，沒有車次編號，所以程式沿著路線把各站時刻串成一班一班的車：開往同一個終點、時刻又剛好等於「上一站時刻＋站間時間」的，就是同一班車；對不上的，就是從這站才開出的車。這樣區間車（例如只開到大安的淡水信義線）、尖峰加班車、首末班車都會出現，班次也跟真的時刻表一樣多。星期幾用哪一份時刻表依照 TDX 的服務日，凌晨還沒收班的車算在前一天。
- **依班距推估（沒有時刻表時的備案）**：假設列車從班距時段開始時整齊發車。班次之間的間隔大致對，但區間車、加班車都不會出現，每班車的時間點也可能差幾分鐘。舊版只用這個方法，所以捷運看起來少了很多班。
- **用到站看板校正（預設高雄捷運、高雄輕軌）**：看板說「A 站往 X 方向的下一班車再 3 分鐘到」，加上已知列車從起點開到 A 站要幾分鐘，就能反推這班車是幾點發車的，再算出它現在的位置。好幾站的看板會指向同一班車，程式會合併成一列。這個做法參考了[軌島](https://railisland.tw/)。

高捷和高雄輕軌的看板會列出每一站的下一班車，所以可以完全由看板推回所有列車；北捷的看板只列出快進站的車，校正後還要用時刻表補上其他列車（時刻表上的車如果和看板推回的車相差不到 1.5 分鐘，就當作同一班，只畫一次）。要校正哪些系統，在 `.env` 的 `METRO_LIVE_OPERATORS` 設定。

底圖預設是內政部國土測繪中心的「臺灣通用電子地圖」，可以切換灰階、彩色、衛星影像、OpenStreetMap、OpenFreeMap（向量地圖，深色模式自動換深色樣式，地名優先顯示中文）、Esri 衛星影像和 Google 地圖。點地圖上任何地方，可以選「從這裡出發」或「到這裡」。

### Google 地圖底圖（選填）

底圖選單裡有兩種 Google 底圖：

- **Google 地圖／衛星・課堂網址**：課堂教的寫法，直接接 `https://mt0~3.google.com/vt/lyrs=m&x={x}&y={y}&z={z}`（衛星加道路是 `lyrs=y`），不用金鑰，選了就能用。這不是 Google 公開的 API，Google 的使用條款不允許，隨時可能被擋；課堂展示用沒問題，正式上線請改用下面的金鑰版。
- **Google 地圖／衛星・金鑰版**：Google 官方的 [Map Tiles API](https://developers.google.com/maps/documentation/tile)，要申請金鑰。

1. 到 [Google Cloud Console](https://console.cloud.google.com/) 建立專案，綁定帳單帳戶（需要信用卡；2D 地圖圖磚每個月前 100,000 次免費）。
2. 在「API 和服務」啟用 **Map Tiles API**。
3. 「憑證」→ 建立 API 金鑰；建議把「API 限制」設成只能用 Map Tiles API。
4. 填進 `.env` 的 `GOOGLE_MAPS_API_KEY`，重新執行 `docker compose up`。

### Google 路線規劃（選填）

TDX 旅運規劃不夠聰明時（只給公車、走很遠），可以讓 App 同時問 Google 的 [Routes API](https://developers.google.com/maps/documentation/routes/transit-route)（大眾運輸模式），兩邊的方案合在一起，Google 的方案標「Google」。用同一把 `GOOGLE_MAPS_API_KEY`，在 Google Cloud 多啟用 **Routes API** 就好；不想用的話 `.env` 設 `GOOGLE_ROUTES=0`。程式在 `backend/app/google_routes.py`。

Google 規定 Routes API 的結果如果畫在地圖上，必須是 Google 地圖。所以打開 Google 的方案時，地圖會自動換成 Google 底圖（需要同一把金鑰也啟用 Map Tiles API）；Google 底圖拿不到時，就只顯示文字行程、不畫路線。

後端用金鑰換一個 session（`backend/app/googlemaps.py`），前端再用它抓圖磚。沒填金鑰時，選單上的 Google 選項會是灰色不能選。這把金鑰跟 TDX 金鑰一樣只放在 `.env`，不要上傳 GitHub。

## TDX 免費方案的限制

TDX 免費方案（一般會員）的限制很嚴，實際數字以 [TDX 方案說明](https://tdx.transportdata.tw/pricing) 為準：

- 每把金鑰**每分鐘最多 5 次**呼叫。
- **每個月約 4,500 次**（每月 3 點，每 1,500 次呼叫或 150 MB 流量算 1 點），用完就停到月底。

程式為了配合這個限制做了這些事：

- **排隊**：所有 TDX 呼叫排隊送出，不會超過每分鐘 5 次。公車、台鐵即時動態這類即時資料可以插隊。
- **存檔**：車站、路線線型、班距、捷運車站時刻表、每天的臺鐵高鐵時刻表存在 `tdx-cache/`，一週到一個月才重抓一次。
- **只抓選到的地區**：即時地圖的捷運、輕軌只抓目前縣市那一區，不會一次抓全台八個系統。
- **路線規劃不算額度**：TDX 旅運規劃的官方文件寫明不計入次數和流量，查行程不會用掉免費額度（仍會排隊）。
- **雙北公車不用 TDX**：雙北的公車位置、站牌預估到站、路線動態改用市政府的開放資料（見「雙北公車開放資料」），完全不花 TDX 額度。
- **即時資料放慢**：其他縣市的公車、台鐵即時動態約 1～1.5 分鐘更新一次，YouBike 約 2 分鐘。
- **切到別的分頁就暫停更新**。

**看用量**：「地圖」分頁最下面會顯示這台電腦今天、本月呼叫 TDX 的次數（程式自己算的）。官方的數字在 TDX 網站會員中心的「使用統計」。大約估算：開著地圖一小時約用 100 次，一個月的額度大概夠開地圖 40 小時。組員共用同一把金鑰的話，額度也是共用的，建議每個人各自申請。

**額度不夠時**：

1. 請老師協助（計畫書「其他問題與需協助事項」已經寫了 TDX 額度的問題）。
2. 升級付費方案。升級後**不用改程式**：TDX 會在回應裡告訴程式新的速度上限，程式會自動加快，即時資料也會恢復 20～60 秒更新。

## 在手機上當 App 用

手機安裝 App 和使用「目前位置」都需要 **https** 網址：

```bash
# 1. 建置正式版前端（產生 frontend/dist，之後 http://localhost:8000 也能直接用）
docker compose run --rm web npm run build

# 2. 開 Cloudflare 免費通道
docker compose --profile share up
```

終端機會出現一行 `https://xxxx-xxxx.trycloudflare.com`，用手機打開：

- **Android（Chrome）**：選單 →「安裝應用程式」或「加到主畫面」。
- **iPhone（Safari）**：按「分享」→「加入主畫面」。

注意：這個網址**任何人拿到都能連**，而且會用到你的 TDX 額度，測完就按 `Ctrl + C` 關掉。每次重開網址都會不一樣，期末展示前建議部署到固定網址。改了前端要重新 `npm run build`。

## 資料紀錄與分析

計畫書的兩項分析需要連續 7 天的資料，由資料紀錄器在背景自動記錄。

### 開始記錄

```bash
docker compose --profile record up -d recorder
```

`-d` 代表在背景執行，關掉終端機也會繼續記錄（電腦要保持開機、不能睡眠）。常用指令：

```bash
docker compose logs -f recorder    # 看紀錄情況（Ctrl + C 離開，不會停止紀錄）
docker compose stop recorder       # 停止紀錄
```

正常的話，每分鐘會出現一行像 `台鐵變動 37` 的訊息，每 5 分鐘多一段 `YouBike Taipei 1512`（記錄了幾個站）。

### 記錄了什麼

資料存在 `records/` 資料夾，每天一個子資料夾，都是 CSV，Excel 和 QGIS 都打得開：

| 檔案 | 內容 | 用在 |
|---|---|---|
| `tra_liveboard.csv` | 台鐵列車到站、離站、誤點改變的時刻（只記有變化的） | 分析一 |
| `tra_timetable.json` | 當天的台鐵時刻表 | 分析一 |
| `youbike_<縣市>.csv` | 各站可借、可還數量，每 5 分鐘一次 | 分析二 |
| `youbike_stations_<縣市>.csv` | YouBike 站點座標 | 分析二 |
| `metro_board_<系統>.csv` | 捷運到站看板（選用，在 `.env` 設 `RECORD_METRO_BOARDS=KRTC`） | 驗證捷運推估 |

`records/static/` 放台鐵車站和路線線型，只需要存一次。

預設設定一天約用 2,000 次 TDX 呼叫（台鐵每分鐘 1 次、兩個縣市的 YouBike 各每 5 分鐘 1 次），紀錄器啟動時會印出估計的每日用量。

**免費方案記不滿 7 天**：每月約 4,500 次的額度，用預設設定 2～3 天就會用完，而且網頁也會跟著停到月底。可以選：

| 做法 | `.env` 設定 | 一天用量 | 代價 |
|---|---|---|---|
| 取得更高額度再記 7 天（建議） | 預設 | 約 2,000 次 | 需要老師協助或付費方案 |
| 只記台鐵、每 3 分鐘一次，記 7 天 | `RECORD_TRA_SECONDS=180`、`RECORD_YOUBIKE_CITIES=`（留空） | 約 480 次 | 到站時間精度變成約 3 分鐘；沒有 YouBike 資料；當月網頁幾乎不能用 |
| 每分鐘記，但只記 2 個平日 | `RECORD_YOUBIKE_CITIES=`（留空），2 天後停止 | 約 1,440 次 | 樣本少，看不出週間差異 |

紀錄器和網頁用同一把金鑰時，每分鐘 5 次的上限也是共用的，兩個同時開會一直排隊。

### 分析一：台鐵推估誤差

記錄至少一天後執行：

```bash
docker compose run --rm recorder python -m app.analyze_tra
# 只分析某幾天：
docker compose run --rm recorder python -m app.analyze_tra --from 2026-12-01 --to 2026-12-07
```

比較兩種推估方式在列車實際到站那一刻的誤差：

- **A 只用時刻表**：假設每班車都準點。
- **B 加上即時誤點**：用列車上一次回報的誤點分鐘數推算，也就是地圖目前的做法。

「實際到站時間」是台鐵即時動態第一次回報這班車「進站中」或「在站上」的時間，精度約 1 分鐘。結果存在 `records/analysis/`：

| 檔案 | 內容 |
|---|---|
| `tra_error_events.csv` | 每一次到站一列：預定時間、實際時間、兩種方法的誤差（分鐘、公尺） |
| `tra_error_summary.csv` | 整體與各車種的平均、中位數、90 百分位誤差，以及 1 分鐘內的比例 |
| `tra_error_segments.geojson` | 每個站間區段的平均誤差，沿鐵路畫成線。拖進 QGIS，用 `mean_abs_min_a` 或 `improvement_min` 分級設色，就是誤差地圖 |

### 分析二：YouBike 轉乘可及性

改用 TDX 旅運規劃後，可以這樣做：從各捷運站周邊取一批起訖點，分別查「可以騎 YouBike」和「只能走路」的行程，比較旅行時間差多少，再畫成地圖。因為旅運規劃不計入 TDX 額度，可以查比較多組。程式之後再補（需要先在 TDX 文件確認 YouBike 的參數）。

## 修改程式

- 改 `frontend/src/` 裡的檔案：存檔後 <http://localhost:5173> 會自動更新。
- 改 `backend/app/` 裡的檔案：存檔後伺服器會自動重啟。如果在 Windows 上沒有自動重啟，執行 `docker compose restart api`。
- 改 `backend/requirements.txt`：要重新執行 `docker compose up --build`。
- 改 `frontend/package.json`（加套件）：執行 `docker compose run --rm web npm install`，再重新啟動。

### 分工時各自負責的檔案

| 工作 | 主要檔案 |
|---|---|
| 路線規劃、地點搜尋（後端） | `backend/app/maas.py`、`places.py`、`geocode.py`、`store.py` |
| 資料庫（ER 圖、資料表、匯入） | `backend/app/schema.sql`、`catalog.py`、`seed.py`、`db.py`、`history.py` |
| 看板、行程即時資訊 | `backend/app/boards.py`、`frontend/src/components/StationBoard.tsx` |
| 即時資料（後端） | `backend/app/tdx.py`、`transit.py`、`rail.py`、`metro.py` |
| 前端 App | `frontend/src/`：`App.tsx` 是入口，畫面在 `components/`，顏色和版面在 `styles.css` |
| 空間分析 | `backend/app/recorder.py`、`analyze_tra.py`、`records/` 的輸出 |

### 測試

```bash
docker compose exec api python tests/run_tests.py      # 後端（全部用模擬資料，不會用到 TDX 額度）
docker compose run --rm web npm run typecheck          # 前端型別檢查
```

## 測試每支 API

打開 <http://localhost:8000/docs>，每支 API 都可以按「Try it out」直接看回傳的資料。

| 網址 | 內容 |
|---|---|
| `/api/status` | 金鑰、Redis、PostGIS 的狀態，TDX 用量 |
| `/api/journeys?from_lat=…&from_lon=…&to_lat=…&to_lon=…` | 路線規劃（可加 `when=2026-12-05T08:30`、`arrive_by=true`） |
| `/api/journeys/raw?…` | 除錯用：TDX 旅運規劃的原始回應 |
| `/api/places/search?q=公館` | 地點搜尋（加 `&geocode=true` 也查地址、地標） |
| `/api/places/nearby?lat=25.0147&lon=121.5343` | 附近的車站與站點 |
| `/api/places/in-view?west=121.50&south=25.03&east=121.53&north=25.06` | 地圖畫面範圍內的車站（可加 `kinds=tra,metro,bus`） |
| `/api/board?id=hub-tra-1000` | 站點即時看板（代碼例如 `tra:1000`、`metro:TRTC:BL12`、`bus:TPE15386`、`bike:TPE500101001`） |
| `POST /api/journeys/live` | 行程每一段的即時資訊（在 /docs 頁面可以試） |
| `/api/bus/trail?plate=…` | 某台公車最近的軌跡（資料庫紀錄） |
| `/api/db` | 車站資料庫建置進度、每張表的筆數 |
| `/api/alerts?operators=TRA,THSR,TRTC` | 營運通阻 |
| `/api/trtc/check` | 檢查臺北捷運 API 帳號能不能用（不顯示帳號密碼） |
| `/api/bus?city=Taipei`、`/api/bike?city=Taipei` | 公車位置、YouBike 站 |
| `/api/metro/positions?city=Taipei` | 捷運、輕軌列車（推估） |
| `/api/rail/positions?system=tra` | 臺鐵列車（`system=thsr` 是高鐵） |
| `/api/lines?city=Taipei` | 鐵道、捷運路線與車站 |

第一次向 TDX 下載資料時，API 會先回 503 和 `{"loading": true, "message": "…"}`，下載在背景繼續，過一下再打開就有資料。

## 資料夾結構

```
taiwan-transit-map/
├── docker-compose.yml     啟動設定（前端、後端、PostGIS、Redis、紀錄器、手機通道）
├── Dockerfile             後端怎麼打包成容器
├── START.md               第一次啟動的步驟
├── .env.example           金鑰與設定範本（複製成 .env 再填）
├── docs/                  ER 圖（png、drawio）、資料表對照
├── tdx-cache/             TDX 資料存檔（Redis 的備份；自動產生，可以整個刪掉）
├── records/               資料紀錄與分析結果（自動產生）
├── backend/
│   ├── requirements.txt   Python 套件清單
│   ├── tests/             自動測試（模擬資料）
│   └── app/
│       ├── main.py        API 路由入口，從這裡開始讀
│       ├── config.py      讀取金鑰與設定
│       ├── maas.py        路線規劃（TDX 旅運規劃）
│       ├── polyline.py    解開路線形狀的壓縮格式
│       ├── schema.sql     資料表（由 ER 圖轉換）
│       ├── catalog.py     從 TDX 建立車站資料庫、計算轉乘站區
│       ├── seed.py        啟動時建立資料庫、每天更新時刻表
│       ├── history.py     即時資料存進資料庫（公車位置、YouBike 車數……）
│       ├── boards.py      站點即時看板、行程每一段的即時資訊、票價
│       ├── alerts.py      營運通阻（臺鐵、高鐵、捷運）
│       ├── places.py      地點搜尋、附近站點、畫面範圍內的車站
│       ├── geocode.py     地址、地標查座標
│       ├── db.py          PostGIS 連線
│       ├── store.py       Redis 快取（連不上就改存檔案）
│       ├── tdx.py         連線 TDX（換 Token、排隊限速、用量）
│       ├── cache.py       記憶體快取
│       ├── transit.py     公車、YouBike
│       ├── rail.py        臺鐵、高鐵位置推算，以及路線圖
│       ├── metro.py       捷運、輕軌位置推估
│       ├── geo.py         地理計算：解析線型、把位置吸附到軌道上
│       ├── recorder.py    資料紀錄器
│       └── analyze_tra.py 分析一：臺鐵推估誤差
└── frontend/
    ├── package.json       前端套件清單
    ├── vite.config.ts     開發伺服器設定（/api 轉給後端）
    ├── index.html
    ├── public/            App 圖示、manifest、service worker
    └── src/
        ├── App.tsx        整個 App 的狀態與版面
        ├── api.ts         呼叫後端
        ├── types.ts       資料格式
        ├── styles.css     外觀
        ├── lib/           時間格式、運具顏色、瀏覽器儲存、即時資料
        └── components/    查詢表單、地點輸入、行程列表、行程詳細、地圖、即時面板、站點看板、我的行程
```

## 常見問題

**網頁說「還沒設定 TDX 金鑰」**
確認 `.env` 檔名正確（不是 `.env.txt`），金鑰前後沒有多餘空白，改完要重新執行 `docker compose up`。

**http://localhost:5173 打不開**
第一次啟動 `web` 要下載套件，看終端機有沒有出現 `VITE ... ready`。如果出現 `npm ERR`，執行 `docker compose run --rm web npm install` 看完整錯誤。

**查行程出現錯誤訊息**
先看「路線規劃 → 第一次跑起來要檢查的事」，用 `/api/journeys/raw` 看 TDX 的原始回應。

**看板顯示「這個站區還沒有資料」、行程的公車段落說「需要車站資料庫」**
車站資料庫還在建置，打開 <http://localhost:8000/api/db> 看進度（`progress.done / total`）。`warnings` 有內容代表某一步沒抓到，通常是額度或網路問題，重新啟動會再試一次。

**`/api/status` 顯示 PostGIS 或 Redis「連不上」**
App 還是能用（改用記憶體和檔案）。確認 `docker compose ps` 裡 `db`、`redis` 都是 running；第一次啟動資料庫要等 10～20 秒。

**面板一直顯示「正在向 TDX 下載資料」**
第一次啟動正常會這樣，免費方案每分鐘只能抓 5 筆。排隊數字有在減少就是正常的。

**出現「呼叫太頻繁（429）」**
可能是這個月的免費額度用完了，到 TDX 會員中心的「使用統計」確認。也可能是紀錄器和網頁同時在跑、或好幾台電腦共用同一把金鑰。

**手機上的 App 沒有更新**
改了前端要重新 `npm run build`。App 有網路時會先抓新版；還是舊的，就把 App 完全關掉再打開。

## 下一步

1. **確認 TDX 旅運規劃的回應格式**：第一次跑起來後用 `/api/journeys/raw` 對照，必要時調整 `maas.py`。
2. **分析二**：用旅運規劃比較有沒有 YouBike 的旅行時間（見上面）。
3. **轉乘提醒**：行程的即時資訊已經有臺鐵誤點、公車到站；下一步是比較誤點和轉乘時間，提醒「可能趕不上」並建議下一班。
4. **部署到固定網址**：期末展示時，把 Docker 容器放到雲端主機或系上伺服器。

## 資料使用聲明

- 公共運輸資料、旅運規劃、地理編碼介接「交通部 TDX 平臺」，依政府資料開放授權使用。
- 底圖：© 內政部國土測繪中心「臺灣通用電子地圖」與正射影像（WMTS）；切換成 OpenStreetMap 時為 © OpenStreetMap 貢獻者。切換成 Google 地圖時為 © Google（Map Tiles API）。
- 臺北捷運列車到站資訊：臺北捷運公司 API（會員授權使用）。
- 雙北公車動態：臺北市政府交通局（公共運輸處）、新北市政府交通局公車動態資訊，依政府資料開放授權條款使用。
- 底圖：OpenFreeMap（© OpenMapTiles，資料來自 © OpenStreetMap 貢獻者）；Esri World Imagery（Esri、Maxar、Earthstar Geographics、GIS User Community）。
- 地標查詢：OpenStreetMap Nominatim（© OpenStreetMap 貢獻者，ODbL 授權）。
- 捷運位置以到站看板校正、以逐班時刻表推估的做法，參考軌島（railisland.tw）。
- 介面的版面邏輯（查詢卡片、依時間比例的行程色帶、更早／更晚的班次、轉乘時間）參考德國 DB Navigator；顏色、圖示是本專題自己設計的。
