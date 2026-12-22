"""營運通阻：三種 TDX 格式整理成一樣，只顯示還在發生、跟這一站有關的。"""
import asyncio

from _support import fake_tdx
from app import alerts, boards

TRA = {"Alerts": [
    {"AlertID": "A1", "Title": "颱風停駛", "Description": "全線  停駛", "Status": 0,
     "Scope": {"Stations": [], "LineSections": []}, "StartTime": "2026-12-10T00:00:00+08:00", "EndTime": "2099-01-01T00:00:00+08:00"},
    {"AlertID": "A2", "Title": "七堵-八堵單線雙向", "Status": 2,
     "Scope": {"LineSections": [{"StartingStationID": "0920", "EndingStationID": "0930"}]}},
    {"AlertID": "A3", "Title": "全線營運正常", "Status": 1},
    {"AlertID": "A4", "Title": "已結束", "Status": 2, "EndTime": "2020-01-01T00:00:00+08:00"},
]}
THSR = [{"Title": "營運正常", "Description": "", "Status": "正常"}]


def test_parse_and_filter():
    items = alerts.parse_alerts("TRA", TRA)
    assert [a["id"] for a in items] == ["TRA:A1", "TRA:A2", "TRA:A3", "TRA:A4"]
    assert items[1]["stations"] == ["tra:0920", "tra:0930"]
    active = [a["id"] for a in items if alerts.is_active(a)]
    assert active == ["TRA:A1", "TRA:A2"]
    near = alerts.relevant(items, {"tra:0920"})
    assert [a["title"] for a in near] == ["颱風停駛", "七堵-八堵單線雙向"]
    far = alerts.relevant(items, {"tra:1000"})
    assert [a["title"] for a in far] == ["颱風停駛"] and far[0]["level"] == "stop" and far[0]["description"] == "全線 停駛"
    thsr = alerts.parse_alerts("THSR", THSR)
    assert thsr[0]["status"] == 1 and not alerts.is_active(thsr[0])


def test_board_shows_alerts():
    fake_tdx({
        "v3/Rail/TRA/Alert": TRA,
        "v3/Rail/TRA/Station": {"Stations": [{"StationID": "1000", "StationName": {"Zh_tw": "臺北"},
                                              "StationPosition": {"PositionLon": 121.5170, "PositionLat": 25.0478}}]},
        "v3/Rail/TRA/DailyTrainTimetable/Today": {"TrainTimetables": []},
        "v3/Rail/TRA/TrainLiveBoard": {"TrainLiveBoards": []},
    })
    board = asyncio.run(boards.board("tra:1000"))
    assert [a["title"] for a in board["alerts"]] == ["颱風停駛"]
    assert board["place"]["name"] == "臺北"
