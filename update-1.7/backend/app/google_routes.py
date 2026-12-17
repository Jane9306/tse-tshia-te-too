"""Google 路線規劃（Google Maps Platform 的 Routes API，大眾運輸模式）。

TDX 旅運規劃有時候不夠聰明（只給公車、走很遠），這裡多問 Google 一次，結果跟 TDX 的方案合在一起，
方案上會標「Google」。需要在 Google Cloud 的同一把金鑰（GOOGLE_MAPS_API_KEY）啟用「Routes API」。

注意 Google 的規定：Routes API 的結果如果畫在地圖上，必須是 Google 地圖。
所以前端打開 Google 方案時，會自動換成 Google 底圖（同一把金鑰要啟用 Map Tiles API）。
"""
from __future__ import annotations

import hashlib
from datetime import datetime, timedelta, timezone

import httpx

from . import config
from .errors import SourceError
from .polyline import decode_any

URL = "https://routes.googleapis.com/directions/v2:computeRoutes"
FIELDS = ",".join([
    "routes.legs.steps.travelMode", "routes.legs.steps.staticDuration", "routes.legs.steps.distanceMeters",
    "routes.legs.steps.polyline", "routes.legs.steps.startLocation", "routes.legs.steps.endLocation",
    "routes.legs.steps.transitDetails", "routes.travelAdvisory.transitFare", "routes.duration",
])

# Google 的車種 → App 的運具
VEHICLE_MODE = {
    "BUS": "bus", "INTERCITY_BUS": "bus", "TROLLEYBUS": "bus", "SHARE_TAXI": "bus",
    "SUBWAY": "metro", "METRO_RAIL": "metro", "MONORAIL": "metro",
    "LIGHT_RAIL": "lightrail", "TRAM": "lightrail",
    "HIGH_SPEED_TRAIN": "thsr",
    "HEAVY_RAIL": "tra", "RAIL": "tra", "COMMUTER_TRAIN": "tra", "LONG_DISTANCE_TRAIN": "tra",
    "FERRY": "ferry", "CABLE_CAR": "cable", "GONDOLA_LIFT": "cable", "FUNICULAR": "cable",
}
# 我們的運具代碼（TDX transit）→ Google allowedTravelModes
TDX_TO_GOOGLE = {"3": "TRAIN", "4": "TRAIN", "5": "BUS", "6": "SUBWAY", "7": "LIGHT_RAIL", "8": None, "9": None}
TAIPEI = timezone(timedelta(hours=8))


def enabled() -> bool:
    return bool(config.GOOGLE_MAPS_API_KEY) and config.GOOGLE_ROUTES


def _seconds(text) -> int:
    try:
        return int(float(str(text or "0").rstrip("s")))
    except ValueError:
        return 0


def _time(text) -> datetime | None:
    if not text:
        return None
    try:
        return datetime.fromisoformat(str(text).replace("Z", "+00:00")).astimezone(TAIPEI)
    except ValueError:
        return None


def _iso(t: datetime | None) -> str | None:
    return t.isoformat(timespec="seconds") if t else None


def _latlng(obj) -> tuple[float | None, float | None]:
    ll = ((obj or {}).get("location") or obj or {}).get("latLng") or {}
    return ll.get("latitude"), ll.get("longitude")


def _end(name: str, latlng, t: datetime | None) -> dict:
    lat, lon = latlng
    return {"name": name or "", "lat": lat, "lon": lon, "time": _iso(t)}


def _line(transit: dict) -> tuple[str, str, str | None, str]:
    """(運具, 路線名稱, 路線色, 營運單位)。臺鐵、高鐵加上車次，例如「自強 172」。"""
    line = transit.get("transitLine") or {}
    vehicle = (line.get("vehicle") or {}).get("type") or ""
    mode = VEHICLE_MODE.get(vehicle, "transit")
    name = (line.get("nameShort") or line.get("name") or "").strip()
    if mode in ("metro", "lightrail"):
        name = (line.get("name") or name).strip()
    trip = str(transit.get("tripShortText") or "").strip()
    if mode in ("tra", "thsr") and trip and trip not in name:
        name = f"{name} {trip}".strip()
    color = line.get("color") if mode in ("metro", "lightrail") else None
    agencies = line.get("agencies") or []
    return mode, name, color, (agencies[0].get("name") if agencies else "") or ""


def parse_route(route: dict) -> dict | None:
    """Google 的一個方案 → App 的行程格式（跟 maas.parse_journey 一樣的欄位）。
    走路的指示是一小段一小段，連續的合成一段；走路的時間從前後兩班車往回推。"""
    steps = [s for leg in route.get("legs") or [] for s in leg.get("steps") or []]
    if not steps:
        return None
    legs: list[dict] = []
    walk: dict | None = None
    for st in steps:
        pts = decode_any((st.get("polyline") or {}).get("encodedPolyline"))
        if st.get("travelMode") == "TRANSIT" and st.get("transitDetails"):
            if walk:
                legs.append(walk)
                walk = None
            td = st["transitDetails"]
            stops = td.get("stopDetails") or {}
            mode, name, color, agency = _line(td)
            t0, t1 = _time(stops.get("departureTime")), _time(stops.get("arrivalTime"))
            dep, arr = stops.get("departureStop") or {}, stops.get("arrivalStop") or {}
            leg = {
                "mode": mode, "line": name, "name": name, "headsign": td.get("headsign") or "", "operator": agency,
                "color": color, "from": _end(dep.get("name"), _latlng(dep), t0), "to": _end(arr.get("name"), _latlng(arr), t1),
                "duration": int((t1 - t0).total_seconds()) if t0 and t1 else _seconds(st.get("staticDuration")),
                "distance": st.get("distanceMeters"), "stops": td.get("stopCount"), "fare": None,
                "geometry": [[round(x, 6), round(y, 6)] for x, y in pts], "via": [],
            }
            if mode == "tra":
                digits = "".join(ch for ch in str(td.get("tripShortText") or "") if ch.isdigit())
                leg["train_no"] = digits or None
            legs.append(leg)
        else:  # 走路
            seconds, meters = _seconds(st.get("staticDuration")), st.get("distanceMeters") or 0
            if walk is None:
                walk = {"mode": "walk", "line": "", "name": "", "headsign": "", "operator": "", "color": None,
                        "from": _end("", _latlng(st.get("startLocation")), None), "to": _end("", _latlng(st.get("endLocation")), None),
                        "duration": 0, "distance": 0, "stops": None, "fare": None, "geometry": []}
            walk["duration"] += seconds
            walk["distance"] += meters
            walk["to"] = _end("", _latlng(st.get("endLocation")), None)
            walk["geometry"] += [[round(x, 6), round(y, 6)] for x, y in pts]
    if walk:
        legs.append(walk)
    rides = [l for l in legs if l["mode"] != "walk"]
    if not rides:
        return None
    # 走路沒有時間：前一段的抵達時間往後推，第一段走路從第一班車往前推
    for i, l in enumerate(legs):
        if l["mode"] != "walk":
            continue
        prev = legs[i - 1]["to"]["time"] if i > 0 else None
        nxt = legs[i + 1]["from"]["time"] if i + 1 < len(legs) else None
        if prev:
            t0 = datetime.fromisoformat(prev)
            l["from"]["time"], l["to"]["time"] = _iso(t0), _iso(t0 + timedelta(seconds=l["duration"]))
        elif nxt:
            t1 = datetime.fromisoformat(nxt)
            l["from"]["time"], l["to"]["time"] = _iso(t1 - timedelta(seconds=l["duration"])), _iso(t1)
        # 走路的起訖點名稱：接上前後那一站
        if i > 0:
            l["from"]["name"] = legs[i - 1]["to"]["name"]
        if i + 1 < len(legs):
            l["to"]["name"] = legs[i + 1]["from"]["name"]
    depart = datetime.fromisoformat(legs[0]["from"]["time"]) if legs[0]["from"]["time"] else None
    arrive = datetime.fromisoformat(legs[-1]["to"]["time"]) if legs[-1]["to"]["time"] else None
    fare_obj = (route.get("travelAdvisory") or {}).get("transitFare") or {}
    fare = int(fare_obj["units"]) if str(fare_obj.get("units", "")).isdigit() else None
    key = "g|" + "|".join(f"{l['mode']}:{l['line']}:{l['from']['time']}" for l in legs)
    transit = [l for l in rides if l["mode"] != "bike"]
    return {
        "id": hashlib.sha1(key.encode()).hexdigest()[:12], "rank": 0,
        "depart": _iso(depart), "arrive": _iso(arrive),
        "duration": int((arrive - depart).total_seconds()) if depart and arrive else _seconds(route.get("duration")),
        "transfers": max(0, len(transit) - 1),
        "walk_m": sum(l["distance"] or 0 for l in legs if l["mode"] == "walk"),
        "fare": fare, "fare_partial": fare is None,
        "modes": [l["mode"] for l in rides], "legs": legs,
        "source": "google", "labels": ["Google"],
    }


def request_body(origin, destination, when: datetime | None, arrive_by: bool, modes: str | None) -> dict:
    body = {
        "origin": {"location": {"latLng": {"latitude": origin[0], "longitude": origin[1]}}},
        "destination": {"location": {"latLng": {"latitude": destination[0], "longitude": destination[1]}}},
        "travelMode": "TRANSIT", "computeAlternativeRoutes": True, "languageCode": "zh-TW", "regionCode": "TW",
    }
    if when:
        body["arrivalTime" if arrive_by else "departureTime"] = when.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    if modes:
        allowed = sorted({TDX_TO_GOOGLE.get(m) for m in modes.split(",")} - {None})
        if allowed:
            body["transitPreferences"] = {"allowedTravelModes": allowed}
    return body


async def plan(origin, destination, when: datetime | None, arrive_by: bool, modes: str | None = None) -> list[dict]:
    """問 Google 一次，回傳行程清單；沒設定、沒啟用或失敗就丟出 SourceError（由呼叫的地方決定要不要忽略）。"""
    if not enabled():
        return []
    headers = {"X-Goog-Api-Key": config.GOOGLE_MAPS_API_KEY, "X-Goog-FieldMask": FIELDS}
    async with httpx.AsyncClient(timeout=20) as client:
        resp = await client.post(URL, json=request_body(origin, destination, when, arrive_by, modes), headers=headers)
    if resp.status_code >= 400:
        try:
            message = resp.json().get("error", {}).get("message", "")
        except ValueError:
            message = resp.text[:200]
        raise SourceError(f"Google 路線規劃不能用（HTTP {resp.status_code}）：{message or '請確認金鑰已啟用 Routes API'}")
    return [j for j in (parse_route(r) for r in (resp.json().get("routes") or [])) if j]
