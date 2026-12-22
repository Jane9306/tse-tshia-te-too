<?php
// 在背景整理一個捷運系統的路線模型（網頁第一次需要時自動執行）：php tools/build_metro.php TRTC
require_once __DIR__ . '/../lib/bootstrap.php';
require_once LIB_DIR . '/metro.php';

$op = $argv[1] ?? '';
if (!isset(METRO_OPERATORS[$op])) {
    fwrite(STDERR, "不認得的營運單位：$op\n");
    exit(1);
}
$lock = fopen(DATA_DIR . "/state/metro-build-$op.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);  // 已經有另一個在跑
}
try {
    $model = metro_build($op);
    cache_put(METRO_MODEL_KEY . $op, $model);
    $summary = metro_model_summary($model);
    try {  // 後台「資料下載」那一列也跟著更新
        db_save(db(), 'seed_log', ['step', 'finished', 'result'],
            [['step' => '捷運路線模型 ' . METRO_OPERATORS[$op], 'finished' => date('Y-m-d H:i:s'), 'result' => mb_substr($summary, 0, 250)]]);
    } catch (Throwable $e) {
    }
    echo "{$op} 路線模型完成：{$summary}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "{$op}：" . $e->getMessage() . "\n");
    exit(1);
}
