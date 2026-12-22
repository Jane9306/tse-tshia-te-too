<?php
// 臺北捷運公司會員 API（要申請帳號密碼）：「列車到站資訊」TrackInfo。
//
// 一次呼叫就有北捷每一站、每個方向下一班車的終點和「還有幾分幾秒到」（秒級，比 TDX 看板準）。
// 這裡把它換成 metro.php 原本吃的「到站看板」格式，地圖上的列車位置、車站看板就會自動改用它。
//
// 帳號密碼放在 .env 的 TRTC_USERNAME、TRTC_PASSWORD。依臺北捷運公司 API 使用規範，不得提供第三方使用。
// 說明文件：臺北捷運公司 API 說明文件（測試方法）「八、列車到站資訊」。API 是 SOAP 格式（送 XML、回 JSON）。

const TRTC_TRACK_URL = 'https://api.metro.taipei/metroapi/TrackInfo.asmx';
const TRTC_TTL = 20;  // 整個北捷一次抓完，20 秒內所有使用者共用

// 臺北捷運公司提供的車站代碼表（STATIONCODE 站名）。TDX 的北捷車站代碼也是這一套
const TRTC_CODE_TABLE = '
BR01 動物園 BR02 木柵 BR03 萬芳社區 BR04 萬芳醫院 BR05 辛亥 BR06 麟光 BR07 六張犁 BR08 科技大樓 BR09 大安
BR10 忠孝復興 BR11 南京復興 BR12 中山國中 BR13 松山機場 BR14 大直 BR15 劍南路 BR16 西湖 BR17 港墘 BR18 文德
BR19 內湖 BR20 大湖公園 BR21 葫洲 BR22 東湖 BR23 南港軟體園區 BR24 南港展覽館
R02 象山 R03 台北101/世貿 R04 信義安和 R05 大安 R06 大安森林公園 R07 東門 R08 中正紀念堂 R09 台大醫院 R10 台北車站
R11 中山 R12 雙連 R13 民權西路 R14 圓山 R15 劍潭 R16 士林 R17 芝山 R18 明德 R19 石牌 R20 唭哩岸 R21 奇岩 R22 北投
R22A 新北投 R23 復興崗 R24 忠義 R25 關渡 R26 竹圍 R27 紅樹林 R28 淡水
G01 新店 G02 新店區公所 G03 七張 G03A 小碧潭 G04 大坪林 G05 景美 G06 萬隆 G07 公館 G08 台電大樓 G09 古亭
G10 中正紀念堂 G11 小南門 G12 西門 G13 北門 G14 中山 G15 松江南京 G16 南京復興 G17 台北小巨蛋 G18 南京三民 G19 松山
O01 南勢角 O02 景安 O03 永安市場 O04 頂溪 O05 古亭 O06 東門 O07 忠孝新生 O08 松江南京 O09 行天宮 O10 中山國小
O11 民權西路 O12 大橋頭 O13 台北橋 O14 菜寮 O15 三重 O16 先嗇宮 O17 頭前庄 O18 新莊 O19 輔大 O20 丹鳳 O21 迴龍
O50 三重國小 O51 三和國中 O52 徐匯中學 O53 三民高中 O54 蘆洲
BL01 頂埔 BL02 永寧 BL03 土城 BL04 海山 BL05 亞東醫院 BL06 府中 BL07 板橋 BL08 新埔 BL09 江子翠 BL10 龍山寺
BL11 西門 BL12 台北車站 BL13 善導寺 BL14 忠孝新生 BL15 忠孝復興 BL16 忠孝敦化 BL17 國父紀念館 BL18 市政府
BL19 永春 BL20 後山埤 BL21 昆陽 BL22 南港 BL23 南港展覽館
';

function trtc_enabled(): bool
{
    return TRTC_USERNAME !== '' && TRTC_PASSWORD !== '';
}

function trtc_status(): array
{
    return ['configured' => trtc_enabled()] + array_intersect_key(state_read('trtc'), array_flip(['rows', 'mapped', 'error', 'error_at', 'updated']));
}

/** 站名比對用：去空白、臺→台、去掉結尾的「站」（但「台北車站」本身要保留） */
function trtc_norm($name): string
{
    $s = str_replace('臺', '台', preg_replace('/\s/u', '', (string) $name));
    if (str_ends_with($s, '站') && !str_ends_with($s, '車站')) {
        $s = mb_substr($s, 0, -1);
    }
    return $s;
}

function trtc_prefix(string $code): string
{
    return preg_match('/^[A-Z]+/', $code, $m) ? $m[0] : $code;
}

/** [站名 => [車站代碼們]]（轉乘站有好幾個）、[車站代碼 => 顯示用站名]（優先用 TDX 的寫法） */
function trtc_name_index(?array $model = null): array
{
    $byName = [];
    $names = [];
    $tokens = preg_split('/\s+/', trim(TRTC_CODE_TABLE));
    for ($i = 0; $i + 1 < count($tokens); $i += 2) {
        $byName[trtc_norm($tokens[$i + 1])][$tokens[$i]] = true;
        $names[$tokens[$i]] = $tokens[$i + 1];
    }
    foreach ($model['patterns'] ?? [] as $p) {
        foreach ($p['stations'] as $k => $code) {
            if ($p['names'][$k]) {
                $byName[trtc_norm($p['names'][$k])][$code] = true;
                $names[$code] = $p['names'][$k];
            }
        }
    }
    return [array_map('array_keys', $byName), $names];
}

function trtc_soap_body(string $method, string $user, string $password): string
{
    $u = htmlspecialchars($user, ENT_XML1);
    $p = htmlspecialchars($password, ENT_XML1);
    return '<?xml version="1.0" encoding="utf-8"?>'
        . '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" '
        . 'xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        . "<soap:Body><$method xmlns=\"http://tempuri.org/\"><userName>$u</userName><passWord>$p</passWord></$method>"
        . '</soap:Body></soap:Envelope>';
}

/** 回應的 JSON 可能在 XML 前面（文件裡的範例），也可能包在 <getTrackInfoResult> 裡面 */
function trtc_extract_json(string $text)
{
    if (preg_match('/<(\w+)Result>(.*?)<\/\1Result>/s', $text, $m) && trim($m[2]) !== '') {
        return json_decode(html_entity_decode($m[2], ENT_QUOTES | ENT_XML1, 'UTF-8'), true);
    }
    $head = trim(explode('<?xml', $text, 2)[0]);
    if ($head !== '') {
        return json_decode($head, true);
    }
    if (preg_match('/\[.*\]/s', $text, $m)) {
        return json_decode($m[0], true);
    }
    throw new AppError('臺北捷運 API 回應裡找不到資料（帳號密碼錯誤或服務暫停）', 502);
}

/** 全北捷的「列車到站資訊」原始資料（20 秒內共用一份） */
function trtc_track_info(): array
{
    if (!trtc_enabled()) {
        throw new AppError('沒有設定臺北捷運 API 帳號密碼', 503);
    }
    try {
        $rows = cache_get('trtc:track', TRTC_TTL, function () {
            $resp = http_request(TRTC_TRACK_URL, ['method' => 'POST', 'timeout' => 20,
                'headers' => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "http://tempuri.org/getTrackInfo"'],
                'body' => trtc_soap_body('getTrackInfo', TRTC_USERNAME, TRTC_PASSWORD)]);
            if ($resp['status'] >= 400) {
                throw new AppError("臺北捷運 API 回應 HTTP {$resp['status']}", 502);
            }
            $data = trtc_extract_json($resp['body']);
            if (!is_array($data) || !array_is_list($data)) {
                throw new AppError('臺北捷運 API 回應格式不對', 502);
            }
            return $data;
        }, ['error_ttl' => 60, 'max_stale' => 90]);
    } catch (AppError $e) {
        state_write('trtc', array_merge(state_read('trtc'), ['error' => $e->getMessage(), 'error_at' => iso_time(now_taipei())]));
        throw $e;
    }
    return $rows;
}

/** 「列車進站」→ 0；「01:28」→ 88；看不懂（例如「末班車已過」）回傳 null */
function trtc_countdown($text): ?float
{
    $s = trim((string) $text);
    if ($s === '') {
        return null;
    }
    if (str_contains($s, '進站') || str_contains($s, '到站')) {
        return 0.0;
    }
    $parts = explode(':', $s);
    if (count($parts) < 2 || count($parts) > 3 || array_filter($parts, fn($x) => !ctype_digit(trim($x)))) {
        return null;
    }
    $sec = 0;
    foreach ($parts as $x) {
        $sec = $sec * 60 + (int) $x;
    }
    return (float) $sec;
}

/**
 * TrackInfo → metro.php 的看板格式。每一筆：哪一站、往哪個終點、幾秒後到、這個時間是什麼時候量的。
 * 「忠孝復興往南港展覽館」文湖線、板南線都有，用前後幾筆（同一條線通常排在一起）判斷是哪一條。
 */
function trtc_parse_track(array $rows, DateTimeImmutable $now, ?array $model = null): array
{
    [$byName, $names] = trtc_name_index($model);
    $nowS = seconds_of_day($now);
    $items = [];
    foreach ($rows as $r) {
        $eta = trtc_countdown($r['CountDown'] ?? null);
        if ($eta === null || $eta > 3600) {
            continue;
        }
        $pairs = [];
        foreach ($byName[trtc_norm($r['StationName'] ?? '')] ?? [] as $s) {
            foreach ($byName[trtc_norm($r['DestinationName'] ?? '')] ?? [] as $d) {
                if (trtc_prefix($s) === trtc_prefix($d)) {
                    $pairs[] = [$s, $d];
                }
            }
        }
        if (!$pairs) {
            continue;
        }
        sort($pairs);
        $at = $nowS;
        $seen = clock_seconds(substr((string) ($r['NowDateTime'] ?? ''), 11));
        if ($seen !== null && $seen >= $nowS - 600 && $seen <= $nowS + 60) {
            $at = (float) $seen;
        }
        $items[] = ['pairs' => $pairs, 'eta' => $eta, 'at' => $at];
    }
    $lines = array_map(fn($it) => count($it['pairs']) === 1 ? trtc_prefix($it['pairs'][0][0]) : null, $items);
    $out = [];
    foreach ($items as $k => $it) {
        $pair = $it['pairs'][0];
        if (count($it['pairs']) > 1) {  // 看前後最近一筆定案的是哪條線
            $order = array_keys($items);
            usort($order, fn($a, $b) => abs($a - $k) <=> abs($b - $k) ?: $a <=> $b);
            $pick = null;
            foreach ($order as $j) {
                if (!$lines[$j]) {
                    continue;
                }
                foreach ($it['pairs'] as $p) {
                    if (trtc_prefix($p[0]) === $lines[$j]) {
                        $pick = $p;
                        break 2;
                    }
                }
            }
            if ($pick === null) {
                continue;
            }
            $pair = $pick;
        }
        [$station, $dest] = $pair;
        $out[] = ['station' => $station, 'dest' => $dest, 'headsign' => $names[$dest] ?? '', 'line' => '',
            'eta' => $it['eta'], 'at' => $it['at'], 'source' => 'trtc', 'full' => true];
    }
    return $out;
}

function trtc_board(array $model, DateTimeImmutable $now): array
{
    $rows = trtc_track_info();
    $out = trtc_parse_track($rows, $now, $model);
    state_write('trtc', ['rows' => count($rows), 'mapped' => count($out), 'updated' => iso_time($now)]);
    return $out;
}

/** api/trtc_check.php：確認帳號密碼能不能用、站名對不對得起來（不會顯示帳號密碼） */
function trtc_check(): array
{
    if (!trtc_enabled()) {
        return ['ok' => false, 'message' => '還沒在 .env 設定 TRTC_USERNAME、TRTC_PASSWORD'];
    }
    try {
        $rows = trtc_track_info();
    } catch (AppError $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }
    [$byName] = trtc_name_index();
    $unknown = [];
    foreach ($rows as $r) {
        foreach (['StationName', 'DestinationName'] as $k) {
            if (!empty($r[$k]) && !isset($byName[trtc_norm($r[$k])])) {
                $unknown[$r[$k]] = true;
            }
        }
    }
    $countdowns = array_unique(array_map(fn($r) => (string) ($r['CountDown'] ?? ''), $rows));
    sort($countdowns);
    return ['ok' => true, 'rows' => count($rows), 'mapped' => count(trtc_parse_track($rows, now_taipei())),
        'unknown_names' => array_slice(array_keys($unknown), 0, 20), 'countdowns' => array_slice($countdowns, 0, 15),
        'sample' => array_slice($rows, 0, 3)];
}

// ---------- 車廂擁擠度（北捷 API：高運量各線、文湖線） ----------
const TRTC_CROWD_SOURCES = [
    'ex' => ['https://api.metro.taipei/metroapi/CarWeight.asmx', 'getCarWeightByInfoEx'],
    'br' => ['https://api.metro.taipei/metroapi/CarWeightBR.asmx', 'getCarWeightBRInfo'],
];
const CROWD_LEVELS = [1 => '舒適', 2 => '普通', 3 => '略擠', 4 => '擁擠'];

/** 回應 → [['station' => 'R11', 'cid' => '1', 'train' => '132', 'cars' => [1, 1, 2, ...], 'time' => '...'], ...] */
function trtc_parse_crowd(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $cars = [];
        for ($n = 1; $n <= 6; $n++) {
            $v = $r["Cart{$n}L"] ?? $r["Car$n"] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $cars[] = max(1, min(4, (int) $v));
        }
        $station = strtoupper(trim((string) ($r['StationID'] ?? '')));
        if (!$cars || $station === '') {
            continue;
        }
        $out[] = ['station' => $station, 'cid' => (string) ($r['CID'] ?? ''), 'train' => (string) ($r['TrainNumber'] ?? ''),
            'cars' => $cars, 'time' => (string) ($r['utime'] ?? $r['UpdateTime'] ?? '')];
    }
    return $out;
}

/** 目前各列車的車廂擁擠度（沒有設定帳號或抓不到就回傳空陣列） */
function trtc_crowd(): array
{
    if (!trtc_enabled()) {
        return [];
    }
    $all = [];
    foreach (TRTC_CROWD_SOURCES as $key => [$url, $method]) {
        try {
            $rows = cache_get("trtc:crowd:$key", 60, function () use ($url, $method) {
                $resp = http_request($url, ['method' => 'POST', 'timeout' => 20,
                    'headers' => ['Content-Type: text/xml; charset=utf-8', "SOAPAction: \"http://tempuri.org/$method\""],
                    'body' => trtc_soap_body($method, TRTC_USERNAME, TRTC_PASSWORD)]);
                if ($resp['status'] >= 400) {
                    throw new AppError("臺北捷運擁擠度 API 回應 HTTP {$resp['status']}", 502);
                }
                $data = trtc_extract_json($resp['body']);
                return is_array($data) ? trtc_parse_crowd($data) : [];
            }, ['error_ttl' => 120, 'max_stale' => 180]);
            $all = array_merge($all, $rows);
        } catch (AppError $e) {
            // 擁擠度只是附加資訊，抓不到就不顯示
        }
    }
    return $all;
}
