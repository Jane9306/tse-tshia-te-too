"""PostGIS 資料庫連線。

PostGIS 是 PostgreSQL 加上空間功能的版本，可以存點、線、面，也能算距離、找附近的東西。
資料表依照 ER 圖設計，定義在 schema.sql（每次啟動執行一次，已經建好的不會重建）。

資料庫連不上時，程式會改用記憶體裡的車站清單（見 places.py），網頁照樣能用，
只是少了轉乘站區、票價、即時資料紀錄這些需要資料庫的功能。
"""
from __future__ import annotations

import time
from contextlib import asynccontextmanager
from pathlib import Path

from . import config

SCHEMA_FILE = Path(__file__).with_name("schema.sql")


def schema_sql() -> str:
    return SCHEMA_FILE.read_text("utf-8")


class Database:
    def __init__(self, url: str | None) -> None:
        self.url = url or None
        self._pool = None
        self._retry_at = 0.0
        self.state = "未設定" if not self.url else "尚未連線"

    @property
    def ready(self) -> bool:
        return self._pool is not None

    async def pool(self):
        """取得連線池；連不上就 60 秒內不再試。"""
        if not self.url or time.monotonic() < self._retry_at:
            return None
        if self._pool is not None:
            return self._pool
        try:
            import asyncpg  # 沒裝套件也能跑，只是不用資料庫

            # 只看 public：PostGIS 映像檔內建的 tiger、topology 也有同名的表（例如 tiger.place），不要誤用到
            pool = await asyncpg.create_pool(self.url, min_size=1, max_size=6, timeout=10, command_timeout=120,
                                             server_settings={"search_path": "public"})
            async with pool.acquire() as conn:
                await conn.execute(schema_sql())  # 第一次會建立資料表；已經有了就不做事
            self._pool = pool
            self.state = "已連線"
            return pool
        except Exception as e:  # noqa: BLE001
            self._retry_at = time.monotonic() + 60
            self.state = f"連不上（{e.__class__.__name__}：{str(e)[:80]}），暫時改用記憶體"
            return None

    async def fetch(self, sql: str, *args) -> list | None:
        """查詢；資料庫不能用時回傳 None（呼叫的人改用備案）。"""
        pool = await self.pool()
        if pool is None:
            return None
        try:
            return await pool.fetch(sql, *args)
        except Exception as e:  # noqa: BLE001
            self.state = f"查詢失敗（{e.__class__.__name__}：{str(e)[:120]}）"
            return None

    async def execute(self, sql: str, *args) -> bool:
        pool = await self.pool()
        if pool is None:
            return False
        await pool.execute(sql, *args)
        return True

    async def executemany(self, sql: str, rows: list) -> bool:
        pool = await self.pool()
        if pool is None:
            return False
        if rows:
            async with pool.acquire() as conn:
                await conn.executemany(sql, rows)
        return True

    @asynccontextmanager
    async def transaction(self):
        """一組寫入要嘛全部成功、要嘛全部不算（例如更新一個縣市的公車路線）。
        用法：async with db.transaction() as conn: await conn.executemany(...)"""
        pool = await self.pool()
        if pool is None:
            raise RuntimeError(f"資料庫{self.state}")
        async with pool.acquire() as conn:
            async with conn.transaction():
                yield conn

    async def close(self) -> None:
        if self._pool is not None:
            await self._pool.close()
            self._pool = None


db = Database(config.DATABASE_URL)
