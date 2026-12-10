"""把 TDX 資料轉成 GTFS（大眾運輸時刻表的國際標準格式），給 OpenTripPlanner 讀。

- 公車：TDX 有現成的 GTFS，直接下載（在 prepare.py）。
- 台鐵、高鐵：用今天的時刻表產生 GTFS，假設之後每天都一樣（簡化，見 README 的限制說明）。
- 捷運：TDX 沒有逐班時刻表，只有「班距」和「站間行駛時間」，
  所以用 GTFS 的 frequencies.txt 表示「某時段每 N 分鐘一班」。
"""
from __future__ import annotations

import csv
import io
import zipfile
from datetime import date, timedelta

from . import config, rail
from .colors import line_color
from .errors import SourceError
from .tdx import WEEK, cached_get, unwrap, zh

TIMEZONE = "Asia/Taipei"
WEEKDAYS = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
GTFS_DAYS = ("monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday")

COLUMNS = {
    "agency.txt": ["agency_id", "agency_name", "agency_url", "agency_timezone", "agency_lang"],
    "stops.txt": ["stop_id", "stop_name", "stop_lat", "stop_lon"],
    "routes.txt": ["route_id", "agency_id", "route_short_name", "route_long_name", "route_type", "route_color", "route_text_color"],
    "trips.txt": ["route_id", "service_id", "trip_id", "trip_headsign", "direction_id"],
    "stop_times.txt": ["trip_id", "arrival_time", "departure_time", "stop_id", "stop_sequence"],
    "calendar.txt": ["service_id", *GTFS_DAYS, "start_date", "end_date"],
    "frequencies.txt": ["trip_id", "start_time", "end_time", "headway_secs", "exact_times"],
}

# 沒有班距資料時的保守預設：06:00～24:00 每 8 分鐘一班
DEFAULT_BANDS = ((6 * 3600, 24 * 3600, 480),)

# 這些路線是輕軌（GTFS route_type 0），其餘捷運是 1
LIGHT_RAIL_OPERATORS = {"NTDLRT", "NTALRT", "KLRT"}

TRA_CLASSES = (("普悠瑪", "自強"), ("太魯閣", "自強"), ("自強", "自強"), ("莒光", "莒光"),
               ("復興", "復興"), ("區間快", "區間快"), ("區間", "區間"), ("普快", "普快"))


# ---------- 共用工具 ----------

def gtfs_time(seconds: float) -> str:
    """秒數 → GTFS 時間字串。跨午夜可以超過 24 點，例如 25:10:00。"""
    s = int(round(seconds))
    return f"{s // 3600:02d}:{s % 3600 // 60:02d}:{s % 60:02d}"


def gtfs_date(d: date) -> str:
    return d.strftime("%Y%m%d")


def parse_clock(text) -> int | None:
    """'06:30' → 23400 秒。"""
    if not text:
        return None
    try:
        parts = [int(x) for x in str(text).strip().split(":")]
    except ValueError:
        return None
    return parts[0] * 3600 + (parts[1] if len(parts) > 1 else 0) * 60 + (parts[2] if len(parts) > 2 else 0)


def write_zip(path, tables: dict) -> None:
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as zf:
        for name, rows in tables.items():
            if name == "frequencies.txt" and not rows:
                continue
            buf = io.StringIO()
            writer = csv.DictWriter(buf, fieldnames=COLUMNS[name], extrasaction="ignore", lineterminator="\n")
            writer.writeheader()
            writer.writerows(rows)
            zf.writestr(name, buf.getvalue())


def _calendar_row(service_id: str, days: tuple[int, ...], start: date, end: date) -> dict:
    row = {"service_id": service_id, "start_date": gtfs_date(start), "end_date": gtfs_date(end)}
    for i, name in enumerate(GTFS_DAYS):
        row[name] = 1 if i in days else 0
    return row


# ---------- 台鐵、高鐵 ----------

def tra_class(type_name: str) -> str:
    for key, label in TRA_CLASSES:
        if key in (type_name or ""):
            return label
    return type_name or "台鐵"


def rail_tables(system: str, trains: list, stations: dict, start: date, days: int = 30) -> dict:
    """純計算：把解析好的時刻表轉成 GTFS 表格（方便單獨測試）。"""
    if system == "thsr":
        agency = {"agency_id": "THSR", "agency_name": "台灣高鐵", "agency_url": "https://www.thsrc.com.tw"}
    else:
        agency = {"agency_id": "TRA", "agency_name": "臺灣鐵路", "agency_url": "https://www.railway.gov.tw"}
    agency.update(agency_timezone=TIMEZONE, agency_lang="zh")

    routes, trips, stop_times, used = {}, [], [], set()
    for train in trains:
        stops = [s for s in train["stops"] if s["id"] in stations]
        if len(stops) < 2 or not train["no"]:
            continue
        if system == "thsr":
            route_id, short, color = "THSR", "高鐵", "E2681B"
        else:
            label = tra_class(train["type"])
            route_id, short = f"TRA-{label}", label
            color = "B4312B" if label == "自強" else "B86E10" if label == "莒光" else "1D58A7"
        routes.setdefault(route_id, {
            "route_id": route_id, "agency_id": agency["agency_id"], "route_short_name": short,
            "route_long_name": "台灣高鐵" if system == "thsr" else f"臺鐵{short}", "route_type": 2,
            "route_color": color, "route_text_color": "FFFFFF",
        })
        trip_id = f"{system}-{train['no']}"
        trips.append({"route_id": route_id, "service_id": "DAILY", "trip_id": trip_id, "trip_headsign": train["to"]})
        for seq, s in enumerate(stops, start=1):
            used.add(s["id"])
            stop_times.append({
                "trip_id": trip_id, "stop_id": s["id"], "stop_sequence": seq,
                "arrival_time": gtfs_time(s["arr"] * 60), "departure_time": gtfs_time(s["dep"] * 60),
            })

    return {
        "agency.txt": [agency],
        "stops.txt": [{"stop_id": sid, "stop_name": stations[sid]["name"], "stop_lat": stations[sid]["lat"],
                       "stop_lon": stations[sid]["lon"]} for sid in sorted(used)],
        "routes.txt": list(routes.values()),
        "trips.txt": trips,
        "stop_times.txt": stop_times,
        "calendar.txt": [_calendar_row("DAILY", tuple(range(7)), start, start + timedelta(days=days))],
    }


async def build_rail(system: str, path, start: date) -> dict:
    trains = await rail._timetable(system)
    stations = await rail._stations(system)
    tables = rail_tables(system, trains, stations, start)
    if not tables["trips.txt"]:
        raise SourceError(f"{rail.SYSTEMS[system]['name']}時刻表是空的，無法產生 GTFS")
    write_zip(path, tables)
    return {"trips": len(tables["trips.txt"]), "stops": len(tables["stops.txt"])}


# ---------- 捷運 ----------

def _to_int(v, default=0):
    try:
        return int(v)
    except (TypeError, ValueError):
        return default


MAX_HOP_SECONDS = 20 * 60  # 相鄰兩站超過 20 分鐘，幾乎一定是資料錯誤


def _patterns(s2s_records: list, warnings: list | None = None) -> list[dict]:
    """站間行駛時間 → 每條營運路線的停靠順序。只有單一方向的路線，自動補上反方向。"""
    patterns, seen = [], set()
    for rec in s2s_records:
        hops = sorted(rec.get("TravelTimes") or [], key=lambda h: _to_int(h.get("Sequence")))
        if not hops:
            continue
        if any(hops[i].get("ToStationID") != hops[i + 1].get("FromStationID") for i in range(len(hops) - 1)):
            continue  # 站序不連續，資料有問題就跳過
        bad = [h for h in hops if not 0 < _to_int(h.get("RunTime")) <= MAX_HOP_SECONDS]
        if bad:
            if warnings is not None:
                warnings.append(f"{rec.get('RouteID') or rec.get('LineID')}：站間行駛時間不合理"
                                f"（{bad[0].get('FromStationID')}→{bad[0].get('ToStationID')} {bad[0].get('RunTime')} 秒），略過")
            continue
        seq = [str(hops[0].get("FromStationID"))] + [str(h.get("ToStationID")) for h in hops]
        line = str(rec.get("LineID") or rec.get("LineNo") or "")
        route = str(rec.get("RouteID") or line)
        if (line, tuple(seq)) in seen:
            continue  # 同一條路線常因為不同服務日重複出現
        seen.add((line, tuple(seq)))
        patterns.append({
            "line": line, "route": route, "stations": seq,
            "run": [_to_int(h.get("RunTime")) for h in hops],
            "dwell": {str(h.get("FromStationID")): _to_int(h.get("StopTime")) for h in hops},
            "mirrored": False,
        })

    for p in list(patterns):
        reverse = tuple(reversed(p["stations"]))
        if (p["line"], reverse) not in seen:
            seen.add((p["line"], reverse))
            patterns.append({**p, "stations": list(reverse), "run": list(reversed(p["run"])), "mirrored": True})
    return patterns


def _offsets(pattern: dict) -> list[tuple[int, int]]:
    """每一站相對於起點的 (到站秒數, 離站秒數)。"""
    t, out = 0, []
    for i, station in enumerate(pattern["stations"]):
        arrive = t
        depart = arrive + (pattern["dwell"].get(station, 0) if 0 < i < len(pattern["stations"]) - 1 else 0)
        out.append((arrive, depart))
        if i < len(pattern["run"]):
            t = depart + max(pattern["run"][i], 30)
    return out


def _normalize(bands) -> tuple:
    """同一天的班距時段不能重疊（GTFS 規定），重疊的部分切掉。"""
    out = []
    for start, end, headway in sorted(set(bands)):
        if out and start < out[-1][1]:
            if end <= out[-1][1]:
                continue
            start = out[-1][1]
        out.append((start, end, headway))
    return tuple(out)


def _bands_by_day(records: list) -> dict[int, tuple]:
    days: dict[int, set] = {d: set() for d in range(7)}
    for r in records:
        service = r.get("ServiceDay") or {}
        active = [i for i, name in enumerate(WEEKDAYS) if _to_int(service.get(name)) == 1]
        for h in r.get("Headways") or []:
            start, end = parse_clock(h.get("StartTime")), parse_clock(h.get("EndTime"))
            mins = [x for x in (h.get("MinHeadwayMins"), h.get("MaxHeadwayMins")) if isinstance(x, (int, float)) and x > 0]
            if start is None or end is None or not mins:
                continue
            if end <= start:
                end += 24 * 3600  # 跨午夜
            headway = int(round(sum(mins) / len(mins) * 60))
            for d in active:
                days[d].add((start, end, headway))
    return {d: _normalize(b) for d, b in days.items() if b}


def metro_tables(operators: dict, start: date, days: int = 180) -> tuple[dict, list]:
    """純計算：operators = {"TRTC": {"name":..., "stations":[...], "lines":[...], "s2s":[...], "frequency":[...]}}"""
    tables = {name: [] for name in COLUMNS}
    warnings, services = [], {}

    for op, data in operators.items():
        tables["agency.txt"].append({"agency_id": op, "agency_name": data["name"], "agency_url": "https://tdx.transportdata.tw",
                                     "agency_timezone": TIMEZONE, "agency_lang": "zh"})
        stations = {}
        for s in data["stations"]:
            pos = s.get("StationPosition") or {}
            if pos.get("PositionLon") and pos.get("PositionLat"):
                stations[str(s.get("StationID"))] = (zh(s.get("StationName")), float(pos["PositionLat"]), float(pos["PositionLon"]))
        line_names = {str(l.get("LineID") or l.get("LineNo")): l for l in data["lines"]}

        by_route, by_line = {}, {}
        for r in data["frequency"]:
            by_route.setdefault(str(r.get("RouteID") or ""), []).append(r)
            by_line.setdefault(str(r.get("LineID") or r.get("LineNo") or ""), []).append(r)

        used_stops, routes = set(), {}
        for n, p in enumerate(_patterns(data["s2s"], warnings)):
            missing = [s for s in p["stations"] if s not in stations]
            if missing:
                warnings.append(f"{data['name']} {p['route']}：找不到車站座標 {missing[:3]}，略過")
                continue
            route_id = f"{op}-{p['line']}"
            if route_id not in routes:
                info = line_names.get(p["line"], {})
                color = line_color(op, p["line"], info)
                routes[route_id] = {
                    "route_id": route_id, "agency_id": op, "route_short_name": p["line"],
                    "route_long_name": zh(info.get("LineName")) or f"{data['name']} {p['line']}",
                    "route_type": 0 if op in LIGHT_RAIL_OPERATORS else 1,
                    "route_color": color.upper(), "route_text_color": "FFFFFF",
                }

            records = by_route.get(p["route"]) or by_line.get(p["line"]) or []
            day_bands = _bands_by_day(records)
            if not day_bands:
                warnings.append(f"{data['name']} {p['route']}：沒有班距資料，假設 06:00～24:00 每 8 分鐘一班")
                day_bands = {d: DEFAULT_BANDS for d in range(7)}

            groups: dict[tuple, list[int]] = {}
            for d, bands in day_bands.items():
                groups.setdefault(bands, []).append(d)

            offsets = _offsets(p)
            headsign = stations[p["stations"][-1]][0]
            for bands, active in groups.items():
                service_id = "M" + "".join("1" if d in active else "0" for d in range(7))
                services[service_id] = tuple(active)
                trip_id = f"{op}-{p['route']}-{n}-{service_id}"
                tables["trips.txt"].append({"route_id": route_id, "service_id": service_id, "trip_id": trip_id,
                                            "trip_headsign": headsign, "direction_id": 1 if p["mirrored"] else 0})
                base = bands[0][0]
                for seq, (station, (arr, dep)) in enumerate(zip(p["stations"], offsets), start=1):
                    used_stops.add(station)
                    tables["stop_times.txt"].append({
                        "trip_id": trip_id, "stop_id": f"{op}_{station}", "stop_sequence": seq,
                        "arrival_time": gtfs_time(base + arr), "departure_time": gtfs_time(base + dep),
                    })
                for b_start, b_end, headway in bands:
                    tables["frequencies.txt"].append({"trip_id": trip_id, "start_time": gtfs_time(b_start),
                                                      "end_time": gtfs_time(b_end), "headway_secs": headway, "exact_times": 0})

        tables["routes.txt"].extend(routes.values())
        for sid in sorted(used_stops):
            name, lat, lon = stations[sid]
            tables["stops.txt"].append({"stop_id": f"{op}_{sid}", "stop_name": name, "stop_lat": lat, "stop_lon": lon})

    end = start + timedelta(days=days)
    tables["calendar.txt"] = [_calendar_row(sid, active, start, end) for sid, active in sorted(services.items())]
    return tables, warnings


async def build_metro(op_codes: list[str], path, start: date) -> dict:
    operators, warnings = {}, []
    for op in op_codes:
        data = {"name": config.METRO_OPERATORS.get(op, op)}
        for key, endpoint in (("stations", "Station"), ("lines", "Line"), ("s2s", "S2STravelTime"), ("frequency", "Frequency")):
            try:  # 和網頁共用 tdx-cache 存檔，已經抓過的不會重抓
                data[key] = unwrap(await cached_get(f"v2/Rail/Metro/{endpoint}/{op}", WEEK, persist=True))
            except SourceError as e:
                data[key] = []
                warnings.append(f"{data['name']} {endpoint}：{e}")
        if data["stations"] and data["s2s"]:
            operators[op] = data
        else:
            warnings.append(f"{data['name']}：缺少車站或站間時間資料，整個略過")
    if not operators:
        raise SourceError("所有捷運系統都沒有可用資料：" + "；".join(warnings[:3]))
    tables, more = metro_tables(operators, start)
    write_zip(path, tables)
    return {"trips": len(tables["trips.txt"]), "stops": len(tables["stops.txt"]), "warnings": warnings + more}
