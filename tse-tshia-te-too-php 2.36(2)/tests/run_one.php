<?php
// 跑一個測試檔：準備暫存資料夾、SQLite 資料庫、假的 TDX 金鑰，然後執行裡面每個 test_ 開頭的函式
$file = $argv[1];
$tmp = sys_get_temp_dir() . '/tse-test-' . getmypid() . '-' . mt_rand();
mkdir($tmp, 0777, true);
putenv("DATA_DIR=$tmp/data");
putenv("DB_DSN=sqlite:$tmp/test.db");
putenv('TDX_CLIENT_ID=test-id');
putenv('NO_SPAWN=1');
putenv('OSM_SHAPES=0');
putenv('DB_INTERCITY=0');
putenv('TDX_CLIENT_SECRET=test-secret');
putenv('TDX_RATE_PER_MINUTE=1000');
if (basename($file) === 'test_tdx_keys.php') {  // 三把金鑰
    putenv('TDX_CLIENT_ID_2=test-id-2');
    putenv('TDX_CLIENT_SECRET_2=test-secret-2');
    putenv('TDX_CLIENT_ID_3=test-id-3');
    putenv('TDX_CLIENT_SECRET_3=test-secret-3');
}
if (basename($file) === 'test_tdx_accounts.php') {  // 兩個帳號：第 1、2 組是主帳號，第 7 組（跳號）是「乙」
    putenv('TDX_CLIENT_ID_2=test-id-2');
    putenv('TDX_CLIENT_SECRET_2=test-secret-2');
    putenv('TDX_CLIENT_ID_7=test-id-7');
    putenv('TDX_CLIENT_SECRET_7=test-secret-7');
    putenv('TDX_ACCOUNT_7=乙');
}
if (basename($file) === 'test_tdx_total.php') {  // 三把金鑰，但總額度只有每分鐘 4 次
    putenv('TDX_CLIENT_ID_2=test-id-2');
    putenv('TDX_CLIENT_SECRET_2=test-secret-2');
    putenv('TDX_CLIENT_ID_3=test-id-3');
    putenv('TDX_CLIENT_SECRET_3=test-secret-3');
    putenv('TDX_TOTAL_PER_MINUTE=4');
}
putenv('DB_CITIES=Taipei');
putenv('DB_METRO_OPERATORS=TRTC');
putenv('NOMINATIM=0');
putenv('TRTC_USERNAME=');
putenv('TRTC_PASSWORD=');
putenv('GOOGLE_MAPS_API_KEY=');
putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');  // 星期三早上 8 點
// 在自己電腦：image/lib；在 Docker 裡（/app/tests）：/app/lib
require_once is_dir(__DIR__ . '/../image/lib') ? __DIR__ . '/../image/lib/bootstrap.php' : __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/helpers.php';
$before = get_defined_functions()['user'];
require $file;
$tests = array_filter(array_diff(get_defined_functions()['user'], $before), fn($f) => str_starts_with($f, 'test_'));
foreach ($tests as $t) {
    try {
        $t();
        echo "PASS $t\n";
    } catch (Throwable $e) {
        echo "FAIL {$t}：", $e->getMessage(), '（', basename($e->getFile()), ':', $e->getLine(), "）\n";
    }
}
