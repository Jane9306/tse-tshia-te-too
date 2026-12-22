-- tse tshia te too 坐車地圖：MariaDB 資料表（由 ER 圖轉換）
--
-- 轉換規則（ER 圖 → 資料表）：
--   一般實體         → 一張表，主鍵 = 圖上畫底線的屬性
--   弱實體（雙框）   → 一張表，主鍵 = 擁有者的主鍵 + 部分鍵
--   1 : N 關係       → 在 N 那一邊加外鍵欄位
--   M : N 關係       → 獨立一張對照表，關係上的屬性放在這張表
--   多值屬性（出口） → 獨立一張表
--   複合屬性（名稱） → 拆成 name_zh、name_en
--   位置             → lat（緯度）、lng（經度）兩個欄位，跟上課的 airportMetro 範例一樣
--
-- 第一次啟動時 MariaDB 會自動執行這個檔案；建資料庫的程式（tools/seed.php）也會再跑一次，
-- 所以全部用 IF NOT EXISTS，已經建好的不會重建。在 phpMyAdmin（http://localhost:10011）可以看到這些表。

CREATE TABLE IF NOT EXISTS operator (
    operator_id  VARCHAR(64) NOT NULL,
    name_zh      VARCHAR(100) NOT NULL,
    name_en      VARCHAR(100),
    PRIMARY KEY (operator_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 轉乘站區：距離很近的軌道車站（例如台北車站的臺鐵、高鐵、BL12、R10）算同一區
CREATE TABLE IF NOT EXISTS transfer_hub (
    hub_id        VARCHAR(64) NOT NULL,
    name_zh       VARCHAR(100) NOT NULL,
    name_en       VARCHAR(100),
    search        VARCHAR(100) NOT NULL,
    member_count  INT NOT NULL DEFAULT 0,
    lat           DOUBLE NOT NULL,
    lng           DOUBLE NOT NULL,
    PRIMARY KEY (hub_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 轉乘路徑（弱實體，擁有者：轉乘站區）：站區裡兩個車站之間走路要幾秒
CREATE TABLE IF NOT EXISTS transfer_path (
    hub_id     VARCHAR(64) NOT NULL,
    from_id    VARCHAR(64) NOT NULL,
    to_id      VARCHAR(64) NOT NULL,
    walk_time  INT NOT NULL,
    source     VARCHAR(10) NOT NULL,
    PRIMARY KEY (hub_id, from_id, to_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ---------- 臺鐵、高鐵 ----------

CREATE TABLE IF NOT EXISTS tra_station (
    station_id     VARCHAR(20) NOT NULL,
    name_zh        VARCHAR(50) NOT NULL,
    name_en        VARCHAR(100),
    search         VARCHAR(50) NOT NULL,
    city           VARCHAR(20),
    station_class  VARCHAR(10),
    lat            DOUBLE NOT NULL,
    lng            DOUBLE NOT NULL,
    hub_id         VARCHAR(64),
    walk_time      INT,
    PRIMARY KEY (station_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE TABLE IF NOT EXISTS thsr_station (
    station_id  VARCHAR(20) NOT NULL,
    name_zh     VARCHAR(50) NOT NULL,
    name_en     VARCHAR(100),
    search      VARCHAR(50) NOT NULL,
    lat         DOUBLE NOT NULL,
    lng         DOUBLE NOT NULL,
    hub_id      VARCHAR(64),
    walk_time   INT,
    PRIMARY KEY (station_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ---------- 捷運、輕軌 ----------

CREATE TABLE IF NOT EXISTS metro_line (
    line_id      VARCHAR(32) NOT NULL,          -- 例如 TRTC-BL
    operator_id  VARCHAR(16) NOT NULL,
    code         VARCHAR(16) NOT NULL,          -- BL
    name_zh      VARCHAR(50) NOT NULL,
    name_en      VARCHAR(100),
    color        VARCHAR(7),                    -- #0070BD
    PRIMARY KEY (line_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE TABLE IF NOT EXISTS metro_station (
    station_id   VARCHAR(32) NOT NULL,          -- 例如 TRTC-BL12
    operator_id  VARCHAR(16) NOT NULL,
    code         VARCHAR(16) NOT NULL,          -- BL12
    name_zh      VARCHAR(50) NOT NULL,
    name_en      VARCHAR(100),
    search       VARCHAR(50) NOT NULL,
    light_rail   TINYINT(1) NOT NULL DEFAULT 0,
    lat          DOUBLE NOT NULL,
    lng          DOUBLE NOT NULL,
    hub_id       VARCHAR(64),
    walk_time    INT,
    PRIMARY KEY (station_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 路線依序經過哪些站（M:N）；run_time = 開到下一站的秒數
CREATE TABLE IF NOT EXISTS metro_line_station (
    line_id     VARCHAR(32) NOT NULL,
    sequence    INT NOT NULL,
    station_id  VARCHAR(32) NOT NULL,
    run_time    INT,
    PRIMARY KEY (line_id, sequence)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 捷運出口（弱實體，擁有者：捷運站）
CREATE TABLE IF NOT EXISTS metro_exit (
    station_id   VARCHAR(32) NOT NULL,
    exit_id      VARCHAR(32) NOT NULL,
    name_zh      VARCHAR(100),
    description  VARCHAR(255),
    elevator     TINYINT(1) NOT NULL DEFAULT 0,
    escalator    TINYINT(1) NOT NULL DEFAULT 0,
    stair        TINYINT(1) NOT NULL DEFAULT 0,
    lat          DOUBLE,
    lng          DOUBLE,
    PRIMARY KEY (station_id, exit_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 捷運首末班（弱實體，擁有者：捷運站）
CREATE TABLE IF NOT EXISTS metro_first_last (
    station_id   VARCHAR(32) NOT NULL,
    line_id      VARCHAR(32) NOT NULL,
    destination  VARCHAR(50) NOT NULL,
    service_day  VARCHAR(20) NOT NULL,
    first_time   VARCHAR(5) NOT NULL,           -- 'HH:MM'
    last_time    VARCHAR(5) NOT NULL,
    PRIMARY KEY (station_id, line_id, destination, service_day)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ---------- 公車 ----------

CREATE TABLE IF NOT EXISTS bus_route (
    route_id     VARCHAR(32) NOT NULL,          -- TDX RouteUID，例如 TPE10132
    city         VARCHAR(20) NOT NULL,
    name_zh      VARCHAR(50) NOT NULL,
    name_en      VARCHAR(100),
    search       VARCHAR(50) NOT NULL,
    fare         VARCHAR(255),
    departure    VARCHAR(50),
    destination  VARCHAR(50),
    operator_id  VARCHAR(64) NOT NULL,
    PRIMARY KEY (route_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE TABLE IF NOT EXISTS bus_stop (
    stop_id     VARCHAR(32) NOT NULL,           -- TDX StopUID
    city        VARCHAR(20) NOT NULL,
    name_zh     VARCHAR(50) NOT NULL,
    name_en     VARCHAR(100),
    search      VARCHAR(50) NOT NULL,
    bearing     VARCHAR(4),
    station_id  VARCHAR(32),
    lat         DOUBLE NOT NULL,
    lng         DOUBLE NOT NULL,
    hub_id      VARCHAR(64),
    walk_time   INT,
    PRIMARY KEY (stop_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 路線經過哪些站牌（M:N）；direction 0 去程、1 返程
CREATE TABLE IF NOT EXISTS bus_route_stop (
    route_id   VARCHAR(32) NOT NULL,
    direction  TINYINT NOT NULL,
    sequence   INT NOT NULL,
    stop_id    VARCHAR(32) NOT NULL,
    PRIMARY KEY (route_id, direction, sequence)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 公車首末班（弱實體，擁有者：公車路線）
CREATE TABLE IF NOT EXISTS bus_service_hours (
    route_id     VARCHAR(32) NOT NULL,
    direction    TINYINT NOT NULL,
    service_day  VARCHAR(20) NOT NULL,
    first_time   VARCHAR(5) NOT NULL,
    last_time    VARCHAR(5) NOT NULL,
    headway      DOUBLE,
    PRIMARY KEY (route_id, direction, service_day)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ---------- YouBike ----------

CREATE TABLE IF NOT EXISTS bike_station (
    station_id  VARCHAR(32) NOT NULL,           -- TDX StationUID
    city        VARCHAR(20) NOT NULL,
    name_zh     VARCHAR(100) NOT NULL,
    name_en     VARCHAR(150),
    search      VARCHAR(100) NOT NULL,
    capacity    INT,
    lat         DOUBLE NOT NULL,
    lng         DOUBLE NOT NULL,
    hub_id      VARCHAR(64),
    walk_time   INT,
    PRIMARY KEY (station_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ---------- 搜尋用：所有站點合成一張 ----------
-- 由上面各表 INSERT INTO ... SELECT 產生（建資料庫的最後一步），搜尋、附近站點、地圖範圍查詢都查這張。
-- id 例如 tra:1000、metro:TRTC:BL12、bus:TPE15386、bike:TPE500101001
CREATE TABLE IF NOT EXISTS place (
    id         VARCHAR(80) NOT NULL,
    name       VARCHAR(100) NOT NULL,
    search     VARCHAR(100) NOT NULL,
    kind       VARCHAR(10) NOT NULL,            -- tra、thsr、metro、lightrail、bus、bike、hub
    operator   VARCHAR(50) NOT NULL,
    line_names VARCHAR(500) NOT NULL DEFAULT '',
    city       VARCHAR(20) NOT NULL DEFAULT '',
    lat        DOUBLE NOT NULL,
    lng        DOUBLE NOT NULL,
    hub_id     VARCHAR(64),
    PRIMARY KEY (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE INDEX IF NOT EXISTS place_search ON place (search);
CREATE INDEX IF NOT EXISTS place_lat_lng ON place (lat, lng);
CREATE INDEX IF NOT EXISTS place_kind ON place (kind);
CREATE INDEX IF NOT EXISTS bus_stop_name ON bus_stop (name_zh);
CREATE INDEX IF NOT EXISTS bus_route_name ON bus_route (name_zh);
CREATE INDEX IF NOT EXISTS bus_route_stop_stop ON bus_route_stop (stop_id);
CREATE INDEX IF NOT EXISTS metro_line_station_station ON metro_line_station (station_id);

-- 建資料庫的進度：每一步什麼時候做完（太久才重做）
CREATE TABLE IF NOT EXISTS seed_log (
    step        VARCHAR(100) NOT NULL,
    finished    VARCHAR(25) NOT NULL,
    result      VARCHAR(255),
    PRIMARY KEY (step)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 公車 GPS 軌跡：公車圖層開著時，每次更新把每台車的位置記下來（保留 3 小時）
CREATE TABLE IF NOT EXISTS bus_trail (
    plate       VARCHAR(20) NOT NULL,
    gps_time    DATETIME NOT NULL,
    city        VARCHAR(20) NOT NULL,
    route       VARCHAR(50),
    lat         DOUBLE NOT NULL,
    lng         DOUBLE NOT NULL,
    speed       DOUBLE,
    PRIMARY KEY (plate, gps_time)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE INDEX IF NOT EXISTS bus_trail_time ON bus_trail (gps_time);

-- 「大家常這樣走」：有人在路線規劃選了某個方案，就把「大約的起點、終點（約 300 公尺的格子）＋搭法」記一筆
-- 只存格子和路線摘要，不存使用者、IP 或精確位置
CREATE TABLE IF NOT EXISTS trip_pattern (
    origin_cell   VARCHAR(20) NOT NULL,      -- 例如 25.015,121.535（四捨五入到 0.003 度）
    dest_cell     VARCHAR(20) NOT NULL,
    signature     VARCHAR(255) NOT NULL,     -- 搭法：bus:307@公館>西門|metro:板南線@西門>台北車站
    summary       TEXT NOT NULL,             -- JSON：每一段的運具、路線、上下車站
    times_chosen  INT NOT NULL DEFAULT 0,
    total_minutes INT NOT NULL DEFAULT 0,    -- 加總，除以次數就是平均
    last_chosen   DATETIME NOT NULL,
    PRIMARY KEY (origin_cell, dest_cell, signature)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 使用者自訂路線（一段一段自己組，公開給起訖點附近的人參考；後台可隱藏、刪除）
-- 只存搭法，不存是誰；author 是瀏覽器亂數的雜湊，只用來限制次數、讓本人刪除
CREATE TABLE IF NOT EXISTS custom_route (
    route_id     VARCHAR(12) NOT NULL,       -- 10 碼十六進位亂數
    origin_name  VARCHAR(60) NOT NULL,
    origin_lat   DOUBLE NOT NULL,
    origin_lng   DOUBLE NOT NULL,
    dest_name    VARCHAR(60) NOT NULL,
    dest_lat     DOUBLE NOT NULL,
    dest_lng     DOUBLE NOT NULL,
    signature    VARCHAR(255) NOT NULL,      -- 搭法：bike:@TPE5001>TPE5002|metro:TRTC-G@TRTC-G07>TRTC-G10
    summary      TEXT NOT NULL,              -- JSON：每一段的運具、路線、上下車站（後台、清單用）
    est_minutes  INT NOT NULL DEFAULT 0,
    times_saved  INT NOT NULL DEFAULT 1,     -- 附近同樣的搭法又有人存：加一，不重複存
    times_used   INT NOT NULL DEFAULT 0,     -- 有人照著走（就搭這個、開始導航）
    hidden       TINYINT NOT NULL DEFAULT 0, -- 後台隱藏
    author       VARCHAR(16) NOT NULL,
    created_at   DATETIME NOT NULL,
    last_used    DATETIME,
    PRIMARY KEY (route_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 自訂路線的每一段（弱實體，擁有者：自訂路線）；line_ref 是公車 RouteUID 或捷運 line_id，站點都是資料庫裡的 ID
CREATE TABLE IF NOT EXISTS custom_route_leg (
    route_id   VARCHAR(12) NOT NULL,
    seq        INT NOT NULL,
    mode       VARCHAR(10) NOT NULL,         -- bike、bus、metro
    line_ref   VARCHAR(40) NOT NULL DEFAULT '',
    line_name  VARCHAR(60) NOT NULL DEFAULT '',
    direction  TINYINT,
    from_id    VARCHAR(40) NOT NULL,
    from_name  VARCHAR(100) NOT NULL,
    to_id      VARCHAR(40) NOT NULL,
    to_name    VARCHAR(100) NOT NULL,
    PRIMARY KEY (route_id, seq)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 機場、港口（搜尋、地圖、看板用）
CREATE TABLE IF NOT EXISTS terminal (
    terminal_id  VARCHAR(30) NOT NULL,       -- air:TSA、port:xxxx
    kind         VARCHAR(10) NOT NULL,       -- air 機場、ferry 港口
    name_zh      VARCHAR(80) NOT NULL,
    name_en      VARCHAR(120),
    search       VARCHAR(80) NOT NULL,
    city         VARCHAR(20),
    lat          DOUBLE NOT NULL,
    lng          DOUBLE NOT NULL,
    PRIMARY KEY (terminal_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ===== 航空（r12）：航空公司、機場、機型、定期航班班表 =====
-- 航空公司（TDX v2/Air/Airline＋程式裡的中文名稱）
CREATE TABLE IF NOT EXISTS air_airline (
    airline_id   VARCHAR(3) NOT NULL,        -- IATA 兩碼（CI）；沒有 IATA 的用 ICAO
    icao         VARCHAR(4),                 -- ICAO 三碼（CAL，飛機呼號用這個）
    name_zh      VARCHAR(60) NOT NULL,
    name_en      VARCHAR(100),
    country      VARCHAR(40),
    taiwan       TINYINT(1) NOT NULL DEFAULT 0,
    cargo        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (airline_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
CREATE INDEX IF NOT EXISTS air_airline_icao ON air_airline (icao);

-- 機場（國內外；臺灣的機場另外也在 terminal 表給地圖、搜尋用）
CREATE TABLE IF NOT EXISTS air_airport (
    iata         VARCHAR(3) NOT NULL,
    icao         VARCHAR(4),
    name_zh      VARCHAR(80) NOT NULL,
    name_en      VARCHAR(120),
    city_zh      VARCHAR(40),
    country      VARCHAR(40),
    taiwan       TINYINT(1) NOT NULL DEFAULT 0,
    lat          DOUBLE,
    lng          DOUBLE,
    PRIMARY KEY (iata)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 機型（ICAO 機型代碼）
CREATE TABLE IF NOT EXISTS air_aircraft_type (
    icao_type    VARCHAR(4) NOT NULL,        -- B77W
    name         VARCHAR(60) NOT NULL,       -- Boeing 777-300ER
    maker        VARCHAR(40),
    wake         CHAR(1),                    -- 尾流等級 L、M、H、J
    body         VARCHAR(10),                -- 窄體、廣體、螺旋槳、區域噴射
    PRIMARY KEY (icao_type)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 定期航班班表（TDX v2/Air/GeneralSchedule，一週更新一次）
CREATE TABLE IF NOT EXISTS air_schedule (
    airline_id   VARCHAR(3) NOT NULL,
    flight_no    VARCHAR(6) NOT NULL,        -- 100（不含航空公司代碼）
    dep          VARCHAR(3) NOT NULL,        -- 出發機場 IATA
    arr          VARCHAR(3) NOT NULL,
    dep_time     CHAR(5) NOT NULL,           -- 08:00（當地時間）
    arr_time     CHAR(5),
    days         CHAR(7) NOT NULL,           -- 週一到週日有沒有飛：1111100
    valid_from   DATE NOT NULL,
    valid_to     DATE,
    scope        VARCHAR(13) NOT NULL,       -- domestic 國內線、international 國際線
    aircraft     VARCHAR(4),                 -- ICAO 機型代碼（TDX 有給才有）
    codeshare    VARCHAR(200),               -- 共用班號：BR2196,JL5001
    PRIMARY KEY (airline_id, flight_no, dep, dep_time, days, valid_from)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
CREATE INDEX IF NOT EXISTS air_schedule_dep ON air_schedule (dep, dep_time);
CREATE INDEX IF NOT EXISTS air_schedule_arr ON air_schedule (arr);

-- ===== 背景記錄（recorder 服務）=====
-- 公共自行車：每 10 分鐘記一次每站的車數（原始資料保留 14 天）
CREATE TABLE IF NOT EXISTS bike_history (
    station_id   VARCHAR(30) NOT NULL,
    recorded_at  DATETIME NOT NULL,
    rent         INT NOT NULL,
    return_slots INT NOT NULL,
    PRIMARY KEY (station_id, recorded_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
CREATE INDEX IF NOT EXISTS bike_history_time ON bike_history (recorded_at);

-- 公共自行車統計：星期幾 × 每半小時，累計樣本數、車數總和、沒車次數、滿站次數（一直累積，不刪）
CREATE TABLE IF NOT EXISTS bike_stats (
    station_id   VARCHAR(30) NOT NULL,
    weekday      TINYINT NOT NULL,           -- 0 星期一 … 6 星期日
    slot         TINYINT NOT NULL,           -- 0 = 00:00–00:30 … 47 = 23:30–24:00
    samples      INT NOT NULL DEFAULT 0,
    sum_rent     INT NOT NULL DEFAULT 0,
    empty_count  INT NOT NULL DEFAULT 0,
    full_count   INT NOT NULL DEFAULT 0,
    PRIMARY KEY (station_id, weekday, slot)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 北捷車廂擁擠度：每 3 分鐘記一次（原始資料保留 14 天）
CREATE TABLE IF NOT EXISTS crowd_history (
    station_id   VARCHAR(10) NOT NULL,
    cid          VARCHAR(4) NOT NULL,        -- 北捷 API 的方向代碼
    recorded_at  DATETIME NOT NULL,
    train        VARCHAR(20),
    cars         VARCHAR(20) NOT NULL,       -- 每節車廂的等級，例如 1,1,2,3,1,1
    avg_level    DOUBLE NOT NULL,
    PRIMARY KEY (station_id, cid, recorded_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- 擁擠度統計：車站 × 方向 × 星期幾 × 每半小時
CREATE TABLE IF NOT EXISTS crowd_stats (
    station_id   VARCHAR(10) NOT NULL,
    cid          VARCHAR(4) NOT NULL,
    weekday      TINYINT NOT NULL,
    slot         TINYINT NOT NULL,
    samples      INT NOT NULL DEFAULT 0,
    sum_level    DOUBLE NOT NULL DEFAULT 0,
    max_level    TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (station_id, cid, weekday, slot)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
