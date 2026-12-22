"""地址、地標查座標（地理編碼）。

- 看起來像地址（有「路、街、號」或數字）：先問 TDX 的地理編碼服務（免費）
- 看起來像地標（例如「臺灣大學」「台北101」）：先問 OpenStreetMap 的 Nominatim
兩邊都會試，結果存進快取 30 天。

Nominatim 是志工維護的免費服務，規定每秒最多 1 次、不能拿來做「邊打字邊搜尋」，
所以只有在使用者按下搜尋、而且車站裡找不到時才會呼叫。
"""
from __future__ import annotations

import asyncio
import re
import time
from urllib.parse import quote

import httpx

from . import config
from .tdx import tdx

TDX_GEOCODE_URL = "https://tdx.transportdata.tw/api/advanced/V3/Map/GeoCode/Coordinate/Address/{address}"
NOMINATIM_URL = "https://nominatim.openstreetmap.org/search"
USER_AGENT = "taiwan-transit-map/0.3 (NTU Geography WebGIS course project)"
CACHE_SECONDS = 30 * 86400
ADDRESS_HINT = re.compile(r"\d|路|街|段|巷|弄|號|大道")

_http = httpx.AsyncClient(timeout=15.0, headers={"User-Agent": USER_AGENT, "Accept-Language": "zh-TW,zh;q=0.9"})
_nominatim_lock = asyncio.Lock()
_nominatim_last = 0.0


def parse_tdx(raw, query: str) -> list[dict]:
    """TDX 地理編碼的回應：[{"Address": ..., "Geometry": "POINT (121.5 25.0)"}, ...]（欄位名稱盡量都試）。"""
    items = raw if isinstance(raw, list) else (raw.get("Data") or raw.get("data") or [raw]) if isinstance(raw, dict) else []
    out = []
    for item in items:
        if not isinstance(item, dict):
            continue
        text = " ".join(str(v) for v in item.values() if isinstance(v, str))
        m = re.search(r"POINT\s*\(\s*([\d.]+)\s+([\d.]+)\s*\)", text, re.I)
        if not m:
            continue
        lon, lat = float(m.group(1)), float(m.group(2))
        if not (117.5 <= lon <= 123.5 and 20.5 <= lat <= 27.0):
            continue
        name = item.get("AddressNew") or item.get("Address") or item.get("address") or query
        out.append({"id": f"addr:{lat:.5f},{lon:.5f}", "name": str(name), "kind": "place",
                    "operator": "地址", "lines": [], "lat": round(lat, 6), "lon": round(lon, 6)})
    return out


def parse_nominatim(raw) -> list[dict]:
    out = []
    for item in raw if isinstance(raw, list) else []:
        try:
            lat, lon = float(item["lat"]), float(item["lon"])
        except (KeyError, TypeError, ValueError):
            continue
        display = str(item.get("display_name") or "")
        parts = [p.strip() for p in display.split(",") if p.strip()]
        name = item.get("name") or (parts[0] if parts else "")
        detail = "、".join(p for p in parts[1:4] if p != name and not p.isdigit())
        out.append({"id": f"osm:{item.get('osm_type', '')}{item.get('osm_id', '')}", "name": name, "kind": "place",
                    "operator": detail or "地點", "lines": [], "lat": round(lat, 6), "lon": round(lon, 6)})
    return out


async def _tdx(query: str) -> list[dict]:
    if not tdx.configured:
        return []
    raw = await tdx.request(TDX_GEOCODE_URL.format(address=quote(query)), {"format": "JSON"},
                            high=True, count=False, label="地理編碼")
    return parse_tdx(raw, query)


async def _nominatim(query: str) -> list[dict]:
    global _nominatim_last
    if not config.NOMINATIM:
        return []
    async with _nominatim_lock:  # 每秒最多 1 次
        wait = 1.1 - (time.monotonic() - _nominatim_last)
        if wait > 0:
            await asyncio.sleep(wait)
        _nominatim_last = time.monotonic()
        resp = await _http.get(NOMINATIM_URL, params={
            "q": query, "format": "jsonv2", "countrycodes": "tw", "limit": "5", "accept-language": "zh-TW",
        })
    resp.raise_for_status()
    return parse_nominatim(resp.json())


async def geocode(query: str) -> list[dict]:
    """回傳最多 5 個候選地點；查不到回傳空串列。"""
    query = query.strip()[:100]
    if len(query) < 2:
        return []
    key = f"geocode:{query}"
    hit = await tdx.store.load(key, CACHE_SECONDS)
    if hit is not None:
        return hit
    order = (_tdx, _nominatim) if ADDRESS_HINT.search(query) else (_nominatim, _tdx)
    results: list[dict] = []
    for source in order:
        try:
            results = await source(query)
        except Exception:  # noqa: BLE001 — 換下一個來源
            results = []
        if results:
            break
    await tdx.store.save(key, results, CACHE_SECONDS if results else 3600)
    return results[:5]


async def close() -> None:
    await _http.aclose()
