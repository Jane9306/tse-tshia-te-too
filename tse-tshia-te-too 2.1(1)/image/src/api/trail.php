<?php
// 一台公車最近 30 分鐘的 GPS 軌跡（從資料庫的 bus_trail 查）
// trail.php?plate=EAL-0001&minutes=30
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/trail.php';

run_api(function () {
    $plate = trim((string) param('plate', ''));
    if ($plate === '') {
        throw new AppError('要給 plate（車牌）', 400);
    }
    return ['plate' => $plate, 'points' => trail_points($plate, param_int('minutes', 30, 1, 180))];
});
