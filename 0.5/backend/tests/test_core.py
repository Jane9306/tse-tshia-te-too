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
