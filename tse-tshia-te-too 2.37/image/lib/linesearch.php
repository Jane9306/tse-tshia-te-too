<?php
// 查路線：輸入「14」「307路」「捷運綠線」「板南線」「152 次」「高鐵 0123」「CI100」，找出公車路線、捷運路線、火車車次、航班
require_once __DIR__ . '/rail.php';

// 路線顏色的叫法 → 哪些系統的哪條線
const LINE_ALIASES = [
    '綠線' => ['TRTC:G', 'TMRT:G'], '紅線' => ['TRTC:R', 'KRTC:R'], '藍線' => ['TRTC:BL'], '棕線' => ['TRTC:BR'], '橘線' => ['TRTC:O', 'KRTC:O'],
    '黃線' => ['NTMC:Y'], '環狀' => ['NTMC:Y', 'KLRT:C'], '機捷' => ['TYMC:A'], '機場' => ['TYMC:A'], '紫線' => ['TYMC:A'],
    '淡海' => ['NTDLRT:V'], '安坑' => ['NTALRT:K'], '輕軌' => ['NTDLRT:V', 'NTALRT:K', 'KLRT:C'], '中捷' => ['TMRT:G'], '高捷' => ['KRTC:R', 'KRTC:O'],
    '北捷' => ['TRTC:BL', 'TRTC:R', 'TRTC:G', 'TRTC:O', 'TRTC:BR'],
];
// 航空公司 IATA 兩碼 → ICAO 三碼（OpenSky 的呼號是 ICAO）
const IATA_TO_ICAO = ['CI' => 'CAL', 'BR' => 'EVA', 'JX' => 'SJX', 'IT' => 'TTW', 'AE' => 'MDA', 'B7' => 'UIA', 'CX' => 'CPA', 'UO' => 'HKE',
    'JL' => 'JAL', 'NH' => 'ANA', 'MM' => 'APJ', 'KE' => 'KAL', 'OZ' => 'AAR', 'SQ' => 'SIA', 'TR' => 'TGW', 'VJ' => 'VJC', 'PR' => 'PAL', 'CA' => 'CCA',
    'MU' => 'CES', 'CZ' => 'CSN', 'MF' => 'CXA', 'TG' => 'THA', 'EK' => 'UAE', 'KL' => 'KLM', 'UA' => 'UAL'];

function line_search(string $q, ?string $city = null, int $limit = 12, ?string $busCity = null): array
{
    $raw = trim($q);
    $out = ['bus' => [], 'metro' => [], 'train' => [], 'flight' => [], 'schedule' => [], 'notes' => []];
    // ---- 捷運、輕軌：線名、代碼、顏色 ----
    $want = [];
    foreach (LINE_ALIASES as $word => $lines) {
        if ($raw !== '' && mb_strpos($raw, $word) !== false) {
            $want = array_merge($want, $lines);
        }
    }
    $all = $raw === '' || preg_match('/^(捷運|輕軌|MRT|metro)$/iu', $raw);
    $metroRows = db_query('SELECT line_id, operator_id, code, name_zh, color FROM metro_line', [], true) ?? [];
    $core = preg_replace('/(捷運|線|輕軌)$/u', '', preg_replace('/^(臺北|台北|新北|桃園|臺中|台中|高雄)?(捷運)?/u', '', $raw));
    foreach ($metroRows as $r) {
        $key = "{$r['operator_id']}:{$r['code']}";
        $name = $r['name_zh'];
        $hit = $all ? (!$city || in_array($r['operator_id'], metro_operators_for($city), true))
            : (in_array($key, $want, true) || ($core !== '' && (mb_strpos($name, $core) !== false || strcasecmp($r['code'], $core) === 0)));
        if ($hit) {
            $out['metro'][] = ['operator' => $r['operator_id'], 'operator_name' => METRO_OPERATORS[$r['operator_id']] ?? $r['operator_id'],
                'line' => $r['code'], 'name' => $name, 'color' => $r['color'] ?: line_color($r['operator_id'], $r['code'])];
        }
    }
    // 站名、支線末端（「蘆洲」「小碧潭」「新北投」「崁頂」）：列出經過這一站的線，打開時直接選有這一站的支線
    if (!$all && $core !== '' && mb_strlen($core) >= 2) {
        $lineNames = array_column($metroRows, null, 'line_id');
        $rows = db_query('SELECT DISTINCT ls.line_id, s.name_zh FROM metro_line_station ls JOIN metro_station s ON s.station_id = ls.station_id
            WHERE s.name_zh LIKE ? LIMIT 20', ["%$core%"], true) ?? [];
        $have = array_flip(array_map(fn($m) => $m['operator'] . ':' . $m['line'], $out['metro']));
        foreach ($rows as $r) {
            $l = $lineNames[$r['line_id']] ?? null;
            if (!$l || isset($have["{$l['operator_id']}:{$l['code']}"])) {
                continue;
            }
            $have["{$l['operator_id']}:{$l['code']}"] = true;
            $out['metro'][] = ['operator' => $l['operator_id'], 'operator_name' => METRO_OPERATORS[$l['operator_id']] ?? $l['operator_id'], 'line' => $l['code'],
                'name' => $l['name_zh'], 'color' => $l['color'] ?: line_color($l['operator_id'], $l['code']), 'station' => $r['name_zh']];
        }
    }
    if ($all) {
        return $out;
    }
    // ---- 公車：路線名稱（「14」「14路」「307 公車」「1826」「紅 5」） ----
    $busQ = normalize(preg_replace('/(路|號)?(公車|客運)?$/u', '', preg_replace('/^(公車|客運)/u', '', $raw)));
    if ($busQ !== '' && !preg_match('/^(捷運|高鐵|臺鐵|台鐵|火車)|次$/u', $raw)) {
        // 選了縣市就只找那個縣市的公車（公路客運是 InterCity）
        $group = $busCity ? city_group($busCity) : [];  // 雙北：臺北市、新北市一起找
        $where = $group ? ' AND r.city IN (' . implode(',', array_fill(0, count($group), '?')) . ')' : '';
        // 先排序再取：完全一樣（「1」→ 1 路）> 開頭一樣（1 開頭的 1xx）> 包含；同一級先放地圖所在縣市的。
        // 原本先任意取 200 條再排，「1」這種很多路線都含有的號碼，1 路可能根本沒被取到（驗收回饋：查不到 1 號公車）
        $near = $city ? city_group($city) : [];
        // ORDER BY 不能放常數 0（SQLite 會當成第 0 欄），沒有縣市就不加這一項
        $nearSql = $near ? 'CASE WHEN r.city IN (' . implode(',', array_fill(0, count($near), '?')) . ') THEN 0 ELSE 1 END, ' : '';
        $rows = db_query('SELECT r.route_id, r.city, r.name_zh, r.departure, r.destination, o.name_zh AS operator FROM bus_route r
            LEFT JOIN operator o ON o.operator_id = r.operator_id WHERE r.search LIKE ?' . $where . '
            ORDER BY CASE WHEN r.search = ? THEN 0 WHEN r.search LIKE ? THEN 1 ELSE 2 END, ' . $nearSql . 'LENGTH(r.name_zh), r.name_zh LIMIT 200',
            array_merge(["%$busQ%"], $group, [$busQ, "$busQ%"], $near), true) ?? [];
        usort($rows, function ($a, $b) use ($busQ, $near) {
            $rank = fn($r) => [normalize($r['name_zh']) === $busQ ? 0 : (str_starts_with(normalize($r['name_zh']), $busQ) ? 1 : 2), in_array($r['city'], $near, true) ? 0 : 1,
                mb_strlen($r['name_zh'])];
            return $rank($a) <=> $rank($b);
        });
        foreach (array_slice($rows, 0, $limit) as $r) {
            $out['bus'][] = ['route' => $r['name_zh'], 'route_id' => $r['route_id'], 'city' => $r['city'], 'city_name' => $r['city'] === INTERCITY ? '公路客運' : (CITY_NAMES[$r['city']] ?? $r['city']),
                'from' => $r['departure'], 'to' => $r['destination'], 'operator' => $r['operator']];
        }
    }
    // ---- 臺鐵、高鐵車次（數字） ----
    $railWord = preg_match('/(高鐵|臺鐵|台鐵|火車|自強|莒光|區間|普悠瑪|太魯閣|車次|次$)/u', $raw);
    if (($railWord || preg_match('/^\d{1,4}$/', $raw)) && preg_match('/(\d{1,4})/', $raw, $m)) {
        $no = $m[1];
        $systems = preg_match('/高鐵/u', $raw) ? ['thsr'] : (preg_match('/(臺鐵|台鐵|自強|莒光|區間|普悠瑪|太魯閣)/u', $raw) ? ['tra'] : ['tra', 'thsr']);
        // 驗收單 P1：「高鐵0123」查不到——時刻表讀不到時原本會整個略過、什麼都不說。現在讀不到、今天沒開都寫出來
        $sysName = ['tra' => '臺鐵', 'thsr' => '高鐵'];
        $failed = [];
        foreach ($systems as $sys) {
            try {
                $model = rail_model($sys);
            } catch (AppError $e) {
                $failed[] = $sysName[$sys] . '時刻表暫時讀不到（' . $e->getMessage() . '）';
                continue;
            }
            foreach ($model['trains'] as $t) {
                if (ltrim($t['no'], '0') === ltrim($no, '0')) {
                    $out['train'][] = ['system' => $sys, 'no' => $t['no'], 'type' => $t['type'], 'from' => $t['from'], 'to' => $t['to'],
                        'dep' => rail_clock($t['stops'][0]['dep']), 'arr' => rail_clock(end($t['stops'])['arr'])];
                }
            }
        }
        $out['notes'] = array_merge($out['notes'], $failed);
        if (!$out['train'] && $railWord) {
            $ok = array_values(array_diff(array_map(fn($x) => $sysName[$x], $systems), array_map(fn($f) => mb_substr($f, 0, 2), $failed)));
            if ($ok) {
                $out['notes'][] = '今天（' . now_taipei()->format('n/j') . '）的' . implode('、', $ok) . '時刻表裡沒有 ' . $no . ' 次；有些車次只在特定日子開';
            }
        }
    }
    // ---- 航班定期班表（r12 航空資料庫）：沒在飛的班也查得到起降地、時間、星期、機型 ----
    require_once __DIR__ . '/air_db.php';
    $fp = flight_number_parts($raw);
    if ($fp && air_airline($fp[0])) {
        try {
            $out['schedule'] = array_slice(air_flight_schedules($fp[0], $fp[1]), 0, 6);
        } catch (Throwable $e) {
        }
    }
    // ---- 航班（CI100、CAL100、BR 198） ----
    $fq = strtoupper(str_replace(' ', '', $raw));
    if (preg_match('/^([A-Z][A-Z0-9])(\d{1,4})$/', $fq, $m) || preg_match('/^([A-Z]{3})(\d{1,4})$/', $fq, $m)) {
        $cs = (strlen($m[1]) === 2 ? (IATA_TO_ICAO[$m[1]] ?? $m[1]) : $m[1]) . $m[2];
        try {
            require_once __DIR__ . '/air.php';
            foreach (flight_positions()['features'] as $f) {
                if (str_starts_with($f['properties']['callsign'], $cs)) {
                    $out['flight'][] = ['icao24' => $f['properties']['icao24'], 'callsign' => $f['properties']['callsign'], 'airline' => $f['properties']['airline'],
                        'alt_ft' => $f['properties']['alt_ft'], 'phase' => $f['properties']['phase']];
                }
            }
        } catch (AppError $e) {
        }
    }
    return $out;
}
