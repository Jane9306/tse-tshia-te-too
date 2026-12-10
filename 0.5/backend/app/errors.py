"""錯誤類型。訊息會直接顯示在網頁上，所以用中文寫清楚發生什麼事、怎麼處理。"""


class SourceError(Exception):
    """資料來源（TDX、OpenSky…）回傳錯誤。"""


class NotConfigured(SourceError):
    """缺少金鑰等設定。"""


class Loading(Exception):
    """資料還在下載中（第一次啟動、TDX 免費方案排隊），等一下再來拿。"""
