"""捷運列車位置推估的測試（用模擬資料）。

模擬一條 4 站的線，站間時間：站1→站2 120 秒，站2 停 30 秒，站2→站3 100 秒，
站3 停 25 秒，站3→站4 90 秒。全程 365 秒。
"""
import asyncio
from datetime import datetime
from zoneinfo import ZoneInfo

from _support import fake_tdx
from test_gtfs import metro_fixture

from app import config, metro

TAIPEI = ZoneInfo("Asia/Taipei")
WED_0800 = datetime(2026, 11, 25, 8, 0, tzinfo=TAIPEI)  # 星期三，07:00–09:00 每 3 分鐘一班


def make_model(op="KRTC"):
    data = metro_fixture()
    shapes = [{"LineID": "BL", "Geometry": "LINESTRING(121.41 25.0, 121.42 25.0, 121.43 25.0, 121.44 25.0)"}]
    return metro.build_model(op, data["stations"], data["s2s"], data["frequency"], data["lines"], shapes)


def board_row(station, dest, eta_min, line="BL", at=WED_0800):
    return {"StationID": station, "DestinationStationID": dest, "LineID": line, "EstimateTime": eta_min,
            "SrcUpdateTime": at.isoformat()}


def test_model():
    model = make_model()
    assert len(model["patterns"]) == 2  # 只給單一方向，自動補反方向
    forward = model["patterns"][0]
    assert forward["offsets"] == [(0, 0), (120, 150), (250, 275), (365, 365)]
    assert forward["headsign"] == "站4" and forward["line_name"] == "板南線"
    assert forward["color"] == "#E20B65"  # KRTC 沒有 BL 線，用高捷代表色


def test_schedule_only():
    model = make_model()
    trains = metro.estimate_trains(model, None, WED_0800)
    # 每個方向在 365 秒內會有發車時間 -360、-180、0 秒的三班車
    assert len(trains) == 6 and all(t["source"] == "schedule" for t in trains)
    fwd = sorted((t["i"], t["j"], round(t["frac"], 2)) for t in trains if t["pattern"] is model["patterns"][0])
    assert fwd == [(0, 0, 0.0), (1, 2, 0.3), (2, 3, 0.94)], fwd


def test_live_full_board():
    model = make_model("KRTC")  # 高捷的看板列出每一站，所以只用看板推回來的車
    board = metro.parse_board([
        board_row("BL03", "BL04", 1),  # 同一班車：60 秒後到站3 → 發車於 -190 秒
        board_row("BL04", "BL04", 3),  # 同一班車：180 秒後到站4 → 發車於 -185 秒
        board_row("BL02", "BL04", 1),  # 另一班：發車於 -60 秒
        board_row("BL02", "BL01", 2),  # 反方向：發車於 -95 秒
    ], WED_0800)
    trains = metro.estimate_trains(model, board, WED_0800)
    assert len(trains) == 3 and all(t["source"] == "live" for t in trains)
    spots = sorted((t["pattern"]["headsign"], t["i"], t["j"], round(t["frac"], 3)) for t in trains)
    assert spots == [("站1", 1, 1, 0.0), ("站4", 0, 1, 0.5), ("站4", 1, 2, 0.375)], spots


def test_live_partial_board():
    model = make_model("TRTC")  # 北捷看板只列快進站的車：看板的車＋班距補上其他車
    board = metro.parse_board([board_row("BL03", "BL04", 1), board_row("BL04", "BL04", 3),
                               board_row("BL02", "BL04", 1), board_row("BL02", "BL01", 2)], WED_0800)
    trains = metro.estimate_trains(model, board, WED_0800)
    sources = sorted((t["pattern"]["headsign"], t["source"]) for t in trains)
    assert sources == [("站1", "live"), ("站1", "schedule"), ("站1", "schedule"),
                       ("站4", "live"), ("站4", "live"), ("站4", "schedule")], sources


def test_parse_board():
    rows = metro.parse_board([
        {"StationID": "BL02", "EstimateTime": "3", "TripHeadSign": {"Zh_tw": "往站4"}},
        {"StationID": "BL02", "EstimateTime": None},
        {"StationID": "BL02", "EstimateTime": 2, "SrcUpdateTime": "2026-11-25T07:30:00+08:00"},  # 30 分鐘前，太舊
    ], WED_0800)
    assert len(rows) == 2
    assert rows[0]["eta"] == 180 and rows[0]["headsign"] == "往站4" and rows[0]["at"] == 8 * 3600
    assert rows[1]["at"] == 8 * 3600  # 舊時間戳不採用，改用現在時間


def test_match_by_headsign():
    model = make_model("KRTC")
    row = metro.parse_board([{"StationID": "BL02", "EstimateTime": 1, "TripHeadSign": "往站4"}], WED_0800)[0]
    assert metro._pick_pattern(model["patterns"], row)["headsign"] == "站4"
    row = metro.parse_board([{"StationID": "BL02", "EstimateTime": 1, "TripHeadSign": "往站1"}], WED_0800)[0]
    assert metro._pick_pattern(model["patterns"], row)["headsign"] == "站1"


def test_after_midnight_uses_yesterday():
    pattern = make_model()["patterns"][0]
    pattern = {**pattern, "bands": {4: ((9 * 3600, 24 * 3600 + 1800, 360),)}}  # 星期五 09:00–00:30
    sat_0002 = 120  # 星期六 00:02
    deps = metro.scheduled_departures(pattern, sat_0002, 5)
    assert deps == [(0, 360)], deps  # 星期五 24:00 發的那班車還在路上


def test_positions_api():
    async def run():
        data = metro_fixture()
        fake_tdx({
            "v2/Rail/Metro/Station/KRTC": data["stations"],
            "v2/Rail/Metro/S2STravelTime/KRTC": data["s2s"],
            "v2/Rail/Metro/Frequency/KRTC": data["frequency"],
            "v2/Rail/Metro/Line/KRTC": data["lines"],
        })
        config.METRO_LIVE_OPERATORS = []  # 不讀看板
        fc = await metro.positions(["KRTC"])
        assert fc["systems"]["KRTC"]["board"] is False
        assert fc["systems"]["KRTC"]["live"] + fc["systems"]["KRTC"]["schedule"] == len(fc["features"])
        if fc["features"]:
            p = fc["features"][0]["properties"]
            assert p["operator_name"] == "高雄捷運" and p["color"].startswith("#") and p["source"] == "schedule"
            assert all(f["properties"]["bearing"] is None or 0 <= f["properties"]["bearing"] < 360 for f in fc["features"])

    asyncio.run(run())


def timetable_entry(station, dest, times, days=("Wednesday",)):
    return {"StationID": station, "DestinationStationID": dest, "ServiceDay": {d: True for d in days},
            "Timetables": [{"Sequence": i + 1, "DepartureTime": t} for i, t in enumerate(times)]}


def test_timetable_trips_and_positions():
    """逐班時刻表：直達車在每一站都出現但只算一班；從中間站開的區間車另外算；終點在中間站的車開到那站就結束。"""
    data = metro_fixture()
    shapes = [{"LineID": "BL", "Geometry": "LINESTRING(121.41 25.0, 121.42 25.0, 121.43 25.0, 121.44 25.0)"}]
    tt = [
        timetable_entry("BL01", "BL04", ["07:55", "07:58"]),      # 站1 開往站4 的直達車
        timetable_entry("BL02", "BL04", ["07:57", "08:00:30"[:5], "07:59"]),  # 07:57、08:00 是上面兩班經過；07:59 從站2 開
        timetable_entry("BL03", "BL04", ["07:59", "08:02"]),      # 都是經過的車
        timetable_entry("BL01", "BL03", ["07:59"]),               # 只開到站3 的區間車
        timetable_entry("BL01", "BL04", ["08:30"], days=("Sunday",)),  # 別天的不算
    ]
    model = metro.build_model("KRTC", data["stations"], data["s2s"], data["frequency"], data["lines"], shapes, tt)
    fwd = model["patterns"][0]
    metro.day_trips(model, 2)  # 星期三
    metro.day_trips(model, 6)
    trips = sorted(fwd["trips"][2])
    assert trips == [(0, 7 * 3600 + 55 * 60, 3), (0, 7 * 3600 + 58 * 60, 3), (0, 7 * 3600 + 59 * 60, 2),
                     (1, 7 * 3600 + 59 * 60, 3)], trips
    assert fwd["trips"][6] == [(0, 8 * 3600 + 30 * 60, 3)]  # 星期天只有 08:30 那一班，星期三的不算進去
    trains = [t for t in metro.estimate_trains(model, None, WED_0800) if t["pattern"] is fwd]
    assert all(t["source"] == "timetable" for t in trains)
    spots = sorted((t["i"], t["j"]) for t in trains)
    # 08:00 時：07:55 那班在站3→站4；07:58 那班停在站2；07:59 只開到站3 的在站1→站2；07:59 從站2 開的在站2→站3
    assert spots == [(0, 1), (1, 1), (1, 2), (2, 3)], spots
    # 只開到站3 的區間車過了站3 就消失；從站2 開的車不會出現在站2 以前
    later = [t for t in metro.estimate_trains(model, None, WED_0800.replace(minute=4)) if t["pattern"] is fwd]
    assert sorted((t["i"], t["j"]) for t in later) == [(2, 3)]  # 08:04 只剩 07:58 那班在站3→站4
