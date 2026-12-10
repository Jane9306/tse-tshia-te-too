"""長期快取：Redis 優先，連不上就改存成 tdx-cache 資料夾裡的 JSON 檔。

存在這裡的是「不常變、重新啟動也想留著」的資料：
- TDX 的車站、路線線型、班距、每天的時刻表（省免費方案的次數）
- 地址查座標的結果、路線規劃的結果（短時間內同樣的查詢不用再問 TDX）

Redis 是一個放在記憶體裡的資料庫，讀寫很快，而且網頁伺服器和資料紀錄器可以共用同一份快取。
"""
from __future__ import annotations

import hashlib
import json
import re
import time
from pathlib import Path


class DiskCache:
    """把資料存成 JSON 檔（沒有 Redis 時的備案，也當作 Redis 的備份）。"""

    def __init__(self, folder: Path) -> None:
        self.folder = folder

    def _file(self, key: str) -> Path:
        safe = re.sub(r"[^A-Za-z0-9_.@-]+", "_", key)[:120]
        digest = hashlib.sha1(key.encode()).hexdigest()[:8]
        return self.folder / f"{safe}-{digest}.json"

    def load(self, key: str, ttl: float):
        path = self._file(key)
        try:
            if time.time() - path.stat().st_mtime > ttl:
                return None
            return json.loads(path.read_text("utf-8"))
        except (OSError, ValueError):
            return None

    def save(self, key: str, data) -> None:
        try:
            self.folder.mkdir(parents=True, exist_ok=True)
            path = self._file(key)
            tmp = path.with_suffix(".part")
            tmp.write_text(json.dumps(data, ensure_ascii=False), "utf-8")
            tmp.replace(path)
            self._prune()
        except OSError:
            pass  # 存不了就算了，下次重抓

    def _prune(self, days: int = 40) -> None:
        """刪掉很久沒更新的存檔（例如過去每天的時刻表），資料夾才不會越來越大。"""
        cutoff = time.time() - days * 86400
        for f in self.folder.glob("*.json"):
            try:
                if f.stat().st_mtime < cutoff:
                    f.unlink()
            except OSError:
                pass


class Store:
    """先找 Redis，再找檔案；寫入時兩邊都寫，Redis 掛掉也不會遺失。"""

    PREFIX = "ttm:"  # Redis 裡的鍵名前綴（taiwan transit map）

    def __init__(self, disk: DiskCache, redis_url: str | None) -> None:
        self.disk = disk
        self.url = redis_url or None
        self._redis = None
        self._retry_at = 0.0
        self.state = "未設定" if not self.url else "尚未連線"

    async def _client(self):
        """取得 Redis 連線；連不上就 60 秒內不再試，直接用檔案。"""
        if not self.url or time.monotonic() < self._retry_at:
            return None
        if self._redis is not None:
            return self._redis
        try:
            import redis.asyncio as aioredis  # 沒裝套件也能跑，只是不用 Redis

            client = aioredis.from_url(self.url, decode_responses=True,
                                       socket_connect_timeout=2, socket_timeout=3)
            await client.ping()
            self._redis = client
            self.state = "已連線"
            return client
        except Exception as e:  # noqa: BLE001 — 任何問題都改用檔案
            self._fail(e)
            return None

    def _fail(self, error: Exception) -> None:
        self._redis = None
        self._retry_at = time.monotonic() + 60
        self.state = f"連不上（{error.__class__.__name__}），暫時改用檔案"

    async def load(self, key: str, ttl: float):
        client = await self._client()
        if client is not None:
            try:
                raw = await client.get(self.PREFIX + key)
                if raw is not None:
                    return json.loads(raw)
            except Exception as e:  # noqa: BLE001
                self._fail(e)
        data = self.disk.load(key, ttl)
        if data is not None and client is not None:
            await self._redis_set(client, key, data, ttl)  # 檔案裡有、Redis 沒有：補進 Redis
        return data

    async def save(self, key: str, data, ttl: float) -> None:
        self.disk.save(key, data)
        client = await self._client()
        if client is not None:
            await self._redis_set(client, key, data, ttl)

    async def _redis_set(self, client, key: str, data, ttl: float) -> None:
        try:
            await client.set(self.PREFIX + key, json.dumps(data, ensure_ascii=False), ex=max(1, int(ttl)))
        except Exception as e:  # noqa: BLE001
            self._fail(e)

    async def status(self) -> str:
        if self.url:
            await self._client()
        return self.state

    async def close(self) -> None:
        if self._redis is not None:
            try:
                await self._redis.aclose()
            except Exception:  # noqa: BLE001
                pass
