"""設定值：金鑰從 .env 讀進來（docker compose 會自動帶入環境變數）。"""
import os


def _env(name: str) -> str:
    return os.getenv(name, "").strip()


# 交通部 TDX（公車、YouBike、台鐵、高鐵、捷運路線都靠它）
TDX_CLIENT_ID = _env("TDX_CLIENT_ID")
TDX_CLIENT_SECRET = _env("TDX_CLIENT_SECRET")

# TDX 每把金鑰每分鐘可以呼叫幾次。免費方案是 5；升級後 TDX 會在回應裡告訴程式新的上限，會自動調整
TDX_RATE_PER_MINUTE = int(os.getenv("TDX_RATE_PER_MINUTE", "5") or 5)

# 不常變的 TDX 資料（車站、路線、時刻表）存檔的位置
TDX_CACHE_DIR = os.getenv("TDX_CACHE_DIR", "tdx-cache")

# Redis（快取）與 PostGIS（車站資料庫）。docker compose 會自動設定；不設定也能跑，只是改用檔案和記憶體
REDIS_URL = _env("REDIS_URL")
DATABASE_URL = _env("DATABASE_URL")

# TDX 旅運規劃（跨運具路線規劃）。參數意義見 README「路線規劃」一節
# Google 地圖底圖（選填）：Google Maps Platform → 啟用 Map Tiles API → 建立 API 金鑰
GOOGLE_MAPS_API_KEY = _env("GOOGLE_MAPS_API_KEY")

# 臺北捷運公司會員 API（要申請）：有帳號密碼時，北捷列車改用秒級的「列車到站資訊」
TRTC_USERNAME = _env("TRTC_USERNAME")
TRTC_PASSWORD = _env("TRTC_PASSWORD")
# 有金鑰時，路線規劃也多問 Google（Routes API）一次，跟 TDX 的方案合在一起；設成 0 可以關掉
GOOGLE_ROUTES = (_env("GOOGLE_ROUTES") or "1").lower() not in ("0", "false", "no", "off")

# 雙北公車改用臺北市、新北市政府的公車開放資料（不用金鑰、不算 TDX 額度）；設成 0 就全部回到 TDX
CITY_BUS_OPEN = (_env("CITY_BUS_OPEN") or "1").lower() not in ("0", "false", "no", "off")

MAAS_URL = os.getenv("MAAS_URL", "https://tdx.transportdata.tw/api/maas/routing")
MAAS_GC = os.getenv("MAAS_GC", "1")                  # 票價與時間的權重
# 要搭哪些運具（TDX 規定必填）：3 高鐵、4 臺鐵、5 公車、6 捷運、7 輕軌、8 渡輪、9 纜車、20 航空
MAAS_TRANSIT = _env("MAAS_TRANSIT") or "3,4,5,6,7,8,9"
MAAS_TOP_MAX = int(_env("MAAS_TOP_MAX") or 10)  # 一次跟 TDX 要幾個方案（TDX 嫌太多會自動改小）
MAAS_QUERIES = max(1, int(_env("MAAS_QUERIES") or 2))  # 一次搜尋最多問 TDX 幾次：方案不夠就接著問更晚（或更早）的班次
MAAS_DEPART_MARGIN_MIN = int(os.getenv("MAAS_DEPART_MARGIN_MIN", "5") or 5)  # 出發時間要比現在晚幾分鐘，TDX 才接受

# 地點搜尋找不到車站時，用 OpenStreetMap 的 Nominatim 查地標（例如「臺灣大學」）。設成 0 就關掉
NOMINATIM = os.getenv("NOMINATIM", "1") != "0"

# 船舶 AIS（選填）
AISSTREAM_API_KEY = _env("AISSTREAM_API_KEY")

# 飛機 OpenSky（選填；不填就用匿名模式）
OPENSKY_CLIENT_ID = _env("OPENSKY_CLIENT_ID")
OPENSKY_CLIENT_SECRET = _env("OPENSKY_CLIENT_SECRET")

# 捷運、輕軌營運單位（TDX 代碼 → 名稱）
METRO_OPERATORS = {
    "TRTC": "臺北捷運",
    "NTMC": "新北捷運環狀線",
    "NTDLRT": "淡海輕軌",
    "NTALRT": "安坑輕軌",
    "TYMC": "桃園機場捷運",
    "TMRT": "臺中捷運",
    "KRTC": "高雄捷運",
    "KLRT": "高雄輕軌",
}

# 要讀「即時到站看板」來校正列車位置的系統。每個系統每分鐘會多用 1 次 TDX 呼叫，
# 額度不夠就少放幾個；全部拿掉也能用，只是全部改成依班距推估。
METRO_LIVE_OPERATORS = [c.strip() for c in os.getenv("METRO_LIVE_OPERATORS", "KRTC,KLRT").split(",") if c.strip()]

# 到站看板會列出「每一站」下一班車的系統；這些系統的列車可以完全由看板推回來
METRO_FULL_BOARD = {"KRTC", "KLRT", "TYMC"}

# 選了哪個縣市，就只抓那一區的捷運、輕軌（免費方案的 TDX 次數很少，不要一次抓全台）
METRO_REGIONS = {
    "north": ("TRTC", "NTMC", "NTDLRT", "NTALRT", "TYMC"),
    "central": ("TMRT",),
    "south": ("KRTC", "KLRT"),
}
CITY_REGION = {
    "Taipei": "north", "NewTaipei": "north", "Keelung": "north", "Taoyuan": "north",
    "Taichung": "central", "ChanghuaCounty": "central", "NantouCounty": "central",
    "Kaohsiung": "south", "PingtungCounty": "south", "Tainan": "south",
}


def metro_operators_for(city: str | None) -> list[str]:
    """縣市 → 要顯示的捷運、輕軌營運單位。沒給縣市就是全部；附近沒有捷運就是空的。"""
    if not city:
        return list(METRO_OPERATORS)
    return list(METRO_REGIONS.get(CITY_REGION.get(city, ""), ()))


# 台灣周邊範圍，含金門、馬祖、澎湖、蘭嶼
TAIWAN_BBOX = {"lat_min": 21.8, "lat_max": 26.4, "lon_min": 118.0, "lon_max": 122.4}

# TDX 使用的縣市代碼
CITIES = (
    "Taipei", "NewTaipei", "Keelung", "Taoyuan", "Hsinchu", "HsinchuCounty",
    "MiaoliCounty", "Taichung", "ChanghuaCounty", "NantouCounty", "YunlinCounty",
    "Chiayi", "ChiayiCounty", "Tainan", "Kaohsiung", "PingtungCounty",
    "YilanCounty", "HualienCounty", "TaitungCounty", "PenghuCounty",
    "KinmenCounty", "LienchiangCounty",
)
