"""跨運具路線規劃：呼叫 TDX「公共運輸旅運規劃」API，整理成前端好用的行程格式。

TDX 旅運規劃涵蓋公車、台鐵、高鐵、捷運、輕軌、纜車、渡輪和公共自行車，
官方文件寫明呼叫次數和流量都不計入會員額度。

TDX 回傳的格式（2026-12 實際回應確認過）：
  {result: "success", data: {routes: [...]}}
  routes[]                      一個方案：start_time、end_time、travel_time（秒）、transfers、total_price
    sections[]                  一段：走路（pedestrian）、搭車（transit）、等車（waiting）
      departure / arrival       {time（台北時間，沒有時區）, place: {name, type, location: {lat, lng}}}
      transport                 {mode: "Bus", category, name, shortName, longName, headsign, number, route_color, fare}
      agency                    {agency_id, name（客運業者）, website, phone}
      intermediateStops[]       沿途各站 {departure: {time, place}}：沒有路線形狀，就用這些站連成線
      travelSummary             {duration（秒）, length（公尺）}

我們整理成：
  {journeys: [{depart, arrive, duration, transfers, walk_m, fare, modes, legs: [...]}]}
TDX 的格式如果跟這裡假設的不一樣，打開 /api/journeys/raw 看原始回應，再修改這個檔案的 parse_* 函式。
"""
from __future__ import annotations

import asyncio
import hashlib
import re
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from . import config
from .errors import SourceError
from .polyline import decode_any
from .tdx import tdx

TAIPEI = ZoneInfo("Asia/Taipei")

# 捷運、輕軌路線名稱 → 官方路線色（TDX 沒給顏色時使用）
LINE_COLORS = {
    "板南": "#0070BD", "文湖": "#C48C31", "淡水信義": "#E3002C", "信義": "#E3002C", "淡水": "#E3002C",
    "松山新店": "#008659", "新店": "#008659", "松山": "#008659", "中和新蘆": "#F8B61C", "環狀": "#FFDB00",
    "淡海": "#E54C3C", "安坑": "#C3B091", "機場": "#8246AF", "綠線": "#8EC31F", "紅線": "#E20B65",
    "橘線": "#FAA73F", "環狀輕軌": "#7CBD52", "輕軌": "#7CBD52", "貓空纜車": "#77BC1F",
}

# 運具判斷用的關鍵字（依序比對，先比對到的算數）
MODE_RULES = [
    ("thsr", ("高鐵", "highspeed", "thsr", "high_speed")),
    ("lightrail", ("輕軌", "lightrail", "light_rail", "tram")),
    ("metro", ("捷運", "subway", "metro", "mrt", "monorail", "citytrain")),
    ("cable", ("纜車", "aerial", "gondola", "cable", "inclined")),
    ("ferry", ("渡輪", "客輪", "交通船", "ferry", "boat")),
    ("bike", ("youbike", "自行車", "單車", "bicycle", "bike", "微笑單車")),
    ("bus", ("公車", "客運", "巴士", "bus", "coach")),
    ("tra", ("臺鐵", "台鐵", "自強", "莒光", "區間", "普悠瑪", "太魯閣", "復興", "intercity", "regionaltrain",
             "interregional", "train", "rail")),
]


# ---------- 小工具 ----------

def _get(obj, *keys, default=None):
    """依序找第一個存在的欄位，例如 _get(section, "travelSummary", "summary")。"""
    if not isinstance(obj, dict):
        return default
    for key in keys:
        if key in obj and obj[key] not in (None, ""):
            return obj[key]
    return default


def parse_time(text) -> datetime | None:
    """'2026-12-03T13:05:00' 這種沒有時區的時間，當成台北時間。"""
    if not text or not isinstance(text, str):
        return None
    try:
        moment = datetime.fromisoformat(text.replace("Z", "+00:00"))
    except ValueError:
        return None
    return moment.replace(tzinfo=TAIPEI) if moment.tzinfo is None else moment.astimezone(TAIPEI)


def _iso(moment: datetime | None) -> str | None:
    return moment.isoformat(timespec="seconds") if moment else None


def _place(end: dict) -> dict:
    place = _get(end, "place", default={}) or {}
    loc = _get(place, "location", "originalLocation", default={}) or {}
    lat = _get(loc, "lat", "Lat", default=_get(place, "lat"))
    lon = _get(loc, "lng", "lon", "Lng", "Lon", default=_get(place, "lng", "lon"))
    name = _get(place, "name", "Name", default="")
    if isinstance(name, dict):  # {"Zh_tw": ...}
        name = name.get("Zh_tw") or name.get("En") or ""
    try:
        lat, lon = float(lat), float(lon)
    except (TypeError, ValueError):
        lat = lon = None
    return {"name": str(name or "").strip(), "lat": lat, "lon": lon}


MODE_TOKENS = {"tra": "tra", "thsr": "thsr", "hsr": "thsr", "lrt": "lightrail", "mrt": "metro"}


def _match(text: str) -> str | None:
    for mode, words in MODE_RULES:
        if any(w.lower() in text for w in words):
            return mode
    return None


def classify(section_type: str, transport: dict, agency: str) -> str:
    """判斷這一段是哪種運具：walk、bike、bus、metro、lightrail、tra、thsr、ferry、cable、transit（不確定）。
    先看 TDX 的 mode／category／type 欄位；看不出來才看路線名稱和業者
    （公車路線名稱常有「捷運○○站」，只看名稱會誤判成捷運）。"""
    t = (section_type or "").lower()
    if t in ("pedestrian", "walk", "walking"):
        return "walk"
    if t in ("bicycle", "bike", "cycling"):
        return "bike"
    primary = " ".join(str(x) for x in (transport.get("mode"), transport.get("category"), transport.get("type")) if x).lower()
    for token in re.split(r"[^a-z]+", primary):
        if token in MODE_TOKENS:
            return MODE_TOKENS[token]
    found = _match(primary) if primary else None
    if found:
        return found
    text = " ".join(str(x) for x in (
        transport.get("mode"), transport.get("category"), transport.get("name"),
        transport.get("shortName"), transport.get("longName"), agency,
    ) if x).lower()
    found = _match(text)
    if found:
        return found
    if t == "transit":
        return "transit"
    return "walk" if not transport else "transit"


def line_color(mode: str, transport: dict, line: str) -> str | None:
    if mode == "bus":  # 公車一律用 App 的公車色（洋紅），不用 TDX 給的路線色，免得跟捷運綠線混淆
        return None
    color = str(_get(transport, "color", "route_color", "Color", default="") or "").strip()
    if re.fullmatch(r"#?[0-9A-Fa-f]{6}", color):
        return "#" + color.lstrip("#").upper()
    if mode in ("metro", "lightrail", "cable"):
        for key, value in LINE_COLORS.items():
            if key in line:
                return value
    return None


def _fare_value(obj) -> float | None:
    """從各種可能的票價欄位取出金額（新台幣）。"""
    if obj is None:
        return None
    if isinstance(obj, (int, float)):
        return float(obj)
    if isinstance(obj, str):
        m = re.search(r"\d+(\.\d+)?", obj)
        return float(m.group()) if m else None
    if isinstance(obj, list):
        values = [v for v in (_fare_value(x) for x in obj) if v is not None]
        return sum(values) if values else None
    if isinstance(obj, dict):
        for key in ("price", "Price", "value", "Value", "amount", "Amount", "fare", "Fare", "total", "Total"):
            if key in obj:
                v = _fare_value(obj[key])
                if v is not None:
                    return v
    return None


def _section_fare(section: dict, transport: dict) -> float | None:
    """這一段的票價：TDX 放在 transport.fare；也看看 section 本身有沒有。"""
    value = _fare_value(_get(section, "fares", "fare", "Fares", "Fare", "price", "Price"))
    return value if value is not None else _fare_value(_get(transport, "fare", "fares", "price"))


def _stop_points(stops) -> list[tuple[float, float]]:
    """沿途各站的座標（intermediateStops[].departure.place.location）。"""
    points = []
    for stop in stops or []:
        if not isinstance(stop, dict):
            continue
        p = _place(_get(stop, "departure", "arrival", default={}) or {})
        if p["lat"] is not None and p["lon"] is not None:
            points.append((p["lon"], p["lat"]))
    return points


def _via(stops, first: str, last: str) -> list[dict]:
    """沿途停靠站（不含上下車站）：[{name, time}]。TDX 有時會把上車站也放進 intermediateStops，要去掉。"""
    out = []
    for stop in stops or []:
        if not isinstance(stop, dict):
            continue
        end = _get(stop, "departure", "arrival", default={}) or {}
        name = _place(end)["name"]
        if name:
            out.append({"name": name, "time": _iso(parse_time(_get(end, "time")))})
    if out and out[0]["name"] == first:
        out = out[1:]
    if out and out[-1]["name"] == last:
        out = out[:-1]
    return out


TRAIN_NO = re.compile(r"(?<!\d)(\d{1,4})(?!\d)")


# ---------- 整理 TDX 回應（純計算，方便測試） ----------

def parse_routes(raw) -> list:
    if isinstance(raw, dict):
        data = raw.get("data", raw)
        if isinstance(data, dict):
            routes = _get(data, "routes", "Routes", default=[])
            return routes if isinstance(routes, list) else []
        if isinstance(data, list):
            return data
    return raw if isinstance(raw, list) else []


def parse_leg(section: dict) -> dict | None:
    dep, arr = _get(section, "departure", default={}) or {}, _get(section, "arrival", default={}) or {}
    transport = _get(section, "transport", default={}) or {}
    agency = _get(_get(section, "agency", default={}) or {}, "name", default="") or ""
    kind = str(_get(section, "type", default="") or "").lower()
    if kind in ("waiting", "wait", "transfer_wait"):
        mode = "wait"
    else:
        mode = classify(kind, transport, agency)
    t0, t1 = parse_time(_get(dep, "time")), parse_time(_get(arr, "time"))
    summary = _get(section, "travelSummary", "summary", default={}) or {}
    duration = None
    if t0 and t1:
        duration = int((t1 - t0).total_seconds())
    elif _get(summary, "duration") is not None:
        duration = int(float(summary["duration"]))
    distance = _get(summary, "length", "distance")
    a, b = _place(dep), _place(arr)

    line = str(_get(transport, "shortName", "name", "longName", default="") or "").strip()
    full_name = str(_get(transport, "name", "longName", default=line) or "").strip()
    stops = _get(section, "intermediateStops", "stops", default=None)
    geometry = decode_any(_get(section, "polyline", "geometry", "shape"))
    if not geometry and None not in (a["lon"], a["lat"], b["lon"], b["lat"]):
        # 沒有路線形狀：用上車站 → 沿途各站 → 下車站連成線（走路就畫直線）
        geometry = [(a["lon"], a["lat"]), *_stop_points(stops), (b["lon"], b["lat"])]

    leg = {
        "mode": mode,
        "line": line if mode not in ("walk", "wait") else "",
        "name": full_name if mode not in ("walk", "wait") else "",
        "headsign": str(_get(transport, "headsign", "Headsign", default="") or "").strip(),
        "operator": str(agency).strip(),
        "color": line_color(mode, transport, f"{line} {full_name}"),
        "from": {**a, "time": _iso(t0)},
        "to": {**b, "time": _iso(t1)},
        "duration": duration,
        "distance": round(float(distance)) if distance not in (None, "") else None,
        "stops": len(stops) + 1 if isinstance(stops, list) else None,
        "fare": _section_fare(section, transport),
        "geometry": [[round(x, 6), round(y, 6)] for x, y in geometry],
    }
    if mode not in ("walk", "wait"):
        leg["via"] = _via(stops if isinstance(stops, list) else [], a["name"], b["name"])
    if mode == "tra":
        number = str(_get(transport, "number", "trainNo", "TrainNo", default="") or "")
        m = TRAIN_NO.search(f"{number} {line} {full_name}")
        leg["train_no"] = m.group(1) if m else None
    return leg


QUIET_MODES = ("walk", "wait", "station")  # 不是「搭車」的段落
RAIL_MODES = ("metro", "lightrail", "tra", "thsr")


def mark_station_legs(legs: list[dict]) -> None:
    """TDX 會把「從車站出口走到月台」列成一段沒有路線名稱的大眾運輸（例如「公館站 出口2 → 公館」1 分鐘）。
    這種段落改成 station：下一段是軌道就叫「進站」，上一段是軌道就叫「出站」，不算一次搭車。"""
    for i, leg in enumerate(legs):
        if leg["mode"] != "transit" or leg["line"]:
            continue
        nxt = legs[i + 1]["mode"] if i + 1 < len(legs) else None
        prev = legs[i - 1]["mode"] if i > 0 else None
        leg["mode"] = "station"
        leg["name"] = "進站" if nxt in RAIL_MODES else "出站" if prev in RAIL_MODES else "站內步行"
        leg["fare"] = None
        leg.pop("via", None)


def parse_journey(route: dict, index: int) -> dict | None:
    sections = _get(route, "sections", "Sections", default=[])
    if isinstance(sections, dict):
        sections = [sections]
    legs = [leg for leg in (parse_leg(s) for s in sections if isinstance(s, dict)) if leg]
    if not legs:
        return None
    mark_station_legs(legs)
    depart = next((parse_time(l["from"]["time"]) for l in legs if l["from"]["time"]), None)
    arrive = next((parse_time(l["to"]["time"]) for l in reversed(legs) if l["to"]["time"]), None)
    duration = int((arrive - depart).total_seconds()) if depart and arrive else \
        _get(route, "travel_time", "duration", default=None) or sum(l["duration"] or 0 for l in legs)
    rides = [l for l in legs if l["mode"] not in QUIET_MODES]
    transit_rides = [l for l in rides if l["mode"] != "bike"]

    fare = _fare_value(_get(route, "fares", "fare", "Fares", "Fare", "price", "Price", "total_price"))
    fare_partial = False
    if fare is None:
        leg_fares = [l["fare"] for l in transit_rides]
        if any(f is not None for f in leg_fares):
            fare = sum(f for f in leg_fares if f is not None)
            fare_partial = any(f is None for f in leg_fares)

    key = "|".join(f"{l['mode']}:{l['line']}:{l['from']['time']}" for l in legs)
    return {
        "id": hashlib.sha1(key.encode()).hexdigest()[:12],
        "rank": index,
        "depart": _iso(depart),
        "arrive": _iso(arrive),
        "duration": int(duration) if duration is not None else None,
        "transfers": max(0, len(transit_rides) - 1),
        "walk_m": sum(l["distance"] or 0 for l in legs if l["mode"] == "walk"),
        "fare": round(fare) if fare is not None else None,
        "fare_partial": fare_partial,
        "modes": [l["mode"] for l in rides],
        "legs": legs,
    }


def parse_response(raw) -> list[dict]:
    journeys = [j for j in (parse_journey(r, i) for i, r in enumerate(parse_routes(raw)) if isinstance(r, dict)) if j]
    seen, unique = set(), []
    for j in journeys:  # 同一個方案有時會重複出現
        if j["id"] not in seen:
            seen.add(j["id"])
            unique.append(j)
    unique.sort(key=lambda j: (j["arrive"] or "", j["duration"] or 0))
    return unique


# ---------- 呼叫 TDX ----------

def request_params(origin, destination, when: datetime | None, arrive_by: bool, count: int,
                   now: datetime | None = None, opts: dict | None = None) -> dict:
    """組出 TDX 旅運規劃的查詢參數。出發時間太接近現在 TDX 會拒絕，所以至少往後推幾分鐘。"""
    now = now or datetime.now(TAIPEI)
    earliest = now + timedelta(minutes=config.MAAS_DEPART_MARGIN_MIN)
    moment = when or earliest
    if not arrive_by and moment < earliest:
        moment = earliest
    moment = moment.astimezone(TAIPEI)
    if moment.second or moment.microsecond:  # 進位到整分鐘
        moment = moment.replace(second=0, microsecond=0) + timedelta(minutes=1)
    params = {
        "origin": f"{origin[0]:.6f},{origin[1]:.6f}",
        "destination": f"{destination[0]:.6f},{destination[1]:.6f}",
        "gc": config.MAAS_GC,
        "top": str(count),
        "transit": (opts or {}).get("transit") or config.MAAS_TRANSIT,  # 必填：要搭哪些運具
        # 頭尾兩段：0 走路、3 公共自行車（YouBike）
        "first_mile_mode": "3" if (opts or {}).get("bike") else "0",
        "last_mile_mode": "3" if (opts or {}).get("bike") else "0",
        ("arrival" if arrive_by else "depart"): moment.strftime("%Y-%m-%dT%H:%M:%S"),
    }
    return params


# TDX 文件寫 top（方案數）最多 10，但實際上可能比較嚴格：被拒絕（代碼 40001）就自動改小再試，並記住可以用的上限
_top_cap = max(1, min(config.MAAS_TOP_MAX, 10))


async def fetch_raw(origin, destination, when=None, arrive_by=False, count=5, opts=None):
    global _top_cap
    tops = sorted({min(count, _top_cap), min(count, 5), min(count, 3)}, reverse=True)
    error = None
    for top in tops:
        params = request_params(origin, destination, when, arrive_by, top, opts=opts)
        try:
            raw = await tdx.request(config.MAAS_URL, params, high=True, count=False, label="旅運規劃")
        except SourceError as e:
            if "40001" not in str(e):
                raise
            error = e  # 參數被拒絕：方案數改小再試一次
            continue
        if error is not None:
            _top_cap = top
        return params, raw
    raise SourceError(f"TDX 路線規劃不接受這組查詢（代碼 40001）。送出的參數：{params}")


async def attach_realtime(journeys: list[dict]) -> None:
    """台鐵的段落：用台鐵即時動態補上誤點分鐘數（有對到車次才有）。"""
    if not any(l.get("train_no") for j in journeys for l in j["legs"]):
        return
    from . import rail  # 避免循環匯入
    try:
        live = await rail._live("tra")
    except Exception:  # noqa: BLE001 — 即時資料拿不到就算了
        return
    for j in journeys:
        for leg in j["legs"]:
            info = live.get(leg.get("train_no") or "")
            if info:
                leg["realtime"] = {"delay": round(info["delay"]), "station_id": info["station"],
                                   "status": info["status"]}


def drop_departed(journeys: list[dict], now: datetime, grace_min: int = 1) -> list[dict]:
    """TDX 有時會給「出發時間比現在還早」的方案（例如 10:48 查詢，卻要 10:43 出門），這種已經趕不上，拿掉。
    全部都趕不上時就不過濾，至少讓使用者看得到結果。"""
    limit = now - timedelta(minutes=grace_min)
    keep = [j for j in journeys if not j["depart"] or parse_time(j["depart"]) >= limit]
    return keep or journeys


def merge(*groups: list[dict]) -> list[dict]:
    """把幾次查詢的方案合在一起：同一個方案只留一個，依抵達時間排序。"""
    seen, out = set(), []
    for group in groups:
        for j in group:
            if j["id"] not in seen:
                seen.add(j["id"])
                out.append(j)
    out.sort(key=lambda j: (j["arrive"] or "", j["duration"] or 0))
    return out


def next_moment(journeys: list[dict], arrive_by: bool) -> datetime | None:
    """下一次要問 TDX 的時間：出發模式問「最晚那班出發後 1 分鐘」，抵達模式問「最早那班抵達前 1 分鐘」。"""
    if arrive_by:
        times = [parse_time(j["arrive"]) for j in journeys if j["arrive"]]
        return min(times) - timedelta(minutes=1) if times else None
    times = [parse_time(j["depart"]) for j in journeys if j["depart"]]
    return max(times) + timedelta(minutes=1) if times else None


def transfer_slack(journey: dict) -> float | None:
    """這個方案最緊的一次轉乘還有幾分鐘可以用（兩班車之間的時間扣掉走路）；不用轉乘就回傳 None。"""
    rides = [k for k, l in enumerate(journey["legs"]) if l["mode"] not in QUIET_MODES]
    slack = None
    for a, b in zip(rides, rides[1:]):
        t0, t1 = parse_time(journey["legs"][a]["to"]["time"]), parse_time(journey["legs"][b]["from"]["time"])
        if not t0 or not t1:
            continue
        walk = sum((l["duration"] or 0) for l in journey["legs"][a + 1:b] if l["mode"] in ("walk", "station"))
        gap = ((t1 - t0).total_seconds() - walk) / 60
        slack = gap if slack is None else min(slack, gap)
    return slack


async def plan(origin, destination, when=None, arrive_by=False, count=5,
               modes: str | None = None, bike: bool = False, min_transfer: int = 0) -> dict:
    """GET /api/journeys 用：回傳整理好的行程。
    TDX 一次給的方案有上限，不夠 count 個就接著問更晚（抵達模式是更早）的班次，最多問 MAAS_QUERIES 次。
    modes：只搭哪些運具（TDX 的 transit 代碼）；bike：頭尾兩段騎 YouBike；
    min_transfer：轉乘至少要留幾分鐘（TDX 沒有這個選項，我們自己把太趕的方案濾掉）。"""
    now = datetime.now(TAIPEI)
    warnings = []
    opts = {"transit": modes, "bike": bike}
    # Google 路線規劃（有金鑰才問）跟 TDX 同時進行，最後合在一起
    from . import google_routes  # 避免循環匯入
    google_task = asyncio.ensure_future(google_routes.plan(origin, destination, when, arrive_by, modes)) \
        if google_routes.enabled() else None
    try:
        try:
            params, raw = await fetch_raw(origin, destination, when, arrive_by, count, opts)
        except SourceError as e:
            if not bike or "40001" not in str(e):
                raise
            opts["bike"] = False  # TDX 不接受 YouBike 的頭尾段：改回走路再查一次
            warnings.append("TDX 這次不接受「頭尾段騎 YouBike」，改用步行規劃")
            params, raw = await fetch_raw(origin, destination, when, arrive_by, count, opts)
    except SourceError as e:
        if google_task is None:
            raise
        params, raw = {}, {}  # TDX 失敗但有 Google：先用 Google 的方案
        warnings.append(f"TDX：{e}")
    journeys = parse_response(raw)
    if not arrive_by:
        journeys = drop_departed(journeys, now)
    for _ in range(config.MAAS_QUERIES - 1):
        if not journeys or len(journeys) >= count:
            break
        moment = next_moment(journeys, arrive_by)
        if moment is None or (arrive_by and moment <= now):
            break
        try:
            _, more_raw = await fetch_raw(origin, destination, moment, arrive_by, count, opts)
        except SourceError:  # 加查的部分失敗就算了，先給已經有的
            break
        more = parse_response(more_raw)
        if not arrive_by:
            more = [j for j in more if j["depart"] and parse_time(j["depart"]) >= now]
        merged = merge(journeys, more)
        if len(merged) == len(journeys):  # 沒有新的方案，再問也一樣
            break
        journeys = merged
    for j in journeys:
        j.setdefault("source", "tdx")
    if google_task is not None:
        try:
            g = await asyncio.wait_for(google_task, 25)
            if not arrive_by:
                g = [j for j in g if j["depart"] and parse_time(j["depart"]) >= now - timedelta(minutes=1)]
            journeys = merge(journeys, g)
        except Exception as e:  # noqa: BLE001 — Google 失敗不影響 TDX 的方案
            warnings.append(str(e) if isinstance(e, SourceError) else "Google 路線規劃暫時沒有回應")
    # TDX 只給公車（或全部都沒有軌道運具）時，自己組出「走路／騎 YouBike 到車站 → 捷運、臺鐵…」的方案
    composed = []
    if not arrive_by:
        from . import multimodal  # 避免循環匯入
        try:
            composed = await multimodal.add(origin, destination, when, opts, journeys, now)
        except Exception:  # noqa: BLE001 — 組合失敗不影響 TDX 原本的方案
            composed = []
        if composed:
            journeys = merge(journeys, composed)
    if min_transfer > 0 and journeys:
        roomy = [j for j in journeys if (transfer_slack(j) is None or transfer_slack(j) >= min_transfer)]
        if roomy:
            journeys = roomy
        else:
            warnings.append(f"沒有轉乘時間都在 {min_transfer} 分鐘以上的方案，先列出全部")
    # 出發模式留最早的幾個；抵達模式留最接近指定抵達時間（最晚抵達）的幾個
    if arrive_by:
        journeys = journeys[-count:]
    else:
        head = journeys[:count]
        # 自己組的多運具方案通常比較晚到，至少保留兩個，不要被裁掉
        keep = [j for j in journeys[count:] if j.get("labels")][:2]
        if keep:
            head = merge(head[:count - len(keep)], keep)
        journeys = head
    await attach_realtime(journeys)
    if not journeys:
        message = _get(raw, "message", "Message") if isinstance(raw, dict) else None
        if message:
            warnings.append(str(message))
    return {"journeys": journeys, "query": params, "warnings": warnings,
            "generated": datetime.now(TAIPEI).isoformat(timespec="seconds")}


def check_point(lat: float, lon: float, label: str) -> tuple[float, float]:
    if not (20.5 <= lat <= 27.0 and 117.5 <= lon <= 123.5):
        raise SourceError(f"{label}不在台灣範圍內")
    return lat, lon
