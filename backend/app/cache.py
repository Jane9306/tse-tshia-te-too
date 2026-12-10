"""記憶體快取。

同一筆資料在有效時間內只向資料來源抓一次，所有使用者共用。
這樣就算很多人同時開地圖，也不會把 TDX 的呼叫次數用光。
"""
from __future__ import annotations

import asyncio
import time
from typing import Any, Awaitable, Callable


class TTLCache:
    def __init__(self, error_ttl: float = 10.0):
        self._values: dict[str, tuple[float, Any]] = {}
        self._errors: dict[str, tuple[float, Exception]] = {}
        self._locks: dict[str, asyncio.Lock] = {}
        self._refreshing: dict[str, asyncio.Task] = {}
        self._error_ttl = error_ttl

    def expire_soon(self, key: str, seconds: float) -> None:
        """讓某筆資料提早過期（例如只抓到部分資料，過一陣子再補）。"""
        hit = self._values.get(key)
        if hit:
            self._values[key] = (min(hit[0], time.monotonic() + seconds), hit[1])

    async def get_or_fetch(
        self,
        key: str,
        ttl: float,
        fetch: Callable[[], Awaitable[Any]],
        error_ttl: float | None = None,
        background: bool = False,
        max_stale: float = 600.0,
    ) -> Any:
        """background=True：資料過期時先回傳舊的，同時在背景更新（即時資料用，畫面不用等）。
        舊資料超過 max_stale 秒就不再拿出來用，改成等新資料。"""
        hit = self._values.get(key)
        now = time.monotonic()
        if hit and hit[0] > now:
            return hit[1]
        if background and hit and now - hit[0] < max_stale:
            if key not in self._refreshing:
                failed = self._errors.get(key)
                if not (failed and failed[0] > now):
                    task = asyncio.create_task(self._refresh(key, ttl, fetch, error_ttl))
                    self._refreshing[key] = task
                    task.add_done_callback(lambda _t: self._refreshing.pop(key, None))
            return hit[1]
        return await self._fetch(key, ttl, fetch, error_ttl)

    async def _refresh(self, key, ttl, fetch, error_ttl) -> None:
        try:
            await self._fetch(key, ttl, fetch, error_ttl)
        except Exception:
            pass  # 錯誤已經記在 _errors，下次請求會看到

    async def _fetch(self, key, ttl, fetch, error_ttl) -> Any:
        lock = self._locks.setdefault(key, asyncio.Lock())
        async with lock:
            # 等鎖的期間可能別人已經抓好了
            hit = self._values.get(key)
            now = time.monotonic()
            if hit and hit[0] > now:
                return hit[1]

            # 剛失敗過就先不要再打，避免一直重試把次數用光
            failed = self._errors.get(key)
            if failed and failed[0] > now:
                if hit:
                    return hit[1]
                raise failed[1]

            try:
                value = await fetch()
            except Exception as exc:
                wait = self._error_ttl if error_ttl is None else error_ttl
                self._errors[key] = (time.monotonic() + wait, exc)
                if hit:  # 有舊資料就先用舊的，地圖不會整個空掉
                    return hit[1]
                raise

            self._errors.pop(key, None)
            self._values[key] = (time.monotonic() + ttl, value)
            return value


cache = TTLCache()
