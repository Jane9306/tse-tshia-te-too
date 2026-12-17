"""臺北捷運公司會員 API（要申請帳號密碼）：「列車到站資訊」TrackInfo。

一次呼叫就有北捷每一站、每個方向下一班車的「目的地」和「還有幾分幾秒到」（秒級，比 TDX 看板準）。
程式把它換成 metro.py 原本吃的「到站看板」格式，所以地圖上的列車位置、車站看板都會自動改用它。

帳號密碼放在 .env 的 TRTC_USERNAME、TRTC_PASSWORD，不要上傳 GitHub、不要給別人。
依臺北捷運公司 API 使用規範，帳號密碼不得提供第三方使用。
說明文件：臺北捷運公司 API 說明文件（測試方法），「八、列車到站資訊」。
"""
from __future__ import annotations

import html
import json
import re
from datetime import datetime
from xml.sax.saxutils import escape

import httpx

from . import config
from .cache import cache
from .errors import SourceError

TRACK_URL = "https://api.metro.taipei/metroapi/TrackInfo.asmx"
TTL = 20  # 秒；整個北捷一次抓完，所有使用者共用

# 臺北捷運公司提供的車站代碼表（STATIONCODE → 站名）。TDX 的北捷車站代碼也是這一套。
CODE_TABLE = """
BR01 動物園 BR02 木柵 BR03 萬芳社區 BR04 萬芳醫院 BR05 辛亥 BR06 麟光 BR07 六張犁 BR08 科技大樓 BR09 大安
BR10 忠孝復興 BR11 南京復興 BR12 中山國中 BR13 松山機場 BR14 大直 BR15 劍南路 BR16 西湖 BR17 港墘 BR18 文德
BR19 內湖 BR20 大湖公園 BR21 葫洲 BR22 東湖 BR23 南港軟體園區 BR24 南港展覽館
R02 象山 R03 台北101/世貿 R04 信義安和 R05 大安 R06 大安森林公園 R07 東門 R08 中正紀念堂 R09 台大醫院 R10 台北車站
R11 中山 R12 雙連 R13 民權西路 R14 圓山 R15 劍潭 R16 士林 R17 芝山 R18 明德 R19 石牌 R20 唭哩岸 R21 奇岩 R22 北投
R22A 新北投 R23 復興崗 R24 忠義 R25 關渡 R26 竹圍 R27 紅樹林 R28 淡水
G01 新店 G02 新店區公所 G03 七張 G03A 小碧潭 G04 大坪林 G05 景美 G06 萬隆 G07 公館 G08 台電大樓 G09 古亭
G10 中正紀念堂 G11 小南門 G12 西門 G13 北門 G14 中山 G15 松江南京 G16 南京復興 G17 台北小巨蛋 G18 南京三民 G19 松山
O01 南勢角 O02 景安 O03 永安市場 O04 頂溪 O05 古亭 O06 東門 O07 忠孝新生 O08 松江南京 O09 行天宮 O10 中山國小
O11 民權西路 O12 大橋頭 O13 台北橋 O14 菜寮 O15 三重 O16 先嗇宮 O17 頭前庄 O18 新莊 O19 輔大 O20 丹鳳 O21 迴龍
O50 三重國小 O51 三和國中 O52 徐匯中學 O53 三民高中 O54 蘆洲
BL01 頂埔 BL02 永寧 BL03 土城 BL04 海山 BL05 亞東醫院 BL06 府中 BL07 板橋 BL08 新埔 BL09 江子翠 BL10 龍山寺
BL11 西門 BL12 台北車站 BL13 善導寺 BL14 忠孝新生 BL15 忠孝復興 BL16 忠孝敦化 BL17 國父紀念館 BL18 市政府
BL19 永春 BL20 後山埤 BL21 昆陽 BL22 南港 BL23 南港展覽館
"""

_http: httpx.AsyncClient | None = None
_state: dict = {}


def enabled() -> bool:
    return bool(config.TRTC_USERNAME and config.TRTC_PASSWORD)


def status() -> dict:
    return {"configured": enabled(), **{k: v for k, v in _state.items() if k in ("rows", "mapped", "error", "updated")}}


def norm(name) -> str:
    """站名比對用：去空白、臺→台、去掉結尾的「站」（但「台北車站」本身要保留）。"""
    s = re.sub(r"\s", "", str(name or "")).replace("臺", "台")
    if s.endswith("站") and not s.endswith("車站"):
        s = s[:-1]
    return s


def _prefix(code: str) -> str:
    m = re.match(r"[A-Z]+", code)
    return m.group(0) if m else code


def name_index(model: dict | None = None) -> tuple[dict[str, set[str]], dict[str, str]]:
    """站名 → 車站代碼（轉乘站有好幾個）；車站代碼 → 顯示用站名（優先用 TDX 的寫法）。"""
    by_name: dict[str, set[str]] = {}
    names: dict[str, str] = {}
    tokens = CODE_TABLE.split()
    for code, name in zip(tokens[0::2], tokens[1::2]):
        by_name.setdefault(norm(name), set()).add(code)
        names[code] = name
    for p in (model or {}).get("patterns", []):
        for code, name in zip(p["stations"], p["names"]):
            if name:
                by_name.setdefault(norm(name), set()).add(code)
                names[code] = name
    return by_name, names


# ---------- 呼叫 API ----------

def soap_body(method: str, username: str, password: str) -> str:
    return ('<?xml version="1.0" encoding="utf-8"?>'
            '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
            'xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            f'<soap:Body><{method} xmlns="http://tempuri.org/">'
            f'<userName>{escape(username)}</userName><passWord>{escape(password)}</passWord>'
            f'</{method}></soap:Body></soap:Envelope>')


def extract_json(text: str):
    """回應的 JSON 可能在 XML 前面（文件裡的範例），也可能包在 <getTrackInfoResult> 裡面。"""
    m = re.search(r"<(\w+)Result>(.*?)</\1Result>", text, re.S)
    if m and m.group(2).strip():
        return json.loads(html.unescape(m.group(2)))
    head = text.split("<?xml", 1)[0].strip()
    if head:
        return json.loads(head)
    m = re.search(r"\[.*\]", text, re.S)
    if m:
        return json.loads(m.group(0))
    raise SourceError("臺北捷運 API 回應裡找不到資料（帳號密碼錯誤或服務暫停）")


async def _post(url: str, body: str, action: str) -> str:
    global _http
    if _http is None:
        _http = httpx.AsyncClient(timeout=20.0, headers={"User-Agent": "taiwan-transit-map/0.2"})
    try:
        resp = await _http.post(url, content=body.encode("utf-8"), headers={
            "Content-Type": "text/xml; charset=utf-8", "SOAPAction": f'"http://tempuri.org/{action}"'})
    except Exception as err:  # noqa: BLE001  （錯誤訊息不會帶出帳號密碼）
        raise SourceError(f"連不上臺北捷運 API：{type(err).__name__}") from err
    if resp.status_code >= 400:
        raise SourceError(f"臺北捷運 API 回應 HTTP {resp.status_code}")
    return resp.text


async def close() -> None:
    global _http
    if _http is not None:
        await _http.aclose()
        _http = None


async def track_info() -> list[dict]:
    """全北捷的「列車到站資訊」原始資料（20 秒內共用一份）。"""
    if not enabled():
        raise SourceError("沒有設定臺北捷運 API 帳號密碼")

    async def fetch():
        text = await _post(TRACK_URL, soap_body("getTrackInfo", config.TRTC_USERNAME, config.TRTC_PASSWORD), "getTrackInfo")
        data = extract_json(text)
        if not isinstance(data, list):
            raise SourceError("臺北捷運 API 回應格式不對")
        return data

    try:
        rows = await cache.get_or_fetch("trtc:track", TTL, fetch, error_ttl=60, background=True, max_stale=90)
    except SourceError as err:
        _state["error"] = str(err)
        raise
    _state.pop("error", None)
    return rows


# ---------- 換成到站看板格式 ----------

def countdown_seconds(text) -> float | None:
    s = str(text or "").strip()
    if not s:
        return None
    if "進站" in s or "到站" in s:
        return 0.0
    parts = s.split(":")
    if all(p.strip().isdigit() for p in parts) and 1 < len(parts) <= 3:
        sec = 0
        for p in parts:
            sec = sec * 60 + int(p)
        return float(sec)
    return None  # 「末班車已過」之類


def _pairs(station: set[str], dest: set[str]) -> list[tuple[str, str]]:
    return sorted((s, d) for s in station for d in dest if _prefix(s) == _prefix(d))


def parse_track(rows: list[dict], now: datetime, model: dict | None = None) -> list[dict]:
    """TrackInfo → metro.parse_board 的格式。每一筆：哪一站、往哪個終點、幾秒後到、這個時間是什麼時候量的。
    「忠孝復興往南港展覽館」文湖線、板南線都有，用前後幾筆（同一條線通常排在一起）判斷是哪一條。"""
    by_name, names = name_index(model)
    midnight = now.replace(hour=0, minute=0, second=0, microsecond=0)
    now_s = (now - midnight).total_seconds()
    items = []
    for r in rows:
        eta = countdown_seconds(r.get("CountDown"))
        if eta is None or eta > 3600:
            continue
        pairs = _pairs(by_name.get(norm(r.get("StationName")), set()), by_name.get(norm(r.get("DestinationName")), set()))
        if not pairs:
            continue
        at = now_s
        try:
            seen = datetime.fromisoformat(str(r.get("NowDateTime")).replace("/", "-").strip())
            seen_s = seen.hour * 3600 + seen.minute * 60 + seen.second
            if now_s - 600 <= seen_s <= now_s + 60:
                at = float(seen_s)
        except ValueError:
            pass
        items.append({"pairs": pairs, "eta": eta, "at": at})
    # 只有一個可能的先定案；有兩個可能的，看前後最近一筆定案的是哪條線
    lines = [_prefix(it["pairs"][0][0]) if len(it["pairs"]) == 1 else None for it in items]
    out = []
    for k, it in enumerate(items):
        pair = it["pairs"][0]
        if len(it["pairs"]) > 1:
            near = [lines[j] for j in sorted(range(len(items)), key=lambda j: abs(j - k)) if lines[j]]
            pick = next((p for line in near for p in it["pairs"] if _prefix(p[0]) == line), None)
            if pick is None:
                continue
            pair = pick
        station, dest = pair
        out.append({"station": station, "dest": dest, "headsign": names.get(dest, ""), "line": "",
                    "eta": it["eta"], "at": it["at"], "source": "trtc", "full": True})
    return out


async def board(model: dict, now: datetime) -> list[dict]:
    rows = await track_info()
    out = parse_track(rows, now, model)
    _state.update(rows=len(rows), mapped=len(out), updated=now.isoformat(timespec="seconds"))
    return out


async def check() -> dict:
    """GET /api/trtc/check：確認帳號密碼能不能用、站名對不對得起來（不會顯示帳號密碼）。"""
    if not enabled():
        return {"ok": False, "message": "還沒在 .env 設定 TRTC_USERNAME、TRTC_PASSWORD"}
    try:
        rows = await track_info()
    except SourceError as err:
        return {"ok": False, "message": str(err)}
    by_name, _ = name_index()
    unknown = sorted({str(r.get(k)) for r in rows for k in ("StationName", "DestinationName")
                      if r.get(k) and norm(r.get(k)) not in by_name})
    from .metro import TAIPEI
    parsed = parse_track(rows, datetime.now(TAIPEI))
    return {"ok": True, "rows": len(rows), "mapped": len(parsed), "unknown_names": unknown[:20],
            "countdowns": sorted({str(r.get("CountDown")) for r in rows})[:15], "sample": rows[:3]}
