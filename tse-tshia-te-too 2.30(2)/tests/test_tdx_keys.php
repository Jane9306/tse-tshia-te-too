<?php
// 多把 TDX 金鑰輪流：每把各自計數，滿了換下一把；被回 429 的那把先休息

function test_three_keys_share_the_load()
{
    reset_state();
    eq(count(TDX_KEYS), 3, 'run_one.php 設了三組金鑰');
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 2]));
    $used = [];
    for ($i = 0; $i < 6; $i++) {
        $used[] = tdx_acquire('high', 0.5);
    }
    sort($used);
    eq($used, [0, 0, 1, 1, 2, 2], '每把每分鐘 2 次，三把共 6 次，不用等');
    eq(tdx_limit(), 6);
    $err = null;
    try {
        tdx_acquire('high', 0.5);
    } catch (AppError $e) {
        $err = $e->getMessage();
    }
    eq(str_contains((string) $err, '每分鐘 6 次'), true, '三把都滿了才要等');
}

function test_429_rests_that_key()
{
    reset_state();
    file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => 100]));
    $tokens = [];
    $calls = 0;
    $GLOBALS['HTTP_FAKE'] = function (string $url, array $opt) use (&$tokens, &$calls) {
        if (str_starts_with($url, TDX_TOKEN_URL)) {
            parse_str($opt['body'], $b);
            return ['status' => 200, 'headers' => [], 'body' => json_encode(['access_token' => 'T-' . $b['client_id'], 'expires_in' => 86400])];
        }
        $calls++;
        $tokens[] = $opt['headers'][0];
        return $calls === 1 ? ['status' => 429, 'headers' => ['retry-after' => '30'], 'body' => '{}'] : ['status' => 200, 'headers' => [], 'body' => '[1]'];
    };
    eq(tdx_request(TDX_API_BASE . 'v2/test'), [1], '第一把 429，馬上換別把，不用等');
    eq($tokens[0] !== $tokens[1], true);
    $rest = array_column(tdx_key_status(), 'resting');
    eq(array_sum($rest), 1, '被回 429 的那把在休息');
}

function test_key_name_variants()
{
    foreach (['_2', '_3'] as $s) {
        putenv("TDX_CLIENT_ID$s");
        putenv("TDX_CLIENT_SECRET$s");
    }
    putenv('TDX_CLIENT_ID2=b');
    putenv('TDX_CLIENT_SECRET2=sb');
    eq(array_column(tdx_keys_from_env(), 'name'), ['TDX_CLIENT_ID', 'TDX_CLIENT_ID2'], '少了底線也認得');
    putenv('TDX_CLIENT_ID2');
    putenv('TDX_CLIENT_SECRET2');
    putenv('TDX_CLIENT_ID=a, b ,c');
    putenv('TDX_CLIENT_SECRET=sa,sb,sc');
    eq(array_column(tdx_keys_from_env(), 'id'), ['a', 'b', 'c'], '逗號分開的三組');
}
