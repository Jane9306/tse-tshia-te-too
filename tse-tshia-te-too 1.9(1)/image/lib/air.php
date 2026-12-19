<?php
// 國內航班：機場（TDX v2/Air/Airport）、即時起降看板（TDX FIDS）、飛機即時位置（OpenSky Network 的 ADS-B，不用帳號也能用）
// 臺灣的機場（IATA 代碼）
const TW_AIRPORTS = ['TPE', 'TSA', 'KHH', 'RMQ', 'TNN', 'CYI', 'HUN', 'TTT', 'MZG', 'KNH', 'LZN', 'MFK', 'KYD', 'GNI', 'WOT', 'CMJ', 'HCN'];
const OPENSKY_URL = 'https://opensky-network.org/api/states/all';
const OPENSKY_TOKEN_URL = 'https://auth.opensky-network.org/auth/realms/opensky-network/protocol/openid-connect/token';
define('OPENSKY_CLIENT_ID', env('OPENSKY_CLIENT_ID', ''));
define('OPENSKY_CLIENT_SECRET', env('OPENSKY_CLIENT_SECRET', ''));
define('FLIGHTS_ENABLED', env_flag('FLIGHTS', true));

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

/** OpenSky 的 state vector → 地圖的點（欄位順序見 OpenSky 文件） */
function parse_opensky(array $data): array
{
    $features = [];
    foreach ($data['states'] ?? [] as $s) {
        if (count($s) < 15 || $s[5] === null || $s[6] === null) {
            continue;
        }
        $features[] = point_feature((float) $s[5], (float) $s[6], ['icao24' => $s[0], 'callsign' => trim((string) $s[1]), 'country' => $s[2],
            'altitude' => $s[13] ?? $s[7], 'on_ground' => (bool) $s[8], 'speed' => $s[9] === null ? null : (int) round($s[9] * 3.6),
            'track' => $s[10], 'vrate' => $s[11]]);
    }
    return $features;
}

function flight_positions(): array
{
    if (!FLIGHTS_ENABLED) {
        throw new AppError('沒有開啟飛機位置（.env 的 FLIGHTS）', 503);
    }
    $token = opensky_token();
    return cache_get('flights', $token ? 30 : 180, function () use ($token) {
        $q = http_build_query(['lamin' => 21.5, 'lomin' => 118.0, 'lamax' => 26.5, 'lomax' => 123.0]);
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
