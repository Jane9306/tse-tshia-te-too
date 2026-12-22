<?php
// 國內航班：機場（TDX v2/Air/Airport）、即時起降看板（TDX FIDS）、飛機即時位置（OpenSky Network 的 ADS-B，不用帳號也能用）
// 臺灣的機場（IATA 代碼）
const TW_AIRPORTS = ['TPE', 'TSA', 'KHH', 'RMQ', 'TNN', 'CYI', 'HUN', 'TTT', 'MZG', 'KNH', 'LZN', 'MFK', 'KYD', 'GNI', 'WOT', 'CMJ', 'HCN'];
const OPENSKY_URL = 'https://opensky-network.org/api/states/all';
const OPENSKY_TOKEN_URL = 'https://auth.opensky-network.org/auth/realms/opensky-network/protocol/openid-connect/token';
define('OPENSKY_CLIENT_ID', env('OPENSKY_CLIENT_ID', ''));
define('OPENSKY_CLIENT_SECRET', env('OPENSKY_CLIENT_SECRET', ''));
define('FLIGHTS_ENABLED', env_flag('FLIGHTS', true));
require_once __DIR__ . '/flight_lookup.php';

/** 機場清單 → terminal 資料表的格式 */
function parse_airports($raw): array
{
    $out = [];
    foreach (unwrap($raw) as $a) {
        $iata = strtoupper((string) ($a['AirportID'] ?? $a['AirportIATA'] ?? ''));
        $pos = $a['AirportPosition'] ?? [];
        if (!in_array($iata, TW_AIRPORTS, true) || empty($pos['PositionLat'])) {
            continue;
        }
        $name = zh($a['AirportName'] ?? null) ?: $iata;
        $out[] = ['terminal_id' => "air:$iata", 'kind' => 'air', 'name_zh' => $name, 'name_en' => en($a['AirportName'] ?? null),
            'search' => normalize($name), 'city' => (string) ($a['AirportCityName']['Zh_tw'] ?? ''),
            'lat' => (float) $pos['PositionLat'], 'lng' => (float) $pos['PositionLon']];
    }
    return $out;
}

/** 機場名稱：TPE → 桃園國際機場（從資料庫查，查不到就用代碼） */
function airport_names(): array
{
    static $names = null;
    if ($names === null) {
        $names = [];
        foreach (db_query("SELECT terminal_id, name_zh FROM terminal WHERE kind = 'air'", [], true) ?? [] as $r) {
            $names[substr($r['terminal_id'], 4)] = preg_replace('/(國際)?(航空站|機場)$/u', '', $r['name_zh']) ?: $r['name_zh'];
        }
    }
    return $names;
}

function fids_time($v): ?string
{
    return is_string($v) && strlen($v) >= 16 ? substr($v, 11, 5) : null;
}

/** 起飛或降落看板的一列 */
function parse_fids(array $rows, string $kind): array
{
    $names = airport_names();
    $now = now_taipei()->format('Y-m-d\TH:i');
    $out = [];
    foreach ($rows as $r) {
        $sched = $r["Schedule{$kind}Time"] ?? null;
        if (!$sched) {
            continue;
        }
        $other = strtoupper((string) ($kind === 'Departure' ? ($r['ArrivalAirportID'] ?? '') : ($r['DepartureAirportID'] ?? '')));
        $actual = $r["Actual{$kind}Time"] ?? null;
        $est = $r["Estimated{$kind}Time"] ?? null;
        $out[] = ['flight' => trim(($r['AirlineID'] ?? '') . ($r['FlightNumber'] ?? '')), 'airline' => zh($r['AirlineName'] ?? null) ?: ($r['AirlineID'] ?? ''),
            'other' => $names[$other] ?? $other, 'other_id' => $other, 'time' => fids_time($sched), 'est' => fids_time($actual ?: $est),
            'remark' => trim((string) ($r["{$kind}Remark"] ?? '')), 'terminal' => $r['Terminal'] ?? null, 'gate' => $r['Gate'] ?? null,
            'done' => (bool) $actual, 'sort' => (string) $sched];
    }
    usort($out, fn($a, $b) => $a['sort'] <=> $b['sort']);
    // 留現在前後的班次：已經飛走一小時以上的不列
    $cut = now_taipei()->modify('-60 minutes')->format('Y-m-d\TH:i');
    $out = array_values(array_filter($out, fn($r) => $r['sort'] >= $cut || !$r['done']));
    return array_map(function ($r) { unset($r['sort']); return $r; }, array_slice($out, 0, 30));
}

function airport_board(string $iata): array
{
    $iata = strtoupper($iata);
    $get = function (string $kind) use ($iata) {
        try {
            return parse_fids(unwrap(tdx_cached("v2/Air/FIDS/Airport/$kind/$iata", tdx_ttl(120, 300), ['error_ttl' => 120])), $kind);
        } catch (AppError $e) {
            return ['error' => $e->getMessage()];
        }
    };
    return ['iata' => $iata, 'departures' => $get('Departure'), 'arrivals' => $get('Arrival')];
}

// ---------- 飛機即時位置（OpenSky） ----------
function opensky_token(): ?string
{
    if (!OPENSKY_CLIENT_ID || !OPENSKY_CLIENT_SECRET) {
        return null;
    }
    $tok = state_read('opensky-token');
    if (($tok['expires'] ?? 0) > time() + 60) {
        return $tok['token'];
    }
    $res = http_request(OPENSKY_TOKEN_URL, ['method' => 'POST', 'timeout' => 15, 'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        'body' => http_build_query(['grant_type' => 'client_credentials', 'client_id' => OPENSKY_CLIENT_ID, 'client_secret' => OPENSKY_CLIENT_SECRET])]);
    $data = json_decode($res['body'], true);
    if ($res['status'] !== 200 || empty($data['access_token'])) {
        return null;
    }
    state_write('opensky-token', ['token' => $data['access_token'], 'expires' => time() + (int) ($data['expires_in'] ?? 1800)]);
    return $data['access_token'];
}

/** OpenSky 的 state vector → 地圖的點（欄位順序見 OpenSky 文件）；高度換成英尺、速度換成節（跟航空界一樣） */
/**
 * OpenSky 的航空器類別（extended=1 才有）→ 地圖上畫多大：
 * 2 輕型、9 滑翔機、10 熱氣球、12 超輕型、14 無人機 → light；3 小型、4 大型、7 高性能 → medium；
 * 5 高尾流大型（例如 757）、6 重型 → heavy；8 直升機 → rotor；0、1 沒有資料 → null
 */
function aircraft_size(?int $category): ?string
{
    return match ($category) {
        2, 9, 10, 12, 14 => 'light',
        3, 4, 7 => 'medium',
        5, 6 => 'heavy',
        8 => 'rotor',
        default => null,
    };
}

function parse_opensky(array $data): array
{
    $features = [];
    foreach ($data['states'] ?? [] as $s) {
        if (count($s) < 15 || $s[5] === null || $s[6] === null) {
            continue;
        }
        $cs = strtoupper(trim((string) $s[1]));
        $ground = (bool) $s[8];
        $altM = $ground ? 0 : ($s[7] ?? $s[13]);
        $ft = $altM === null ? null : (int) round($altM * 3.28084);
        $vrate = $s[11] === null ? null : (float) $s[11];
        $code = airline_code($cs);
        $features[] = point_feature((float) $s[5], (float) $s[6], ['icao24' => $s[0], 'callsign' => $cs,
            'country' => FLIGHT_COUNTRIES[$s[2]] ?? $s[2], 'airline' => $code ? (AIRLINES[$code] ?? "其他（{$code}）") : '私人或其他',
            'airline_code' => $code, 'airline_type' => airline_type($code),
            'alt_ft' => $ft, 'speed_kt' => $s[9] === null ? null : (int) round($s[9] * 1.94384), 'speed' => $s[9] === null ? null : (int) round($s[9] * 3.6),
            'track' => $s[10] === null ? null : (int) round($s[10]), 'vrate_fpm' => $vrate === null ? null : (int) round($vrate * 196.85),
            'on_ground' => $ground, 'phase' => flight_phase($ground, $vrate), 'band' => altitude_band($ground, $ft), 'squawk' => $s[14] ?? null,
            'category' => isset($s[17]) ? (int) $s[17] : null, 'size' => aircraft_size(isset($s[17]) ? (int) $s[17] : null)]);
    }
    return $features;
}

/** adsbdb 或 hexdb 的回應：200、404 是確定的答案（存起來），其他是暫時失敗（不存） */
function flight_fetch(string $url): ?array
{
    $res = http_request($url, ['timeout' => 12, 'headers' => ['User-Agent: tse-tshia-te-too (NTU WebGIS course project)']]);
    if ($res['status'] === 404) {
        return [];
    }
    if ($res['status'] !== 200) {
        throw new AppError("查詢失敗（HTTP {$res['status']}）", 502);
    }
    return json_decode($res['body'], true) ?: [];
}

/** 機型、註冊編號、擁有者（用 ICAO24 查；adsbdb 查不到改查 hexdb.io） */
function aircraft_info(string $hex): ?array
{
    return cache_get("aircraft:$hex", 30 * DAY, function () use ($hex) {
        $a = flight_fetch("https://api.adsbdb.com/v0/aircraft/$hex")['response']['aircraft'] ?? null;
        if (is_array($a)) {
            return ['type' => $a['type'] ?? null, 'icao_type' => $a['icao_type'] ?? null, 'manufacturer' => $a['manufacturer'] ?? null,
                'registration' => $a['registration'] ?? null, 'owner' => $a['registered_owner'] ?? null, 'source' => 'adsbdb'];
        }
        $h = flight_fetch("https://hexdb.io/api/v1/aircraft/$hex");
        if (!empty($h['Registration'])) {
            return ['type' => $h['Type'] ?? null, 'icao_type' => $h['ICAOTypeCode'] ?? null, 'manufacturer' => $h['Manufacturer'] ?? null,
                'registration' => $h['Registration'], 'owner' => $h['RegisteredOwners'] ?? null, 'source' => 'hexdb'];
        }
        return null;
    }, ['error_ttl' => 300]);
}

/** 起降地（用呼號查，同一個航班號偶爾會換航線，只存 1 天） */
function flight_route(string $callsign): ?array
{
    return cache_get("flightroute:$callsign", DAY, function () use ($callsign) {
        $r = flight_fetch("https://api.adsbdb.com/v0/callsign/$callsign")['response']['flightroute'] ?? null;
        if (!is_array($r)) {
            return null;
        }
        $end = fn($a) => ['iata' => $a['iata_code'] ?? null, 'name' => AIRPORT_NAMES_ZH[$a['iata_code'] ?? ''] ?? ($a['municipality'] ?? $a['name'] ?? ''),
            'lat' => isset($a['latitude']) ? (float) $a['latitude'] : null, 'lon' => isset($a['longitude']) ? (float) $a['longitude'] : null];
        return ['airline' => $r['airline']['name'] ?? null, 'origin' => $end($r['origin'] ?? []), 'destination' => $end($r['destination'] ?? [])];
    }, ['error_ttl' => 300]);
}

/** 機型、尾流等級、起降地 */
function flight_info(string $hex, string $callsign): array
{
    if (!preg_match('/^[0-9a-f]{6}$/', $hex)) {
        throw new AppError('ICAO24 格式不對', 400);
    }
    $out = ['icao24' => $hex, 'callsign' => $callsign, 'aircraft' => null, 'route' => null, 'errors' => []];
    require_once __DIR__ . '/air_db.php';
    try {
        $a = aircraft_info($hex);
        if ($a) {
            $code = strtoupper((string) $a['icao_type']);
            $t = air_aircraft_type($code);  // r12：機型資料庫（名稱、製造商、尾流等級、機身）
            $a['name'] = $t['name'] ?? TYPE_NAMES[$code] ?? trim(($a['manufacturer'] ? $a['manufacturer'] . ' ' : '') . ($a['type'] ?? ''));
            $a['wake'] = $t['wake_name'] ?? ($code === 'A388' ? '超重型（J）' : (in_array($code, WAKE_HEAVY, true) ? '重型（H）' : ($code ? '中型（M）' : null)));
            $a['body'] = $t['body'] ?? null;
        }
        $out['aircraft'] = $a;
    } catch (AppError $e) {
        $out['errors'][] = '機型：' . $e->getMessage();
    }
    if (preg_match('/^[A-Z]{3}[0-9][A-Z0-9]{0,4}$/', $callsign)) {
        try {
            $out['route'] = flight_route($callsign);
        } catch (AppError $e) {
            $out['errors'][] = '起降地：' . $e->getMessage();
        }
        // 定期班表：航班號、今天的表定起降時間、共用班號；ADS-B 資料庫查不到起降地時也用這個補
        try {
            $sched = air_route_by_callsign($callsign);
            if ($sched) {
                $out['schedule'] = $sched;
                if (!$out['route']) {
                    $out['route'] = ['airline' => $sched['airline'], 'source' => 'schedule',
                        'origin' => ['iata' => $sched['dep'], 'name' => $sched['dep_name'], 'lat' => null, 'lon' => null],
                        'destination' => ['iata' => $sched['arr'], 'name' => $sched['arr_name'], 'lat' => null, 'lon' => null]];
                }
            }
        } catch (Throwable $e) {
        }
    }
    return $out;
}

/** 這一趟已飛過的軌跡（OpenSky tracks，同一架 5 分鐘內不重查） */
function flight_track(string $hex): array
{
    if (!preg_match('/^[0-9a-f]{6}$/', $hex)) {
        throw new AppError('ICAO24 格式不對', 400);
    }
    return cache_get("flighttrack:$hex", 300, function () use ($hex) {
        $token = opensky_token();
        $res = http_request("https://opensky-network.org/api/tracks/all?icao24=$hex&time=0", ['timeout' => 20,
            'headers' => $token ? ["Authorization: Bearer $token"] : []]);
        if ($res['status'] === 404) {
            return ['points' => [], 'start' => null];
        }
        if ($res['status'] !== 200) {
            throw new AppError($res['status'] === 429 ? 'OpenSky 今天的軌跡查詢次數用完了' : "OpenSky 軌跡查詢失敗（HTTP {$res['status']}）", 502);
        }
        $d = json_decode($res['body'], true) ?: [];
        $pts = array_map(fn($p) => ['lon' => (float) $p[2], 'lat' => (float) $p[1], 'alt_ft' => $p[3] === null ? null : (int) round($p[3] * 3.28084),
            'ground' => (bool) ($p[5] ?? false)], array_filter($d['path'] ?? [], fn($p) => $p[1] !== null && $p[2] !== null));
        return ['points' => array_values($pts), 'start' => $d['startTime'] ?? null];
    }, ['error_ttl' => 300]);
}

function flight_positions(): array
{
    if (!FLIGHTS_ENABLED) {
        throw new AppError('沒有開啟飛機位置（.env 的 FLIGHTS）', 503);
    }
    $token = opensky_token();
    return cache_get('flights', $token ? 30 : 180, function () use ($token) {
        $q = http_build_query(['lamin' => 21.5, 'lomin' => 118.0, 'lamax' => 26.5, 'lomax' => 123.0, 'extended' => 1]);
        $res = http_request(OPENSKY_URL . "?$q", ['timeout' => 20, 'headers' => $token ? ["Authorization: Bearer $token"] : []]);
        if ($res['status'] === 429) {
            throw new AppError('OpenSky 今天的免費查詢次數用完了（在 .env 設定 OpenSky 帳號可以提高上限）', 503);
        }
        if ($res['status'] >= 400) {
            throw new AppError("OpenSky 回應錯誤 HTTP {$res['status']}", 502);
        }
        $data = json_decode($res['body'], true) ?: [];
        return collection(parse_opensky($data), ['time' => $data['time'] ?? null]);
    }, ['error_ttl' => 120, 'max_stale' => 600]);
}
