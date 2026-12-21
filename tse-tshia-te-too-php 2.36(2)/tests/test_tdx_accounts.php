<?php
// r11：最多 12 組金鑰、分帳號平均使用、點數保護、被拒的金鑰跳過、金鑰變多不加快更新

/** 每個測試從乾淨的排隊、用量、Token 檔開始 */
function fresh_tdx(): void
{
    reset_state();
    foreach (glob(tdx_dir() . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

function test_twelve_slots_and_accounts()
{
    eq(array_column(TDX_KEYS, 'account'), ['主帳號', '主帳號', '乙'], '第 7 組跳號也讀得到，帳號名稱照 TDX_ACCOUNT_7');
    for ($n = 2; $n <= 13; $n++) {
        putenv("TDX_CLIENT_ID_$n=id-$n");
        putenv("TDX_CLIENT_SECRET_$n=secret-$n");
    }
    $keys = tdx_keys_from_env();
    eq(count($keys), 12, '最多 12 組，第 13 組不讀');
    eq(end($keys)['name'], 'TDX_CLIENT_ID_12');
    for ($n = 2; $n <= 13; $n++) {
        putenv("TDX_CLIENT_ID_$n");
        putenv("TDX_CLIENT_SECRET_$n");
    }
    putenv('TDX_CLIENT_ID_7=test-id-7');
    putenv('TDX_CLIENT_SECRET_7=test-secret-7');
    putenv('TDX_CLIENT_ID_2=test-id-2');
    putenv('TDX_CLIENT_SECRET_2=test-secret-2');
}

function test_prefers_account_with_fewer_points()
{
    fresh_tdx();
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 2]));
    // 主帳號這個月已經用了 1,500 次（約 1 點），乙還沒用
    for ($i = 0; $i < 750; $i++) {
        tdx_count_usage(0, 100);
        tdx_count_usage(1, 100);
    }
    $used = [];
    for ($i = 0; $i < 4; $i++) {
        $used[] = tdx_acquire('high', 0.5);
    }
    eq($used, [2, 2, 0, 1], '先用點數用得少的帳號「乙」，它這分鐘滿了才用主帳號');
    $acc = array_column(tdx_account_status(), null, 'account');
    eq($acc['主帳號']['calls'], 1500);
    eq($acc['主帳號']['keys'], [1, 2]);
    eq($acc['乙']['keys'], [3]);
}

function test_guard_stops_account_near_limit()
{
    fresh_tdx();
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 100]));
    // 主帳號估計 2.9 點（3 點的 96%）：先停用；乙照常
    for ($i = 0; $i < 4350; $i++) {
        tdx_count_usage($i % 2, 0);
    }
    $used = [];
    for ($i = 0; $i < 5; $i++) {
        $used[] = tdx_acquire('high', 0.5);
    }
    eq(array_unique($used), [2], '主帳號快用完：只用乙的金鑰');
    $acc = array_column(tdx_account_status(), null, 'account');
    eq($acc['主帳號']['guarded'], true);
    eq($acc['主帳號']['percent'], 97);
    // 乙也用到 96%：全部停，回清楚的訊息（不是一直等）
    for ($i = 0; $i < 4350; $i++) {
        tdx_count_usage(2, 0);
    }
    $err = null;
    try {
        tdx_acquire('low', 0.5);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_contains((string) $err, '點數（估計）快用完'), true, '低優先（背景下載）也不會卡住，直接停');
}

function test_big_downloads_count_as_points()
{
    fresh_tdx();
    tdx_count_usage(2, 75 * 1024 * 1024);  // 一次下載 75MB = 0.5 點
    $acc = array_column(tdx_account_status(), null, 'account');
    eq($acc['乙']['points'], 0.5, '資料量也算點數：150MB = 1 點');
}

function test_rejected_key_is_skipped()
{
    fresh_tdx();
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 100]));
    $GLOBALS['HTTP_FAKE'] = function (string $url, array $opt) {
        if (str_starts_with($url, TDX_TOKEN_URL)) {
            parse_str($opt['body'], $b);
            if ($b['client_id'] === 'test-id-7') {  // 乙的帳號被停用了
                return ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => 'unauthorized_client'])];
            }
            return ['status' => 200, 'headers' => [], 'body' => json_encode(['access_token' => 'T-' . $b['client_id'], 'expires_in' => 86400])];
        }
        return ['status' => 200, 'headers' => ['content-length' => '3'], 'body' => '[1]'];
    };
    // 乙用得最少，會先被挑到；被拒之後換主帳號，查詢照樣成功
    for ($i = 0; $i < 3; $i++) {
        eq(tdx_request(TDX_API_BASE . 'v2/test'), [1]);
    }
    $st = array_column(tdx_key_status(), null, 'key');
    eq($st[3]['rejected'], true, '被拒的金鑰標成「被 TDX 拒絕」，30 分鐘內不再用');
    eq($st[1]['month_calls'] + $st[2]['month_calls'], 3, '三次都由主帳號完成');
    eq(isset($st[1]['id']) || isset($st[1]['secret']), false, '後台不顯示 Client Id、Secret');
    unset($GLOBALS['HTTP_FAKE']);
}

function test_all_keys_rejected_message()
{
    fresh_tdx();
    $GLOBALS['HTTP_FAKE'] = function (string $url, array $opt) {
        return ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => 'invalid_client'])];
    };
    $err = null;
    try {
        tdx_request(TDX_API_BASE . 'v2/test');
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_contains((string) $err, '金鑰都被拒絕'), true, '全部金鑰都被拒：說清楚，不說成「每分鐘額度用完」');
    unset($GLOBALS['HTTP_FAKE']);
}

function test_more_keys_do_not_refresh_faster()
{
    fresh_tdx();
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 5]));
    eq(tdx_slow(), true, '免費方案（每把每分鐘 5 次）：不管放幾組金鑰，即時資料都照慢速更新，點數才不會用更快');
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 600]));
    eq(tdx_slow(), false, '升級成每秒 10 次的方案才加快');
}
