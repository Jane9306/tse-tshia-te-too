"""建立車站資料庫（ER 圖的各張資料表）。

網頁伺服器啟動時會自動在背景執行（見 main.py），第一次大約要 10 分鐘（免費方案每分鐘只能呼叫 TDX 5 次），
之後資料都有存檔，重新啟動只要幾秒鐘。進度可以在 http://localhost:8000/api/db 看到。

也可以手動執行（例如想立刻更新）：
    docker compose exec api python -m app.seed
"""
from __future__ import annotations

import asyncio
import sys

from . import catalog, places
from .db import db
from .errors import SourceError
from .tdx import tdx


async def seed(say=print) -> dict:
    if await db.pool() is None:
        raise SourceError(f"資料庫{db.state}")
    tdx.require()

    def report(text: str) -> None:
        places.forget_count()  # 每完成一步，地點搜尋就改用資料庫裡最新的資料
        say(text)

    return await catalog.run(say=report)


async def auto_seed() -> None:
    """網頁伺服器啟動時呼叫：有金鑰、資料庫連得上就建立（或更新）車站資料庫。"""
    if not tdx.configured:
        catalog.progress.state = "沒有 TDX 金鑰，略過"
        return
    for _ in range(10):  # 剛啟動時資料庫可能還沒準備好，等一下再試
        if await db.pool() is not None:
            break
        await asyncio.sleep(6)
    else:
        catalog.progress.state = f"資料庫{db.state}"
        return
    await seed(say=lambda text: print(f"[車站資料庫] {text}", flush=True))


async def keep_fresh() -> None:
    """每 30 分鐘檢查一次：換日了就更新今天的臺鐵、高鐵時刻表。"""
    while True:
        await asyncio.sleep(1800)
        if db.ready and tdx.configured:
            try:
                await catalog.refresh_timetables(say=lambda text: print(f"[車站資料庫] {text}", flush=True))
            except Exception as e:  # noqa: BLE001
                print(f"[車站資料庫] 更新時刻表失敗：{e}", flush=True)


async def main() -> int:
    try:
        await seed()
        return 0
    except Exception as e:  # noqa: BLE001
        print(f"失敗：{e}")
        return 1
    finally:
        await db.close()
        await tdx.close()


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
