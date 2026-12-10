"""地理計算小工具：組 GeoJSON、解析 WKT、把列車位置「吸附」到鐵路線上。

全部用純 Python 寫，不需要安裝 GIS 套件，方便閱讀。
台灣範圍不大，用等距圓柱投影把經緯度換成公尺就夠準了。
"""
from __future__ import annotations

import bisect
import math
import re

LonLat = tuple[float, float]

# 在台灣中部（緯度約 23.7 度），經度、緯度 1 度各約多少公尺
_M_PER_DEG_LON = 111_320 * math.cos(math.radians(23.7))
_M_PER_DEG_LAT = 110_574


# ---------- GeoJSON ----------

def bearing(a: LonLat, b: LonLat) -> int | None:
    """從 a 往 b 的方位角（0 = 北、90 = 東、180 = 南、270 = 西）；兩點一樣就回傳 None。
    地圖上的車輛圖示用它決定車頭朝左還是朝右。"""
    if a is None or b is None or (round(a[0], 6), round(a[1], 6)) == (round(b[0], 6), round(b[1], 6)):
        return None
    lon1, lat1, lon2, lat2 = map(math.radians, (a[0], a[1], b[0], b[1]))
    dlon = lon2 - lon1
    x = math.sin(dlon) * math.cos(lat2)
    y = math.cos(lat1) * math.sin(lat2) - math.sin(lat1) * math.cos(lat2) * math.cos(dlon)
    return round((math.degrees(math.atan2(x, y)) + 360) % 360) % 360


def point_feature(lon: float, lat: float, props: dict) -> dict:
    return {
        "type": "Feature",
        "geometry": {"type": "Point", "coordinates": [round(float(lon), 6), round(float(lat), 6)]},
        "properties": props,
    }


def line_feature(points: list[LonLat], props: dict) -> dict:
    return {
        "type": "Feature",
        "geometry": {"type": "LineString", "coordinates": [[round(x, 5), round(y, 5)] for x, y in points]},
        "properties": props,
    }


def collection(features: list[dict], **meta) -> dict:
    return {"type": "FeatureCollection", "features": features, **meta}


# ---------- WKT ----------

_COORD_GROUP = re.compile(r"\(([^()]+)\)")


def parse_wkt_lines(wkt: str | None) -> list[list[LonLat]]:
    """把 TDX 線型的 WKT 字串（LINESTRING 或 MULTILINESTRING）轉成座標串列。"""
    lines: list[list[LonLat]] = []
    for group in _COORD_GROUP.findall(wkt or ""):
        pts: list[LonLat] = []
        for pair in group.split(","):
            parts = pair.split()
            if len(parts) < 2:
                continue
            try:
                pts.append((float(parts[0]), float(parts[1])))
            except ValueError:
                continue
        if len(pts) >= 2:
            lines.append(pts)
    return lines


# ---------- 距離與投影 ----------

def _to_xy(p: LonLat) -> tuple[float, float]:
    return p[0] * _M_PER_DEG_LON, p[1] * _M_PER_DEG_LAT


def distance_m(a: LonLat, b: LonLat) -> float:
    ax, ay = _to_xy(a)
    bx, by = _to_xy(b)
    return math.hypot(ax - bx, ay - by)


class Polyline:
    """一條路線：可以算「某點投影到線上的沿線距離」，也能反過來由沿線距離找座標。"""

    CHUNK = 64  # 每 64 個點記錄一個範圍框，找最近點時可以跳過離很遠的區塊

    def __init__(self, points: list[LonLat]):
        self.points = points
        self.xy = [_to_xy(p) for p in points]
        self.cum = [0.0]
        for i in range(1, len(self.xy)):
            self.cum.append(self.cum[-1] + math.dist(self.xy[i - 1], self.xy[i]))
        self.length = self.cum[-1]
        self.chunks = []
        for start in range(0, len(self.xy) - 1, self.CHUNK):
            end = min(start + self.CHUNK, len(self.xy) - 1)
            xs = [p[0] for p in self.xy[start:end + 1]]
            ys = [p[1] for p in self.xy[start:end + 1]]
            self.chunks.append((start, end, min(xs), min(ys), max(xs), max(ys)))

    def project(self, p: LonLat, max_dist: float = 800.0):
        """回傳 (沿線距離, 與線的垂直距離)，單位公尺；離線超過 max_dist 就回傳 None。"""
        px, py = _to_xy(p)
        best = None
        for start, end, x0, y0, x1, y1 in self.chunks:
            if px < x0 - max_dist or px > x1 + max_dist or py < y0 - max_dist or py > y1 + max_dist:
                continue
            for i in range(start, end):
                ax, ay = self.xy[i]
                bx, by = self.xy[i + 1]
                dx, dy = bx - ax, by - ay
                seg2 = dx * dx + dy * dy
                t = 0.0 if seg2 == 0 else max(0.0, min(1.0, ((px - ax) * dx + (py - ay) * dy) / seg2))
                d = math.hypot(px - (ax + t * dx), py - (ay + t * dy))
                if d <= max_dist and (best is None or d < best[1]):
                    best = (self.cum[i] + t * math.sqrt(seg2), d)
        return best

    def slice(self, d0: float, d1: float) -> list[LonLat]:
        """沿線距離 d0 到 d1 之間的折線（d0 > d1 就倒過來走）。"""
        lo, hi = sorted((max(0.0, min(self.length, d0)), max(0.0, min(self.length, d1))))
        pts = [self.interpolate(lo)]
        i = bisect.bisect_right(self.cum, lo)
        while i < len(self.cum) and self.cum[i] < hi:
            pts.append(self.points[i])
            i += 1
        pts.append(self.interpolate(hi))
        return pts if d0 <= d1 else pts[::-1]

    def interpolate(self, dist: float) -> LonLat:
        dist = max(0.0, min(self.length, dist))
        i = bisect.bisect_right(self.cum, dist) - 1
        i = min(max(i, 0), len(self.points) - 2)
        seg = self.cum[i + 1] - self.cum[i]
        t = 0.0 if seg == 0 else (dist - self.cum[i]) / seg
        (x1, y1), (x2, y2) = self.points[i], self.points[i + 1]
        return x1 + t * (x2 - x1), y1 + t * (y2 - y1)


class TrackSnapper:
    """把「兩站之間走了幾成」換成鐵路線上的實際座標。
    找不到合適的路線時，就退回兩站之間的直線。"""

    def __init__(self, lines: list[list[LonLat]]):
        self.lines = [Polyline(p) for p in lines if len(p) >= 2]
        self._projections: dict = {}
        self._segments: dict = {}

    def _project_everywhere(self, p: LonLat):
        key = (round(p[0], 5), round(p[1], 5))
        if key not in self._projections:
            self._projections[key] = [line.project(p) for line in self.lines]
        return self._projections[key]

    def _segment(self, a: LonLat, b: LonLat):
        key = (a, b)
        if key in self._segments:
            return self._segments[key]
        straight = distance_m(a, b)
        best = None
        for idx, (ra, rb) in enumerate(zip(self._project_everywhere(a), self._project_everywhere(b))):
            if ra is None or rb is None:
                continue
            along = abs(rb[0] - ra[0])
            # 鐵路會彎，但沿線距離不會比直線短太多，也不會繞超過 2.5 倍
            if along < straight * 0.8 or along > straight * 2.5 + 1000:
                continue
            score = ra[1] + rb[1]
            if best is None or score < best[0]:
                best = (score, idx, ra[0], rb[0])
        result = None if best is None else best[1:]
        self._segments[key] = result
        return result

    def length(self, a: LonLat, b: LonLat) -> float:
        """兩站之間沿著鐵路的距離（公尺）；對不到路線就用直線距離 × 1.1。"""
        seg = self._segment(a, b) if a != b and self.lines else None
        return abs(seg[2] - seg[1]) if seg else distance_m(a, b) * 1.1

    def path(self, a: LonLat, b: LonLat, f0: float = 0.0, f1: float = 1.0) -> list[LonLat]:
        """兩站之間（走了 f0 到 f1 成）沿著鐵路的折線，畫列車路線用。"""
        f0, f1 = max(0.0, min(1.0, f0)), max(0.0, min(1.0, f1))
        seg = self._segment(a, b) if a != b and self.lines else None
        if not seg:
            return [self.position(a, b, f0), self.position(a, b, f1)]
        idx, da, db = seg
        return self.lines[idx].slice(da + f0 * (db - da), da + f1 * (db - da))

    def heading(self, a: LonLat, b: LonLat, fraction: float) -> int | None:
        """列車在兩站之間走了 fraction 成時，車頭的方位角（沿著鐵路的彎道算）。"""
        f0, f1 = max(0.0, fraction - 0.02), min(1.0, fraction + 0.02)
        h = bearing(self.position(a, b, f0), self.position(a, b, f1))
        return h if h is not None else bearing(a, b)  # 0（正北）也是有效的方向，不能用 or

    def position(self, a: LonLat, b: LonLat, fraction: float) -> LonLat:
        fraction = max(0.0, min(1.0, fraction))
        straight = (a[0] + fraction * (b[0] - a[0]), a[1] + fraction * (b[1] - a[1]))
        if a == b or not self.lines:
            return straight
        seg = self._segment(a, b)
        if not seg:
            return straight
        idx, da, db = seg
        return self.lines[idx].interpolate(da + fraction * (db - da))
