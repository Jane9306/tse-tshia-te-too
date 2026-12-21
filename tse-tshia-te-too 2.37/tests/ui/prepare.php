<?php
// 準備畫面測試用的資料：SQLite 資料庫 + 假的 TDX 資料（php tests/ui/prepare.php /tmp/tse-ui）
$dir = $argv[1];
@mkdir($dir, 0777, true);
@unlink("$dir/ui.db");
putenv("DATA_DIR=$dir/data");
putenv("DB_DSN=sqlite:$dir/ui.db");
putenv('TDX_CLIENT_ID=x');
putenv('TDX_CLIENT_SECRET=y');
putenv('TDX_RATE_PER_MINUTE=1000');
putenv('DB_CITIES=Taipei');
putenv('DB_METRO_OPERATORS=TRTC');
require __DIR__ . '/../../image/lib/bootstrap.php';
require __DIR__ . '/fixtures.php';
putenv('FAKE_NOW=2026-11-25T08:00:00+08:00');
fake_http(ui_routes());
echo run_seed();
// 公共自行車的歷史紀錄：過去兩週同一個時段（看板的長條圖、容易沒車的站）
require_once LIB_DIR . '/history.php';
$base = new DateTimeImmutable('2026-11-25T00:05:00+08:00');
for ($d = 1; $d <= 14; $d++) {
    for ($slot = 0; $slot < 48; $slot += 1) {
        $t = $base->modify("-$d days")->modify('+' . ($slot * 30) . ' minutes');
        $routes = ui_routes();
        $rent = (int) max(0, round(8 + 7 * sin(($slot - 14) / 7.6)));  // 早上被借光、晚上回來
        $routes['v2/Bike/Availability/City/Taipei'] = [
            ['StationUID' => 'TPE500101001', 'AvailableRentBikes' => $rent, 'AvailableReturnBikes' => 28 - $rent, 'ServiceStatus' => 1],
            ['StationUID' => 'TPE500101002', 'AvailableRentBikes' => $slot >= 14 && $slot <= 20 ? 0 : 6, 'AvailableReturnBikes' => 14, 'ServiceStatus' => 1],
            ['StationUID' => 'TPE500101003', 'AvailableRentBikes' => 9, 'AvailableReturnBikes' => 7, 'ServiceStatus' => 1]];
        fake_http($routes);
        cache_forget_memory();
        @unlink(cache_path('tdx:v2/Bike/Availability/City/Taipei'));
        record_bike('Taipei', $t);
    }
}
echo "\n歷史紀錄完成\n";
