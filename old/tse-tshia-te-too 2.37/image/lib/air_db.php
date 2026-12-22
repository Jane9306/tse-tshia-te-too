<?php
// 航空資料庫（r12）：航空公司、機場、機型、定期航班班表。
//   航空公司、機場：TDX v2/Air/Airline、v2/Air/Airport（一個月更新一次），再補上程式裡的中文名稱、IATA／ICAO 對照
//   定期航班班表：TDX v2/Air/GeneralSchedule/Domestic、International（一週更新一次）
//   機型：程式裡的對照表（ICAO 機型代碼 → 名稱、製造商、尾流等級、機身）
// 都是低頻率下載，平常查航班、機場、機型只查資料庫，不花 TDX 點數。

require_once __DIR__ . '/air.php';
require_once __DIR__ . '/catalog.php';  // hhmm

/** ICAO 機型代碼 → [名稱, 製造商, 尾流等級（L 輕、M 中、H 重、J 超重）, 機身] */
const AIRCRAFT_TYPES = [
    'A319' => ['Airbus A319', 'Airbus', 'M', '窄體'], 'A320' => ['Airbus A320', 'Airbus', 'M', '窄體'], 'A20N' => ['Airbus A320neo', 'Airbus', 'M', '窄體'],
    'A321' => ['Airbus A321', 'Airbus', 'M', '窄體'], 'A21N' => ['Airbus A321neo', 'Airbus', 'M', '窄體'], 'BCS3' => ['Airbus A220-300', 'Airbus', 'M', '窄體'],
    'A332' => ['Airbus A330-200', 'Airbus', 'H', '廣體'], 'A333' => ['Airbus A330-300', 'Airbus', 'H', '廣體'], 'A339' => ['Airbus A330-900neo', 'Airbus', 'H', '廣體'],
    'A343' => ['Airbus A340-300', 'Airbus', 'H', '廣體'], 'A359' => ['Airbus A350-900', 'Airbus', 'H', '廣體'], 'A35K' => ['Airbus A350-1000', 'Airbus', 'H', '廣體'],
    'A388' => ['Airbus A380-800', 'Airbus', 'J', '廣體'],
    'B737' => ['Boeing 737-700', 'Boeing', 'M', '窄體'], 'B738' => ['Boeing 737-800', 'Boeing', 'M', '窄體'], 'B739' => ['Boeing 737-900', 'Boeing', 'M', '窄體'],
    'B38M' => ['Boeing 737 MAX 8', 'Boeing', 'M', '窄體'], 'B39M' => ['Boeing 737 MAX 9', 'Boeing', 'M', '窄體'], 'B752' => ['Boeing 757-200', 'Boeing', 'M', '窄體'],
    'B744' => ['Boeing 747-400', 'Boeing', 'H', '廣體'], 'B748' => ['Boeing 747-8', 'Boeing', 'H', '廣體'], 'B763' => ['Boeing 767-300', 'Boeing', 'H', '廣體'],
    'B772' => ['Boeing 777-200', 'Boeing', 'H', '廣體'], 'B77L' => ['Boeing 777-200LR／777F', 'Boeing', 'H', '廣體'], 'B77W' => ['Boeing 777-300ER', 'Boeing', 'H', '廣體'],
    'B788' => ['Boeing 787-8', 'Boeing', 'H', '廣體'], 'B789' => ['Boeing 787-9', 'Boeing', 'H', '廣體'], 'B78X' => ['Boeing 787-10', 'Boeing', 'H', '廣體'],
    'MD11' => ['McDonnell Douglas MD-11', 'McDonnell Douglas', 'H', '廣體'],
    'AT72' => ['ATR 72', 'ATR', 'M', '螺旋槳'], 'AT75' => ['ATR 72-500', 'ATR', 'M', '螺旋槳'], 'AT76' => ['ATR 72-600', 'ATR', 'M', '螺旋槳'],
    'DH8D' => ['De Havilland Dash 8-400', 'De Havilland Canada', 'M', '螺旋槳'], 'DHC6' => ['DHC-6 Twin Otter', 'De Havilland Canada', 'L', '螺旋槳'],
    'D228' => ['Dornier 228', 'Dornier', 'L', '螺旋槳'],
    'E190' => ['Embraer E190', 'Embraer', 'M', '區域噴射'], 'E195' => ['Embraer E195', 'Embraer', 'M', '區域噴射'], 'E290' => ['Embraer E190-E2', 'Embraer', 'M', '區域噴射'],
    'CRJ9' => ['Bombardier CRJ900', 'Bombardier', 'M', '區域噴射'],
];
const WAKE_NAMES = ['L' => '輕型（L）', 'M' => '中型（M）', 'H' => '重型（H）', 'J' => '超重型（J）'];

/** 航空公司：IATA 兩碼 → [ICAO 三碼, 國家]（中文名稱用 flight_lookup.php 的 AIRLINES） */
const AIRLINE_CODES = [
    'CI' => ['CAL', '台灣'], 'BR' => ['EVA', '台灣'], 'JX' => ['SJX', '台灣'], 'IT' => ['TTW', '台灣'], 'AE' => ['MDA', '台灣'], 'B7' => ['UIA', '台灣'],
    'CX' => ['CPA', '香港'], 'UO' => ['HKE', '香港'], 'HX' => ['CRK', '香港'], 'NX' => ['AMU', '澳門'],
    'JL' => ['JAL', '日本'], 'NH' => ['ANA', '日本'], 'MM' => ['APJ', '日本'], 'GK' => ['JJP', '日本'], 'BC' => ['SKY', '日本'],
    'KE' => ['KAL', '韓國'], 'OZ' => ['AAR', '韓國'], 'LJ' => ['JNA', '韓國'], 'TW' => ['TWB', '韓國'], '7C' => ['JJA', '韓國'], 'BX' => ['ABL', '韓國'],
    'SQ' => ['SIA', '新加坡'], 'TR' => ['TGW', '新加坡'], 'TG' => ['THA', '泰國'], 'SL' => ['TLM', '泰國'], 'VJ' => ['VJC', '越南'], 'VN' => ['HVN', '越南'],
    'PR' => ['PAL', '菲律賓'], '5J' => ['CEB', '菲律賓'], 'MH' => ['MAS', '馬來西亞'], 'AK' => ['AXM', '馬來西亞'], 'GA' => ['GIA', '印尼'],
    'EK' => ['UAE', '阿聯'], 'QR' => ['QTR', '卡達'], 'EY' => ['ETD', '阿聯'], 'KL' => ['KLM', '荷蘭'], 'UA' => ['UAL', '美國'], 'AA' => ['AAL', '美國'],
    'DL' => ['DAL', '美國'], 'AC' => ['ACA', '加拿大'], 'QF' => ['QFA', '澳洲'], 'CA' => ['CCA', '中國'], 'MU' => ['CES', '中國'], 'CZ' => ['CSN', '中國'],
    'MF' => ['CXA', '中國'], 'ZH' => ['CSZ', '中國'], 'HU' => ['CHH', '中國'], '3U' => ['CSC', '中國'], '9C' => ['CQH', '中國'],
    'FX' => ['FDX', '美國'], '5X' => ['UPS', '美國'], 'K4' => ['CKS', '美國'], '5Y' => ['GTI', '美國'], 'CV' => ['CLX', '盧森堡'], 'KZ' => ['NCA', '日本'],
    'RU' => ['ABW', '俄羅斯'],
];

// ---------- 解析 TDX ----------

/** 第一個有值的欄位（TDX 不同版本欄位名稱不太一樣） */
function air_pick(array $a, string ...$keys)
{
    foreach ($keys as $k) {
        if (isset($a[$k]) && $a[$k] !== '') {
            return $a[$k];
        }
    }
    return null;
}

/** TDX v2/Air/Airline → air_airline 的列（再補上程式裡的對照表，TDX 沒有的航空公司也查得到） */
function parse_airlines($raw): array
{
    $out = [];
    foreach (unwrap($raw) as $a) {
        $iata = strtoupper(trim((string) (air_pick($a, 'AirlineID', 'AirlineIATA') ?? '')));
        $icao = strtoupper(trim((string) (air_pick($a, 'AirlineICAO') ?? ''))) ?: (AIRLINE_CODES[$iata][0] ?? null);
        $id = $iata !== '' ? $iata : (string) $icao;
        if ($id === '' || strlen($id) > 3) {
            continue;
        }
        $nameZh = zh($a['AirlineName'] ?? null) ?: (AIRLINES[$icao ?? ''] ?? $id);
        $out[$id] = ['airline_id' => $id, 'icao' => $icao ?: null, 'name_zh' => $nameZh, 'name_en' => en($a['AirlineName'] ?? null),
            'country' => trim((string) (air_pick($a, 'AirlineNationality') ?? '')) ?: (AIRLINE_CODES[$iata][1] ?? null),
            'taiwan' => in_array($icao, TAIWAN_AIRLINES, true) ? 1 : 0, 'cargo' => in_array($icao, CARGO_AIRLINES, true) ? 1 : 0];
    }
    foreach (AIRLINE_CODES as $iata => [$icao, $country]) {
        if (!isset($out[$iata])) {
            $out[$iata] = ['airline_id' => $iata, 'icao' => $icao, 'name_zh' => AIRLINES[$icao] ?? $iata, 'name_en' => null, 'country' => $country,
                'taiwan' => in_array($icao, TAIWAN_AIRLINES, true) ? 1 : 0, 'cargo' => in_array($icao, CARGO_AIRLINES, true) ? 1 : 0];
        }
    }
    return array_values($out);
}

/** TDX v2/Air/Airport → air_airport 的列（國內外都留；臺灣的機場另外還在 terminal 表給地圖、搜尋用） */
function parse_air_airports($raw): array
{
    $out = [];
    foreach (unwrap($raw) as $a) {
        $iata = strtoupper(trim((string) (air_pick($a, 'AirportID', 'AirportIATA') ?? '')));
        if (!preg_match('/^[A-Z]{3}$/', $iata)) {
            continue;
        }
        $pos = $a['AirportPosition'] ?? [];
        $out[$iata] = ['iata' => $iata, 'icao' => strtoupper(trim((string) (air_pick($a, 'AirportICAO') ?? ''))) ?: null,
            'name_zh' => zh($a['AirportName'] ?? null) ?: (AIRPORT_NAMES_ZH[$iata] ?? $iata), 'name_en' => en($a['AirportName'] ?? null),
            'city_zh' => zh($a['AirportCityName'] ?? null) ?: null, 'country' => trim((string) (air_pick($a, 'AirportNationality') ?? '')) ?: null,
            'taiwan' => in_array($iata, TW_AIRPORTS, true) ? 1 : 0,
            'lat' => is_numeric($pos['PositionLat'] ?? null) ? (float) $pos['PositionLat'] : null,
            'lng' => is_numeric($pos['PositionLon'] ?? null) ? (float) $pos['PositionLon'] : null];
    }
    foreach (AIRPORT_NAMES_ZH as $iata => $zh) {  // TDX 沒列的常見機場：至少有中文名稱
        $out[$iata] ??= ['iata' => $iata, 'icao' => null, 'name_zh' => $zh, 'name_en' => null, 'city_zh' => null, 'country' => null,
            'taiwan' => in_array($iata, TW_AIRPORTS, true) ? 1 : 0, 'lat' => null, 'lng' => null];
    }
    return array_values($out);
}

/** TDX 定期航班班表 → air_schedule 的列；同一班不同期間、不同星期各一列 */
function parse_air_schedules($raw, string $scope): array
{
    $out = [];
    foreach (unwrap($raw) as $f) {
        $airline = strtoupper(trim((string) ($f['AirlineID'] ?? '')));
        $no = ltrim(strtoupper(trim((string) ($f['FlightNumber'] ?? ''))), ' ');
        if (str_starts_with($no, $airline) && $airline !== '') {  // 有些資料把航空公司代碼也寫進班號：CI100
            $no = substr($no, strlen($airline));
        }
        $dep = strtoupper(trim((string) ($f['DepartureAirportID'] ?? '')));
        $arr = strtoupper(trim((string) ($f['ArrivalAirportID'] ?? '')));
        $dt = hhmm($f['DepartureTime'] ?? null);
        if ($airline === '' || $no === '' || !preg_match('/^[A-Z]{3}$/', $dep) || !preg_match('/^[A-Z]{3}$/', $arr) || !$dt) {
            continue;
        }
        $days = '';
        foreach (WEEKDAYS as $d) {
            $days .= bus_flag_like($f[$d] ?? null) ? '1' : '0';
        }
        if ($days === '0000000') {
            continue;
        }
        $share = [];
        foreach ((array) ($f['CodeShare'] ?? []) as $c) {
            if (is_array($c) && !empty($c['AirlineID']) && !empty($c['FlightNumber'])) {
                $share[] = strtoupper($c['AirlineID']) . preg_replace('/^' . preg_quote(strtoupper($c['AirlineID']), '/') . '/', '', strtoupper((string) $c['FlightNumber']));
            }
        }
        $type = strtoupper(trim((string) (air_pick($f, 'AircraftType', 'AircraftTypeICAO') ?? '')));
        $out[] = ['airline_id' => $airline, 'flight_no' => $no, 'dep' => $dep, 'arr' => $arr, 'dep_time' => $dt, 'arr_time' => hhmm($f['ArrivalTime'] ?? null),
            'days' => $days, 'valid_from' => substr((string) ($f['ScheduleStartDate'] ?? ''), 0, 10) ?: '2000-01-01',
            'valid_to' => substr((string) ($f['ScheduleEndDate'] ?? ''), 0, 10) ?: null, 'scope' => $scope,
            'aircraft' => preg_match('/^[A-Z0-9]{3,4}$/', $type) ? $type : null, 'codeshare' => $share ? implode(',', array_unique($share)) : null];
    }
    return $out;
}

function bus_flag_like($v): bool
{
    return $v === true || $v === 1 || in_array(strtolower((string) $v), ['1', 'true', 'y'], true);
}

// ---------- 建資料庫（seed.php 呼叫） ----------

function step_air_reference(): string
{
    $airlines = parse_airlines(tdx_optional('v2/Air/Airline', MONTH));
    $airports = parse_air_airports(tdx_optional('v2/Air/Airport', MONTH));
    db_save(db(), 'air_airline', ['airline_id', 'icao', 'name_zh', 'name_en', 'country', 'taiwan', 'cargo'], $airlines);
    db_save(db(), 'air_airport', ['iata', 'icao', 'name_zh', 'name_en', 'city_zh', 'country', 'taiwan', 'lat', 'lng'], $airports);
    $types = [];
    foreach (AIRCRAFT_TYPES as $code => [$name, $maker, $wake, $body]) {
        $types[] = ['icao_type' => $code, 'name' => $name, 'maker' => $maker, 'wake' => $wake, 'body' => $body];
    }
    db_save(db(), 'air_aircraft_type', ['icao_type', 'name', 'maker', 'wake', 'body'], $types);
    return count($airlines) . ' 家航空公司、' . count($airports) . ' 個機場、' . count($types) . ' 種機型';
}

function step_air_schedules(): string
{
    $n = [];
    foreach (['domestic' => 'v2/Air/GeneralSchedule/Domestic', 'international' => 'v2/Air/GeneralSchedule/International'] as $scope => $path) {
        $rows = parse_air_schedules(tdx_optional($path, WEEK), $scope);
        if (!$rows) {  // 抓不到：留著上一次的班表，不要清空
            $n[] = ($scope === 'domestic' ? '國內線' : '國際線') . '沒有抓到（保留上次的）';
            continue;
        }
        db_query('DELETE FROM air_schedule WHERE scope = ?', [$scope]);
        db_save(db(), 'air_schedule', ['airline_id', 'flight_no', 'dep', 'arr', 'dep_time', 'arr_time', 'days', 'valid_from', 'valid_to', 'scope', 'aircraft', 'codeshare'], $rows);
        $n[] = ($scope === 'domestic' ? '國內線 ' : '國際線 ') . count($rows) . ' 筆';
    }
    return implode('、', $n);
}

// ---------- 查詢 ----------

/** 「CI100」「CI 100」「CAL100」「ci0100」→ ['CI', '100']；看不懂回傳 null */
function flight_number_parts(string $q): ?array
{
    $q = strtoupper(preg_replace('/\s+/', '', $q));
    if (preg_match('/^([A-Z]{3})(\d{1,4}[A-Z]?)$/', $q, $m)) {  // ICAO 三碼（呼號）
        $iata = array_search($m[1], array_map(fn($x) => $x[0], AIRLINE_CODES), true);
        return $iata === false ? null : [$iata, ltrim($m[2], '0') ?: '0'];
    }
    if (preg_match('/^([A-Z][A-Z0-9]|[0-9][A-Z])(\d{1,4}[A-Z]?)$/', $q, $m)) {
        return [$m[1], ltrim($m[2], '0') ?: '0'];
    }
    return null;
}

function air_airline(string $code): ?array
{
    $code = strtoupper($code);
    $r = db_query('SELECT * FROM air_airline WHERE airline_id = ? OR icao = ? LIMIT 1', [$code, $code], true)[0] ?? null;
    if ($r) {
        return $r;
    }
    foreach (AIRLINE_CODES as $iata => [$icao, $country]) {  // 資料庫還沒建：用程式裡的對照表
        if ($iata === $code || $icao === $code) {
            return ['airline_id' => $iata, 'icao' => $icao, 'name_zh' => AIRLINES[$icao] ?? $iata, 'name_en' => null, 'country' => $country,
                'taiwan' => (int) in_array($icao, TAIWAN_AIRLINES, true), 'cargo' => (int) in_array($icao, CARGO_AIRLINES, true)];
        }
    }
    return null;
}

function air_airport_name(string $iata): string
{
    static $names = null;
    if ($names === null) {
        $names = [];
        foreach (db_query('SELECT iata, name_zh, city_zh FROM air_airport', [], true) ?? [] as $r) {
            $names[$r['iata']] = $r;
        }
    }
    $r = $names[$iata] ?? null;
    if (isset(AIRPORT_NAMES_ZH[$iata])) {
        return AIRPORT_NAMES_ZH[$iata];
    }
    return $r ? (preg_replace('/(國際)?(航空站|機場)$/u', '', (string) $r['name_zh']) ?: $iata) : $iata;
}

function air_aircraft_type(?string $code): ?array
{
    $code = strtoupper(trim((string) $code));
    if ($code === '') {
        return null;
    }
    $r = db_query('SELECT * FROM air_aircraft_type WHERE icao_type = ?', [$code], true)[0] ?? null;
    if (!$r && isset(AIRCRAFT_TYPES[$code])) {
        [$name, $maker, $wake, $body] = AIRCRAFT_TYPES[$code];
        $r = ['icao_type' => $code, 'name' => $name, 'maker' => $maker, 'wake' => $wake, 'body' => $body];
    }
    if (!$r) {
        return null;
    }
    $r['wake_name'] = WAKE_NAMES[$r['wake']] ?? null;
    return $r;
}

/** 星期字串（'1111100'）→「每天」「週一至五」「週一、三、五」 */
function air_days_text(string $days): string
{
    if ($days === '1111111') {
        return '每天';
    }
    $names = ['一', '二', '三', '四', '五', '六', '日'];
    $on = [];
    foreach (str_split($days) as $i => $c) {
        if ($c === '1') {
            $on[] = $i;
        }
    }
    if (count($on) >= 3 && end($on) - $on[0] === count($on) - 1) {
        return '週' . $names[$on[0]] . '至' . $names[end($on)];
    }
    return '週' . implode('、', array_map(fn($i) => $names[$i], $on));
}

/**
 * 一個航班號的定期班表（今天有效的優先）：[{flight, airline, dep, dep_name, arr, arr_name, dep_time, arr_time, days, days_text, today, valid_from, valid_to, aircraft, codeshare}]
 * 也找「共用班號」：查 BR2196 找得到實際執飛的那班
 */
function air_flight_schedules(string $airline, string $no, ?DateTimeImmutable $day = null): array
{
    $day = $day ?? now_taipei();
    $date = $day->format('Y-m-d');
    $wd = (int) $day->format('N') - 1;
    $code = $airline . $no;
    $rows = db_query('SELECT * FROM air_schedule WHERE (airline_id = ? AND flight_no = ?) OR codeshare LIKE ? ORDER BY dep_time LIMIT 40',
        [$airline, $no, "%$code%"], true) ?? [];
    $out = [];
    foreach ($rows as $r) {
        if ($r['codeshare'] !== null && !($r['airline_id'] === $airline && $r['flight_no'] === $no)
            && !in_array($code, explode(',', (string) $r['codeshare']), true)) {
            continue;  // LIKE 撈到的是別的班號（例如 CI10 撈到 CI100）
        }
        if ($r['valid_to'] !== null && $r['valid_to'] < $date) {
            continue;  // 已經結束的期間
        }
        $al = air_airline($r['airline_id']);
        $type = air_aircraft_type($r['aircraft']);
        $out[] = ['flight' => $r['airline_id'] . $r['flight_no'], 'airline' => $al['name_zh'] ?? $r['airline_id'], 'airline_id' => $r['airline_id'],
            'icao' => $al['icao'] ?? null, 'operated_by' => $r['airline_id'] . $r['flight_no'] !== $code ? ($al['name_zh'] ?? $r['airline_id']) : null,
            'dep' => $r['dep'], 'dep_name' => air_airport_name($r['dep']), 'arr' => $r['arr'], 'arr_name' => air_airport_name($r['arr']),
            'dep_time' => $r['dep_time'], 'arr_time' => $r['arr_time'], 'days' => $r['days'], 'days_text' => air_days_text($r['days']),
            'today' => $r['days'][$wd] === '1' && $r['valid_from'] <= $date, 'valid_from' => $r['valid_from'], 'valid_to' => $r['valid_to'],
            'scope' => $r['scope'], 'aircraft' => $type ? $type['name'] : $r['aircraft'],
            'codeshare' => $r['codeshare'] ? array_values(array_filter(explode(',', $r['codeshare']), fn($c) => $c !== $code)) : []];
    }
    usort($out, fn($a, $b) => [!$a['today'], $a['valid_from'] > $date, $a['dep_time']] <=> [!$b['today'], $b['valid_from'] > $date, $b['dep_time']]);
    return $out;
}

/** 呼號（OpenSky 的 CAL100）→ 今天的定期班表（ADS-B 查不到起降地時用） */
function air_route_by_callsign(string $callsign): ?array
{
    $p = flight_number_parts($callsign);
    if (!$p) {
        return null;
    }
    foreach (air_flight_schedules($p[0], $p[1]) as $s) {
        if ($s['today']) {
            return $s;
        }
    }
    return null;
}

/** 機場今天的定期班表統計：飛往哪些地方、各幾班（看板沒有資料時的參考） */
function air_airport_routes(string $iata, ?DateTimeImmutable $day = null): array
{
    $day = $day ?? now_taipei();
    $date = $day->format('Y-m-d');
    $wd = (int) $day->format('N');
    $rows = db_query("SELECT arr, airline_id, COUNT(*) AS n FROM air_schedule WHERE dep = ? AND SUBSTR(days, $wd, 1) = '1' AND valid_from <= ?
        AND (valid_to IS NULL OR valid_to >= ?) GROUP BY arr, airline_id", [strtoupper($iata), $date, $date], true) ?? [];
    $by = [];
    foreach ($rows as $r) {
        $by[$r['arr']]['n'] = ($by[$r['arr']]['n'] ?? 0) + (int) $r['n'];
        $by[$r['arr']]['airlines'][] = air_airline($r['airline_id'])['name_zh'] ?? $r['airline_id'];
    }
    $out = [];
    foreach ($by as $arr => $x) {
        $out[] = ['arr' => $arr, 'arr_name' => air_airport_name($arr), 'flights' => $x['n'], 'airlines' => array_values(array_unique($x['airlines']))];
    }
    usort($out, fn($a, $b) => [$b['flights'], $a['arr']] <=> [$a['flights'], $b['arr']]);  // 班次多的在前；一樣多照代碼
    return $out;
}
