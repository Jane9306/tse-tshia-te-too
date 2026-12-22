<?php
// 設定值：金鑰、密碼從 .env 讀進來（docker compose 會把 .env 變成環境變數）。

function env(string $name, string $default = ''): string
{
    $v = getenv($name);
    return ($v === false || trim($v) === '') ? $default : trim($v);
}

function env_flag(string $name, bool $default = true): bool
{
    $v = strtolower(env($name, $default ? '1' : '0'));
    return !in_array($v, ['0', 'false', 'no', 'off'], true);
}

// 交通部 TDX
define('TDX_CLIENT_ID', env('TDX_CLIENT_ID'));
define('TDX_CLIENT_SECRET', env('TDX_CLIENT_SECRET'));
define('TDX_RATE_PER_MINUTE', (int) env('TDX_RATE_PER_MINUTE', '5'));  // 免費方案每分鐘 5 次（每一把金鑰）
// 全部金鑰加起來每分鐘最多幾次（0 = 不另外限制，就是每把上限 × 金鑰數）。TDX 核准的總額度比較少時填這個。
define('TDX_TOTAL_PER_MINUTE', max(0, (int) env('TDX_TOTAL_PER_MINUTE', '0')));

/**
 * 最多 12 組 TDX 金鑰（TDX 一個帳號可以建 3 組；組員各自的帳號也可以一起放）。認得這些寫法：
 *   TDX_CLIENT_ID / TDX_CLIENT_ID_2 … TDX_CLIENT_ID_12（建議）
 *   TDX_CLIENT_ID_1、TDX_CLIENT_ID2（少了底線也可以）
 *   TDX_CLIENT_ID=甲,乙,丙 配 TDX_CLIENT_SECRET=甲,乙,丙（逗號分開）
 * Secret 要用同一種寫法、同一個編號。中間空幾格沒關係（例如只填 1、2、3、7）。
 * TDX_ACCOUNT_N（選填）：這組金鑰屬於哪個 TDX 帳號（隨便取名，例如「奕廷」「承祐」）。
 *   TDX 的每月點數是「每個帳號」一份、同帳號的金鑰共用，所以分得出帳號，才能平均分配、算得出每個帳號用了多少。
 *   沒填的都算在「主帳號」。
 */
const TDX_MAX_KEYS = 12;
function tdx_keys_from_env(): array
{
    $keys = [];
    $add = function (string $id, string $secret, string $name, string $account) use (&$keys) {
        $id = trim($id);
        $secret = trim($secret);
        if ($id !== '' && $secret !== '' && !in_array($id, array_column($keys, 'id'), true) && count($keys) < TDX_MAX_KEYS) {
            $keys[] = ['id' => $id, 'secret' => $secret, 'name' => $name, 'account' => $account !== '' ? $account : '主帳號'];
        }
    };
    $suffixes = ['', '_1', '1'];
    for ($n = 2; $n <= TDX_MAX_KEYS; $n++) {
        $suffixes[] = "_$n";
        $suffixes[] = "$n";
    }
    foreach ($suffixes as $suffix) {
        $ids = explode(',', env("TDX_CLIENT_ID$suffix"));
        $secrets = explode(',', env("TDX_CLIENT_SECRET$suffix"));
        $accounts = explode(',', env("TDX_ACCOUNT$suffix"));
        foreach ($ids as $i => $id) {
            $account = mb_substr(trim($accounts[$i] ?? $accounts[0] ?? ''), 0, 20);
            $add($id, $secrets[$i] ?? '', "TDX_CLIENT_ID$suffix" . (count($ids) > 1 ? '（第 ' . ($i + 1) . ' 個）' : ''), $account);
        }
    }
    return $keys;
}
define('TDX_KEYS', tdx_keys_from_env());
// 每個 TDX 帳號每月幾點（免費的基礎會員 3 點：1 點 = 1,500 次呼叫或 150MB）
define('TDX_POINTS_PER_ACCOUNT', max(0.1, (float) env('TDX_POINTS_PER_ACCOUNT', '3')));
// 估計某個帳號用到幾成就先停用它（TDX 用到 105% 會停權到月底）；0 = 不保護
define('TDX_POINT_GUARD', min(1.0, max(0.0, (float) env('TDX_POINT_GUARD', '0.95'))));

// 臺北捷運公司 API（選填，要申請）
define('TRTC_USERNAME', env('TRTC_USERNAME'));
define('TRTC_PASSWORD', env('TRTC_PASSWORD'));

// Google（選填）：Routes API 路線規劃
define('GOOGLE_MAPS_API_KEY', env('GOOGLE_MAPS_API_KEY'));
// CARTO 底圖（淺色、彩色的高解析度圖磚）：到 carto.com/basemaps/apikey 申請免費金鑰；沒填就不顯示這兩個底圖
define('CARTO_API_KEY', preg_replace('/[^A-Za-z0-9._~\-]/', '', (string) env('CARTO_API_KEY')));
define('GOOGLE_ROUTES', env_flag('GOOGLE_ROUTES'));

// 雙北公車用市政府的開放資料（不用金鑰、不算 TDX 額度）
define('CITY_BUS_OPEN', env_flag('CITY_BUS_OPEN'));
// 背景記錄的雙北 YouBike 車數用市政府的開放資料（不算 TDX 點數）；抓不到自動改回 TDX
// 「接受騎 YouBike 到車站」：頭尾最多騎幾分鐘（0＝不限制，交給 TDX 預設）
define('MAAS_BIKE_MINUTES', max(0, min(30, (int) env('MAAS_BIKE_MINUTES', '15'))));
define('BIKE_OPEN', env_flag('BIKE_OPEN'));

// 地點搜尋找不到車站時，用 OpenStreetMap Nominatim 查地標
define('NOMINATIM', env_flag('NOMINATIM'));

// 資料庫建哪些縣市的公車、YouBike（逗號分隔），哪些捷運系統
// 資料庫要放哪些縣市的公車、公共自行車：all（全台，預設）或用逗號分開，例如 Taipei,NewTaipei
function list_env(string $name, string $default, array $all): array
{
    $v = trim(env($name, $default));
    return strtolower($v) === 'all' ? $all : array_values(array_filter(array_map('trim', explode(',', $v))));
}


// TDX 旅運規劃
define('MAAS_URL', env('MAAS_URL', 'https://tdx.transportdata.tw/api/maas/routing'));
define('MAAS_TRANSIT', env('MAAS_TRANSIT', '3,4,5,6,7,8,9'));  // 3 高鐵 4 臺鐵 5 公車 6 捷運 7 輕軌 8 渡輪 9 纜車
define('MAAS_TOP_MAX', (int) env('MAAS_TOP_MAX', '10'));
define('MAAS_QUERIES', max(1, (int) env('MAAS_QUERIES', '2')));
define('MAAS_MIN_OPTIONS', max(1, (int) env('MAAS_MIN_OPTIONS', '3')));     // 方案少於這個數：多查幾個更晚（更早）的班次
define('MAAS_QUERIES_FEW', max(1, (int) env('MAAS_QUERIES_FEW', '4')));     // 方案太少時最多查 TDX 幾次
define('MAAS_DEPART_MARGIN_MIN', (int) env('MAAS_DEPART_MARGIN_MIN', '5'));
// r12.2：起訖直線距離超過這個公里數、TDX 又沒給高鐵時，多查一次「不搭臺鐵」讓高鐵方案一起比（0 = 不多查）
define('MAAS_HSR_KM', max(0, (int) env('MAAS_HSR_KM', '40')));

const METRO_OPERATORS = [
    'TRTC' => '臺北捷運',
    'NTMC' => '新北捷運環狀線',
    'NTDLRT' => '淡海輕軌',
    'NTALRT' => '安坑輕軌',
    'TYMC' => '桃園機場捷運',
    'TMRT' => '臺中捷運',
    'KRTC' => '高雄捷運',
    'KLRT' => '高雄輕軌',
];
const LIGHT_RAIL = ['NTDLRT', 'NTALRT', 'KLRT'];
define('DB_METRO_OPERATORS', list_env('DB_METRO_OPERATORS', 'all', array_keys(METRO_OPERATORS)));

// 讀「到站看板」校正列車位置的系統（每個系統每分鐘多用 1 次 TDX）
define('METRO_LIVE_OPERATORS', array_values(array_filter(array_map('trim',
    explode(',', env('METRO_LIVE_OPERATORS', 'KRTC,KLRT'))))));
// 看板會列出每一站下一班車的系統：列車可以完全由看板推回來
const METRO_FULL_BOARD = ['KRTC', 'KLRT', 'TYMC'];

// 選了哪個縣市，就只抓那一區的捷運（免費方案的 TDX 次數很少）
const METRO_REGIONS = [
    'north' => ['TRTC', 'NTMC', 'NTDLRT', 'NTALRT', 'TYMC'],
    'central' => ['TMRT'],
    'south' => ['KRTC', 'KLRT'],
];
const CITY_REGION = [
    'Taipei' => 'north', 'NewTaipei' => 'north', 'Keelung' => 'north', 'Taoyuan' => 'north',
    'Taichung' => 'central', 'ChanghuaCounty' => 'central', 'NantouCounty' => 'central',
    'Kaohsiung' => 'south', 'PingtungCounty' => 'south', 'Tainan' => 'south',
];

// 雙北：臺北市、新北市的公車、YouBike 合在一起看（TDX 依「主管縣市」分，可是很多新北的公車跑在臺北，反過來也是）
const CITY_GROUPS = ['Taipei' => ['Taipei', 'NewTaipei'], 'NewTaipei' => ['Taipei', 'NewTaipei']];
const CITY_GROUP_NAME = ['Taipei' => '雙北', 'NewTaipei' => '雙北'];

/** 跟這個縣市合在一起看的縣市（雙北 → 臺北市、新北市；其他就是自己） */
function city_group(string $city): array
{
    return CITY_GROUPS[$city] ?? [$city];
}

function metro_operators_for(?string $city): array
{
    if (!$city) {
        return array_keys(METRO_OPERATORS);
    }
    return METRO_REGIONS[CITY_REGION[$city] ?? ''] ?? [];
}

// TDX 的縣市代碼 → 中文、公車站牌代碼的前綴
const CITY_NAMES = [
    'Taipei' => '臺北市', 'NewTaipei' => '新北市', 'Keelung' => '基隆市', 'Taoyuan' => '桃園市',
    'Hsinchu' => '新竹市', 'HsinchuCounty' => '新竹縣', 'MiaoliCounty' => '苗栗縣', 'Taichung' => '臺中市',
    'ChanghuaCounty' => '彰化縣', 'NantouCounty' => '南投縣', 'YunlinCounty' => '雲林縣', 'Chiayi' => '嘉義市',
    'ChiayiCounty' => '嘉義縣', 'Tainan' => '臺南市', 'Kaohsiung' => '高雄市', 'PingtungCounty' => '屏東縣',
    'YilanCounty' => '宜蘭縣', 'HualienCounty' => '花蓮縣', 'TaitungCounty' => '臺東縣', 'PenghuCounty' => '澎湖縣',
    'KinmenCounty' => '金門縣', 'LienchiangCounty' => '連江縣',
];
const CITY_PREFIX = [
    'Taipei' => 'TPE', 'NewTaipei' => 'NWT', 'Keelung' => 'KEE', 'Taoyuan' => 'TAO', 'Hsinchu' => 'HSZ',
    'HsinchuCounty' => 'HSQ', 'MiaoliCounty' => 'MIA', 'Taichung' => 'TXG', 'ChanghuaCounty' => 'CHA',
    'NantouCounty' => 'NAN', 'YunlinCounty' => 'YUN', 'Chiayi' => 'CYI', 'ChiayiCounty' => 'CYQ', 'Tainan' => 'TNN',
    'Kaohsiung' => 'KHH', 'PingtungCounty' => 'PIF', 'YilanCounty' => 'ILA', 'HualienCounty' => 'HUA',
    'TaitungCounty' => 'TTT', 'PenghuCounty' => 'PEN', 'KinmenCounty' => 'KIN', 'LienchiangCounty' => 'LIE',
];
// 公路客運（國道、省道客運）不屬於任何縣市，TDX 用 InterCity，路線代碼開頭 THB
const INTERCITY = 'InterCity';
// 優先下載的縣市（先建好搜尋表，其他縣市再慢慢補）
const PRIORITY_CITIES = ['Taipei', 'NewTaipei'];
// TDX 有公共自行車資料的縣市
// 金門 TDX 沒有公共自行車資料（回 400），不列
const BIKE_CITIES = ['Taipei', 'NewTaipei', 'Taoyuan', 'Hsinchu', 'HsinchuCounty', 'MiaoliCounty', 'Taichung', 'ChanghuaCounty',
    'Chiayi', 'ChiayiCounty', 'Tainan', 'Kaohsiung', 'PingtungCounty', 'TaitungCounty'];
define('DB_CITIES', list_env('DB_CITIES', 'all', array_keys(CITY_NAMES)));
define('DB_INTERCITY', env_flag('DB_INTERCITY', true));

function city_of_uid(string $uid): ?string
{
    if (str_starts_with($uid, 'THB')) {
        return INTERCITY;
    }
    $prefix = strtoupper(substr($uid, 0, 3));
    $city = array_search($prefix, CITY_PREFIX, true);
    return $city === false ? null : $city;
}

// 捷運路線色（TDX 沒給的時候用）
const METRO_COLORS = [
    'TRTC:BL' => '0070BD', 'TRTC:BR' => 'C48C31', 'TRTC:R' => 'E3002C', 'TRTC:G' => '008659',
    'TRTC:O' => 'F8B61C', 'TRTC:Y' => 'FFDB00', 'NTMC:Y' => 'FFDB00', 'NTDLRT:V' => 'E54C3C',
    'NTALRT:K' => 'C3B091', 'TYMC:A' => '8246AF', 'TMRT:G' => '8EC31F', 'KRTC:R' => 'E20B65',
    'KRTC:O' => 'FAA73F', 'KLRT:C' => '7CBD52',
];
const OPERATOR_COLORS = ['TRTC' => '0070BD', 'NTMC' => 'FFDB00', 'NTDLRT' => 'E54C3C', 'NTALRT' => 'C3B091',
    'TYMC' => '8246AF', 'TMRT' => '8EC31F', 'KRTC' => 'E20B65', 'KLRT' => '7CBD52'];

function line_color(string $op, string $line, ?array $info = null): string
{
    $c = ltrim(trim((string) ($info['LineColor'] ?? '')), '#');
    if (strlen($c) === 6) {
        return '#' . strtoupper($c);
    }
    return '#' . (METRO_COLORS["$op:$line"] ?? OPERATOR_COLORS[$op] ?? '6E4BB0');
}

// 捷運車站代碼的英文字母 → 路線名稱
const LINE_NAMES = [
    'TRTC:BL' => '板南線', 'TRTC:BR' => '文湖線', 'TRTC:R' => '淡水信義線', 'TRTC:G' => '松山新店線',
    'TRTC:O' => '中和新蘆線', 'TRTC:Y' => '環狀線', 'NTMC:Y' => '環狀線', 'NTDLRT:V' => '淡海輕軌綠山線',
    'NTDLRT:VB' => '淡海輕軌藍海線', 'NTALRT:K' => '安坑輕軌', 'TYMC:A' => '機場線', 'TMRT:G' => '綠線',
    'KRTC:R' => '紅線', 'KRTC:O' => '橘線', 'KLRT:C' => '環狀輕軌',
];

// 後台密碼（沒設定就不能用後台）
define('ADMIN_PASSWORD', env('ADMIN_PASSWORD', ''));
