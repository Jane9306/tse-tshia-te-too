<?php
// 路線規劃：journeys.php?from=25.0145,121.5343&to=25.0478,121.5170&when=2026-12-19T08:30&arrive=0&modes=3,4,5,6,7,8,9&bike=0&min_transfer=0&count=5
// 回傳 TDX 規劃的方案，加上「大家常這樣走」（資料庫 trip_pattern）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/maas.php';
require_once LIB_DIR . '/trip_patterns.php';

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
    $modes = (string) param('modes', '');
    $opts = ['transit' => preg_match('/^[3-9](,[3-9])*$/', $modes) ? $modes : null, 'bike' => param('bike', '0') === '1'];
    $result = maas_plan($o, $d, $when, param('arrive', '0') === '1', param_int('count', 5, 1, 10), $opts, param_int('min_transfer', 0, 0, 30));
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
    return $result;
});
