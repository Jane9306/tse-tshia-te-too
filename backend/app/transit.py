"""公車即時位置、YouBike 站點即時車數。"""
from __future__ import annotations

from . import history
from .cache import cache
from .geo import collection, point_feature
from .tdx import WEEK, cached_get, tdx, unwrap, zh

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
