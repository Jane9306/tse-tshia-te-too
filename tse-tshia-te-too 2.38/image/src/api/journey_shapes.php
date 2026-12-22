<?php
// 路線規劃每一段沿著道路、軌道的形狀（POST JSON：{legs: [{mode, line, from: {lat, lon}, to: {lat, lon}, via: [{lat, lon}]}]}）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/legshape.php';

run_api(function () {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new AppError('請用 POST', 405);
    }
    $legs = json_body()['legs'] ?? null;
    if (!is_array($legs) || count($legs) > 30) {
        throw new AppError('缺少行程段落', 400);
    }
    $out = [];
    foreach ($legs as $leg) {
        try {
            $out[] = is_array($leg) ? leg_shape($leg) : null;
        } catch (Throwable $e) {
            $out[] = null;
        }
    }
    return ['shapes' => $out];
});
