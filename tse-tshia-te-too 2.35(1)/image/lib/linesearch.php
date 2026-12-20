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
    $out = ['bus' => [], 'metro' => [], 'train' => [], 'flight' => []];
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
    if ($all) {
        return $out;
    }
    // ---- 公車：路線名稱（「14」「14路」「307 公車」「1826」「紅 5」） ----
    $busQ = normalize(preg_replace('/(路|號)?(公車|客運)?$/u', '', preg_replace('/^(公車|客運)/u', '', $raw)));
    if ($busQ !== '' && !preg_match('/^(捷運|高鐵|臺鐵|台鐵|火車)|次$/u', $raw)) {
        // 選了縣市就只找那個縣市的公車（公路客運是 InterCity）
        $group = $busCity ? city_group($busCity) : [];  // 雙北：臺北市、新北市一起找
        $where = $group ? ' AND r.city IN (' . implode(',', array_fill(0, count($group), '?')) . ')' : '';
        $rows = db_query('SELECT r.route_id, r.city, r.name_zh, r.departure, r.destination, o.name_zh AS operator FROM bus_route r
            LEFT JOIN operator o ON o.operator_id = r.operator_id WHERE r.search LIKE ?' . $where . ' LIMIT 200',
            array_merge(["%$busQ%"], $group), true) ?? [];
        $near = $city ? city_group($city) : [];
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
        foreach ($systems as $sys) {
            try {
                $model = rail_model($sys);
            } catch (AppError $e) {
                continue;
            }
            foreach ($model['trains'] as $t) {
                if (ltrim($t['no'], '0') === ltrim($no, '0')) {
                    $out['train'][] = ['system' => $sys, 'no' => $t['no'], 'type' => $t['type'], 'from' => $t['from'], 'to' => $t['to'],
                        'dep' => rail_clock($t['stops'][0]['dep']), 'arr' => rail_clock(end($t['stops'])['arr'])];
                }
            }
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
