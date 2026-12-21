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
| `custom_route`、`custom_route_leg` | 使用者自訂路線（一段一段自己組，公開給起訖點附近的人參考；後台可隱藏、刪除）、每一段的路線和上下車站（弱實體） |
| `bike_history`、`bike_stats` | 公共自行車每 10 分鐘的車數（保留 14 天）、星期幾 × 每半小時的統計 |
| `crowd_history`、`crowd_stats` | 北捷車廂擁擠度（保留 14 天）、車站 × 方向 × 星期幾 × 每半小時的統計 |

在 phpMyAdmin（http://localhost:10011）可以直接看、可以下 SQL，例如：

```sql
SELECT name, kind, line_names FROM place WHERE search LIKE '%公館%';
-- 平日早上 8 點前後最容易沒車的公共自行車站
SELECT st.name_zh, SUM(s.empty_count) / SUM(s.samples) AS empty_rate FROM bike_stats s
  JOIN bike_station st ON st.station_id = s.station_id
  WHERE s.weekday < 5 AND s.slot IN (15, 16, 17) GROUP BY st.name_zh ORDER BY empty_rate DESC LIMIT 10;
-- 使用者自訂路線：存最多次的
SELECT origin_name, dest_name, summary, times_saved, times_used FROM custom_route WHERE hidden = 0 ORDER BY times_saved DESC LIMIT 10;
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
- [x] 使用者自訂路線：一段一段自己組（YouBike、公車、捷運，站點都從資料庫挑），預覽估計時間、存進資料庫；起訖點附近的人規劃時看得到；後台可隱藏、刪除
- [x] 站內、站牌提示：捷運幾號出口進站、出站最近（離下一段車或目的地）、有沒有電梯；公車上車站牌的地址、公車往哪開、站牌在路的哪一邊（導航時也會講）
- [x] 從行程點「路線動態」「捷運路線圖」「列車時刻表」：直接捲到上車站，標出上車、下車和搭乘區間
- [x] 方案太少時自動多查幾班（至少 3 個）、捷運票價用起訖站票價表補上（站內轉乘只算一次）
- [x] 雙北：臺北市、新北市的公車、YouBike 合在一起看（地圖、查路線、路線動態）；從規劃結果點「路線動態」會自動找到路線真正所屬的縣市
- [x] 即時導航：持續定位、目前在哪一段（走路、等車、搭乘中還有幾站、下一站下車）、下一班車的即時到站；趕不上時提醒並一鍵從目前位置重新規劃；收不到定位時照時刻表推算
- [x] 路線形狀沿著實際道路與軌道（公車路線形狀、鐵路、OpenStreetMap 軌道、OSRM 步行路徑）
- [x] 地點搜尋：資料庫的車站＋Google 地點搜尋（Places API）
- [x] 空域儀表板（移植作業 3）：飛機依高度上色、航班資料（機型、註冊編號、起降地、軌跡）、航空公司排行、高度分布
- [x] 查路線：輸入公車路線（14、307）、捷運線名或顏色（板南線、綠線）、火車車次（152、高鐵 0123）、航班（CI100）
- [x] 圖示：地圖上的車用正面剪影；拉遠時公車圓點、軌道方點；車站依運具（軌道方形、公車和機場圓形、港口菱形）；同名車站只寫一次
- [x] TDX 最多 12 組金鑰輪流用（`.env` 的 `TDX_CLIENT_ID_2` … `TDX_CLIENT_ID_12`，可跳號），每把各自排隊，被回 429 的那把先休息；`TDX_ACCOUNT_N` 標明屬於哪個 TDX 帳號，程式依各帳號這個月的估計點數平均分配，帳號用到 95%（`TDX_POINT_GUARD`）先停用、被 TDX 拒絕的金鑰休息 30 分鐘換別把；金鑰變多不會讓即時資料更頻繁更新（點數才是上限）
- [x] 飛機依 OpenSky 航空器類別（尾流等級）畫大小，直升機另外一個圖示；面板裡的飛機統一成俯視
- [x] 臺鐵、高鐵票價：TDX 旅運規劃沒算到的鐵路段，用起訖站票價（ODFare）補上並加進總車資
- [x] 訂票連結：臺鐵、高鐵（網站＋App）、國道客運、航空公司、渡輪；連結寫在 `image/src/js/tickets.js`
- [x] 背景記錄（recorder）：公共自行車星期幾幾點容易沒車、平常這時候有幾台；北捷平常這時候多擠
- [x] 後台（admin.html）：資料庫、下載進度、TDX 用量、背景記錄、重新下載、清除快取
- [x] 介面：iOS 26 玻璃質感、手機版可拖曳底部面板（One UI 單手操作）
- [x] 2026-12 介面改版：霧面玻璃集中在搜尋列、面板、地圖控制項（CSS 變數管理；不支援模糊或要求降低透明度時改實色）；電腦版分頁移到面板頂部、面板依內容高度；手機上方搜尋列、手機橫放左右分欄
- [x] 方案比較：最早抵達、最快、少轉乘、少步行、低票價標籤（票價未知不比）；「278 → 板南線」文字；滑鼠停留預覽；凌晨查詢分開寫「出發前等／旅程／從現在到抵達」
- [x] 轉乘緩衝：下一班出發 − 前段抵達 − 中間步行與進出站；5 分以上充裕、2–5 分留意、0–2 分緊迫、負的趕不上
- [x] 地圖：右鍵／長按（起點、終點、附近站點、複製座標）、拖曳起終點圖釘重新規劃、定位、圖層與圖例浮動面板、全螢幕
- [x] 分享行程、地圖位置（先預覽；住家、學校、目前位置不放進網址）；最近搜尋可清除
- [x] 倒數：只有北捷 API 的新鮮資料才逐秒倒數，TDX 看板寫「N 分」、時刻表推估寫「約 N 分」，超過 90 秒沒更新就停止倒數
- [x] 臺鐵即時位置先檢查：紀錄超過 30 分鐘、車站不在停靠站、誤點對不上的不採用（避免前一晚或回送的紀錄）
- [x] 捷運站序有大跳躍（例如淡海輕軌綠山線＋藍海線排在一起）時分段畫、分岔接到共線車站；有站間時間但少了某段時用站序補上
- [x] 2026-12 第二輪（驗收紀錄見 `docs/驗收紀錄-第二輪.md`）：
  - 時間分項用同一個現在時間（`image/src/js/rules.js`，有 node 測試）；「免轉乘・中山下車，出站 2 分後步行 10 分」；比較標籤只比大眾運輸、票價不明寫「已知票價最低」
  - 捷運路線頁說明「目前非營運時段／暫無到站資訊」、首末班是哪一站發車；從行程點進來標出這次搭乘的區間
  - 手機返回鍵依序關彈窗、圖層、路線圖、行程詳細；電腦面板可收合、展示模式、回到預設視野；方案排序；載入骨架
  - 對比改到 WCAG AA（深色底圖時玻璃 90%）；公開的 status.php 不再回傳呼叫次數與金鑰組數；`TDX_TOTAL_PER_MINUTE` 可限制總額度；`CARTO_API_KEY` 接 CARTO 底圖
- [x] 2026-12 第三輪：手機操作（驗收紀錄見 `docs/手機驗收-第三輪.md`，觸控測試 `tests/ui/touch.py`）
  - 選好出發地自動跳到目的地、兩個都選好直接規劃；鍵盤打開時建議清單不被蓋住、收鍵盤後面板恢復
  - 點行程的一段：地圖強調那一段和上下車站；站名可以點看車站看板；返回依序回到路線圖、行程、所有方案、搜尋首頁
  - 長按選單不會被放開手指關掉；清單捲到頂不會順勢把面板收掉；拖地圖時玻璃變輕
  - 從行程打開公車路線動態：用路線名稱找路線（雙北以外也能用）、選對方向、標出搭乘區間
- [x] 2026-12 r12.1：YouBike 站點頁、轉乘圖示不擋站名、1 路查得到、捷運站頁（列車動態接整條線、出口）、起點騎／終點騎 YouBike、出發地預設我的位置、臺鐵寫車次車種、自己組路線加臺鐵高鐵與「從站牌找」公車（見 `docs/驗收-r12.md` 的 r12.1 補充）
- [x] 2026-12 r12：公開站實測驗收單 P0、P1 修正＋公車、站牌、航空資料庫（驗收紀錄見 `docs/驗收-r12.md`，測試 `tests/test_plan_rules.php`、`tests/test_stopinfo.php`、`tests/test_air_db.php`、`tests/ui/r12_ui.py`）
  - 捷運、輕軌支線：路線圖先選支線再選方向（中和新蘆線蘆洲／迴龍、淡海輕軌綠山線／藍海線），站序照營運路徑；轉乘先檢查接不接得上（出站走路、票價分開算）；指定出發、指定抵達以最終出門、抵達時間為準，範圍外的另外一組
  - 開場載入畫面（臺灣底圖＋進度條）、規劃中畫面（伺服器實際步驟）、鍵盤焦點留在原本的按鈕、時刻表照台灣今天星期幾、候選清單先列同一個生活圈的站並標出系統、站碼、縣市
  - 公車時速、車種（低地板）、站牌頁（同一站所有路線、幾分到、來車車牌）、每一站的轉乘圖示（捷運各線、臺鐵、高鐵、機場、YouBike）、站牌和公車圖示分開
  - 航空資料庫：航空公司、機場、機型、定期航班班表（沒在飛的航班也查得到）
- [x] 2026-12 r11.1：修好路線圖的方向按鈕按不動（從地圖上的列車或行程打開捷運、公車路線圖後，按另一個方向會被改回原本的方向）
- [x] 2026-12 r11：TDX 金鑰空位擴充到 12 組（分帳號計點、點數保護）；背景記錄的雙北 YouBike 改用市政府開放資料，不扣 TDX 點數（`BIKE_OPEN=1`，抓不到自動改回 TDX）。說明見 `docs/金鑰與點數-r11.md`
- [x] 2026-12 r10：桌機、手機、平板操作優化（驗收紀錄見 `docs/驗收-r10.md`，互動測試 `tests/ui/r10_interact.py`）
  - 預覽路線：電腦滑鼠停約 150 毫秒（或鍵盤移到方案上）先在地圖預覽，點了才選定；手機每張方案旁有「預覽」按鈕（上一個／下一個／看詳情）
  - 「看全程」地圖工具；導航中按了暫停跟隨、出現「繼續跟隨」
  - 行程模式：無關的車淡成小點、車號標籤不互相重疊也不蓋到行程站名，「顯示全部動態」可切回；拉遠時公車點變少
  - 轉乘風險寫在方案卡（「西門・轉乘只剩 2 分」）、詳情寫「08:30 抵達 → 走 4 分 → 08:36 發車」
  - 資料依據：GPS 定位、位置推估、即時到站預估、依逐班時刻表推估、依班距推估（資訊框、行程、站序、圖例）
  - 方案卡四行（1366×768 一次看三個）、詳情標頭寫第一步、站序上方黏住路線名稱與「回上車站／看下車站」
  - 手機首頁一條「你想去哪裡？」（地圖露出約八成）、打開圖層時表單先收起、地圖工具貼在面板上方、深色模式修正
  - 鍵盤：方向鍵選方案、Esc 一次關一層並把焦點還回去、中文輸入法組字中不誤關

## 資料來源

- 交通部 TDX 運輸資料流通服務（資料介接「交通部 TDX 平臺」）
- 背景記錄的 YouBike 車數：臺北市政府交通局「YouBike2.0臺北市公共自行車即時資訊」、新北市政府交通局「新北市公共自行車租賃系統(YouBike2.0)」（政府資料開放授權條款－第 1 版）
- 底圖：內政部國土測繪中心；© OpenStreetMap 貢獻者；Esri World Imagery
- 地標查詢：OpenStreetMap Nominatim
