"""即時大眾運輸轉乘地圖：後端入口（API Gateway）。

這個伺服器做三件事：
1. 代替前端呼叫 TDX 等資料來源（金鑰只放在伺服器，不會流到瀏覽器）
2. 跨運具路線規劃（TDX 旅運規劃）、地點搜尋（PostGIS）
3. 把各家格式不同的即時資料，統一轉成 GeoJSON 給地圖使用

啟動後打開 http://localhost:8000/docs 可以直接測試每支 API。
"""
from __future__ import annotations

import asyncio
import mimetypes
import os
from contextlib import asynccontextmanager
from datetime import datetime
from pathlib import Path
from typing import Literal
from zoneinfo import ZoneInfo

import httpx
from fastapi import Body, FastAPI, HTTPException, Query
from fastapi.middleware.gzip import GZipMiddleware
from fastapi.responses import FileResponse, HTMLResponse
from fastapi.staticfiles import StaticFiles

from . import alerts, boards, catalog, config, flights, geocode, googlemaps, history, maas, metro, places, rail, seed, shapes, taipei_bus, transit, trtc
from .db import db
from .errors import Loading, NotConfigured, SourceError
from .ships import tracker
from .tdx import tdx

# 讓瀏覽器認得 App 設定檔（manifest）的格式
mimetypes.add_type("application/manifest+json", ".webmanifest")

# 前端建置好的檔案（npm run build 產生的 frontend/dist）；沒有的話只提供 API
STATIC_DIR = Path(os.getenv("STATIC_DIR", Path(__file__).resolve().parents[2] / "frontend" / "dist"))
_background: set[asyncio.Task] = set()


def _in_background(coro) -> None:
    task = asyncio.ensure_future(coro)
    _background.add(task)
    task.add_done_callback(lambda t: (_background.discard(t), t.cancelled() or t.exception()))


@asynccontextmanager
async def lifespan(app: FastAPI):
    tracker.start()  # 有設定 AIS 金鑰才會真的連線
    _in_background(seed.auto_seed())  # 建立（或更新）車站資料庫
    _in_background(seed.keep_fresh())  # 換日時更新時刻表
    yield
    await tracker.stop()
    await tdx.close()
    await tdx.store.close()
    await db.close()
    await flights.close()
    await geocode.close()
    await taipei_bus.close()
    await trtc.close()


app = FastAPI(title="即時大眾運輸轉乘地圖 API", version="0.4.0", lifespan=lifespan)
app.add_middleware(GZipMiddleware, minimum_size=1024)


# 第一次向 TDX 抓資料可能要好幾分鐘（免費方案每分鐘只能呼叫 5 次）。
# 超過這個秒數就先回覆「還在載入」，工作留在背景繼續跑，前端過一下再來拿。
WAIT_SECONDS = float(os.getenv("API_WAIT_SECONDS", "20"))
_pending: dict[str, asyncio.Task] = {}


def _loading_message(prefix: str = "") -> str:
    queued = tdx.limiter.waiting()
    rate = tdx.limiter.per_minute()
    text = prefix or "正在向 TDX 下載資料"
    if queued:
        text += f"，還有 {queued} 筆在排隊（每分鐘最多 {rate} 筆，大約 {max(1, round(queued / rate))} 分鐘）"
    return text + "。下載過的資料會存起來，之後就很快"


async def _run(coro, key: str | None = None):
    """統一處理錯誤，讓前端拿到看得懂的中文訊息。
    key：同一種請求共用一個背景工作，前端重試時接著等，不會重新排隊。"""
    if key:
        task = _pending.get(key)
        if task is None or task.done():
            task = asyncio.ensure_future(coro)
            _pending[key] = task
            task.add_done_callback(lambda t: t.cancelled() or t.exception())  # 避免「例外沒人處理」警告
        else:
            coro.close()  # 已經有人在抓了，這個用不到
        coro = asyncio.wait_for(asyncio.shield(task), WAIT_SECONDS)
    try:
        return await coro
    except asyncio.TimeoutError as e:
        raise HTTPException(status_code=503, detail={"loading": True, "message": _loading_message()}) from e
    except Loading as e:
        raise HTTPException(status_code=503, detail={"loading": True, "message": _loading_message(str(e))}) from e
    except NotConfigured as e:
        raise HTTPException(status_code=503, detail=str(e)) from e
    except SourceError as e:
        raise HTTPException(status_code=502, detail=str(e)) from e
    except httpx.HTTPError as e:
        raise HTTPException(status_code=502, detail=f"連不上資料來源（{e.__class__.__name__}），請稍後再試") from e


def _check_city(city: str) -> None:
    if city not in config.CITIES:
        raise HTTPException(status_code=400, detail=f"不認得的縣市代碼：{city}")


@app.get("/api/trtc/check", summary="檢查臺北捷運 API 帳號能不能用（不會顯示帳號密碼）")
async def trtc_check():
    return await trtc.check()


@app.get("/api/status", summary="哪些資料來源已經設定好")
async def status():
    return {
        "tdx": tdx.configured,
        "tdx_rate_per_minute": tdx.limiter.per_minute(),
        "tdx_queue": tdx.limiter.waiting(),
        "tdx_calls": tdx.usage.summary(),  # 這台伺服器自己算的次數，官方數字以 TDX 會員中心為準
        "ais": tracker.configured,
        "ais_state": tracker.state,
        "opensky_account": flights.has_account(),
        "redis": await tdx.store.status(),
        "postgis": db.state if db.url else "未設定",
        "google_maps": googlemaps.configured(),
        "city_bus_open": taipei_bus.status(),
        "trtc": trtc.status(),  # 臺北捷運公司 API：有沒有設定、上次抓到幾筆  # 雙北公車開放資料：能不能用、站牌代碼跟 TDX 對不對得起來
        "database": catalog.progress.summary(),
    }


@app.get("/api/db", summary="車站資料庫：建置進度、每張表的筆數")
async def database():
    return {
        "postgis": db.state if db.url else "未設定",
        "google_maps": googlemaps.configured(),
        "progress": catalog.progress.summary(),
        "tables": await history.table_counts() if db.ready else {},
        "history_hours": history.KEEP_HOURS,
        "history_errors": history.errors,
        "scope": {"cities": catalog.DB_CITIES, "metro": catalog.DB_METRO_OPERATORS},
    }


@app.get("/api/bus", summary="公車即時位置（GPS）")
async def bus(city: str = Query("Taipei", description="縣市代碼，例如 Taipei、Kaohsiung")):
    _check_city(city)
    return await _run(transit.bus_positions(city), f"bus:{city}")


@app.get("/api/bike", summary="YouBike 站點與即時車數")
async def bike(city: str = Query("Taipei", description="縣市代碼，例如 Taipei、Taichung")):
    _check_city(city)
    return await _run(transit.bike_stations(city), f"bike:{city}")


@app.get("/api/rail/positions", summary="台鐵、高鐵列車位置（推算）")
async def rail_positions(system: Literal["tra", "thsr"] = "tra"):
    return await _run(rail.positions(system), f"rail:{system}")


def _operators(operators: str | None, city: str | None) -> list[str] | None:
    """operators 優先；沒給就看 city（只抓那一區的捷運）；都沒給就是全部（None）。"""
    if operators:
        ops = [o.strip() for o in operators.split(",") if o.strip()]
        unknown = [o for o in ops if o not in config.METRO_OPERATORS]
        if unknown:
            raise HTTPException(status_code=400, detail=f"不認得的營運單位代碼：{', '.join(unknown)}")
        return ops
    if city:
        _check_city(city)
        return config.metro_operators_for(city)
    return None


@app.get("/api/rail/train", summary="點臺鐵、高鐵列車：這班車的停靠站、預估時間和路線")
async def rail_train(system: str = Query("tra", pattern="^(tra|thsr)$"), no: str = Query(..., min_length=1, max_length=8)):
    return await _run(rail.train(system, no.strip()), f"train:{system}:{no}")


@app.get("/api/metro/positions", summary="捷運、輕軌列車位置（推估，部分系統用到站看板校正）")
async def metro_positions(
    operators: str | None = Query(None, description="營運單位代碼，逗號分隔，例如 KRTC,KLRT"),
    city: str | None = Query(None, description="縣市代碼：只顯示那一區的捷運、輕軌，例如 Kaohsiung"),
):
    ops = _operators(operators, city)
    if ops == []:  # 這個縣市沒有捷運
        return {"type": "FeatureCollection", "features": [], "systems": {}, "warnings": []}
    return await _run(metro.positions(ops), f"metro:{','.join(ops or ['all'])}")


@app.get("/api/lines", summary="鐵道、捷運、輕軌路線與車站")
async def lines(
    operators: str | None = Query(None, description="捷運、輕軌營運單位代碼，逗號分隔"),
    city: str | None = Query(None, description="縣市代碼：捷運、輕軌只畫那一區；台鐵、高鐵都會畫"),
):
    ops = _operators(operators, city)
    return await _run(rail.network(ops), f"lines:{','.join(ops) if ops is not None else 'all'}")


@app.get("/api/flights", summary="台灣周邊飛機位置（ADS-B）")
async def flight_positions():
    return await _run(flights.flights())


@app.get("/api/ships", summary="台灣周邊船舶位置（AIS）")
async def ships():
    if not tracker.configured:
        raise HTTPException(status_code=503, detail="尚未設定 AISSTREAM_API_KEY，所以看不到船舶位置（設定方式見 README）")
    return tracker.geojson()


# ---------- 路線規劃與地點搜尋 ----------

def _moment(when: str | None) -> datetime | None:
    if not when:
        return None
    try:
        moment = datetime.fromisoformat(when)
    except ValueError as e:
        raise HTTPException(status_code=400, detail="時間格式不對，例如 2026-12-05T08:30") from e
    taipei = ZoneInfo("Asia/Taipei")
    return moment.replace(tzinfo=taipei) if moment.tzinfo is None else moment.astimezone(taipei)


@app.get("/api/journeys", summary="跨運具路線規劃（TDX 旅運規劃）")
async def journeys(
    from_lat: float = Query(..., ge=20.5, le=27), from_lon: float = Query(..., ge=117.5, le=123.5),
    to_lat: float = Query(..., ge=20.5, le=27), to_lon: float = Query(..., ge=117.5, le=123.5),
    when: str | None = Query(None, description="時間，例如 2026-12-05T08:30；不填就是現在出發"),
    arrive_by: bool = Query(False, description="true = when 是希望抵達的時間"),
    count: int = Query(5, ge=1, le=15, description="最多幾個方案（TDX 一次給不夠會自動多問幾次）"),
    modes: str | None = Query(None, pattern=r"^\d{1,2}(,\d{1,2})*$", description="只搭哪些運具：3 高鐵、4 臺鐵、5 公車、6 捷運、7 輕軌、8 渡輪、9 纜車"),
    bike: bool = Query(False, description="頭尾兩段騎 YouBike"),
    min_transfer: int = Query(0, ge=0, le=30, description="轉乘至少留幾分鐘（扣掉走路）"),
):
    moment = _moment(when)
    result = await _run(maas.plan((from_lat, from_lon), (to_lat, to_lon), moment, arrive_by, count,
                                  modes=modes, bike=bike, min_transfer=min_transfer))
    try:  # 路線規劃沒給票價的段落，用資料庫的票價表補上
        await asyncio.wait_for(boards.fill_fares(result["journeys"]), 15)
    except Exception:  # noqa: BLE001
        pass
    return result


@app.post("/api/journeys/live", summary="行程每一段的即時資訊（公車到站、捷運下一班、臺鐵誤點、YouBike 車數、票種）與營運通阻")
async def journeys_live(body: dict = Body(..., examples=[{"legs": [{"mode": "bus", "line": "307",
                        "from": {"name": "公館", "lat": 25.0147, "lon": 121.5343}, "to": {"name": "臺北車站", "lat": 25.0465, "lon": 121.5170}}]}])):
    legs = body.get("legs") if isinstance(body, dict) else None
    if not isinstance(legs, list) or len(legs) > 20:
        raise HTTPException(status_code=400, detail="legs 要是行程段落的清單（最多 20 段）")
    clean = [l for l in legs if isinstance(l, dict) and isinstance(l.get("from"), dict) and isinstance(l.get("to"), dict)]
    if len(clean) != len(legs):
        raise HTTPException(status_code=400, detail="每一段都要有 from、to")
    result = await _run(boards.journey_live(clean))
    return {**result, "generated": datetime.now(ZoneInfo("Asia/Taipei")).isoformat(timespec="seconds")}


@app.post("/api/journeys/shape", summary="行程每一段的詳細路線（公車路線線型、沿著鐵路和捷運），打開行程時才查")
async def journeys_shape(body: dict = Body(..., examples=[{"legs": [{"mode": "bus", "line": "1062",
                                                                       "geometry": [[121.56, 25.04], [121.84, 25.10]]}]}])):
    legs = body.get("legs") or []
    if not isinstance(legs, list) or len(legs) > 20:
        raise HTTPException(status_code=400, detail="legs 要是最多 20 段的清單")
    clean = [{"mode": str(l.get("mode") or ""), "line": str(l.get("line") or "")[:40],
              "geometry": [p for p in (l.get("geometry") or [])[:400] if isinstance(p, list) and len(p) == 2]}
             for l in legs if isinstance(l, dict)]
    return {"geometry": await shapes.journey_geometry(clean)}


@app.get("/api/alerts", summary="營運通阻：臺鐵、高鐵、捷運的異常通知")
async def alert_list(operators: str = Query("TRA,THSR,TRTC", description="營運單位代碼，逗號分隔：TRA、THSR、TRTC、NTMC……")):
    ops = [o.strip() for o in operators.split(",") if o.strip()]
    if not ops or len(ops) > 10 or any(alerts.source(o) is None for o in ops):
        raise HTTPException(status_code=400, detail="營運單位代碼不正確，例如 TRA,THSR,TRTC")
    found = []
    for op in ops:
        found += [alerts.public(a) for a in await alerts.fetch(op) if alerts.is_active(a)]
    return {"alerts": found}


@app.get("/api/board", summary="站點即時看板：臺鐵、高鐵、捷運、公車站牌、YouBike、轉乘站區")
async def board(id: str = Query(..., min_length=3, max_length=120, description="站點代碼，例如 tra:1000、metro:TRTC:BL12、bus:TPE15386、hub-tra-1000")):
    return await _run(boards.board(id), f"board:{id}")


@app.get("/api/bus/route", summary="點公車：這條路線（這個方向）的線型和沿途站牌")
async def bus_route(
    city: str = Query(...), route_id: str = Query(..., min_length=3, max_length=40),
    route: str = Query(..., min_length=1, max_length=40, description="路線名稱，例如 307、紅30"),
    direction: int = Query(0, ge=0, le=1),
    plate: str | None = Query(None, max_length=20, description="車牌：加上這台車到每一站的預估時間"),
):
    _check_city(city)
    return await _run(transit.bus_route(city, route_id, route, direction, plate),
                      f"busroute:{route_id}:{direction}:{plate or ''}")


@app.get("/api/bus/timetable", summary="公車路線動態：兩個方向每一站還有幾分鐘到、車子在哪（像「台灣等公車」）")
async def bus_timetable(
    route: str = Query(..., min_length=1, max_length=40), city: str | None = None, route_id: str | None = Query(None, max_length=40),
    lat: float | None = Query(None, ge=20.5, le=27), lon: float | None = Query(None, ge=117.5, le=123.5),
):
    if city:
        _check_city(city)
    near = (lat, lon) if lat is not None and lon is not None else None
    return await _run(transit.bus_timetable(route, city, route_id, near), f"bustable:{route}:{city}:{route_id}:{near}")


@app.get("/api/basemap/google", summary="Google 地圖底圖的圖磚網址（需要 GOOGLE_MAPS_API_KEY）")
async def google_basemap(type: str = Query("roadmap", pattern="^(roadmap|satellite)$")):
    if not googlemaps.configured():
        raise HTTPException(status_code=404, detail="還沒設定 Google 地圖金鑰（.env 的 GOOGLE_MAPS_API_KEY）")
    return await _run(googlemaps.basemap(type), f"google:{type}")


@app.get("/api/bus/trail", summary="公車最近的行駛軌跡（資料庫 BUS_POSITION）")
async def bus_trail(plate: str = Query(..., min_length=2, max_length=20), minutes: int = Query(30, ge=5, le=360)):
    if not db.ready:
        raise HTTPException(status_code=503, detail="資料庫還沒連上，沒有軌跡紀錄")
    points = await history.bus_trail(plate, minutes)
    return {"plate": plate, "points": points}


@app.get("/api/journeys/raw", summary="除錯用：TDX 旅運規劃的原始回應")
async def journeys_raw(
    from_lat: float = Query(..., ge=20.5, le=27), from_lon: float = Query(..., ge=117.5, le=123.5),
    to_lat: float = Query(..., ge=20.5, le=27), to_lon: float = Query(..., ge=117.5, le=123.5),
    when: str | None = None, arrive_by: bool = False, count: int = Query(3, ge=1, le=10),
):
    params, raw = await _run(maas.fetch_raw((from_lat, from_lon), (to_lat, to_lon), _moment(when), arrive_by, count))
    return {"query": params, "response": raw}


@app.get("/api/places/search", summary="地點搜尋：車站、站點（PostGIS），找不到再查地址、地標")
async def place_search(
    q: str = Query(..., min_length=1, max_length=60, description="例如 公館、台中車站、臺灣大學"),
    limit: int = Query(8, ge=1, le=20),
    geocode_: bool = Query(False, alias="geocode", description="true = 也查地址、地標（比較慢）"),
):
    try:
        result = await _run(places.search(q, limit), f"places:{q}:{limit}")
    except HTTPException as e:
        if not geocode_ or e.status_code != 503:
            raise
        result = {"places": [], "source": None}  # 車站資料還在下載：先只回傳地址、地標
    if geocode_:
        try:
            extra = await geocode.geocode(q)
        except Exception:  # noqa: BLE001 — 地標查不到就只回傳車站
            extra = []
        result = {**result, "places": result["places"] + extra}
    return result


@app.get("/api/places/nearby", summary="附近的車站與站點（PostGIS ST_DWithin）")
async def place_nearby(
    lat: float = Query(..., ge=20.5, le=27), lon: float = Query(..., ge=117.5, le=123.5),
    radius: float = Query(500, ge=50, le=3000, description="半徑（公尺）"),
    kinds: str | None = Query(None, description="只要某些種類，逗號分隔：tra,thsr,metro,lightrail,bike,bus"),
    limit: int = Query(30, ge=1, le=100),
):
    kind_list = [k.strip() for k in kinds.split(",") if k.strip()] if kinds else None
    return await _run(places.nearby(lat, lon, radius, kind_list, limit),
                      f"nearby:{lat:.4f},{lon:.4f}:{radius}:{kinds}:{limit}")


@app.get("/api/places/in-view", summary="地圖畫面範圍內的站點（PostGIS && 空間索引）")
async def place_in_view(
    west: float = Query(..., ge=115, le=125), south: float = Query(..., ge=20, le=27.5),
    east: float = Query(..., ge=115, le=125), north: float = Query(..., ge=20, le=27.5),
    kinds: str = Query("tra,thsr,metro,lightrail,hub", description="要哪些種類，逗號分隔：tra,thsr,metro,lightrail,hub,bike,bus"),
    limit: int = Query(1500, ge=1, le=3000),
):
    if east <= west or north <= south or (east - west) * (north - south) > 4:
        raise HTTPException(status_code=400, detail="範圍太大或不正確")
    kind_list = [k.strip() for k in kinds.split(",") if k.strip()]
    return await _run(places.in_view(west, south, east, north, kind_list, limit))


# 正式版前端（docker compose run --rm web npm run build 之後才有）。
# 平常開發用 http://localhost:5173 就好，不需要建置。
@app.get("/", include_in_schema=False)
async def home():
    index = STATIC_DIR / "index.html"
    if index.exists():
        return FileResponse(index)
    return HTMLResponse(
        "<!doctype html><meta charset='utf-8'><title>即時大眾運輸轉乘地圖</title>"
        "<body style='font-family:sans-serif;max-width:36em;margin:3em auto;line-height:1.7'>"
        "<h1>後端 API 正在執行</h1><p>開發中的網頁在 <a href='http://localhost:5173'>http://localhost:5173</a>。"
        "要在這個網址（8000）使用 App，先執行 <code>docker compose run --rm web npm run build</code>。</p>"
        "<p>API 測試頁：<a href='/docs'>/docs</a></p></body>"
    )


# 最後才掛前端檔案，這樣 /api/... 會先被上面的路由接走
app.mount("/", StaticFiles(directory=STATIC_DIR, html=True, check_dir=False), name="frontend")
