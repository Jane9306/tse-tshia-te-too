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
