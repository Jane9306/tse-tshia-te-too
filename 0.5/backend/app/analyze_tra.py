"""分析一：台鐵列車位置推估的誤差。

用紀錄器存下的資料，比較兩種推估方式：
  A. 只用時刻表：假設每班車都準點。
  B. 加上即時誤點：用列車「上一次回報」的誤點分鐘數，推算它何時到下一站。
     這正是地圖在兩站之間推算列車位置的方式。

「真實到站時間」= 台鐵即時動態第一次回報這班車「進站中」或「在站上」的時間。
紀錄器每分鐘抓一次，所以真實時間的精度約 1 分鐘。

執行（紀錄至少一天後）：
    docker compose run --rm recorder python -m app.analyze_tra
    docker compose run --rm recorder python -m app.analyze_tra --from 2026-12-01 --to 2026-12-07

輸出到 records/analysis/：
  tra_error_events.csv      每一次到站一列：預定時間、實際時間、兩種方法的誤差
  tra_error_summary.csv     整體與各車種的統計
  tra_error_segments.geojson  每個站間區段的平均誤差，沿鐵路畫成線，可以放進 QGIS 或本專案地圖
"""
from __future__ import annotations

import argparse
import csv
import json
import statistics
import sys
import unicodedata
from datetime import date, datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from . import rail
from .geo import TrackSnapper, collection, distance_m, line_feature
from .gtfs_builder import tra_class
from .recorder import RECORD_DIR

TAIPEI = ZoneInfo("Asia/Taipei")
MATCH_WINDOW = 180  # 實際和預定差超過 3 小時，視為對錯車（停駛、加班車或跨日）


# ---------- 讀檔 ----------

def load_days(root: Path, start: date | None, end: date | None) -> dict[date, dict]:
    days = {}
    for folder in sorted(p for p in root.iterdir() if p.is_dir()):
        try:
            d = date.fromisoformat(folder.name)
        except ValueError:
            continue
        if (start and d < start) or (end and d > end):
            continue
        tt, board = folder / "tra_timetable.json", folder / "tra_liveboard.csv"
        if not tt.exists() or not board.exists():
            continue
        trains = rail.parse_timetable(json.loads(tt.read_text("utf-8")), "tra")
        with open(board, encoding="utf-8-sig", newline="") as f:
            rows = list(csv.DictReader(f))
        days[d] = {"trains": {t["no"]: t for t in trains}, "rows": rows}
    return days


# ---------- 計算 ----------

def position_at(train: dict, minute: float, delay: float, stations: dict, snapper: TrackSnapper):
    """推估列車在 minute 時的位置；還沒發車就放在起站，已經到終點就放在終點。"""
    stops = train["stops"]
    spot = rail.estimate(stops, minute, delay)
    if spot is None:
        stop = stops[0] if minute - delay < stops[0]["dep"] else stops[-1]
        st = stations.get(stop["id"])
        return (st["lon"], st["lat"]) if st else None
    i, j, frac = spot[:3]
    a, b = stations.get(stops[i]["id"]), stations.get(stops[j]["id"])
    if not a or not b:
        return None
    return snapper.position((a["lon"], a["lat"]), (b["lon"], b["lat"]), frac)


def arrival_events(days: dict) -> list[dict]:
    """從即時動態紀錄找出每一次到站，配對到時刻表。"""
    reports = []  # 全部紀錄依時間排序：(時間, 車次, 車站, 狀態, 誤點)
    for rows in (d["rows"] for d in days.values()):
        for r in rows:
            try:
                moment = datetime.fromisoformat(r["fetched_at"]).astimezone(TAIPEI)
                status = int(r["status"])
            except (KeyError, TypeError, ValueError):
                continue
            try:
                delay = float(r.get("delay_min") or 0)
            except ValueError:
                delay = 0.0
            reports.append((moment, r["train_no"], r["station_id"], status, delay))
    reports.sort()

    events, seen, last = [], set(), {}
    for moment, no, station, status, delay in reports:
        previous = last.get(no)
        last[no] = (moment, station, delay)
        if status not in (0, 1):  # 只看「進站中」「在站上」
            continue
        match = None
        for service_day in (moment.date(), moment.date() - timedelta(days=1)):
            train = days.get(service_day, {}).get("trains", {}).get(no)
            if not train:
                continue
            midnight = datetime.combine(service_day, datetime.min.time(), TAIPEI)
            minute = (moment - midnight).total_seconds() / 60
            for k, stop in enumerate(train["stops"]):
                if stop["id"] == station and abs(minute - stop["arr"]) <= MATCH_WINDOW:
                    if match is None or abs(minute - stop["arr"]) < abs(match[2] - match[1]["stops"][match[3]]["arr"]):
                        match = (service_day, train, minute, k)
        if match is None:
            continue
        service_day, train, minute, k = match
        key = (service_day, no, station)
        if key in seen or k == 0:
            continue  # 同一站只算第一次回報；起站沒有「上一站」可比
        seen.add(key)
        prev_delay = None
        if previous and previous[1] != station and (moment - previous[0]).total_seconds() < 3 * 3600:
            prev_delay = previous[2]
        events.append({"day": service_day, "train": train, "k": k, "minute": minute, "prev_delay": prev_delay})
    return events


def analyse(days: dict, stations: dict, snapper: TrackSnapper) -> list[dict]:
    rows = []
    for e in arrival_events(days):
        train, k, minute = e["train"], e["k"], e["minute"]
        stop, prev_stop = train["stops"][k], train["stops"][k - 1]
        st = stations.get(stop["id"])
        if not st:
            continue
        truth = (st["lon"], st["lat"])
        row = {
            "date": e["day"].isoformat(),
            "train_no": train["no"],
            "train_class": tra_class(train["type"]),
            "from_station_id": prev_stop["id"],
            "from_station": prev_stop["name"],
            "station_id": stop["id"],
            "station": stop["name"],
            "scheduled": _clock(stop["arr"]),
            "actual": _clock(minute),
            "err_min_a": round(minute - stop["arr"], 2),
            "prev_delay_min": e["prev_delay"],
        }
        pos_a = position_at(train, minute, 0.0, stations, snapper)
        row["err_m_a"] = round(distance_m(pos_a, truth)) if pos_a else None
        if e["prev_delay"] is not None:
            row["err_min_b"] = round(minute - (stop["arr"] + e["prev_delay"]), 2)
            pos_b = position_at(train, minute, e["prev_delay"], stations, snapper)
            row["err_m_b"] = round(distance_m(pos_b, truth)) if pos_b else None
        else:
            row["err_min_b"] = row["err_m_b"] = None
        rows.append(row)
    return rows


def _clock(minute: float) -> str:
    m = int(round(minute))
    return f"{m // 60:02d}:{m % 60:02d}"


def _stats(values: list[float]) -> dict:
    values = sorted(abs(v) for v in values if v is not None)
    if not values:
        return {"n": 0}
    p90 = values[min(len(values) - 1, int(round(0.9 * (len(values) - 1))))]
    return {"n": len(values), "mean": round(statistics.fmean(values), 2),
            "median": round(statistics.median(values), 2), "p90": round(p90, 2)}


def summarise(rows: list[dict]) -> list[dict]:
    groups = {"全部": rows}
    for r in rows:
        groups.setdefault(r["train_class"], []).append(r)
    out = []
    for name, items in groups.items():
        for method, label in (("a", "A 只用時刻表"), ("b", "B 加上即時誤點")):
            t = _stats([r[f"err_min_{method}"] for r in items])
            m = _stats([r[f"err_m_{method}"] for r in items])
            within = [abs(r[f"err_min_{method}"]) <= 1 for r in items if r[f"err_min_{method}"] is not None]
            out.append({
                "group": name, "method": label, "n": t["n"],
                "mean_abs_min": t.get("mean"), "median_abs_min": t.get("median"), "p90_abs_min": t.get("p90"),
                "mean_abs_m": m.get("mean"), "median_abs_m": m.get("median"), "p90_abs_m": m.get("p90"),
                "within_1min_pct": round(100 * sum(within) / len(within), 1) if within else None,
            })
    return out


def segments(rows: list[dict], stations: dict, snapper: TrackSnapper, min_n: int = 3) -> dict:
    """每個站間區段（上一站 → 這一站）的平均誤差，沿鐵路線型畫成線。"""
    groups: dict[tuple, list] = {}
    for r in rows:
        groups.setdefault((r["from_station_id"], r["station_id"]), []).append(r)
    features = []
    for (a_id, b_id), items in groups.items():
        a, b = stations.get(a_id), stations.get(b_id)
        if not a or not b or len(items) < min_n:
            continue
        pa, pb = (a["lon"], a["lat"]), (b["lon"], b["lat"])
        pts = [snapper.position(pa, pb, f / 20) for f in range(21)]
        ta = _stats([r["err_min_a"] for r in items])
        tb = _stats([r["err_min_b"] for r in items])
        ma = _stats([r["err_m_a"] for r in items])
        mb = _stats([r["err_m_b"] for r in items])
        features.append(line_feature(pts, {
            "from": a["name"], "to": b["name"], "n": len(items),
            "mean_abs_min_a": ta.get("mean"), "mean_abs_min_b": tb.get("mean"),
            "mean_abs_m_a": ma.get("mean"), "mean_abs_m_b": mb.get("mean"),
            "improvement_min": round(ta["mean"] - tb["mean"], 2) if ta.get("mean") is not None and tb.get("mean") is not None else None,
        }))
    return collection(features)


# ---------- 主程式 ----------

def write_csv(path: Path, rows: list[dict]) -> None:
    if not rows:
        return
    with open(path, "w", newline="", encoding="utf-8-sig") as f:
        writer = csv.DictWriter(f, fieldnames=list(rows[0]))
        writer.writeheader()
        writer.writerows(rows)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="分析一：台鐵列車位置推估誤差")
    parser.add_argument("--records", type=Path, default=RECORD_DIR, help="紀錄資料夾（預設 records）")
    parser.add_argument("--from", dest="start", type=date.fromisoformat, help="開始日期，例如 2026-12-01")
    parser.add_argument("--to", dest="end", type=date.fromisoformat, help="結束日期，例如 2026-12-07")
    parser.add_argument("--min-n", type=int, default=3, help="區段至少要有幾次到站才畫進地圖")
    args = parser.parse_args(argv)

    static = args.records / "static"
    if not (static / "tra_stations.json").exists():
        print(f"找不到 {static / 'tra_stations.json'}，請先執行紀錄器（見 README「資料紀錄」）")
        return 1
    stations = rail.parse_stations(json.loads((static / "tra_stations.json").read_text("utf-8")), "tra")
    shape_file = static / "tra_shape.json"
    shape = rail.parse_shape(json.loads(shape_file.read_text("utf-8")), "tra") if shape_file.exists() else []
    snapper = TrackSnapper(shape)

    days = load_days(args.records, args.start, args.end)
    if not days:
        print("指定期間內沒有同時有時刻表和即時動態紀錄的日子")
        return 1
    print(f"讀取 {len(days)} 天：{min(days)} ～ {max(days)}")

    rows = analyse(days, stations, snapper)
    if not rows:
        print("沒有找到可以配對的到站紀錄")
        return 1
    summary = summarise(rows)

    out = args.records / "analysis"
    out.mkdir(parents=True, exist_ok=True)
    write_csv(out / "tra_error_events.csv", rows)
    write_csv(out / "tra_error_summary.csv", summary)
    (out / "tra_error_segments.geojson").write_text(
        json.dumps(segments(rows, stations, snapper, args.min_n), ensure_ascii=False), "utf-8")

    print(f"\n共 {len(rows)} 次到站（誤差都取絕對值）\n")
    widths = (8, 16, 7, 14, 12, 10, 16, 11)
    print(_row(("分組", "方法", "次數", "平均誤差(分)", "中位數(分)", "90%(分)", "平均誤差(公尺)", "1分內(%)"), widths))
    for s in summary:
        print(_row((s["group"], s["method"], s["n"], _fmt(s["mean_abs_min"]), _fmt(s["median_abs_min"]),
                    _fmt(s["p90_abs_min"]), _fmt(s["mean_abs_m"]), _fmt(s["within_1min_pct"])), widths))
    print(f"\n結果存在 {out}")
    return 0


def _width(text: str) -> int:
    return sum(2 if unicodedata.east_asian_width(ch) in "WF" else 1 for ch in text)


def _row(cells, widths) -> str:
    """中文字在終端機佔兩格，手動補空白才對得齊。"""
    out = []
    for k, (cell, w) in enumerate(zip(cells, widths)):
        text = str(cell)
        gap = " " * max(w - _width(text), 1)
        out.append(text + gap if k < 2 else gap + text)
    return "".join(out)


def _fmt(v) -> str:
    return "—" if v is None else f"{v:,}"


if __name__ == "__main__":
    sys.exit(main())
