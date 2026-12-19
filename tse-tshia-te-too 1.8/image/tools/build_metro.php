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
    cache_put("metro-model:$op", metro_build($op));
    echo "{$op} 路線模型完成\n";
} catch (Throwable $e) {
    fwrite(STDERR, "{$op}：" . $e->getMessage() . "\n");
    exit(1);
}
