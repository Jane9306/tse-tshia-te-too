"""GTFS 產生器（台鐵、高鐵、捷運），以及捷運測試共用的模擬資料。"""
import csv
import io
import zipfile
from datetime import date

from app import gtfs_builder


def _secs(t):
    h, m, s = map(int, t.split(":"))
    return h * 3600 + m * 60 + s


def _read_zip(tables):
    buf = io.BytesIO()
    gtfs_builder.write_zip(buf, tables)
    zf = zipfile.ZipFile(buf)
    return {n: list(csv.DictReader(io.StringIO(zf.read(n).decode("utf-8")))) for n in zf.namelist()}


def _validate(t):
    for req in ("agency.txt", "stops.txt", "routes.txt", "trips.txt", "stop_times.txt", "calendar.txt"):
        assert t.get(req), f"缺少 {req}"
    stops = {r["stop_id"] for r in t["stops.txt"]}
    routes = {r["route_id"] for r in t["routes.txt"]}
    services = {r["service_id"] for r in t["calendar.txt"]}
    trips = {r["trip_id"] for r in t["trips.txt"]}
    assert len(trips) == len(t["trips.txt"]), "trip_id 重複"
    for r in t["trips.txt"]:
        assert r["route_id"] in routes and r["service_id"] in services, r
    by_trip = {}
    for r in t["stop_times.txt"]:
        assert r["stop_id"] in stops and r["trip_id"] in trips, r
        by_trip.setdefault(r["trip_id"], []).append(r)
    for tid, rows in by_trip.items():
        rows.sort(key=lambda r: int(r["stop_sequence"]))
        prev = -1
        for r in rows:
            a, d = _secs(r["arrival_time"]), _secs(r["departure_time"])
            assert a <= d and a >= prev, (tid, r)
            prev = d
    assert set(by_trip) == trips, "有 trip 沒有 stop_times"
    bands = {}
    for r in t.get("frequencies.txt", []):
        bands.setdefault(r["trip_id"], []).append((_secs(r["start_time"]), _secs(r["end_time"])))
    for tid, b in bands.items():
        b.sort()
        for x, y in zip(b, b[1:]):
            assert x[1] <= y[0], ("班距時段重疊", tid, b)


def test_tra_gtfs():
    stations = {"1000": {"name": "臺北", "lat": 25.04, "lon": 121.51}, "1010": {"name": "萬華", "lat": 25.03, "lon": 121.49},
                "1020": {"name": "板橋", "lat": 25.01, "lon": 121.46}}
    trains = [
        {"no": "152", "type": "自強(3000)", "from": "臺北", "to": "板橋", "stops": [
            {"id": "1000", "name": "臺北", "arr": 1425.0, "dep": 1425.0},
            {"id": "1010", "name": "萬華", "arr": 1435.0, "dep": 1436.0},
            {"id": "1020", "name": "板橋", "arr": 1445.0, "dep": 1445.0}]},
        {"no": "1203", "type": "區間", "from": "臺北", "to": "萬華", "stops": [
            {"id": "1000", "name": "臺北", "arr": 600, "dep": 600}, {"id": "9999", "name": "?", "arr": 605, "dep": 605},
            {"id": "1010", "name": "萬華", "arr": 610, "dep": 610.5}]},
    ]
    t = _read_zip(gtfs_builder.rail_tables("tra", trains, stations, date(2026, 11, 5)))
    _validate(t)
    assert [r["arrival_time"] for r in t["stop_times.txt"] if r["trip_id"] == "tra-152"][-1] == "24:05:00"
    assert {r["route_short_name"] for r in t["routes.txt"]} == {"自強", "區間"}


WEEKDAY_NAMES = gtfs_builder.WEEKDAYS


def _one_day(name):
    return {d: (1 if d == name else 0) for d in WEEKDAY_NAMES}


def metro_fixture():
    """一條 4 站的線，只有單一方向的站間時間，平日每天一筆班距（時段有重疊），假日另一筆。"""
    hops = [{"Sequence": 1, "FromStationID": "BL01", "ToStationID": "BL02", "RunTime": 120, "StopTime": 0},
            {"Sequence": 2, "FromStationID": "BL02", "ToStationID": "BL03", "RunTime": 100, "StopTime": 30},
            {"Sequence": 3, "FromStationID": "BL03", "ToStationID": "BL04", "RunTime": 90, "StopTime": 25}]
    weekday = [{"LineID": "BL", "RouteID": "BL-1", "ServiceDay": _one_day(d), "Headways": [
        {"StartTime": "06:00", "EndTime": "07:00", "MinHeadwayMins": 6, "MaxHeadwayMins": 8},
        {"StartTime": "07:00", "EndTime": "09:00", "MinHeadwayMins": 2, "MaxHeadwayMins": 4},
        {"StartTime": "08:30", "EndTime": "24:00", "MinHeadwayMins": 4, "MaxHeadwayMins": 8}]}
        for d in ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday")]
    weekend = [{"LineID": "BL", "RouteID": "BL-1",
                "ServiceDay": {**{d: 0 for d in WEEKDAY_NAMES}, "Saturday": 1, "Sunday": 1},
                "Headways": [{"StartTime": "06:00", "EndTime": "00:00", "MinHeadwayMins": 5, "MaxHeadwayMins": 7}]}]
    return {
        "name": "臺北捷運",
        "stations": [{"StationID": f"BL{i:02d}", "StationName": {"Zh_tw": f"站{i}"},
                      "StationPosition": {"PositionLon": 121.4 + i * 0.01, "PositionLat": 25.0}} for i in range(1, 5)],
        "lines": [{"LineID": "BL", "LineName": {"Zh_tw": "板南線"}}],
        "s2s": [{"LineID": "BL", "RouteID": "BL-1", "TravelTimes": hops}] * 2,
        "frequency": weekday + weekend,
    }


def test_metro_gtfs():
    tables, _ = gtfs_builder.metro_tables({"TRTC": metro_fixture()}, date(2026, 11, 5))
    t = _read_zip(tables)
    _validate(t)
    assert len(t["trips.txt"]) == 4  # 2 個方向 × 平日、假日
    assert {r["service_id"] for r in t["calendar.txt"]} == {"M1111100", "M0000011"}
    first = next(r["trip_id"] for r in t["trips.txt"] if r["trip_id"].endswith("M1111100"))
    bands = [(r["start_time"], r["end_time"], r["headway_secs"]) for r in t["frequencies.txt"] if r["trip_id"] == first]
    assert bands == [("06:00:00", "07:00:00", "420"), ("07:00:00", "09:00:00", "180"), ("09:00:00", "24:00:00", "360")]
    reverse = next(r for r in t["trips.txt"] if r["direction_id"] == "1")
    stops = [r["stop_id"] for r in t["stop_times.txt"] if r["trip_id"] == reverse["trip_id"]]
    assert stops == ["TRTC_BL04", "TRTC_BL03", "TRTC_BL02", "TRTC_BL01"] and reverse["trip_headsign"] == "站1"


def test_metro_gtfs_skips_bad_hops():
    data = metro_fixture()
    bad = [dict(h) for h in data["s2s"][0]["TravelTimes"]]
    bad[1]["RunTime"] = 88 * 60  # 高雄輕軌曾出現的錯誤：一站要 88 分鐘
    data["s2s"] = [{"LineID": "C", "RouteID": "C-1", "TravelTimes": bad}]
    tables, warnings = gtfs_builder.metro_tables({"KLRT": data}, date(2026, 11, 5))
    assert not tables["trips.txt"] and any("不合理" in w for w in warnings), warnings
