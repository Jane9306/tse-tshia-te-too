# tse tshia te too 坐車地圖（PHP 版）

（台語「坐車地圖」；專題名稱：即時大眾運輸轉乘地圖）

網際網路地理資訊系統期末專題。以德國 DB Navigator 為藍本的台灣公共運輸 App：輸入出發地和目的地，比較幾個跨運具行程（公車、捷運、輕軌、臺鐵、高鐵、YouBike），再搭配即時車輛地圖。

這一版照課堂的方法寫：

| 部分 | 用什麼 | 對應講義 |
|---|---|---|
| 開發環境 | VS Code、Git、Docker（PHP 內建伺服器 `php -S`） | Development environment |
| 網頁 | HTML、CSS、JavaScript、jQuery（`$.ajax` 呼叫 PHP） | HTML、CSS、JavaScript、jQuery |
| 地圖 | OpenLayers（CDN 版 `ol.js`）、國土測繪中心 WMTS、課堂的 Google 圖磚網址 | WebGIS frontend、Map API |
| 後端 | PHP：向 TDX 拿資料（像講義的 `php1_proxy.php`）、整理後 `json_encode` 回傳 | PHP |
| 資料庫 | MariaDB + phpMyAdmin，PHP 用 PDO 連線 | Spatial Database |

啟動方式見 [START.md](START.md)。

## 資料夾

```
tse-tshia-te-too-php/
├─ docker-compose.yml     web（PHP）、seed（建資料庫）、db（MariaDB）、phpmyadmin
├─ .env.example           金鑰範本（複製成 .env 再填）
├─ sql/schema.sql         MariaDB 資料表（由 ER 圖轉換）
├─ image/
│  ├─ Dockerfile          FROM php:8.5-cli + pdo_mysql
│  ├─ custom.ini          PHP 設定
│  ├─ src/                網站（瀏覽器看得到的）
│  │  ├─ index.html       整個 App 只有這一頁
│  │  ├─ css/style.css
│  │  ├─ js/              core（共用）、map（OpenLayers）、place-input（地點輸入框）、search（查詢表單）……
│  │  └─ api/*.php        後端 API：jQuery 呼叫這些檔案，回傳 JSON
│  ├─ lib/                PHP 共用程式（瀏覽器看不到）：TDX 連線、快取、資料庫、地理計算……
│  └─ tools/seed.php      建立車站資料庫（docker compose 啟動時自動執行）
└─ tests/                 PHP 測試（假的 TDX 資料，不連網路）
```

## 資料怎麼流

```
瀏覽器（jQuery $.ajax） → api/search.php → lib/places.php → MariaDB 的 place 表
                        → api/bus.php    → lib/tdx.php（排隊、存檔） → 交通部 TDX
```

- **TDX 金鑰只在伺服器**：瀏覽器不會直接呼叫 TDX，金鑰不會出現在網頁裡。
- **快取**：同一份資料在幾秒到幾天內只抓一次，所有使用者共用（`lib/cache.php`，存在 Docker 的 `cache` volume）。
- **額度**：免費方案每分鐘 5 次。網站和建資料庫的程式共用一個計數檔排隊（`lib/tdx.php`），建資料庫的程式會留一次給網站。

## 資料庫（MariaDB）

`sql/schema.sql` 由 ER 圖轉換，位置用 `lat`、`lng` 兩個欄位（跟上課的 airportMetro 範例一樣）。

| 資料表 | 內容 |
|---|---|
| `tra_station`、`thsr_station` | 臺鐵、高鐵車站 |
| `metro_line`、`metro_station`、`metro_line_station` | 捷運路線、車站、站序（M:N，含站間行駛秒數） |
| `metro_exit`、`metro_first_last` | 捷運出口（含電梯）、首末班車（弱實體） |
| `bus_route`、`bus_stop`、`bus_route_stop` | 公車路線、站牌、路線經過哪些站牌（M:N） |
| `bus_service_hours` | 公車首末班（弱實體） |
| `bike_station` | YouBike 站 |
| `transfer_hub`、`transfer_path` | 轉乘站區（距離 250 公尺內的軌道車站算同一區）、站區裡走路要幾秒 |
| `operator` | 營運單位 |
| `place` | 搜尋用：所有站點合成一張（建資料庫的最後一步產生） |
| `terminal` | 機場、港口 |
| `bus_trail` | 公車 GPS 軌跡（公車圖層開著時記錄，保留 3 小時） |
| `trip_pattern` | 大家常這樣走：大約的起訖格子（約 300 公尺）＋搭法＋被選幾次（不存使用者資料） |
| `bike_history`、`bike_stats` | 公共自行車每 10 分鐘的車數（保留 14 天）、星期幾 × 每半小時的統計 |
| `crowd_history`、`crowd_stats` | 北捷車廂擁擠度（保留 14 天）、車站 × 方向 × 星期幾 × 每半小時的統計 |

在 phpMyAdmin（http://localhost:10011）可以直接看、可以下 SQL，例如：

```sql
SELECT name, kind, line_names FROM place WHERE search LIKE '%公館%';
-- 平日早上 8 點前後最容易沒車的公共自行車站
SELECT st.name_zh, SUM(s.empty_count) / SUM(s.samples) AS empty_rate FROM bike_stats s
  JOIN bike_station st ON st.station_id = s.station_id
  WHERE s.weekday < 5 AND s.slot IN (15, 16, 17) GROUP BY st.name_zh ORDER BY empty_rate DESC LIMIT 10;
SELECT s.name_zh, ls.sequence, ls.run_time FROM metro_line_station ls
  JOIN metro_station s ON s.station_id = ls.station_id WHERE ls.line_id = 'TRTC-BL' ORDER BY ls.sequence;
```

## 功能

- [x] 架構：Docker（PHP + MariaDB + phpMyAdmin）、TDX 連線與額度控管、快取
- [x] 資料庫：全台車站、公車（22 縣市＋公路客運）、公共自行車、機場、港口、轉乘站區；搜尋、附近站點
- [x] 地圖：OpenLayers、底圖（國土測繪中心、OpenStreetMap、Esri、Google）、車站圖層；捷運路線用 OpenStreetMap 實際軌道
- [x] 即時地圖：公車（含公路客運）、捷運、輕軌、臺鐵、高鐵、公共自行車、飛機、船舶；移動地圖自動切換縣市
- [x] 路線詳細頁：公車整條路線（每站幾分到、公車在哪）、捷運整條線（每站倒數、列車位置、北捷車廂擁擠度）、列車時刻表
- [x] 車站看板：臺鐵、高鐵、捷運、公車站、公共自行車、機場起降、港口船班
- [x] 路線規劃：TDX 旅運規劃、轉乘時間、即時誤點、時間軸；「大家常這樣走」（資料庫 trip_pattern）
- [x] 儲存的行程
- [x] 背景記錄（recorder）：公共自行車星期幾幾點容易沒車、平常這時候有幾台；北捷平常這時候多擠
- [x] 後台（admin.html）：資料庫、下載進度、TDX 用量、背景記錄、重新下載、清除快取
- [x] 介面：iOS 26 玻璃質感、手機版可拖曳底部面板（One UI 單手操作）

## 資料來源

- 交通部 TDX 運輸資料流通服務（資料介接「交通部 TDX 平臺」）
- 底圖：內政部國土測繪中心；© OpenStreetMap 貢獻者；Esri World Imagery
- 地標查詢：OpenStreetMap Nominatim
