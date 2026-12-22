<?php
// 路線規劃進度：plan_progress.php?token=（前端產生的隨機代碼）→ { stage, detail, steps: {query: 0.4, check: 3.1, …} }
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/progress.php';

header('Cache-Control: no-store');
run_api(function () {
    $p = plan_progress_read((string) param('token', ''));
    return $p ? ['stage' => $p['stage'], 'detail' => $p['detail'], 'steps' => $p['steps'], 'elapsed' => round(microtime(true) - $p['started'], 1)]
        : ['stage' => null];
});
