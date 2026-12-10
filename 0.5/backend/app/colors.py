"""捷運、輕軌的路線色。地圖、路線規劃、列車位置共用。"""

METRO_COLORS = {
    "TRTC:BL": "0070BD", "TRTC:BR": "C48C31", "TRTC:R": "E3002C", "TRTC:G": "008659",
    "TRTC:O": "F8B61C", "TRTC:Y": "FFDB00", "NTMC:Y": "FFDB00", "NTDLRT:V": "E54C3C",
    "NTALRT:K": "C3B091", "TYMC:A": "8246AF", "TMRT:G": "8EC31F", "KRTC:R": "E20B65",
    "KRTC:O": "FAA73F", "KLRT:C": "7CBD52",
}

# 營運單位的代表色（路線色找不到時用）
OPERATOR_COLORS = {"TRTC": "0070BD", "NTMC": "FFDB00", "NTDLRT": "E54C3C", "NTALRT": "C3B091",
                   "TYMC": "8246AF", "TMRT": "8EC31F", "KRTC": "E20B65", "KLRT": "7CBD52"}


def line_color(op: str, line: str, info: dict | None = None) -> str:
    """路線色：TDX 有給就用，沒有就查表，再沒有就用營運單位的代表色。回傳不含 # 的 6 碼。"""
    color = ((info or {}).get("LineColor") or "").strip().lstrip("#")
    if len(color) == 6:
        return color.upper()
    return METRO_COLORS.get(f"{op}:{line}") or OPERATOR_COLORS.get(op, "6E4BB0")
