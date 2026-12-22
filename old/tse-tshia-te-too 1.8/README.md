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

在 phpMyAdmin（http://localhost:10011）可以直接看、可以下 SQL，例如：

```sql
SELECT name, kind, line_names FROM place WHERE search LIKE '%公館%';
SELECT s.name_zh, ls.sequence, ls.run_time FROM metro_line_station ls
  JOIN metro_station s ON s.station_id = ls.station_id WHERE ls.line_id = 'TRTC-BL' ORDER BY ls.sequence;
```

## 改寫進度

- [x] 架構：Docker（PHP + MariaDB + phpMyAdmin）、TDX 連線與額度控管、快取
- [x] 資料庫：車站、公車、YouBike、轉乘站區；搜尋、附近站點
- [x] 地圖：OpenLayers、底圖（國土測繪中心、OpenStreetMap、Esri、Google 課堂網址）、車站圖層
- [ ] 即時地圖：公車、捷運、臺鐵、高鐵、YouBike
- [ ] 車站看板、公車路線動態、列車時刻表
- [ ] 路線規劃：TDX 旅運規劃、多運具、時間軸
- [ ] 儲存的行程、常用地點

## 資料來源

- 交通部 TDX 運輸資料流通服務（資料介接「交通部 TDX 平臺」）
- 底圖：內政部國土測繪中心；© OpenStreetMap 貢獻者；Esri World Imagery
- 地標查詢：OpenStreetMap Nominatim
