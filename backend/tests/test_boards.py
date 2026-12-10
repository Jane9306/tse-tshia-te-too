"""站點即時看板、行程每一段的即時資訊。沒有資料庫也能測（用假的 TDX）。"""
import asyncio
from datetime import datetime
from zoneinfo import ZoneInfo

from _support import fake_tdx
from app import boards, history

TAIPEI = ZoneInfo("Asia/Taipei")


def train(no, type_, to, stops):
    return {"no": no, "type": type_, "from": "臺北", "to": to,
            "stops": [{"id": sid, "name": sid, "arr": arr, "dep": dep} for sid, arr, dep in stops]}


def test_rail_rows_delay_and_order():
    trains = [
        train("172", "自強", "潮州", [("1000", 600, 600), ("1020", 610, 611)]),   # 10:00 開，晚 8 分
        train("1101", "區間", "新竹", [("1000", 605, 606), ("1020", 616, 617)]),  # 10:06 開，沒有即時資料
        train("99", "區間", "臺北", [("1020", 560, 561), ("1000", 598, 598)]),    # 終點是臺北：不列出
        train("50", "莒光", "高雄", [("1000", 400, 400), ("1020", 410, 411)]),    # 早就開走了
    ]
    live = {"172": {"delay": 8.0, "station": "1000", "status": 1}}
    rows = boards.rail_rows("tra", trains, "1000", now_min=603, live=live)
    assert [r["line"] for r in rows] == ["區間 1101", "自強 172"]  # 誤點的車排到後面
    assert rows[1]["status"] == "晚 8 分" and rows[1]["state"] == "late" and rows[1]["minutes"] == 5
    assert rows[1]["time"] == "10:00" and rows[1]["headsign"] == "往 潮州"
    assert rows[0]["status"] == "" and rows[0]["state"] == "info"


def pattern(headway=300):
    return {"line": "BL", "line_name": "板南線", "color": "#0070BD", "headsign": "南港展覽館",
            "stations": ["BL11", "BL12", "BL13"], "names": ["西門", "台北車站", "善導寺"],
            "coords": [(121.5081, 25.0421), (121.5172, 25.0461), (121.5232, 25.0448)],
            "offsets": [(0, 0), (120, 150), (240, 240)], "duration": 240,
            "bands": {d: ((6 * 3600, 24 * 3600, headway),) for d in range(7)}}


def test_next_departures():
    p = pattern(300)
    assert boards.next_departures(p, 8 * 3600 + 10, 0, count=2) == [8 * 3600 + 300, 8 * 3600 + 600]
    assert boards.next_departures(p, 5 * 3600, 0, count=1) == [6 * 3600]  # 首班車前
    assert boards.next_departures(p, 3 * 3600, 0, count=1) == []  # 兩小時內沒有車
    assert boards.next_departures(p, 23 * 3600 + 3590, 0, count=3) == []  # 末班車後


def test_metro_rows_schedule_and_live():
    now = datetime(2026, 12, 7, 8, 0, 0, tzinfo=TAIPEI)  # 星期一 08:00
    model = {"patterns": [pattern(300)]}
    rows = boards.metro_rows(model, "BL12", now)
    assert len(rows) == 1
    r = rows[0]
    # 起點 08:00:00 發車，150 秒後離開台北車站 → 2 分；下一班再 5 分鐘
    assert r["minutes"] == 2 and r["more"] == [7, 12] and r["status"] == "約每 5 分一班" and r["note"] == "依班距推估"
    assert boards.metro_rows(model, "BL13", now) == []  # 終點站不列出
    board = [{"station": "BL12", "dest": "", "headsign": "南港展覽館", "line": "BL", "eta": 60.0, "at": 8 * 3600}]
    live = boards.metro_rows(model, "BL12", now, board)[0]
    assert live["minutes"] == 1 and live["note"] == "到站看板" and live["state"] == "ok"


def test_eta_text():
    assert boards.eta_text({"seconds": 30, "status": 0}) == ("進站中", "soon", 0)
    assert boards.eta_text({"seconds": 150, "status": 0}) == ("2 分", "soon", 2)
    assert boards.eta_text({"seconds": 900, "status": 0}) == ("15 分", "ok", 15)
    assert boards.eta_text({"seconds": None, "status": 3}) == ("末班車已過", "none", None)
    assert boards.eta_text({"status": 1, "next_time": "2026-12-10T05:30:00+08:00"}) == ("05:30 發車", "none", None)


ETA = [
    {"RouteUID": "TPE10132", "RouteName": {"Zh_tw": "307"}, "StopUID": "TPE1", "StopName": {"Zh_tw": "公館"},
     "Direction": 0, "EstimateTime": 240, "StopStatus": 0, "SrcUpdateTime": "2026-12-10T08:00:00+08:00"},
    {"RouteUID": "TPE10417", "RouteName": {"Zh_tw": "0南"}, "StopUID": "TPE1", "StopName": {"Zh_tw": "公館"},
     "Direction": 1, "StopStatus": 3},
    {"RouteUID": "TPE10999", "RouteName": {"Zh_tw": "236"}, "StopUID": "TPE1", "StopName": {"Zh_tw": "公館"},
     "Direction": 0, "EstimateTime": 40, "StopStatus": 0},
]


def test_bus_board_without_database():
    calls = fake_tdx({"v2/Bus/EstimatedTimeOfArrival/City/Taipei?StopUID eq 'TPE1'": ETA})

    async def run():
        board = await boards.board("bus:TPE1")
        assert board["place"]["name"] == "公館"
        rows = board["groups"][0]["rows"]
        assert [(r["line"], r["status"]) for r in rows] == [("236", "進站中"), ("307", "4 分"), ("0南", "末班車已過")]
        assert rows[1]["headsign"] == "去程"  # 沒有資料庫就不知道終點站名
        await boards.board("bus:TPE1")  # 第二次用快取

    asyncio.run(run())
    assert calls.count("v2/Bus/EstimatedTimeOfArrival/City/Taipei?StopUID eq 'TPE1'") == 1


def test_bad_ids():
    fake_tdx({})

    async def run():
        for bad in ("bus:TPE1' or 1 eq 1", "bus:XYZ1", "foo:1"):
            try:
                await boards.board(bad)
            except Exception as e:  # noqa: BLE001
                assert e.__class__.__name__ == "SourceError", bad
            else:
                raise AssertionError(bad)

    asyncio.run(run())


def test_route_names():
    assert sorted(boards.route_names("307(莒光)")) == ["307", "307莒光"]
    assert boards.route_names("紅5") == ["紅5"]


def test_match_metro_pattern():
    p = pattern()
    model = {"op": "TRTC", "patterns": [p, {**p, "line_name": "淡水信義線", "line": "R"}]}
    found = boards._match_pattern([model], (25.0461, 121.5172), (25.0448, 121.5232), "板南線")
    assert found and found[2]["line"] == "BL" and found[3] == 1
    # 方向相反（下車站在上車站前面）：對不到
    assert boards._match_pattern([model], (25.0448, 121.5232), (25.0421, 121.5081), "板南線") is None


def test_tra_leg_and_legs_live():
    fake_tdx({
        "v3/Rail/TRA/Station": {"Stations": [
            {"StationID": "1000", "StationName": {"Zh_tw": "臺北"}, "StationPosition": {"PositionLon": 121.5170, "PositionLat": 25.0478}},
            {"StationID": "1020", "StationName": {"Zh_tw": "板橋"}, "StationPosition": {"PositionLon": 121.4643, "PositionLat": 25.0141}}]},
        "v3/Rail/TRA/TrainLiveBoard": {"TrainLiveBoards": [
            {"TrainNo": "172", "StationID": "1020", "TrainStationStatus": 2, "DelayTime": 3}]},
    })
    legs = [
        {"mode": "walk", "from": {}, "to": {}},
        {"mode": "tra", "train_no": "172", "from": {"name": "臺北", "lat": 25.0478, "lon": 121.5170},
         "to": {"name": "新竹", "lat": 24.80, "lon": 120.97}},
        {"mode": "tra", "train_no": "999", "from": {"name": "臺北", "lat": 25.0478, "lon": 121.5170}, "to": {}},
    ]
    result = asyncio.run(boards.legs_live(legs))
    assert result[0] is None
    assert result[1] == {"text": "目前在板橋，晚 3 分", "state": "late", "board_id": "tra:1000"}
    assert result[2]["state"] == "info" and result[2]["board_id"] == "tra:1000"


def test_history_without_database_is_silent():
    history.save_bus("Taipei", [{"plate": "A", "time": "2026-12-10T08:00:00+08:00", "lon": 121.5, "lat": 25.0}])
    history.save_bike({"TPE1": {"AvailableRentBikes": 1, "AvailableReturnBikes": 2}})
    assert history.parse_time("2026-12-10T08:00:00+08:00").hour == 8
    assert history.parse_time("bad") is None


def test_runs_today_and_first_last():
    assert boards.runs_today("平日", 0) and not boards.runs_today("平日", 6)
    assert boards.runs_today("假日", 5) and boards.runs_today("週六日", 6) and not boards.runs_today("週一二", 3)
    from datetime import time as t
    rows = [{"headsign": "往 南港展覽館"}, {"headsign": "往 頂埔"}]
    records = [{"destination": "南港展覽館", "service_day": "平日", "first_time": t(6, 2), "last_time": t(0, 20)},
               {"destination": "南港展覽館", "service_day": "假日", "first_time": t(6, 0), "last_time": t(1, 0)}]
    boards.attach_first_last(rows, records, weekday=1)
    assert rows[0]["first"] == "06:02" and rows[0]["last"] == "00:20" and "last" not in rows[1]


def test_transfer_group():
    members = {"tra:1000": {"id": "tra:1000", "name": "臺北", "kind": "tra", "lines": ""},
               "metro:TRTC:BL12": {"id": "metro:TRTC:BL12", "name": "台北車站", "kind": "metro", "lines": "板南線"}}
    paths = [{"from_id": "tra:1000", "to_id": "metro:TRTC:BL12", "walk_time": 250, "source": "估算"},
             {"from_id": "metro:TRTC:BL12", "to_id": "tra:1000", "walk_time": 250, "source": "估算"}]
    g = boards.transfer_group(paths, members)
    assert len(g["rows"]) == 1  # 來回一樣：合成一列
    r = g["rows"][0]
    assert r["line"] == "臺鐵 臺北" and r["headsign"] == "↔ 捷運 台北車站（板南線）" and r["minutes"] == 4


def test_pick_fare_and_options():
    rows = [{"train_type": "自強", "ticket_type": 1, "fare_class": 1, "cabin_class": 0, "price": 177},
            {"train_type": "自強", "ticket_type": 1, "fare_class": 4, "cabin_class": 0, "price": 89},
            {"train_type": "區間", "ticket_type": 1, "fare_class": 1, "cabin_class": 0, "price": 114}]
    assert boards.pick_fare(rows, {"mode": "tra", "line": "區間 1137"}) == 114
    assert boards.pick_fare(rows, {"mode": "tra", "line": "自強 172"}) == 177
    assert boards.pick_fare(rows, {"mode": "tra", "line": "1137"}) == 177  # 認不出車種：取對號列車的價格
    assert boards.fare_options(rows, {"mode": "tra", "line": "自強 172"}) == [{"label": "自強 全票", "price": 177},
                                                                             {"label": "自強 敬老", "price": 89}]
    thsr = [{"train_type": "", "ticket_type": 1, "fare_class": 1, "cabin_class": 2, "price": 1060},
            {"train_type": "", "ticket_type": 1, "fare_class": 1, "cabin_class": 1, "price": 700}]
    assert boards.pick_fare(thsr, {"mode": "thsr"}) == 700
