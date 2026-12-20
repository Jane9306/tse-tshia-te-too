<?php
// TDX 總額度：有三把金鑰，但 TDX 核准的總額度比「每把上限 × 3」少時，用 TDX_TOTAL_PER_MINUTE 限制

function test_total_cap_is_respected()
{
    reset_state();
    eq(count(TDX_KEYS), 3);
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 2]));
    eq(tdx_limit(), 4, '每把 2 次 × 3 把 = 6，但總額度設 4');
    $used = [];
    for ($i = 0; $i < 4; $i++) {
        $used[] = tdx_acquire('high', 0.5);
    }
    eq(count($used), 4);
    $err = null;
    try {
        tdx_acquire('high', 0.5);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_contains((string) $err, '每分鐘 4 次'), true, '總額度用完就要等，不會因為還有金鑰沒滿就繼續送');
}
