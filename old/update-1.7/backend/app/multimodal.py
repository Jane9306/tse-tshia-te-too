"""多運具組合（自行開發）：TDX 旅運規劃常常只給公車方案（例如走 2 公里去搭公車），
但實際上很多人會先騎 YouBike 到捷運站、搭捷運、再轉公車。

做法（「軌道車站錨點」）：
1. 找出發地附近 3.5 公里內的軌道車站（捷運、輕軌、臺鐵、高鐵），最多兩站。
2. 決定怎麼到車站：700 公尺內走路；更遠的話，出發地和車站附近都有 YouBike 站就騎車，否則 1.5 公里內走路。
3. 請 TDX 規劃「車站 → 目的地」（時間是到站之後），只留有搭軌道運具的方案。
4. 把「到車站」這幾段接在前面，算出整趟的出發時間、總時間、轉乘次數。

只有在 TDX 自己給的方案都沒有軌道運具時才做（每多一站就多呼叫一次 TDX）。
"""
from __future__ import annotations

import hashlib
from datetime import datetime, timedelta

from . import maas, places
from .db import db
from .errors import SourceError

RAIL_KINDS = ["metro", "lightrail", "tra", "thsr"]
WALK_MPS, BIKE_MPS, DETOUR = 1.2, 4.0, 1.3  # 走路、騎車速度（公尺/秒）；路不是直的，距離乘 1.3
RENT_S, RETURN_S, ENTER_S = 90, 60, 120      # 借車、還車、進站到月台各要幾秒
MAX_WALK_M, MAX_BIKE_WALK_M, MAX_ANCHOR_M = 700, 1500, 3500
BIKE_NEAR_ORIGIN_M, BIKE_NEAR_STATION_M = 450, 350


def has_rail(journey: dict) -> bool:
    return any(l["mode"] in RAIL_KINDS for l in journey["legs"])


def _dist(a: dict, b: dict) -> float:
    return places.distance_m(a["lat"], a["lon"], b["lat"], b["lon"])


def access_steps(origin: dict, station: dict, bike_o: dict | None, bike_s: dict | None) -> list[tuple] | None:
    """怎麼到車站：[(運具, 起點, 終點, 秒數, 公尺)]；太遠又沒有 YouBike 就回傳 None。"""
    d = _dist(origin, station) * DETOUR
    if d <= MAX_WALK_M:
        return [("walk", origin, station, d / WALK_MPS, d)]
    if bike_o and bike_s and bike_o["id"] != bike_s["id"]:
        w1 = _dist(origin, bike_o) * DETOUR
        ride = _dist(bike_o, bike_s) * DETOUR
        w2 = _dist(bike_s, station) * DETOUR
        if ride > 300:  # 騎不到 300 公尺就不值得借車
            return [("walk", origin, bike_o, w1 / WALK_MPS, w1),
                    ("bike", bike_o, bike_s, RENT_S + ride / BIKE_MPS + RETURN_S, ride),
                    ("walk", bike_s, station, w2 / WALK_MPS, w2)]
    if d <= MAX_BIKE_WALK_M:
        return [("walk", origin, station, d / WALK_MPS, d)]
    return None


def _leg(mode: str, a: dict, b: dict, t0: datetime, seconds: float, meters: float) -> dict:
    t1 = t0 + timedelta(seconds=round(seconds))
    end = lambda p, t: {"name": p.get("name") or "", "lat": round(p["lat"], 6), "lon": round(p["lon"], 6), "time": maas._iso(t)}
    return {"mode": mode, "line": "", "name": "YouBike" if mode == "bike" else "", "headsign": "",
            "operator": "YouBike" if mode == "bike" else "", "color": None,
            "from": end(a, t0), "to": end(b, t1), "duration": int(round(seconds)), "distance": round(meters),
            "stops": None, "fare": None, "geometry": [[round(a["lon"], 6), round(a["lat"], 6)], [round(b["lon"], 6), round(b["lat"], 6)]]}


def compose(steps: list[tuple], journey: dict, label: str) -> dict:
    """「到車站」幾段 + TDX 的「車站 → 目的地」= 一個完整方案。到車站的時間往回推，剛好接上第一段。"""
    t_end = maas.parse_time(journey["depart"])
    access = []
    for mode, a, b, seconds, meters in reversed(steps):  # 從搭上車的時間往回推
        if seconds < 20:  # 幾乎就在旁邊，不用另外列一段
            continue
        t0 = t_end - timedelta(seconds=round(seconds))
        access.insert(0, _leg(mode, a, b, t0, round(seconds), meters))
        t_end = t0
    legs = access + journey["legs"]
    depart = maas.parse_time(legs[0]["from"]["time"])
    arrive = maas.parse_time(journey["arrive"])
    transit = [l for l in legs if l["mode"] not in (*maas.QUIET_MODES, "bike")]
    key = "|".join(f"{l['mode']}:{l['line']}:{l['from']['time']}" for l in legs)
    uses_bike = any(l["mode"] == "bike" for l in access)
    return {
        **journey,
        "id": hashlib.sha1(key.encode()).hexdigest()[:12],
        "depart": maas._iso(depart),
        "duration": int((arrive - depart).total_seconds()) if arrive and depart else journey["duration"],
        "transfers": max(0, len(transit) - 1),
        "walk_m": sum(l["distance"] or 0 for l in legs if l["mode"] == "walk"),
        "fare_partial": journey["fare_partial"] or uses_bike,  # YouBike 的租金另計
        "modes": [l["mode"] for l in legs if l["mode"] not in maas.QUIET_MODES],
        "legs": legs,
        "labels": [label],
    }


NEAR_SQL = places.NEARBY_SQL


async def _near(lat: float, lon: float, radius: float, kinds: list[str], limit: int) -> list[dict]:
    rows = await db.fetch(NEAR_SQL, lat, lon, radius, kinds, limit) or []
    return places.merge([dict(r) for r in rows])


async def anchors(origin: tuple[float, float], n: int = 2) -> list[dict]:
    """出發地附近的軌道車站（同名的合成一站），太近的不算（TDX 自己會走過去）。"""
    found = await _near(origin[0], origin[1], MAX_ANCHOR_M, RAIL_KINDS, 16)
    out, names = [], set()
    for st in found:
        if (st.get("distance") or 0) < 300 or st["name"] in names:
            continue
        names.add(st["name"])
        out.append(st)
        if len(out) >= n:
            break
    return out


async def add(origin, destination, when: datetime | None, opts: dict, journeys: list[dict], now: datetime) -> list[dict]:
    """TDX 的方案都沒有軌道運具時，補上「走路或騎 YouBike 到車站 → 搭軌道」的組合方案。"""
    if not db.ready or any(has_rail(j) for j in journeys):
        return []
    origin_pt = {"id": "origin", "name": "出發地", "lat": origin[0], "lon": origin[1]}
    leave = max(when or now, now)
    bike_o = (await _near(origin[0], origin[1], BIKE_NEAR_ORIGIN_M, ["bike"], 1) or [None])[0]
    out = []
    for st in await anchors(origin):
        bike_s = (await _near(st["lat"], st["lon"], BIKE_NEAR_STATION_M, ["bike"], 1) or [None])[0]
        steps = access_steps(origin_pt, st, bike_o, bike_s)
        if not steps:
            continue
        at_station = leave + timedelta(seconds=sum(s[3] for s in steps) + ENTER_S)
        try:
            _, raw = await maas.fetch_raw((st["lat"], st["lon"]), destination, at_station, False, 3, opts)
        except SourceError:
            continue
        how = "騎 YouBike" if any(s[0] == "bike" for s in steps) else "走路"
        for j in [j for j in maas.parse_response(raw) if has_rail(j)][:2]:
            out.append(compose(steps, j, f"{how}到{st['name']}"))
    return out
