"""測試共用工具：讓測試不需要網路、不需要 TDX 金鑰也能跑。"""
from __future__ import annotations

import sys
import tempfile
import types
from pathlib import Path

BACKEND = Path(__file__).resolve().parents[1]
if str(BACKEND) not in sys.path:
    sys.path.insert(0, str(BACKEND))

try:  # Docker 裡有 httpx；沒有的話換成假的，只為了讓程式能 import
    import httpx  # noqa: F401
except ImportError:
    fake = types.ModuleType("httpx")

    class _Client:
        def __init__(self, *a, **k):
            pass

        async def aclose(self):
            pass

    fake.AsyncClient = _Client
    fake.HTTPError = Exception
    fake.ConnectError = ConnectionError
    sys.modules["httpx"] = fake

from app import config  # noqa: E402
from app.cache import cache  # noqa: E402
from app.errors import SourceError  # noqa: E402
from app.store import DiskCache  # noqa: E402
from app.tdx import tdx  # noqa: E402

# 測試用的存檔資料夾放在暫存區，不會碰到真正的 tdx-cache；也不連 Redis
_TMP = Path(tempfile.mkdtemp(prefix="tdx-cache-test-"))
tdx.store.disk = DiskCache(_TMP)
tdx.store.url = None
tdx.usage.path = _TMP / "usage.json"


def fake_tdx(responses: dict) -> list:
    """把 TDX 換成假的：依路徑回傳 responses 裡的資料。回傳一個串列，記錄被呼叫過的路徑。"""
    calls: list[str] = []

    async def get(path, high=True, params=None):
        full = f"{path}?{params['$filter']}" if params and params.get("$filter") else path
        calls.append(full)
        for key in (full, path):
            if key in responses:
                return responses[key]
        raise SourceError(f"TDX 沒有這項資料（404）：{full}")

    tdx.get = get
    config.TDX_CLIENT_ID = "test"
    config.TDX_CLIENT_SECRET = "test"
    reset_cache()
    return calls


def reset_cache() -> None:
    cache._values.clear()
    cache._errors.clear()
    cache._locks.clear()
    cache._refreshing.clear()
    from app import metro, taipei_bus
    metro._model_tasks.clear()
    taipei_bus._state.clear()
    config.CITY_BUS_OPEN = False  # 其他測試照舊只用（假的）TDX；要測開放資料的測試自己打開
    config.TRTC_USERNAME = config.TRTC_PASSWORD = ""  # 臺北捷運 API 預設關閉
    for f in _TMP.glob("*.json"):
        f.unlink()
