"""飛機即時位置：OpenSky Network 的 ADS-B 資料。

不設定帳號也能用（匿名模式），但每天能查的次數比較少，所以匿名時快取 2 分鐘。
"""
from __future__ import annotations

import time

import httpx

from . import config
from .cache import cache
from .errors import SourceError
from .geo import collection, point_feature

STATES_URL = "https://opensky-network.org/api/states/all"
TOKEN_URL = "https://auth.opensky-network.org/auth/realms/opensky-network/protocol/openid-connect/token"

_http = httpx.AsyncClient(timeout=20.0, headers={"User-Agent": "taiwan-transit-map/0.1"})
_token = {"value": None, "expires": 0.0}


def has_account() -> bool:
    return bool(config.OPENSKY_CLIENT_ID and config.OPENSKY_CLIENT_SECRET)


async def _bearer() -> str | None:
    if not has_account():
        return None
    if _token["value"] and time.monotonic() < _token["expires"]:
        return _token["value"]
    try:
        resp = await _http.post(TOKEN_URL, data={
            "grant_type": "client_credentials",
            "client_id": config.OPENSKY_CLIENT_ID,
            "client_secret": config.OPENSKY_CLIENT_SECRET,
        })
        resp.raise_for_status()
        body = resp.json()
        _token["value"] = body["access_token"]
        _token["expires"] = time.monotonic() + int(body.get("expires_in", 1800)) - 60
        return _token["value"]
    except (httpx.HTTPError, KeyError, ValueError):
        return None  # 帳號登入失敗就退回匿名模式


async def flights() -> dict:
    async def fetch():
        box = config.TAIWAN_BBOX
        params = {"lamin": box["lat_min"], "lomin": box["lon_min"], "lamax": box["lat_max"], "lomax": box["lon_max"]}
        token = await _bearer()
        headers = {"Authorization": f"Bearer {token}"} if token else {}
        resp = await _http.get(STATES_URL, params=params, headers=headers)
        if resp.status_code == 429:
            raise SourceError("OpenSky 今天的查詢次數用完了；在 .env 設定 OpenSky 帳號可以提高上限")
        if resp.status_code >= 400:
            raise SourceError(f"OpenSky 回應錯誤 HTTP {resp.status_code}")
        data = resp.json()
        features = []
        # 每架飛機是一個陣列，欄位順序見 OpenSky 文件的 State Vectors
        for s in data.get("states") or []:
            if len(s) < 15 or s[5] is None or s[6] is None:
                continue
            features.append(point_feature(s[5], s[6], {
                "icao24": s[0],
                "callsign": (s[1] or "").strip(),
                "country": s[2],
                "altitude": s[13] if s[13] is not None else s[7],  # 公尺，優先用 GPS 高度
                "on_ground": bool(s[8]),
                "speed": s[9],  # 公尺/秒
                "track": s[10],  # 航向，正北為 0 度
                "vrate": s[11],  # 爬升率，公尺/秒
                "squawk": s[14],
            }))
        return collection(features, time=data.get("time"))

    ttl = 20 if has_account() else 120
    return await cache.get_or_fetch("flights", ttl, fetch, error_ttl=60)


async def close() -> None:
    await _http.aclose()
