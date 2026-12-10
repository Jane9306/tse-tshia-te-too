"""交通部 TDX 運輸資料流通服務的連線工具。

流程：用 Client ID / Secret 換一張 Access Token（有效約一天），
之後每次呼叫 API 都在標頭帶上這張 Token。

免費方案的限制很嚴（每把金鑰每分鐘 5 次、每月約 4,500 次），所以這裡做了三件事：
1. 排隊：自動控制呼叫速度，不超過限制。TDX 回應裡會附上方案的速度上限，程式會自動照著調整。
2. 存檔：車站、路線、時刻表這類不常變的資料存進 Redis（沒有 Redis 就存在 tdx-cache 資料夾），重新啟動也不用重抓。
3. 即時資料優先：公車位置這類即時資料可以插隊，不會被大量的靜態資料卡住。
"""
from __future__ import annotations

import asyncio
import hashlib
import itertools
import json
import re
import time
from collections import deque
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

import httpx

from . import config
from .cache import cache
from .errors import NotConfigured, SourceError
from .store import DiskCache, Store

TOKEN_URL = "https://tdx.transportdata.tw/auth/realms/TDXConnect/protocol/openid-connect/token"
API_BASE = "https://tdx.transportdata.tw/api/basic/"
TAIPEI = ZoneInfo("Asia/Taipei")


class RateLimiter:
    """滑動視窗限速：任何 window 秒內最多 limit 次。
    排隊照先來後到；即時資料（high）可以插到靜態資料前面。"""

    def __init__(self, per_minute: int) -> None:
        self.windows: dict[int, int] = {60: max(1, per_minute)}
        self.sent: deque[float] = deque()
        self._tickets = itertools.count()
        self._queues: dict[bool, deque[int]] = {True: deque(), False: deque()}
        self._lock = asyncio.Lock()

    def update(self, window: int, limit: int) -> None:
        if limit > 0:
            self.windows[window] = limit

    def per_minute(self) -> int:
        return min(limit * 60 // window for window, limit in self.windows.items())

    def waiting(self) -> int:
        return len(self._queues[True]) + len(self._queues[False])

    def _wait_time(self, now: float) -> float:
        wait = 0.0
        for window, limit in self.windows.items():
            recent = [t for t in self.sent if now - t < window]
            if len(recent) >= limit:
                wait = max(wait, window - (now - recent[-limit]) + 0.25)
        return wait

    async def acquire(self, high: bool) -> None:
        ticket = next(self._tickets)
        queue = self._queues[high]
        queue.append(ticket)
        try:
            while True:
                async with self._lock:
                    now = time.monotonic()
                    longest = max(self.windows)
                    while self.sent and now - self.sent[0] >= longest:
                        self.sent.popleft()
                    wait = self._wait_time(now)
                    my_turn = queue[0] == ticket and (high or not self._queues[True])
                    if wait <= 0 and my_turn:
                        queue.popleft()
                        self.sent.append(now)
                        return
                await asyncio.sleep(min(max(wait, 0.2), 2.0))
        finally:
            if ticket in queue:  # 等到一半被取消
                queue.remove(ticket)


class Usage:
    """記錄這台伺服器今天、這個月呼叫了 TDX 幾次（只算本機，不是 TDX 官方數字）。"""

    def __init__(self, path: Path) -> None:
        self.path = path
        try:
            self.data = json.loads(path.read_text("utf-8"))
        except (OSError, ValueError):
            self.data = {}

    def add(self) -> None:
        now = datetime.now(TAIPEI)
        day, month = now.strftime("%Y-%m-%d"), now.strftime("%Y-%m")
        if self.data.get("day") != day:
            self.data["day"], self.data["today"] = day, 0
        if self.data.get("month") != month:
            self.data["month"], self.data["this_month"] = month, 0
        self.data["today"] += 1
        self.data["this_month"] += 1
        try:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            self.path.write_text(json.dumps(self.data), "utf-8")
        except OSError:
            pass

    def summary(self) -> dict:
        now = datetime.now(TAIPEI)
        return {
            "today": self.data.get("today", 0) if self.data.get("day") == now.strftime("%Y-%m-%d") else 0,
            "this_month": self.data.get("this_month", 0) if self.data.get("month") == now.strftime("%Y-%m") else 0,
        }


def _tdx_message(resp) -> str:
    """把 TDX 的錯誤說明找出來（各支 API 的格式不一樣），找不到就直接附上回應內容，方便除錯。"""
    try:
        body = resp.json()
    except ValueError:
        return resp.text[:200].strip()
    if isinstance(body, dict):
        for key in ("message", "Message", "msg", "error_description", "errorMessage", "detail", "error"):
            value = body.get(key)
            if isinstance(value, dict):
                value = value.get("message") or value.get("Message") or json.dumps(value, ensure_ascii=False)
            if value:
                code = body.get("code") or body.get("Code") or body.get("status")
                return (f"{value}（代碼 {code}）" if code and str(code) not in str(value) else str(value))[:200]
    return json.dumps(body, ensure_ascii=False)[:200]


class TDXClient:
    def __init__(self) -> None:
        self._token: str | None = None
        self._token_expires = 0.0
        self._token_lock = asyncio.Lock()
        self._gate = asyncio.Semaphore(2)  # 同時最多 2 個請求
        self.limiter = RateLimiter(config.TDX_RATE_PER_MINUTE)
        self.store = Store(DiskCache(Path(config.TDX_CACHE_DIR)), config.REDIS_URL)
        self.usage = Usage(Path(config.TDX_CACHE_DIR) / "usage.json")
        self._http = httpx.AsyncClient(
            timeout=60.0,
            headers={"Accept-Encoding": "gzip", "User-Agent": "taiwan-transit-map/0.2"},
        )

    @property
    def configured(self) -> bool:
        return bool(config.TDX_CLIENT_ID and config.TDX_CLIENT_SECRET)

    def slow(self) -> bool:
        """每分鐘不到 60 次就算慢速（免費方案）：即時資料改成比較久才更新一次。"""
        return self.limiter.per_minute() < 60

    def ttl(self, normal: float, slow: float) -> float:
        """即時資料的快取秒數：額度少的時候拉長，省下 TDX 呼叫次數。"""
        return slow if self.slow() else normal

    def require(self) -> None:
        if not self.configured:
            raise NotConfigured("尚未設定 TDX 金鑰：請在 .env 填入 TDX_CLIENT_ID 和 TDX_CLIENT_SECRET，再重新啟動")

    async def _get_token(self) -> str:
        async with self._token_lock:
            if self._token and time.monotonic() < self._token_expires:
                return self._token
            resp = await self._http.post(
                TOKEN_URL,
                data={
                    "grant_type": "client_credentials",
                    "client_id": config.TDX_CLIENT_ID,
                    "client_secret": config.TDX_CLIENT_SECRET,
                },
            )
            if resp.status_code != 200:
                raise SourceError(
                    f"TDX 金鑰驗證失敗（HTTP {resp.status_code}），請檢查 .env 裡的 Client ID 和 Client Secret"
                )
            body = resp.json()
            self._token = body["access_token"]
            # 提早 5 分鐘換新 Token，避免剛好在請求途中過期
            self._token_expires = time.monotonic() + int(body.get("expires_in", 3600)) - 300
            return self._token

    def _learn_limits(self, resp) -> None:
        """TDX 回應標頭會寫方案的速度上限（例如 x-ratelimit-limit-minute: 5），照著調整排隊速度。"""
        def header(name: str) -> int:
            try:
                return int(resp.headers.get(f"x-ratelimit-limit-{name}", "0"))
            except ValueError:
                return 0

        per_second, per_minute = header("second"), header("minute")
        if per_second:
            self.limiter.update(1, per_second)
            if not per_minute:  # 升級後的方案只限每秒，每分鐘的上限跟著放寬
                per_minute = per_second * 60
        if per_minute:
            self.limiter.update(60, per_minute)

    async def get(self, path: str, high: bool = True, params: dict | None = None):
        """呼叫 TDX 基礎 API，例如 get("v2/Bus/RealTimeByFrequency/City/Taipei")。
        params 可以加查詢條件，例如 {"$filter": "StopUID eq 'TPE12345'"}。"""
        return await self.request(f"{API_BASE}{path}", {"$format": "JSON", **(params or {})}, high=high, label=path)

    async def request(self, url: str, params: dict | None = None, high: bool = True,
                      count: bool = True, label: str | None = None):
        """呼叫任何一支 TDX API（完整網址），處理 Token、排隊、429 重試和錯誤訊息。
        count=False：官方說不計入額度的 API（例如旅運規劃），不算進用量。"""
        self.require()
        label = label or url
        refreshed = False
        for attempt in range(4):
            token = await self._get_token()
            await self.limiter.acquire(high)
            async with self._gate:
                resp = await self._http.get(url, params=params, headers={"Authorization": f"Bearer {token}"})
            if count:
                self.usage.add()
            self._learn_limits(resp)
            if resp.status_code == 401 and not refreshed:  # Token 失效，換一張再試一次
                self._token, refreshed = None, True
                continue
            if resp.status_code == 401:
                raise SourceError(f"TDX 不接受這把金鑰（401）：{_tdx_message(resp) or '請確認金鑰是否已啟用'}")
            if resp.status_code == 403:
                raise SourceError(f"TDX 拒絕存取（403），這把金鑰可能沒有這項服務的權限：{_tdx_message(resp) or label}")
            if resp.status_code == 429:  # 超過速度上限：照 TDX 說的時間等，再試
                try:
                    wait = float(resp.headers.get("retry-after", "0"))
                except ValueError:
                    wait = 0
                await asyncio.sleep(min(max(wait, 15.0 * (attempt + 1)), 65.0))
                continue
            if resp.status_code == 404:
                raise SourceError(f"TDX 沒有這項資料（404）：{_tdx_message(resp) or label}")
            if resp.status_code >= 400:
                raise SourceError(f"TDX 回應錯誤 HTTP {resp.status_code}：{_tdx_message(resp) or label}")
            return resp.json()
        raise SourceError("TDX 一直回應「呼叫太頻繁」（429）。如果持續發生，可能是這個月的免費額度用完了，"
                          "可以到 TDX 會員中心的「使用統計」確認")

    async def download(self, url: str, dest) -> int:
        """下載大型檔案（例如 GTFS 壓縮檔）到 dest，回傳位元組數。"""
        self.require()
        token = await self._get_token()
        await self.limiter.acquire(False)
        self.usage.add()
        size = 0
        async with self._http.stream(
            "GET", url, headers={"Authorization": f"Bearer {token}"}, timeout=600.0, follow_redirects=True
        ) as resp:
            if resp.status_code >= 400:
                body = (await resp.aread())[:300].decode("utf-8", "replace")
                raise SourceError(f"TDX 下載失敗 HTTP {resp.status_code}：{url}\n{body}")
            with open(dest, "wb") as f:
                async for chunk in resp.aiter_bytes():
                    f.write(chunk)
                    size += len(chunk)
        return size

    async def close(self) -> None:
        await self._http.aclose()


def unwrap(data, preferred_key: str | None = None) -> list:
    """TDX v2 多半直接回傳陣列；v3 會多包一層，例如 {"Stations": [...]}。兩種都能處理。"""
    if isinstance(data, list):
        return data
    if isinstance(data, dict):
        if preferred_key and isinstance(data.get(preferred_key), list):
            return data[preferred_key]
        for value in data.values():
            if isinstance(value, list) and (not value or isinstance(value[0], dict)):
                return value
    return []


def zh(name) -> str:
    """TDX 的名稱欄位長這樣：{"Zh_tw": "臺北", "En": "Taipei"}，取中文。"""
    if isinstance(name, dict):
        return (name.get("Zh_tw") or name.get("En") or "").strip()
    return (name or "").strip() if isinstance(name, str) else ""


tdx = TDXClient()

DAY = 24 * 3600
WEEK = 7 * DAY


async def cached_get(path: str, ttl: float, error_ttl: float | None = None,
                     persist: bool = False, key: str | None = None, background: bool = False):
    """同一支 TDX API 在 ttl 秒內只呼叫一次，不同功能共用（例如路線圖和捷運位置都要車站資料）。
    persist=True 會存檔，重新啟動後還能用；key 可以加上日期，例如每日時刻表。
    background=True 用在即時資料：過期時先給舊資料、背景更新。"""
    name = key or path

    async def fetch():
        if persist:
            hit = await tdx.store.load(name, ttl)
            if hit is not None:
                return hit
        data = await tdx.get(path, high=not persist)  # 存檔的是靜態資料，讓即時資料先走
        if persist:
            await tdx.store.save(name, data, ttl)
        return data

    return await cache.get_or_fetch(f"tdx:{name}", ttl, fetch, error_ttl=error_ttl, background=background)
