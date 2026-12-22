"""即時資料紀錄：把抓到的即時資料順手存進資料庫（ER 圖裡的弱實體）。

  BUS_POSITION  公車即時位置（看公車圖層時每次更新都存）→ 點公車可以畫出最近的行駛軌跡
  BIKE_STATUS   YouBike 車數（車數有變才存）          → 站點看板畫出最近幾小時的可借車數
  TRA_LIVE      臺鐵即時動態（看臺鐵圖層、看板時存）
  BUS_ETA       公車預估到站（只留最新一筆）

臺鐵即時動態要對到「哪一天的哪一班車」（TRA_TRAIN 的主鍵是車次 + 營運日）：
今天這班已經從起點發車了，就是今天的；還沒發車的話，是昨天開出、跨過午夜還在跑的那一班。

只保留最近 LIVE_HISTORY_HOURS 小時（預設 12），舊的定期刪掉，資料庫才不會越長越大。
這些都是「順手」做的：資料庫不能用或寫入失敗，都不影響地圖和看板。
"""
from __future__ import annotations

import asyncio
import os
import time
from datetime import datetime
from zoneinfo import ZoneInfo

from .db import db

TAIPEI = ZoneInfo("Asia/Taipei")
KEEP_HOURS = int(os.getenv("LIVE_HISTORY_HOURS", "12") or 12)

_tasks: set[asyncio.Task] = set()
_last_bike: dict[str, tuple] = {}
_last_tra: dict[str, tuple] = {}
_last_prune = 0.0
errors: list[str] = []


def parse_time(text) -> datetime | None:
    if not text:
        return None
    try:
        moment = datetime.fromisoformat(str(text).replace("Z", "+00:00"))
    except ValueError:
        return None
    return moment if moment.tzinfo else moment.replace(tzinfo=TAIPEI)


def _later(coro) -> None:
    """在背景寫入，不讓使用者等。"""
    try:
        loop = asyncio.get_running_loop()
    except RuntimeError:
        coro.close()
        return
    task = loop.create_task(coro)
    _tasks.add(task)
    task.add_done_callback(_tasks.discard)


async def _write(label: str, sql: str, rows: list, before: str | None = None, before_rows: list | None = None) -> None:
    if not rows or not db.ready:
        return
    try:
        async with db.transaction() as conn:
            if before:
                await conn.executemany(before, before_rows or [])
            await conn.executemany(sql, rows)
        await _prune()
    except Exception as e:  # noqa: BLE001
        errors.append(f"{label}：{e.__class__.__name__}：{str(e)[:120]}")
        del errors[:-5]


# 臺鐵即時動態不在這裡刪：它跟著車次保留 TIMETABLE_KEEP_DAYS 天（預設 8 天，分析一要用），車次刪掉時一起刪
PRUNE = (("bus_position", "gps_time"), ("bike_status", "time"))
PRUNE_SQL = "DELETE FROM {table} WHERE {column} < now() - make_interval(hours => $1)"


async def _prune() -> None:
    global _last_prune
    if time.monotonic() - _last_prune < 600:
        return
    _last_prune = time.monotonic()
    for table, column in PRUNE:
        await db.execute(PRUNE_SQL.format(table=table, column=column), KEEP_HOURS)


# ---------- 寫入 ----------

BUS_SQL = """
INSERT INTO bus_position (plate, gps_time, route_id, direction, speed, azimuth, geom)
VALUES ($1, $2, (SELECT route_id FROM bus_route WHERE route_id = $3), $4, $5, $6,
        ST_SetSRID(ST_MakePoint($7, $8), 4326)::geography)
ON CONFLICT (plate, gps_time) DO NOTHING
"""


PLATE_SQL = "INSERT INTO bus (plate, city) VALUES ($1, $2) ON CONFLICT DO NOTHING"


def save_bus(city: str, rows: list[dict]) -> None:
    """rows：[{plate, time, route_id, direction, speed, azimuth, lon, lat}]"""
    if not db.ready:
        return
    data = []
    for r in rows:
        moment = parse_time(r.get("time"))
        if moment and r.get("plate"):
            data.append((r["plate"], moment, r.get("route_id"), _small(r.get("direction")), _float(r.get("speed")),
                         _float(r.get("azimuth")), float(r["lon"]), float(r["lat"])))
    plates = [(p, city) for p in {d[0] for d in data}]
    _later(_write("公車位置", BUS_SQL, data, PLATE_SQL, plates))


BIKE_SQL = """
INSERT INTO bike_status (station_id, time, rent, return)
SELECT $1::text, $2::timestamptz, $3::int, $4::int
WHERE EXISTS (SELECT 1 FROM bike_station WHERE station_id = $1::text)
ON CONFLICT DO NOTHING
"""


def save_bike(availability: dict) -> None:
    """availability：{StationUID: TDX 的即時車數}。車數跟上次一樣就不存。"""
    if not db.ready:
        return
    now = datetime.now(TAIPEI)
    data = []
    for uid, a in availability.items():
        value = (a.get("AvailableRentBikes"), a.get("AvailableReturnBikes"))
        if not uid or _last_bike.get(uid) == value:
            continue
        _last_bike[uid] = value
        data.append((uid, parse_time(a.get("SrcUpdateTime") or a.get("UpdateTime")) or now, _int(value[0]), _int(value[1])))
    _later(_write("YouBike 車數", BIKE_SQL, data))


TRA_SQL = """
INSERT INTO tra_live (train_no, service_date, update_time, station_id, delay, status)
SELECT t.train_no, t.service_date, $2::timestamptz, $3::text, $4::int, $5::smallint
FROM tra_train t
WHERE t.train_no = $1::text
  AND t.service_date IN (($2::timestamptz AT TIME ZONE 'Asia/Taipei')::date,
                         ($2::timestamptz AT TIME ZONE 'Asia/Taipei')::date - 1)
  AND EXISTS (SELECT 1 FROM tra_station WHERE station_id = $3::text)
ORDER BY (t.service_date = ($2::timestamptz AT TIME ZONE 'Asia/Taipei')::date
          AND (SELECT s.dep_time FROM tra_stop_time s
               WHERE s.train_no = t.train_no AND s.service_date = t.service_date
               ORDER BY s.sequence LIMIT 1) <= ($2::timestamptz AT TIME ZONE 'Asia/Taipei')::time) DESC,
         t.service_date
LIMIT 1
ON CONFLICT DO NOTHING
"""


def save_tra(rows: list[dict]) -> None:
    """rows：[{train_no, time, station, delay, status}]"""
    if not db.ready:
        return
    now = datetime.now(TAIPEI)
    data = []
    for r in rows:
        if not r.get("train_no") or not r.get("station"):
            continue
        value = (r["station"], _small(r.get("status")), int(round(r.get("delay") or 0)))
        if _last_tra.get(r["train_no"]) == value:
            continue  # 位置、誤點都沒變就不存，資料庫才不會塞滿重複的紀錄
        _last_tra[r["train_no"]] = value
        data.append((r["train_no"], parse_time(r.get("time")) or now, value[0], value[2], value[1]))
    _later(_write("臺鐵動態", TRA_SQL, data))


ETA_SQL = """
INSERT INTO bus_eta (route_id, stop_id, direction, est_time, stop_status, next_bus_time, update_time)
SELECT $1::text, $2::text, $3::smallint, $4::int, $5::smallint, $6::timestamptz, $7::timestamptz
WHERE EXISTS (SELECT 1 FROM bus_route WHERE route_id = $1::text)
  AND EXISTS (SELECT 1 FROM bus_stop WHERE stop_id = $2::text)
ON CONFLICT (route_id, stop_id, direction) DO UPDATE SET
    est_time = EXCLUDED.est_time, stop_status = EXCLUDED.stop_status,
    next_bus_time = EXCLUDED.next_bus_time, update_time = EXCLUDED.update_time
"""


def save_eta(rows: list[dict]) -> None:
    """rows：公車看板整理好的到站資料（見 boards.parse_eta）。"""
    if not db.ready:
        return
    now = datetime.now(TAIPEI)
    data = [(r["route_id"], r["stop_id"], _small(r.get("direction")) or 0, r.get("seconds"), _small(r.get("status")),
             parse_time(r.get("next_time")), parse_time(r.get("updated")) or now)
            for r in rows if r.get("route_id") and r.get("stop_id")]
    _later(_write("公車到站", ETA_SQL, data))


# ---------- 讀取 ----------

TRAIL_SQL = """
SELECT ST_X(geom::geometry) AS lon, ST_Y(geom::geometry) AS lat, gps_time, speed
FROM bus_position WHERE plate = $1 AND gps_time > now() - make_interval(mins => $2) ORDER BY gps_time
"""
BIKE_HISTORY_SQL = """
SELECT time, rent FROM bike_status
WHERE station_id = $1 AND time > now() - make_interval(hours => $2) ORDER BY time
"""
# 只列 public：PostGIS 映像檔內建的 tiger、topology 結構描述也有很多表，不是我們的
COUNTS_SQL = "SELECT relname, n_live_tup FROM pg_stat_user_tables WHERE schemaname = 'public' ORDER BY relname"


async def bus_trail(plate: str, minutes: int = 30) -> list[dict]:
    rows = await db.fetch(TRAIL_SQL, plate, minutes)
    return [{"lon": round(r["lon"], 6), "lat": round(r["lat"], 6), "time": r["gps_time"].astimezone(TAIPEI).isoformat(),
             "speed": r["speed"]} for r in rows or []]


async def bike_history(station_id: str, hours: int = 6) -> list[list]:
    rows = await db.fetch(BIKE_HISTORY_SQL, station_id, hours)
    return [[r["time"].astimezone(TAIPEI).isoformat(timespec="minutes"), r["rent"]] for r in rows or []]


async def table_counts() -> dict[str, int]:
    """每張表大概有幾筆（PostgreSQL 的統計數字，很快但不是精確值）。"""
    rows = await db.fetch(COUNTS_SQL)
    return {r["relname"]: int(r["n_live_tup"]) for r in rows or [] if r["relname"] != "spatial_ref_sys"}


# ---------- 小工具 ----------

def _int(v):
    try:
        return int(v)
    except (TypeError, ValueError):
        return None


def _small(v):
    v = _int(v)
    return v if v is not None and -32768 <= v <= 32767 else None


def _float(v):
    try:
        return float(v)
    except (TypeError, ValueError):
        return None
