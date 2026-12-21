<?php
// 路線規劃：journeys.php?from=25.0145,121.5343&to=25.0478,121.5170&when=2026-12-19T08:30&arrive=0&modes=3,4,5,6,7,8,9&bike=0&min_transfer=0&count=5
//   travel=walk：只要步行路線；平常（大眾運輸）也會附上 walk（5 公里內），前端顯示「走路要幾分」
// 回傳 TDX 規劃的方案，加上「大家常這樣走」（資料庫 trip_pattern）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/maas.php';
require_once LIB_DIR . '/trip_patterns.php';
require_once LIB_DIR . '/walk.php';
require_once LIB_DIR . '/custom_routes.php';
require_once LIB_DIR . '/hints.php';
require_once LIB_DIR . '/progress.php';

function point_param(string $name, string $label): array
{
    $v = (string) param($name, '');
    if (!preg_match('/^\s*(-?\d+(\.\d+)?)\s*,\s*(-?\d+(\.\d+)?)\s*$/', $v, $m)) {
        throw new AppError("要給 {$name}（{$label}的緯度,經度）", 400);
    }
    [$lat, $lon] = [(float) $m[1], (float) $m[3]];
    if ($lat < 20.5 || $lat > 27 || $lon < 117.5 || $lon > 123.5) {
        throw new AppError("{$label}不在臺灣範圍內", 400);
    }
    return [$lat, $lon];
}

run_api(function () {
    plan_progress_start(param('progress') === null ? null : (string) param('progress'));
    $o = point_param('from', '出發地');
    $d = point_param('to', '目的地');
    $when = null;
    if (($w = (string) param('when', '')) !== '') {
        try {
            $when = new DateTimeImmutable($w, new DateTimeZone('Asia/Taipei'));
        } catch (Exception $e) {
            throw new AppError('時間格式不對', 400);
        }
    }
    $arriveBy = param('arrive', '0') === '1';
    $fromName = mb_substr((string) param('from_name', ''), 0, 60);
    $toName = mb_substr((string) param('to_name', ''), 0, 60);
    if (param('travel', 'transit') === 'walk') {  // 只要步行
        $walk = walk_journey($o, $d, $when, $arriveBy, $fromName, $toName);
        if (!$walk) {
            throw new AppError('距離超過 ' . WALK_MAX_KM . ' 公里，不適合步行，請改用大眾運輸', 400);
        }
        return ['journeys' => [$walk], 'popular' => [], 'walk_only' => true, 'generated' => iso_time(now_taipei()),
            'warnings' => $walk['estimated'] ? ['步行路線暫時算不到，時間依直線距離估算'] : []];
    }
    $walk = distance_m($o[0], $o[1], $d[0], $d[1]) <= 5000 ? walk_journey($o, $d, $when, $arriveBy, $fromName, $toName) : null;
    $modes = (string) param('modes', '');
    // YouBike：bike_start（起點騎）、bike_end（終點騎）；舊的 bike=1 是兩個都騎
    $bs = param('bike_start');
    $be = param('bike_end');
    if ($bs !== null || $be !== null) {
        $start = $bs === '1';
        $end = $be === '1';
    } else {
        $start = $end = param('bike', '0') === '1';
    }
    $opts = ['transit' => preg_match('/^[3-9](,[3-9])*$/', $modes) ? $modes : null, 'bike' => $start || $end, 'bike_start' => $start, 'bike_end' => $end];
    try {
        $result = maas_plan($o, $d, $when, $arriveBy, param_int('count', 5, 1, 10), $opts, param_int('min_transfer', 0, 0, 30));
    } catch (AppError $e) {
        if (!$walk || $e->status !== 404) {
            throw $e;
        }
        // 找不到大眾運輸，但走得到：給步行
        $result = ['journeys' => [], 'warnings' => [$e->getMessage()], 'generated' => iso_time(now_taipei())];
    }
    plan_progress('extra', '步行路線、大家常走的路線');
    $result['walk'] = $walk;
    $popular = [];
    try {
        $popular = trip_popular(['lat' => $o[0], 'lon' => $o[1]], ['lat' => $d[0], 'lon' => $d[1]]);
    } catch (Throwable $e) {
    }
    $bySig = array_column($popular, 'times', 'signature');
    foreach ($result['journeys'] as &$j) {  // 跟大家常選的一樣的方案加上標記
        $sig = trip_signature(trip_summary($j));
        if (isset($bySig[$sig])) {
            $j['popular'] = $bySig[$sig];
        }
    }
    unset($j);
    $result['popular'] = $popular;
    // 使用者自訂路線：起訖點都在附近的，照這次的出發（抵達）時間估算
    $result['custom'] = [];
    try {
        $start = ($when ?? now_taipei())->getTimestamp();
        $oo = ['name' => $fromName !== '' ? $fromName : '出發地', 'lat' => $o[0], 'lon' => $o[1]];
        $dd = ['name' => $toName !== '' ? $toName : '目的地', 'lat' => $d[0], 'lon' => $d[1]];
        foreach (custom_find($oo, $dd) as $route) {
            $result['custom'][] = custom_journey($route, $oo, $dd, $start, $arriveBy);
        }
    } catch (Throwable $e) {
        error_log('自訂路線：' . $e->getMessage());
    }
    // 站內、站牌提示：捷運幾號出口最近、公車站牌在哪一邊
    $oo = ['name' => $fromName, 'lat' => $o[0], 'lon' => $o[1]];
    $dd = ['name' => $toName, 'lat' => $d[0], 'lon' => $d[1]];
    journeys_add_hints($result['journeys'], $oo, $dd);
    journeys_add_hints($result['custom'], $oo, $dd);
    require_once LIB_DIR . '/fares.php';
    try {
        journeys_add_metro_fares($result['custom']);  // 自訂路線的捷運段也補票價
    } catch (Throwable $e) {
        error_log('自訂路線票價：' . $e->getMessage());
    }
    return $result;
});
