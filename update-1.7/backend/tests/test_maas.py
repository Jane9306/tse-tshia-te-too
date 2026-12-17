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
    assert p["transit"] == "3,4,5,6,7,8,9"  # TDX 規定必填，沒送會回 400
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


def test_real_tdx_response_2026_12_10():
    """2026-12-10 第一次實際呼叫 TDX 的回應（公館 → 臺北車站附近），確認每個欄位都解析得到。"""
    import json
    from pathlib import Path
    raw = json.loads((Path(__file__).parent / "data" / "maas_2026-12-10.json").read_text("utf-8"))
    journeys = maas.parse_response(raw)
    assert len(journeys) == 3
    j = journeys[0]
    assert j["depart"] == "2026-12-10T10:43:42+08:00" and j["arrive"] == "2026-12-10T11:15:03+08:00"
    assert j["fare"] == 36 and not j["fare_partial"] and j["transfers"] == 0 and j["modes"] == ["bus"]
    walk, bus, walk2 = j["legs"]
    assert walk["mode"] == "walk" and walk["distance"] == 443 and walk["to"]["name"] == "捷運公館站"
    assert bus["mode"] == "bus" and bus["line"] == "208" and bus["headsign"] == "捷運劍南路站(植福)"
    assert bus["operator"] == "指南客運" and bus["fare"] == 36 and bus["stops"] == 11
    assert bus["from"]["name"] == "捷運公館站" and bus["to"]["name"] == "臺大醫院"
    assert len(bus["geometry"]) == 12  # 上車站 + 沿途 10 站 + 下車站，不是一條直線
    # 沿途停靠站：去掉跟上車站同名的第一筆，剩 9 站（上車 + 9 + 下車 = 11 站）
    assert len(bus["via"]) == 9 and bus["via"][0]["name"] == "台電大樓" and bus["via"][-1]["name"] == "景福門"
    assert bus["via"][0]["time"] == "2026-12-10T10:52:00+08:00" and "via" not in walk
    assert walk2["mode"] == "walk" and walk2["to"]["name"] == ""


def test_bus_named_after_metro_station_is_still_bus():
    c = lambda t, tr: maas.classify(t, tr, "")
    assert c("transit", {"mode": "Bus", "name": "捷運新店站-板橋", "category": "Bus"}) == "bus"
    assert c("transit", {"mode": "TRA", "name": "自強"}) == "tra"


def test_drop_departed():
    from datetime import timedelta
    now = datetime(2026, 12, 10, 10, 48, tzinfo=TAIPEI)
    js = [{"depart": (now - timedelta(minutes=5)).isoformat()}, {"depart": (now + timedelta(minutes=6)).isoformat()}]
    assert maas.drop_departed(js, now) == js[1:]
    assert maas.drop_departed(js[:1], now) == js[:1]  # 全部都趕不上：不過濾


def test_top_falls_back_when_tdx_rejects_params():
    """TDX 回「API spec params is wrong（40001）」時，方案數改小再試，並記住上限。"""
    import asyncio
    from app.errors import SourceError
    seen = []

    async def fake_request(url, params, **kw):
        seen.append(params["top"])
        if int(params["top"]) > 5:
            raise SourceError('TDX 沒有這項資料（404）：API spec params is wrong.（代碼 40001）')
        return {"result": "success", "data": {"routes": []}}

    old, old_cap = maas.tdx.request, maas._top_cap
    maas.tdx.request = fake_request
    try:
        params, _ = asyncio.run(maas.fetch_raw((25.0, 121.5), (25.1, 121.6), count=8))
        assert seen == ["8", "5"] and params["top"] == "5" and maas._top_cap == 5
        seen.clear()
        asyncio.run(maas.fetch_raw((25.0, 121.5), (25.1, 121.6), count=8))
        assert seen == ["5"]  # 記住上限：第二次直接用 5
    finally:
        maas.tdx.request, maas._top_cap = old, old_cap


def _bus_route(start: datetime, line: str) -> dict:
    from datetime import timedelta
    end = start + timedelta(minutes=20)
    place = lambda name, lat: {"name": name, "type": "station", "location": {"lat": lat, "lng": 121.53}}
    return {"travel_time": 1200, "start_time": start.strftime("%Y-%m-%dT%H:%M:%S"),
            "end_time": end.strftime("%Y-%m-%dT%H:%M:%S"), "transfers": 0, "total_price": 15,
            "sections": [{"type": "transit",
                          "departure": {"time": start.strftime("%Y-%m-%dT%H:%M:%S"), "place": place("公館", 25.01)},
                          "arrival": {"time": end.strftime("%Y-%m-%dT%H:%M:%S"), "place": place("臺大醫院", 25.04)},
                          "transport": {"mode": "Bus", "name": line, "number": line, "type": "Bus", "fare": 15}}]}


def _fake_maas(cap: int, seen: list):
    """假的 TDX：每次最多給 cap 個方案，從查詢時間開始每 4 分鐘一班 208，最後兩班重複上一頁的（測合併）。"""
    from datetime import timedelta

    async def fake_request(url, params, **kw):
        seen.append(dict(params))
        key = "arrival" if "arrival" in params else "depart"
        moment = datetime.strptime(params[key], "%Y-%m-%dT%H:%M:%S").replace(tzinfo=TAIPEI)
        n = min(int(params["top"]), cap)
        if key == "depart":
            starts = [moment + timedelta(minutes=4 * i) for i in range(n)]
        else:
            starts = [moment - timedelta(minutes=20 + 4 * i) for i in range(n)]
        return {"result": "success", "data": {"routes": [_bus_route(s, "208") for s in starts]}}
    return fake_request


def test_plan_asks_again_for_later_trips_when_tdx_gives_too_few():
    """TDX 一次只給 5 個，要 10 個：接著問最晚那班出發後 1 分鐘，合併成 10 個，依時間排好、沒有重複。"""
    from datetime import timedelta
    seen = []
    old, old_cap, old_q = maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES
    maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = _fake_maas(5, seen), 10, 2
    try:
        when = datetime.now(TAIPEI).replace(second=0, microsecond=0) + timedelta(hours=1)
        result = asyncio.run(maas.plan((25.0, 121.5), (25.1, 121.6), when, False, 10))
        departs = [j["depart"] for j in result["journeys"]]
        assert len(seen) == 2 and len(departs) == 10 and departs == sorted(departs)
        assert len({j["id"] for j in result["journeys"]}) == 10
        first_last = datetime.strptime(seen[0]["depart"], "%Y-%m-%dT%H:%M:%S") + timedelta(minutes=16)
        assert seen[1]["depart"] == (first_last + timedelta(minutes=1)).strftime("%Y-%m-%dT%H:%M:%S")

        seen.clear()  # 一次就給夠：只問一次
        maas.tdx.request = _fake_maas(10, seen)
        result = asyncio.run(maas.plan((25.0, 121.5), (25.1, 121.6), when, False, 10))
        assert len(seen) == 1 and len(result["journeys"]) == 10

        seen.clear()  # MAAS_QUERIES=1：不加查
        maas.tdx.request, maas.config.MAAS_QUERIES = _fake_maas(5, seen), 1
        result = asyncio.run(maas.plan((25.0, 121.5), (25.1, 121.6), when, False, 10))
        assert len(seen) == 1 and len(result["journeys"]) == 5
    finally:
        maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = old, old_cap, old_q


def test_plan_arrive_by_asks_for_earlier_trips_and_keeps_latest():
    from datetime import timedelta
    seen = []
    old, old_cap, old_q = maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES
    maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = _fake_maas(3, seen), 10, 3
    try:
        when = datetime.now(TAIPEI).replace(second=0, microsecond=0) + timedelta(hours=3)
        result = asyncio.run(maas.plan((25.0, 121.5), (25.1, 121.6), when, True, 5))
        arrives = [j["arrive"] for j in result["journeys"]]
        assert len(seen) == 2 and "arrival" in seen[1] and seen[1]["arrival"] < seen[0]["arrival"]
        assert len(arrives) == 5 and arrives == sorted(arrives)
        assert arrives[-1] == when.isoformat()  # 最接近指定抵達時間的那班有留下來
    finally:
        maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = old, old_cap, old_q


def test_plan_keeps_first_page_when_extra_query_fails():
    from datetime import timedelta
    from app.errors import SourceError
    calls = []
    good = _fake_maas(5, calls)

    async def flaky(url, params, **kw):
        if calls:
            raise SourceError("TDX 回應錯誤 HTTP 500：旅運規劃")
        return await good(url, params)

    old, old_cap, old_q = maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES
    maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = flaky, 10, 3
    try:
        when = datetime.now(TAIPEI).replace(second=0, microsecond=0) + timedelta(hours=1)
        result = asyncio.run(maas.plan((25.0, 121.5), (25.1, 121.6), when, False, 10))
        assert len(result["journeys"]) == 5
    finally:
        maas.tdx.request, maas._top_cap, maas.config.MAAS_QUERIES = old, old_cap, old_q


def test_search_options():
    """運具篩選、YouBike 頭尾段送給 TDX；轉乘太趕的方案由我們自己濾掉。"""
    from datetime import timedelta
    p = maas.request_params((25.0, 121.5), (25.1, 121.6), None, False, 5, opts={"transit": "4,6", "bike": True})
    assert p["transit"] == "4,6" and p["first_mile_mode"] == "3" and p["last_mile_mode"] == "3"
    p = maas.request_params((25.0, 121.5), (25.1, 121.6), None, False, 5)
    assert p["first_mile_mode"] == "0" and p["transit"] == maas.config.MAAS_TRANSIT
    t = datetime(2026, 12, 10, 10, 0, tzinfo=TAIPEI)
    iso = lambda m: (t + timedelta(minutes=m)).isoformat()
    leg = lambda mode, a, b: {"mode": mode, "duration": (b - a) * 60, "from": {"time": iso(a)}, "to": {"time": iso(b)}}
    j = {"legs": [leg("tra", 0, 30), leg("walk", 30, 34), leg("metro", 36, 50)]}
    assert maas.transfer_slack(j) == 2  # 30 → 36 有 6 分鐘，走路 4 分，只剩 2 分
    assert maas.transfer_slack({"legs": [leg("bus", 0, 10)]}) is None


def test_multimodal_compose_bike_to_metro():
    """走 2 公里才能搭公車的地方：騎 YouBike 到捷運站，再接 TDX 的「捷運站 → 目的地」。"""
    from datetime import timedelta
    from app import multimodal
    origin = {"id": "origin", "name": "出發地", "lat": 25.0000, "lon": 121.5000}
    station = {"id": "metro:TRTC:G07", "name": "公館", "lat": 25.0147, "lon": 121.5343}
    bike_o = {"id": "bike:A", "name": "出發地旁 YouBike", "lat": 25.0005, "lon": 121.5003}
    bike_s = {"id": "bike:B", "name": "捷運公館站", "lat": 25.0145, "lon": 121.5338}
    steps = multimodal.access_steps(origin, station, bike_o, bike_s)
    assert [s[0] for s in steps] == ["walk", "bike", "walk"]
    assert multimodal.access_steps(origin, station, None, None) is None  # 太遠又沒車：不組
    near = {**station, "lat": 25.0030, "lon": 121.5020}
    assert [s[0] for s in multimodal.access_steps(origin, near, None, None)] == ["walk"]

    t = datetime(2026, 12, 10, 14, 30, tzinfo=TAIPEI)
    iso = lambda m: (t + timedelta(minutes=m)).isoformat()
    rest = {"id": "x", "rank": 0, "depart": iso(0), "arrive": iso(40), "duration": 2400, "transfers": 1, "walk_m": 100,
            "fare": 40, "fare_partial": False, "modes": ["metro", "bus"],
            "legs": [{"mode": "metro", "line": "松山新店線", "from": {"name": "公館", "lat": 25.0147, "lon": 121.5343, "time": iso(0)},
                      "to": {"name": "大坪林", "time": iso(15)}, "distance": None, "duration": 900},
                     {"mode": "bus", "line": "綠1", "from": {"name": "大坪林", "time": iso(20)},
                      "to": {"name": "世電社區", "time": iso(40)}, "distance": None, "duration": 1200}]}
    assert multimodal.has_rail(rest)
    j = multimodal.compose(steps, rest, "騎 YouBike到公館")
    assert [l["mode"] for l in j["legs"]] == ["walk", "bike", "walk", "metro", "bus"]
    assert j["legs"][2]["to"]["time"] == iso(0)  # 剛好接上捷運
    assert maas.parse_time(j["depart"]) < t and j["transfers"] == 1 and j["fare_partial"]
    assert j["labels"] == ["騎 YouBike到公館"] and j["id"] != "x"


def test_multimodal_add_flow():
    """TDX 只給公車時：找附近捷運站 → 問 TDX 捷運站到目的地 → 組成方案；已經有軌道方案就不做。"""
    from datetime import timedelta
    from app import multimodal

    class FakeDB:
        ready = True

    now = datetime.now(TAIPEI).replace(second=0, microsecond=0) + timedelta(hours=1)
    t = lambda m: (now + timedelta(minutes=m)).strftime("%Y-%m-%dT%H:%M:%S")
    place = lambda n, lat, lon: {"name": n, "type": "station", "location": {"lat": lat, "lng": lon}}
    rail_raw = {"result": "success", "data": {"routes": [{"sections": [
        {"type": "transit", "departure": {"time": t(30), "place": place("公館", 25.0147, 121.5343)},
         "arrival": {"time": t(45), "place": place("大坪林", 24.983, 121.541)},
         "transport": {"mode": "MRT", "name": "松山新店線"}},
        {"type": "transit", "departure": {"time": t(50), "place": place("大坪林", 24.983, 121.541)},
         "arrival": {"time": t(70), "place": place("世電社區", 24.97, 121.55)},
         "transport": {"mode": "Bus", "name": "綠1", "number": "綠1"}}]}]}}
    calls = []

    async def fake_near(lat, lon, radius, kinds, limit):
        if kinds == ["bike"]:
            return [{"id": "bike:A", "name": "YouBike A", "lat": 25.0005, "lon": 121.5003}] if lat < 25.01 else \
                   [{"id": "bike:B", "name": "捷運公館站", "lat": 25.0145, "lon": 121.5338}]
        return [{"id": "metro:TRTC:G07", "name": "公館", "kind": "metro", "lat": 25.0147, "lon": 121.5343, "distance": 3600.0 / 1.4}]

    async def fake_fetch(o, d, when, arrive_by, count, opts):
        calls.append((o, when))
        return {}, rail_raw

    old = multimodal.db, multimodal._near, maas.fetch_raw
    multimodal.db, multimodal._near, maas.fetch_raw = FakeDB(), fake_near, fake_fetch
    try:
        bus_only = [{"legs": [{"mode": "bus"}]}]
        out = asyncio.run(multimodal.add((25.0, 121.5), (24.97, 121.55), now, {}, bus_only, now))
        assert len(out) == 1 and calls[0][0] == (25.0147, 121.5343)
        j = out[0]
        assert [l["mode"] for l in j["legs"]][:3] == ["walk", "bike", "walk"] and "metro" in j["modes"]
        assert j["labels"] == ["騎 YouBike到公館"]
        calls.clear()
        assert asyncio.run(multimodal.add((25.0, 121.5), (24.97, 121.55), now, {}, out, now)) == [] and not calls
    finally:
        multimodal.db, multimodal._near, maas.fetch_raw = old


def test_station_entry_leg_is_not_a_ride():
    """TDX 的「出口 → 月台」那一段（沒有路線名稱）改成「進站」，不算搭車、不算轉乘。"""
    legs = [{"mode": "walk", "line": ""}, {"mode": "transit", "line": "", "fare": None},
            {"mode": "metro", "line": "松山新店線"}, {"mode": "transit", "line": ""}, {"mode": "bus", "line": "1062"}]
    maas.mark_station_legs(legs)
    assert [l["mode"] for l in legs] == ["walk", "station", "metro", "station", "bus"]
    assert legs[1]["name"] == "進站" and legs[3]["name"] == "出站"


def test_bus_shape_slice_and_rail_chain():
    from app import shapes
    from app.geo import TrackSnapper
    # 去程、回程兩條線：只有方向是 a → b 的那條會被選到
    shape = [{"Geometry": "LINESTRING(121.50 25.00, 121.60 25.00, 121.60 25.10)"},
             {"Geometry": "LINESTRING(121.60 25.10, 121.60 25.00, 121.50 25.00)"}]
    line = shapes.pick_bus_slice(shape, (121.52, 25.0), (121.60, 25.05), 0)
    assert line[0] == (121.52, 25.0) and (121.6, 25.0) in line and abs(line[-1][1] - 25.05) < 1e-9
    assert shapes.pick_bus_slice(shape, (121.52, 25.0), (121.9, 25.9), 0) is None  # 下車站不在線上
    snap = TrackSnapper([[(121.0, 25.0), (121.0, 25.1), (121.1, 25.1)]])
    path = shapes.chain(snap, [[121.0, 25.0], [121.0, 25.05], [121.1, 25.1]])
    assert (121.0, 25.1) in path and len(path) >= 4  # 第二段經過轉角


GOOGLE_SAMPLE = {"routes": [{
    "duration": "2400s", "travelAdvisory": {"transitFare": {"currencyCode": "TWD", "units": "40"}},
    "legs": [{"steps": [
        {"travelMode": "WALK", "staticDuration": "120s", "distanceMeters": 150,
         "startLocation": {"latLng": {"latitude": 25.0, "longitude": 121.5}}, "endLocation": {"latLng": {"latitude": 25.001, "longitude": 121.501}}},
        {"travelMode": "WALK", "staticDuration": "60s", "distanceMeters": 70,
         "startLocation": {"latLng": {"latitude": 25.001, "longitude": 121.501}}, "endLocation": {"latLng": {"latitude": 25.0147, "longitude": 121.5343}}},
        {"travelMode": "TRANSIT", "distanceMeters": 5000, "staticDuration": "900s", "transitDetails": {
            "stopDetails": {"departureStop": {"name": "公館", "location": {"latLng": {"latitude": 25.0147, "longitude": 121.5343}}},
                            "departureTime": "2026-12-10T07:00:00Z",
                            "arrivalStop": {"name": "台北車站", "location": {"latLng": {"latitude": 25.0461, "longitude": 121.5172}}},
                            "arrivalTime": "2026-12-10T07:12:00Z"},
            "headsign": "松山", "stopCount": 5,
            "transitLine": {"name": "松山新店線", "nameShort": "G", "color": "#008659", "vehicle": {"type": "SUBWAY"},
                            "agencies": [{"name": "臺北捷運"}]}}},
        {"travelMode": "TRANSIT", "transitDetails": {
            "stopDetails": {"departureStop": {"name": "臺北", "location": {"latLng": {"latitude": 25.0478, "longitude": 121.517}}},
                            "departureTime": "2026-12-10T07:20:00Z",
                            "arrivalStop": {"name": "瑞芳", "location": {"latLng": {"latitude": 25.108, "longitude": 121.806}}},
                            "arrivalTime": "2026-12-10T08:05:00Z"},
            "headsign": "蘇澳新", "stopCount": 8, "tripShortText": "4012",
            "transitLine": {"name": "區間快", "vehicle": {"type": "HEAVY_RAIL"}, "agencies": [{"name": "臺鐵"}]}}},
    ]}]}]}


def test_google_routes_parse():
    from app import google_routes
    j = google_routes.parse_route(GOOGLE_SAMPLE["routes"][0])
    assert [l["mode"] for l in j["legs"]] == ["walk", "metro", "tra"]  # 兩小段走路合成一段
    walk, metro, tra = j["legs"]
    assert walk["duration"] == 180 and walk["distance"] == 220 and walk["to"]["time"] == "2026-12-10T15:00:00+08:00"
    assert metro["line"] == "松山新店線" and metro["color"] == "#008659" and metro["stops"] == 5
    assert tra["line"] == "區間快 4012" and tra["train_no"] == "4012" and tra["from"]["time"] == "2026-12-10T15:20:00+08:00"
    assert j["depart"] == "2026-12-10T14:57:00+08:00" and j["arrive"] == "2026-12-10T16:05:00+08:00"
    assert j["fare"] == 40 and j["transfers"] == 1 and j["source"] == "google" and j["labels"] == ["Google"]
    body = google_routes.request_body((25.0, 121.5), (25.1, 121.8), datetime(2026, 12, 10, 15, 0, tzinfo=TAIPEI), False, "4,6")
    assert body["departureTime"] == "2026-12-10T07:00:00Z" and body["transitPreferences"]["allowedTravelModes"] == ["SUBWAY", "TRAIN"]


def test_bus_timetable_build():
    from app import transit
    row = lambda sid, name, d, seq, sec, plate=None, status=0: {"route_id": "R", "stop_id": sid, "stop": name, "direction": d,
                                                              "sequence": seq, "seconds": sec, "status": status, "plate": plate,
                                                              "next_time": None}
    rows = [row("S1", "公館", 0, 1, None, status=1), row("S2", "台電大樓", 0, 2, 50, "KKA-1"), row("S3", "師大", 0, 3, 300, "KKA-1"),
            row("S4", "臺大醫院", 0, 4, 90, "KKA-2"), row("T1", "臺大醫院", 1, 1, 600)]
    dirs = transit.build_timetable(rows, "R")
    assert [d["direction"] for d in dirs] == [0, 1] and dirs[0]["headsign"] == "臺大醫院" and dirs[0]["from"] == "公館"
    stops = dirs[0]["stops"]
    assert [s["buses"] for s in stops] == [[], ["KKA-1"], [], ["KKA-2"]] and dirs[0]["bus_count"] == 2
    assert stops[1]["text"] == "進站中" and stops[2]["minutes"] == 5
    assert transit.pick_route_id(rows + [{"route_id": "X", "stop_id": "Z"}], None, {}) == "R"
