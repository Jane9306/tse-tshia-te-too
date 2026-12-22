# ER 圖 → 資料表對照

ER 圖：`docs/er-model.png`（可用 draw.io 編輯 `er-model.drawio`）。資料表定義：`backend/app/schema.sql`。

0.5 版依「臺灣版 DB Navigator」的檢討多了 7 項（ER 圖還是 0.4 的版本，見最下面「0.5 版新增」）。

## 轉換規則

| ER 圖元素 | 轉成資料表的方式 | 例子 |
|---|---|---|
| 一般實體 | 一張表，主鍵＝畫底線的屬性 | TRA_STATION → `tra_station(station_id PK)` |
| 弱實體 | 一張表，主鍵＝擁有者主鍵＋部分鍵，外鍵 `ON DELETE CASCADE` | BUS_POSITION → `bus_position(plate, gps_time)` |
| 1 : N 關係 | N 那一邊加外鍵；全部參與（雙線）＝ `NOT NULL` | OPERATES_ROUTE → `bus_route.operator_id NOT NULL` |
| 1 : N 部分參與 | 外鍵可以是空的 | BUS_IN_HUB → `bus_stop.hub_id`（可空）＋ `walk_time` |
| M : N 關係 | 獨立的對照表，關係屬性放在這張表 | BUS_STOPS → `bus_route_stop(route_id, direction, sequence, stop_id)` |
| 遞迴關係 | 兩個外鍵指向同一張表 | METRO_FARE → `metro_fare(origin_id, destination_id, price)` |
| 多值屬性 | 獨立一張表 | ALERT 的 Affected → `alert_station(alert_id, place_id)` |
| 複合屬性 | 拆成多個欄位 | Name → `name_zh`、`name_en` |
| 衍生屬性 | 由程式計算後存起來 | `search`（搜尋用名稱）、`transfer_hub.member_count` |

## 每一張表

| ER 圖 | 資料表 | 主鍵 | 外鍵／說明 |
|---|---|---|---|
| TRANSFER_HUB | `transfer_hub` | `hub_id` | 由程式依距離分群產生 |
| TRANSFER_PATH | `transfer_path` | `hub_id, from_id, to_id` | 弱實體：站區裡兩個軌道車站之間的步行秒數（官方或估算） |
| ALERT | `alert` | `alert_id` | `operator_id`（ISSUED_BY），營運通阻 |
| Affected | `alert_station` | `alert_id, place_id` | ALERT 的多值屬性：受影響的車站 |
| OPERATOR | `operator` | `operator_id` | |
| BUS_ROUTE | `bus_route` | `route_id` | `operator_id`（OPERATES_ROUTE） |
| BUS_STOP | `bus_stop` | `stop_id` | `hub_id`、`walk_time`（BUS_IN_HUB） |
| BUS_STOPS | `bus_route_stop` | `route_id, direction, sequence` | `stop_id`；同一路線的支線站序重複時只留主線 |
| BUS | `bus` | `plate` | |
| BUS_POSITION | `bus_position` | `plate, gps_time` | `route_id`、`direction`（SERVING） |
| BUS_ETA | `bus_eta` | `route_id, stop_id, direction` | 兩個擁有者（FOR_ROUTE、AT_STOP），只留最新一筆 |
| BUS_HOURS | `bus_service_hours` | `route_id, direction, service_day` | 弱實體：起點站首班、末班、班距 |
| METRO_LINE | `metro_line` | `line_id` | `operator_id`（OPERATES_LINE） |
| METRO_STATION | `metro_station` | `station_id` | `hub_id`、`walk_time`（METRO_IN_HUB） |
| METRO_STOPS | `metro_line_station` | `line_id, sequence` | `station_id`、`run_time` |
| HEADWAY | `headway` | `line_id, direction, service_day, start_time` | 弱實體，0.5 版加上方向 |
| METRO_EXIT | `metro_exit` | `station_id, exit_id` | 弱實體（0.5 版由多值屬性 Exits 升級），有電梯、電扶梯、樓梯、位置 |
| FIRST_LAST | `metro_first_last` | `station_id, line_id, destination, service_day` | 弱實體：每一站每個方向的首末班 |
| METRO_FARE | `metro_fare` | `origin_id, destination_id, train_type, ticket_type, fare_class, cabin_class` | 遞迴關係＋多值複合屬性 Fares |
| TRA_STATION | `tra_station` | `station_id` | `hub_id`、`walk_time`（TRA_IN_HUB） |
| TRA_TRAIN | `tra_train` | `train_no, service_date` | 「哪一天的哪一班」，保留最近 8 天 |
| TRA_STOPS | `tra_stop_time` | `train_no, service_date, sequence` | `station_id`、`arr_time`、`dep_time` |
| TRA_LIVE | `tra_live` | `train_no, service_date, update_time` | `station_id NOT NULL`（AT_STATION），跟著車次保留 |
| TRA_FARE | `tra_fare` | 同票價 | 用到才向 TDX 查；多一個車種 |
| THSR_STATION | `thsr_station` | `station_id` | `hub_id`、`walk_time`（THSR_IN_HUB） |
| THSR_TRAIN | `thsr_train` | `train_no, service_date` | |
| THSR_STOPS | `thsr_stop_time` | `train_no, service_date, sequence` | |
| THSR_FARE | `thsr_fare` | 同票價 | 每種車廂（標準、商務、自由座）、身分都有 |
| BIKE_STATION | `bike_station` | `station_id` | `hub_id`、`walk_time`（BIKE_IN_HUB） |
| BIKE_STATUS | `bike_status` | `station_id, time` | 弱實體，車數有變才存 |

另外有一個檢視表 `place`：把所有車站、站牌、轉乘站區合成一張，給地點搜尋（`LIKE` ＋三連字索引）、附近站點（`ST_DWithin`）、地圖畫面範圍（`&&`）使用。

## 空間查詢範例（報告可以引用）

```sql
-- 轉乘站區裡有哪些車站（臺北站區）
SELECT kind, name, walk_time FROM place WHERE hub_id = 'hub-tra-1000' ORDER BY walk_time;

-- 某個點 500 公尺內的車站，由近到遠
SELECT name, kind, ST_Distance(geom, ST_MakePoint(121.5343, 25.0147)::geography) AS m
FROM place WHERE ST_DWithin(geom, ST_MakePoint(121.5343, 25.0147)::geography, 500) ORDER BY m;

-- 軌道車站最多的轉乘站區
SELECT name_zh, member_count FROM transfer_hub ORDER BY member_count DESC LIMIT 10;

-- 臺北車站 YouBike 最近 6 小時的可借車數
SELECT time, rent FROM bike_status WHERE station_id = 'TPE500101001' AND time > now() - interval '6 hours' ORDER BY time;
```

## 0.5 版新增（依「臺灣版 DB Navigator」的檢討）

| 檢討的問題 | 做法 | App 哪裡用到 |
|---|---|---|
| 車次與每日班次沒分開 | `tra_train`、`thsr_train` 主鍵改成「車次＋營運日」，保留 8 天；臺鐵即時動態依發車時間對到正確的那一天（跨午夜的車算前一天） | 即時紀錄不再隔天就被刪掉，分析一可以用資料庫裡 7 天的誤點紀錄 |
| 缺少轉乘路徑 | `transfer_path`：站區裡兩兩軌道車站的步行時間，捷運同站換線用 TDX 官方轉乘時間，其他用距離估算 | 轉乘站區看板的「站內轉乘步行時間」 |
| 公車、捷運缺少時刻 | `bus_service_hours`（公車起點首末班）、`metro_first_last`（捷運各站各方向首末班），不存每一班 | 公車看板「起點首班、末班」、捷運看板「首班、末班」 |
| 班距沒有方向 | `headway` 加 `direction`（由站間行駛時間推出終點站） | 資料表完整（看板用班距推估模型） |
| 票價過於簡化 | 三張票價表都改成每種票一列：車種、票種、身分、車廂 | 行程詳細「其他票種」，路線規劃沒給票價時用全票補上 |
| 高鐵缺少即時動態 | TDX 沒有高鐵列車即時位置、誤點，改做跨運具的 `alert`（營運通阻） | 看板、行程最上面的停駛／異常通知 |
| 捷運出口過於簡化 | `metro_exit` 實體：位置、電梯、電扶梯、樓梯 | 捷運看板的出口清單，標出有電梯的出口 |

沒有做的：營運日曆（TDX 已經是每日時刻表）、道路步行路網（路線規劃交給 TDX，步行段已有路線）、公車分段里程計費、跨運具轉乘優惠（TDX 沒有結構化資料）。
