"""跨運具路線規劃：把 TDX 旅運規劃的回應整理成行程。用模擬資料，不會呼叫 TDX。"""
import asyncio
from datetime import datetime
from zoneinfo import ZoneInfo

import _support  # noqa: F401
from app import maas, rail
from app.polyline import FLEX_CHARS, decode_any

TAIPEI = ZoneInfo("Asia/Taipei")


def encode_flexible(points, precision=5):
    """測試用：把 [(緯度, 經度)] 壓成 Flexible Polyline。"""
    def varint(v):
        out = ""
        while v > 0x1F:
            out += FLEX_CHARS[(v & 0x1F) | 0x20]
            v >>= 5
        return out + FLEX_CHARS[v]

    def signed(v):
        return varint((~v << 1) | 1 if v < 0 else v << 1)

    text = varint(1) + varint(precision)
    lat0 = lon0 = 0
    for lat, lon in points:
        la, lo = round(lat * 10 ** precision), round(lon * 10 ** precision)
        text += signed(la - lat0) + signed(lo - lon0)
        lat0, lon0 = la, lo
    return text


def place(name, lat, lon):
    return {"name": name, "location": {"lat": lat, "lng": lon}}


def sample_response():
    gongguan, taipei_main = (25.0147, 121.5343), (25.0461, 121.5175)
    taichung = (24.1123, 120.6155)
    fast = {
        "sections": [
            {"type": "pedestrian",
             "departure": {"time": "2026-12-03T13:05:00", "place": place("出發地", 25.0173, 121.5398)},
             "arrival": {"time": "2026-12-03T13:12:00", "place": place("公館", *gongguan)},
             "travelSummary": {"duration": 420, "length": 550}},
            {"type": "transit",
             "departure": {"time": "2026-12-03T13:15:00", "place": place("公館", *gongguan)},
             "arrival": {"time": "2026-12-03T13:24:00", "place": place("台北車站", *taipei_main)},
             "transport": {"mode": "subway", "name": "松山新店線", "headsign": "松山"},
             "agency": {"name": "臺北捷運"},
             "polyline": encode_flexible([gongguan, (25.0320, 121.5180), taipei_main]),
             "intermediateStops": [{}, {}, {}],
             "fares": [{"price": {"type": "value", "currency": "TWD", "value": 25}}]},
            {"type": "waiting",
             "departure": {"time": "2026-12-03T13:24:00", "place": place("台北車站", *taipei_main)},
             "arrival": {"time": "2026-12-03T13:31:00", "place": place("台北車站", *taipei_main)}},
            {"type": "transit",
             "departure": {"time": "2026-12-03T13:31:00", "place": place("台北", *taipei_main)},
             "arrival": {"time": "2026-12-03T14:30:00", "place": place("台中", *taichung)},
             "transport": {"mode": "highSpeedTrain", "name": "高鐵 0657", "headsign": "左營"},
             "agency": {"name": "台灣高鐵"},
             "fares": [{"price": {"value": 700}}]},
        ],
    }
    slow = {
        "sections": [
            {"type": "transit",
             "departure": {"time": "2026-12-03T13:20:00", "place": place("台北", *taipei_main)},
             "arrival": {"time": "2026-12-03T15:45:00", "place": place("台中", *taichung)},
             "transport": {"mode": "regionalTrain", "name": "區間車 2213", "headsign": "彰化"},
             "agency": {"name": "臺鐵"}},
        ],
    }
    return {"data": {"routes": [slow, fast, fast]}}  # 故意放一個重複的方案


def test_parse_response_builds_journeys():
    journeys = maas.parse_response(sample_response())
    assert len(journeys) == 2, len(journeys)  # 重複的方案只留一個
    first, second = journeys
    assert first["arrive"] < second["arrive"]  # 先到的排前面
    assert first["modes"] == ["metro", "thsr"], first["modes"]
    assert first["transfers"] == 1 and first["walk_m"] == 550
    assert first["fare"] == 725 and not first["fare_partial"]
    assert first["duration"] == 85 * 60
    metro, wait = first["legs"][1], first["legs"][2]
    assert metro["color"] == "#008659" and metro["headsign"] == "松山" and metro["stops"] == 4
    assert len(metro["geometry"]) == 3 and abs(metro["geometry"][1][1] - 25.032) < 1e-5
    assert wait["mode"] == "wait" and wait["duration"] == 420
    assert first["legs"][0]["geometry"] == [[121.5398, 25.0173], [121.5343, 25.0147]]  # 沒有形狀就畫直線
    assert second["modes"] == ["tra"] and second["legs"][0]["train_no"] == "2213"
    assert second["fare"] is None
    assert first["depart"] == "2026-12-03T13:05:00+08:00"


def test_classify_modes():
    c = maas.classify
    assert c("transit", {"mode": "lightRail", "name": "環狀輕軌"}, "高雄輕軌") == "lightrail"
    assert c("transit", {"mode": "bus", "shortName": "307"}, "首都客運") == "bus"
    assert c("transit", {"mode": "cityTrain", "name": "板南線"}, "臺北捷運") == "metro"
    assert c("transit", {"mode": "regionalTrain", "name": "區間車"}, "") == "tra"
    assert c("pedestrian", {}, "") == "walk"
    assert c("transit", {"mode": "ferry"}, "") == "ferry"


def test_request_params_moves_depart_into_future():
    now = datetime(2026, 12, 3, 13, 0, 20, tzinfo=TAIPEI)
    p = maas.request_params((25.0, 121.5), (24.1, 120.6), None, False, 5, now=now)
    assert p["depart"] == "2026-12-03T13:06:00", p  # 現在 + 5 分鐘，再進位到整分
    assert p["origin"] == "25.000000,121.500000" and p["top"] == "5"
    later = datetime(2026, 12, 3, 18, 30, tzinfo=TAIPEI)
    p = maas.request_params((25.0, 121.5), (24.1, 120.6), later, True, 3, now=now)
    assert p["arrival"] == "2026-12-03T18:30:00" and "depart" not in p


def test_realtime_delay_is_attached_to_tra_legs():
    async def run():
        journeys = maas.parse_response(sample_response())

        async def fake_live(system):
            return {"2213": {"station": "1000", "status": 2, "delay": 4.0}}

        saved = rail._live
        rail._live = fake_live
        try:
            await maas.attach_realtime(journeys)
        finally:
            rail._live = saved
        tra_leg = journeys[1]["legs"][0]
        assert tra_leg["realtime"]["delay"] == 4

    asyncio.run(run())


def test_decode_any_accepts_coordinate_lists():
    assert decode_any([[25.0, 121.5], [25.1, 121.6]]) == [(121.5, 25.0), (121.6, 25.1)]
    assert decode_any([[121.5, 25.0], [121.6, 25.1]]) == [(121.5, 25.0), (121.6, 25.1)]
    assert decode_any({"type": "LineString", "coordinates": [[121.5, 25.0], [121.6, 25.1]]})
    assert decode_any("not a polyline!!") == []
