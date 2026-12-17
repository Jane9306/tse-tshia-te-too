"""雙北公車開放資料：臺北市、新北市政府放在 Azure 上的公車動態檔案（不用金鑰、不算 TDX 每分鐘 5 次的額度）。

檔案都是 gzip 壓縮的 JSON，每個檔案是「整個縣市」的資料，一次下載就有全部：
  GetEstimateTime.gz 每一站的預估到站（秒）   GetBusData.gz  每台公車的 GPS 位置
  GetBusEvent.gz     每台公車在哪一站        GetStop.gz     站牌（屬於哪條路線、去返程、站序）
  GetRoute.gz        路線名稱、起訖站
說明文件：臺北市 Data.Taipei 平台 API 說明文件（臺北市公共運輸處）。

TDX 的雙北公車資料就是從這裡來的，所以站牌、路線代碼應該一樣（TDX 前面多了 TPE、NWT）。
第一次下載時會拿資料庫裡的站名比對；對不起來就停用，全部改回 TDX。
"""
from __future__ import annotations

import asyncio
import gzip
import json
import logging
import re
import time

import httpx

from . import config, history
from .cache import cache
from .db import db
from .errors import SourceError
from .geo import collection, point_feature

log = logging.getLogger(__name__)

BASE = "https://tcgbusfs.blob.core.windows.net"
CITIES = {"Taipei": ("blobbus", "TPE"), "NewTaipei": ("ntpcbus", "NWT")}
STATIC_TTL = 6 * 3600  # 站牌、路線半天內不太會變
LIVE_TTL = 25          # 檔案大約每 20～60 秒更新一次
STATUS_OF = {-1: 1, -2: 2, -3: 3, -4: 4}  # 開放資料的特殊值 → TDX 的 StopStatus（1 尚未發車、2 交管不停靠、3 末班駛離、4 今日未營運）

_http: httpx.AsyncClient | None = None
_state: dict[str, dict] = {}  # 每個縣市：{"ok": True/False/None, "checked": 比對了幾站, "rate": 一致比例, "error": ...}


def enabled(city: str | None) -> bool:
    return bool(config.CITY_BUS_OPEN and city in CITIES and _state.get(city, {}).get("ok") is not False)


def status() -> dict:
    return {city: {"enabled": enabled(city), **_state.get(city, {})} for city in CITIES} if config.CITY_BUS_OPEN else {}


# ---------- 下載、解壓縮 ----------

def decode(raw: bytes) -> list[dict]:
    """gzip（或已經解開的）JSON → 資料列。外層通常是 {"EssentialInfo": …, "BusInfo": [...]}。"""
    if raw[:2] == b"\x1f\x8b":
        raw = gzip.decompress(raw)
    data = json.loads(raw.decode("utf-8-sig"))
    if isinstance(data, list):
        return data
    if isinstance(data, dict):
        if isinstance(data.get("BusInfo"), list):
            return data["BusInfo"]
        for v in data.values():
            if isinstance(v, list):
                return v
    raise SourceError("看不懂公車開放資料的格式")


async def _download(url: str) -> bytes:
    global _http
    if _http is None:
        _http = httpx.AsyncClient(timeout=30.0, follow_redirects=True, headers={"User-Agent": "taiwan-transit-map/0.2"})
    try:
        resp = await _http.get(url)
    except Exception as err:  # noqa: BLE001
        raise SourceError(f"連不上公車開放資料：{err}") from err
    if resp.status_code >= 400:
        raise SourceError(f"公車開放資料回應 HTTP {resp.status_code}：{url}")
    return resp.content


async def close() -> None:
    global _http
    if _http is not None:
        await _http.aclose()
        _http = None


async def download(city: str, name: str, transform=None):
    """下載一個檔案、解壓縮；transform 可以順便把資料整理成比較省記憶體的格式（在背景執行緒做）。"""
    container, _ = CITIES[city]
    raw = await _download(f"{BASE}/{container}/Get{name}.gz")
    return await asyncio.to_thread(lambda: transform(decode(raw)) if transform else decode(raw))


async def dataset(city: str, name: str, ttl: float, transform=None):
    """動態資料（預估到站、公車位置）：同一個縣市的檔案 ttl 秒內共用，過期時先給舊的、背景更新。"""
    return await cache.get_or_fetch(f"open-bus:{city}:{name}", ttl, lambda: download(city, name, transform),
                                    error_ttl=120, background=True, max_stale=max(ttl * 4, 120))


# ---------- 站牌、路線（靜態） ----------

def _int(v) -> int | None:
    try:
        return int(str(v).strip())
    except (TypeError, ValueError):
        return None


def _float(v) -> float | None:
    try:
        x = float(str(v).strip())
    except (TypeError, ValueError):
        return None
    return x if x == x else None


def build_network(stops_raw: list[dict], routes_raw: list[dict], prefix: str) -> dict:
    """站牌、路線整理成查表用的格式。開放資料的站牌是「某條路線、某個方向的第幾站」，所以站牌代碼就帶有路線和方向。"""
    routes, path = {}, {}
    for r in routes_raw:
        rid = _int(r.get("Id"))
        if rid is None:
            continue
        routes[rid] = {"name": str(r.get("nameZh") or "").strip(), "from": r.get("departureZh"), "to": r.get("destinationZh")}
        pa = _int(r.get("pathAttributeId"))
        if pa is not None:
            path.setdefault(pa, rid)  # 公車 GPS 資料的 RouteID 是附屬路線代碼，用這個對回主路線
    stops, route_stops, by_name = {}, {}, {}
    for s in stops_raw:
        sid, rid = _int(s.get("Id")), _int(s.get("routeId"))
        if sid is None or rid is None:
            continue
        go = _int(s.get("goBack"))
        stops[sid] = {"route": rid, "dir": go if go in (0, 1) else 0, "seq": _int(s.get("seqNo")) or 0,
                      "name": str(s.get("nameZh") or "").strip(),
                      "lon": _float(s.get("showLon") or s.get("longitude")), "lat": _float(s.get("showLat") or s.get("latitude"))}
        route_stops.setdefault((rid, stops[sid]["dir"]), []).append(sid)
    for key, ids in route_stops.items():
        ids.sort(key=lambda i: stops[i]["seq"])
    for rid, r in routes.items():
        if r["name"]:
            by_name.setdefault(r["name"], []).append(rid)
    return {"prefix": prefix, "routes": routes, "path": path, "stops": stops, "route_stops": route_stops, "by_name": by_name}


async def network(city: str) -> dict:
    _, prefix = CITIES[city]

    async def fetch():
        stops_raw, routes_raw = await asyncio.gather(download(city, "Stop"), download(city, "Route"))
        net = await asyncio.to_thread(build_network, stops_raw, routes_raw, prefix)
        await verify(city, net)
        return net

    return await cache.get_or_fetch(f"open-bus:{city}:network", STATIC_TTL, fetch, error_ttl=300, background=True,
                                    max_stale=2 * 86400)


def _norm(name: str | None) -> str:
    return re.sub(r"[\s()（）【】\[\]．.·・-]", "", str(name or ""))


def id_match_rate(net: dict, db_rows: list[dict]) -> tuple[int, float]:
    """資料庫（TDX）的站牌名稱跟開放資料同一個代碼的站名一不一樣：(比對了幾站, 一樣的比例)。"""
    prefix, checked, same = net["prefix"], 0, 0
    for r in db_rows:
        sid = str(r["stop_id"])
        if not sid.startswith(prefix):
            continue
        s = net["stops"].get(_int(sid[len(prefix):]))
        if not s:
            continue
        checked += 1
        same += _norm(s["name"]) == _norm(r["name_zh"])
    return checked, (same / checked if checked else 0.0)


VERIFY_SQL = "SELECT stop_id, name_zh FROM bus_stop WHERE city = $1 ORDER BY stop_id LIMIT 3000"


async def verify(city: str, net: dict) -> None:
    state = _state.setdefault(city, {"ok": None})
    rows = await db.fetch(VERIFY_SQL, city) if db.ready else None
    if not rows:
        state.update(ok=None, note="資料庫還沒建好，先不比對")
        return
    checked, rate = id_match_rate(net, rows)
    state.update(checked=checked, rate=round(rate, 3))
    if checked >= 30 and rate < 0.8:
        state.update(ok=False, note="站牌代碼和 TDX 對不起來，改用 TDX")
        log.warning("%s 公車開放資料的站牌代碼和 TDX 不一致（%d 站只有 %.0f%% 相同），改用 TDX", city, checked, rate * 100)
    else:
        state.update(ok=True if checked >= 30 else None, note=None)


# ---------- 預估到站 ----------

def compact_eta(raw: list[dict]) -> dict[int, tuple[int | None, int | None]]:
    """預估到站整理成 {站牌代碼: (路線代碼, 秒)}：開放資料的站牌代碼本身就分路線、分方向，所以一站一筆。"""
    out = {}
    for r in raw:
        sid = _int(r.get("StopID"))
        if sid is not None:
            out[sid] = (_int(r.get("RouteID")), _int(r.get("EstimateTime")))
    return out


def eta_rows(net: dict, eta: dict, want_stops: set[int] | None = None,
             want_routes: set[int] | None = None, updated: str | None = None) -> list[dict]:
    """開放資料的預估到站 → 跟 boards.parse_eta 一樣的格式（後面的看板、時刻表程式都不用改）。
    eta 是 compact_eta 的結果。"""
    prefix, out = net["prefix"], []
    if want_stops is not None:
        ids = want_stops
    elif want_routes is not None:
        ids = [i for rid in want_routes for d in (0, 1) for i in net["route_stops"].get((rid, d), [])]
    else:
        ids = eta.keys()
    for sid in ids:
        if sid not in eta:
            continue
        rid, sec = eta[sid]
        s = net["stops"].get(sid)
        if not s:
            continue
        rid = rid if rid is not None else s["route"]
        if want_routes is not None and rid not in want_routes:
            continue
        route = net["routes"].get(rid, {})
        status = 0 if sec is not None and sec >= 0 else STATUS_OF.get(sec, None)
        out.append({"route_id": f"{prefix}{rid}", "route": route.get("name") or "", "stop_id": f"{prefix}{sid}",
                    "stop": s["name"], "direction": s["dir"], "seconds": sec if status == 0 else None,
                    "sequence": s["seq"], "status": status, "next_time": None, "updated": updated, "plate": None,
                    "source": "open"})
    return out


def _ids(uids: list[str], prefix: str) -> set[int]:
    return {i for i in (_int(u[len(prefix):]) for u in uids if u.startswith(prefix)) if i is not None}


async def stop_eta(city: str, stop_uids: list[str]) -> list[dict] | None:
    """好幾個站牌的預估到站；開放資料裡找不到這些站牌（或下載失敗）就回傳 None，讓呼叫的人改問 TDX。"""
    if not enabled(city):
        return None
    try:
        net = await network(city)
        if not enabled(city):
            return None
        want = _ids(stop_uids, net["prefix"])
        if not want or not any(i in net["stops"] for i in want):
            return None
        eta = await dataset(city, "EstimateTime", LIVE_TTL, compact_eta)
    except SourceError as err:
        _state.setdefault(city, {})["error"] = str(err)
        return None
    return eta_rows(net, eta, want_stops=want, updated=_now_text())


def _now_text() -> str:
    return time.strftime("%Y-%m-%dT%H:%M:%S+08:00", time.gmtime(time.time() + 8 * 3600))


# ---------- 公車位置 ----------

def positions(net: dict, bus_raw: list[dict]) -> tuple[list[dict], list[dict]]:
    """開放資料的公車 GPS → (地圖用的點, 存資料庫用的紀錄)，格式跟 transit.bus_positions 的 TDX 版一樣。"""
    prefix = net["prefix"]
    latest: dict[str, tuple[str, dict]] = {}
    records = []
    for b in bus_raw:
        plate = str(b.get("BusID") or "").strip()
        lon, lat = _float(b.get("Longitude")), _float(b.get("Latitude"))
        if not plate or not lon or not lat:
            continue
        if str(b.get("BusStatus")) == "99" or str(b.get("DutyStatus")) == "2":
            continue  # 非營運、已經收班
        sub = _int(b.get("RouteID"))
        rid = net["path"].get(sub, sub if sub in net["routes"] else None)
        route = net["routes"].get(rid, {}) if rid is not None else {}
        go = _int(b.get("GoBack"))
        direction = go if go in (0, 1) else None
        when = str(b.get("DataTime") or "").replace("/", "-").strip()
        speed, azimuth = _float(b.get("Speed")), _float(b.get("Azimuth"))
        route_id = f"{prefix}{rid}" if rid is not None else None
        records.append({"plate": plate, "time": when, "route_id": route_id, "direction": direction,
                        "speed": speed, "azimuth": azimuth, "lon": lon, "lat": lat})
        if plate in latest and latest[plate][0] >= when:
            continue
        latest[plate] = (when, point_feature(lon, lat, {
            "plate": plate, "route": route.get("name") or "", "route_id": route_id, "direction": direction,
            "speed": speed, "azimuth": azimuth, "time": when, "source": "open"}))
    return [f for _, f in latest.values()], records


async def bus_positions(city: str) -> dict | None:
    """整個縣市的公車位置；不能用時回傳 None（改問 TDX）。"""
    if not enabled(city):
        return None

    async def fetch():
        net = await network(city)
        raw = await dataset(city, "BusData", 20)
        features, records = positions(net, raw)
        history.save_bus(city, records)
        return collection(features)

    try:
        result = await cache.get_or_fetch(f"open-bus:{city}:positions", 20, fetch, error_ttl=120, background=True)
    except SourceError as err:
        _state.setdefault(city, {})["error"] = str(err)
        return None
    return result if enabled(city) else None


# ---------- 整條路線（公車路線動態頁） ----------

def bus_at_stops(net: dict, events_raw: list[dict], rid: int) -> dict[int, dict[str, list[str]]]:
    """每台車在哪一站：{方向: {站牌 UID: [車牌]}}。已經離站的車畫在下一站前面（跟 TDX 版一樣：畫在「下一站」）。"""
    prefix = net["prefix"]
    out: dict[int, dict[str, list[str]]] = {}
    for e in events_raw:
        sub = _int(e.get("RouteID"))
        if net["path"].get(sub, sub) != rid:
            continue
        sid = _int(e.get("StopID"))
        s = net["stops"].get(sid)
        plate = str(e.get("BusID") or "").strip()
        if not s or not plate or s["route"] != rid:
            continue
        order = net["route_stops"].get((rid, s["dir"]), [])
        target = sid
        if str(e.get("CarOnStop")) == "0" and sid in order:  # 已經離站：下一站
            k = order.index(sid)
            target = order[k + 1] if k + 1 < len(order) else sid
        out.setdefault(s["dir"], {}).setdefault(f"{prefix}{target}", []).append(plate)
    return out


def pick_route(net: dict, route_name: str, near: tuple[float, float] | None) -> int | None:
    ids = net["by_name"].get(route_name.strip()) or []
    if not ids:
        return None
    if len(ids) == 1 or not near:
        return max(ids, key=lambda rid: sum(len(net["route_stops"].get((rid, d), [])) for d in (0, 1)))

    def gap(rid):
        pts = [net["stops"][i] for d in (0, 1) for i in net["route_stops"].get((rid, d), [])]
        return min(((p["lat"] - near[0]) ** 2 + (p["lon"] - near[1]) ** 2 for p in pts if p["lat"] and p["lon"]),
                   default=float("inf"))

    return min(ids, key=gap)


async def route_rows(city: str, route_name: str, route_uid: str | None, near) -> tuple[str, list[dict], dict] | None:
    """一條路線所有站的預估到站 + 每台車的位置；找不到就回傳 None（改問 TDX）。"""
    if not enabled(city):
        return None
    try:
        net = await network(city)
        rid = None
        if route_uid and route_uid.startswith(net["prefix"]):
            rid = _int(route_uid[len(net["prefix"]):])
            rid = rid if rid in net["routes"] else None
        rid = rid or pick_route(net, route_name, near)
        if rid is None or not enabled(city):
            return None
        eta, events = await asyncio.gather(dataset(city, "EstimateTime", LIVE_TTL, compact_eta),
                                           dataset(city, "BusEvent", LIVE_TTL))
    except SourceError as err:
        _state.setdefault(city, {})["error"] = str(err)
        return None
    rows = eta_rows(net, eta, want_routes={rid}, updated=_now_text())
    have = {r["stop_id"] for r in rows}
    for d in (0, 1):  # 預估到站裡沒列出的站也要顯示（沒有資料）
        for sid in net["route_stops"].get((rid, d), []):
            uid = f"{net['prefix']}{sid}"
            if uid not in have:
                s = net["stops"][sid]
                rows.append({"route_id": f"{net['prefix']}{rid}", "route": net["routes"][rid]["name"], "stop_id": uid,
                             "stop": s["name"], "direction": d, "seconds": None, "sequence": s["seq"], "status": None,
                             "next_time": None, "updated": None, "plate": None, "source": "open"})
    return f"{net['prefix']}{rid}", rows, bus_at_stops(net, events, rid)
