"""不用安裝 pytest 也能跑測試：python tests/run_tests.py（在 backend 資料夾）。
在 Docker 裡：docker compose exec web python tests/run_tests.py"""
from __future__ import annotations

import asyncio
import importlib
import inspect
import sys
import traceback
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import _support  # noqa: E402,F401

passed = failed = 0
for path in sorted(Path(__file__).parent.glob("test_*.py")):
    module = importlib.import_module(path.stem)
    for name, fn in inspect.getmembers(module, inspect.isfunction):
        if not name.startswith("test_") or fn.__module__ != module.__name__:
            continue
        try:
            result = fn()
            if inspect.iscoroutine(result):
                asyncio.run(result)
            passed += 1
        except Exception:
            failed += 1
            print(f"✗ {path.stem}.{name}")
            traceback.print_exc()
print(f"\n通過 {passed} 項，失敗 {failed} 項")
sys.exit(1 if failed else 0)
