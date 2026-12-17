"""列車在兩站之間怎麼動：出站加速、中間等速、進站減速（梯形速度曲線）。

時刻表只告訴我們「幾點離開 A 站、幾點到 B 站」。如果假設等速前進，
剛出站和快進站時的位置都會偏差好幾百公尺。這裡用固定的加減速度，
算出「時間過了幾成」時「距離走了幾成」，地圖上的列車位置會比較準。
"""
from __future__ import annotations

import math

# 加速度（公尺/秒²）：高鐵 700T 約 0.5、臺鐵電聯車約 0.6、捷運約 0.9
ACCEL = {"thsr": 0.5, "tra": 0.6, "metro": 0.9}


def _profile(length_m: float, run_s: float, accel: float) -> tuple[float, float, float]:
    """回傳 (實際加速度, 最高速度, 加速所需秒數)。"""
    T, L, a = run_s, length_m, accel
    disc = (a * T) ** 2 - 4 * a * L
    if disc < 0:  # 距離太長、時間太短：一路加速到中點再一路減速（三角形）
        a = 4 * L / T ** 2
        return a, a * T / 2, T / 2
    v = (a * T - math.sqrt(disc)) / 2  # 加速到 v、等速、再減速：L = v·T − v²/a
    return a, v, v / a


def speed_kmh(time_fraction: float, length_m: float, run_s: float, accel: float) -> float | None:
    """同一條速度曲線上，這個時間點的時速（公里）。資料不夠就回傳 None。"""
    if length_m <= 0 or run_s <= 0 or accel <= 0:
        return None
    t = max(0.0, min(1.0, time_fraction)) * run_s
    a, v, ta = _profile(length_m, run_s, accel)
    if t <= ta:
        ms = a * t
    elif t <= run_s - ta:
        ms = v
    else:
        ms = a * (run_s - t)
    return max(0.0, ms) * 3.6


def distance_fraction(time_fraction: float, length_m: float, run_s: float, accel: float) -> float:
    """時間比例 → 距離比例。length_m：站間距離；run_s：站間行駛秒數。"""
    t = max(0.0, min(1.0, time_fraction))
    if length_m <= 0 or run_s <= 0 or accel <= 0:
        return t
    T, L = run_s, length_m
    a, v, ta = _profile(L, T, accel)
    x = t * T
    if x <= ta:
        s = 0.5 * a * x * x
    elif x <= T - ta:
        s = 0.5 * a * ta * ta + v * (x - ta)
    else:
        s = L - 0.5 * a * (T - x) ** 2
    return max(0.0, min(1.0, s / L))
