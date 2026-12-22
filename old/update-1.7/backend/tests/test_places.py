"""地點搜尋、附近站點、地理編碼、長期快取。沒有資料庫和 Redis 也能測（用備案）。"""
import asyncio
import tempfile
from pathlib import Path

from _support import fake_tdx
from app import geocode, places
from app.store import DiskCache, Store


def station(sid, name, lon, lat):
    return {"StationID": sid, "StationName": {"Zh_tw": name},
            "StationPosition": {"PositionLon": lon, "PositionLat": lat}}


TDX = {
    "v3/Rail/TRA/Station": {"Stations": [station("1000", "臺北", 121.5170, 25.0478), station("3300", "臺中", 120.6858, 24.1372)]},
    "v2/Rail/THSR/Station": [station("1000", "台北", 121.5168, 25.0465), station("1040", "台中", 120.6163, 24.1121)],
    "v2/Rail/Metro/Station/TRTC": [station("BL12", "台北車站", 121.5172, 25.0461), station("R10", "台北車站", 121.5170, 25.0463),
                                   station("G07", "公館", 121.5343, 25.0147)],
    "v2/Rail/Metro/Station/NTDLRT": [station("V01", "紅樹林", 121.4590, 25.1540)],
    "v2/Bike/Station/City/Taipei": [{"StationUID": "TPE1", "StationName": {"Zh_tw": "YouBike2.0_捷運公館站(2號出口)"},
                                     "StationPosition": {"PositionLon": 121.5345, "PositionLat": 25.0150}}],
}


def test_normalize():
    assert places.normalize("臺北車站") == "台北"
    assert places.normalize(" 公館站 ") == "公館"
    assert places.normalize("Ｔａｉｐｅｉ 101") == "taipei101"
    assert places.normalize("站") == "站"  # 太短就不去掉


def test_memory_search_and_nearby():
    async def run():
        fake_tdx(TDX)
        records, warnings = await places.load_records(bike_cities=["Taipei"])
        assert any("臺中捷運" in w for w in warnings)  # 沒有資料的系統只是警告
        kinds = {r["kind"] for r in records}
        assert kinds == {"tra", "thsr", "metro", "lightrail", "bike"}, kinds

        hits = places.search_memory(records, places.normalize("台北車站"), 10)
        names = [(h["kind"], h["name"]) for h in hits]
        assert names[:3] == [("thsr", "台北"), ("tra", "臺北"), ("metro", "台北車站")], names
        metro = hits[2]
        assert metro["lines"] == ["板南線", "淡水信義線"]  # 兩個代碼合併成一站

        near = places.nearby_memory(records, 25.0149, 121.5344, 300, set(), 10)
        assert [n["kind"] for n in near] == ["metro", "bike"] or [n["kind"] for n in near] == ["bike", "metro"]
        assert all(n["distance"] <= 300 for n in near)
        only_bike = places.nearby_memory(records, 25.0149, 121.5344, 300, {"bike"}, 10)
        assert [n["name"] for n in only_bike] == ["捷運公館站(2號出口)"]

        result = await places.search("公館")  # 沒有資料庫：自動改用記憶體
        assert result["source"] == "memory" and result["places"][0]["name"] == "公館"

    asyncio.run(run())


def test_geocode_parsers():
    tdx_raw = [{"AddressOriginal": "臺北市大安區羅斯福路四段1號", "AddressNew": "臺北市大安區羅斯福路4段1號",
                "Geometry": "POINT (121.5397 25.0174)"}]
    hits = geocode.parse_tdx(tdx_raw, "羅斯福路四段1號")
    assert hits[0]["name"].startswith("臺北市") and hits[0]["lat"] == 25.0174
    osm_raw = [{"osm_type": "way", "osm_id": 1, "lat": "25.0173", "lon": "121.5397", "name": "國立臺灣大學",
                "display_name": "國立臺灣大學, 羅斯福路四段, 大安區, 臺北市, 106, 臺灣"}]
    hits = geocode.parse_nominatim(osm_raw)
    assert hits[0]["name"] == "國立臺灣大學" and "大安區" in hits[0]["operator"]
    assert geocode.parse_tdx([{"Geometry": "POINT (0 0)"}], "x") == []  # 不在台灣就丟掉


def test_store_falls_back_to_files():
    async def run():
        folder = Path(tempfile.mkdtemp())
        store = Store(DiskCache(folder), "redis://127.0.0.1:1/0")  # 連不上的 Redis
        await store.save("k", {"a": 1}, 60)
        assert await store.load("k", 60) == {"a": 1}
        assert "連不上" in store.state or "改用檔案" in store.state or store.state == "尚未連線"
        empty = Store(DiskCache(folder), None)
        assert await empty.load("k", 60) == {"a": 1} and empty.state == "未設定"

    asyncio.run(run())


def test_bus_stops_with_same_name_become_one_stop():
    """世電社區：每條路線、每個方向各一個站牌代碼 → 合成一個站，路線全部列出來；遠處同名的站牌不合併。"""
    bus = lambda uid, lines, lat, lon, **kw: {"id": f"bus:{uid}", "name": "世電社區", "kind": "bus", "operator": "公車",
                                              "lines": lines, "lat": lat, "lon": lon, **kw}
    records = [
        bus("NWT1", "藍36", 25.00010, 121.50000, distance=40.0),
        bus("NWT2", "藍36", 25.00030, 121.50020, distance=60.0),  # 對面（返程）
        bus("NWT3", "紅2", 25.00012, 121.50005),
        bus("NWT4", "203、284", 25.00028, 121.50018, hub_id="hub-x"),
        bus("NWT9", "99", 25.05000, 121.55000),  # 幾公里外同名的站牌
        {"id": "metro:TRTC:BL12", "name": "台北車站", "kind": "metro", "operator": "臺北捷運", "lines": "板南線", "lat": 25.04, "lon": 121.51},
        {"id": "metro:TRTC:R10", "name": "台北車站", "kind": "metro", "operator": "臺北捷運", "lines": "淡水信義線", "lat": 25.04, "lon": 121.51},
    ]
    groups = places.group_records(records)
    assert len(groups) == 3
    stop, ids = groups[0]
    assert stop["name"] == "世電社區" and stop["lines"] == ["203", "284", "紅2", "藍36"]
    assert ids == ["bus:NWT1", "bus:NWT2", "bus:NWT3", "bus:NWT4"] and stop["distance"] == 40 and stop["hub_id"] == "hub-x"
    assert stop["id"].startswith("busgroup:世電社區@") and abs(stop["lat"] - 25.0002) < 1e-4  # 位置在所有站牌中間
    assert places.parse_bus_group(stop["id"]) == ("世電社區", round(stop["lat"], 5), round(stop["lon"], 5))
    far, far_ids = groups[1]
    assert far["id"] == "bus:NWT9" and far_ids == ["bus:NWT9"]  # 只有一個站牌：保留原本的代碼
    assert groups[2][0]["lines"] == ["板南線", "淡水信義線"]
    assert places.parse_bus_group("bus:NWT1") is None


def test_bus_group_board_keeps_soonest_per_route():
    from app import boards
    rows = [
        {"route_id": "R1", "route": "藍36", "direction": 0, "seconds": 600, "status": 0},
        {"route_id": "R1", "route": "藍36", "direction": 0, "seconds": 120, "status": 0},
        {"route_id": "R1", "route": "藍36", "direction": 1, "seconds": None, "status": 1},
        {"route_id": "R2", "route": "紅2", "direction": 0, "seconds": None, "status": 3},
        {"route_id": "R2", "route": "紅2", "direction": 0, "seconds": 300, "status": 0},
    ]
    best = {(r["route_id"], r["direction"]): r["seconds"] for r in boards.best_per_route(rows)}
    assert best == {("R1", 0): 120, ("R1", 1): None, ("R2", 0): 300}
