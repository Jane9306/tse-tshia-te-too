<?php
// 畫面測試用的 PHP 內建伺服器路由：api/*.php 改用假的 TDX 資料，其他檔案照常回傳
// php -S 127.0.0.1:8090 -t image/src tests/ui/router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!str_starts_with($path, '/api/')) {
    return false;
}
putenv('FAKE_NOW=' . (getenv('UI_FAKE_NOW') ?: '2026-11-25T08:00:00+08:00'));  // 可以用 UI_FAKE_NOW 換時間（例如凌晨）
putenv('NO_SPAWN=1');
require_once __DIR__ . '/../../image/lib/bootstrap.php';
require_once __DIR__ . '/fixtures.php';
fake_http(ui_routes());
$GLOBALS['METRO_BUILD_INLINE'] = true;
require __DIR__ . '/../../image/src' . $path;
