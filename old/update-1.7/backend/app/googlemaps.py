"""Google 地圖底圖（Google Maps Platform 的 Map Tiles API，官方的 2D 圖磚）。

使用方式：在 Google Cloud 建立專案、啟用 Map Tiles API、建立 API 金鑰，填在 .env 的 GOOGLE_MAPS_API_KEY。
每個月前 100,000 張圖磚免費（需要綁定帳單帳戶）。
流程：先用金鑰換一個 session（有效約兩週），之後每張圖磚網址都要帶 session 和 key。
"""
from __future__ import annotations

import time

import httpx

from . import config
from .errors import SourceError

SESSION_URL = "https://tile.googleapis.com/v1/createSession"
TILE_URL = "https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}"
MAP_TYPES = {"roadmap", "satellite"}

_sessions: dict[str, tuple[float, dict]] = {}


def configured() -> bool:
    return bool(config.GOOGLE_MAPS_API_KEY)


async def basemap(map_type: str = "roadmap") -> dict:
    if not configured():
        raise SourceError("還沒設定 Google 地圖金鑰：在 .env 填入 GOOGLE_MAPS_API_KEY，再重新啟動 docker compose")
    if map_type not in MAP_TYPES:
        raise SourceError(f"不支援的底圖類型：{map_type}")
    hit = _sessions.get(map_type)
    if hit and hit[0] > time.time():
        return hit[1]
    body = {"mapType": map_type, "language": "zh-TW", "region": "TW"}
    if map_type == "satellite":
        body["layerTypes"] = ["layerRoadmap"]  # 衛星影像上疊道路和地名
        body["overlay"] = False
    key = config.GOOGLE_MAPS_API_KEY
    async with httpx.AsyncClient(timeout=15) as client:
        resp = await client.post(SESSION_URL, params={"key": key}, json=body)
    if resp.status_code >= 400:
        try:
            message = resp.json().get("error", {}).get("message", "")
        except ValueError:
            message = resp.text[:200]
        raise SourceError(f"Google 地圖金鑰不能用（HTTP {resp.status_code}）：{message or '請確認已啟用 Map Tiles API 並綁定帳單帳戶'}")
    data = resp.json()
    session = data.get("session")
    if not session:
        raise SourceError("Google 沒有回傳 session")
    result = {
        "tiles": f"{TILE_URL}?session={session}&key={key}",
        "tile_size": int(data.get("tileWidth") or 256),
        "attribution": "© Google 地圖",
    }
    try:
        expiry = float(data.get("expiry") or 0)
    except ValueError:
        expiry = 0
    # 提早一天換新的 session；沒寫到期時間就用 12 小時
    _sessions[map_type] = ((expiry - 86400) if expiry > time.time() + 86400 else time.time() + 43200, result)
    return result
