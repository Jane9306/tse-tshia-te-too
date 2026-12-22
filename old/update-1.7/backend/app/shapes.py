"""行程路線畫得更貼近實際：TDX 旅運規劃沒有給路線形狀，只有上下車站和沿途站牌，
國道客運、長程列車中間沒有停站，地圖上就會變成一條直線。

打開某個行程時才補（每段最多問 TDX 幾次，之後存檔 30 天）：
- 公車：TDX 公車路線線型（市區公車 City/{縣市}/{路線}，公路客運 InterCity/{路線}），
  找出同時經過上車站和下車站、方向正確的那條線，切出中間那段。
- 臺鐵、高鐵：沿著鐵路線型，一站一站接起來。
- 捷運、輕軌：沿著該系統的路線線型，一站一站接起來。
"""
from __future__ import annotations

import asyncio
from urllib.parse import quote

from . import config, rail
from .boards import CITY_CENTERS, _distance
from .cache import cache
from .geo import Polyline, TrackSnapper, parse_wkt_lines
from .tdx import DAY, cached_get, unwrap

MATCH_M = 400  # 上下車站離路線多遠以內算「有經過」


def chain(snapper: TrackSnapper, pts: list) -> list:
    """沿著軌道把 [上車站, 沿途各站…, 下車站] 一站一站接起來。"""
    out: list = []
    for a, b in zip(pts, pts[1:]):
        seg = snapper.path(tuple(a), tuple(b))
        out.extend(seg[1:] if out else seg)
    return out


def pick_bus_slice(shape_raw, a: tuple, b: tuple, stops_len: float) -> list | None:
    """路線線型裡，同時經過 a、b 而且方向是 a → b 的那條，切出 a 到 b 這一段。
    長度比沿途站牌連線還長 2.5 倍以上的不要（可能是環狀線繞了一大圈）。"""
    best = None
    for item in unwrap(shape_raw):
        for line in parse_wkt_lines(item.get("Geometry")):
            poly = Polyline(line)
            pa, pb = poly.project(a, MATCH_M), poly.project(b, MATCH_M)
            if not pa or not pb or pb[0] <= pa[0]:
                continue
            length = pb[0] - pa[0]
            if stops_len and length > stops_len * 2.5 + 2000:
                continue
            score = pa[1] + pb[1]
            if best is None or score < best[0]:
                best = (score, poly, pa[0], pb[0])
    if not best:
        return None
    _, poly, da, db = best
    return poly.slice(da, db)


def _chain_len(pts: list) -> float:
    return sum(_distance(a[1], a[0], b[1], b[0]) for a, b in zip(pts, pts[1:]))


async def bus_geometry(leg: dict) -> list | None:
    name = (leg.get("line") or "").strip()
    pts = leg.get("geometry") or []
    if not name or len(pts) < 2:
        return None
    a, b = tuple(pts[0]), tuple(pts[-1])
    cities = sorted(CITY_CENTERS, key=lambda c: _distance(a[1], a[0], *CITY_CENTERS[c]))[:2]
    paths = [f"v2/Bus/Shape/City/{c}/{quote(name, safe='')}" for c in cities] + [f"v2/Bus/Shape/InterCity/{quote(name, safe='')}"]
    for path in paths:
        try:
            raw = await cached_get(path, 30 * DAY, persist=True, error_ttl=DAY)
        except Exception:  # noqa: BLE001 — 這個縣市沒有這條路線，換下一個
            continue
        line = pick_bus_slice(raw, a, b, _chain_len(pts))
        if line:
            return line
    return None


async def _metro_snapper(op: str) -> TrackSnapper:
    async def build():
        raw = await cached_get(f"v2/Rail/Metro/Shape/{op}", 30 * DAY, persist=True)
        lines = [l for item in unwrap(raw) for l in parse_wkt_lines(item.get("Geometry"))]
        return TrackSnapper(lines)
    return await cache.get_or_fetch(f"metro-snapper:{op}", DAY, build, error_ttl=600)


async def metro_geometry(leg: dict) -> list | None:
    pts = leg.get("geometry") or []
    if len(pts) < 2:
        return None
    a, b = tuple(pts[0]), tuple(pts[1])
    for op in config.METRO_OPERATORS:
        try:
            snapper = await _metro_snapper(op)
        except Exception:  # noqa: BLE001
            continue
        if snapper.lines and snapper._segment(a, b):  # 前兩站對得上這個系統的路線
            return chain(snapper, pts)
    return None


async def rail_geometry(leg: dict) -> list | None:
    pts = leg.get("geometry") or []
    if len(pts) < 2:
        return None
    snapper = await rail._snapper(leg["mode"])
    return chain(snapper, pts)


async def leg_geometry(leg: dict) -> list | None:
    mode = leg.get("mode")
    if mode == "bus":
        return await bus_geometry(leg)
    if mode in ("tra", "thsr"):
        return await rail_geometry(leg)
    if mode in ("metro", "lightrail"):
        return await metro_geometry(leg)
    return None


async def journey_geometry(legs: list[dict]) -> list:
    """每一段的詳細路線（[[經度, 緯度], …]）；補不到的段落回傳 None，前端就沿用原本的線。"""
    async def one(leg):
        try:
            line = await asyncio.wait_for(leg_geometry(leg), 40)
        except Exception:  # noqa: BLE001
            return None
        return [[round(x, 6), round(y, 6)] for x, y in line] if line and len(line) >= 2 else None
    return [await one(leg) for leg in legs]  # 一段一段來，免得同時塞爆 TDX 的速度上限
