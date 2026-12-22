"""車站資料庫：TDX 原始資料 → ER 圖資料表的整理，以及轉乘站區分群。"""
from datetime import date, time

from _support import reset_cache  # noqa: F401 — 載入測試環境
from app import catalog


def pos(lon, lat):
    return {"PositionLon": lon, "PositionLat": lat}


def test_tra_stations():
    raw = {"Stations": [
        {"StationID": "1000", "StationName": {"Zh_tw": "臺北", "En": "Taipei"}, "StationClass": "0",
         "StationPosition": pos(121.5170, 25.0478), "LocationCity": "臺北市"},
        {"StationID": "9999", "StationName": {"Zh_tw": "壞資料"}, "StationPosition": pos(0, 0)},  # 座標不在台灣
    ]}
    rows = catalog.parse_tra_stations(raw)
    assert len(rows) == 1
    r = rows[0]
    assert (r["station_id"], r["name_zh"], r["name_en"], r["search"], r["station_class"], r["city"]) == \
        ("1000", "臺北", "Taipei", "台北", "特等站", "臺北市")


def test_metro_lines_and_stops():
    stations = catalog.parse_metro_stations("TRTC", [
        {"StationID": "BL11", "StationName": {"Zh_tw": "西門"}, "StationPosition": pos(121.5081, 25.0421)},
        {"StationID": "BL12", "StationName": {"Zh_tw": "台北車站"}, "StationPosition": pos(121.5172, 25.0461)},
        {"StationID": "BL13", "StationName": {"Zh_tw": "善導寺"}, "StationPosition": pos(121.5232, 25.0448)},
    ])
    assert stations[1]["station_id"] == "TRTC-BL12" and stations[1]["code"] == "BL12" and not stations[1]["light_rail"]
    sol = [{"LineID": "BL", "Stations": [{"Sequence": 1, "StationID": "BL11"}, {"Sequence": 2, "StationID": "BL12"},
                                         {"Sequence": 3, "StationID": "BL13"}]}]
    s2s = [{"LineID": "BL", "TravelTimes": [{"Sequence": 1, "FromStationID": "BL11", "ToStationID": "BL12", "RunTime": 95},
                                            {"Sequence": 2, "FromStationID": "BL12", "ToStationID": "BL13", "RunTime": 80}]}]
    lines = catalog.parse_metro_lines("TRTC", [{"LineID": "BL", "LineName": {"Zh_tw": "板南線", "En": "Bannan Line"}}], sol)
    assert lines == [{"line_id": "TRTC-BL", "operator_id": "TRTC", "code": "BL", "name_zh": "板南線",
                      "name_en": "Bannan Line", "color": "#0070BD"}]
    stops = catalog.parse_line_stations("TRTC", sol, s2s, {s["station_id"] for s in stations})
    assert [(s["sequence"], s["station_id"], s["run_time"]) for s in stops] == \
        [(1, "TRTC-BL11", 95), (2, "TRTC-BL12", 80), (3, "TRTC-BL13", None)]
    # 沒有 Line 資料時，用 StationOfLine 的代碼當名稱
    assert catalog.parse_metro_lines("TRTC", [], sol)[0]["name_zh"] == "BL"


def test_headways_by_direction():
    freq = [
        {"LineID": "BL", "RouteID": "BL-1", "ServiceDay": {"Monday": 1, "Tuesday": 1, "Wednesday": 1, "Thursday": 1, "Friday": 1},
         "Headways": [{"StartTime": "07:00", "EndTime": "09:00", "MinHeadwayMins": 2, "MaxHeadwayMins": 4},
                      {"StartTime": "23:00", "EndTime": "24:00", "MinHeadwayMins": 10, "MaxHeadwayMins": 12}]},
        {"LineID": "BL", "RouteID": "BL-2", "ServiceDay": {"ServiceTag": "平日"},
         "Headways": [{"StartTime": "07:00", "EndTime": "09:00", "MinHeadwayMins": 3, "MaxHeadwayMins": 5}]},
        {"LineID": "XX", "Headways": [{"StartTime": "07:00", "EndTime": "09:00", "MinHeadwayMins": 5}]},  # 不認得的線
    ]
    s2s = [{"RouteID": "BL-1", "TravelTimes": [{"Sequence": 1, "FromStationID": "BL11", "ToStationID": "BL23"}]},
           {"RouteID": "BL-2", "TravelTimes": [{"Sequence": 1, "FromStationID": "BL12", "ToStationID": "BL01"}]}]
    dirs = catalog.route_destinations("TRTC", s2s, {"TRTC-BL23": "南港展覽館", "TRTC-BL01": "頂埔"})
    assert dirs == {"BL-1": "往南港展覽館", "BL-2": "往頂埔"}
    rows = catalog.parse_headways("TRTC", freq, {"TRTC-BL"}, dirs)
    assert [(r["direction"], r["service_day"], r["start_time"], r["end_time"], r["minutes"]) for r in rows] == [
        ("往南港展覽館", "平日", time(7, 0), time(9, 0), 3.0), ("往南港展覽館", "平日", time(23, 0), time(23, 59, 59), 11.0),
        ("往頂埔", "平日", time(7, 0), time(9, 0), 4.0)]


def test_od_fares_all_ticket_types():
    raw = [{"OriginStationID": "BL11", "DestinationStationID": "BL13",
            "Fares": [{"TicketType": 3, "FareClass": 1, "Price": 20}, {"TicketType": 1, "FareClass": 1, "Price": 20},
                      {"TicketType": 1, "FareClass": 4, "Price": 8}]},
           {"OriginStationID": "BL11", "DestinationStationID": "BL11", "Fares": [{"Price": 0}]},  # 同一站
           {"OriginStationID": "BL11", "DestinationStationID": "Z99", "Fares": [{"Price": 30}]}]  # 不認得的站
    known = {"TRTC-BL11", "TRTC-BL13"}
    rows = catalog.parse_od_fares(raw, lambda sid: f"TRTC-{sid}", known)
    assert [(r["ticket_type"], r["fare_class"], r["cabin_class"], r["price"]) for r in rows] == [(3, 1, 0, 20), (1, 1, 0, 20), (1, 4, 0, 8)]
    assert catalog.fare_label(rows[0]) == "電子票證 全票" and catalog.fare_label(rows[2]) == "敬老"
    thsr = {"ODFares": [{"OriginStationID": "1000", "DestinationStationID": "1040",
                         "Fares": [{"TicketType": 1, "FareClass": 1, "CabinClass": 2, "Price": 1060},
                                   {"TicketType": 1, "FareClass": 1, "CabinClass": 1, "Price": 700}]}]}
    rows = catalog.parse_od_fares(thsr, str, {"1000", "1040"})
    assert [catalog.fare_label(r) for r in rows] == ["商務車廂 全票", "標準車廂 全票"]


def test_tra_fares_by_train_type():
    raw = {"ODFares": [{"TrainType": 3, "Fares": [{"TicketType": 1, "FareClass": 1, "Price": 177}, {"TicketType": 1, "FareClass": 4, "Price": 89}]},
                       {"TrainType": 6, "Fares": [{"TicketType": 1, "FareClass": 1, "Price": 114}]}]}
    rows = catalog.parse_tra_fares("1000", "1210", raw)
    assert [(r["train_type"], r["fare_class"], r["price"]) for r in rows] == [("自強", 1, 177), ("自強", 4, 89), ("區間", 1, 114)]
    assert catalog.fare_label(rows[0]) == "自強 全票"


def test_exits_transfers_first_last():
    known = {"TRTC-BL12", "TRTC-R10"}
    exits = catalog.parse_exits("TRTC", [
        {"StationID": "BL12", "ExitID": "M3", "ExitName": {"Zh_tw": "M3出口"}, "ExitPosition": {"PositionLon": 121.517, "PositionLat": 25.046},
         "Elevator": True, "Escalator": 2, "Stair": 1, "LocationDescription": "市民大道  "},
        {"StationID": "BL12", "ExitID": "M4", "Elevator": False, "Escalator": 0},
        {"StationID": "Z9", "ExitID": "1"}], known)
    assert [(e["exit_id"], e["elevator"], e["escalator"], e["stair"], e["description"]) for e in exits] == [
        ("M3", True, True, True, "市民大道"), ("M4", False, False, False, None)]
    transfers = catalog.parse_line_transfers("TRTC", [
        {"FromStationID": "BL12", "ToStationID": "R10", "TransferTime": 4},
        {"FromStationID": "BL12", "ToStationID": "X1", "TransferTime": 3}], known)
    assert transfers == {("TRTC-BL12", "TRTC-R10"): 240}
    fl = catalog.parse_first_last("TRTC", [
        {"LineID": "BL", "StationID": "BL12", "DestinationStaionID": "BL23", "DestinationStationName": {"Zh_tw": "南港展覽館"},
         "FirstTrainTime": "06:02", "LastTrainTime": "00:20", "ServiceDay": {"ServiceTag": "平日"}}], known)
    assert fl == [{"station_id": "TRTC-BL12", "line_id": "TRTC-BL", "destination": "南港展覽館", "service_day": "平日",
                   "first_time": time(6, 2), "last_time": time(0, 20)}]


def test_bus_hours():
    raw = [{"RouteUID": "TPE1", "Direction": 0,
            "Frequencys": [{"StartTime": "05:30", "EndTime": "09:00", "MinHeadwayMins": 8, "MaxHeadwayMins": 12,
                            "ServiceDay": {"Monday": 1, "Tuesday": 1, "Wednesday": 1, "Thursday": 1, "Friday": 1}},
                           {"StartTime": "09:00", "EndTime": "23:30", "MinHeadwayMins": 15, "MaxHeadwayMins": 15,
                            "ServiceDay": {"Monday": 1, "Tuesday": 1, "Wednesday": 1, "Thursday": 1, "Friday": 1}}]},
           {"RouteUID": "TPE2", "Direction": 1, "Timetables": [
               {"ServiceDay": {"Saturday": 1, "Sunday": 1}, "StopTimes": [{"StopSequence": 1, "DepartureTime": "06:10"}]},
               {"ServiceDay": {"Saturday": 1, "Sunday": 1}, "StopTimes": [{"StopSequence": 1, "DepartureTime": "00:15"}]},
               {"ServiceDay": {"Saturday": 1, "Sunday": 1}, "StopTimes": [{"StopSequence": 1, "DepartureTime": "22:40"}]}]},
           {"RouteUID": "OTHER", "Direction": 0, "Frequencys": [{"StartTime": "05:00", "EndTime": "06:00"}]}]
    rows = {(r["route_id"], r["service_day"]): r for r in catalog.parse_bus_hours(raw, {"TPE1", "TPE2"})}
    assert set(rows) == {("TPE1", "平日"), ("TPE2", "假日")}
    assert (rows[("TPE1", "平日")]["first_time"], rows[("TPE1", "平日")]["last_time"], rows[("TPE1", "平日")]["headway"]) == \
        (time(5, 30), time(23, 30), 12.5)
    assert (rows[("TPE2", "假日")]["first_time"], rows[("TPE2", "假日")]["last_time"]) == (time(6, 10), time(0, 15))  # 凌晨算末班


def test_transfer_paths():
    hubs = [{"hub_id": "hub-tra-1000", "members": [("tra_station", "1000", 100), ("metro_station", "TRTC-BL12", 90),
                                                   ("metro_station", "TRTC-R10", 80)]}]
    stations = {("tra_station", "1000"): {"lon": 121.5170, "lat": 25.0478},
                ("metro_station", "TRTC-BL12"): {"lon": 121.5172, "lat": 25.0461},
                ("metro_station", "TRTC-R10"): {"lon": 121.5170, "lat": 25.0463}}
    paths = catalog.transfer_paths(hubs, stations, {("TRTC-BL12", "TRTC-R10"): 240})
    by = {(p["from_id"], p["to_id"]): p for p in paths}
    assert len(paths) == 6
    assert by[("metro:TRTC:BL12", "metro:TRTC:R10")] == {"hub_id": "hub-tra-1000", "from_id": "metro:TRTC:BL12",
                                                         "to_id": "metro:TRTC:R10", "walk_time": 240, "source": "TDX"}
    est = by[("tra:1000", "metro:TRTC:BL12")]
    assert est["source"] == "估算" and 200 < est["walk_time"] < 300  # 約 190 公尺 / 1.2 + 120 秒
    assert catalog.place_id("thsr_station", "1000") == "thsr:1000"


def test_bus_routes_stops_links():
    routes_raw = [{"RouteUID": "TPE10132", "RouteName": {"Zh_tw": "307", "En": "307"},
                   "Operators": [{"OperatorID": "100", "OperatorName": {"Zh_tw": "大都會客運"}}],
                   "TicketPriceDescriptionZh": "一段票", "DepartureStopNameZh": "撫遠街", "DestinationStopNameZh": "板橋前站"}]
    operators, routes = catalog.parse_bus_routes("Taipei", routes_raw)
    assert operators == [{"operator_id": "100", "name_zh": "大都會客運", "name_en": None}]
    assert routes[0]["fare"] == "一段票" and routes[0]["destination"] == "板橋前站" and routes[0]["search"] == "307"

    stops_raw = [{"StopUID": "TPE1", "StopName": {"Zh_tw": "公館"}, "StopPosition": pos(121.534, 25.014), "Bearing": "N",
                  "StationID": "100"}]
    sor = [{"RouteUID": "TPE10132", "Direction": 0, "Stops": [
        {"StopUID": "TPE1", "StopSequence": 1, "StopName": {"Zh_tw": "公館"}, "StopPosition": pos(121.534, 25.014)},
        {"StopUID": "TPE2", "StopSequence": 2, "StopName": {"Zh_tw": "臺大"}, "StopPosition": pos(121.536, 25.017)}]},
        {"RouteUID": "TPE10132", "Direction": 0, "SubRouteUID": "TPE101321", "Stops": [  # 支線，站序重複
            {"StopUID": "TPE9", "StopSequence": 2, "StopName": {"Zh_tw": "支線站"}, "StopPosition": pos(121.5, 25.0)}]},
        {"RouteUID": "OTHER", "Direction": 1, "Stops": [{"StopUID": "TPE1", "StopSequence": 1}]}]
    stops = catalog.parse_bus_stops("Taipei", stops_raw, sor)
    by_id = {s["stop_id"]: s for s in stops}
    assert set(by_id) == {"TPE1", "TPE2", "TPE9"}  # StopOfRoute 裡的站牌也補進來
    assert by_id["TPE1"]["bearing"] == "N" and by_id["TPE1"]["station_id"] == "100"
    assert by_id["TPE2"]["bearing"] is None
    links = catalog.parse_route_stops(sor, {"TPE10132"}, set(by_id))
    assert [(l["sequence"], l["stop_id"]) for l in links] == [(1, "TPE1"), (2, "TPE2")]


def test_rail_timetable():
    raw = {"TrainTimetables": [
        {"TrainInfo": {"TrainNo": "172", "TrainTypeName": {"Zh_tw": "自強"}, "StartingStationName": {"Zh_tw": "臺北"},
                       "EndingStationName": {"Zh_tw": "潮州"}},
         "StopTimes": [{"StopSequence": 1, "StationID": "1000", "DepartureTime": "08:00"},
                       {"StopSequence": 2, "StationID": "1020", "ArrivalTime": "08:10", "DepartureTime": "08:11"},
                       {"StopSequence": 3, "StationID": "9999", "ArrivalTime": "09:00"}]},  # 不認得的站略過
        {"TrainInfo": {"TrainNo": "1"}, "StopTimes": [{"StopSequence": 1, "StationID": "1000", "DepartureTime": "06:00"}]},
    ]}
    trains, stops = catalog.parse_rail_timetable("tra", raw, {"1000", "1020"}, date(2026, 12, 10))
    assert trains == [{"train_no": "172", "origin": "臺北", "destination": "潮州", "service_date": date(2026, 12, 10),
                       "train_type": "自強"}]
    assert [(s["station_id"], s["arr_time"], s["dep_time"]) for s in stops] == [
        ("1000", time(8, 0), time(8, 0)), ("1020", time(8, 10), time(8, 11))]


def test_cluster_hubs():
    def st(kind, sid, name, lon, lat, table=None):
        return {"kind": kind, "table": table or f"{kind}_station", "id": sid, "name": name, "name_en": None, "lon": lon, "lat": lat}

    stations = [
        st("tra", "1000", "臺北", 121.5170, 25.0478),
        st("thsr", "1000", "台北", 121.5168, 25.0465),
        st("metro", "TRTC-BL12", "台北車站", 121.5172, 25.0461, "metro_station"),
        st("metro", "TRTC-R10", "台北車站", 121.5170, 25.0463, "metro_station"),
        st("metro", "TRTC-G07", "公館", 121.5343, 25.0147, "metro_station"),
    ]
    hubs = catalog.cluster_hubs(stations, radius=250)
    assert len(hubs) == 2
    taipei = next(h for h in hubs if len(h["members"]) == 4)
    assert taipei["hub_id"] == "hub-tra-1000" and taipei["name_zh"] == "臺北站區"
    assert {m[1] for m in taipei["members"]} == {"1000", "TRTC-BL12", "TRTC-R10"}  # 臺鐵、高鐵代碼都是 1000
    assert all(60 <= m[2] < 300 for m in taipei["members"])  # 步行秒數 = 距離 / 1.2 + 60
    gongguan = next(h for h in hubs if len(h["members"]) == 1)
    assert gongguan["name_zh"] == "公館站區" and gongguan["hub_id"] == "hub-metro-TRTC-G07"


def test_chain_clustering():
    """A 靠近 B、B 靠近 C：A 和 C 雖然超過距離，還是同一區。"""
    stations = [{"kind": "metro", "table": "metro_station", "id": f"M{i}", "name": f"站{i}", "name_en": None,
                 "lon": 121.5 + i * 0.002, "lat": 25.0} for i in range(3)]  # 每站相距約 200 公尺
    assert len(catalog.cluster_hubs(stations, radius=250)) == 1
    assert len(catalog.cluster_hubs(stations, radius=150)) == 3


def test_upsert_sql():
    sql = catalog.upsert_sql("tra_station", ["station_id", "name_zh"], ["station_id"], geom=True)
    assert sql == ("INSERT INTO tra_station (station_id, name_zh, geom) VALUES ($1, $2, "
                   "ST_SetSRID(ST_MakePoint($3, $4), 4326)::geography) ON CONFLICT (station_id) "
                   "DO UPDATE SET name_zh = EXCLUDED.name_zh, geom = EXCLUDED.geom")
    assert catalog.upsert_sql("bus", ["plate"], ["plate"]).endswith("DO NOTHING")
    rows = catalog.rows_of([{"station_id": "1", "name_zh": "a", "lon": 121.0, "lat": 25.0}], ["station_id", "name_zh"], True)
    assert rows == [("1", "a", 121.0, 25.0)]


def test_tables_match_schema():
    """程式寫入的欄位，都要在 schema.sql 裡有定義。"""
    from app.db import schema_sql
    import re
    sql = schema_sql()
    for table, (cols, keys, geom) in catalog.TABLES.items():
        m = re.search(rf"CREATE TABLE IF NOT EXISTS {table} \((.*?)\n\);", sql, re.S)
        assert m, table
        body = m.group(1)
        for c in cols + (["geom"] if geom else []):
            assert re.search(rf"^\s+{c}\s", body, re.M), f"{table}.{c}"


def test_clock():
    assert catalog.clock("06:15") == time(6, 15)
    assert catalog.clock("24:00") == time(23, 59, 59)
    assert catalog.clock("25:10") == time(1, 10)
    assert catalog.clock("") is None and catalog.clock("abc") is None
