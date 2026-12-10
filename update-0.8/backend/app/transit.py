"""公車即時位置、YouBike 站點即時車數。"""
from __future__ import annotations

from urllib.parse import quote

from . import history
from .cache import cache
from .db import db
from .geo import collection, parse_wkt_lines, point_feature
from .tdx import DAY, WEEK, cached_get, tdx, unwrap, zh

BIKE_SERVICE_STATUS = {0: "停止營運", 1: "正常營運", 2: "暫停營運"}


async def bus_positions(city: str) -> dict:
    """公車 GPS 位置（TDX 動態定時資料，約每 15～30 秒更新）。"""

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
SELECT s.name_zh AS name, ST_X(s.geom::geometry) AS lon, ST_Y(s.geom::geometry) AS lat, rs.sequence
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
                stops.append({"name": zh(st.get("StopName")), "lon": pos["PositionLon"], "lat": pos["PositionLat"],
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


async def bus_route(city: str, route_id: str, route_name: str, direction: int) -> dict:
    """GET /api/bus/route 用：路線線型 + 沿途站牌。站牌先查資料庫（BUS_ROUTE_STOP），沒有才問 TDX。"""
    stops, source = [], "db"
    if db.ready:
        rows = await db.fetch(ROUTE_STOPS_SQL, route_id, direction) or []
        stops = [{"name": r["name"], "lon": round(r["lon"], 6), "lat": round(r["lat"], 6), "sequence": r["sequence"]}
                 for r in rows]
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
    return {"route_id": route_id, "route": route_name, "direction": direction, "stops": stops,
            "shape": shape, "source": source}
