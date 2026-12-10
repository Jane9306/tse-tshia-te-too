"""船舶即時位置：AISStream.io 的 AIS 即時串流（WebSocket）。

跟其他資料不同，AIS 是「對方一直推資料過來」，所以伺服器啟動後在背景持續接收，
把每艘船最新的位置記在記憶體裡，前端來要的時候直接給。
"""
from __future__ import annotations

import asyncio
import json
import time

from . import config
from .geo import collection, point_feature

AIS_URL = "wss://stream.aisstream.io/v0/stream"
STALE_AFTER = 30 * 60  # 30 分鐘沒收到訊號的船就不顯示


class ShipTracker:
    def __init__(self) -> None:
        self.ships: dict = {}
        self.state = "未設定"
        self._task: asyncio.Task | None = None

    @property
    def configured(self) -> bool:
        return bool(config.AISSTREAM_API_KEY)

    def start(self) -> None:
        if self.configured and self._task is None:
            self._task = asyncio.create_task(self._run())

    async def stop(self) -> None:
        if self._task:
            self._task.cancel()
            try:
                await self._task
            except asyncio.CancelledError:
                pass

    async def _run(self) -> None:
        import websockets  # 有設定金鑰才會用到

        box = config.TAIWAN_BBOX
        subscribe = json.dumps({
            "APIKey": config.AISSTREAM_API_KEY,
            "BoundingBoxes": [[[box["lat_min"], box["lon_min"]], [box["lat_max"], box["lon_max"]]]],
            "FilterMessageTypes": ["PositionReport", "StandardClassBPositionReport", "ShipStaticData"],
        })
        wait = 5
        while True:
            try:
                self.state = "連線中"
                async with websockets.connect(AIS_URL, ping_interval=30, open_timeout=20) as ws:
                    await ws.send(subscribe)
                    self.state = "已連線"
                    wait = 5
                    async for raw in ws:
                        self._handle(json.loads(raw))
            except asyncio.CancelledError:
                raise
            except Exception as exc:  # 斷線就等一下重連，等待時間逐次加倍
                self.state = f"重新連線中（{exc.__class__.__name__}）"
                await asyncio.sleep(wait)
                wait = min(wait * 2, 120)

    def _handle(self, msg: dict) -> None:
        kind = msg.get("MessageType")
        meta = msg.get("MetaData") or {}
        body = (msg.get("Message") or {}).get(kind) or {}
        mmsi = meta.get("MMSI") or body.get("UserID")
        if not mmsi:
            return
        ship = self.ships.setdefault(mmsi, {"mmsi": mmsi})
        ship["touched"] = time.time()
        name = (meta.get("ShipName") or "").strip(" @")
        if name:
            ship["name"] = name

        if kind == "ShipStaticData":  # 船名、船種、目的地
            ship["type"] = body.get("Type")
            destination = (body.get("Destination") or "").strip(" @")
            if destination:
                ship["destination"] = destination
            return

        lat = meta.get("latitude", body.get("Latitude"))
        lon = meta.get("longitude", body.get("Longitude"))
        if lat is None or lon is None:
            return
        heading = body.get("TrueHeading")
        ship.update(
            lat=lat,
            lon=lon,
            sog=body.get("Sog"),
            cog=body.get("Cog"),
            heading=heading if isinstance(heading, (int, float)) and 0 <= heading < 360 else None,
            seen=time.time(),
        )

    def geojson(self) -> dict:
        now = time.time()
        for mmsi in [k for k, s in self.ships.items() if now - s.get("touched", 0) > STALE_AFTER]:
            del self.ships[mmsi]
        features = []
        for s in self.ships.values():
            if "lat" not in s or now - s.get("seen", 0) > STALE_AFTER:
                continue
            ship_type = s.get("type")
            features.append(point_feature(s["lon"], s["lat"], {
                "mmsi": s["mmsi"],
                "name": s.get("name"),
                "sog": s.get("sog"),  # 節
                "cog": s.get("cog"),
                "heading": s.get("heading"),
                "destination": s.get("destination"),
                "passenger": isinstance(ship_type, int) and 60 <= ship_type <= 69,  # AIS 船種 60～69 是客船
                "age": round(now - s["seen"]),
            }))
        return collection(features, state=self.state)


tracker = ShipTracker()
