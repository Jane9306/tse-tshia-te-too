"""把路線規劃回傳的「路線形狀」轉成座標串列 [(經度, 緯度), ...]。

路線形狀通常會壓縮成一串文字（例如 "BFoz5xJ67i1B1B7PzIhaxL7Y"），常見有兩種格式：
- HERE Flexible Polyline：第一個字是 B（版本 1）
- Google Encoded Polyline
也可能直接給座標陣列或 GeoJSON。這裡都試試看，解不出來就回傳空串列，由呼叫的人改畫直線。
"""
from __future__ import annotations

FLEX_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_"
FLEX_VALUE = {c: i for i, c in enumerate(FLEX_CHARS)}

# 台灣附近（含離島），用來判斷解出來的座標合不合理
LAT_RANGE = (20.5, 27.0)
LON_RANGE = (117.5, 123.5)


def _plausible(points: list[tuple[float, float]]) -> bool:
    return bool(points) and all(LON_RANGE[0] <= lon <= LON_RANGE[1] and LAT_RANGE[0] <= lat <= LAT_RANGE[1]
                                for lon, lat in points)


def decode_flexible(text: str) -> list[tuple[float, float]]:
    """HERE Flexible Polyline → [(經度, 緯度)]。格式說明：github.com/heremaps/flexible-polyline"""
    values: list[int] = []
    current, shift = 0, 0
    for ch in text:
        v = FLEX_VALUE[ch]  # 不認得的字元會丟出 KeyError
        current |= (v & 0x1F) << shift
        if v & 0x20:
            shift += 5
        else:
            values.append(current)
            current, shift = 0, 0
    if shift or len(values) < 2 or values[0] != 1:
        raise ValueError("不是 Flexible Polyline")
    header = values[1]
    precision = header & 15
    third_dim = (header >> 4) & 7
    step = 3 if third_dim else 2
    scale = 10 ** precision
    points, lat, lon = [], 0, 0
    body = values[2:]
    if len(body) % step:
        raise ValueError("Flexible Polyline 長度不對")
    for i in range(0, len(body), step):
        d_lat, d_lon = (_unzigzag(body[i]), _unzigzag(body[i + 1]))
        lat += d_lat
        lon += d_lon
        points.append((lon / scale, lat / scale))
    return points


def _unzigzag(value: int) -> int:
    return ~(value >> 1) if value & 1 else value >> 1


def decode_google(text: str, precision: int = 5) -> list[tuple[float, float]]:
    """Google Encoded Polyline → [(經度, 緯度)]。"""
    points, index, lat, lon = [], 0, 0, 0
    scale = 10 ** precision
    while index < len(text):
        deltas = []
        for _ in range(2):
            shift, result = 0, 0
            while True:
                if index >= len(text):
                    raise ValueError("Google Polyline 被截斷")
                b = ord(text[index]) - 63
                index += 1
                result |= (b & 0x1F) << shift
                shift += 5
                if b < 0x20:
                    break
            deltas.append(~(result >> 1) if result & 1 else result >> 1)
        lat += deltas[0]
        lon += deltas[1]
        points.append((lon / scale, lat / scale))
    return points


def decode_any(shape) -> list[tuple[float, float]]:
    """盡量把各種格式的路線形狀轉成 [(經度, 緯度)]；失敗回傳 []。"""
    if not shape:
        return []
    if isinstance(shape, dict):  # GeoJSON LineString
        coords = shape.get("coordinates")
        if shape.get("type") == "LineString" and isinstance(coords, list):
            pts = [(float(c[0]), float(c[1])) for c in coords if len(c) >= 2]
            return pts if _plausible(pts) else []
        return []
    if isinstance(shape, list):  # [[緯度, 經度], ...] 或 [{"lat":..,"lng":..}, ...]
        pts = []
        for c in shape:
            if isinstance(c, dict):
                lat, lon = c.get("lat"), c.get("lng", c.get("lon"))
            elif isinstance(c, (list, tuple)) and len(c) >= 2:
                lat, lon = c[0], c[1]
            else:
                continue
            try:
                pts.append((float(lon), float(lat)))
            except (TypeError, ValueError):
                continue
        if not _plausible(pts):  # 可能是 [經度, 緯度] 的順序
            pts = [(lat, lon) for lon, lat in pts]
        return pts if _plausible(pts) else []
    if isinstance(shape, str):
        for decoder in (decode_flexible, decode_google, lambda t: decode_google(t, 6)):
            try:
                pts = decoder(shape)
            except (KeyError, ValueError, IndexError):
                continue
            if _plausible(pts):
                return pts
    return []
