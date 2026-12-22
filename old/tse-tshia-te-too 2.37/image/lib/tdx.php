<?php
// 交通部 TDX 運輸資料流通服務。
//
// 流程：用 Client ID / Secret 換一張 Access Token（有效約一天），之後每次呼叫 API 都帶上這張 Token。
// 免費方案每把金鑰每分鐘只能呼叫 5 次，所以：
//   1. 排隊：所有呼叫（網站、建資料庫的程式）共用一個計數檔，不會超過每分鐘上限。
//      建資料庫的程式是「低優先」，會留一次給使用者的查詢。
//   2. 輪流：.env 填了第 2、3 組金鑰的話，每次挑「最近一分鐘用得最少」的那一把，總額度變成兩、三倍。
//      某一把被 TDX 回「太頻繁」（429），那一把先休息一分鐘，改用別把。
//   3. 存檔：車站、路線這類不常變的資料用 cache_get 存檔，重新啟動也不用重抓。

const TDX_TOKEN_URL = 'https://tdx.transportdata.tw/auth/realms/TDXConnect/protocol/openid-connect/token';
const TDX_API_BASE = 'https://tdx.transportdata.tw/api/basic/';

const DAY = 86400;
const WEEK = 7 * 86400;
const MONTH = 30 * 86400;

// 建資料庫的程式會把這個改成 'low'
$GLOBALS['TDX_PRIORITY'] = 'high';

function tdx_configured(): bool
{
    return count(TDX_KEYS) > 0;
}

/** 幾把金鑰 */
function tdx_key_count(): int
{
    return max(1, count(TDX_KEYS));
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

/** 第 $k 把金鑰的 Token（每把金鑰各自一個檔案） */
function tdx_token(int $k = 0, bool $renew = false): string
{
    $key = TDX_KEYS[$k] ?? TDX_KEYS[0];
    return with_file_lock("token-$k", function () use ($renew, $key, $k) {
        $path = tdx_dir() . ($k === 0 ? '/token.json' : "/token-$k.json");
        $saved = json_decode((string) @file_get_contents($path), true);
        // Token 檔案和金鑰綁在一起：換了金鑰就重新申請
        $who = md5($key['id']);
        if (!$renew && is_array($saved) && ($saved['who'] ?? '') === $who && ($saved['expires'] ?? 0) > time()) {
            return $saved['token'];
        }
        $resp = http_request(TDX_TOKEN_URL, [
            'method' => 'POST',
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
            'body' => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $key['id'],
                'client_secret' => $key['secret'],
            ]),
        ]);
        $body = json_decode($resp['body'], true);
        if ($resp['status'] !== 200 || empty($body['access_token'])) {
            $which = $k === 0 ? 'TDX_CLIENT_ID' : 'TDX_CLIENT_ID_' . ($k + 1);
            throw new AppError("TDX 金鑰驗證失敗（HTTP {$resp['status']}），請檢查 .env 裡的 {$which} 和對應的 Secret", 502);
        }
        // 提早 5 分鐘換新，避免剛好在請求途中過期
        $expires = time() + (int) ($body['expires_in'] ?? 3600) - 300;
        file_put_contents($path, json_encode(['token' => $body['access_token'], 'expires' => $expires, 'who' => $who]));
        @chmod($path, 0600);
        return $body['access_token'];
    });
}

/** 每一把金鑰每分鐘可以呼叫幾次（TDX 回應標頭會告訴我們，升級方案後自動變快） */
function tdx_key_limit(): int
{
    $state = json_decode((string) @file_get_contents(tdx_dir() . '/limit.json'), true);
    return max(1, (int) ($state['per_minute'] ?? TDX_RATE_PER_MINUTE));
}

/** 全部金鑰加起來每分鐘可以呼叫幾次 */
function tdx_limit(): int
{
    $sum = tdx_key_limit() * tdx_key_count();
    return TDX_TOTAL_PER_MINUTE > 0 ? min($sum, TDX_TOTAL_PER_MINUTE) : $sum;
}

/**
 * 慢速方案（免費的每把每分鐘 5 次）：即時資料改成比較久才更新一次。
 * 看「每一把」的速度，不看加起來：多放幾組金鑰是讓很多人同時查也不用排隊，
 * 不是讓資料更常更新——每月點數才是真正的上限，更新越頻繁點數用越快。
 */
function tdx_slow(): bool
{
    return tdx_key_limit() < 60 || (TDX_TOTAL_PER_MINUTE > 0 && TDX_TOTAL_PER_MINUTE < 60);
}

function tdx_ttl(float $normal, float $slow): float
{
    return tdx_slow() ? $slow : $normal;
}

/**
 * 排隊：挑一把「過去 60 秒內呼叫次數」還沒到上限的金鑰（用得最少的優先），回傳它的編號。
 * 每把都滿了就等。high（使用者正在等的查詢）最多等 $maxWait 秒；low（建資料庫）會一直等，而且每把留一次給 high。
 */
function tdx_acquire(string $priority, float $maxWait = 25): int
{
    $started = microtime(true);
    while (true) {
        [$key, $wait] = with_file_lock('rate', function () use ($priority) {
            $path = tdx_dir() . '/rate.json';
            $state = json_decode((string) @file_get_contents($path), true) ?: [];
            if (array_is_list($state)) {  // 舊版只有一把金鑰的格式
                $state = ['sent' => [0 => $state]];
            }
            $now = microtime(true);
            $limit = tdx_key_limit();
            $allowed = ($priority === 'low' && $limit > 1) ? $limit - 1 : $limit;
            $best = null;
            $bestN = PHP_INT_MAX;
            $wait = 60.0;
            // 總額度：全部金鑰過去 60 秒加起來不能超過 tdx_limit()（有設 TDX_TOTAL_PER_MINUTE 時才會比每把相加小）
            $all = [];
            foreach ($state['sent'] ?? [] as $list) {
                foreach ($list as $t) {
                    if ($now - $t < 60) {
                        $all[] = $t;
                    }
                }
            }
            $total = tdx_limit();
            $totalAllowed = ($priority === 'low' && $total > 1) ? $total - 1 : $total;
            if (count($all) >= $totalAllowed) {
                sort($all);
                return [null, 60 - ($now - $all[count($all) - $totalAllowed]) + 0.2];
            }
            $acc = tdx_account_points();
            $guarded = 0;
            $rejected = 0;
            $bestP = INF;
            for ($k = 0; $k < tdx_key_count(); $k++) {
                $sent = array_values(array_filter($state['sent'][$k] ?? [], fn($t) => $now - $t < 60));
                $state['sent'][$k] = $sent;
                $cool = (float) ($state['cool'][$k] ?? 0);
                if ($cool > $now) {  // 這把剛被回 429 或被 TDX 拒絕，休息中
                    $wait = min($wait, $cool - $now + 0.2);
                    if (($state['why'][$k] ?? '') === 'rejected') {
                        $rejected++;
                    }
                    continue;
                }
                $p = $acc[tdx_key_account($k)] ?? 0.0;
                if (tdx_account_guarded($p)) {  // 這個帳號這個月的點數（估計）快用完：先不用，免得被停權到月底
                    $guarded++;
                    continue;
                }
                if (count($sent) < $allowed) {
                    $pr = round($p, 3);
                    if ($pr < $bestP || ($pr == $bestP && count($sent) < $bestN)) {
                        [$best, $bestN, $bestP] = [$k, count($sent), $pr];
                    }
                } else {
                    sort($sent);
                    $wait = min($wait, 60 - ($now - $sent[count($sent) - $allowed]) + 0.2);
                }
            }
            if ($best !== null) {
                $state['sent'][$best][] = $now;
                file_put_contents($path, json_encode($state));
                return [$best, 0.0];
            }
            file_put_contents($path, json_encode($state));
            if ($guarded === tdx_key_count()) {
                return [-1, 0.0];
            }
            if ($rejected > 0 && $guarded + $rejected === tdx_key_count()) {
                return [-2, 0.0];
            }
            return [null, $wait];
        });
        if ($key === -1) {
            throw new AppError('這個月 TDX 的點數（估計）快用完了，先暫停向 TDX 要資料，以免帳號被停用到月底；可以到後台看各帳號用量，或在 .env 加金鑰、調整 TDX_POINT_GUARD', 503);
        }
        if ($key === -2) {
            throw new AppError('TDX 金鑰都被拒絕了（可能是 Secret 打錯、帳號被停用或這個月點數用完）；30 分鐘後會再試，請到 TDX 會員中心確認', 503);
        }
        if ($key !== null) {
            return $key;
        }
        if ($priority === 'high' && microtime(true) - $started + $wait > $maxWait) {
            throw new AppError('TDX 每分鐘 ' . tdx_limit() . ' 次的額度暫時用完了，請過一分鐘再試', 503);
        }
        usleep((int) (min(max($wait, 0.2), 2.0) * 1e6));
    }
}

/** 某一把金鑰被回 429 或被 TDX 拒絕：休息 $seconds 秒，排隊時先用別把。$why：'busy'（429）或 'rejected'（金鑰、點數有問題） */
function tdx_cool_down(int $k, float $seconds, string $why = 'busy'): void
{
    with_file_lock('rate', function () use ($k, $seconds, $why) {
        $path = tdx_dir() . '/rate.json';
        $state = json_decode((string) @file_get_contents($path), true) ?: [];
        if (array_is_list($state)) {
            $state = ['sent' => [0 => $state]];
        }
        $state['cool'][$k] = microtime(true) + $seconds;
        $state['why'][$k] = $why;
        file_put_contents($path, json_encode($state));
    });
}

/** 第 $k 把金鑰屬於哪個帳號（.env 的 TDX_ACCOUNT_N；沒填是「主帳號」） */
function tdx_key_account(int $k): string
{
    return TDX_KEYS[$k]['account'] ?? '主帳號';
}

/** 金鑰在用量檔裡的代號（不存 Client Id 本身） */
function tdx_key_tag(int $k): string
{
    return substr(md5((string) (TDX_KEYS[$k]['id'] ?? $k)), 0, 12);
}

/** 估計點數：1,500 次 = 1 點、150MB = 1 點，兩個加起來（TDX 說明兩者合併計算；以會員中心的數字為準） */
function tdx_points(int $calls, int $bytes): float
{
    return $calls / 1500 + $bytes / (150 * 1024 * 1024);
}

/** 這個月每個帳號估計用了幾點：['主帳號' => 1.2, '承祐' => 0.3] */
function tdx_account_points(): array
{
    $u = tdx_usage_raw();
    $out = [];
    for ($k = 0; $k < count(TDX_KEYS); $k++) {
        $a = tdx_key_account($k);
        $row = $u['keys'][tdx_key_tag($k)] ?? ['calls' => 0, 'bytes' => 0];
        $out[$a] = ($out[$a] ?? 0) + tdx_points((int) $row['calls'], (int) $row['bytes']);
    }
    return $out;
}

function tdx_account_guarded(float $points): bool
{
    return TDX_POINT_GUARD > 0 && $points >= TDX_POINTS_PER_ACCOUNT * TDX_POINT_GUARD;
}

/** 後台：每個帳號這個月的估計用量 */
function tdx_account_status(): array
{
    $u = tdx_usage_raw();
    $out = [];
    for ($k = 0; $k < count(TDX_KEYS); $k++) {
        $a = tdx_key_account($k);
        $row = $u['keys'][tdx_key_tag($k)] ?? ['calls' => 0, 'bytes' => 0];
        $out[$a] = $out[$a] ?? ['account' => $a, 'keys' => [], 'calls' => 0, 'bytes' => 0];
        $out[$a]['keys'][] = $k + 1;
        $out[$a]['calls'] += (int) $row['calls'];
        $out[$a]['bytes'] += (int) $row['bytes'];
    }
    foreach ($out as &$o) {
        $o['points'] = round(tdx_points($o['calls'], $o['bytes']), 2);
        $o['limit'] = TDX_POINTS_PER_ACCOUNT;
        $o['percent'] = (int) round($o['points'] / TDX_POINTS_PER_ACCOUNT * 100);
        $o['guarded'] = tdx_account_guarded($o['points']);
        $o['mb'] = round($o['bytes'] / 1048576, 1);
        unset($o['bytes']);
    }
    return array_values($out);
}

/** 每把金鑰最近一分鐘用了幾次（後台顯示用） */
function tdx_key_status(): array
{
    $state = json_decode((string) @file_get_contents(tdx_dir() . '/rate.json'), true) ?: [];
    $now = microtime(true);
    $out = [];
    for ($k = 0; $k < count(TDX_KEYS); $k++) {
        $sent = array_list_get($state, $k);
        $row = tdx_usage_raw()['keys'][tdx_key_tag($k)] ?? ['calls' => 0, 'bytes' => 0];
        $resting = (float) ($state['cool'][$k] ?? 0) > $now;
        $out[] = ['key' => $k + 1, 'name' => TDX_KEYS[$k]['name'] ?? '', 'account' => tdx_key_account($k),
            'last_minute' => count(array_filter($sent, fn($t) => $now - $t < 60)),
            'resting' => $resting, 'rejected' => $resting && ($state['why'][$k] ?? '') === 'rejected',
            'month_calls' => (int) $row['calls'], 'month_mb' => round(((int) $row['bytes']) / 1048576, 1)];
    }
    return $out;
}

function array_list_get(array $state, int $k): array
{
    if (array_is_list($state)) {
        return $k === 0 ? $state : [];
    }
    return $state['sent'][$k] ?? [];
}

/** 記下今天、這個月呼叫了幾次、每把金鑰用了幾次和多少資料量（本機自己算的估計，不是 TDX 官方數字） */
function tdx_count_usage(?int $k = null, int $bytes = 0): void
{
    with_file_lock('usage', function () use ($k, $bytes) {
        $path = tdx_dir() . '/usage.json';
        $u = json_decode((string) @file_get_contents($path), true) ?: [];
        $day = date('Y-m-d');
        $month = date('Y-m');
        if (($u['day'] ?? '') !== $day) {
            $u['day'] = $day;
            $u['today'] = 0;
        }
        if (($u['month'] ?? '') !== $month) {  // 新的月份：TDX 點數重新給，本機的估計也歸零
            $u['month'] = $month;
            $u['this_month'] = 0;
            $u['keys'] = [];
        }
        $u['today']++;
        $u['this_month']++;
        if ($k !== null) {
            $tag = tdx_key_tag($k);
            $u['keys'][$tag]['calls'] = ($u['keys'][$tag]['calls'] ?? 0) + 1;
            $u['keys'][$tag]['bytes'] = ($u['keys'][$tag]['bytes'] ?? 0) + max(0, $bytes);
        }
        file_put_contents($path, json_encode($u));
    });
}

/** 用量檔（只算這個月的） */
function tdx_usage_raw(): array
{
    $u = json_decode((string) @file_get_contents(tdx_dir() . '/usage.json'), true) ?: [];
    if (($u['month'] ?? '') !== date('Y-m')) {
        $u['keys'] = [];
    }
    $u['keys'] = $u['keys'] ?? [];
    return $u;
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
    $renewed = [];
    $tries = ($priority === 'low' ? 5 : 2) + tdx_key_count() - 1;  // 金鑰多，429 時可以多換幾把
    for ($attempt = 0; $attempt < $tries; $attempt++) {
        $k = tdx_acquire($priority);
        try {
            $token = tdx_token($k);
        } catch (AppError $e) {
            // 這把金鑰被 TDX 拒絕（Secret 打錯、帳號停用或點數用完）：休息 30 分鐘，換別把
            if (tdx_key_count() === 1) {
                throw $e;
            }
            tdx_cool_down($k, 1800, 'rejected');
            continue;
        }
        $resp = http_request($full, ['headers' => ["Authorization: Bearer $token", 'Accept-Encoding: gzip'], 'timeout' => 120]);
        if ($count) {
            // 資料量用傳輸的大小（有壓縮時看 Content-Length），沒有就用解開後的長度（估得比較多，比較保守）
            $bytes = (int) ($resp['headers']['content-length'] ?? 0) ?: strlen((string) $resp['body']);
            tdx_count_usage($k, $bytes);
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
        if ($status === 401 && empty($renewed[$k])) {  // Token 失效：換一張再試
            tdx_token($k, true);
            $renewed[$k] = true;
            $attempt--;
            continue;
        }
        if ($status === 429) {  // 太頻繁：這把先休息，有別把就馬上換，沒有就等一下
            $wait = max((float) ($resp['headers']['retry-after'] ?? 0), $priority === 'low' ? 15.0 * ($attempt + 1) : 8.0);
            tdx_cool_down($k, min($wait, 65));
            if (tdx_key_count() === 1) {
                sleep((int) min($wait, 65));
            }
            continue;
        }
        $label = parse_url($url, PHP_URL_PATH);
        if ($status === 401) {
            if (tdx_key_count() > 1) {  // 換過 Token 還是 401：這把先休息，換別把
                tdx_cool_down($k, 1800, 'rejected');
                continue;
            }
            throw new AppError('TDX 不接受這把金鑰（401）：' . tdx_message($resp['body']), 502);
        }
        if ($status === 403) {
            throw new AppError('TDX 拒絕存取（403），這把金鑰可能沒有這項服務的權限：' . tdx_message($resp['body']), 502);
        }
        if ($status === 404) {
            $why = tdx_message($resp['body']);
            throw new AppError("TDX 沒有這項資料（404）：$label" . ($why !== '' ? "（{$why}）" : ''), 404);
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
