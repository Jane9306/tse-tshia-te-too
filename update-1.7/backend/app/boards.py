"""站點即時看板，以及路線規劃每一段的即時資訊。

看板（GET /api/board?id=...）
  臺鐵、高鐵  今天的時刻表 + 臺鐵即時誤點                  → 不另外花 TDX 次數（和地圖共用）
  捷運、輕軌  班距推估下一班（有到站看板的系統用看板）    → 不另外花 TDX 次數（和地圖共用）
  YouBike     可借、可還，加上資料庫裡最近幾小時的車數    → 不另外花 TDX 次數（和地圖共用）
  公車站牌    每條路線還有幾分鐘到站                        → 每個站牌每 30～60 秒 1 次
  轉乘站區    站區裡每個車站的看板，加上公車站牌、YouBike 清單

行程即時資訊（POST /api/journeys/live）
  公車：這班車還有幾分鐘到上車站；捷運：下一班大約幾分鐘；臺鐵：誤點；YouBike：借車站還有幾台、還車站有幾個空位
"""
from __future__ import annotations

import asyncio
import math
import re
from datetime import datetime
from zoneinfo import ZoneInfo

from . import alerts, catalog, config, history, metro, places, rail, taipei_bus, transit
from .cache import cache
from .db import db
from .errors import SourceError
from .tdx import DAY, cached_get, tdx, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")

# TDX 代碼的前三碼 → 縣市（公車 StopUID、YouBike StationUID 都是這樣開頭）
CITY_BY_PREFIX = {
    "TPE": "Taipei", "NWT": "NewTaipei", "KEE": "Keelung", "TAO": "Taoyuan", "HSZ": "Hsinchu",
    "HSQ": "HsinchuCounty", "MIA": "MiaoliCounty", "TXG": "Taichung", "CHA": "ChanghuaCounty",
    "NAN": "NantouCounty", "YUN": "YunlinCounty", "CYI": "Chiayi", "CYQ": "ChiayiCounty", "TNN": "Tainan",
    "KHH": "Kaohsiung", "PIF": "PingtungCounty", "ILA": "YilanCounty", "HUA": "HualienCounty",
    "TTT": "TaitungCounty", "PEN": "PenghuCounty", "KIN": "KinmenCounty", "LIE": "LienchiangCounty",
}
CITY_CENTERS = {
    "Taipei": (25.0418, 121.5435), "NewTaipei": (25.012, 121.465), "Keelung": (25.1283, 121.7419),
    "Taoyuan": (24.9937, 121.301), "Hsinchu": (24.8039, 120.9647), "Taichung": (24.1477, 120.6736),
    "Tainan": (22.9997, 120.227), "Kaohsiung": (22.6273, 120.3014),
}
ETA_STATUS = {1: "尚未發車", 2: "交管不停靠", 3: "末班車已過", 4: "今日未營運"}
SAFE_ID = re.compile(r"^[A-Za-z0-9_-]{2,40}$")


def now_taipei() -> datetime:
    return datetime.now(TAIPEI)


def city_of(uid: str) -> str | None:
    return CITY_BY_PREFIX.get((uid or "")[:3].upper())


def hhmm(minutes: float) -> str:
    m = int(round(minutes)) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def runs_today(service_day: str, weekday: int) -> bool:
    """資料庫的營運日文字（平日、假日、週一二三……、每日）今天適不適用。國定假日沒有特別處理。"""
    if service_day in ("每日", "", None):
        return True
    if service_day == "平日":
        return weekday < 5
    if service_day == "假日":
        return weekday >= 5
    if service_day.startswith("週"):
        return "一二三四五六日"[weekday] in service_day
    return True


def clock_text(t) -> str:
    return f"{t.hour:02d}:{t.minute:02d}" if t else ""


def _distance(lat1, lon1, lat2, lon2) -> float:
    return catalog.distance_m(lon1, lat1, lon2, lat2)


# ---------- 臺鐵、高鐵（純計算） ----------

def rail_rows(system: str, trains: list, station_id: str, now_min: float, live: dict,
              limit: int = 10, horizon: float = 240) -> list[dict]:
    """這一站接下來會開的車。誤點的車用「預定時間 + 誤點」排序；終點站不列出。"""
    rows = []
    for t in trains:
        stops = t["stops"]
        for k, s in enumerate(stops):
            if s["id"] != station_id:
                continue
            if k == len(stops) - 1:
                break
            info = live.get(t["no"]) if system == "tra" else None
            delay = round(info["delay"]) if info else 0
            expected = s["dep"] + delay
            if expected < now_min - 0.5 or s["dep"] > now_min + horizon:
                break
            if system == "tra":
                status, state = (f"晚 {delay} 分", "late") if delay > 0 else (("準點", "ok") if info else ("", "info"))
                line = f"{t['type']} {t['no']}"
            else:
                status, state, line = "", "info", f"{t['no']} 次"
            rows.append({"line": line, "headsign": f"往 {t['to']}", "time": hhmm(s["dep"]),
                         "minutes": max(0, math.floor(expected - now_min)), "status": status, "state": state,
                         "sort": expected})
            break
    rows.sort(key=lambda r: r.pop("sort"))
    return rows[:limit]


async def rail_board(system: str, station_id: str, limit: int = 10) -> dict:
    trains = await rail._timetable(system)
    live = await rail._live(system) if system == "tra" else {}
    now = now_taipei()
    now_min = now.hour * 60 + now.minute + now.second / 60
    rows = rail_rows(system, trains, station_id, now_min, live, limit)
    title = (await rail._stations(system)).get(station_id, {}).get("name")
    note = "時刻表＋臺鐵即時動態；「準點／晚 N 分」是列車目前的狀態" if system == "tra" else "依今天的時刻表；高鐵沒有公開列車即時位置"
    return {"kind": system, "title": title, "rows": rows, "note": note,
            "empty": "接下來 4 小時沒有列車停靠這一站" if not rows else None}


# ---------- 捷運、輕軌（純計算） ----------

def next_departures(pattern: dict, from_s: float, weekday: int, count: int = 3, window: float = 7200) -> list[float]:
    """依班距，列出從起點發車、時間 >= from_s 的前幾班（秒）。"""
    out = []
    for shift, day in ((0, weekday), (-DAY, (weekday - 1) % 7), (DAY, (weekday + 1) % 7)):
        for start, end, headway in pattern["bands"].get(day, ()):
            start, end = start + shift, end + shift
            if end <= from_s or start > from_s + window:
                continue
            t = start if from_s <= start else start + math.ceil((from_s - start) / headway) * headway
            while t < end and t <= from_s + window and len(out) < count * 4:
                out.append(t)
                t += headway
    return sorted(out)[:count]


def metro_rows(model: dict, code: str, now: datetime, board: list | None = None) -> list[dict]:
    midnight = now.replace(hour=0, minute=0, second=0, microsecond=0)
    now_s = (now - midnight).total_seconds()
    weekday = now.weekday()
    live_rows = [r for r in (board or []) if r["station"] == code]
    groups: dict[tuple, dict] = {}
    for p in model["patterns"]:
        if code not in p["stations"]:
            continue
        i = p["stations"].index(code)
        if i == len(p["stations"]) - 1:
            continue
        key = (p["line"], p["headsign"])
        g = groups.setdefault(key, {"line": p["line_name"], "color": p["color"], "headsign": f"往 {p['headsign']}",
                                    "times": [], "headway": None, "source": "schedule", "order": p["line"]})
        dep = p["offsets"][i][1]
        g["times"] += [t0 + dep - now_s for t0 in next_departures(p, now_s - dep, weekday)]
        headway = metro.current_headway(p, now_s, weekday)
        if headway and (g["headway"] is None or headway < g["headway"]):
            g["headway"] = headway
    if live_rows:  # 有到站看板：用看板的時間（比班距推估準）
        for key, g in groups.items():
            names = [g["headsign"].removeprefix("往 ")]
            hits = [r for r in live_rows if (not r["line"] or r["line"] == key[0])
                    and (r["headsign"] and any(n in r["headsign"] or r["headsign"] in n for n in names))]
            if hits:
                g["times"] = [r["at"] + r["eta"] - now_s for r in hits]
                g["source"] = "live"
    rows = []
    for g in sorted(groups.values(), key=lambda g: (g["order"], g["headsign"])):
        times = sorted(t for t in g["times"] if t > -30)[:3]
        minutes = [max(0, math.floor(t / 60)) for t in times]
        status = f"約每 {round(g['headway'] / 60)} 分一班" if g["headway"] else ("末班已過" if not times else "")
        rows.append({"line": g["line"], "color": g["color"], "headsign": g["headsign"],
                     "minutes": minutes[0] if minutes else None, "more": minutes[1:], "status": status,
                     "state": "ok" if g["source"] == "live" else "info",
                     "note": "到站看板" if g["source"] == "live" else "依班距推估"})
    return rows


FIRST_LAST_SQL = """
SELECT destination, service_day, first_time, last_time FROM metro_first_last WHERE station_id = $1
"""
EXITS_SQL = """
SELECT exit_id, name_zh, description, elevator, escalator, stair,
       ST_Y(geom::geometry) AS lat, ST_X(geom::geometry) AS lon
FROM metro_exit WHERE station_id = $1 ORDER BY exit_id
"""


def attach_first_last(rows: list[dict], records: list, weekday: int) -> None:
    """在每個方向加上今天的首班、末班（用終點站名對應：「往 南港展覽館」對「南港展覽館」）。"""
    today = [r for r in records if runs_today(r["service_day"], weekday)]
    for row in rows:
        head = row.get("headsign", "").removeprefix("往 ").strip()
        hit = next((r for r in today if r["destination"] and (r["destination"] in head or head in r["destination"])), None)
        if hit:
            row["first"], row["last"] = clock_text(hit["first_time"]), clock_text(hit["last_time"])


def exit_list(records: list) -> list[dict]:
    return [{"id": r["exit_id"], "name": r["name_zh"] or r["exit_id"], "description": r["description"],
             "elevator": r["elevator"], "escalator": r["escalator"],
             **({"lat": round(r["lat"], 6), "lon": round(r["lon"], 6)} if r["lat"] is not None else {})} for r in records]


async def metro_board(op: str, code: str) -> dict:
    model = await metro._model(op)
    now = now_taipei()
    board = await metro._board(op, now, model)
    rows = metro_rows(model, code, now, board)
    exits = []
    if db.ready:
        attach_first_last(rows, await db.fetch(FIRST_LAST_SQL, f"{op}-{code}") or [], now.weekday())
        exits = exit_list(await db.fetch(EXITS_SQL, f"{op}-{code}") or [])
    title = next((p["names"][p["stations"].index(code)] for p in model["patterns"] if code in p["stations"]), None)
    if board and board[0].get("source") == "trtc":
        note = "臺北捷運即時到站資訊（秒級）"
    else:
        note = "依時刻表推估，實際可能差幾分鐘" if not board else "到站看板＋時刻表推估"
    return {"kind": "metro", "title": title, "rows": rows, "note": note, "exits": exits,
            "empty": "這一站目前沒有列車資料" if not rows else None}


# ---------- YouBike ----------

def _bike_stats(station: dict, a: dict) -> dict:
    detail = a.get("AvailableRentBikesDetail") or {}
    return {"rent": a.get("AvailableRentBikes"), "return": a.get("AvailableReturnBikes"),
            "ebikes": detail.get("ElectricBikes"), "capacity": station.get("BikesCapacity"),
            "status": transit.BIKE_SERVICE_STATUS.get(a.get("ServiceStatus")),
            "updated": a.get("SrcUpdateTime") or a.get("UpdateTime")}


async def bike_board(uid: str) -> dict:
    city = city_of(uid)
    if not city:
        raise SourceError("看不出這個 YouBike 站在哪個縣市")
    stations, availability = await transit.bike_snapshot(city)
    station = next((s for s in stations if s.get("StationUID") == uid), None)
    if not station:
        raise SourceError("找不到這個 YouBike 站")
    return {"kind": "bike", "title": transit.bike_name(station), "stats": _bike_stats(station, availability.get(uid) or {}),
            "history": await history.bike_history(uid, 6) if db.ready else [],
            "note": "車數約每 1～2 分鐘更新；曲線是資料庫記錄的最近 6 小時可借車數"}


# ---------- 公車 ----------

def parse_eta(raw) -> list[dict]:
    out = []
    for r in unwrap(raw):
        seconds = r.get("EstimateTime")
        try:
            seconds = int(seconds) if seconds is not None else None
        except (TypeError, ValueError):
            seconds = None
        out.append({"route_id": r.get("RouteUID"), "route": zh(r.get("RouteName")), "stop_id": r.get("StopUID"),
                    "stop": zh(r.get("StopName")), "direction": r.get("Direction"), "seconds": seconds,
                    "sequence": r.get("StopSequence"),
                    "status": r.get("StopStatus"), "next_time": r.get("NextBusTime"),
                    "updated": r.get("SrcUpdateTime") or r.get("UpdateTime"), "plate": r.get("PlateNumb")})
    return out


def eta_text(row: dict) -> tuple[str, str, int | None]:
    """(顯示文字, 狀態, 分鐘)。狀態：soon 快到了、ok 正常、none 沒有車。"""
    s = row.get("seconds")
    if s is not None and (row.get("status") in (None, 0)):
        if s < 60:
            return "進站中", "soon", 0
        m = s // 60
        return f"{m} 分", "soon" if m <= 3 else "ok", m
    text = ETA_STATUS.get(row.get("status"), "沒有資料")
    nxt = history.parse_time(row.get("next_time"))
    if row.get("status") == 1 and nxt:
        text = f"{nxt.astimezone(TAIPEI):%H:%M} 發車"
    return text, "none", None


async def bus_eta(stop_id: str) -> list[dict]:
    """某個站牌每條路線的預估到站（TDX 1 次，30～60 秒內共用）。"""
    city = city_of(stop_id)
    if not city or not SAFE_ID.match(stop_id):
        raise SourceError("看不懂這個公車站牌代碼")

    async def fetch():
        rows = await taipei_bus.stop_eta(city, [stop_id])  # 雙北先用市政府的開放資料，不花 TDX 額度
        if rows is None:
            raw = await tdx.get(f"v2/Bus/EstimatedTimeOfArrival/City/{city}", params={"$filter": f"StopUID eq '{stop_id}'"})
            rows = parse_eta(raw)
        history.save_eta(rows)  # 存進資料庫（BUS_ETA）
        return rows

    return await cache.get_or_fetch(f"eta:{stop_id}", tdx.ttl(30, 60), fetch, error_ttl=30)


ROUTE_ENDS_SQL = "SELECT route_id, departure, destination FROM bus_route WHERE route_id = ANY($1::text[])"
HUB_INFO_SQL = "SELECT hub_id, name_zh, member_count FROM transfer_hub WHERE hub_id = $1"
TRA_FARE_SQL = """
INSERT INTO tra_fare (origin_id, destination_id, price) VALUES ($1, $2, $3)
ON CONFLICT (origin_id, destination_id) DO UPDATE SET price = EXCLUDED.price
"""


async def _route_ends(route_ids: list[str]) -> dict:
    rows = await db.fetch(ROUTE_ENDS_SQL, route_ids) if db.ready else None
    return {r["route_id"]: (r["departure"], r["destination"]) for r in rows or []}


HOURS_SQL = """
SELECT route_id, direction, service_day, first_time, last_time, headway
FROM bus_service_hours WHERE route_id = ANY($1::text[])
"""


async def _route_hours(route_ids: list[str], weekday: int) -> dict:
    """{(路線, 方向): 今天的首末班}。"""
    rows = await db.fetch(HOURS_SQL, route_ids) if db.ready and route_ids else None
    out = {}
    for r in rows or []:
        if runs_today(r["service_day"], weekday):
            out[(r["route_id"], r["direction"])] = r
    return out


async def bus_eta_many(stop_ids: list[str]) -> list[dict]:
    """好幾個站牌一起查預估到站：同一縣市一次呼叫 TDX（StopUID eq A or StopUID eq B ...）。"""
    by_city: dict[str, list[str]] = {}
    for sid in stop_ids:
        city = city_of(sid)
        if city and SAFE_ID.match(sid):
            by_city.setdefault(city, []).append(sid)
    out = []
    for city, ids in by_city.items():
        ids = sorted(set(ids))[:40]
        flt = " or ".join(f"StopUID eq '{i}'" for i in ids)

        async def fetch(city=city, flt=flt, ids=ids):
            rows = await taipei_bus.stop_eta(city, ids)
            if rows is None:
                raw = await tdx.get(f"v2/Bus/EstimatedTimeOfArrival/City/{city}", params={"$filter": flt})
                rows = parse_eta(raw)
            history.save_eta(rows)
            return rows

        out += await cache.get_or_fetch(f"eta:{city}:{','.join(ids)}", tdx.ttl(30, 60), fetch, error_ttl=30)
    return out


def best_per_route(rows: list[dict]) -> list[dict]:
    """同一條路線、同一個方向在站裡的好幾個站牌都有資料時，只留最快到的那筆。"""
    best: dict[tuple, dict] = {}
    for r in rows:
        key = (r.get("route_id"), r.get("direction"))
        cur = best.get(key)
        rank = lambda x: (x.get("seconds") is None or x.get("status") not in (None, 0), x.get("seconds") or 0)
        if cur is None or rank(r) < rank(cur):
            best[key] = r
    return list(best.values())


async def bus_board(stop_id: str, rows: list[dict] | None = None, title: str | None = None) -> dict:
    rows = rows if rows is not None else await bus_eta(stop_id)
    route_ids = list({r["route_id"] for r in rows if r.get("route_id")})
    ends = await _route_ends(route_ids)
    hours = await _route_hours(route_ids, now_taipei().weekday())
    out = []
    for r in rows:
        text, state, minutes = eta_text(r)
        dep, dest = ends.get(r["route_id"], (None, None))
        head = dest if r.get("direction") == 0 else dep
        h = hours.get((r["route_id"], r.get("direction")))
        note = f"起點首班 {clock_text(h['first_time'])}、末班 {clock_text(h['last_time'])}" if h else None
        out.append({"line": r["route"], "headsign": f"往 {head}" if head else ("去程" if r.get("direction") == 0 else "返程"),
                    "minutes": minutes, "status": text, "state": state, **({"note": note} if note else {})})
    out.sort(key=lambda x: (x["minutes"] is None, x["minutes"] if x["minutes"] is not None else 0, x["line"]))
    title = title or (rows[0]["stop"] if rows else None)
    note = "雙北公車開放資料，約每 30 秒更新" if rows and rows[0].get("source") == "open" else "公車動態每 30～60 秒更新"
    return {"kind": "bus", "title": title, "rows": out, "note": note,
            "empty": "這個站牌目前沒有到站資料" if not out else None}


# ---------- 轉乘站區 ----------

MEMBERS_SQL = """
SELECT id, name, kind, operator, lines, walk_time, ST_Y(geom::geometry) AS lat, ST_X(geom::geometry) AS lon
FROM place WHERE hub_id = $1 AND kind <> 'hub'
ORDER BY walk_time NULLS LAST, name
"""


async def hub_board(hub_id: str) -> list[dict]:
    rows = await db.fetch(MEMBERS_SQL, hub_id) if db.ready else None
    if not rows:
        return []
    members = [dict(r) for r in rows]
    groups = []
    rail_members = [m for m in members if m["kind"] in ("tra", "thsr", "metro", "lightrail")]
    boards = await asyncio.gather(*(_member_board(m) for m in rail_members), return_exceptions=True)
    for m, b in zip(rail_members, boards):
        if isinstance(b, Exception):
            b = {"kind": m["kind"], "rows": [], "empty": f"暫時拿不到資料（{b}）"}
        b["rows"] = b.get("rows", [])[:5]
        groups.append({**b, "title": f"{places.KIND_NAME.get(m['kind'], '')} {m['name']}", "place_id": m["id"],
                       "walk": m["walk_time"], "lines": places._split_lines(m["lines"])})

    paths = await db.fetch(TRANSFER_SQL, hub_id)
    if paths:
        groups.append(transfer_group([dict(p) for p in paths], {m["id"]: m for m in members}))

    bikes = [m for m in members if m["kind"] == "bike"][:6]
    if bikes:
        bike_rows = []
        for m in bikes:
            uid = m["id"].removeprefix("bike:")
            try:
                stations, availability = await transit.bike_snapshot(city_of(uid))
                a = availability.get(uid) or {}
                rent, ret = a.get("AvailableRentBikes"), a.get("AvailableReturnBikes")
                status = f"可借 {rent}，可還 {ret}" if rent is not None else "沒有車數資料"
                state = "late" if rent == 0 else "ok"
            except Exception:  # noqa: BLE001
                status, state = "沒有車數資料", "none"
            bike_rows.append({"line": m["name"], "status": status, "state": state, "walk": m["walk_time"],
                              "place_id": m["id"]})
        groups.append({"kind": "bike", "title": "YouBike", "rows": bike_rows})

    walk_of = {m["id"]: m["walk_time"] for m in members}
    bus_stops = places.group_records([m for m in members if m["kind"] == "bus"])  # 同名站牌合成一站
    if bus_stops:
        groups.append({"kind": "bus-list", "title": f"公車站（{len(bus_stops)} 個）",
                       "note": "點公車站看每條路線還有幾分鐘到",
                       "rows": [{"line": st["name"], "headsign": "、".join(st["lines"][:8]),
                                 "walk": min((walk_of.get(i) for i in ids if walk_of.get(i) is not None), default=None),
                                 "place_id": st["id"]} for st, ids in bus_stops[:15]]})
    return groups


TRANSFER_SQL = "SELECT from_id, to_id, walk_time, source FROM transfer_path WHERE hub_id = $1 ORDER BY walk_time"


def _member_label(m: dict | None, fallback: str) -> str:
    if not m:
        return fallback
    lines = places._split_lines(m.get("lines"))
    kind = places.KIND_NAME.get(m["kind"], "")
    return f"{kind} {m['name']}" + (f"（{lines[0]}）" if len(lines) == 1 and m["kind"] in ("metro", "lightrail") else "")


def transfer_group(paths: list[dict], members: dict) -> dict:
    """TRANSFER_PATH：站區裡軌道車站之間的轉乘步行時間。來回時間一樣的合成一列（↔）。"""
    done, rows = set(), []
    by_pair = {(p["from_id"], p["to_id"]): p for p in paths}
    for p in paths:
        a, b = p["from_id"], p["to_id"]
        if (a, b) in done:
            continue
        back = by_pair.get((b, a))
        both = back is not None and back["walk_time"] == p["walk_time"] and back["source"] == p["source"]
        done.add((a, b))
        if both:
            done.add((b, a))
        ma, mb = members.get(a), members.get(b)
        rows.append({"line": _member_label(ma, a), "headsign": ("↔ " if both else "→ ") + _member_label(mb, b),
                     "minutes": max(1, round(p["walk_time"] / 60)), "from_kind": ma["kind"] if ma else None,
                     "to_kind": mb["kind"] if mb else None, "state": "info",
                     "note": "TDX 官方轉乘時間" if p["source"] == "TDX" else "依距離估算"})
    return {"kind": "transfer", "title": "站內轉乘步行時間", "rows": rows[:12],
            "note": "估算＝兩站直線距離 ÷ 每秒 1.2 公尺，再加出站、進站各 1 分鐘"}


async def _member_board(m: dict) -> dict:
    kind, rest = m["kind"], m["id"].split(":", 1)[1]
    if kind in ("tra", "thsr"):
        return await rail_board(kind, rest, limit=5)
    op, code = rest.split(":", 1)
    return await asyncio.wait_for(metro_board(op, code), 15)


# ---------- 看板入口 ----------

async def board(place_id: str) -> dict:
    """GET /api/board 用。"""
    place = await places.get_place(place_id)
    kind, _, rest = place_id.partition(":")
    if place_id.startswith("hub-"):
        if not place:
            raise SourceError("找不到這個轉乘站區（車站資料庫可能還在建置）")
        groups = await hub_board(place_id)
    elif kind in ("tra", "thsr"):
        groups = [await rail_board(kind, rest)]
    elif kind == "metro":
        op, _, code = rest.partition(":")
        if op not in config.METRO_OPERATORS:
            raise SourceError("不認得這個捷運系統")
        groups = [await metro_board(op, code)]
    elif kind == "bike":
        groups = [await bike_board(rest)]
    elif kind == "bus":
        groups = [await bus_board(rest)]
    elif kind == "busgroup":  # 同名站牌合成的一個公車站：所有站牌、所有路線一起看
        merged, stop_ids = await places.bus_group(place_id)
        if not stop_ids:
            raise SourceError("找不到這個公車站（車站資料庫可能還在建置）")
        rows = best_per_route(await bus_eta_many(stop_ids))
        groups = [await bus_board("", rows=rows, title=merged["name"] if merged else None)]
    else:
        raise SourceError("這種地點沒有即時看板")
    if not place:  # 資料庫還沒建好：用看板的資料湊一個標題
        title = next((g.get("title") for g in groups if g.get("title")), None)
        place = {"id": place_id, "name": title or place_id, "kind": "metro" if kind == "metro" else kind, "lines": []}
    hub = None
    if place.get("hub_id") and not place_id.startswith("hub-"):
        rows = await db.fetch(HUB_INFO_SQL, place["hub_id"])
        if rows and rows[0]["member_count"] >= 2:
            hub = {"id": rows[0]["hub_id"], "name": rows[0]["name_zh"]}
    # 營運通阻：轉乘站區看站區裡所有軌道車站，其他看這一站
    if place_id.startswith("hub-"):
        ids = {g["place_id"] for g in groups if g.get("place_id") and g["kind"] in ("tra", "thsr", "metro", "lightrail")}
    else:
        ids = {place_id}
    notices = await alerts.for_places(ids)
    return {"place": place, "hub": hub, "groups": groups, "alerts": notices,
            "generated": now_taipei().isoformat(timespec="seconds")}


# ---------- 行程每一段的即時資訊 ----------

def _pt(end: dict):
    lat, lon = end.get("lat"), end.get("lon")
    return (float(lat), float(lon)) if lat is not None and lon is not None else None


BUS_MATCH_SQL = """
SELECT s.stop_id, r.route_id, rs.direction, s.name_zh AS stop_name,
       ST_Distance(s.geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography) AS d
FROM bus_stop s
JOIN bus_route_stop rs ON rs.stop_id = s.stop_id
JOIN bus_route r ON r.route_id = rs.route_id
WHERE ST_DWithin(s.geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography, 300)
  AND r.search = ANY($3::text[])
  AND ($4::float8 IS NULL OR EXISTS (
        SELECT 1 FROM bus_route_stop rs2 JOIN bus_stop s2 ON s2.stop_id = rs2.stop_id
        WHERE rs2.route_id = rs.route_id AND rs2.direction = rs.direction AND rs2.sequence > rs.sequence
          AND ST_DWithin(s2.geom, ST_SetSRID(ST_MakePoint($5::float8, $4::float8), 4326)::geography, 400)))
ORDER BY (s.search = $6) DESC, d
LIMIT 1
"""


def route_names(line: str) -> list[str]:
    """路線名稱的幾種寫法：「307(莒光)」也試試「307」。"""
    names = {places.normalize(line)}
    base = re.split(r"[(（]", line)[0]
    if base:
        names.add(places.normalize(base))
    return [n for n in names if n]


async def bus_leg(leg: dict) -> dict | None:
    start, end = _pt(leg["from"]), _pt(leg["to"])
    if not start or not db.ready:
        return {"text": "公車到站時間需要車站資料庫（還在建置中）", "state": "info"} if start else None
    rows = await db.fetch(BUS_MATCH_SQL, start[0], start[1], route_names(leg.get("line") or leg.get("name") or ""),
                          end[0] if end else None, end[1] if end else None, places.normalize(leg["from"].get("name") or ""))
    if not rows:
        return {"text": "對不到這條公車路線的站牌，沒有到站時間", "state": "info"}
    m = rows[0]
    eta = [r for r in await bus_eta(m["stop_id"]) if r["route_id"] == m["route_id"] and r.get("direction") == m["direction"]]
    if not eta:
        return {"text": "目前沒有這條路線的到站資料", "state": "none", "board_id": f"bus:{m['stop_id']}"}
    text, state, minutes = eta_text(eta[0])
    if minutes is not None:
        text = "公車進站中" if minutes == 0 else f"下一班 {minutes} 分後到 {m['stop_name']}"
    return {"text": text, "state": state, "board_id": f"bus:{m['stop_id']}"}


def region_ops(lat: float, lon: float) -> list[str]:
    city = min(CITY_CENTERS, key=lambda c: _distance(lat, lon, *CITY_CENTERS[c]))
    return config.metro_operators_for(city)


def _match_pattern(models: list[dict], start, end, line: str):
    """找出這段捷運是哪條路線、哪個方向：上車站在 start 附近，下車站在之後、且在 end 附近。"""
    best = None
    line_n = places.normalize(line)
    for model in models:
        for p in model["patterns"]:
            ds = [_distance(start[0], start[1], lat, lon) for lon, lat in p["coords"]]
            i = min(range(len(ds)), key=ds.__getitem__)
            if ds[i] > 400 or i == len(ds) - 1:
                continue
            score = ds[i]
            if end:
                de = [_distance(end[0], end[1], lat, lon) for lon, lat in p["coords"][i + 1:]]
                if not de or min(de) > 400:
                    continue
                score += min(de)
            name_n = places.normalize(p["line_name"])
            if line_n and name_n and (line_n in name_n or name_n in line_n):
                score -= 1000
            if best is None or score < best[0]:
                best = (score, model, p, i)
    return best


async def metro_leg(leg: dict) -> dict | None:
    start, end = _pt(leg["from"]), _pt(leg["to"])
    if not start:
        return None
    models = []
    for op in region_ops(*start):
        try:
            models.append(await asyncio.wait_for(asyncio.shield(metro._model_task(op)), 10))
        except Exception:  # noqa: BLE001 — 還沒準備好就先跳過
            continue
    found = _match_pattern(models, start, end, leg.get("line") or leg.get("name") or "")
    if not found:
        return {"text": "捷運班距資料還在準備，稍後再看", "state": "info"}
    _, model, p, i = found
    now = now_taipei()
    rows = metro_rows({"patterns": [p]}, p["stations"][i], now, await metro._board(model["op"], now, model))
    if not rows or rows[0]["minutes"] is None:
        return {"text": "目前沒有班次資料", "state": "none"}
    r = rows[0]
    text = f"下一班約 {r['minutes']} 分後" if r["minutes"] else "列車即將進站"
    if r["status"]:
        text += f"（{r['status']}）"
    return {"text": text, "state": r["state"], "detail": r["note"], "board_id": f"metro:{model['op']}:{p['stations'][i]}"}


async def tra_leg(leg: dict) -> dict | None:
    stations = await rail._stations("tra")
    start = _pt(leg["from"])
    board_id = None
    if start:
        sid = min(stations, key=lambda k: _distance(start[0], start[1], stations[k]["lat"], stations[k]["lon"]), default=None)
        if sid and _distance(start[0], start[1], stations[sid]["lat"], stations[sid]["lon"]) < 600:
            board_id = f"tra:{sid}"
    info = (await rail._live("tra")).get(leg.get("train_no") or "") if leg.get("train_no") else None
    if not info:
        return {"text": "列車還沒發車，發車後才有即時動態", "state": "info", "board_id": board_id}
    at = stations.get(info["station"], {}).get("name", "")
    delay = round(info["delay"])
    where = f"目前在{at}" if at else "行駛中"
    return {"text": f"{where}，{'晚 ' + str(delay) + ' 分' if delay > 0 else '準點'}",
            "state": "late" if delay > 0 else "ok", "board_id": board_id}


async def _nearest_bike(point, cities: list[str]):
    best = None
    for city in cities:
        try:
            stations, availability = await transit.bike_snapshot(city)
        except Exception:  # noqa: BLE001
            continue
        for s in stations:
            pos = s.get("StationPosition") or {}
            try:
                d = _distance(point[0], point[1], float(pos["PositionLat"]), float(pos["PositionLon"]))
            except (KeyError, TypeError, ValueError):
                continue
            if d <= 150 and (best is None or d < best[0]):
                best = (d, s, availability.get(s.get("StationUID")) or {})
        if best:
            break
    return best


async def bike_leg(leg: dict) -> dict | None:
    start, end = _pt(leg["from"]), _pt(leg["to"])
    if not start:
        return None
    cities = sorted(CITY_CENTERS, key=lambda c: _distance(start[0], start[1], *CITY_CENTERS[c]))[:2]
    a = await _nearest_bike(start, cities)
    b = await _nearest_bike(end, cities) if end else None
    if not a and not b:
        return {"text": "附近找不到 YouBike 站的即時車數", "state": "info"}
    parts, state = [], "ok"
    if a:
        rent = a[2].get("AvailableRentBikes")
        parts.append(f"{transit.bike_name(a[1])} 可借 {rent if rent is not None else '?'} 台")
        if rent == 0:
            state = "late"
        elif rent is not None and rent <= 2 and state == "ok":
            state = "soon"
    if b:
        ret = b[2].get("AvailableReturnBikes")
        parts.append(f"{transit.bike_name(b[1])} 可還 {ret if ret is not None else '?'} 位")
        if ret == 0:
            state = "late"
    return {"text": "；".join(parts), "state": state,
            "board_id": f"bike:{a[1]['StationUID']}" if a else f"bike:{b[1]['StationUID']}"}


LEG_HANDLERS = {"bus": bus_leg, "metro": metro_leg, "lightrail": metro_leg, "tra": tra_leg, "bike": bike_leg}


async def legs_live(legs: list[dict]) -> list[dict | None]:
    """POST /api/journeys/live 用：每一段一筆（走路、等車、沒有即時資料的是 null）。"""
    async def one(leg):
        handler = LEG_HANDLERS.get(leg.get("mode"))
        if not handler:
            return None
        try:
            return await asyncio.wait_for(handler(leg), 25)
        except Exception as e:  # noqa: BLE001 — 某一段拿不到，不影響其他段
            return {"text": f"暫時拿不到即時資訊（{e.__class__.__name__}）", "state": "info"}

    return list(await asyncio.gather(*(one(l) for l in legs)))


# ---------- 票價（遞迴關係 + 多值複合屬性：每組起訖站有好幾種票） ----------

FARE_LIST_SQL = """
SELECT f.origin_id, f.destination_id, f.train_type, f.ticket_type, f.fare_class, f.cabin_class, f.price
FROM {fare} f
JOIN {station} o ON o.station_id = f.origin_id
JOIN {station} d ON d.station_id = f.destination_id
WHERE ST_DWithin(o.geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography, 400)
  AND ST_DWithin(d.geom, ST_SetSRID(ST_MakePoint($4, $3), 4326)::geography, 400)
ORDER BY ST_Distance(o.geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography)
       + ST_Distance(d.geom, ST_SetSRID(ST_MakePoint($4, $3), 4326)::geography),
         f.train_type, f.cabin_class, f.ticket_type, f.fare_class
LIMIT 200
"""

NEAREST_TRA_SQL = """
SELECT station_id FROM tra_station
WHERE ST_DWithin(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography, 600)
ORDER BY ST_Distance(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography) LIMIT 1
"""
HAS_TRA_FARE_SQL = "SELECT 1 FROM tra_fare WHERE origin_id = $1 AND destination_id = $2 LIMIT 1"
FARE_TABLES = {"metro": ("metro_fare", "metro_station"), "lightrail": ("metro_fare", "metro_station"),
               "thsr": ("thsr_fare", "thsr_station"), "tra": ("tra_fare", "tra_station")}
TRA_KINDS = ("太魯閣", "普悠瑪", "自強", "莒光", "復興", "區間快", "區間", "普快")


async def ensure_tra_fares(start, end) -> None:
    """臺鐵票價表用到才向 TDX 查（每組起訖 1 次，存檔一個月，之後存在資料庫）。"""
    a, b = await db.fetch(NEAREST_TRA_SQL, *start), await db.fetch(NEAREST_TRA_SQL, *end)
    if not a or not b:
        return
    o, d = a[0]["station_id"], b[0]["station_id"]
    if o == d or not (SAFE_ID.match(o) and SAFE_ID.match(d)) or await db.fetch(HAS_TRA_FARE_SQL, o, d):
        return
    raw = await cached_get(f"v3/Rail/TRA/ODFare/{o}/to/{d}", 30 * DAY, error_ttl=600, persist=True)
    rows = catalog.parse_tra_fares(o, d, raw)
    if rows:
        async with db.transaction() as conn:
            await catalog.save(conn, "tra_fare", rows)


async def fare_rows(leg: dict) -> list[dict]:
    """這一段的所有票種（同一組起訖站）。"""
    tables = FARE_TABLES.get(leg.get("mode"))
    start, end = _pt(leg["from"]), _pt(leg["to"])
    if not tables or not start or not end or not db.ready:
        return []
    if leg["mode"] == "tra":
        await ensure_tra_fares(start, end)
    rows = await db.fetch(FARE_LIST_SQL.format(fare=tables[0], station=tables[1]), *start, *end) or []
    if not rows:
        return []
    pair = (rows[0]["origin_id"], rows[0]["destination_id"])
    return [dict(r) for r in rows if (r["origin_id"], r["destination_id"]) == pair]


def leg_train_type(leg: dict) -> str | None:
    text = f"{leg.get('line', '')}{leg.get('name', '')}"
    return next((k for k in TRA_KINDS if k in text), None)


def pick_fare(rows: list[dict], leg: dict) -> int | None:
    """行程上顯示的那一個價格：全票、單程票（或電子票證）、標準車廂；臺鐵挑同車種的。"""
    base = [r for r in rows if r["fare_class"] == 1 and r["ticket_type"] in (1, 3) and r["cabin_class"] in (0, 1)] or rows
    if not base:
        return None
    if leg.get("mode") == "tra":
        kind = leg_train_type(leg)
        same = [r for r in base if kind and r["train_type"] and (kind in r["train_type"] or r["train_type"] in kind)]
        if same:
            return min(r["price"] for r in same)
        prices = [r["price"] for r in base]
        return min(prices) if kind and "區間" in kind else max(prices)
    single = [r for r in base if r["ticket_type"] == 1] or base
    return min(r["price"] for r in single)


def fare_options(rows: list[dict], leg: dict) -> list[dict]:
    """給前端「其他票種」清單：只列單程票和電子票證，臺鐵只列這一段的車種（認不出車種就全列）。"""
    kind = leg_train_type(leg) if leg.get("mode") == "tra" else None
    out, seen = [], set()
    for r in rows:
        if r["ticket_type"] not in (1, 3):
            continue
        if kind and r["train_type"] and not (kind in r["train_type"] or r["train_type"] in kind):
            continue
        label = catalog.fare_label(r)
        if label in seen:
            continue
        seen.add(label)
        out.append({"label": label, "price": r["price"]})
    return out[:24]


async def fill_fares(journeys: list[dict]) -> None:
    """路線規劃沒給票價的段落，用資料庫的票價表補上。"""
    if not db.ready:
        return
    for j in journeys:
        changed = False
        for leg in j["legs"]:
            if leg.get("fare") is not None or leg["mode"] not in FARE_TABLES:
                continue
            try:
                price = pick_fare(await fare_rows(leg), leg)
            except Exception:  # noqa: BLE001
                price = None
            if price is not None:
                leg["fare"], leg["fare_source"] = price, "db"
                changed = True
        if changed:
            rides = [l for l in j["legs"] if l["mode"] not in ("walk", "wait", "bike")]
            known = [l["fare"] for l in rides if l.get("fare") is not None]
            if j.get("fare") is None or j.get("fare_partial"):
                j["fare"] = round(sum(known)) if known else None
                j["fare_partial"] = len(known) < len(rides)


async def journey_live(legs: list[dict]) -> dict:
    """POST /api/journeys/live 用：每一段的即時資訊、票種清單，以及行程會搭到的系統有沒有營運異常。"""
    live = await legs_live(legs)

    async def fares(leg):
        try:
            return fare_options(await fare_rows(leg), leg) if leg.get("mode") in FARE_TABLES else []
        except Exception:  # noqa: BLE001
            return []

    for i, options in enumerate(await asyncio.gather(*(fares(l) for l in legs))):
        if options:
            if live[i] is None:
                live[i] = {"text": "", "state": "info"}
            live[i]["fares"] = options
    return {"legs": live, "alerts": await alerts.for_legs(legs)}
