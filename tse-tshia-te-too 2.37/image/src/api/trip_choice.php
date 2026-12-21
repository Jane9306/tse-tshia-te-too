<?php
// 記下「有人選了這個方案」（POST JSON：{from: {lat, lon}, to: {lat, lon}, journey: {...}}）
// 只存大約的起訖格子和搭法，不存使用者資料
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/trip_patterns.php';

run_api(function () {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new AppError('請用 POST', 405);
    }
    $body = json_body();
    foreach (['from', 'to'] as $k) {
        if (!isset($body[$k]['lat'], $body[$k]['lon']) || !is_numeric($body[$k]['lat']) || !is_numeric($body[$k]['lon'])) {
            throw new AppError("缺少 {$k} 的座標", 400);
        }
    }
    if (!isset($body['journey']['legs']) || !is_array($body['journey']['legs']) || count($body['journey']['legs']) > 40) {
        throw new AppError('缺少方案內容', 400);
    }
    return ['saved' => trip_record($body['from'], $body['to'], $body['journey'])];
});
