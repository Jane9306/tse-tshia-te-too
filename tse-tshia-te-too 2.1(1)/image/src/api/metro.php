<?php
// 捷運、輕軌列車推估位置：metro.php?city=Taipei（這個縣市附近的系統）或 metro.php?operators=TRTC,NTMC
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/metro.php';

run_api(function () {
    tdx_require();
    $ops = param('operators') ? explode(',', param('operators')) : metro_operators_for(param('city'));
    $ops = array_values(array_filter($ops, fn($op) => isset(METRO_OPERATORS[$op])));
    if (!$ops) {
        return collection([], ['systems' => [], 'warnings' => [], 'loading' => []]);
    }
    return metro_positions($ops);
});
