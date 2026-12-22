"""雙北公車開放資料（taipei_bus.py）的測試：用假的檔案，不連網路。

資料格式照臺北市 Data.Taipei 平台 API 說明文件：
EstimateTime 的 EstimateTime 是秒（-1 尚未發車、-2 交管不停靠、-3 末班駛離、-4 今日未營運），
BusData 的 RouteID 是附屬路線代碼（對應 Route 的 pathAttributeId），BusEvent 的 CarOnStop 0 離站、1 進站。
"""
import asyncio
import gzip
import json

from _support import fake_tdx, reset_cache

from app import boards, config, taipei_bus, transit

ROUTES = [{"Id": 10132, "nameZh": "307", "pathAttributeId": 157460, "departureZh": "莒光", "destinationZh": "板橋前站"},
          {"Id": 10500, "nameZh": "棕6", "pathAttributeId": 160010}]
STOPS = [
    {"Id": 1001, "routeId": 10132, "nameZh": "莒光", "seqNo": 1, "goBack": "0", "longitude": "121.47", "latitude": "25.03"},
    {"Id": 1002, "routeId": 10132, "nameZh": "西門", "seqNo": 2, "goBack": "0", "longitude": "121.50", "latitude": "25.04"},
    {"Id": 1003, "routeId": 10132, "nameZh": "臺北車站", "seqNo": 3, "goBack": "0", "longitude": "121.52", "latitude": "25.05"},
    {"Id": 2001, "routeId": 10132, "nameZh": "臺北車站", "seqNo": 1, "goBack": "1", "longitude": "121.52", "latitude": "25.05"},
    {"Id": 2002, "routeId": 10132, "nameZh": "西門", "seqNo": 2, "goBack": "1", "longitude": "121.50", "latitude": "25.04"},
    {"Id": 3001, "routeId": 10500, "nameZh": "臺大", "seqNo": 1, "goBack": "0", "longitude": "121.53", "latitude": "25.01"},
]
ETA = [{"RouteID": 10132, "StopID": 1001, "EstimateTime": "-1", "GoBack": "2"},
       {"RouteID": 10132, "StopID": 1002, "EstimateTime": "45", "GoBack": "0"},
       {"RouteID": 10132, "StopID": 1003, "EstimateTime": "300", "GoBack": "0"},
       {"RouteID": 10132, "StopID": 2001, "EstimateTime": "-3", "GoBack": "3"},
       {"RouteID": 10500, "StopID": 3001, "EstimateTime": "-4", "GoBack": "0"}]
BUSES = [{"BusID": "EAL-0001", "RouteID": "157460", "GoBack": "0", "Longitude": "121.49", "Latitude": "25.04",
          "Speed": "23", "Azimuth": "75", "DataTime": "2026-12-11 18:30:12", "DutyStatus": "0", "BusStatus": "0"},
         {"BusID": "EAL-0002", "RouteID": "157460", "GoBack": "1", "Longitude": "121.51", "Latitude": "25.05",
          "Speed": "0", "Azimuth": "250", "DataTime": "2026-12-11 18:30:05", "DutyStatus": "0", "BusStatus": "99"}]
EVENTS = [{"BusID": "EAL-0001", "RouteID": "157460", "GoBack": "0", "StopID": "1001", "CarOnStop": "0"},
          {"BusID": "EAL-0003", "RouteID": "157460", "GoBack": "1", "StopID": "2001", "CarOnStop": "1"}]


def gz(rows, wrap=True, bom=False):
    text = json.dumps({"EssentialInfo": {"UpdateTime": "2026-12-11 18:30:00"}, "BusInfo": rows} if wrap else rows,
                      ensure_ascii=False)
    return gzip.compress((("﻿" if bom else "") + text).encode("utf-8"))


FILES = {"Stop": STOPS, "Route": ROUTES, "EstimateTime": ETA, "BusData": BUSES, "BusEvent": EVENTS}


def fake_open_data(files=FILES, fail=False) -> list[str]:
    calls: list[str] = []

    async def download(url):
        calls.append(url)
        if fail:
            raise taipei_bus.SourceError("連不上")
        name = url.rsplit("/Get", 1)[1].removesuffix(".gz")
        return gz(files[name], bom=name == "Stop")

    taipei_bus._download = download
    taipei_bus._state.clear()
    config.CITY_BUS_OPEN = True
    return calls


def net():
    return taipei_bus.build_network(STOPS, ROUTES, "TPE")


def test_decode_formats():
    assert taipei_bus.decode(gz(ETA)) == ETA  # 外層是 {"BusInfo": [...]}
    assert taipei_bus.decode(gz(ETA, wrap=False, bom=True)) == ETA  # 直接是陣列、開頭有 BOM
    assert taipei_bus.decode(json.dumps({"Data": ETA}).encode()) == ETA  # 沒壓縮、別的外層名稱


def test_eta_rows_status_and_order():
    rows = taipei_bus.eta_rows(net(), taipei_bus.compact_eta(ETA), want_stops={1001, 1002, 2001, 3001})
    by = {r["stop_id"]: r for r in rows}
    assert by["TPE1002"]["seconds"] == 45 and by["TPE1002"]["status"] == 0 and by["TPE1002"]["route"] == "307"
    assert by["TPE1001"]["status"] == 1 and by["TPE1001"]["seconds"] is None  # 尚未發車
    assert by["TPE2001"]["status"] == 3 and by["TPE2001"]["direction"] == 1  # 末班駛離；方向從站牌來
    assert by["TPE3001"]["status"] == 4 and by["TPE3001"]["route_id"] == "TPE10500"
    assert boards.eta_text(by["TPE1002"])[0] == "進站中" and boards.eta_text(by["TPE1001"])[0] == "尚未發車"


def test_positions_map_sub_route_and_skip_idle():
    features, records = taipei_bus.positions(net(), BUSES)
    assert len(features) == 1 and len(records) == 1  # 99 非營運的車不畫
    p = features[0]["properties"]
    assert p["route_id"] == "TPE10132" and p["route"] == "307" and p["direction"] == 0  # 附屬路線 157460 → 主路線
    assert p["speed"] == 23 and p["azimuth"] == 75 and p["source"] == "open"
    assert features[0]["geometry"]["coordinates"] == [121.49, 25.04]


def test_bus_at_stops():
    at = taipei_bus.bus_at_stops(net(), EVENTS, 10132)
    assert at == {0: {"TPE1002": ["EAL-0001"]}, 1: {"TPE2001": ["EAL-0003"]}}  # 已離站的畫在下一站


def test_id_match_rate():
    rows = [{"stop_id": "TPE1001", "name_zh": "莒光"}, {"stop_id": "TPE1002", "name_zh": "西門(峨眉)"},
            {"stop_id": "TPE9999", "name_zh": "不在開放資料裡"}, {"stop_id": "NWT1", "name_zh": "別的縣市"}]
    checked, rate = taipei_bus.id_match_rate(net(), rows)
    assert checked == 2 and rate == 0.5


def test_board_uses_open_data_without_tdx():
    calls = fake_tdx({})
    opened = fake_open_data()

    async def run():
        rows = await boards.bus_eta("TPE1002")
        board = await boards.bus_board("TPE1002", rows)
        return rows, board

    rows, board = asyncio.run(run())
    assert calls == [], calls  # 沒有花 TDX 額度
    assert [r["stop_id"] for r in rows] == ["TPE1002"]
    assert board["rows"][0]["line"] == "307" and board["rows"][0]["status"] == "進站中"
    assert "開放資料" in board["note"]
    assert any(u.endswith("/blobbus/GetEstimateTime.gz") for u in opened)


def test_falls_back_to_tdx():
    tdx_rows = {"value": [{"RouteUID": "TPE10132", "RouteName": {"Zh_tw": "307"}, "StopUID": "TPE1002",
                           "StopName": {"Zh_tw": "西門"}, "Direction": 0, "EstimateTime": 120, "StopStatus": 0}]}
    calls = fake_tdx({"v2/Bus/EstimatedTimeOfArrival/City/Taipei": tdx_rows})
    fake_open_data(fail=True)
    rows = asyncio.run(boards.bus_eta("TPE1002"))
    assert rows[0]["seconds"] == 120 and len(calls) == 1  # 開放資料連不上 → TDX
    # 高雄不在開放資料範圍內，直接問 TDX
    reset_cache()
    assert taipei_bus.enabled("Kaohsiung") is False


def test_disabled_when_ids_disagree():
    fake_open_data()
    n = net()
    taipei_bus._state["Taipei"] = {"ok": None}

    class FakeDB:
        ready = True

        async def fetch(self, sql, *args):
            return [{"stop_id": f"TPE{i}", "name_zh": "完全不一樣"} for i in (1001, 1002, 1003, 2001, 2002, 3001)] * 6

    real = taipei_bus.db
    taipei_bus.db = FakeDB()
    try:
        asyncio.run(taipei_bus.verify("Taipei", n))
    finally:
        taipei_bus.db = real
    assert taipei_bus.enabled("Taipei") is False and taipei_bus.status()["Taipei"]["rate"] == 0.0
    taipei_bus._state.clear()


def test_route_timetable_from_open_data():
    calls = fake_tdx({})
    fake_open_data()
    result = asyncio.run(transit.bus_timetable("307", city="Taipei"))
    assert calls == [] and result["route_id"] == "TPE10132"
    go, back = result["directions"]
    assert [s["name"] for s in go["stops"]] == ["莒光", "西門", "臺北車站"]
    assert go["stops"][1]["buses"] == ["EAL-0001"] and go["bus_count"] == 1
    assert [s["text"] for s in go["stops"]] == ["尚未發車", "進站中", "5 分"]
    assert back["stops"][0]["buses"] == ["EAL-0003"]
    assert back["stops"][1]["text"] == "沒有資料"  # 預估到站沒列出的站也要顯示


def test_bus_positions_from_open_data():
    calls = fake_tdx({})
    fake_open_data()
    fc = asyncio.run(transit.bus_positions("Taipei"))
    assert calls == [] and len(fc["features"]) == 1
    assert fc["features"][0]["properties"]["plate"] == "EAL-0001"
