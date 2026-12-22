"""地點搜尋、附近站點、地圖畫面範圍內的站點。

平常查 PostGIS 的 place 檢視表（schema.sql：臺鐵、高鐵、捷運、YouBike、公車站牌、轉乘站區合成一張）。
資料庫不能用時，改用記憶體裡的車站清單（只有軌道車站），功能一樣，只是比較慢、站點比較少。
"""
from __future__ import annotations

import math
import re

from . import config
from .cache import cache
from .db import db
from .tdx import WEEK, cached_get, unwrap, zh

KIND_ORDER = {"thsr": 0, "tra": 1, "metro": 2, "lightrail": 3, "hub": 4, "bus": 5, "bike": 6, "place": 7}
KIND_NAME = {"thsr": "高鐵", "tra": "臺鐵", "metro": "捷運", "lightrail": "輕軌", "bus": "公車", "bike": "YouBike",
             "hub": "轉乘站區"}
KIND_SQL = "CASE kind WHEN 'thsr' THEN 0 WHEN 'tra' THEN 1 WHEN 'metro' THEN 2 WHEN 'lightrail' THEN 3 " \
           "WHEN 'hub' THEN 4 WHEN 'bus' THEN 5 ELSE 6 END"
LIGHT_RAIL = {"NTDLRT", "NTALRT", "KLRT"}

# 捷運車站代碼的英文字母 → 路線名稱，例如 BL12 → 板南線
LINE_NAMES = {
    "TRTC:BL": "板南線", "TRTC:BR": "文湖線", "TRTC:R": "淡水信義線", "TRTC:G": "松山新店線",
    "TRTC:O": "中和新蘆線", "TRTC:Y": "環狀線", "NTMC:Y": "環狀線", "NTDLRT:V": "淡海輕軌綠山線",
    "NTDLRT:VB": "淡海輕軌藍海線", "NTALRT:K": "安坑輕軌", "TYMC:A": "機場線", "TMRT:G": "綠線",
    "KRTC:R": "紅線", "KRTC:O": "橘線", "KLRT:C": "環狀輕軌",
}


def normalize(text: str) -> str:
    """搜尋用的寫法：臺→台、全形轉半形、去掉空白和「車站／站」，英文轉小寫。"""
    t = (text or "").strip().lower().replace("臺", "台")
    t = t.translate({0x3000: 0x20, **{0xFF01 + i: 0x21 + i for i in range(94)}})
    t = re.sub(r"[\s()（）\-_%]", "", t)
    for suffix in ("火車站", "車站", "站"):
        if t.endswith(suffix) and len(t) > len(suffix) + 1:
            t = t[: -len(suffix)]
            break
    return t


def _record(id_, name, kind, operator, lon, lat, lines="", city=""):
    try:
        lon, lat = float(lon), float(lat)
    except (TypeError, ValueError):
        return None
    if not name or not (117.5 <= lon <= 123.5 and 20.5 <= lat <= 27.0):
        return None
    return {"id": id_, "name": name, "search": normalize(name), "kind": kind, "operator": operator,
            "lines": lines, "city": city, "lon": lon, "lat": lat}


def _pos(s: dict):
    pos = s.get("StationPosition") or {}
    return pos.get("PositionLon"), pos.get("PositionLat")


# ---------- 從 TDX 取得站點（純整理，方便測試） ----------

def rail_records(system: str, raw) -> list[dict]:
    kind, operator = ("tra", "臺鐵") if system == "tra" else ("thsr", "高鐵")
    out = []
    for s in unwrap(raw, "Stations"):
        r = _record(f"{kind}:{s.get('StationID')}", zh(s.get("StationName")), kind, operator, *_pos(s),
                    city=zh(s.get("LocationCity")) if isinstance(s.get("LocationCity"), dict) else (s.get("LocationCity") or ""))
        if r:
            out.append(r)
    return out


def metro_records(op: str, raw) -> list[dict]:
    kind = "lightrail" if op in LIGHT_RAIL else "metro"
    operator = config.METRO_OPERATORS.get(op, op)
    out = []
    for s in unwrap(raw):
        sid = str(s.get("StationID") or "")
        prefix = re.match(r"[A-Za-z]+", sid)
        line = LINE_NAMES.get(f"{op}:{prefix.group().upper()}", "") if prefix else ""
        r = _record(f"metro:{op}:{sid}", zh(s.get("StationName")), kind, operator, *_pos(s), lines=line,
                    city=s.get("LocationCity") or "")
        if r:
            out.append(r)
    return out


def bike_records(city: str, raw) -> list[dict]:
    out = []
    for s in unwrap(raw):
        name = zh(s.get("StationName"))
        for prefix in ("YouBike2.0_", "YouBike1.0_"):
            name = name.removeprefix(prefix)
        r = _record(f"bike:{s.get('StationUID')}", name, "bike", "YouBike", *_pos(s), city=city)
        if r:
            out.append(r)
    return out


def bus_records(city: str, raw) -> list[dict]:
    out = []
    for s in unwrap(raw):
        r = _record(f"bus:{s.get('StationUID') or s.get('StopUID')}", zh(s.get("StationName") or s.get("StopName")),
                    "bus", "公車", *_pos(s), city=city)
        if r:
            out.append(r)
    return out


async def load_records(bike_cities=(), bus_cities=()) -> tuple[list[dict], list[str]]:
    """向 TDX 取得站點（有存檔就不重抓）。回傳 (站點, 警告)。"""
    records, warnings = [], []
    jobs = [("台鐵", "v3/Rail/TRA/Station", lambda raw: rail_records("tra", raw)),
            ("高鐵", "v2/Rail/THSR/Station", lambda raw: rail_records("thsr", raw))]
    for op in config.METRO_OPERATORS:
        jobs.append((config.METRO_OPERATORS[op], f"v2/Rail/Metro/Station/{op}", lambda raw, op=op: metro_records(op, raw)))
    for city in bike_cities:
        jobs.append((f"YouBike {city}", f"v2/Bike/Station/City/{city}", lambda raw, c=city: bike_records(c, raw)))
    for city in bus_cities:
        jobs.append((f"公車站 {city}", f"v2/Bus/Station/City/{city}", lambda raw, c=city: bus_records(c, raw)))
    for label, path, parse in jobs:
        try:
            records.extend(parse(await cached_get(path, WEEK, persist=True)))
        except Exception as e:  # noqa: BLE001 — 一項失敗不影響其他
            warnings.append(f"{label}：{e}")
    return records, warnings


# ---------- 搜尋排序（純計算） ----------

def score(record: dict, q: str) -> tuple | None:
    """越小越前面；不符合回傳 None。"""
    s = record["search"]
    if not q:
        return None
    if s == q:
        rank = 0
    elif s.startswith(q):
        rank = 1
    elif q in s:
        rank = 2
    else:
        return None
    return rank, KIND_ORDER.get(record["kind"], 9), len(record["name"])


def _split_lines(text) -> list[str]:
    if isinstance(text, list):
        return [t for t in text if t]
    return [t for t in str(text or "").split("、") if t]


BUS_GROUP_M = 400  # 同名的公車站牌在這個距離內，算同一個「站」


def _line_key(name: str):
    """路線排序：數字的照大小（203 在 284 前面），其他（紅2、藍36）排在後面。"""
    m = re.match(r"(\d+)", name)
    return (0, int(m.group(1)), name) if m else (1, 0, name)


def bus_group_id(name: str, lat: float, lon: float) -> str:
    return f"busgroup:{name}@{lat:.5f},{lon:.5f}"


def parse_bus_group(place_id: str) -> tuple[str, float, float] | None:
    m = re.fullmatch(r"busgroup:(.+)@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)", place_id or "")
    return (m.group(1), float(m.group(2)), float(m.group(3))) if m else None


def group_records(records: list[dict]) -> list[tuple[dict, list[str]]]:
    """合併成「使用者認得的一個站」，回傳 [(站, 原本的站點代碼們)]：
    - 軌道車站：同一個營運單位、同名（例如捷運台北車站有板南線和淡水信義線兩個代碼）
    - 公車站牌：TDX 每條路線、每個方向的站牌各有一個代碼，同名而且在 400 公尺內就合成一站，
      路線全部列出來（使用者本來就不知道會搭哪一路）。不同地方剛好同名的站牌不會被合在一起。"""
    merged: dict[tuple, dict] = {}
    members: dict[tuple, list[str]] = {}
    seeds: dict[str, list[tuple[float, float, tuple]]] = {}
    for r in records:
        if r["kind"] == "bus":
            groups = seeds.setdefault(r["name"], [])
            key = next((k for lat, lon, k in groups if distance_m(lat, lon, r["lat"], r["lon"]) <= BUS_GROUP_M), None)
            if key is None:
                key = ("bus", r["name"], len(groups))
                groups.append((r["lat"], r["lon"], key))
        else:
            key = (r["operator"], r["name"])
        if key not in merged:
            merged[key] = {**r, "lines": _split_lines(r.get("lines")), "_n": 1, "_lat": r["lat"], "_lon": r["lon"]}
            members[key] = [r["id"]]
            continue
        m = merged[key]
        members[key].append(r["id"])
        for line in _split_lines(r.get("lines")):
            if line not in m["lines"]:
                m["lines"].append(line)
        if r.get("distance") is not None and (m.get("distance") is None or r["distance"] < m["distance"]):
            m["distance"] = r["distance"]
        if not m.get("hub_id") and r.get("hub_id"):
            m["hub_id"] = r["hub_id"]
        if r["kind"] == "bus":  # 公車站：位置取所有站牌的中心（馬路兩側的中間）
            m["_n"] += 1
            m["_lat"] += r["lat"]
            m["_lon"] += r["lon"]
    out = []
    for key, r in merged.items():
        lat, lon = r["lat"], r["lon"]
        place_id = r["id"]
        if r["kind"] == "bus":
            r["lines"].sort(key=_line_key)
            if r["_n"] > 1:
                lat, lon = r["_lat"] / r["_n"], r["_lon"] / r["_n"]
                place_id = bus_group_id(r["name"], lat, lon)
        out.append(({
            "id": place_id, "name": r["name"], "kind": r["kind"], "operator": r["operator"],
            "lines": r["lines"], "city": r.get("city") or "", "lat": round(lat, 6), "lon": round(lon, 6),
            **({"distance": round(r["distance"])} if r.get("distance") is not None else {}),
            **({"hub_id": r["hub_id"]} if r.get("hub_id") else {}),
        }, members[key]))
    return out


def merge(records: list[dict]) -> list[dict]:
    return [place for place, _ in group_records(records)]


def distance_m(lat1, lon1, lat2, lon2) -> float:
    r = 6371000
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = p2 - p1, math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * r * math.asin(math.sqrt(a))


# ---------- 記憶體備案 ----------

async def memory_index() -> list[dict]:
    async def build():
        records, _ = await load_records()
        return records

    return await cache.get_or_fetch("places:memory", 6 * 3600, build, error_ttl=60)


def search_memory(records: list[dict], q: str, limit: int) -> list[dict]:
    scored = sorted(((sc, i) for i, r in enumerate(records) if (sc := score(r, q)) is not None))
    return merge([records[i] for _, i in scored])[:limit]


def nearby_memory(records: list[dict], lat: float, lon: float, radius: float, kinds, limit: int) -> list[dict]:
    hits = []
    for r in records:
        if kinds and r["kind"] not in kinds:
            continue
        d = distance_m(lat, lon, r["lat"], r["lon"])
        if d <= radius:
            hits.append({**r, "distance": d})
    hits.sort(key=lambda r: r["distance"])
    return merge(hits)[:limit]


# ---------- PostGIS ----------

COLUMNS = "id, name, kind, operator, lines, city, hub_id, ST_Y(geom::geometry) AS lat, ST_X(geom::geometry) AS lon"

SEARCH_SQL = f"""
SELECT {COLUMNS},
       CASE WHEN search = $1 THEN 0 WHEN search LIKE $1 || '%' THEN 1 ELSE 2 END AS rank
FROM place
WHERE search LIKE '%' || $1 || '%'
ORDER BY rank, {KIND_SQL}, length(name)
LIMIT $2
"""

NEARBY_SQL = f"""
SELECT {COLUMNS}, ST_Distance(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography) AS distance
FROM place
WHERE ST_DWithin(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography, $3)
  AND kind = ANY($4::text[])
ORDER BY distance
LIMIT $5
"""

# 地圖畫面範圍內的站點（&& 是「外框有重疊」，會用到 GiST 空間索引）
VIEW_SQL = f"""
SELECT {COLUMNS}
FROM place
WHERE geom && ST_MakeEnvelope($1, $2, $3, $4, 4326)::geography
  AND kind = ANY($5::text[])
ORDER BY {KIND_SQL}
LIMIT $6
"""

STATION_KINDS = ["tra", "thsr", "metro", "lightrail", "bike", "bus"]


async def db_count() -> int | None:
    rows = await db.fetch("SELECT (SELECT count(*) FROM tra_station) + (SELECT count(*) FROM metro_station) AS n")
    return int(rows[0]["n"]) if rows else None


def forget_count() -> None:
    """車站資料庫剛建好：讓搜尋馬上改用資料庫。"""
    cache._values.pop("places:db-count", None)


async def _db_ready() -> bool:
    count = await cache.get_or_fetch("places:db-count", 60, db_count, error_ttl=30)
    return bool(count)


async def search(q: str, limit: int = 8) -> dict:
    """GET /api/places/search 用：依名稱找車站與站點。"""
    nq = normalize(q)
    if not nq:
        return {"places": [], "source": None}
    if await _db_ready():
        rows = await db.fetch(SEARCH_SQL, nq, limit * 10)  # 一個公車站有很多個站牌代碼，多抓一些再合併
        if rows is not None:
            return {"places": merge([dict(r) for r in rows])[:limit], "source": "postgis"}
    return {"places": search_memory(await memory_index(), nq, limit), "source": "memory"}


async def nearby(lat: float, lon: float, radius: float = 500, kinds: list[str] | None = None, limit: int = 30) -> dict:
    """GET /api/places/nearby 用：座標附近的車站與站點，由近到遠。"""
    if await _db_ready():
        rows = await db.fetch(NEARBY_SQL, lat, lon, radius, kinds or STATION_KINDS, limit * 6)
        if rows is not None:
            return {"places": merge([dict(r) for r in rows])[:limit], "source": "postgis"}
    return {"places": nearby_memory(await memory_index(), lat, lon, radius, set(kinds or []), limit), "source": "memory"}


async def in_view(west: float, south: float, east: float, north: float, kinds: list[str], limit: int = 1500) -> dict:
    """GET /api/places/in-view 用：地圖畫面範圍內的站點（給地圖畫車站圖層）。"""
    if await _db_ready():
        rows = await db.fetch(VIEW_SQL, west, south, east, north, kinds, limit)
        if rows is not None:  # 同名的公車站牌合成一個點
            return {"places": merge([dict(r) for r in rows]), "source": "postgis", "truncated": len(rows) >= limit}
    records = [r for r in await memory_index()
               if r["kind"] in kinds and west <= r["lon"] <= east and south <= r["lat"] <= north]
    return {"places": merge(records)[:limit], "source": "memory", "truncated": len(records) > limit}


BUS_GROUP_SQL = f"""
SELECT {COLUMNS}, ST_Distance(geom, ST_SetSRID(ST_MakePoint($3, $2), 4326)::geography) AS distance
FROM place
WHERE kind = 'bus' AND name = $1 AND ST_DWithin(geom, ST_SetSRID(ST_MakePoint($3, $2), 4326)::geography, $4)
"""


async def bus_group(place_id: str) -> tuple[dict | None, list[str]]:
    """合併後的公車站（busgroup:站名@緯度,經度）→ (站, 裡面每個站牌的 StopUID)。"""
    parsed = parse_bus_group(place_id)
    if not parsed or not await _db_ready():
        return None, []
    name, lat, lon = parsed
    rows = await db.fetch(BUS_GROUP_SQL, name, lat, lon, BUS_GROUP_M * 2) or []
    groups = group_records([dict(r) for r in rows])
    if not groups:
        return None, []
    place, ids = min(groups, key=lambda g: distance_m(lat, lon, g[0]["lat"], g[0]["lon"]))
    place = {k: v for k, v in place.items() if k != "distance"}
    return place, [i.removeprefix("bus:") for i in ids]


async def get_place(place_id: str) -> dict | None:
    """用代碼找一個站點（站點看板用）。"""
    if place_id.startswith("busgroup:"):
        return (await bus_group(place_id))[0]
    if await _db_ready():
        rows = await db.fetch(f"SELECT {COLUMNS} FROM place WHERE id = $1", place_id)
        if rows:
            r = dict(rows[0])
            return {**r, "lines": _split_lines(r["lines"]), "lat": round(r["lat"], 6), "lon": round(r["lon"], 6)}
    for r in await memory_index():
        if r["id"] == place_id:
            return {**r, "lines": _split_lines(r.get("lines"))}
    return None
