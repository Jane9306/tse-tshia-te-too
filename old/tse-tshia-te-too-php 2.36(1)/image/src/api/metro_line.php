<?php
// 捷運整條線：每站兩個方向下一班車、列車位置、車廂擁擠度（臺北捷運）
// metro_line.php?operator=TRTC&line=BL
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/sheets.php';

run_api(function () {
    $op = strtoupper((string) param('operator', ''));
    $line = (string) param('line', '');
    if (!isset(METRO_OPERATORS[$op]) || !preg_match('/^[A-Za-z0-9]{1,4}$/', $line)) {
        throw new AppError('要給 operator（系統）和 line（路線代碼）', 400);
    }
    return metro_line_sheet($op, $line);
});
