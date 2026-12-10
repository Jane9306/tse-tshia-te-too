"""資料紀錄器與分析一（台鐵推估誤差）的測試。"""
import asyncio
import csv
import json
import tempfile
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from _support import fake_tdx

from app import analyze_tra, recorder

TAIPEI = ZoneInfo("Asia/Taipei")


def _read(path):
    with open(path, encoding="utf-8-sig", newline="") as f:
        return list(csv.DictReader(f))


def test_recorder_writes_only_changes():
    async def run():
        with tempfile.TemporaryDirectory() as tmp:
            recorder.RECORD_DIR = Path(tmp)
            board = {"TrainLiveBoards": [
                {"TrainNo": "152", "StationID": "1010", "StationName": {"Zh_tw": "萬華"}, "TrainStationStatus": 1, "DelayTime": 2}]}
            fake_tdx({
                "v3/Rail/TRA/TrainLiveBoard": board,
                "v2/Bike/Station/City/Taipei": [{"StationUID": "TPE1", "StationName": {"Zh_tw": "臺大"},
                                                 "StationPosition": {"PositionLon": 121.5, "PositionLat": 25.0}, "BikesCapacity": 20}],
                "v2/Bike/Availability/City/Taipei": [{"StationUID": "TPE1", "AvailableRentBikes": 3,
                                                      "AvailableReturnBikes": 17, "ServiceStatus": 1}],
            })
            now = datetime(2026, 12, 1, 8, 0, tzinfo=TAIPEI)
            tra = recorder.TraRecorder()
            assert await tra.liveboard(now) == 1
            assert await tra.liveboard(now) == 0  # 沒變化就不寫
            board["TrainLiveBoards"][0]["TrainStationStatus"] = 2
            assert await tra.liveboard(now) == 1
            rows = _read(Path(tmp) / "2026-12-01" / "tra_liveboard.csv")
            assert [r["status"] for r in rows] == ["1", "2"] and rows[0]["station_name"] == "萬華"

            assert await recorder.record_youbike("Taipei", now) == 1
            stations = _read(Path(tmp) / "2026-12-01" / "youbike_stations_Taipei.csv")
            assert stations[0]["name"] == "臺大" and stations[0]["capacity"] == "20"
            assert _read(Path(tmp) / "2026-12-01" / "youbike_Taipei.csv")[0]["rent"] == "3"

    asyncio.run(run())


def _write_records(root: Path):
    """一班車：臺北 08:00 開 → 萬華 08:10 到、08:11 開 → 板橋 08:30 到。實際一路誤點 2～3 分鐘。"""
    static = root / "static"
    static.mkdir(parents=True)
    (static / "tra_stations.json").write_text(json.dumps({"Stations": [
        {"StationID": "1000", "StationName": {"Zh_tw": "臺北"}, "StationPosition": {"PositionLon": 121.0, "PositionLat": 25.0}},
        {"StationID": "1010", "StationName": {"Zh_tw": "萬華"}, "StationPosition": {"PositionLon": 121.0, "PositionLat": 25.1}},
        {"StationID": "1020", "StationName": {"Zh_tw": "板橋"}, "StationPosition": {"PositionLon": 121.1, "PositionLat": 25.1}},
    ]}), "utf-8")
    (static / "tra_shape.json").write_text(json.dumps({"Shapes": [
        {"Geometry": "LINESTRING(121.0 25.0, 121.0 25.1, 121.1 25.1)"}]}), "utf-8")
    day = root / "2026-12-01"
    day.mkdir()
    (day / "tra_timetable.json").write_text(json.dumps({"TrainTimetables": [
        {"TrainInfo": {"TrainNo": "152", "TrainTypeName": {"Zh_tw": "區間車"}},
         "StopTimes": [
             {"StopSequence": 1, "StationID": "1000", "StationName": {"Zh_tw": "臺北"}, "ArrivalTime": "08:00", "DepartureTime": "08:00"},
             {"StopSequence": 2, "StationID": "1010", "StationName": {"Zh_tw": "萬華"}, "ArrivalTime": "08:10", "DepartureTime": "08:11"},
             {"StopSequence": 3, "StationID": "1020", "StationName": {"Zh_tw": "板橋"}, "ArrivalTime": "08:30", "DepartureTime": "08:30"}]},
    ]}), "utf-8")
    rows = [
        ("08:00:30", "1000", 2, 2),  # 臺北開出，誤點 2 分
        ("08:12:00", "1010", 0, 2),  # 萬華進站：預定 08:10，實際 08:12
        ("08:12:40", "1010", 1, 2),  # 同一站的第二筆，不重複計算
        ("08:13:10", "1010", 2, 3),  # 萬華開出，誤點變 3 分
        ("08:33:00", "1020", 1, 3),  # 板橋到站：預定 08:30，實際 08:33
        ("08:40:00", "9999", 1, 0),  # 時刻表沒有的站，略過
    ]
    with open(day / "tra_liveboard.csv", "w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=recorder.TRA_FIELDS)
        w.writeheader()
        for clock, station, status, delay in rows:
            w.writerow({"fetched_at": f"2026-12-01T{clock}+08:00", "train_no": "152", "station_id": station,
                        "status": status, "delay_min": delay})


def test_tra_error_analysis():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        _write_records(root)
        assert analyze_tra.main(["--records", str(root), "--min-n", "1"]) == 0
        events = _read(root / "analysis" / "tra_error_events.csv")
        assert [(e["station"], e["err_min_a"], e["err_min_b"]) for e in events] == [("萬華", "2.0", "0.0"), ("板橋", "3.0", "0.0")]
        assert events[0]["err_m_b"] == "0"  # 加上誤點：08:12 推估剛好在萬華
        assert int(events[0]["err_m_a"]) > 0  # 只用時刻表：以為已經開往板橋
        summary = {(s["group"], s["method"][0]): s for s in _read(root / "analysis" / "tra_error_summary.csv")}
        assert summary[("全部", "A")]["mean_abs_min"] == "2.5" and summary[("全部", "B")]["mean_abs_min"] == "0.0"
        assert ("區間", "A") in summary
        seg = json.loads((root / "analysis" / "tra_error_segments.geojson").read_text("utf-8"))
        names = sorted((f["properties"]["from"], f["properties"]["to"]) for f in seg["features"])
        assert names == [("臺北", "萬華"), ("萬華", "板橋")]
        assert len(seg["features"][0]["geometry"]["coordinates"]) == 21
