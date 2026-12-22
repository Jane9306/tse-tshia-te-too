<?php
// 建立（或更新）車站資料庫。
//
// docker compose up 時，seed 這個服務會自動執行一次（見 docker-compose.yml），做完就結束。
// 免費方案的 TDX 每分鐘只能呼叫 5 次，第一次建完全部大約要 10～15 分鐘；網站在這期間照常可以用，
// 建資料庫的程式會留一次額度給網站。之後再啟動，7 天內做過的步驟會跳過（公車是 30 天）。
//
// 手動重建全部：docker compose run --rm seed php /app/tools/seed.php --force

require_once __DIR__ . '/../lib/bootstrap.php';
require_once LIB_DIR . '/seed.php';

exit(seed_main($argv ?? []));
