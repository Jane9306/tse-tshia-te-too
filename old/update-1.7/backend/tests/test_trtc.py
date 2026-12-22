"""臺北捷運公司 API（trtc.py）的測試：用文件裡的回應格式，不連網路。"""
import asyncio
import html
import json

from _support import fake_tdx, reset_cache
from test_gtfs import metro_fixture
from test_metro import WED_0800, timetable_entry

from app import config, metro, trtc
from app.errors import SourceError


def row(station, dest, countdown, when="2026-11-25 07:59:50"):
    return {"TrainNumber": "", "StationName": station, "DestinationName": dest, "CountDown": countdown, "NowDateTime": when}


def soap_before(rows):  # 文件範例：JSON 在 XML 前面
    return (json.dumps(rows, ensure_ascii=False) + '\r\n<?xml version="1.0" encoding="utf-8"?>'
            '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            '<getTrackInfoResponse xmlns="http://tempuri.org/" /></soap:Body></soap:Envelope>')


def soap_inside(rows):  # 標準 SOAP：JSON 包在 <getTrackInfoResult> 裡
    return ('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            '<soap:Body><getTrackInfoResponse xmlns="http://tempuri.org/"><getTrackInfoResult>'
            + html.escape(json.dumps(rows, ensure_ascii=False)) +
            '</getTrackInfoResult></getTrackInfoResponse></soap:Body></soap:Envelope>')


def test_extract_json_both_formats():
    rows = [row("松山機場站", "南港展覽館站", "列車進站")]
    assert trtc.extract_json(soap_before(rows)) == rows
    assert trtc.extract_json(soap_inside(rows)) == rows
    try:
        trtc.extract_json('<?xml version="1.0"?><soap:Envelope><soap:Body><getTrackInfoResponse /></soap:Body></soap:Envelope>')
        raise AssertionError("應該要報錯")
    except SourceError:
        pass


def test_countdown_seconds():
    assert trtc.countdown_seconds("列車進站") == 0
    assert trtc.countdown_seconds("01:28") == 88
    assert trtc.countdown_seconds("1:02:03") == 3723
    assert trtc.countdown_seconds("末班車已過") is None and trtc.countdown_seconds("") is None


def test_parse_track_names_and_shared_stations():
    rows = [row("中山國中站", "南港展覽館站", "01:28"),
            row("忠孝復興站", "南港展覽館站", "02:00"),   # 文湖線、板南線都有 → 看前後：文湖線
            row("大安站", "動物園站", "00:30"),           # 大安有文湖、淡水信義；往動物園只有文湖線
            row("國父紀念館站", "南港展覽館站", "03:00"),
            row("忠孝復興站", "南港展覽館站", "04:00"),   # 前後是板南線
            row("市政府站", "南港展覽館站", "05:00"),
            row("台北 101/世貿站", "象山站", "列車進站"),
            row("臺北車站", "淡水站", "00:45"),
            row("某某站", "淡水站", "00:45"),             # 對不到的站名跳過
            row("淡水站", "象山站", "末班車已過")]
    out = trtc.parse_track(rows, WED_0800)
    assert [(r["station"], r["dest"]) for r in out] == [
        ("BR12", "BR24"), ("BR10", "BR24"), ("BR09", "BR01"), ("BL17", "BL23"), ("BL15", "BL23"), ("BL18", "BL23"),
        ("R03", "R02"), ("R10", "R28")]
    assert out[0]["eta"] == 88 and out[0]["at"] == 7 * 3600 + 59 * 60 + 50 and out[0]["full"]
    assert out[6]["eta"] == 0 and out[1]["headsign"] == "南港展覽館"


def model_with_timetable():
    data = metro_fixture()
    shapes = [{"LineID": "BL", "Geometry": "LINESTRING(121.41 25.0, 121.42 25.0, 121.43 25.0, 121.44 25.0)"}]
    tt = [timetable_entry("BL01", "BL04", ["07:55", "07:58", "07:59"])]
    return metro.build_model("TRTC", data["stations"], data["s2s"], data["frequency"], data["lines"], shapes, tt)


def test_full_board_replaces_timetable():
    model = model_with_timetable()
    fwd = model["patterns"][0]
    before = [t for t in metro.estimate_trains(model, None, WED_0800) if t["pattern"] is fwd]
    assert len(before) == 3 and all(t["source"] == "timetable" for t in before)
    # 北捷 API：一台車 60 秒後到永寧（BL02）→ 這條線只畫這一台，時刻表的車不再補上
    board = trtc.parse_track([row("永寧站", "海山站", "01:00", "2026-11-25 08:00:00")], WED_0800, model)
    trains = [t for t in metro.estimate_trains(model, board, WED_0800) if t["pattern"] is fwd]
    assert [(t["i"], t["j"], t["source"]) for t in trains] == [(0, 1, "live")]


def test_board_uses_trtc_and_falls_back():
    fake_tdx({})
    model = model_with_timetable()
    sent = []

    async def post(url, body, action):
        sent.append((url, body, action))
        return soap_before([row("永寧站", "海山站", "01:00", "2026-11-25 08:00:00")])

    config.TRTC_USERNAME, config.TRTC_PASSWORD = "me@ntu.edu.tw", "p<&>w"
    trtc._post = post
    rows = asyncio.run(metro._board("TRTC", WED_0800, model))
    assert rows and rows[0]["source"] == "trtc" and rows[0]["station"] == "BL02"
    url, body, action = sent[0]
    assert url.endswith("/TrackInfo.asmx") and action == "getTrackInfo"
    assert "<passWord>p&lt;&amp;&gt;w</passWord>" in body and "<getTrackInfo " in body  # 密碼有跳脫

    reset_cache()
    config.TRTC_USERNAME, config.TRTC_PASSWORD = "me@ntu.edu.tw", "p<&>w"

    async def broken(url, body, action):
        raise SourceError("臺北捷運 API 回應 HTTP 500")

    trtc._post = broken
    assert asyncio.run(metro._board("TRTC", WED_0800, model)) is None  # 改用時刻表
    assert "500" in trtc.status()["error"]
    reset_cache()


def test_check_hides_credentials():
    fake_tdx({})
    config.TRTC_USERNAME, config.TRTC_PASSWORD = "me@ntu.edu.tw", "secret-pass"

    async def post(url, body, action):
        return soap_inside([row("永寧站", "海山站", "01:00"), row("某某站", "淡水站", "00:10")])

    trtc._post = post
    result = asyncio.run(trtc.check())
    text = json.dumps(result, ensure_ascii=False)
    assert result["ok"] and result["rows"] == 2 and result["mapped"] == 1 and result["unknown_names"] == ["某某站"]
    assert "secret-pass" not in text and "me@ntu.edu.tw" not in text
    reset_cache()
    assert asyncio.run(trtc.check())["ok"] is False  # 沒設定帳號
