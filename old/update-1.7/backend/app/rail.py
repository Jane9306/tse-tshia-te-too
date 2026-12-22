"""台鐵、高鐵列車位置推算，以及鐵道、捷運、輕軌路線圖。

TDX 沒有提供鐵路列車的 GPS，所以做法是：
1. 讀今天的時刻表，知道每班車預定幾點到、離每一站。
2. 台鐵另外讀「列車即時動態」，知道列車現在在哪一站、誤點幾分鐘。
3. 用現在時間算出列車在哪兩站之間、走了幾成，再沿著鐵路線型換成座標。
"""
from __future__ import annotations

import asyncio
from datetime import datetime
from zoneinfo import ZoneInfo

from . import config, history, motion
from .cache import cache
from .colors import line_color
from .errors import SourceError
from .geo import TrackSnapper, bearing, collection, line_feature, parse_wkt_lines, point_feature
from .tdx import DAY, WEEK, cached_get, tdx, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")

SYSTEMS = {
    "tra": {
        "name": "台鐵",
        "stations": ("v3/Rail/TRA/Station", "Stations"),
        "timetable": ("v3/Rail/TRA/DailyTrainTimetable/Today", "TrainTimetables"),
        "shape": ("v3/Rail/TRA/Shape", "Shapes"),
        "live": ("v3/Rail/TRA/TrainLiveBoard", "TrainLiveBoards"),
    },
    "thsr": {
        "name": "高鐵",
        "stations": ("v2/Rail/THSR/Station", None),
        "timetable": ("v2/Rail/THSR/DailyTimetable/Today", None),
        "shape": ("v2/Rail/THSR/Shape", None),
        "live": None,  # 高鐵沒有公開的列車即時位置
    },
}

AT, RUN = "at", "run"


# ---------- 小工具 ----------

def _minutes(text: str | None) -> float | None:
    """'06:15' 或 '06:15:30' → 從午夜起算的分鐘數。"""
    if not text:
        return None
    try:
        parts = [int(x) for x in str(text).strip().split(":")]
    except ValueError:
        return None
    hour = parts[0]
    minute = parts[1] if len(parts) > 1 else 0
    second = parts[2] if len(parts) > 2 else 0
    return hour * 60 + minute + second / 60


def _to_int(value, default=None):
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


# ---------- 解析 TDX 原始資料（純計算，紀錄器存下來的檔案也用這些函式讀） ----------

def parse_stations(raw, system: str) -> dict:
    out = {}
    for s in unwrap(raw, SYSTEMS[system]["stations"][1]):
        pos = s.get("StationPosition") or {}
        lon, lat = pos.get("PositionLon"), pos.get("PositionLat")
        if lon and lat:
            out[str(s.get("StationID"))] = {"name": zh(s.get("StationName")), "lon": float(lon), "lat": float(lat)}
    return out


def parse_shape(raw, system: str) -> list:
    lines = []
    for item in unwrap(raw, SYSTEMS[system]["shape"][1]):
        lines.extend(parse_wkt_lines(item.get("Geometry")))
    return lines


def parse_timetable(raw, system: str) -> list:
    """每日時刻表 → [{"no", "type", "from", "to", "stops": [{"id", "name", "arr", "dep"}]}]，時間單位是分鐘。"""
    trains = []
    for item in unwrap(raw, SYSTEMS[system]["timetable"][1]):
        info = item.get("TrainInfo") or item.get("DailyTrainInfo") or {}
        raw_stops = sorted(item.get("StopTimes") or [], key=lambda s: _to_int(s.get("StopSequence"), 0))
        stops, offset, prev = [], 0.0, None
        for s in raw_stops:
            arr = _minutes(s.get("ArrivalTime") or s.get("DepartureTime"))
            dep = _minutes(s.get("DepartureTime") or s.get("ArrivalTime"))
            if arr is None or dep is None:
                continue
            arr += offset
            if prev is not None and arr < prev - 600:  # 跨過午夜
                offset += 1440
                arr += 1440
            dep += offset
            if dep < arr - 600:
                offset += 1440
                dep += 1440
            stops.append({"id": str(s.get("StationID")), "name": zh(s.get("StationName")), "arr": arr, "dep": dep})
            prev = dep
        if len(stops) >= 2:
            trains.append({
                "no": str(info.get("TrainNo", "")).strip(),
                "type": zh(info.get("TrainTypeName")) or SYSTEMS[system]["name"],
                "from": zh(info.get("StartingStationName")) or stops[0]["name"],
                "to": zh(info.get("EndingStationName")) or stops[-1]["name"],
                "stops": stops,
            })
    return trains


# ---------- 讀取 TDX 資料（都有快取） ----------

async def _stations(system: str) -> dict:
    path = SYSTEMS[system]["stations"][0]

    async def fetch():
        return parse_stations(await cached_get(path, WEEK, persist=True), system)

    return await cache.get_or_fetch(f"stations:{system}", DAY, fetch)


async def _shape_lines(system: str) -> list:
    path = SYSTEMS[system]["shape"][0]

    async def fetch():
        return parse_shape(await cached_get(path, 30 * DAY, persist=True), system)

    # 線型失敗時 30 分鐘內不再重試，先用直線推算
    return await cache.get_or_fetch(f"shape:{system}", DAY, fetch, error_ttl=1800)


_snappers: dict[str, tuple[list, TrackSnapper]] = {}


async def _snapper(system: str) -> TrackSnapper:
    try:
        lines = await _shape_lines(system)
    except Exception:
        lines = []
    cached = _snappers.get(system)
    if cached and cached[0] is lines:
        return cached[1]
    snapper = TrackSnapper(lines)
    _snappers[system] = (lines, snapper)
    return snapper


async def _timetable(system: str) -> list:
    path = SYSTEMS[system]["timetable"][0]
    today = datetime.now(TAIPEI).date().isoformat()

    async def fetch():
        # 每天的時刻表存一份檔，重新啟動也不用再抓
        return parse_timetable(await cached_get(path, DAY, persist=True, key=f"{path}@{today}"), system)

    return await cache.get_or_fetch(f"timetable:{system}:{today}", DAY, fetch, error_ttl=120)


async def _live(system: str) -> dict:
    source = SYSTEMS[system]["live"]
    if not source:
        return {}
    path, key = source

    async def fetch():
        out = {}
        for r in unwrap(await tdx.get(path), key):  # 即時資料，不存檔
            no = str(r.get("TrainNo", "")).strip()
            if no:
                out[no] = {
                    "station": str(r.get("StationID")),
                    "status": _to_int(r.get("TrainStationStatus"), -1),  # 0 進站中、1 在站上、2 已離站
                    "delay": float(r.get("DelayTime") or 0),
                    "time": r.get("SrcUpdateTime") or r.get("UpdateTime"),
                }
        if system == "tra":  # 存進資料庫（TRA_LIVE）
            history.save_tra([{"train_no": no, **info} for no, info in out.items()])
        return out

    try:
        return await cache.get_or_fetch(f"live:{system}", tdx.ttl(60, 90), fetch, error_ttl=60, background=True)
    except Exception:
        return {}  # 即時動態失敗時，仍可只用時刻表推算


# ---------- 推算位置（純計算，不碰網路，方便測試） ----------

def estimate(stops: list, now_min: float, delay: float = 0.0, live: dict | None = None):
    """推算列車位置。
    回傳 (起站索引, 迄站索引, 兩站間已走比例, 狀態, 來源)；列車不在路上就回傳 None。"""
    n = len(stops)
    if n < 2:
        return None
    t = now_min - delay  # 誤點 5 分鐘 = 拿 5 分鐘前的時間去對時刻表

    def fraction(i: int, j: int) -> float:
        start, end = stops[i]["dep"], stops[j]["arr"]
        return 0.5 if end <= start else (t - start) / (end - start)

    if live:
        idx = next((k for k, s in enumerate(stops) if s["id"] == live["station"]), None)
        if idx is not None:
            status = live["status"]
            if status == 1 or (status == 0 and idx == 0):
                return idx, idx, 0.0, AT, "live"
            if status == 0:  # 進站中：在前一站和這一站之間，靠近這一站
                return idx - 1, idx, min(max(fraction(idx - 1, idx), 0.85), 0.98), RUN, "live"
            if status == 2:
                if idx == n - 1:
                    return None  # 已抵達終點
                return idx, idx + 1, min(max(fraction(idx, idx + 1), 0.03), 0.95), RUN, "live"

    if t < stops[0]["dep"] - 1 or t > stops[-1]["arr"] + 1:
        return None
    for i, s in enumerate(stops):
        if s["arr"] <= t <= s["dep"] or (i == 0 and t <= s["dep"]) or (i == n - 1 and t >= s["arr"]):
            return i, i, 0.0, AT, "schedule"
        if i < n - 1 and s["dep"] < t < stops[i + 1]["arr"]:
            return i, i + 1, fraction(i, i + 1), RUN, "schedule"
    return None


def _heading(stops: list, i: int, j: int, stations: dict, snapper: TrackSnapper | None = None) -> int | None:
    """列車往哪個方向開：行駛中看前後兩站；停在站上就看出站方向（終點站看進站方向）。"""
    at_end = False
    if i == j:
        i, j, at_end = (i, i + 1, False) if i + 1 < len(stops) else (i - 1, i, True)
    if i < 0:
        return None
    a, b = stations.get(stops[i]["id"]), stations.get(stops[j]["id"])
    if not a or not b:
        return None
    pa, pb = (a["lon"], a["lat"]), (b["lon"], b["lat"])
    if snapper is not None:
        return snapper.heading(pa, pb, 0.98 if at_end else 0.02)
    return bearing(pa, pb)


def _build_features(system, trains, stations, snapper, live, now_min) -> dict:
    features = []
    for train in trains:
        info = live.get(train["no"])
        delay = info["delay"] if info else 0.0
        result = estimate(train["stops"], now_min, delay, info)
        if result is None:
            continue
        i, j, frac, state, source = result
        stops = train["stops"]
        a, b = stations.get(stops[i]["id"]), stations.get(stops[j]["id"])
        if not a or not b:
            continue
        pa, pb = (a["lon"], a["lat"]), (b["lon"], b["lat"])
        speed = 0.0  # 停在站上
        if state == RUN:  # 時間比例換成距離比例：出站加速、進站減速；時速也從同一條曲線算
            run_s = max(60.0, (stops[j]["arr"] - stops[i]["dep"]) * 60)
            length = snapper.length(pa, pb)
            speed = motion.speed_kmh(frac, length, run_s, motion.ACCEL[system])
            frac = motion.distance_fraction(frac, length, run_s, motion.ACCEL[system])
        lon, lat = snapper.position(pa, pb, frac)
        features.append(point_feature(lon, lat, {
            "system": system,
            "bearing": snapper.heading(pa, pb, frac) if state == RUN else _heading(stops, i, j, stations, snapper),
            "no": train["no"],
            "type": train["type"],
            "from": train["from"],
            "to": train["to"],
            "state": state,
            "at": stops[i]["name"] if state == AT else None,
            "prev": stops[i]["name"] if state == RUN else None,
            "next": stops[j]["name"] if state == RUN else (stops[i + 1]["name"] if i + 1 < len(stops) else None),
            "delay": round(delay) if info else None,
            "source": source,
            "speed": round(speed) if speed is not None else None,  # 推估的時速（公里）
        }))
    return collection(features, generated=datetime.now(TAIPEI).isoformat(timespec="seconds"))


def _clock(minutes: float | None) -> str | None:
    if minutes is None:
        return None
    m = int(round(minutes)) % (24 * 60)
    return f"{m // 60:02d}:{m % 60:02d}"


def train_run(system: str, train: dict, stations: dict, snapper: TrackSnapper, info: dict | None, now_min: float) -> dict:
    """一班車的停靠站和路線：已經開過的（passed）和接下來要走的（ahead）分開，地圖上分兩種顏色畫。"""
    stops = train["stops"]
    delay = info["delay"] if info else 0.0
    result = estimate(stops, now_min, delay, info)
    pts = [stations.get(s["id"]) for s in stops]
    coord = [(p["lon"], p["lat"]) if p else None for p in pts]
    if result is None:  # 還沒發車或已經到終點
        i = j = 0 if now_min - delay < stops[0]["dep"] else len(stops) - 1
        frac, state = 0.0, AT
    else:
        i, j, frac, state = result[:4]
    if state == RUN and coord[i] and coord[j]:
        run_s = max(60.0, (stops[j]["arr"] - stops[i]["dep"]) * 60)
        frac = motion.distance_fraction(frac, snapper.length(coord[i], coord[j]), run_s, motion.ACCEL[system])
    passed, ahead = [], []
    for k in range(len(stops) - 1):
        a, b = coord[k], coord[k + 1]
        if not a or not b:
            continue
        if k < i:
            passed += snapper.path(a, b)
        elif k == i and j == i + 1:
            passed += snapper.path(a, b, 0.0, frac)
            ahead += snapper.path(a, b, frac, 1.0)
        else:
            ahead += snapper.path(a, b)
    rnd = lambda line: [[round(x, 5), round(y, 5)] for x, y in line]
    out_stops = []
    for k, (s, c) in enumerate(zip(stops, coord)):
        if not c:
            continue
        gone = k < i or (k == i and state == RUN)
        out_stops.append({
            "id": s["id"], "name": s["name"], "lon": round(c[0], 5), "lat": round(c[1], 5),
            "arr": _clock(s["arr"]), "dep": _clock(s["dep"]),
            # 還沒到的站：時刻表加上目前誤點，就是預估時間
            "est": None if gone or not delay else _clock((s["arr"] if k else s["dep"]) + delay),
            "passed": gone, "here": k == i and state == AT,
        })
    return {"system": system, "no": train["no"], "type": train["type"], "from": train["from"], "to": train["to"],
            "delay": round(delay) if info else None, "state": state, "stops": out_stops,
            "passed": rnd(passed), "ahead": rnd(ahead)}


async def train(system: str, no: str) -> dict:
    """GET /api/rail/train 用：點地圖上的臺鐵、高鐵列車，畫出它的路線和停靠站。"""
    tdx.require()
    trains = await _timetable(system)
    found = next((t for t in trains if t["no"] == no), None)
    if not found:
        raise SourceError(f"今天的時刻表裡沒有 {no} 次")
    stations = await _stations(system)
    snapper = await _snapper(system)
    live = await _live(system)
    now = datetime.now(TAIPEI)
    now_min = now.hour * 60 + now.minute + now.second / 60
    if now_min < 4 * 60 and found["stops"][0]["dep"] > 20 * 60:  # 跨午夜的車：時刻表從前一天開始算
        now_min += 24 * 60
    return await asyncio.to_thread(train_run, system, found, stations, snapper, live.get(no), now_min)


async def positions(system: str) -> dict:
    """GET /api/rail/positions 用：回傳目前所有列車的推算位置。"""
    tdx.require()

    async def compute():
        trains = await _timetable(system)
        stations = await _stations(system)
        snapper = await _snapper(system)
        live = await _live(system)
        now = datetime.now(TAIPEI)
        now_min = now.hour * 60 + now.minute + now.second / 60
        # 第一次要把車站投影到線型上，比較花時間，丟到背景執行緒算
        return await asyncio.to_thread(_build_features, system, trains, stations, snapper, live, now_min)

    return await cache.get_or_fetch(f"positions:{system}", 10, compute)


# ---------- 路線圖 ----------

async def network(operators: list[str] | None = None) -> dict:
    """GET /api/lines 用：台鐵、高鐵路線與車站，加上指定的捷運、輕軌系統（不指定就是全部）。"""
    tdx.require()
    ops = [op for op in (config.METRO_OPERATORS if operators is None else operators) if op in config.METRO_OPERATORS]

    async def fetch():
        features, warnings = [], []
        for system in ("tra", "thsr"):
            name = SYSTEMS[system]["name"]
            try:
                for pts in await _shape_lines(system):
                    features.append(line_feature(pts, {"kind": "line", "system": system, "name": name}))
            except Exception as e:
                warnings.append(f"{name}路線：{e}")
            try:
                for st in (await _stations(system)).values():
                    features.append(point_feature(st["lon"], st["lat"], {"kind": "station", "system": system, "name": st["name"]}))
            except Exception as e:
                warnings.append(f"{name}車站：{e}")

        for op in ops:
            op_name = config.METRO_OPERATORS[op]
            try:
                for item in unwrap(await cached_get(f"v2/Rail/Metro/Shape/{op}", 30 * DAY, persist=True)):
                    line_name = f"{op_name} {zh(item.get('LineName'))}".strip()
                    line_id = str(item.get("LineID") or item.get("LineNo") or "")
                    for pts in parse_wkt_lines(item.get("Geometry")):
                        features.append(line_feature(pts, {
                            "kind": "line", "system": "metro", "operator": op, "line": line_id, "name": line_name,
                            "color": f"#{line_color(op, line_id)}",
                        }))
            except Exception as e:
                warnings.append(f"{op_name}路線：{e}")
            try:
                for s in unwrap(await cached_get(f"v2/Rail/Metro/Station/{op}", WEEK, persist=True)):
                    pos = s.get("StationPosition") or {}
                    if pos.get("PositionLon") and pos.get("PositionLat"):
                        features.append(point_feature(pos["PositionLon"], pos["PositionLat"], {
                            "kind": "station", "system": "metro", "operator": op, "name": zh(s.get("StationName")),
                        }))
            except Exception as e:
                warnings.append(f"{op_name}車站：{e}")

        if not features:
            raise SourceError(warnings[0] if warnings else "沒有取得任何路線資料")
        return collection(features, warnings=warnings)

    # 有部分資料沒抓到時只快取 10 分鐘，之後再補抓
    key = "network:" + ",".join(ops)
    result = await cache.get_or_fetch(key, DAY, fetch, error_ttl=60)
    if result.get("warnings"):
        cache.expire_soon(key, 600)
    return result
