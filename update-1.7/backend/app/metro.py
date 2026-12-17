"""捷運、輕軌列車位置推估。

捷運沒有公開的列車 GPS，TDX 也沒有逐班時刻表，所以分兩種情況：

1. 依班距推估（所有系統）
   TDX 有「站間行駛時間」和「班距」（例如 07:00–09:00 每 3 分鐘一班）。
   假設列車從班距時段開始時整齊發車，就能算出現在路線上大概有哪些車、在哪裡。
   班次的「間隔」是對的，但每班車實際發車的「時間點」可能有幾分鐘落差。

2. 用到站看板校正（有設定的系統，預設高雄捷運、高雄輕軌）
   看板會說「A 站往 X 方向的下一班車再 3 分鐘到」。
   已知列車從起點開到 A 站要幾分鐘，就能反推這班車是幾點從起點出發的，
   再算出它現在的位置。好幾站的看板會指向同一班車，合併成一列。
   做法參考了軌島（railisland.tw）用到站看板校正推算位置的方式。
"""
from __future__ import annotations

import asyncio
import bisect
import math
from datetime import datetime
from statistics import median
from zoneinfo import ZoneInfo

from . import config, motion, trtc
from .cache import cache
from .colors import line_color
from .errors import Loading, SourceError
from .geo import TrackSnapper, collection, parse_wkt_lines, point_feature
from .gtfs_builder import DEFAULT_BANDS, _bands_by_day, _offsets, _patterns
from .tdx import DAY, WEEK, cached_get, tdx, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")
# 看板以分鐘為單位，同一班車從不同站推回來的發車時間會差幾十秒，
# 相差這麼多以內視為同一班車；但不超過班距的一半，避免把前後兩班車併成一班
CLUSTER_SECONDS = 90

AT, RUN = "at", "run"


# ---------- 靜態資料：每個系統一天整理一次 ----------

WEEKDAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"]
MATCH_S = 75  # 同一班車在相鄰兩站的時刻，跟「上一站時刻 + 站間時間」差不到 75 秒就算同一班（時刻表只到分鐘）


def _clock_s(text) -> int | None:
    """「06:02」→ 秒；凌晨 0～3 點算在前一天營運日的後面（加 24 小時）。"""
    try:
        h, m = str(text).strip()[:5].split(":")
        sec = int(h) * 3600 + int(m) * 60
    except (ValueError, AttributeError):
        return None
    return sec + 86400 if sec < 3 * 3600 else sec


def _runs_on(service: dict, weekday: int) -> bool:
    v = (service or {}).get(WEEKDAYS[weekday])
    return v in (True, 1, "1", "true", "True")


def timetable_trips(pattern: dict, entries: list[dict], used: set, weekday: int) -> list[tuple[int, int, int]]:
    """TDX 車站時刻表 → 這條路線（這個方向）某一天的每一班車：(起站索引, 起站開車秒數, 終點索引)。
    沿著路線一站一站看：開往同一終點、時刻又對得上「上一站時刻 + 站間時間」的是同一班車；
    對不上的是從這站才開始的車（例如區間車、從機廠出來的第一班）。
    entries 是 StationTimeTable 的原始資料；used 記錄已經被別條路線用掉的 (站, 目的地, 時刻)，避免重複。"""
    idx = {sid: k for k, sid in enumerate(pattern["stations"])}
    offsets = pattern["offsets"]
    at_station: dict[int, dict[int, list[int]]] = {}  # 站索引 → 終點索引 → 排好的開車秒數
    for e in entries:
        k = idx.get(str(e.get("StationID")))
        dest = idx.get(str(e.get("DestinationStationID") or e.get("DestinationStaionID") or ""))
        if k is None or dest is None or dest <= k or not _runs_on(e.get("ServiceDay"), weekday):
            continue
        for t in e.get("Timetables") or []:
            sec = _clock_s(t.get("DepartureTime") or t.get("ArrivalTime"))
            key = (k, dest, sec)
            if sec is None or key in used:
                continue
            used.add(key)
            at_station.setdefault(k, {}).setdefault(dest, []).append(sec)
    trips: list[tuple[int, int, int]] = []
    moving: list[tuple[int, int, int]] = []
    for k in range(len(pattern["stations"]) - 1):
        deps = {dest: sorted(secs) for dest, secs in at_station.get(k, {}).items()}
        still = []
        for trip in moving:  # 上一站開出的車：推算它到這站的時間，找最接近的那一筆
            k0, t0, dest = trip
            if dest <= k:
                continue  # 已經到終點
            still.append(trip)
            secs = deps.get(dest)
            if not secs:
                continue
            expect = t0 - offsets[k0][1] + offsets[k][1]
            n = bisect.bisect_left(secs, expect)
            best = min((m for m in (n - 1, n) if 0 <= m < len(secs)), key=lambda m: abs(secs[m] - expect))
            if abs(secs[best] - expect) <= MATCH_S:
                secs.pop(best)
        for dest, secs in deps.items():  # 對不上的：從這站開始的車
            for sec in secs:
                trip = (k, sec, dest)
                trips.append(trip)
                still.append(trip)
        moving = still
    return trips


def day_trips(model: dict, weekday: int) -> None:
    """算出某一天每條路線的每一班車（第一次用到才算，一週最多算 7 次；同樣班表的日子直接共用）。"""
    timetable = model.get("timetable")
    if not timetable or all(weekday in p.get("trips", {}) for p in model["patterns"]):
        return
    sig = tuple(_runs_on(e.get("ServiceDay"), weekday) for e in timetable)
    done = model.setdefault("trip_days", {})
    if sig in done:
        for p in model["patterns"]:
            p.setdefault("trips", {})[weekday] = p.get("trips", {}).get(done[sig], [])
        return
    used: set = set()
    for p in sorted(model["patterns"], key=lambda x: -len(x["stations"])):  # 長的路線先認領，區間車再給短的
        p.setdefault("trips", {})[weekday] = timetable_trips(p, timetable, used, weekday)
    done[sig] = weekday


def build_model(op: str, stations_raw: list, s2s: list, frequency: list, lines_raw: list, shapes_raw: list,
                timetable: list | None = None) -> dict:
    """純計算：把 TDX 的原始資料整理成推估用的路線模型（方便單獨測試）。"""
    warnings: list[str] = []
    stations = {}
    for s in stations_raw:
        pos = s.get("StationPosition") or {}
        lon, lat = pos.get("PositionLon"), pos.get("PositionLat")
        if lon and lat:
            stations[str(s.get("StationID"))] = {"name": zh(s.get("StationName")), "lon": float(lon), "lat": float(lat)}

    line_info = {str(l.get("LineID") or l.get("LineNo") or ""): l for l in lines_raw}
    by_route, by_line = {}, {}
    for r in frequency:
        by_route.setdefault(str(r.get("RouteID") or ""), []).append(r)
        by_line.setdefault(str(r.get("LineID") or r.get("LineNo") or ""), []).append(r)

    shape_lines = []
    for item in shapes_raw:
        shape_lines.extend(parse_wkt_lines(item.get("Geometry")))

    patterns = []
    for p in _patterns(s2s, warnings):
        missing = [sid for sid in p["stations"] if sid not in stations]
        if missing:
            warnings.append(f"{p['route']}：找不到車站座標 {missing[:3]}，略過")
            continue
        bands = _bands_by_day(by_route.get(p["route"]) or by_line.get(p["line"]) or [])
        assumed = not bands
        if assumed:
            warnings.append(f"{p['route']}：沒有班距資料，假設 06:00～24:00 每 8 分鐘一班")
            bands = {d: DEFAULT_BANDS for d in range(7)}
        offsets = _offsets(p)
        info = line_info.get(p["line"], {})
        names = [stations[sid]["name"] for sid in p["stations"]]
        patterns.append({
            "line": p["line"],
            "route": p["route"],
            "stations": p["stations"],
            "names": names,
            "coords": [(stations[sid]["lon"], stations[sid]["lat"]) for sid in p["stations"]],
            "offsets": offsets,
            "duration": offsets[-1][0],
            "bands": bands,
            "assumed_bands": assumed,
            "headsign": names[-1],
            "color": f"#{line_color(op, p['line'], info)}",
            "line_name": zh(info.get("LineName")) or p["line"],
        })

    return {
        "op": op,
        "name": config.METRO_OPERATORS.get(op, op),
        "patterns": patterns,
        "timetable": timetable or [],  # 逐班時刻表（TDX StationTimeTable），用到哪天才算哪天的班次
        "snapper": TrackSnapper(shape_lines),
        "warnings": warnings,
    }


# 一次只準備一個系統，照順序來，先選的系統先出現（免費方案每分鐘只能呼叫 5 次）
_build_locks: dict[int, asyncio.Lock] = {}
_model_tasks: dict[str, asyncio.Task] = {}
MODEL_WAIT_SECONDS = 8.0


async def _model(op: str) -> dict:
    async def build():
        lock = _build_locks.setdefault(id(asyncio.get_running_loop()), asyncio.Lock())
        async with lock:
            return await _build(op)

    return await cache.get_or_fetch(f"metro-model:{op}", DAY, build, error_ttl=300)


def _model_task(op: str) -> asyncio.Task:
    """在背景準備路線模型；已經準備好的話會馬上完成（有快取）。"""
    task = _model_tasks.get(op)
    if task is None or task.done():
        task = asyncio.ensure_future(_model(op))
        task.add_done_callback(lambda t: t.cancelled() or t.exception())
        _model_tasks[op] = task
    return task


async def _build(op: str) -> dict:
    base = "v2/Rail/Metro"
    # 這些資料很少變，存檔一週；Line 不抓，路線名稱從 Shape 取，省一次呼叫
    stations = unwrap(await cached_get(f"{base}/Station/{op}", WEEK, persist=True))
    s2s = unwrap(await cached_get(f"{base}/S2STravelTime/{op}", WEEK, persist=True))
    extras = {}
    for key, endpoint, ttl in (("frequency", "Frequency", WEEK), ("shapes", "Shape", 30 * DAY),
                               ("timetable", "StationTimeTable", WEEK)):
        try:
            extras[key] = unwrap(await cached_get(f"{base}/{endpoint}/{op}", ttl, error_ttl=1800, persist=True))
        except SourceError:
            extras[key] = []  # 少了這些還是能推估，只是比較不準或不沿著軌道
    return await asyncio.to_thread(build_model, op, stations, s2s, extras["frequency"], extras["shapes"], extras["shapes"],
                                   extras["timetable"])


# ---------- 即時到站看板 ----------

def _seconds_of_day(moment: datetime, midnight: datetime) -> float:
    return (moment - midnight).total_seconds()


def parse_board(rows: list, now: datetime) -> list[dict]:
    """整理到站看板：每一筆 = 某站、往某方向、下一班車還有幾秒到。時間都換成「今天午夜起算的秒數」。"""
    midnight = now.replace(hour=0, minute=0, second=0, microsecond=0)
    now_s = _seconds_of_day(now, midnight)
    out = []
    for r in rows:
        try:
            eta = float(r.get("EstimateTime")) * 60  # TDX 以分鐘為單位
        except (TypeError, ValueError):
            continue
        if not 0 <= eta <= 3600:
            continue
        at = now_s
        stamp = r.get("SrcUpdateTime") or r.get("UpdateTime")
        try:
            moment = datetime.fromisoformat(stamp).astimezone(TAIPEI)
            seen = _seconds_of_day(moment, midnight)
            if now_s - 600 <= seen <= now_s + 60:  # 時間戳太舊或在未來就不採用
                at = seen
        except (TypeError, ValueError):
            pass
        out.append({
            "station": str(r.get("StationID") or ""),
            "dest": str(r.get("DestinationStationID") or ""),
            "headsign": zh(r.get("TripHeadSign")) or zh(r.get("DestinationStationName")),
            "line": str(r.get("LineID") or r.get("LineNO") or r.get("LineNo") or ""),
            "eta": eta,
            "at": at,
        })
    return out


async def _board(op: str, now: datetime, model: dict | None = None) -> list[dict] | None:
    """回傳看板資料；沒設定或抓不到就回傳 None（改用時刻表、班距推估）。
    北捷有臺北捷運公司 API 帳號時，用它的秒級「列車到站資訊」（不花 TDX 額度）。"""
    if op == "TRTC" and trtc.enabled():
        try:
            rows = await trtc.board(model or await _model(op), now)
            if rows:
                return rows
        except SourceError:
            pass  # 改用 TDX 看板（有設定的話）或時刻表
    if op not in config.METRO_LIVE_OPERATORS:
        return None
    try:
        raw = await cached_get(f"v2/Rail/Metro/LiveBoard/{op}", tdx.ttl(60, 120), error_ttl=120, background=True)
    except Exception:
        return None
    return parse_board(unwrap(raw), now)


# ---------- 推估（純計算） ----------

def scheduled_departures(pattern: dict, now_s: float, weekday: int) -> list[tuple[float, int]]:
    """依班距，列出「現在還在路上」的班次：(從起點發車的秒數, 班距秒數)。"""
    out = []
    span = pattern["duration"]
    # 也要看昨天的班距：凌晨仍在跑的車屬於前一天的營運日
    for shift, day in ((0, weekday), (-DAY, (weekday - 1) % 7)):
        for start, end, headway in pattern["bands"].get(day, ()):
            start, end = start + shift, end + shift
            lo, hi = max(start, now_s - span), min(end - 1e-6, now_s)
            if hi < lo:
                continue
            t = start + math.ceil((lo - start) / headway) * headway
            while t <= hi:
                out.append((t, headway))
                t += headway
    return out


def timetable_runs(pattern: dict, now_s: float, weekday: int) -> list[tuple[float, int, int]] | None:
    """有逐班時刻表時：(換算成「從路線起點發車」的秒數, 起站索引, 終點索引) 的清單；沒有時刻表回傳 None（改用班距）。
    凌晨還在跑的車屬於前一天的營運日（時刻表把 0～3 點記成 24～27 點）。"""
    trips = pattern.get("trips")
    if not trips or not any(trips.values()):
        return None
    out = []
    for shift, day in ((0, weekday), (-86400, (weekday - 1) % 7)):
        for k0, t_dep, end in trips.get(day, []):
            out.append((t_dep + shift - pattern["offsets"][k0][1], k0, end))
    return out


def locate(offsets: list, elapsed: float):
    """發車後經過 elapsed 秒，列車在哪：(起站索引, 迄站索引, 比例)；不在路上回傳 None。"""
    if elapsed < 0 or elapsed > offsets[-1][0]:
        return None
    for i, (arr, dep) in enumerate(offsets):
        if arr <= elapsed <= dep:
            return i, i, 0.0
        if i + 1 < len(offsets) and dep < elapsed < offsets[i + 1][0]:
            nxt = offsets[i + 1][0]
            return i, i + 1, (elapsed - dep) / (nxt - dep)
    return len(offsets) - 1, len(offsets) - 1, 0.0


def _pick_pattern(patterns: list, row: dict):
    """看板上的一筆屬於哪一條路線、哪個方向。目的地在這一站之後的路線才算同方向。"""
    best, best_score = None, None
    for p in patterns:
        if row["line"] and p["line"] and row["line"] != p["line"]:
            continue
        try:
            i = p["stations"].index(row["station"])
        except ValueError:
            continue
        later = p["stations"][i + 1:]
        if row["dest"]:
            arriving_terminal = row["dest"] == row["station"] and i == len(p["stations"]) - 1
            if row["dest"] not in later and not arriving_terminal:
                continue
            ends_here = p["stations"][-1] == row["dest"]
        else:
            names = p["names"][i + 1:]
            if not row["headsign"] or not any(n and n in row["headsign"] for n in names):
                continue
            ends_here = p["headsign"] in row["headsign"]
        score = (ends_here, len(p["stations"]))  # 終點相同優先，其次選較長的主線
        if best_score is None or score > best_score:
            best, best_score = p, score
    return best


def current_headway(pattern: dict, now_s: float, weekday: int) -> float | None:
    for start, end, headway in pattern["bands"].get(weekday, ()):
        if start <= now_s < end:
            return headway
    for start, end, headway in pattern["bands"].get((weekday - 1) % 7, ()):
        if start <= now_s + DAY < end:
            return headway
    return None


def live_departures(patterns: list, board: list, now_s: float, weekday: int = 0) -> dict[int, list[float]]:
    """由看板反推每條路線上列車的發車時間。回傳 {路線索引: [發車秒數, ...]}。"""
    implied: dict[int, list[float]] = {}
    index = {id(p): k for k, p in enumerate(patterns)}
    for row in board:
        p = _pick_pattern(patterns, row)
        if p is None:
            continue
        i = p["stations"].index(row["station"])
        t0 = row["at"] + row["eta"] - p["offsets"][i][0]
        if t0 > now_s or now_s - t0 > p["duration"] + 60:
            continue  # 還沒從起點出發，或早就到終點了
        implied.setdefault(index[id(p)], []).append(t0)

    result = {}
    for k, values in implied.items():
        headway = current_headway(patterns[k], now_s, weekday)
        gap = min(CLUSTER_SECONDS, headway / 2) if headway else CLUSTER_SECONDS
        values.sort()
        groups = [[values[0]]]
        for v in values[1:]:
            if v - groups[-1][-1] <= gap:
                groups[-1].append(v)
            else:
                groups.append([v])
        result[k] = [median(g) for g in groups]
    return result


def estimate_trains(model: dict, board: list | None, now: datetime) -> list[dict]:
    """算出某個系統目前所有列車的位置。"""
    midnight = now.replace(hour=0, minute=0, second=0, microsecond=0)
    now_s = _seconds_of_day(now, midnight)
    patterns = model["patterns"]
    live = live_departures(patterns, board, now_s, now.weekday()) if board else {}
    lines_on_board = {patterns[k]["line"] for k in live}
    # 看板列出「每一站」下一班車時，每一台在跑的車都會出現在看板上，可以完全由看板推回來
    full_board = model["op"] in config.METRO_FULL_BOARD or any(r.get("full") for r in board or ())

    day_trips(model, now.weekday())
    day_trips(model, (now.weekday() - 1) % 7)  # 凌晨還在跑的是前一天的車
    trains = []
    for k, p in enumerate(patterns):
        runs = [(t0, "live") for t0 in live.get(k, [])]
        trips = timetable_runs(p, now_s, now.weekday())
        if trips is not None and full_board and p["line"] in lines_on_board:
            trips = []  # 這條線看板很完整：只畫看板上的車，不再用時刻表補（避免同一班車畫兩次）
        if trips is not None:  # 有逐班時刻表：每一班都照時刻表放，看板有校正到的那班用看板的
            for t0, start, end in trips:
                if all(abs(t0 - t) > 90 for t, _ in runs):
                    spot = locate(p["offsets"], now_s - t0)
                    if spot and start <= spot[0] < end:  # 區間車只在它自己的起訖站之間
                        trains.append({"pattern": p, "i": spot[0], "j": spot[1], "frac": spot[2], "source": "timetable"})
            for t0, _ in runs:
                spot = locate(p["offsets"], now_s - t0)
                if spot:
                    trains.append({"pattern": p, "i": spot[0], "j": spot[1], "frac": spot[2], "source": "live"})
            continue
        if not (full_board and p["line"] in lines_on_board):
            # 看板不完整（或這條線沒有看板資料）：用班距補上看板沒涵蓋的列車
            for t0, headway in scheduled_departures(p, now_s, now.weekday()):
                if all(abs(t0 - t) > headway / 2 for t, _ in runs):
                    runs.append((t0, "schedule"))
        for t0, source in runs:
            spot = locate(p["offsets"], now_s - t0)
            if spot is None:
                continue
            i, j, frac = spot
            trains.append({"pattern": p, "i": i, "j": j, "frac": frac, "source": source})
    return trains


def to_features(model: dict, trains: list) -> list[dict]:
    features = []
    snapper = model["snapper"]
    for t in trains:
        p, i, j = t["pattern"], t["i"], t["j"]
        coords = p["coords"]
        at_station = i == j
        frac = t["frac"]
        speed = 0.0
        if not at_station:  # 出站加速、進站減速
            run_s = p["offsets"][j][0] - p["offsets"][i][1]
            length = snapper.length(coords[i], coords[j])
            speed = motion.speed_kmh(frac, length, run_s, motion.ACCEL["metro"])
            frac = motion.distance_fraction(frac, length, run_s, motion.ACCEL["metro"])
        lon, lat = snapper.position(coords[i], coords[j], frac)
        if at_station:
            a, b, f = (i, i + 1, 0.02) if i + 1 < len(coords) else (i - 1, i, 0.98)
            heading = snapper.heading(coords[a], coords[b], f) if a >= 0 else None
        else:
            heading = snapper.heading(coords[i], coords[j], frac)
        features.append(point_feature(lon, lat, {
            "system": "metro",
            "bearing": heading,
            "operator": model["op"],
            "operator_name": model["name"],
            "line": p["line"],
            "line_name": p["line_name"],
            "color": p["color"],
            "headsign": p["headsign"],
            "state": AT if at_station else RUN,
            "at": p["names"][i] if at_station else None,
            "prev": None if at_station else p["names"][i],
            "next": None if at_station else p["names"][j],
            "source": t["source"],
            "assumed": p["assumed_bands"],
            "speed": round(speed) if speed is not None else None,
        }))
    return features


# ---------- API ----------

async def positions(operators: list[str] | None = None) -> dict:
    """GET /api/metro/positions 用：回傳各捷運、輕軌系統目前的列車推估位置。"""
    tdx.require()
    ops = [op for op in (operators or list(config.METRO_OPERATORS)) if op in config.METRO_OPERATORS]
    key = ",".join(ops)

    async def compute():
        now = datetime.now(TAIPEI)
        features, summary, warnings, loading = [], {}, [], []
        loop = asyncio.get_running_loop()
        deadline = loop.time() + MODEL_WAIT_SECONDS
        tasks = {op: _model_task(op) for op in ops}
        for op in ops:
            name = config.METRO_OPERATORS[op]
            try:  # 還沒準備好的系統先跳過，下次再來看
                model = await asyncio.wait_for(asyncio.shield(tasks[op]), max(0.05, deadline - loop.time()))
            except asyncio.TimeoutError:
                loading.append(name)
                continue
            except Exception as e:
                warnings.append(f"{name}：{e}")
                continue
            board = await _board(op, now, model)
            trains = estimate_trains(model, board, now)
            # 第一次要把車站投影到線型上，比較花時間，丟到背景執行緒算
            features.extend(await asyncio.to_thread(to_features, model, trains))
            summary[op] = {
                "name": name,
                "live": sum(t["source"] == "live" for t in trains),
                "timetable": sum(t["source"] == "timetable" for t in trains),
                "schedule": sum(t["source"] == "schedule" for t in trains),
                "board": board is not None,
                "board_source": "trtc" if board and board[0].get("source") == "trtc" else ("tdx" if board else None),
            }
            warnings.extend(f"{name} {w}" for w in model["warnings"])
        if not summary and loading:
            raise Loading(f"{'、'.join(loading)}的路線資料下載中")
        if not features and not summary:
            raise SourceError(warnings[0] if warnings else "沒有取得任何捷運資料")
        return collection(features, systems=summary, warnings=warnings, loading=loading,
                          generated=now.isoformat(timespec="seconds"))

    return await cache.get_or_fetch(f"metro-positions:{key}", 10, compute)
