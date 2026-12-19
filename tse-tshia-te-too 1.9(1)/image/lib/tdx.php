<?php
// 交通部 TDX 運輸資料流通服務。
//
// 流程：用 Client ID / Secret 換一張 Access Token（有效約一天），之後每次呼叫 API 都帶上這張 Token。
// 免費方案每把金鑰每分鐘只能呼叫 5 次，所以：
//   1. 排隊：所有呼叫（網站、建資料庫的程式）共用一個計數檔，不會超過每分鐘上限。
//      建資料庫的程式是「低優先」，會留一次給使用者的查詢。
//   2. 存檔：車站、路線這類不常變的資料用 cache_get 存檔，重新啟動也不用重抓。

const TDX_TOKEN_URL = 'https://tdx.transportdata.tw/auth/realms/TDXConnect/protocol/openid-connect/token';
const TDX_API_BASE = 'https://tdx.transportdata.tw/api/basic/';

const DAY = 86400;
const WEEK = 7 * 86400;
const MONTH = 30 * 86400;

// 建資料庫的程式會把這個改成 'low'
$GLOBALS['TDX_PRIORITY'] = 'high';

function tdx_configured(): bool
{
    return TDX_CLIENT_ID !== '' && TDX_CLIENT_SECRET !== '';
}

function tdx_require(): void
{
    if (!tdx_configured()) {
        throw new AppError('尚未設定 TDX 金鑰：請在 .env 填入 TDX_CLIENT_ID 和 TDX_CLIENT_SECRET，再重新啟動', 503);
    }
}

function tdx_dir(): string
{
    $dir = DATA_DIR . '/tdx';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir;
}

/** 用一個檔案當鎖，執行 $fn 期間其他程式要等 */
function with_file_lock(string $name, callable $fn)
{
    $fp = fopen(tdx_dir() . "/$name.lock", 'c');
    flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function tdx_token(bool $renew = false): string
{
    return with_file_lock('token', function () use ($renew) {
        $path = tdx_dir() . '/token.json';
        $saved = json_decode((string) @file_get_contents($path), true);
        // Token 檔案和金鑰綁在一起：換了金鑰就重新申請
        $who = md5(TDX_CLIENT_ID);
        if (!$renew && is_array($saved) && ($saved['who'] ?? '') === $who && ($saved['expires'] ?? 0) > time()) {
            return $saved['token'];
        }
        $resp = http_request(TDX_TOKEN_URL, [
            'method' => 'POST',
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
            'body' => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => TDX_CLIENT_ID,
                'client_secret' => TDX_CLIENT_SECRET,
            ]),
        ]);
        $body = json_decode($resp['body'], true);
        if ($resp['status'] !== 200 || empty($body['access_token'])) {
            throw new AppError("TDX 金鑰驗證失敗（HTTP {$resp['status']}），請檢查 .env 裡的 Client ID 和 Client Secret", 502);
        }
        // 提早 5 分鐘換新，避免剛好在請求途中過期
        $expires = time() + (int) ($body['expires_in'] ?? 3600) - 300;
        file_put_contents($path, json_encode(['token' => $body['access_token'], 'expires' => $expires, 'who' => $who]));
        @chmod($path, 0600);
        return $body['access_token'];
    });
}

/** 目前每分鐘可以呼叫幾次（TDX 回應標頭會告訴我們，升級方案後自動變快） */
function tdx_limit(): int
{
    $state = json_decode((string) @file_get_contents(tdx_dir() . '/limit.json'), true);
    return max(1, (int) ($state['per_minute'] ?? TDX_RATE_PER_MINUTE));
}

/** 慢速方案（每分鐘不到 60 次）：即時資料改成比較久才更新一次 */
function tdx_slow(): bool
{
    return tdx_limit() < 60;
}

function tdx_ttl(float $normal, float $slow): float
{
    return tdx_slow() ? $slow : $normal;
}

/**
 * 排隊：等到「過去 60 秒內呼叫次數」低於上限才放行。
 * high（使用者正在等的查詢）最多等 $maxWait 秒；low（建資料庫）會一直等，而且留一次給 high。
 */
function tdx_acquire(string $priority, float $maxWait = 25): void
{
    $started = microtime(true);
    while (true) {
        $wait = with_file_lock('rate', function () use ($priority) {
            $path = tdx_dir() . '/rate.json';
            $sent = json_decode((string) @file_get_contents($path), true) ?: [];
            $now = microtime(true);
            $sent = array_values(array_filter($sent, fn($t) => $now - $t < 60));
            $limit = tdx_limit();
            $allowed = ($priority === 'low' && $limit > 1) ? $limit - 1 : $limit;
            if (count($sent) < $allowed) {
                $sent[] = $now;
                file_put_contents($path, json_encode($sent));
                return 0.0;
            }
            sort($sent);
            return 60 - ($now - $sent[count($sent) - $allowed]) + 0.2;
        });
        if ($wait <= 0) {
            return;
        }
        if ($priority === 'high' && microtime(true) - $started + $wait > $maxWait) {
            throw new AppError('TDX 每分鐘 ' . tdx_limit() . ' 次的額度暫時用完了，請過一分鐘再試', 503);
        }
        usleep((int) (min(max($wait, 0.2), 2.0) * 1e6));
    }
}

/** 記下今天、這個月呼叫了幾次（本機自己算的，不是 TDX 官方數字） */
function tdx_count_usage(): void
{
    with_file_lock('usage', function () {
        $path = tdx_dir() . '/usage.json';
        $u = json_decode((string) @file_get_contents($path), true) ?: [];
        $day = date('Y-m-d');
        $month = date('Y-m');
        if (($u['day'] ?? '') !== $day) {
            $u['day'] = $day;
            $u['today'] = 0;
        }
        if (($u['month'] ?? '') !== $month) {
            $u['month'] = $month;
            $u['this_month'] = 0;
        }
        $u['today']++;
        $u['this_month']++;
        file_put_contents($path, json_encode($u));
    });
}

function tdx_usage(): array
{
    $u = json_decode((string) @file_get_contents(tdx_dir() . '/usage.json'), true) ?: [];
    return [
        'today' => ($u['day'] ?? '') === date('Y-m-d') ? ($u['today'] ?? 0) : 0,
        'this_month' => ($u['month'] ?? '') === date('Y-m') ? ($u['this_month'] ?? 0) : 0,
    ];
}

/** TDX 的錯誤說明在各支 API 放的位置不一樣，找出來 */
function tdx_message(string $body): string
{
    $data = json_decode($body, true);
    if (is_array($data)) {
        foreach (['message', 'Message', 'msg', 'error_description', 'errorMessage', 'detail', 'error'] as $k) {
            if (!empty($data[$k])) {
                $v = $data[$k];
                return mb_substr(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v, 0, 200);
            }
        }
    }
    return mb_substr(trim($body), 0, 200);
}

/**
 * 呼叫任何一支 TDX API（完整網址）。處理 Token、排隊、429 重試和錯誤訊息。
 * $count=false：官方說不計入額度的 API（旅運規劃）不算進用量。
 */
function tdx_request(string $url, array $params = [], ?string $priority = null, bool $count = true)
{
    tdx_require();
    $priority = $priority ?? $GLOBALS['TDX_PRIORITY'];
    $full = $url . ($params ? (str_contains($url, '?') ? '&' : '?') . http_build_query($params) : '');
    $renewed = false;
    for ($attempt = 0; $attempt < ($priority === 'low' ? 5 : 2); $attempt++) {
        $token = tdx_token();
        tdx_acquire($priority);
        $resp = http_request($full, ['headers' => ["Authorization: Bearer $token", 'Accept-Encoding: gzip'], 'timeout' => 120]);
        if ($count) {
            tdx_count_usage();
        }
        // 回應標頭寫著方案的速度上限（例如 x-ratelimit-limit-minute: 5），記下來
        $perMinute = (int) ($resp['headers']['x-ratelimit-limit-minute'] ?? 0);
        $perSecond = (int) ($resp['headers']['x-ratelimit-limit-second'] ?? 0);
        if ($perSecond && !$perMinute) {
            $perMinute = $perSecond * 60;
        }
        if ($perMinute) {
            file_put_contents(tdx_dir() . '/limit.json', json_encode(['per_minute' => $perMinute]));
        }
        $status = $resp['status'];
        if ($status === 401 && !$renewed) {  // Token 失效：換一張再試
            tdx_token(true);
            $renewed = true;
            $attempt--;
            continue;
        }
        if ($status === 429) {  // 太頻繁：等一下再試
            $wait = max((float) ($resp['headers']['retry-after'] ?? 0), $priority === 'low' ? 15.0 * ($attempt + 1) : 8.0);
            sleep((int) min($wait, 65));
            continue;
        }
        $label = parse_url($url, PHP_URL_PATH);
        if ($status === 401) {
            throw new AppError('TDX 不接受這把金鑰（401）：' . tdx_message($resp['body']), 502);
        }
        if ($status === 403) {
            throw new AppError('TDX 拒絕存取（403），這把金鑰可能沒有這項服務的權限：' . tdx_message($resp['body']), 502);
        }
        if ($status === 404) {
            throw new AppError("TDX 沒有這項資料（404）：$label", 404);
        }
        if ($status >= 400) {
            throw new AppError("TDX 回應錯誤 HTTP {$status}：" . tdx_message($resp['body']), 502);
        }
        $data = json_decode($resp['body'], true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new AppError('TDX 回應不是 JSON', 502);
        }
        return $data;
    }
    throw new AppError('TDX 一直回應「呼叫太頻繁」（429）。如果持續發生，可能是這個月的免費額度用完了', 503);
}

/** 呼叫 TDX 基礎 API，例如 tdx_get('v2/Bus/RealTimeByFrequency/City/Taipei') */
function tdx_get(string $path, array $params = [], ?string $priority = null)
{
    return tdx_request(TDX_API_BASE . $path, ['$format' => 'JSON'] + $params, $priority);
}

/**
 * 同一支 TDX API 在 ttl 秒內只呼叫一次，結果存檔（重新啟動還在）。
 * $opt['key']：存檔名稱（預設就是 path），例如每日時刻表加上日期
 * $opt['params']：查詢條件；$opt['error_ttl']、$opt['max_stale']：見 cache_get
 */
function tdx_cached(string $path, float $ttl, array $opt = [])
{
    $key = 'tdx:' . ($opt['key'] ?? $path . (isset($opt['params']) ? '?' . http_build_query($opt['params']) : ''));
    return cache_get($key, $ttl, fn() => tdx_get($path, $opt['params'] ?? [], $opt['priority'] ?? null), [
        'error_ttl' => $opt['error_ttl'] ?? 60,
        'max_stale' => $opt['max_stale'] ?? max($ttl * 3, 600),
    ]);
}

/** 不一定要有的資料：抓不到就當作空的 */
function tdx_optional(string $path, float $ttl = WEEK): array
{
    try {
        return unwrap(tdx_cached($path, $ttl, ['error_ttl' => 6 * 3600]));  // 不支援的資料（400）六小時內不再問
    } catch (AppError $e) {
        return [];
    }
}
