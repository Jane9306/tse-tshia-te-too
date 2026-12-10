"""TDX 免費方案相關：排隊限速、存檔快取、還在下載時先回覆「載入中」。"""
import asyncio
import time

from _support import fake_tdx, reset_cache
from app import config, metro
from app.cache import cache
from app.errors import Loading
from app.tdx import RateLimiter, cached_get, tdx
from test_gtfs import metro_fixture


def test_rate_limiter_waits_and_lets_live_data_first():
    async def run():
        limiter = RateLimiter(60)
        limiter.windows = {1: 2}  # 測試用：每秒 2 次
        order = []

        async def call(name, high):
            await limiter.acquire(high)
            order.append((name, time.monotonic()))

        start = time.monotonic()
        tasks = [asyncio.create_task(call(f"static{i}", False)) for i in range(3)]
        await asyncio.sleep(0.05)  # 前兩個靜態請求先用掉這一秒的額度
        tasks.append(asyncio.create_task(call("live", True)))
        await asyncio.gather(*tasks)
        names = [n for n, _ in order]
        assert names[:2] == ["static0", "static1"], names
        assert names[2] == "live", names  # 即時資料插隊到還在等的靜態資料前面
        assert order[2][1] - start >= 0.9  # 第 3 個請求要等到下一秒
        assert limiter.waiting() == 0

    asyncio.run(run())


def test_rate_limiter_follows_tdx_headers():
    class Resp:
        def __init__(self, headers):
            self.headers = headers

    saved = tdx.limiter
    try:
        tdx.limiter = RateLimiter(5)
        assert tdx.slow()
        tdx._learn_limits(Resp({"x-ratelimit-limit-second": "5"}))  # 升級方案：每秒 5 次
        assert tdx.limiter.per_minute() == 300 and not tdx.slow()
        assert tdx.ttl(20, 60) == 20
    finally:
        tdx.limiter = saved


def test_persisted_data_survives_restart():
    async def run():
        calls = fake_tdx({"v2/Rail/Metro/Station/KRTC": [{"StationID": "R1"}]})
        first = await cached_get("v2/Rail/Metro/Station/KRTC", 3600, persist=True)
        cache._values.clear()  # 模擬伺服器重新啟動：記憶體快取清空，存檔還在
        second = await cached_get("v2/Rail/Metro/Station/KRTC", 3600, persist=True)
        assert first == second == [{"StationID": "R1"}]
        assert calls == ["v2/Rail/Metro/Station/KRTC"], calls  # 第二次讀存檔，沒有再呼叫 TDX
        reset_cache()  # 測試結束清掉存檔

    asyncio.run(run())


def test_background_refresh_serves_old_data_first():
    async def run():
        reset_cache()
        calls = []

        async def fetch():
            calls.append(1)
            await asyncio.sleep(0.05)
            return len(calls)

        assert await cache.get_or_fetch("k", 0.01, fetch, background=True) == 1
        await asyncio.sleep(0.02)  # 過期了
        assert await cache.get_or_fetch("k", 0.01, fetch, background=True) == 1  # 先拿到舊的
        await asyncio.sleep(0.1)  # 背景更新完成
        assert await cache.get_or_fetch("k", 10, fetch, background=True) == 2

    asyncio.run(run())


def test_metro_reports_loading_then_shows_trains():
    async def run():
        data = metro_fixture()
        responses = {
            "v2/Rail/Metro/Station/KRTC": data["stations"],
            "v2/Rail/Metro/S2STravelTime/KRTC": data["s2s"],
            "v2/Rail/Metro/Frequency/KRTC": data["frequency"],
        }
        fake_tdx(responses)
        slow_get = tdx.get

        async def get(path, high=True):  # 模擬免費方案排隊：每次呼叫要等一下
            await asyncio.sleep(0.1)
            return await slow_get(path, high)

        tdx.get = get
        config.METRO_LIVE_OPERATORS = []
        saved = metro.MODEL_WAIT_SECONDS
        metro.MODEL_WAIT_SECONDS = 0.05
        try:
            try:
                await metro.positions(["KRTC"])
                raise AssertionError("應該先回覆載入中")
            except Loading as e:
                assert "高雄捷運" in str(e)
            await metro._model_tasks["KRTC"]  # 背景準備完成
            cache._values.pop("metro-positions:KRTC", None)
            cache._errors.pop("metro-positions:KRTC", None)
            fc = await metro.positions(["KRTC"])
            assert "KRTC" in fc["systems"] and fc["loading"] == []
        finally:
            metro.MODEL_WAIT_SECONDS = saved

    asyncio.run(run())


def test_city_picks_nearby_metro_only():
    assert config.metro_operators_for("Kaohsiung") == ["KRTC", "KLRT"]
    assert config.metro_operators_for("Taichung") == ["TMRT"]
    assert "TRTC" in config.metro_operators_for("NewTaipei")
    assert config.metro_operators_for("HualienCounty") == []
    assert config.metro_operators_for(None) == list(config.METRO_OPERATORS)
