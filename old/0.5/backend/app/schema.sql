-- 即時大眾運輸轉乘地圖：資料庫結構（由 docs/er-model.png 的 ER 圖轉換而來）
--
-- 轉換規則（ER 圖 → 資料表）：
--   一般實體              → 一張表，主鍵 = 圖上畫底線的屬性
--   弱實體（雙框）        → 一張表，主鍵 = 擁有者的主鍵 + 部分鍵（虛線底線）
--   1 : N 關係            → 在 N 那一邊加外鍵；全部參與（雙線）就是 NOT NULL
--   M : N 關係            → 獨立一張對照表，關係上的屬性放在這張表
--   遞迴關係（票價）      → 一張表，兩個外鍵都指向同一張表（起站、迄站）
--   多值屬性（Exits）     → 獨立一張表
--   複合屬性（Name）      → 拆成 name_zh、name_en 兩個欄位
--   衍生屬性              → search（搜尋用的名稱）、member_count，由程式算出
--
-- 位置欄位都是 geography(Point, 4326)：WGS84 經緯度，算距離的單位是公尺。
-- 注意：Docker 的 PostGIS 映像檔內建美國地址查詢工具（tiger 結構描述），裡面也有一張叫 place 的表，
-- 所以程式連線時只看 public（見 db.py），刪除、建立 place 檢視表時也寫明 public.place。
-- 這個檔案每次啟動都會執行一次，全部用 IF NOT EXISTS，已經建好的不會重建。

CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- 0.3 版只有一張 places 表，現在改成下面這些表，舊表不再使用
DROP TABLE IF EXISTS places CASCADE;

-- 資料表結構的版本。程式改了結構就把版本加一：舊版的表會整批刪掉重建
-- （車站、時刻表這些都能從 TDX 存檔重新匯入，不會多花額度；即時紀錄會清空）
CREATE TABLE IF NOT EXISTS schema_info (version integer NOT NULL);
DO $$
BEGIN
    IF coalesce((SELECT max(version) FROM schema_info), 0) < 2 THEN
        DROP VIEW IF EXISTS public.place;
        DROP TABLE IF EXISTS alert_station, alert, transfer_path, metro_first_last, bus_service_hours,
            metro_exit, metro_station_exit, metro_fare, headway, metro_line_station, metro_station, metro_line,
            tra_fare, tra_live, tra_stop_time, tra_train, tra_station,
            thsr_fare, thsr_stop_time, thsr_train, thsr_station,
            bike_status, bike_station, bus_eta, bus_position, bus, bus_route_stop, bus_stop, bus_route,
            operator, transfer_hub CASCADE;
        DELETE FROM schema_info;
        INSERT INTO schema_info VALUES (2);
    END IF;
END $$;

-- ---------- 跨運具 ----------

-- TRANSFER_HUB 轉乘站區：同一區內的車站可以互相步行轉乘（由程式依距離自動分群）
CREATE TABLE IF NOT EXISTS transfer_hub (
    hub_id        text PRIMARY KEY,                 -- Hub_ID，例如 hub-tra-1000
    name_zh       text NOT NULL,                    -- Name.Zh_tw，例如 臺北站區
    name_en       text,                             -- Name.En
    search        text NOT NULL,                    -- 衍生：搜尋用名稱
    member_count  integer NOT NULL DEFAULT 0,       -- 衍生：站區裡有幾個站
    geom          geography(Point, 4326) NOT NULL   -- Location：站區中心
);

-- TRANSFER_PATH 轉乘路徑（弱實體，擁有者 TRANSFER_HUB，部分鍵 From + To）
-- 站區裡兩個軌道車站之間要走多久。TDX 有官方轉乘時間的（捷運同站換線）用官方的，其他用距離估算
-- from_id、to_id 是站點代碼（例如 metro:TRTC:BL12），可以指向不同運具的車站
CREATE TABLE IF NOT EXISTS transfer_path (
    hub_id     text NOT NULL REFERENCES transfer_hub ON DELETE CASCADE,
    from_id    text NOT NULL,
    to_id      text NOT NULL,
    walk_time  integer NOT NULL,                   -- 秒
    source     text NOT NULL,                      -- TDX（官方）或 估算
    PRIMARY KEY (hub_id, from_id, to_id)
);

-- OPERATOR 營運單位
CREATE TABLE IF NOT EXISTS operator (
    operator_id  text PRIMARY KEY,                  -- Operator_ID
    name_zh      text NOT NULL,
    name_en      text
);

-- ---------- 公車 ----------

-- BUS_ROUTE 公車路線；OPERATES_ROUTE（N:1，路線端全部參與）→ operator_id NOT NULL
CREATE TABLE IF NOT EXISTS bus_route (
    route_id     text PRIMARY KEY,                  -- Route_ID（TDX RouteUID，例如 TPE10132）
    city         text NOT NULL,
    name_zh      text NOT NULL,
    name_en      text,
    search       text NOT NULL,
    fare         text,                              -- Fare：票價說明，例如「一段票」
    departure    text,                              -- 起點站名
    destination  text,                              -- 終點站名
    operator_id  text NOT NULL REFERENCES operator ON DELETE CASCADE
);

-- BUS_STOP 公車站牌；BUS_IN_HUB（N:1，部分參與）→ hub_id 可以是空的，walk_time 是關係上的屬性
CREATE TABLE IF NOT EXISTS bus_stop (
    stop_id     text PRIMARY KEY,                   -- Stop_ID（TDX StopUID）
    city        text NOT NULL,
    name_zh     text NOT NULL,
    name_en     text,
    search      text NOT NULL,
    bearing     text,                               -- Bearing：站牌朝向（E、W、S、N……）
    station_id  text,                               -- TDX 的站位代碼：同一個位置的站牌共用
    geom        geography(Point, 4326) NOT NULL,
    hub_id      text REFERENCES transfer_hub ON DELETE SET NULL,
    walk_time   integer                             -- 走到站區中心的秒數
);

-- BUS_STOPS（M:N）：路線經過哪些站牌，Sequence、Direction 是關係上的屬性
CREATE TABLE IF NOT EXISTS bus_route_stop (
    route_id   text NOT NULL REFERENCES bus_route ON DELETE CASCADE,
    direction  smallint NOT NULL,                   -- 0 去程、1 返程
    sequence   integer NOT NULL,
    stop_id    text NOT NULL REFERENCES bus_stop ON DELETE CASCADE,
    PRIMARY KEY (route_id, direction, sequence)
);

-- BUS_HOURS 公車營運時間（弱實體，擁有者 BUS_ROUTE，部分鍵 Direction + Service_day）
-- 從 TDX 公車班表整理出起點站的首班、末班時間（不存每一班，資料量太大）
CREATE TABLE IF NOT EXISTS bus_service_hours (
    route_id     text NOT NULL REFERENCES bus_route ON DELETE CASCADE,
    direction    smallint NOT NULL,
    service_day  text NOT NULL,                     -- 平日、假日、週六……
    first_time   time NOT NULL,                     -- 起點站首班
    last_time    time NOT NULL,                     -- 起點站末班
    headway      real,                              -- 有班距資料的話，平均幾分鐘一班
    PRIMARY KEY (route_id, direction, service_day)
);

-- BUS 公車（車輛）
CREATE TABLE IF NOT EXISTS bus (
    plate  text PRIMARY KEY,                        -- Plate 車牌
    city   text
);

-- BUS_POSITION 公車即時位置（弱實體，擁有者 BUS，部分鍵 GPS_time）
-- SERVING（N:1，部分參與）→ route_id 可以是空的，Direction 是關係上的屬性
CREATE TABLE IF NOT EXISTS bus_position (
    plate      text NOT NULL REFERENCES bus ON DELETE CASCADE,
    gps_time   timestamptz NOT NULL,
    route_id   text REFERENCES bus_route ON DELETE SET NULL,
    direction  smallint,
    speed      real,
    azimuth    real,
    geom       geography(Point, 4326) NOT NULL,
    PRIMARY KEY (plate, gps_time)
);

-- BUS_ETA 公車預估到站（弱實體，擁有者 BUS_ROUTE 與 BUS_STOP，部分鍵 Direction）
-- 只存每條路線在每個站牌、每個方向的最新一筆
CREATE TABLE IF NOT EXISTS bus_eta (
    route_id       text NOT NULL REFERENCES bus_route ON DELETE CASCADE,
    stop_id        text NOT NULL REFERENCES bus_stop ON DELETE CASCADE,
    direction      smallint NOT NULL,
    est_time       integer,                         -- Est_time：還要幾秒到站
    stop_status    smallint,                        -- 0 正常、1 尚未發車、2 交管不停靠、3 末班已過、4 今日未營運
    next_bus_time  timestamptz,                     -- 尚未發車時的預定發車時間
    update_time    timestamptz NOT NULL,
    PRIMARY KEY (route_id, stop_id, direction)
);

-- ---------- 捷運、輕軌 ----------

-- METRO_LINE 捷運路線；OPERATES_LINE（N:1，路線端全部參與）
CREATE TABLE IF NOT EXISTS metro_line (
    line_id      text PRIMARY KEY,                  -- Line_ID，例如 TRTC-BL
    operator_id  text NOT NULL REFERENCES operator ON DELETE CASCADE,
    code         text NOT NULL,                     -- BL
    name_zh      text NOT NULL,
    name_en      text,
    color        text                               -- Color，例如 #0070BD
);

-- METRO_STATION 捷運站（同一個站的不同路線是不同代碼，例如台北車站 BL12、R10，靠轉乘站區連在一起）
CREATE TABLE IF NOT EXISTS metro_station (
    station_id   text PRIMARY KEY,                  -- Station_ID，例如 TRTC-BL12
    operator_id  text NOT NULL REFERENCES operator ON DELETE CASCADE,
    code         text NOT NULL,                     -- BL12
    name_zh      text NOT NULL,
    name_en      text,
    search       text NOT NULL,
    light_rail   boolean NOT NULL DEFAULT false,
    geom         geography(Point, 4326) NOT NULL,
    hub_id       text REFERENCES transfer_hub ON DELETE SET NULL,
    walk_time    integer
);

-- METRO_EXIT 捷運出口（弱實體，擁有者 METRO_STATION，部分鍵 Exit_ID）
-- 原本是多值屬性 Exits，升級成實體才能存位置和無障礙設施
CREATE TABLE IF NOT EXISTS metro_exit (
    station_id   text NOT NULL REFERENCES metro_station ON DELETE CASCADE,
    exit_id      text NOT NULL,                    -- 出口編號，例如 M3
    name_zh      text,
    description  text,                             -- 出口位置說明
    elevator     boolean NOT NULL DEFAULT false,   -- 有電梯（無障礙出口）
    escalator    boolean NOT NULL DEFAULT false,
    stair        boolean NOT NULL DEFAULT false,
    geom         geography(Point, 4326),
    PRIMARY KEY (station_id, exit_id)
);

-- FIRST_LAST 捷運首末班（弱實體，擁有者 METRO_STATION，部分鍵 Line + Destination + Service_day）
CREATE TABLE IF NOT EXISTS metro_first_last (
    station_id   text NOT NULL REFERENCES metro_station ON DELETE CASCADE,
    line_id      text NOT NULL,
    destination  text NOT NULL,                     -- 往哪裡（終點站名）
    service_day  text NOT NULL,
    first_time   time NOT NULL,
    last_time    time NOT NULL,
    PRIMARY KEY (station_id, line_id, destination, service_day)
);

-- METRO_STOPS（M:N）：路線依序經過哪些站；Run_time = 開到下一站的秒數
CREATE TABLE IF NOT EXISTS metro_line_station (
    line_id     text NOT NULL REFERENCES metro_line ON DELETE CASCADE,
    sequence    integer NOT NULL,
    station_id  text NOT NULL REFERENCES metro_station ON DELETE CASCADE,
    run_time    integer,
    PRIMARY KEY (line_id, sequence)
);

-- HEADWAY 班距（弱實體，擁有者 METRO_LINE，部分鍵 Direction + Service_day + Start_time）
CREATE TABLE IF NOT EXISTS headway (
    line_id      text NOT NULL REFERENCES metro_line ON DELETE CASCADE,
    direction    text NOT NULL,                     -- 往哪裡，例如 往南港展覽館
    service_day  text NOT NULL,                     -- 平日、假日……
    start_time   time NOT NULL,
    end_time     time NOT NULL,
    minutes      real NOT NULL,                     -- 平均幾分鐘一班
    PRIMARY KEY (line_id, direction, service_day, start_time)
);

-- METRO_FARE 捷運票價（遞迴關係：起站、迄站都是 METRO_STATION）
-- 關係上的多值複合屬性 Fares（票種、身分、價格），每一種票一列
CREATE TABLE IF NOT EXISTS metro_fare (
    origin_id       text NOT NULL REFERENCES metro_station ON DELETE CASCADE,
    destination_id  text NOT NULL REFERENCES metro_station ON DELETE CASCADE,
    train_type      text NOT NULL DEFAULT '',       -- 車種（臺鐵才有，例如 自強、區間）
    ticket_type     smallint NOT NULL DEFAULT 1,    -- 票種：1 單程票、2 來回票、3 電子票證……
    fare_class      smallint NOT NULL DEFAULT 1,    -- 身分：1 全票、2 學生、3 孩童、4 敬老、5 愛心……
    cabin_class     smallint NOT NULL DEFAULT 0,    -- 車廂：1 標準、2 商務、3 自由座（沒有分就是 0）
    price           integer NOT NULL,
    PRIMARY KEY (origin_id, destination_id, train_type, ticket_type, fare_class, cabin_class)
);

-- ---------- 臺鐵 ----------

CREATE TABLE IF NOT EXISTS tra_station (
    station_id     text PRIMARY KEY,                -- Station_ID，例如 1000（臺北）
    name_zh        text NOT NULL,
    name_en        text,
    search         text NOT NULL,
    city           text,
    station_class  text,                            -- Station_class 車站等級
    geom           geography(Point, 4326) NOT NULL,
    hub_id         text REFERENCES transfer_hub ON DELETE SET NULL,
    walk_time      integer
);

-- TRA_TRAIN 臺鐵車次：同一個車次每天都會開，所以「哪一天的哪一班」才是唯一的
-- 主鍵 = Train_No + Service_date（像 GTFS 的 trip）。保留最近幾天，換日不會把昨天的即時紀錄刪掉
CREATE TABLE IF NOT EXISTS tra_train (
    train_no      text NOT NULL,                    -- Train_No
    service_date  date NOT NULL,                    -- Service_date 營運日
    train_type    text,                             -- Train_type：自強、區間……
    origin        text,
    destination   text,
    PRIMARY KEY (train_no, service_date)
);

-- TRA_STOPS（M:N）：Sequence、Arr_time、Dep_time
CREATE TABLE IF NOT EXISTS tra_stop_time (
    train_no      text NOT NULL,
    service_date  date NOT NULL,
    sequence      integer NOT NULL,
    station_id    text NOT NULL REFERENCES tra_station ON DELETE CASCADE,
    arr_time      time,
    dep_time      time,
    PRIMARY KEY (train_no, service_date, sequence),
    FOREIGN KEY (train_no, service_date) REFERENCES tra_train ON DELETE CASCADE
);

-- TRA_LIVE 臺鐵即時動態（弱實體，擁有者 TRA_TRAIN，部分鍵 Update_time）
-- AT_STATION（N:1，動態端全部參與）→ station_id NOT NULL
CREATE TABLE IF NOT EXISTS tra_live (
    train_no      text NOT NULL,
    service_date  date NOT NULL,
    update_time   timestamptz NOT NULL,
    station_id    text NOT NULL REFERENCES tra_station ON DELETE CASCADE,
    delay         integer NOT NULL DEFAULT 0,       -- Delay 誤點分鐘
    status        smallint,                         -- Status：0 進站中、1 在站上、2 已離站
    PRIMARY KEY (train_no, service_date, update_time),
    FOREIGN KEY (train_no, service_date) REFERENCES tra_train ON DELETE CASCADE
);

-- TRA_FARE 臺鐵票價（遞迴關係，用到才向 TDX 查）；Fares 多一個車種
CREATE TABLE IF NOT EXISTS tra_fare (
    origin_id       text NOT NULL REFERENCES tra_station ON DELETE CASCADE,
    destination_id  text NOT NULL REFERENCES tra_station ON DELETE CASCADE,
    train_type      text NOT NULL DEFAULT '',       -- 車種（臺鐵才有，例如 自強、區間）
    ticket_type     smallint NOT NULL DEFAULT 1,    -- 票種：1 單程票、2 來回票、3 電子票證……
    fare_class      smallint NOT NULL DEFAULT 1,    -- 身分：1 全票、2 學生、3 孩童、4 敬老、5 愛心……
    cabin_class     smallint NOT NULL DEFAULT 0,    -- 車廂：1 標準、2 商務、3 自由座（沒有分就是 0）
    price           integer NOT NULL,
    PRIMARY KEY (origin_id, destination_id, train_type, ticket_type, fare_class, cabin_class)
);

-- ---------- 高鐵 ----------

CREATE TABLE IF NOT EXISTS thsr_station (
    station_id  text PRIMARY KEY,
    name_zh     text NOT NULL,
    name_en     text,
    search      text NOT NULL,
    geom        geography(Point, 4326) NOT NULL,
    hub_id      text REFERENCES transfer_hub ON DELETE SET NULL,
    walk_time   integer
);

CREATE TABLE IF NOT EXISTS thsr_train (
    train_no      text NOT NULL,
    service_date  date NOT NULL,
    direction     smallint,                         -- Direction：0 南下、1 北上
    origin        text,
    destination   text,
    PRIMARY KEY (train_no, service_date)
);

CREATE TABLE IF NOT EXISTS thsr_stop_time (
    train_no      text NOT NULL,
    service_date  date NOT NULL,
    sequence      integer NOT NULL,
    station_id    text NOT NULL REFERENCES thsr_station ON DELETE CASCADE,
    arr_time      time,
    dep_time      time,
    PRIMARY KEY (train_no, service_date, sequence),
    FOREIGN KEY (train_no, service_date) REFERENCES thsr_train ON DELETE CASCADE
);

-- THSR_FARE 高鐵票價（遞迴關係）；Fares 多一個車廂（標準、商務、自由座）
CREATE TABLE IF NOT EXISTS thsr_fare (
    origin_id       text NOT NULL REFERENCES thsr_station ON DELETE CASCADE,
    destination_id  text NOT NULL REFERENCES thsr_station ON DELETE CASCADE,
    train_type      text NOT NULL DEFAULT '',       -- 車種（臺鐵才有，例如 自強、區間）
    ticket_type     smallint NOT NULL DEFAULT 1,    -- 票種：1 單程票、2 來回票、3 電子票證……
    fare_class      smallint NOT NULL DEFAULT 1,    -- 身分：1 全票、2 學生、3 孩童、4 敬老、5 愛心……
    cabin_class     smallint NOT NULL DEFAULT 0,    -- 車廂：1 標準、2 商務、3 自由座（沒有分就是 0）
    price           integer NOT NULL,
    PRIMARY KEY (origin_id, destination_id, train_type, ticket_type, fare_class, cabin_class)
);

-- ---------- YouBike ----------

CREATE TABLE IF NOT EXISTS bike_station (
    station_id  text PRIMARY KEY,                   -- Station_ID（TDX StationUID）
    city        text NOT NULL,
    name_zh     text NOT NULL,
    name_en     text,
    search      text NOT NULL,
    capacity    integer,                            -- Capacity 總車柱數
    geom        geography(Point, 4326) NOT NULL,
    hub_id      text REFERENCES transfer_hub ON DELETE SET NULL,
    walk_time   integer
);

-- BIKE_STATUS YouBike 車數紀錄（弱實體，擁有者 BIKE_STATION，部分鍵 Time）
CREATE TABLE IF NOT EXISTS bike_status (
    station_id  text NOT NULL REFERENCES bike_station ON DELETE CASCADE,
    time        timestamptz NOT NULL,
    rent        integer,                            -- Rent 可借
    return      integer,                            -- Return 可還
    PRIMARY KEY (station_id, time)
);

-- ---------- 營運通阻 ----------

-- ALERT 營運通阻（臺鐵、高鐵、捷運的異常通知）；ISSUED_BY（N:1）→ operator_id
CREATE TABLE IF NOT EXISTS alert (
    alert_id     text PRIMARY KEY,                  -- 例如 TRA:12345
    operator_id  text NOT NULL REFERENCES operator ON DELETE CASCADE,
    title        text NOT NULL,
    description  text,
    status       smallint,                          -- 0 全線停止、1 正常、2 有異常
    start_time   timestamptz,
    end_time     timestamptz,
    url          text,
    update_time  timestamptz NOT NULL
);

-- Affected 受影響的車站（ALERT 的多值屬性 → 獨立一張表），存站點代碼，例如 tra:1000
CREATE TABLE IF NOT EXISTS alert_station (
    alert_id  text NOT NULL REFERENCES alert ON DELETE CASCADE,
    place_id  text NOT NULL,
    PRIMARY KEY (alert_id, place_id)
);

-- ---------- 索引：空間查詢（GiST）、模糊搜尋（三連字 GIN） ----------

CREATE INDEX IF NOT EXISTS transfer_hub_geom_idx   ON transfer_hub  USING gist (geom);
CREATE INDEX IF NOT EXISTS transfer_hub_search_idx ON transfer_hub  USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS bus_stop_geom_idx       ON bus_stop      USING gist (geom);
CREATE INDEX IF NOT EXISTS bus_stop_search_idx     ON bus_stop      USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS bus_stop_hub_idx        ON bus_stop      (hub_id);
CREATE INDEX IF NOT EXISTS bus_route_search_idx    ON bus_route     USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS bus_route_stop_stop_idx ON bus_route_stop (stop_id);
CREATE INDEX IF NOT EXISTS bus_position_time_idx   ON bus_position  (gps_time);
CREATE INDEX IF NOT EXISTS metro_station_geom_idx  ON metro_station USING gist (geom);
CREATE INDEX IF NOT EXISTS metro_station_search_idx ON metro_station USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS metro_line_station_st_idx ON metro_line_station (station_id);
CREATE INDEX IF NOT EXISTS tra_station_geom_idx    ON tra_station   USING gist (geom);
CREATE INDEX IF NOT EXISTS tra_station_search_idx  ON tra_station   USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS tra_stop_time_st_idx    ON tra_stop_time (station_id);
CREATE INDEX IF NOT EXISTS tra_live_time_idx       ON tra_live      (update_time);
CREATE INDEX IF NOT EXISTS tra_train_date_idx      ON tra_train     (service_date);
CREATE INDEX IF NOT EXISTS thsr_train_date_idx     ON thsr_train    (service_date);
CREATE INDEX IF NOT EXISTS alert_station_place_idx ON alert_station (place_id);
CREATE INDEX IF NOT EXISTS thsr_station_geom_idx   ON thsr_station  USING gist (geom);
CREATE INDEX IF NOT EXISTS thsr_station_search_idx ON thsr_station  USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS bike_station_geom_idx   ON bike_station  USING gist (geom);
CREATE INDEX IF NOT EXISTS bike_station_search_idx ON bike_station  USING gin (search gin_trgm_ops);
CREATE INDEX IF NOT EXISTS bike_status_time_idx    ON bike_status   (time);

-- ---------- 檢視表：所有站點合成一張，給地點搜尋、附近站點、地圖畫面範圍查詢用 ----------

DROP VIEW IF EXISTS public.place;
CREATE VIEW public.place AS
    SELECT 'tra:' || station_id AS id, name_zh AS name, search, 'tra' AS kind, '臺鐵' AS operator,
           ''::text AS lines, coalesce(city, '') AS city, geom, hub_id, walk_time
    FROM tra_station
    UNION ALL
    SELECT 'thsr:' || station_id, name_zh, search, 'thsr', '高鐵', '', '', geom, hub_id, walk_time
    FROM thsr_station
    UNION ALL
    SELECT 'metro:' || s.operator_id || ':' || s.code, s.name_zh, s.search,
           CASE WHEN s.light_rail THEN 'lightrail' ELSE 'metro' END, o.name_zh,
           coalesce((SELECT string_agg(DISTINCT l.name_zh, '、')
                     FROM metro_line_station ls JOIN metro_line l USING (line_id)
                     WHERE ls.station_id = s.station_id), ''),
           '', s.geom, s.hub_id, s.walk_time
    FROM metro_station s JOIN operator o USING (operator_id)
    UNION ALL
    SELECT 'bike:' || station_id, name_zh, search, 'bike', 'YouBike', '', city, geom, hub_id, walk_time
    FROM bike_station
    UNION ALL
    SELECT 'bus:' || stop_id, name_zh, search, 'bus', '公車',
           coalesce((SELECT string_agg(DISTINCT r.name_zh, '、')
                     FROM bus_route_stop rs JOIN bus_route r USING (route_id)
                     WHERE rs.stop_id = bus_stop.stop_id), ''),
           city, geom, hub_id, walk_time
    FROM bus_stop
    UNION ALL
    SELECT hub_id, name_zh, search, 'hub', '轉乘站區', '', '', geom, hub_id, 0
    FROM transfer_hub
    WHERE member_count >= 2;
