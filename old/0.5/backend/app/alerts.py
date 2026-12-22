"""營運通阻（ALERT）：臺鐵、高鐵、捷運的異常通知，例如「颱風停駛」「某區間單線雙向行車」。

DB Navigator 很重要的一個功能就是把異常放在最前面。TDX 有三種來源：
  臺鐵 v3/Rail/TRA/Alert、高鐵 v2/Rail/THSR/AlertInfo、捷運 v2/Rail/Metro/Alert/{系統}

為了省 TDX 次數：只在打開看板、行程時才查「用得到的那幾家」，結果快取 5～15 分鐘，所有人共用。
查到的通阻順手存進資料庫（ALERT 與受影響車站 alert_station）。
"""
from __future__ import annotations

import hashlib
import re
from datetime import datetime
from zoneinfo import ZoneInfo

from . import config, history
from .cache import cache
from .db import db
from .tdx import cached_get, tdx, unwrap, zh

TAIPEI = ZoneInfo("Asia/Taipei")
STATUS_TEXT = {0: "停駛", 1: "正常", 2: "異常"}


def source(operator: str) -> tuple[str, str] | None:
    """營運單位 → (TDX 路徑, 車站代碼開頭)。"""
    if operator == "TRA":
        return "v3/Rail/TRA/Alert", "tra:"
    if operator == "THSR":
        return "v2/Rail/THSR/AlertInfo", "thsr:"
    if operator in config.METRO_OPERATORS:
        return f"v2/Rail/Metro/Alert/{operator}", f"metro:{operator}:"
    return None


def _text(value) -> str:
    if isinstance(value, dict):
        return zh(value)
    return str(value or "").strip()


def _status(value) -> int | None:
    if isinstance(value, bool):
        return None
    try:
        return int(value)
    except (TypeError, ValueError):
        text = _text(value)
        if "停" in text:
            return 0
        if "正常" in text:
            return 1
        return 2 if text else None


def parse_alerts(operator: str, raw) -> list[dict]:
    """把三種格式整理成一樣的樣子。只有「標題」是一定要有的。"""
    src = source(operator)
    prefix = src[1] if src else ""
    out = []
    for a in unwrap(raw, "Alerts"):
        title = _text(a.get("Title"))
        if not title:
            continue
        start, end = a.get("StartTime"), a.get("EndTime")
        aid = str(a.get("AlertID") or a.get("ID") or "").strip() or hashlib.sha1(f"{title}{start}".encode()).hexdigest()[:12]
        scope = a.get("Scope") or {}
        stations = []
        for s in scope.get("Stations") or []:
            sid = str(s.get("StationID") or "").strip()
            if sid:
                stations.append(prefix + sid)
        for sec in scope.get("LineSections") or []:  # 受影響區間：至少記下起訖兩站
            for key in ("StartingStationID", "EndingStationID"):
                if sec.get(key):
                    stations.append(prefix + str(sec[key]))
        out.append({
            "id": f"{operator}:{aid}",
            "operator": operator,
            "title": title,
            "description": _text(a.get("Description") or a.get("Content")) or None,
            "status": _status(a.get("Status")),
            "start": start or None,
            "end": end or None,
            "url": a.get("AlertURL") or a.get("URL") or None,
            "updated": a.get("UpdateTime") or a.get("PublishTime") or a.get("SrcUpdateTime"),
            "stations": sorted(set(stations)),
        })
    return out


def is_active(alert: dict, now: datetime | None = None) -> bool:
    """還沒結束、而且不是「全線正常」的通知才要顯示。"""
    if alert.get("status") == 1:
        return False
    now = now or datetime.now(TAIPEI)
    end = history.parse_time(alert.get("end"))
    if end and end < now:
        return False
    start = history.parse_time(alert.get("start"))
    return not (start and start > now)


ALERT_SQL = """
INSERT INTO alert (alert_id, operator_id, title, description, status, start_time, end_time, url, update_time)
SELECT $1::text, $2::text, $3::text, $4::text, $5::smallint, $6::timestamptz, $7::timestamptz, $8::text, $9::timestamptz
WHERE EXISTS (SELECT 1 FROM operator WHERE operator_id = $2::text)
ON CONFLICT (alert_id) DO UPDATE SET
    title = EXCLUDED.title, description = EXCLUDED.description, status = EXCLUDED.status,
    start_time = EXCLUDED.start_time, end_time = EXCLUDED.end_time, url = EXCLUDED.url, update_time = EXCLUDED.update_time
"""
ALERT_STATION_DELETE = "DELETE FROM alert_station WHERE alert_id = ANY($1::text[])"
ALERT_STATION_SQL = """
INSERT INTO alert_station (alert_id, place_id)
SELECT $1::text, $2::text WHERE EXISTS (SELECT 1 FROM alert WHERE alert_id = $1::text)
ON CONFLICT DO NOTHING
"""


async def _save(items: list[dict]) -> None:
    if not items or not db.ready:
        return
    now = datetime.now(TAIPEI)
    try:
        async with db.transaction() as conn:
            await conn.executemany(ALERT_SQL, [
                (a["id"], a["operator"], a["title"], a["description"], a["status"], history.parse_time(a["start"]),
                 history.parse_time(a["end"]), a["url"], history.parse_time(a["updated"]) or now) for a in items])
            await conn.execute(ALERT_STATION_DELETE, [a["id"] for a in items])
            await conn.executemany(ALERT_STATION_SQL, [(a["id"], p) for a in items for p in a["stations"]])
    except Exception as e:  # noqa: BLE001 — 存不進去不影響顯示
        history.errors.append(f"營運通阻：{e.__class__.__name__}：{str(e)[:120]}")


async def fetch(operator: str) -> list[dict]:
    """某一家的通阻（全部，含已恢復正常的）。拿不到就當作沒有，不影響看板。"""
    src = source(operator)
    if not src or not tdx.configured:
        return []

    async def get():
        items = parse_alerts(operator, await cached_get(src[0], tdx.ttl(300, 900), error_ttl=600))
        await _save(items)
        return items

    try:
        return await cache.get_or_fetch(f"alerts:{operator}", tdx.ttl(300, 900), get, error_ttl=600)
    except Exception:  # noqa: BLE001
        return []


def public(alert: dict) -> dict:
    """給前端的格式：加上營運單位名稱、嚴重程度。"""
    names = {"TRA": "臺鐵", "THSR": "高鐵", **config.METRO_OPERATORS}
    return {"id": alert["id"], "operator": names.get(alert["operator"], alert["operator"]), "title": alert["title"],
            "description": clean(alert["description"]), "level": "stop" if alert["status"] == 0 else "warn",
            "start": alert["start"], "end": alert["end"], "url": alert["url"]}


def operator_of(place_id: str) -> str | None:
    kind, _, rest = place_id.partition(":")
    if kind == "tra":
        return "TRA"
    if kind == "thsr":
        return "THSR"
    if kind == "metro":
        return rest.split(":", 1)[0]
    return None


def relevant(alerts: list[dict], place_ids: set[str]) -> list[dict]:
    """全線的通知（沒有列出車站）一律顯示；有列出車站的，只顯示跟這幾站有關的。"""
    out = []
    for a in alerts:
        if not is_active(a):
            continue
        if not a["stations"] or place_ids & set(a["stations"]):
            out.append(public(a))
    return out


async def for_places(place_ids: set[str]) -> list[dict]:
    """看板用：這幾個站（轉乘站區就是站區裡的軌道車站）的營運單位有沒有異常。"""
    operators = {op for op in (operator_of(p) for p in place_ids) if op}
    found = []
    for op in sorted(operators):
        found += relevant(await fetch(op), place_ids)
    return found


NEAREST_METRO_SQL = """
SELECT id FROM place
WHERE kind IN ('metro', 'lightrail') AND ST_DWithin(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography, 400)
ORDER BY ST_Distance(geom, ST_SetSRID(ST_MakePoint($2, $1), 4326)::geography) LIMIT 1
"""


async def for_legs(legs: list[dict]) -> list[dict]:
    """行程用：行程裡搭到的臺鐵、高鐵、捷運有沒有異常。捷運是哪一家，用上車站的位置查資料庫。"""
    operators = set()
    for leg in legs:
        mode = leg.get("mode")
        if mode == "tra":
            operators.add("TRA")
        elif mode == "thsr":
            operators.add("THSR")
        elif mode in ("metro", "lightrail") and db.ready:
            start = leg.get("from") or {}
            if start.get("lat") is not None and start.get("lon") is not None:
                rows = await db.fetch(NEAREST_METRO_SQL, float(start["lat"]), float(start["lon"]))
                if rows:
                    operators.add(operator_of(rows[0]["id"]))
    found = []
    for op in sorted(o for o in operators if o):
        # 行程不知道確切的車站代碼，只顯示全線的通知和停駛
        found += [public(a) for a in await fetch(op) if is_active(a) and (not a["stations"] or a["status"] == 0)]
    return found


def clean(text: str | None, limit: int = 240) -> str | None:
    """通阻說明常常很長、還有多餘的空白，整理一下。"""
    if not text:
        return None
    text = re.sub(r"\s+", " ", text).strip()
    return text if len(text) <= limit else text[: limit - 1] + "…"
