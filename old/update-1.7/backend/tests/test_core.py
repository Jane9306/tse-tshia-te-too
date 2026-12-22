"""地理計算、台鐵推估、公車、YouBike、快取、船舶的測試（用模擬資料）。"""
import asyncio

from _support import fake_tdx

from app import geo, rail, transit
from app.ships import ShipTracker


def test_wkt():
    lines = geo.parse_wkt_lines("MULTILINESTRING((121.0 25.0, 121.1 25.0),(121.1 25.0, 121.1 25.1))")
    assert lines == [[(121.0, 25.0), (121.1, 25.0)], [(121.1, 25.0), (121.1, 25.1)]]
    assert geo.parse_wkt_lines("LINESTRING (120 23, 120.5 23.5)") == [[(120.0, 23.0), (120.5, 23.5)]]


def test_snapper_follows_track():
    # L 形鐵路，兩站在兩端，走一半應該在轉角附近，而不是兩站連線的中點
    track = [(121.0, 25.0), (121.05, 25.0), (121.1, 25.0), (121.1, 25.05), (121.1, 25.1)]
    snap = geo.TrackSnapper([track])
    a, b = (121.0, 25.0005), (121.1005, 25.1)
    mid = snap.position(a, b, 0.5)
    assert abs(mid[0] - 121.1) < 0.002 and abs(mid[1] - 25.0) < 0.006, mid
    q = snap.position(a, b, 0.25)
    assert abs(q[1] - 25.0) < 0.001 and 121.04 < q[0] < 121.06, q
    far = snap.position((120.0, 24.0), (120.2, 24.0), 0.5)  # 離線太遠 → 走直線
    assert abs(far[0] - 120.1) < 1e-9


STOPS = [
    {"id": "A", "name": "甲", "arr": 600, "dep": 600},
    {"id": "B", "name": "乙", "arr": 610, "dep": 612},
    {"id": "C", "name": "丙", "arr": 630, "dep": 630},
]


def test_estimate_schedule_only():
    assert rail.estimate(STOPS, 590) is None
    assert rail.estimate(STOPS, 599.5)[:4] == (0, 0, 0.0, "at")
    r = rail.estimate(STOPS, 605)
    assert r[:2] == (0, 1) and abs(r[2] - 0.5) < 1e-9 and r[3:] == ("run", "schedule")
    assert rail.estimate(STOPS, 611)[:4] == (1, 1, 0.0, "at")
    r = rail.estimate(STOPS, 621)
    assert r[:2] == (1, 2) and abs(r[2] - 0.5) < 1e-9
    assert rail.estimate(STOPS, 630.5)[:4] == (2, 2, 0.0, "at")
    assert rail.estimate(STOPS, 640) is None


def test_estimate_with_delay_and_live():
    r = rail.estimate(STOPS, 615, delay=10)  # 誤點 10 分鐘：10:15 時還在甲→乙一半
    assert r[:2] == (0, 1) and abs(r[2] - 0.5) < 1e-9
    r = rail.estimate(STOPS, 640, delay=15, live={"station": "B", "status": 2, "delay": 15})
    assert r[:2] == (1, 2) and r[4] == "live"
    assert rail.estimate(STOPS, 700, live={"station": "B", "status": 1, "delay": 0})[:4] == (1, 1, 0.0, "at")
    r = rail.estimate(STOPS, 601, live={"station": "B", "status": 0, "delay": 0})
    assert r[:2] == (0, 1) and r[2] >= 0.85
    assert rail.estimate(STOPS, 631, live={"station": "C", "status": 2, "delay": 0}) is None


TRA = {
    "v3/Rail/TRA/Station": {"Stations": [
        {"StationID": "1000", "StationName": {"Zh_tw": "臺北"}, "StationPosition": {"PositionLon": 121.0, "PositionLat": 25.0}},
        {"StationID": "1010", "StationName": {"Zh_tw": "萬華"}, "StationPosition": {"PositionLon": 121.1, "PositionLat": 25.1}},
        {"StationID": "1020", "StationName": {"Zh_tw": "板橋"}, "StationPosition": {"PositionLon": 121.2, "PositionLat": 25.1}},
    ]},
    "v3/Rail/TRA/DailyTrainTimetable/Today": {"TrainTimetables": [
        {"TrainInfo": {"TrainNo": "152", "TrainTypeName": {"Zh_tw": "自強(3000)"},
                       "StartingStationName": {"Zh_tw": "臺北"}, "EndingStationName": {"Zh_tw": "板橋"}},
         "StopTimes": [
             {"StopSequence": 2, "StationID": "1010", "StationName": {"Zh_tw": "萬華"}, "ArrivalTime": "23:55", "DepartureTime": "23:56"},
             {"StopSequence": 1, "StationID": "1000", "StationName": {"Zh_tw": "臺北"}, "ArrivalTime": "23:45", "DepartureTime": "23:45"},
             {"StopSequence": 3, "StationID": "1020", "StationName": {"Zh_tw": "板橋"}, "ArrivalTime": "00:05", "DepartureTime": "00:05"},
         ]},
    ]},
    "v3/Rail/TRA/TrainLiveBoard": {"TrainLiveBoards": [
        {"TrainNo": "152", "StationID": "1010", "TrainStationStatus": 2, "DelayTime": 3}]},
    "v3/Rail/TRA/Shape": {"Shapes": [
        {"LineID": "WL", "Geometry": "LINESTRING(121.0 25.0, 121.0 25.1, 121.1 25.1, 121.2 25.1)"}]},
}


def test_tra_pipeline():
    async def run():
        fake_tdx(TRA)
        trains = await rail._timetable("tra")
        stops = trains[0]["stops"]
        assert [s["id"] for s in stops] == ["1000", "1010", "1020"]
        assert stops[2]["arr"] == 1445  # 00:05 跨日 → 24:05
        stations = await rail._stations("tra")
        snapper = await rail._snapper("tra")
        live = await rail._live("tra")

        fc = rail._build_features("tra", trains, stations, snapper, live, 23 * 60 + 59)
        p = fc["features"][0]["properties"]
        assert p["prev"] == "萬華" and p["next"] == "板橋" and p["delay"] == 3 and p["source"] == "live", p
        assert p["bearing"] == 90, p  # 萬華 → 板橋 正東：車頭朝右
        assert isinstance(p["speed"], int) and p["speed"] >= 0, p

        # 只有時刻表：23:50 在臺北→萬華一半，沿 L 形線應在轉角 (121.0, 25.1) 附近
        fc = rail._build_features("tra", trains, stations, snapper, {}, 23 * 60 + 50)
        c = fc["features"][0]["geometry"]["coordinates"]
        assert abs(c[0] - 121.0) < 0.01 and abs(c[1] - 25.09) < 0.02, c

    asyncio.run(run())


BUS_BIKE = {
    "v2/Bus/RealTimeByFrequency/City/Taipei": [
        {"PlateNumb": "KKA-1234", "RouteName": {"Zh_tw": "307"}, "Direction": 0, "Speed": 20,
         "BusPosition": {"PositionLon": 121.5, "PositionLat": 25.04}, "GPSTime": "2026-11-05T10:00:00+08:00"},
        {"PlateNumb": "KKA-1234", "RouteName": {"Zh_tw": "307"}, "Direction": 0, "Speed": 25,
         "BusPosition": {"PositionLon": 121.6, "PositionLat": 25.05}, "GPSTime": "2026-11-05T10:00:20+08:00"},
        {"PlateNumb": "EAL-0001", "RouteName": {"Zh_tw": "紅30"}, "BusPosition": {"PositionLon": None, "PositionLat": None}},
    ],
    "v2/Bike/Station/City/Taipei": [
        {"StationUID": "TPE1", "StationName": {"Zh_tw": "YouBike2.0_捷運科技大樓站"},
         "StationPosition": {"PositionLon": 121.54, "PositionLat": 25.02}, "BikesCapacity": 28}],
    "v2/Bike/Availability/City/Taipei": [
        {"StationUID": "TPE1", "AvailableRentBikes": 5, "AvailableReturnBikes": 23, "ServiceStatus": 1,
         "AvailableRentBikesDetail": {"ElectricBikes": 1}}],
}


def test_bus_bike_and_cache():
    async def run():
        calls = fake_tdx(BUS_BIKE)
        bus = await transit.bus_positions("Taipei")
        assert len(bus["features"]) == 1 and bus["features"][0]["geometry"]["coordinates"] == [121.6, 25.05]
        bike = await transit.bike_stations("Taipei")
        bp = bike["features"][0]["properties"]
        assert bp["name"] == "捷運科技大樓站" and bp["rent"] == 5 and bp["status"] == "正常營運", bp
        n = len(calls)
        await transit.bus_positions("Taipei")  # 20 秒內再要一次不應該再打 TDX
        assert len(calls) == n

    asyncio.run(run())


def test_ship_messages():
    t = ShipTracker()
    t._handle({"MessageType": "ShipStaticData", "MetaData": {"MMSI": 416000001, "ShipName": "TAIMA STAR@@@ "},
               "Message": {"ShipStaticData": {"Type": 60, "Destination": "MATSU"}}})
    t._handle({"MessageType": "PositionReport", "MetaData": {"MMSI": 416000001, "latitude": 25.15, "longitude": 121.4},
               "Message": {"PositionReport": {"Sog": 18.2, "Cog": 350.1, "TrueHeading": 511}}})
    g = t.geojson()["features"][0]["properties"]
    assert g["name"] == "TAIMA STAR" and g["passenger"] and g["heading"] is None and g["destination"] == "MATSU", g


def test_bearing():
    from app.geo import bearing
    assert bearing((121.0, 25.0), (121.0, 25.1)) == 0
    assert bearing((121.0, 25.0), (121.1, 25.0)) == 90
    assert bearing((121.1, 25.0), (121.0, 25.0)) == 270
    assert bearing((121.0, 25.1), (121.0, 25.0)) == 180
    assert bearing((121.0, 25.0), (121.0, 25.0)) is None


def test_heading_at_station_looks_ahead():
    stations = {"A": {"lon": 121.0, "lat": 25.0}, "B": {"lon": 121.1, "lat": 25.0}, "C": {"lon": 121.0, "lat": 25.0001}}
    stops = [{"id": "A"}, {"id": "B"}, {"id": "C"}]
    assert rail._heading(stops, 0, 0, stations) == 90   # 停在起站：看下一站（往東）
    assert rail._heading(stops, 2, 2, stations) == 270  # 停在終點站：看上一站來的方向（往西）


STOP_OF_ROUTE = [
    {"RouteUID": "TPE10132", "Direction": 0, "Stops": [
        {"StopName": {"Zh_tw": "公館"}, "StopSequence": 1, "StopPosition": {"PositionLon": 121.534, "PositionLat": 25.014}},
        {"StopName": {"Zh_tw": "臺大醫院"}, "StopSequence": 2, "StopPosition": {"PositionLon": 121.518, "PositionLat": 25.041}}]},
    {"RouteUID": "TPE10132", "Direction": 0, "Stops": [  # 支線：站比較少，不選
        {"StopName": {"Zh_tw": "公館"}, "StopSequence": 1, "StopPosition": {"PositionLon": 121.534, "PositionLat": 25.014}}]},
    {"RouteUID": "TPE10132", "Direction": 1, "Stops": [
        {"StopName": {"Zh_tw": "臺大醫院"}, "StopSequence": 1, "StopPosition": {"PositionLon": 121.518, "PositionLat": 25.041}}]},
]
SHAPES = [
    {"RouteUID": "TPE10132", "Direction": 1, "Geometry": "LINESTRING(121.5 25.0, 121.6 25.1)"},
    {"RouteUID": "TPE10132", "Direction": 0, "Geometry": "LINESTRING(121.534 25.014, 121.52 25.03, 121.518 25.041)"},
]


def test_bus_route_from_tdx_when_db_is_off():
    async def run():
        from urllib.parse import quote
        from app import transit
        fake_tdx({f"v2/Bus/StopOfRoute/City/Taipei/{quote('307')}": STOP_OF_ROUTE,
                  f"v2/Bus/Shape/City/Taipei/{quote('307')}": SHAPES})
        r = await transit.bus_route("Taipei", "TPE10132", "307", 0)
        assert [s["name"] for s in r["stops"]] == ["公館", "臺大醫院"] and r["source"] == "tdx"
        assert r["shape"][0] == [121.534, 25.014] and len(r["shape"]) == 3
        assert transit.pick_route_shape(SHAPES, "TPE10132", 1)[0] == [121.5, 25.0]
        assert transit.pick_route_shape(SHAPES, "OTHER", 0) is None

    asyncio.run(run())


def test_motion_profile():
    from app import motion
    f = lambda t: motion.distance_fraction(t, 3000, 180, 0.6)
    assert f(0) == 0 and f(1) == 1
    assert f(0.1) < 0.1 and f(0.9) > 0.9          # 剛出站比等速慢、快進站時已經走了大部分
    assert abs(f(0.5) - 0.5) < 1e-9                  # 對稱：時間一半就是距離一半
    assert all(f(a / 20) <= f((a + 1) / 20) for a in range(20))  # 一直往前，不會倒退
    assert abs(motion.distance_fraction(0.3, 50000, 100, 0.5) - motion.distance_fraction(0.3, 50000, 100, 0.5)) < 1e-12
    assert motion.distance_fraction(0.4, 0, 100, 0.5) == 0.4  # 沒有距離資料就照時間比例


def test_track_path_and_heading():
    from app.geo import TrackSnapper
    snap = TrackSnapper([[(121.0, 25.0), (121.0, 25.1), (121.1, 25.1)]])
    a, b = (121.0, 25.0), (121.1, 25.1)
    path = snap.path(a, b)
    assert path[0] == (121.0, 25.0) and (121.0, 25.1) in path and abs(path[-1][0] - 121.1) < 1e-9
    assert snap.heading(a, b, 0.2) == 0 and snap.heading(a, b, 0.8) == 90  # 先往北、轉彎後往東
    assert snap.length(a, b) > 20000
    half = snap.path(a, b, 0.0, 0.5)
    assert abs(half[-1][1] - 25.0) > 0.09  # 一半的位置在轉角附近


def test_train_run():
    async def run():
        fake_tdx(TRA)
        trains = await rail._timetable("tra")
        stations = await rail._stations("tra")
        snapper = await rail._snapper("tra")
        live = await rail._live("tra")
        r = rail.train_run("tra", trains[0], stations, snapper, live.get("152"), 23 * 60 + 59)
        assert r["no"] == "152" and r["delay"] == 3 and [s["name"] for s in r["stops"]] == ["臺北", "萬華", "板橋"]
        assert r["stops"][0]["passed"] and r["stops"][1]["passed"] and not r["stops"][2]["passed"]
        assert r["stops"][2]["arr"] == "00:05" and r["stops"][2]["est"] == "00:08"  # 誤點 3 分
        assert len(r["passed"]) >= 3 and len(r["ahead"]) >= 2
        assert r["passed"][-1] == r["ahead"][0]  # 兩段在列車目前的位置接起來

    asyncio.run(run())


def test_speed_profile():
    from app import motion
    v = lambda t: motion.speed_kmh(t, 3000, 180, 0.6)
    assert v(0) == 0 and v(1) == 0                 # 停在站上
    assert v(0.05) < v(0.2) <= v(0.5)              # 出站慢慢加速
    assert abs(v(0.5) - v(0.4)) < 1e-9             # 中間等速
    assert 60 < v(0.5) < 80                        # 3 公里開 3 分鐘：最高約 70 公里
    assert motion.speed_kmh(0.5, 0, 180, 0.6) is None
    # 高鐵：40 公里開 12 分鐘，最高時速應該接近 230～300
    assert 220 < motion.speed_kmh(0.5, 40000, 720, 0.5) < 300


def test_plate_etas():
    from app import transit
    raw = [
        {"RouteUID": "R", "Direction": 0, "StopUID": "S1", "PlateNumb": "KKA-1", "EstimateTime": 60},
        {"RouteUID": "R", "Direction": 0, "StopUID": "S2", "PlateNumb": "KKA-9", "EstimateTime": 30,  # 下一班是別台車
         "Estimates": [{"PlateNumb": "KKA-9", "EstimateTime": 30}, {"PlateNumb": "KKA-1", "EstimateTime": 200}]},
        {"RouteUID": "R", "Direction": 0, "StopUID": "S3", "PlateNumb": "KKA-9", "EstimateTime": 90},
        {"RouteUID": "R", "Direction": 1, "StopUID": "S1", "PlateNumb": "KKA-1", "EstimateTime": 999},  # 反方向不算
    ]
    assert transit.plate_etas(raw, "R", 0, "KKA-1") == {"S1": 60, "S2": 200}
