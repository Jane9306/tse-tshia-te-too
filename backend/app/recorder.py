"""資料紀錄器：持續記錄計畫書兩項分析要用的即時資料，存成 CSV（Excel、QGIS 都打得開）。

啟動：docker compose --profile record up -d recorder
查看：docker compose logs -f recorder
停止：docker compose stop recorder

記錄內容（每天一個資料夾，例如 records/2026-12-01/）：
  tra_liveboard.csv      台鐵列車即時動態。只記「有變化」的那一刻，也就是列車到站、離站、誤點改變的時間
  tra_timetable.json     當天的台鐵時刻表（TDX 原始資料）
  youbike_<縣市>.csv      YouBike 各站可借、可還數量，預設每 5 分鐘一次
  youbike_stations_<縣市>.csv  YouBike 站點座標（每天一次）
  metro_board_<系統>.csv  捷運到站看板（選用，見 RECORD_METRO_BOARDS）
不分日期的資料放在 records/static/：台鐵車站、台鐵路線線型。

TDX 呼叫次數（預設設定）：台鐵每分鐘 1 次、YouBike 每 5 分鐘每縣市 1 次，一天約 2,000 次。
注意：TDX 免費方案一個月大約只有 4,500 次，用預設設定 2～3 天就會用完（用完當月就停）。
免費方案可以改成只記台鐵、拉長間隔，例如 RECORD_TRA_SECONDS=180、RECORD_YOUBIKE_CITIES= （留空），
一天約 480 次；要記滿 7 天每分鐘一筆，需要更高的額度（請老師協助或升級方案）。
"""
from __future__ import annotations

import asyncio
import csv
import json
import os
import sys
import time
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from .errors import NotConfigured
from .tdx import WEEK, cached_get, tdx, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")
RECORD_DIR = Path(os.getenv("RECORD_DIR", "records"))


def _list(name: str, default: str) -> list[str]:
    return [x.strip() for x in os.getenv(name, default).split(",") if x.strip()]


TRA_EVERY = int(os.getenv("RECORD_TRA_SECONDS", "60"))
BIKE_EVERY = int(os.getenv("RECORD_YOUBIKE_SECONDS", "300"))
BIKE_CITIES = _list("RECORD_YOUBIKE_CITIES", "Taipei,NewTaipei")
METRO_BOARDS = _list("RECORD_METRO_BOARDS", "")  # 例如 KRTC，每分鐘多 1 次呼叫
METRO_EVERY = int(os.getenv("RECORD_METRO_SECONDS", "60"))

TRA_FIELDS = ["fetched_at", "train_no", "station_id", "station_name", "status", "delay_min", "update_time"]
BIKE_FIELDS = ["fetched_at", "station_uid", "rent", "return", "service_status", "src_update_time"]
BIKE_STATION_FIELDS = ["station_uid", "name", "lat", "lon", "capacity"]
METRO_FIELDS = ["fetched_at", "station_id", "destination_id", "line_id", "estimate_min", "update_time"]


def calls_per_day() -> int:
    """依目前設定估計一天會用掉幾次 TDX 呼叫。"""
    per_day = 86400 / TRA_EVERY + len(BIKE_CITIES) * 86400 / BIKE_EVERY + len(METRO_BOARDS) * 86400 / METRO_EVERY
    return round(per_day + 4)  # 加上每天的時刻表、車站等


FREE_MONTHLY_CALLS = 4500  # 免費方案每月 3 點 × 1,500 次（以 TDX 官網公告為準）


def say(text: str) -> None:
    print(f"[{datetime.now(TAIPEI):%m-%d %H:%M:%S}] {text}", flush=True)


def day_dir(now: datetime) -> Path:
    path = RECORD_DIR / now.date().isoformat()
    path.mkdir(parents=True, exist_ok=True)
    return path


def append_csv(path: Path, fields: list[str], rows: list[dict]) -> None:
    """附加到 CSV 檔；新檔案加上 BOM，Excel 開中文才不會亂碼。"""
    if not rows:
        return
    new = not path.exists()
    with open(path, "a", newline="", encoding="utf-8-sig" if new else "utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=fields, extrasaction="ignore")
        if new:
            writer.writeheader()
        writer.writerows(rows)


def save_json(path: Path, data) -> None:
    tmp = path.with_suffix(".part")
    tmp.write_text(json.dumps(data, ensure_ascii=False), "utf-8")
    tmp.replace(path)


# ---------- 台鐵 ----------

class TraRecorder:
    def __init__(self) -> None:
        self.last: dict[str, tuple] = {}  # 車次 → (車站, 狀態, 誤點)，只記有變化的

    async def static_files(self) -> None:
        static = RECORD_DIR / "static"
        static.mkdir(parents=True, exist_ok=True)
        for name, path in (("tra_stations.json", "v3/Rail/TRA/Station"), ("tra_shape.json", "v3/Rail/TRA/Shape")):
            target = static / name
            if not target.exists():
                save_json(target, await cached_get(path, WEEK, persist=True))  # 網頁抓過就直接用存檔
                say(f"已存 {target}")

    async def timetable(self, now: datetime) -> None:
        target = day_dir(now) / "tra_timetable.json"
        if target.exists():
            return
        date = now.date().isoformat()
        try:  # 指定日期最明確；不行再用「今天」
            raw = await tdx.get(f"v3/Rail/TRA/DailyTrainTimetable/TrainDate/{date}")
        except Exception:
            if now.hour < 3:
                return  # 凌晨的「今天」可能還是前一天的資料，等 03:00 以後再抓
            raw = await tdx.get("v3/Rail/TRA/DailyTrainTimetable/Today")
        if unwrap(raw, "TrainTimetables"):
            save_json(target, raw)
            say(f"已存 {target}")

    async def liveboard(self, now: datetime) -> int:
        raw = await tdx.get("v3/Rail/TRA/TrainLiveBoard")
        stamp = now.isoformat(timespec="seconds")
        rows = []
        for r in unwrap(raw, "TrainLiveBoards"):
            no = str(r.get("TrainNo", "")).strip()
            if not no:
                continue
            state = (str(r.get("StationID")), r.get("TrainStationStatus"), r.get("DelayTime"))
            if self.last.get(no) == state:
                continue
            self.last[no] = state
            rows.append({
                "fetched_at": stamp, "train_no": no, "station_id": state[0], "station_name": zh(r.get("StationName")),
                "status": state[1], "delay_min": state[2], "update_time": r.get("UpdateTime") or "",
            })
        append_csv(day_dir(now) / "tra_liveboard.csv", TRA_FIELDS, rows)
        return len(rows)


# ---------- YouBike ----------

async def record_youbike(city: str, now: datetime) -> int:
    folder = day_dir(now)
    stations_file = folder / f"youbike_stations_{city}.csv"
    if not stations_file.exists():
        rows = []
        for s in unwrap(await cached_get(f"v2/Bike/Station/City/{city}", WEEK, persist=True)):
            pos = s.get("StationPosition") or {}
            rows.append({"station_uid": s.get("StationUID"), "name": zh(s.get("StationName")),
                         "lat": pos.get("PositionLat"), "lon": pos.get("PositionLon"), "capacity": s.get("BikesCapacity")})
        append_csv(stations_file, BIKE_STATION_FIELDS, rows)

    stamp = now.isoformat(timespec="seconds")
    rows = [{
        "fetched_at": stamp, "station_uid": a.get("StationUID"), "rent": a.get("AvailableRentBikes"),
        "return": a.get("AvailableReturnBikes"), "service_status": a.get("ServiceStatus"),
        "src_update_time": a.get("SrcUpdateTime") or a.get("UpdateTime") or "",
    } for a in unwrap(await tdx.get(f"v2/Bike/Availability/City/{city}"))]
    append_csv(folder / f"youbike_{city}.csv", BIKE_FIELDS, rows)
    return len(rows)


# ---------- 捷運到站看板（選用） ----------

async def record_metro_board(op: str, now: datetime) -> int:
    stamp = now.isoformat(timespec="seconds")
    rows = [{
        "fetched_at": stamp, "station_id": r.get("StationID"), "destination_id": r.get("DestinationStationID"),
        "line_id": r.get("LineID") or r.get("LineNO"), "estimate_min": r.get("EstimateTime"),
        "update_time": r.get("SrcUpdateTime") or r.get("UpdateTime") or "",
    } for r in unwrap(await tdx.get(f"v2/Rail/Metro/LiveBoard/{op}"))]
    append_csv(day_dir(now) / f"metro_board_{op}.csv", METRO_FIELDS, rows)
    return len(rows)


# ---------- 主迴圈 ----------

async def run_job(label: str, coro) -> str:
    try:
        return f"{label} {await coro}"
    except NotConfigured:
        raise
    except Exception as e:  # 一項失敗不影響其他項，下一輪再試
        return f"{label} 失敗（{e}）"


async def main() -> int:
    try:
        tdx.require()
    except NotConfigured as e:
        say(str(e))
        return 1
    RECORD_DIR.mkdir(parents=True, exist_ok=True)
    say(f"開始記錄到 {RECORD_DIR.resolve()}：台鐵每 {TRA_EVERY} 秒、"
        f"YouBike（{'、'.join(BIKE_CITIES) or '無'}）每 {BIKE_EVERY} 秒"
        + (f"、捷運看板（{'、'.join(METRO_BOARDS)}）每 {METRO_EVERY} 秒" if METRO_BOARDS else ""))
    daily = calls_per_day()
    say(f"這個設定一天大約用掉 {daily:,} 次 TDX 呼叫。")
    if tdx.slow():
        days = FREE_MONTHLY_CALLS / daily
        say(f"提醒：如果是 TDX 免費方案（每月約 {FREE_MONTHLY_CALLS:,} 次），大約 {days:.1f} 天就會用完，"
            "而且網頁也會一起停。可以拉長 RECORD_TRA_SECONDS、清空 RECORD_YOUBIKE_CITIES，"
            "或請老師協助取得更高的額度。用量可以到 TDX 會員中心的「使用統計」查看。")

    tra = TraRecorder()
    last_run: dict[str, float] = {}

    def due(key: str, every: int) -> bool:
        if time.monotonic() - last_run.get(key, -1e9) >= every:
            last_run[key] = time.monotonic()
            return True
        return False

    while True:
        started = time.monotonic()
        now = datetime.now(TAIPEI)
        notes = []
        try:
            if due("static", 6 * 3600):
                notes.append(await run_job("台鐵車站與線型", tra.static_files()))
            if due("timetable", 600):
                notes.append(await run_job("台鐵時刻表", tra.timetable(now)))
            if due("tra", TRA_EVERY):
                notes.append(await run_job("台鐵變動", tra.liveboard(now)))
            if BIKE_CITIES and due("bike", BIKE_EVERY):
                for city in BIKE_CITIES:
                    notes.append(await run_job(f"YouBike {city}", record_youbike(city, now)))
            if METRO_BOARDS and due("metro", METRO_EVERY):
                for op in METRO_BOARDS:
                    notes.append(await run_job(f"看板 {op}", record_metro_board(op, now)))
        except NotConfigured as e:
            say(str(e))
            return 1
        notes = [n for n in notes if not n.endswith(" None")]
        if notes:
            say("；".join(notes))
        await asyncio.sleep(max(1.0, min(TRA_EVERY, BIKE_EVERY, METRO_EVERY) - (time.monotonic() - started)))


if __name__ == "__main__":
    try:
        sys.exit(asyncio.run(main()))
    except KeyboardInterrupt:
        pass
