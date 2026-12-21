<?php
// 路線規劃的進度：規劃要查好幾次 TDX、檢查轉乘、算票價，可能要十幾秒。
// 前端給一個隨機代碼（progress=…），這裡每做完一步就寫進快取，前端用 plan_progress.php 輪詢，畫面照實際步驟打勾。
// 只記步驟名稱、秒數、方案數，不記起訖點；規劃結束就刪掉。

const PLAN_STEPS = ['query' => '查詢大眾運輸方案', 'more' => '找更多班次', 'check' => '檢查轉乘接不接得上',
    'live' => '加上即時動態', 'fare' => '計算票價', 'extra' => '整理結果'];

function plan_progress_start(?string $token): void
{
    if ($token !== null && preg_match('/^[a-f0-9]{16,32}$/', $token)) {
        $GLOBALS['PLAN_PROGRESS'] = $token;
        $GLOBALS['PLAN_PROGRESS_STATE'] = ['started' => microtime(true), 'stage' => 'start', 'detail' => '', 'steps' => []];
        register_shutdown_function('plan_progress_end');
    }
}

/** 記一步；$detail 是給人看的一句話（例如「第 2 次查詢」「找到 6 個，排除 1 個接不上的」） */
function plan_progress(string $stage, string $detail = ''): void
{
    $tok = $GLOBALS['PLAN_PROGRESS'] ?? null;
    if (!$tok) {
        return;
    }
    $p = $GLOBALS['PLAN_PROGRESS_STATE'];
    $p['stage'] = $stage;
    $p['detail'] = $detail;
    $p['steps'][$stage] = round(microtime(true) - $p['started'], 1);
    $GLOBALS['PLAN_PROGRESS_STATE'] = $p;
    cache_put("plan-progress:$tok", $p);
}

function plan_progress_read(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{16,32}$/', $token)) {
        return null;
    }
    return cache_peek("plan-progress:$token", 300);
}

function plan_progress_end(): void
{
    $tok = $GLOBALS['PLAN_PROGRESS'] ?? null;
    if ($tok) {
        @unlink(cache_path("plan-progress:$tok"));
        $GLOBALS['PLAN_PROGRESS'] = null;
    }
}
