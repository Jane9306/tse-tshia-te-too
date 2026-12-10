"""車站資料庫：把 TDX 的靜態資料整理成 ER 圖的資料表，存進 PostGIS。

範圍（可以在 .env 調整）：
  全台：臺鐵、高鐵車站、今天的時刻表、高鐵票價
  雙北：臺北捷運、新北環狀線、淡海輕軌、安坑輕軌、機場捷運的車站、路線、班距、出口、票價；
        臺北市、新北市的公車路線、站牌、YouBike 站

轉乘站區（TRANSFER_HUB）是自己算出來的：
  1. 臺鐵、高鐵、捷運車站彼此距離在 HUB_RADIUS 公尺內的，連成同一個站區（像台北車站：臺鐵、高鐵、BL12、R10）
  2. 公車站牌、YouBike 站離某個站區中心 HUB_MEMBER_RADIUS 公尺內，就歸到最近的那個站區
  3. Walk_time = 走到站區中心的秒數（每秒 1.2 公尺；軌道車站再加 60 秒進出站）

所有 TDX 資料都有存檔（見 tdx.cached_get），重新啟動不會重抓，所以每次啟動都整理一次也不花額度。
"""
from __future__ import annotations

import asyncio
import math
import os
import time as _time
from datetime import date, datetime, time
from zoneinfo import ZoneInfo

from . import config
from .colors import line_color
from .db import db
from .gtfs_builder import WEEKDAYS
from .tdx import DAY, WEEK, cached_get, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")
MONTH = 30 * DAY


def _list(value: str) -> list[str]:
    return [x.strip() for x in (value or "").split(",") if x.strip()]


DB_CITIES = _list(os.getenv("DB_CITIES", "Taipei,NewTaipei"))
DB_METRO_OPERATORS = [op for op in _list(os.getenv("DB_METRO_OPERATORS", "TRTC,NTMC,NTDLRT,NTALRT,TYMC"))
                      if op in config.METRO_OPERATORS]
HUB_RADIUS = float(os.getenv("HUB_RADIUS", "250"))
HUB_MEMBER_RADIUS = float(os.getenv("HUB_MEMBER_RADIUS", "300"))
WALK_SPEED = 1.2  # 公尺／秒
RAIL_OVERHEAD = 60  # 進出站、上下月台

LIGHT_RAIL = {"NTDLRT", "NTALRT", "KLRT"}
CITY_NAMES = {"Taipei": "臺北市", "NewTaipei": "新北市", "Keelung": "基隆市", "Taoyuan": "桃園市",
              "Taichung": "臺中市", "Tainan": "臺南市", "Kaohsiung": "高雄市"}
CITY_PREFIX = {"Taipei": "TPE", "NewTaipei": "NWT", "Keelung": "KEE", "Taoyuan": "TAO", "Hsinchu": "HSZ",
               "HsinchuCounty": "HSQ", "MiaoliCounty": "MIA", "Taichung": "TXG", "ChanghuaCounty": "CHA",
               "NantouCounty": "NAN", "YunlinCounty": "YUN", "Chiayi": "CYI", "ChiayiCounty": "CYQ", "Tainan": "TNN",
               "Kaohsiung": "KHH", "PingtungCounty": "PIF", "YilanCounty": "ILA", "HualienCounty": "HUA",
               "TaitungCounty": "TTT", "PenghuCounty": "PEN", "KinmenCounty": "KIN", "LienchiangCounty": "LIE"}
TRA_CLASS = {"0": "特等站", "1": "一等站", "2": "二等站", "3": "三等站", "4": "簡易站", "5": "招呼站",
             "6": "號誌站", "A": "貨運站", "B": "基地站", "X": "非營業站"}


# ---------- 小工具 ----------

def normalize(text: str) -> str:
    from .places import normalize as _n  # 搜尋用寫法，和地點搜尋共用
    return _n(text)


def en(name) -> str | None:
    return (name.get("En") or "").strip() or None if isinstance(name, dict) else None


def lonlat(obj: dict, key: str = "StationPosition"):
    pos = obj.get(key) or {}
    try:
        lon, lat = float(pos.get("PositionLon")), float(pos.get("PositionLat"))
    except (TypeError, ValueError):
        return None
    if not (117.5 <= lon <= 123.5 and 20.5 <= lat <= 27.0):
        return None
    return lon, lat


def to_int(value, default=None):
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


def clock(text) -> time | None:
    """'06:15' → time(6, 15)。資料庫的 time 欄位只能到 23:59，24:00 以後換成隔天的時間。"""
    if not text:
        return None
    try:
        parts = [int(x) for x in str(text).strip().split(":")]
    except ValueError:
        return None
    h, m = parts[0], parts[1] if len(parts) > 1 else 0
    if h == 24 and m == 0:
        return time(23, 59, 59)
    return time(h % 24, m % 60)


def _station_row(sid, name, lon_lat, **extra) -> dict | None:
    if not sid or not lon_lat:
        return None
    zh_name = zh(name)
    if not zh_name:
        return None
    return {"station_id": str(sid), "name_zh": zh_name, "name_en": en(name), "search": normalize(zh_name),
            "lon": lon_lat[0], "lat": lon_lat[1], **extra}


# ---------- 解析 TDX 原始資料（純計算，方便測試） ----------

def parse_tra_stations(raw) -> list[dict]:
    out = []
    for s in unwrap(raw, "Stations"):
        city = s.get("LocationCity")
        r = _station_row(s.get("StationID"), s.get("StationName"), lonlat(s),
                         city=zh(city) if isinstance(city, dict) else (city or None),
                         station_class=TRA_CLASS.get(str(s.get("StationClass") or ""), None))
        if r:
            out.append(r)
    return out


def parse_thsr_stations(raw) -> list[dict]:
    return [r for r in (_station_row(s.get("StationID"), s.get("StationName"), lonlat(s)) for s in unwrap(raw)) if r]


def parse_metro_stations(op: str, raw) -> list[dict]:
    out = []
    for s in unwrap(raw):
        code = str(s.get("StationID") or "").strip()
        r = _station_row(f"{op}-{code}" if code else None, s.get("StationName"), lonlat(s),
                         operator_id=op, code=code, light_rail=op in LIGHT_RAIL)
        if r:
            out.append(r)
    return out


def parse_metro_lines(op: str, lines_raw, station_of_line_raw) -> list[dict]:
    """路線：TDX 的 Line（名稱、顏色）沒有的話，用 StationOfLine 的代碼補。"""
    lines = {}
    for l in unwrap(lines_raw):
        code = str(l.get("LineID") or l.get("LineNo") or "").strip()
        if code:
            lines[code] = {"line_id": f"{op}-{code}", "operator_id": op, "code": code,
                           "name_zh": zh(l.get("LineName")) or code, "name_en": en(l.get("LineName")),
                           "color": f"#{line_color(op, code, l)}"}
    for item in unwrap(station_of_line_raw):
        code = str(item.get("LineID") or item.get("LineNo") or "").strip()
        if code and code not in lines:
            lines[code] = {"line_id": f"{op}-{code}", "operator_id": op, "code": code, "name_zh": code,
                           "name_en": None, "color": f"#{line_color(op, code)}"}
    return list(lines.values())


def parse_line_stations(op: str, station_of_line_raw, s2s_raw, known: set[str]) -> list[dict]:
    """METRO_STOPS：每條路線的站序，加上開到下一站的秒數（Run_time）。"""
    run = {}
    for rec in unwrap(s2s_raw):
        for hop in rec.get("TravelTimes") or []:
            key = (str(hop.get("FromStationID")), str(hop.get("ToStationID")))
            seconds = to_int(hop.get("RunTime"))
            if seconds and key not in run:
                run[key] = seconds
    out = []
    for item in unwrap(station_of_line_raw):
        code = str(item.get("LineID") or item.get("LineNo") or "").strip()
        stops = sorted(item.get("Stations") or [], key=lambda s: to_int(s.get("Sequence"), 0))
        for i, s in enumerate(stops):
            sid = str(s.get("StationID") or "")
            if f"{op}-{sid}" not in known:
                continue
            nxt = str(stops[i + 1].get("StationID")) if i + 1 < len(stops) else None
            out.append({"line_id": f"{op}-{code}", "sequence": to_int(s.get("Sequence"), i + 1),
                        "station_id": f"{op}-{sid}", "run_time": run.get((sid, nxt)) if nxt else None})
    return out


def _service_day(service: dict) -> str:
    tag = (service.get("ServiceTag") or "").strip()
    if tag:
        return tag
    days = [i for i, name in enumerate(WEEKDAYS) if to_int(service.get(name)) == 1]
    if days == [0, 1, 2, 3, 4]:
        return "平日"
    if days == [5, 6]:
        return "假日"
    names = "一二三四五六日"
    return "週" + "".join(names[d] for d in days) if days else "每日"


def route_destinations(op: str, s2s_raw, names: dict[str, str]) -> dict[str, str]:
    """營運路線 → 方向（終點站名），例如 BL-1 → 往南港展覽館。從站間行駛時間的最後一站推出來。"""
    out = {}
    for rec in unwrap(s2s_raw):
        hops = sorted(rec.get("TravelTimes") or [], key=lambda h: to_int(h.get("Sequence"), 0))
        route = str(rec.get("RouteID") or "").strip()
        if route and hops:
            last = str(hops[-1].get("ToStationID") or "")
            out[route] = f"往{names.get(f'{op}-{last}') or zh(hops[-1].get('ToStationName')) or last}"
    return out


def parse_headways(op: str, frequency_raw, line_ids: set[str], directions: dict[str, str] | None = None) -> list[dict]:
    """HEADWAY：每條線、每個方向、每種營運日的班距。同方向的不同營運路線（例如支線）班距相同時只留一筆。"""
    out, seen = [], set()
    for r in unwrap(frequency_raw):
        line_id = f"{op}-{str(r.get('LineID') or r.get('LineNo') or '').strip()}"
        if line_id not in line_ids:
            continue
        route = str(r.get("RouteID") or "").strip()
        direction = (directions or {}).get(route) or (f"路線 {route}" if route else "雙向")
        day = _service_day(r.get("ServiceDay") or {})
        for h in r.get("Headways") or []:
            start, end = clock(h.get("StartTime")), clock(h.get("EndTime"))
            mins = [x for x in (h.get("MinHeadwayMins"), h.get("MaxHeadwayMins")) if isinstance(x, (int, float)) and x > 0]
            if start is None or end is None or not mins:
                continue
            key = (line_id, direction, day, start)
            if key in seen:
                continue
            seen.add(key)
            out.append({"line_id": line_id, "direction": direction, "service_day": day, "start_time": start,
                        "end_time": end, "minutes": float(sum(mins) / len(mins))})
    return out


def _flag(value) -> bool:
    """TDX 的有／無欄位有時是 true/false，有時是 0/1/2（2 代表有上下行），都換成 True/False。"""
    if isinstance(value, bool):
        return value
    n = to_int(value)
    return bool(n) if n is not None else str(value or "").strip().lower() in ("true", "y", "yes")


def parse_exits(op: str, raw, known: set[str]) -> list[dict]:
    """METRO_EXIT：出口編號、名稱、位置、電梯／電扶梯／樓梯。"""
    out, seen = [], set()
    for e in unwrap(raw):
        sid = f"{op}-{e.get('StationID')}"
        exit_id = str(e.get("ExitID") or zh(e.get("ExitName")) or "").strip()
        if sid not in known or not exit_id or (sid, exit_id) in seen:
            continue
        seen.add((sid, exit_id))
        pos = lonlat(e, "ExitPosition")
        out.append({"station_id": sid, "exit_id": exit_id, "name_zh": zh(e.get("ExitName")) or exit_id,
                    "description": (e.get("LocationDescription") or "").strip() or None,
                    "elevator": _flag(e.get("Elevator")), "escalator": _flag(e.get("Escalator")), "stair": _flag(e.get("Stair")),
                    "lon": pos[0] if pos else None, "lat": pos[1] if pos else None})
    return out


def parse_line_transfers(op: str, raw, known: set[str]) -> dict[tuple[str, str], int]:
    """TDX 捷運「路線轉乘」：同一站換線（或站外轉乘）官方的轉乘時間（分鐘）→ {(起站, 迄站): 秒}。"""
    out = {}
    for t in unwrap(raw):
        a, b = f"{op}-{t.get('FromStationID')}", f"{op}-{t.get('ToStationID')}"
        minutes = t.get("TransferTime")
        if a in known and b in known and a != b and isinstance(minutes, (int, float)) and minutes > 0:
            out[(a, b)] = int(round(minutes * 60))
    return out


def parse_first_last(op: str, raw, known: set[str]) -> list[dict]:
    """FIRST_LAST：每一站、每個方向的首班車、末班車。"""
    out, seen = [], set()
    for r in unwrap(raw):
        sid = f"{op}-{r.get('StationID')}"
        first, last = clock(r.get("FirstTrainTime")), clock(r.get("LastTrainTime"))
        dest_id = r.get("DestinationStationID") or r.get("DestinationStaionID")  # TDX 的欄位名稱拼錯過，兩種都試
        dest = zh(r.get("DestinationStationName")) or zh(r.get("TripHeadSign")) or str(dest_id or "")
        if sid not in known or not first or not last or not dest:
            continue
        line = f"{op}-{str(r.get('LineID') or r.get('LineNo') or '').strip()}"
        key = (sid, line, dest, _service_day(r.get("ServiceDay") or {}))
        if key in seen:
            continue
        seen.add(key)
        out.append({"station_id": sid, "line_id": line, "destination": dest, "service_day": key[3],
                    "first_time": first, "last_time": last})
    return out


def parse_bus_hours(raw, routes: set[str]) -> list[dict]:
    """BUS_HOURS：從公車班表整理出每條路線、每個方向、每種營運日在起點站的首班、末班。
    班表有兩種：固定班次（Timetables，看第一站的發車時間）和班距（Frequencys，看時段的起訖）。"""
    groups: dict[tuple, dict] = {}

    def add(route, direction, service, start, end, headway=None):
        if start is None or end is None:
            return
        g = groups.setdefault((route, direction, _service_day(service or {})), {"first": [], "last": [], "headway": []})
        g["first"].append(start)
        g["last"].append(end)
        if headway:
            g["headway"].append(headway)

    def minutes(t):  # 凌晨的末班車算成前一天的延續，比大小才不會出錯
        return (t.hour * 60 + t.minute + (1440 if t.hour < 4 else 0)) if t else None

    for r in unwrap(raw):
        route, direction = r.get("RouteUID"), to_int(r.get("Direction"), 0)
        if route not in routes:
            continue
        for f in r.get("Frequencys") or []:
            mins = [x for x in (f.get("MinHeadwayMins"), f.get("MaxHeadwayMins")) if isinstance(x, (int, float)) and x > 0]
            add(route, direction, f.get("ServiceDay"), clock(f.get("StartTime")), clock(f.get("EndTime")),
                sum(mins) / len(mins) if mins else None)
        for trip in r.get("Timetables") or []:
            stops = sorted(trip.get("StopTimes") or [], key=lambda x: to_int(x.get("StopSequence"), 0))
            if stops:
                t = clock(stops[0].get("DepartureTime") or stops[0].get("ArrivalTime"))
                add(route, direction, trip.get("ServiceDay"), t, t)
    out = []
    for (route, direction, day), g in groups.items():
        out.append({"route_id": route, "direction": direction, "service_day": day,
                    "first_time": min(g["first"], key=minutes), "last_time": max(g["last"], key=minutes),
                    "headway": round(sum(g["headway"]) / len(g["headway"]), 1) if g["headway"] else None})
    return out


TICKET_TYPES = {1: "單程票", 2: "來回票", 3: "電子票證", 4: "回數票", 5: "30 天定期票", 6: "60 天定期票", 7: "早鳥票", 8: "團體票"}
FARE_CLASSES = {1: "全票", 2: "學生", 3: "孩童", 4: "敬老", 5: "愛心", 6: "愛心孩童", 7: "愛心陪伴", 8: "軍警", 9: "法優"}
CABIN_CLASSES = {1: "標準車廂", 2: "商務車廂", 3: "自由座"}
TRA_TRAIN_TYPES = {"1": "太魯閣", "2": "普悠瑪", "3": "自強", "4": "莒光", "5": "復興", "6": "區間", "7": "普快", "10": "區間快"}


def fare_rows(origin: str, destination: str, fares, train_type: str = "") -> list[dict]:
    """TDX 票價清單 → 每一種票一列（票種、身分、車廂、價格）。"""
    out = []
    for f in fares or []:
        price = to_int(f.get("Price"))
        if price is None:
            continue
        out.append({"origin_id": origin, "destination_id": destination, "train_type": train_type,
                    "ticket_type": to_int(f.get("TicketType"), 1), "fare_class": to_int(f.get("FareClass"), 1),
                    "cabin_class": to_int(f.get("CabinClass"), 0), "price": price})
    return out


def parse_od_fares(raw, id_of, known: set[str]) -> list[dict]:
    """起訖站票價（捷運、高鐵）。同一組起訖、同一種票重複出現時留第一筆。"""
    out, seen = [], set()
    for r in unwrap(raw, "ODFares"):
        o, d = id_of(r.get("OriginStationID")), id_of(r.get("DestinationStationID"))
        if o not in known or d not in known or o == d:
            continue
        for row in fare_rows(o, d, r.get("Fares")):
            key = (o, d, row["ticket_type"], row["fare_class"], row["cabin_class"])
            if key not in seen:
                seen.add(key)
                out.append(row)
    return out


def parse_tra_fares(origin: str, destination: str, raw) -> list[dict]:
    """臺鐵某一組起訖站的票價（v3 ODFare/{起}/to/{迄}），每個車種一組。"""
    out, seen = [], set()
    for r in unwrap(raw, "ODFares"):
        code = str(r.get("TrainType") if r.get("TrainType") is not None else "").strip()
        train_type = TRA_TRAIN_TYPES.get(code, f"車種{code}" if code else "")
        for row in fare_rows(origin, destination, r.get("Fares"), train_type):
            key = (train_type, row["ticket_type"], row["fare_class"], row["cabin_class"])
            if key not in seen:
                seen.add(key)
                out.append(row)
    return out


def fare_label(row: dict) -> str:
    """例如「自強 全票」「商務車廂 學生」「電子票證 敬老」。"""
    parts = [row.get("train_type") or "", CABIN_CLASSES.get(row.get("cabin_class") or 0, ""),
             TICKET_TYPES.get(row.get("ticket_type"), "") if row.get("ticket_type") not in (None, 1) else "",
             FARE_CLASSES.get(row.get("fare_class"), f"身分{row.get('fare_class')}")]
    return " ".join(p for p in parts if p)


def parse_bike_stations(city: str, raw) -> list[dict]:
    out = []
    for s in unwrap(raw):
        name = s.get("StationName") or {}
        if isinstance(name, dict):
            name = {k: (v or "").removeprefix("YouBike2.0_").removeprefix("YouBike1.0_") for k, v in name.items()}
        r = _station_row(s.get("StationUID"), name, lonlat(s), city=city, capacity=to_int(s.get("BikesCapacity")))
        if r:
            out.append(r)
    return out


def parse_bus_routes(city: str, raw) -> tuple[list[dict], list[dict]]:
    """回傳 (營運單位, 路線)。一條路線有好幾家業者時，取第一家。"""
    operators, routes = {}, []
    for r in unwrap(raw):
        uid, name = r.get("RouteUID"), zh(r.get("RouteName"))
        ops = r.get("Operators") or []
        if not uid or not name:
            continue
        op = ops[0] if ops else {}
        op_id = str(op.get("OperatorID") or op.get("OperatorCode") or f"{city}-unknown")
        operators.setdefault(op_id, {"operator_id": op_id, "name_zh": zh(op.get("OperatorName")) or "公車業者",
                                     "name_en": en(op.get("OperatorName"))})
        routes.append({"route_id": uid, "city": city, "name_zh": name, "name_en": en(r.get("RouteName")),
                       "search": normalize(name), "fare": (r.get("TicketPriceDescriptionZh") or "").strip() or None,
                       "departure": (r.get("DepartureStopNameZh") or "").strip() or None,
                       "destination": (r.get("DestinationStopNameZh") or "").strip() or None,
                       "operator_id": op_id})
    return list(operators.values()), routes


def parse_bus_stops(city: str, stops_raw, stop_of_route_raw) -> list[dict]:
    """站牌：Stop 有朝向（Bearing）；StopOfRoute 裡出現、但 Stop 沒有的站牌也補進來，外鍵才不會對不上。"""
    stops = {}
    for s in unwrap(stops_raw):
        r = _station_row(s.get("StopUID"), s.get("StopName"), lonlat(s, "StopPosition"), city=city,
                         bearing=(s.get("Bearing") or "").strip() or None, station_id_tdx=s.get("StationID"))
        if r:
            stops[r["station_id"]] = r
    for route in unwrap(stop_of_route_raw):
        for s in route.get("Stops") or []:
            uid = s.get("StopUID")
            if uid and uid not in stops:
                r = _station_row(uid, s.get("StopName"), lonlat(s, "StopPosition"), city=city, bearing=None,
                                 station_id_tdx=s.get("StationID"))
                if r:
                    stops[uid] = r
    return [{**r, "stop_id": r.pop("station_id"), "station_id": r.pop("station_id_tdx") or None} for r in stops.values()]


def parse_route_stops(stop_of_route_raw, routes: set[str], stops: set[str]) -> list[dict]:
    out, seen = [], set()
    for route in unwrap(stop_of_route_raw):
        uid, direction = route.get("RouteUID"), to_int(route.get("Direction"), 0)
        if uid not in routes:
            continue
        for s in sorted(route.get("Stops") or [], key=lambda x: to_int(x.get("StopSequence"), 0)):
            key = (uid, direction, to_int(s.get("StopSequence"), 0))
            if s.get("StopUID") not in stops or key in seen:
                continue  # 同一條路線的不同支線站序重複時，留第一個（通常是主線）
            seen.add(key)
            out.append({"route_id": uid, "direction": direction, "sequence": key[2], "stop_id": s["StopUID"]})
    return out


def parse_rail_timetable(system: str, raw, known: set[str], service_date: date) -> tuple[list[dict], list[dict]]:
    """每日時刻表 → (車次, 停靠站)。"""
    trains, stops = [], []
    for item in unwrap(raw, "TrainTimetables"):
        info = item.get("TrainInfo") or item.get("DailyTrainInfo") or {}
        no = str(info.get("TrainNo") or "").strip()
        if not no:
            continue
        rows = []
        for s in sorted(item.get("StopTimes") or [], key=lambda x: to_int(x.get("StopSequence"), 0)):
            sid = str(s.get("StationID") or "")
            if sid not in known:
                continue
            rows.append({"train_no": no, "sequence": to_int(s.get("StopSequence"), len(rows) + 1), "station_id": sid,
                         "arr_time": clock(s.get("ArrivalTime") or s.get("DepartureTime")),
                         "dep_time": clock(s.get("DepartureTime") or s.get("ArrivalTime"))})
        if len(rows) < 2:
            continue
        for row in rows:
            row["service_date"] = service_date
        train = {"train_no": no, "origin": zh(info.get("StartingStationName")) or None,
                 "destination": zh(info.get("EndingStationName")) or None, "service_date": service_date}
        if system == "tra":
            train["train_type"] = zh(info.get("TrainTypeName")) or None
        else:
            train["direction"] = to_int(info.get("Direction"))
        trains.append(train)
        stops.extend(rows)
    return trains, stops


# ---------- 轉乘站區（純計算） ----------

def distance_m(lon1, lat1, lon2, lat2) -> float:
    r = 6371000
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = p2 - p1, math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * r * math.asin(math.sqrt(a))


NAME_PRIORITY = {"tra": 0, "thsr": 1, "metro": 2, "lightrail": 3}


def hub_name(name: str) -> str:
    for suffix in ("火車站", "車站", "站"):
        if name.endswith(suffix) and len(name) > len(suffix):
            name = name[: -len(suffix)]
            break
    return f"{name}站區"


def cluster_hubs(stations: list[dict], radius: float = HUB_RADIUS) -> list[dict]:
    """把距離 radius 公尺內的軌道車站連成同一個站區（並查集；A 靠近 B、B 靠近 C，三個就同一區）。
    stations：[{kind, table, id, name, name_en, lon, lat}]
    回傳：[{hub_id, name_zh, name_en, lon, lat, members: [(table, id, walk_time)]}]"""
    parent = list(range(len(stations)))

    def find(i):
        while parent[i] != i:
            parent[i] = parent[parent[i]]
            i = parent[i]
        return i

    # 用格網加速：只比較相鄰格子裡的車站
    cell = radius / 111_000 * 1.2
    grid: dict[tuple[int, int], list[int]] = {}
    for i, s in enumerate(stations):
        grid.setdefault((int(s["lon"] / cell), int(s["lat"] / cell)), []).append(i)
    for (gx, gy), members in grid.items():
        near = [j for dx in (-1, 0, 1) for dy in (-1, 0, 1) for j in grid.get((gx + dx, gy + dy), [])]
        for i in members:
            for j in near:
                if j > i and distance_m(stations[i]["lon"], stations[i]["lat"], stations[j]["lon"], stations[j]["lat"]) <= radius:
                    parent[find(i)] = find(j)

    groups: dict[int, list[dict]] = {}
    for i, s in enumerate(stations):
        groups.setdefault(find(i), []).append(s)

    hubs = []
    for members in groups.values():
        main = min(members, key=lambda s: (NAME_PRIORITY.get(s["kind"], 9), len(s["name"]), s["id"]))
        lon = sum(s["lon"] for s in members) / len(members)
        lat = sum(s["lat"] for s in members) / len(members)
        hubs.append({
            "hub_id": f"hub-{main['kind']}-{main['id']}",
            "name_zh": hub_name(main["name"]),
            "name_en": f"{main['name_en']} Hub" if main.get("name_en") else None,
            "lon": lon, "lat": lat,
            "members": [(s["table"], s["id"], round(distance_m(s["lon"], s["lat"], lon, lat) / WALK_SPEED) + RAIL_OVERHEAD)
                        for s in members],
        })
    hubs.sort(key=lambda h: h["hub_id"])
    return hubs


# ---------- 寫入資料庫 ----------

def upsert_sql(table: str, cols: list[str], keys: list[str], geom: bool = False, nothing: bool = False) -> str:
    """產生「有就更新、沒有就新增」的 SQL。geom=True 時，最後兩個參數是經度、緯度。"""
    names = list(cols) + (["geom"] if geom else [])
    values = [f"${i + 1}" for i in range(len(cols))]
    if geom:
        n = len(cols)
        values.append(f"ST_SetSRID(ST_MakePoint(${n + 1}, ${n + 2}), 4326)::geography")
    updates = [c for c in names if c not in keys]
    action = "DO NOTHING" if nothing or not updates else "DO UPDATE SET " + ", ".join(f"{c} = EXCLUDED.{c}" for c in updates)
    return f"INSERT INTO {table} ({', '.join(names)}) VALUES ({', '.join(values)}) ON CONFLICT ({', '.join(keys)}) {action}"


def rows_of(records: list[dict], cols: list[str], geom: bool = False) -> list[tuple]:
    return [tuple(r.get(c) for c in cols) + ((r["lon"], r["lat"]) if geom else ()) for r in records]


FARE_COLUMNS = ["origin_id", "destination_id", "train_type", "ticket_type", "fare_class", "cabin_class", "price"]
FARE_KEY = FARE_COLUMNS[:-1]

TABLES = {
    # 表名: (欄位, 主鍵, 有沒有位置)
    "operator": (["operator_id", "name_zh", "name_en"], ["operator_id"], False),
    "tra_station": (["station_id", "name_zh", "name_en", "search", "city", "station_class"], ["station_id"], True),
    "thsr_station": (["station_id", "name_zh", "name_en", "search"], ["station_id"], True),
    "metro_station": (["station_id", "operator_id", "code", "name_zh", "name_en", "search", "light_rail"], ["station_id"], True),
    "metro_line": (["line_id", "operator_id", "code", "name_zh", "name_en", "color"], ["line_id"], False),
    "metro_line_station": (["line_id", "sequence", "station_id", "run_time"], ["line_id", "sequence"], False),
    "headway": (["line_id", "direction", "service_day", "start_time", "end_time", "minutes"],
                ["line_id", "direction", "service_day", "start_time"], False),
    "metro_fare": (FARE_COLUMNS, FARE_KEY, False),
    "thsr_fare": (FARE_COLUMNS, FARE_KEY, False),
    "tra_fare": (FARE_COLUMNS, FARE_KEY, False),
    "metro_first_last": (["station_id", "line_id", "destination", "service_day", "first_time", "last_time"],
                         ["station_id", "line_id", "destination", "service_day"], False),
    "bus_service_hours": (["route_id", "direction", "service_day", "first_time", "last_time", "headway"],
                          ["route_id", "direction", "service_day"], False),
    "transfer_path": (["hub_id", "from_id", "to_id", "walk_time", "source"], ["hub_id", "from_id", "to_id"], False),
    "bike_station": (["station_id", "city", "name_zh", "name_en", "search", "capacity"], ["station_id"], True),
    "bus_route": (["route_id", "city", "name_zh", "name_en", "search", "fare", "departure", "destination", "operator_id"],
                  ["route_id"], False),
    "bus_stop": (["stop_id", "city", "name_zh", "name_en", "search", "bearing", "station_id"], ["stop_id"], True),
    "bus_route_stop": (["route_id", "direction", "sequence", "stop_id"], ["route_id", "direction", "sequence"], False),
    "tra_train": (["train_no", "service_date", "train_type", "origin", "destination"], ["train_no", "service_date"], False),
    "tra_stop_time": (["train_no", "service_date", "sequence", "station_id", "arr_time", "dep_time"],
                      ["train_no", "service_date", "sequence"], False),
    "thsr_train": (["train_no", "service_date", "direction", "origin", "destination"], ["train_no", "service_date"], False),
    "thsr_stop_time": (["train_no", "service_date", "sequence", "station_id", "arr_time", "dep_time"],
                       ["train_no", "service_date", "sequence"], False),
}


async def save(conn, table: str, records: list[dict]) -> int:
    cols, keys, geom = TABLES[table]
    if records:
        await conn.executemany(upsert_sql(table, cols, keys, geom), rows_of(records, cols, geom))
    return len(records)


async def ids(table: str, key: str) -> set[str]:
    rows = await db.fetch(f"SELECT {key} AS id FROM {table}")
    return {r["id"] for r in rows or []}


# ---------- 各項資料的匯入步驟 ----------

async def import_tra_stations() -> str:
    records = parse_tra_stations(await cached_get("v3/Rail/TRA/Station", WEEK, persist=True))
    async with db.transaction() as conn:
        n = await save(conn, "tra_station", records)
    return f"{n} 站"


async def import_thsr_stations() -> str:
    records = parse_thsr_stations(await cached_get("v2/Rail/THSR/Station", WEEK, persist=True))
    async with db.transaction() as conn:
        n = await save(conn, "thsr_station", records)
    return f"{n} 站"


async def _optional(path: str, ttl: float = WEEK):
    """不是一定要有的資料（例如出口、班距）：抓不到就當作沒有。"""
    try:
        return await cached_get(path, ttl, error_ttl=1800, persist=True)
    except Exception:  # noqa: BLE001
        return []


# 捷運官方轉乘時間：匯入捷運時讀進來，計算轉乘站區時使用
official_transfers: dict[tuple[str, str], int] = {}


async def import_metro(op: str) -> str:
    base = "v2/Rail/Metro"
    stations = parse_metro_stations(op, await cached_get(f"{base}/Station/{op}", WEEK, persist=True))
    known = {s["station_id"] for s in stations}
    names = {s["station_id"]: s["name_zh"] for s in stations}
    sol = await cached_get(f"{base}/StationOfLine/{op}", WEEK, persist=True)
    s2s = await _optional(f"{base}/S2STravelTime/{op}")
    lines = parse_metro_lines(op, await _optional(f"{base}/Line/{op}"), sol)
    line_ids = {l["line_id"] for l in lines}
    line_stations = parse_line_stations(op, sol, s2s, known)
    headways = parse_headways(op, await _optional(f"{base}/Frequency/{op}"), line_ids, route_destinations(op, s2s, names))
    first_last = [r for r in parse_first_last(op, await _optional(f"{base}/FirstLastTimetable/{op}"), known)
                  if r["line_id"] in line_ids]
    official_transfers.update(parse_line_transfers(op, await _optional(f"{base}/LineTransfer/{op}"), known))
    async with db.transaction() as conn:
        await save(conn, "operator", [{"operator_id": op, "name_zh": config.METRO_OPERATORS[op], "name_en": None}])
        await save(conn, "metro_station", stations)
        await save(conn, "metro_line", lines)
        await conn.execute("DELETE FROM metro_line_station WHERE line_id = ANY($1::text[])", list(line_ids))
        await save(conn, "metro_line_station", line_stations)
        await conn.execute("DELETE FROM headway WHERE line_id = ANY($1::text[])", list(line_ids))
        await save(conn, "headway", headways)
        await conn.execute("DELETE FROM metro_first_last WHERE line_id = ANY($1::text[])", list(line_ids))
        await save(conn, "metro_first_last", first_last)
    return f"{len(stations)} 站、{len(lines)} 條線、班距 {len(headways)} 筆、首末班 {len(first_last)} 筆"


EXIT_SQL = """
INSERT INTO metro_exit (station_id, exit_id, name_zh, description, elevator, escalator, stair, geom)
VALUES ($1, $2, $3, $4, $5, $6, $7, CASE WHEN $8::float8 IS NULL THEN NULL
                                         ELSE ST_SetSRID(ST_MakePoint($8::float8, $9::float8), 4326)::geography END)
ON CONFLICT DO NOTHING
"""


def exit_rows(exits: list[dict]) -> list[tuple]:
    return [(e["station_id"], e["exit_id"], e["name_zh"], e["description"], e["elevator"], e["escalator"], e["stair"],
             e["lon"], e["lat"]) for e in exits]


async def import_metro_extras(op: str) -> str:
    """捷運出口（METRO_EXIT）與票價（遞迴關係）。票價資料很大，放在最後。"""
    base = "v2/Rail/Metro"
    known = await ids("metro_station", "station_id")
    exits = parse_exits(op, await _optional(f"{base}/StationExit/{op}"), known)
    fares = parse_od_fares(await _optional(f"{base}/ODFare/{op}", MONTH), lambda sid: f"{op}-{sid}", known)
    async with db.transaction() as conn:
        await conn.execute("DELETE FROM metro_exit WHERE station_id LIKE $1", f"{op}-%")
        if exits:
            await conn.executemany(EXIT_SQL, exit_rows(exits))
        await conn.execute("DELETE FROM metro_fare WHERE origin_id LIKE $1", f"{op}-%")
        await save(conn, "metro_fare", fares)
    elevators = sum(1 for e in exits if e["elevator"])
    return f"出口 {len(exits)} 個（{elevators} 個有電梯）、票價 {len(fares)} 筆"


RAIL_OPERATORS = [{"operator_id": "TRA", "name_zh": "臺鐵", "name_en": "Taiwan Railway"},
                  {"operator_id": "THSR", "name_zh": "台灣高鐵", "name_en": "Taiwan High Speed Rail"}]


async def import_rail_operators() -> str:
    """營運通阻（ALERT）要連到營運單位：臺鐵、高鐵也放進 OPERATOR。"""
    async with db.transaction() as conn:
        await save(conn, "operator", RAIL_OPERATORS)
    return "臺鐵、高鐵"


async def import_thsr_fares() -> str:
    known = await ids("thsr_station", "station_id")
    fares = parse_od_fares(await _optional("v2/Rail/THSR/ODFare", MONTH), str, known)
    async with db.transaction() as conn:
        await conn.execute("DELETE FROM thsr_fare")
        await save(conn, "thsr_fare", fares)
    return f"{len(fares)} 筆（各車廂、票種）"


async def import_bike(city: str) -> str:
    records = parse_bike_stations(city, await cached_get(f"v2/Bike/Station/City/{city}", WEEK, persist=True))
    async with db.transaction() as conn:
        n = await save(conn, "bike_station", records)
    return f"{n} 站"


async def import_bus(city: str) -> str:
    # 公車資料很大（一個縣市幾十 MB），免費方案的流量也算額度，所以存檔一個月才重抓
    routes_raw = await cached_get(f"v2/Bus/Route/City/{city}", MONTH, persist=True)
    sor_raw = await cached_get(f"v2/Bus/StopOfRoute/City/{city}", MONTH, persist=True)
    stops_raw = await _optional(f"v2/Bus/Stop/City/{city}", MONTH)
    operators, routes = parse_bus_routes(city, routes_raw)
    stops = parse_bus_stops(city, stops_raw, sor_raw)
    route_ids = {r["route_id"] for r in routes}
    links = parse_route_stops(sor_raw, route_ids, {s["stop_id"] for s in stops})
    async with db.transaction() as conn:
        await save(conn, "operator", operators)
        await save(conn, "bus_route", routes)
        await save(conn, "bus_stop", stops)
        await conn.execute("DELETE FROM bus_route_stop WHERE route_id = ANY($1::text[])", list(route_ids))
        await save(conn, "bus_route_stop", links)
    return f"{len(routes)} 條路線、{len(stops)} 個站牌"


async def import_bus_hours(city: str) -> str:
    """公車首末班（班表資料很大，存檔一個月）。"""
    route_ids = await ids("bus_route", "route_id")
    hours = parse_bus_hours(await _optional(f"v2/Bus/Schedule/City/{city}", MONTH),
                            {r for r in route_ids if r.startswith(CITY_PREFIX.get(city, "???"))})
    async with db.transaction() as conn:
        await conn.execute("DELETE FROM bus_service_hours WHERE route_id = ANY($1::text[])", list({h["route_id"] for h in hours}))
        await save(conn, "bus_service_hours", hours)
    return f"{len({h['route_id'] for h in hours})} 條路線有首末班"


TIMETABLES = {
    "tra": ("v3/Rail/TRA/DailyTrainTimetable/Today", "tra_station", "tra_train", "tra_stop_time"),
    "thsr": ("v2/Rail/THSR/DailyTimetable/Today", "thsr_station", "thsr_train", "thsr_stop_time"),
}


KEEP_DAYS = int(os.getenv("TIMETABLE_KEEP_DAYS", "8") or 8)


async def import_timetable(system: str) -> str:
    """今天的時刻表（和地圖推算列車位置共用同一份存檔）。
    主鍵是「車次 + 營運日」，所以可以保留最近 KEEP_DAYS 天：昨天的班次和它的即時紀錄都還在（分析一要用）。
    超過天數的車次刪掉，即時動態紀錄跟著刪除（弱實體）。"""
    path, station_table, train_table, stop_table = TIMETABLES[system]
    today = datetime.now(TAIPEI).date()
    raw = await cached_get(path, DAY, persist=True, key=f"{path}@{today.isoformat()}")
    trains, stops = parse_rail_timetable(system, raw, await ids(station_table, "station_id"), today)
    async with db.transaction() as conn:
        await conn.execute(f"DELETE FROM {train_table} WHERE service_date < $1::date - $2::int", today, KEEP_DAYS)
        await conn.execute(f"DELETE FROM {train_table} WHERE service_date = $1::date", today)
        await save(conn, train_table, trains)
        await save(conn, stop_table, stops)
    return f"{len(trains)} 班車"


HUB_SOURCE_SQL = """
SELECT 'tra' AS kind, 'tra_station' AS tbl, station_id AS id, name_zh, name_en,
       ST_X(geom::geometry) AS lon, ST_Y(geom::geometry) AS lat FROM tra_station
UNION ALL
SELECT 'thsr', 'thsr_station', station_id, name_zh, name_en, ST_X(geom::geometry), ST_Y(geom::geometry) FROM thsr_station
UNION ALL
SELECT CASE WHEN light_rail THEN 'lightrail' ELSE 'metro' END, 'metro_station', station_id, name_zh, name_en,
       ST_X(geom::geometry), ST_Y(geom::geometry) FROM metro_station
"""

ASSIGN_SQL = """
UPDATE {table} t SET hub_id = n.hub_id, walk_time = n.walk
FROM (
    SELECT DISTINCT ON (x.{key}) x.{key} AS id, h.hub_id, round(ST_Distance(x.geom, h.geom) / {speed})::int AS walk
    FROM {table} x JOIN transfer_hub h ON ST_DWithin(x.geom, h.geom, $1)
    ORDER BY x.{key}, ST_Distance(x.geom, h.geom)
) n
WHERE t.{key} = n.id
"""


HUB_INSERT_SQL = """
INSERT INTO transfer_hub (hub_id, name_zh, name_en, search, member_count, geom)
VALUES ($1, $2, $3, $4, $5, ST_SetSRID(ST_MakePoint($6, $7), 4326)::geography)
"""
MEMBER_SQL = "UPDATE {table} SET hub_id = $2, walk_time = $3 WHERE station_id = $1"


def hub_rows(hubs: list[dict]) -> list[tuple]:
    return [(h["hub_id"], h["name_zh"], h["name_en"], normalize(h["name_zh"]), len(h["members"]), h["lon"], h["lat"])
            for h in hubs]


def place_id(table: str, station_id: str) -> str:
    """資料表的車站代碼 → 站點代碼（和地點搜尋、看板用的一樣），例如 metro_station TRTC-BL12 → metro:TRTC:BL12。"""
    if table == "metro_station":
        op, _, code = station_id.partition("-")
        return f"metro:{op}:{code}"
    return f"{table.removesuffix('_station')}:{station_id}"


def transfer_paths(hubs: list[dict], stations: dict, official: dict) -> list[dict]:
    """TRANSFER_PATH：站區裡任兩個軌道車站之間要走多久。
    有 TDX 官方轉乘時間的用官方的；沒有的用直線距離估算：距離 ÷ 每秒 1.2 公尺，再加出站、進站各 60 秒。"""
    out = []
    for h in hubs:
        members = [(t, sid) for t, sid, _ in h["members"]]
        for a in members:
            for b in members:
                if a == b:
                    continue
                if a[0] == b[0] == "metro_station" and (a[1], b[1]) in official:
                    seconds, source = official[(a[1], b[1])], "TDX"
                else:
                    sa, sb = stations[a], stations[b]
                    seconds = round(distance_m(sa["lon"], sa["lat"], sb["lon"], sb["lat"]) / WALK_SPEED) + 2 * RAIL_OVERHEAD
                    source = "估算"
                out.append({"hub_id": h["hub_id"], "from_id": place_id(*a), "to_id": place_id(*b),
                            "walk_time": seconds, "source": source})
    return out


async def build_hubs() -> str:
    rows = await db.fetch(HUB_SOURCE_SQL)
    if not rows:
        return "還沒有車站資料"
    stations = [{"kind": r["kind"], "table": r["tbl"], "id": r["id"], "name": r["name_zh"], "name_en": r["name_en"],
                 "lon": r["lon"], "lat": r["lat"]} for r in rows]
    hubs = await asyncio.to_thread(cluster_hubs, stations)
    async with db.transaction() as conn:
        await conn.execute("DELETE FROM transfer_hub")  # 外鍵設定 ON DELETE SET NULL：各站的歸屬先清空
        await conn.executemany(HUB_INSERT_SQL, hub_rows(hubs))
        by_table: dict[str, list] = {}
        for h in hubs:
            for table, sid, walk in h["members"]:
                by_table.setdefault(table, []).append((sid, h["hub_id"], walk))
        for table, members in by_table.items():
            await conn.executemany(MEMBER_SQL.format(table=table), members)
        for table, key in (("bus_stop", "stop_id"), ("bike_station", "station_id")):
            await conn.execute(ASSIGN_SQL.format(table=table, key=key, speed=WALK_SPEED), HUB_MEMBER_RADIUS)
        paths = transfer_paths(hubs, {(s["table"], s["id"]): s for s in stations}, official_transfers)
        await save(conn, "transfer_path", paths)
    multi = sum(1 for h in hubs if len(h["members"]) >= 2)
    official = sum(1 for p in paths if p["source"] == "TDX")
    return f"{len(hubs)} 個站區（{multi} 個有兩個以上軌道車站）、轉乘路徑 {len(paths)} 條（{official} 條是官方時間）"


# ---------- 整體流程 ----------

class Progress:
    def __init__(self) -> None:
        self.state = "尚未開始"
        self.step = ""
        self.done = 0
        self.total = 0
        self.log: list[str] = []
        self.warnings: list[str] = []
        self.finished: str | None = None
        self.timetable_date: date | None = None

    def summary(self) -> dict:
        return {"state": self.state, "step": self.step, "done": self.done, "total": self.total,
                "finished": self.finished, "log": self.log[-12:], "warnings": self.warnings[-12:]}


progress = Progress()
_lock = asyncio.Lock()


def steps() -> list[tuple[str, object]]:
    """依序執行；先做車站，地點搜尋最快能用。"""
    names = config.METRO_OPERATORS
    out = [("營運單位（臺鐵、高鐵）", import_rail_operators), ("臺鐵車站", import_tra_stations), ("高鐵車站", import_thsr_stations)]
    out += [(f"捷運 {names[op]}", lambda op=op: import_metro(op)) for op in DB_METRO_OPERATORS]
    out += [("轉乘站區（軌道車站）", build_hubs)]
    out += [(f"YouBike {CITY_NAMES.get(c, c)}", lambda c=c: import_bike(c)) for c in DB_CITIES]
    out += [(f"公車 {CITY_NAMES.get(c, c)}", lambda c=c: import_bus(c)) for c in DB_CITIES]
    out += [(f"公車首末班 {CITY_NAMES.get(c, c)}", lambda c=c: import_bus_hours(c)) for c in DB_CITIES]
    out += [("轉乘站區（加入公車、YouBike）", build_hubs),
            ("臺鐵今日時刻表", lambda: import_timetable("tra")), ("高鐵今日時刻表", lambda: import_timetable("thsr")),
            ("高鐵票價", import_thsr_fares)]
    out += [(f"捷運出口與票價 {names[op]}", lambda op=op: import_metro_extras(op)) for op in DB_METRO_OPERATORS]
    return out


async def run(say=print) -> dict:
    """建立（或更新）整個車站資料庫。一步失敗不影響其他步驟。"""
    async with _lock:
        todo = steps()
        progress.state, progress.total, progress.done = "建置中", len(todo), 0
        progress.warnings = []
        started = _time.monotonic()
        for label, fn in todo:
            progress.step = label
            try:
                result = await fn()
                progress.log.append(f"{label}：{result}")
                say(f"{label}：{result}")
                if label.endswith("時刻表"):
                    progress.timetable_date = datetime.now(TAIPEI).date()
            except Exception as e:  # noqa: BLE001
                text = f"{label}：{e.__class__.__name__}：{str(e)[:200]}"
                progress.warnings.append(text)
                say(f"  注意：{text}")
            progress.done += 1
        progress.state = "完成" if not progress.warnings else "完成（有部分資料沒抓到）"
        progress.step = ""
        progress.finished = datetime.now(TAIPEI).isoformat(timespec="seconds")
        say(f"完成，用了 {round(_time.monotonic() - started)} 秒")
        return progress.summary()


async def refresh_timetables(say=print) -> None:
    """換日後更新今天的時刻表（每 30 分鐘檢查一次）。"""
    today = datetime.now(TAIPEI).date()
    if progress.timetable_date == today or _lock.locked():
        return
    async with _lock:
        for system in ("tra", "thsr"):
            try:
                say(f"{system} 時刻表：{await import_timetable(system)}")
            except Exception as e:  # noqa: BLE001
                say(f"  注意：{system} 時刻表：{e}")
        progress.timetable_date = today
