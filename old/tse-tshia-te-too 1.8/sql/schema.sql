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
