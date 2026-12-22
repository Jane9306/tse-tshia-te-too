"""公車即時位置、YouBike 站點即時車數。"""
from __future__ import annotations

from urllib.parse import quote

from . import history, taipei_bus
from .cache import cache
from .db import db
from .errors import SourceError
from .geo import collection, parse_wkt_lines, point_feature
from .tdx import DAY, WEEK, cached_get, tdx, unwrap, zh

BIKE_SERVICE_STATUS = {0: "停止營運", 1: "正常營運", 2: "暫停營運"}


async def bus_positions(city: str) -> dict:
    """公車 GPS 位置。雙北用市政府的公車開放資料（約 20 秒更新、不花 TDX 額度）；其他縣市、或開放資料不能用時問 TDX。"""
    opened = await taipei_bus.bus_positions(city)
    if opened is not None:
        return opened

    async def fetch():
        latest: dict[str, tuple[str, dict]] = {}
        records = []
        for b in unwrap(await tdx.get(f"v2/Bus/RealTimeByFrequency/City/{city}")):
            pos = b.get("BusPosition") or {}
            lon, lat = pos.get("PositionLon"), pos.get("PositionLat")
            plate = b.get("PlateNumb")
            if not lon or not lat or not plate:
                continue
            gps_time = b.get("GPSTime") or ""
            records.append({"plate": plate, "time": gps_time, "route_id": b.get("RouteUID"), "direction": b.get("Direction"),
                            "speed": b.get("Speed"), "azimuth": b.get("Azimuth"), "lon": lon, "lat": lat})
            if plate in latest and latest[plate][0] >= gps_time:
                continue  # 同一台車只留最新的一筆
            latest[plate] = (gps_time, point_feature(lon, lat, {
                "plate": plate,
                "route": zh(b.get("RouteName")),
                "route_id": b.get("RouteUID"),
                "direction": b.get("Direction"),
                "speed": b.get("Speed"),
                "azimuth": b.get("Azimuth"),
                "time": gps_time,
            }))
        history.save_bus(city, records)  # 存進資料庫（BUS_POSITION），點公車可以看軌跡
        return collection([feature for _, feature in latest.values()])

    # 免費方案每分鐘只能呼叫 5 次，公車改成 1 分鐘更新一次；過期時先給舊資料、背景更新
    return await cache.get_or_fetch(f"bus:{city}", tdx.ttl(20, 60), fetch, error_ttl=30, background=True)


async def bike_snapshot(city: str) -> tuple[list, dict]:
    """YouBike 原始資料：(站點清單, {StationUID: 即時車數})。地圖和路線規劃共用。"""
    # 站點清單很少變動，存檔一週；車數每 1～2 分鐘更新
    stations = await cached_get(f"v2/Bike/Station/City/{city}", WEEK, persist=True)
    availability = await cached_get(f"v2/Bike/Availability/City/{city}", tdx.ttl(60, 120),
                                    error_ttl=30, background=True)
    by_uid = {a.get("StationUID"): a for a in unwrap(availability)}
    if _saved.get(city) is not availability:  # 抓到新的一批才存（BIKE_STATUS）
        _saved[city] = availability
        history.save_bike(by_uid)
    return unwrap(stations), by_uid


_saved: dict[str, object] = {}


def bike_name(station: dict) -> str:
    name = zh(station.get("StationName"))
    for prefix in ("YouBike2.0_", "YouBike1.0_"):
        name = name.removeprefix(prefix)
    return name


async def bike_stations(city: str) -> dict:
    """公共自行車站點 + 即時可借、可還數量。"""

    async def fetch():
        stations, availability = await bike_snapshot(city)
        features = []
        for s in stations:
            pos = s.get("StationPosition") or {}
            lon, lat = pos.get("PositionLon"), pos.get("PositionLat")
            if not lon or not lat:
                continue
            a = availability.get(s.get("StationUID")) or {}
            detail = a.get("AvailableRentBikesDetail") or {}
            features.append(point_feature(lon, lat, {
                "name": bike_name(s),
                "rent": a.get("AvailableRentBikes"),
                "return": a.get("AvailableReturnBikes"),
                "ebikes": detail.get("ElectricBikes"),
                "capacity": s.get("BikesCapacity"),
                "status": BIKE_SERVICE_STATUS.get(a.get("ServiceStatus")),
            }))
        return collection(features)

    return await cache.get_or_fetch(f"bike:{city}", 30, fetch)


# ---------- 點公車：這條路線會經過哪些站 ----------

ROUTE_STOPS_SQL = """
SELECT s.stop_id, s.name_zh AS name, ST_X(s.geom::geometry) AS lon, ST_Y(s.geom::geometry) AS lat, rs.sequence
FROM bus_route_stop rs JOIN bus_stop s USING (stop_id)
WHERE rs.route_id = $1 AND rs.direction = $2
ORDER BY rs.sequence
"""


def pick_route_stops(raw, route_id: str, direction: int) -> list[dict]:
    """TDX StopOfRoute → 這個方向的站牌（依站序）。同一條路線有好幾個支線時，取站數最多的那個。"""
    best: list[dict] = []
    for r in unwrap(raw):
        if r.get("RouteUID") != route_id or int(r.get("Direction") or 0) != direction:
            continue
        stops = []
        for st in sorted(r.get("Stops") or [], key=lambda x: int(x.get("StopSequence") or 0)):
            pos = st.get("StopPosition") or {}
            if pos.get("PositionLon") and pos.get("PositionLat"):
                stops.append({"id": st.get("StopUID"), "name": zh(st.get("StopName")),
                              "lon": pos["PositionLon"], "lat": pos["PositionLat"],
                              "sequence": int(st.get("StopSequence") or 0)})
        if len(stops) > len(best):
            best = stops
    return best


def pick_route_shape(raw, route_id: str, direction: int) -> list | None:
    """TDX 公車路線線型（WKT）→ 這個方向最長的一段 [[經度, 緯度], ...]。"""
    candidates = [r for r in unwrap(raw) if r.get("RouteUID") == route_id]
    same_dir = [r for r in candidates if r.get("Direction") is not None and int(r["Direction"]) == direction]
    lines = [line for r in (same_dir or candidates) for line in parse_wkt_lines(r.get("Geometry"))]
    if not lines:
        return None
    return [[round(x, 6), round(y, 6)] for x, y in max(lines, key=len)]


def plate_etas(raw, route_id: str, direction: int, plate: str) -> dict[str, int]:
    """TDX 預估到站 → 這台車（車牌）到每一站還要幾秒：{StopUID: 秒}。
    每一站通常只列「下一班」；如果下一班是別台車，就看 Estimates 清單裡有沒有這台。"""
    out: dict[str, int] = {}
    for r in unwrap(raw):
        if r.get("RouteUID") != route_id or int(r.get("Direction") or 0) != direction:
            continue
        cands = [(r.get("PlateNumb"), r.get("EstimateTime"))]
        cands += [(e.get("PlateNumb"), e.get("EstimateTime")) for e in r.get("Estimates") or [] if isinstance(e, dict)]
        for p, sec in cands:
            if p and p == plate and sec is not None:
                try:
                    out[r.get("StopUID")] = int(sec)
                except (TypeError, ValueError):
                    pass
                break
    return out


async def bus_route(city: str, route_id: str, route_name: str, direction: int, plate: str | None = None) -> dict:
    """GET /api/bus/route 用：路線線型 + 沿途站牌。站牌先查資料庫（BUS_ROUTE_STOP），沒有才問 TDX。"""
    stops, source = [], "db"
    if db.ready:
        rows = await db.fetch(ROUTE_STOPS_SQL, route_id, direction) or []
        stops = [{"id": r["stop_id"], "name": r["name"], "lon": round(r["lon"], 6), "lat": round(r["lat"], 6),
                  "sequence": r["sequence"]} for r in rows]
    name = quote(route_name, safe="")
    if not stops:
        source = "tdx"
        raw = await cached_get(f"v2/Bus/StopOfRoute/City/{city}/{name}", WEEK, persist=True)
        stops = pick_route_stops(raw, route_id, direction)
    shape = None
    try:  # 線型抓不到就算了，前端會把站牌連起來
        shape = pick_route_shape(await cached_get(f"v2/Bus/Shape/City/{city}/{name}", 30 * DAY, persist=True),
                                 route_id, direction)
    except Exception:  # noqa: BLE001
        pass
    if plate and stops:  # 這台車到後面每一站的預估時間（TDX 預估到站，30～60 秒內共用）
        try:
            raw = await cached_get(f"v2/Bus/EstimatedTimeOfArrival/City/{city}/{name}", tdx.ttl(30, 60), error_ttl=30)
            etas = plate_etas(raw, route_id, direction, plate)
        except Exception:  # noqa: BLE001
            etas = {}
        for s in stops:
            s["eta"] = etas.get(s.get("id"))
    return {"route_id": route_id, "route": route_name, "direction": direction, "stops": stops,
            "shape": shape, "source": source}


# ---------- 公車路線動態（像「台灣等公車」：整條路線每一站還有幾分鐘、車子在哪） ----------

STOP_POS_SQL = "SELECT stop_id, ST_X(geom::geometry) AS lon, ST_Y(geom::geometry) AS lat FROM bus_stop WHERE stop_id = ANY($1::text[])"


def build_timetable(rows: list[dict], route_id: str, buses: dict[int, dict[str, list[str]]] | None = None) -> list[dict]:
    """預估到站（boards.parse_eta 的格式）→ 兩個方向，每個方向依站序列出每一站的狀態和車子位置。
    buses：已經知道每台車在哪一站時（開放資料的 BusEvent）直接用 {方向: {站牌: [車牌]}}，不用從預估到站猜。"""
    from .boards import eta_text  # 避免循環匯入
    out = []
    for direction in (0, 1):
        stops = sorted((r for r in rows if r["route_id"] == route_id and (r.get("direction") or 0) == direction),
                       key=lambda r: (r.get("sequence") or 0))
        if not stops:
            continue
        # 每台車的「下一站」＝它預估最快到的那一站：在那一站前面畫一台公車
        nearest: dict[str, tuple[int, str]] = {}
        for r in stops:
            if r.get("plate") and r.get("seconds") is not None and r.get("status") in (None, 0):
                if r["plate"] not in nearest or r["seconds"] < nearest[r["plate"]][0]:
                    nearest[r["plate"]] = (r["seconds"], r["stop_id"])
        bus_at: dict[str, list[str]] = {}
        for plate, (_, sid) in nearest.items():
            bus_at.setdefault(sid, []).append(plate)
        if buses is not None:
            bus_at = buses.get(direction, {})
        items = []
        for r in stops:
            text, state, minutes = eta_text(r)
            items.append({"id": r["stop_id"], "name": r["stop"], "sequence": r.get("sequence"), "text": text,
                          "state": state, "minutes": minutes, "buses": sorted(bus_at.get(r["stop_id"], []))})
        out.append({"direction": direction, "headsign": stops[-1]["stop"], "from": stops[0]["stop"], "stops": items,
                    "bus_count": len(nearest) if buses is None else sum(len(v) for v in bus_at.values())})
    return out


def pick_route_id(rows: list[dict], near: tuple[float, float] | None, positions: dict[str, tuple[float, float]]) -> str | None:
    """同一個路線名稱底下可能有好幾條（支線、不同縣市）：有上車地點就選離它最近的那條，不然選站最多的。"""
    by_route: dict[str, list[dict]] = {}
    for r in rows:
        if r.get("route_id"):
            by_route.setdefault(r["route_id"], []).append(r)
    if not by_route:
        return None
    if near and positions:
        def gap(rid):
            ds = [(positions[r["stop_id"]][1] - near[0]) ** 2 + (positions[r["stop_id"]][0] - near[1]) ** 2
                  for r in by_route[rid] if r["stop_id"] in positions]
            return min(ds) if ds else float("inf")
        best = min(by_route, key=gap)
        if gap(best) < float("inf"):
            return best
    return max(by_route, key=lambda rid: len(by_route[rid]))


async def bus_timetable(route_name: str, city: str | None = None, route_id: str | None = None,
                        near: tuple[float, float] | None = None) -> dict:
    """GET /api/bus/timetable 用：一條公車路線兩個方向、每一站還有幾分鐘到、哪裡有車。TDX 一次（30～60 秒共用）。"""
    from .boards import CITY_CENTERS, _distance, _route_hours, now_taipei, parse_eta
    if city:
        cities = [city]
    elif near:
        cities = sorted(CITY_CENTERS, key=lambda c: _distance(near[0], near[1], *CITY_CENTERS[c]))[:2]
    else:
        cities = ["Taipei", "NewTaipei"]
    name = quote(route_name, safe="")
    for c in cities:  # 雙北先用市政府的公車開放資料（不花 TDX 額度）
        opened = await taipei_bus.route_rows(c, route_name, route_id, near)
        if opened:
            rid, rows, buses = opened
            directions = build_timetable(rows, rid, buses)
            if directions:
                hours = await _route_hours([rid], now_taipei().weekday())
                for d in directions:
                    h = hours.get((rid, d["direction"]))
                    if h:
                        d["first"], d["last"] = str(h["first_time"])[:5], str(h["last_time"])[:5]
                return {"route": route_name, "route_id": rid, "city": c, "directions": directions,
                        "generated": now_taipei().isoformat(timespec="seconds"),
                        "note": "雙北公車開放資料，約每 30 秒更新"}
    for c in cities:
        try:
            raw = await cached_get(f"v2/Bus/EstimatedTimeOfArrival/City/{c}/{name}", tdx.ttl(30, 60), error_ttl=30)
        except Exception:  # noqa: BLE001 — 這個縣市沒有這條路線
            continue
        rows = parse_eta(raw)
        if not rows:
            continue
        positions = {}
        if near and db.ready:
            pos_rows = await db.fetch(STOP_POS_SQL, list({r["stop_id"] for r in rows if r.get("stop_id")})) or []
            positions = {r["stop_id"]: (r["lon"], r["lat"]) for r in pos_rows}
        rid = route_id if route_id and any(r["route_id"] == route_id for r in rows) else pick_route_id(rows, near, positions)
        if not rid:
            continue
        directions = build_timetable(rows, rid)
        hours = await _route_hours([rid], now_taipei().weekday())
        for d in directions:
            h = hours.get((rid, d["direction"]))
            if h:
                d["first"], d["last"] = str(h["first_time"])[:5], str(h["last_time"])[:5]
        return {"route": route_name, "route_id": rid, "city": c, "directions": directions,
                "generated": now_taipei().isoformat(timespec="seconds"),
                "note": "TDX 公車動態，約每 30～60 秒更新"}
    raise SourceError(f"TDX 找不到「{route_name}」這條公車路線的動態")
