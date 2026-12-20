<?php
// 檔案快取：同一份資料在 ttl 秒內只抓一次，所有使用者共用。
//
// 每一筆存成 data/cache/ 底下的一個檔案（PHP serialize）。
// 過期時，第一個進來的請求負責重抓（用 flock 鎖住），同時進來的其他請求先拿舊資料，不會一起去打 TDX。
// 抓失敗時，在 max_stale 秒內還是給舊資料；error_ttl 秒內不會一直重試。

function cache_path(string $key): string
{
    $h = md5($key);
    return DATA_DIR . '/cache/' . substr($h, 0, 2) . '/' . $h;
}

function cache_read(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }
    $entry = @unserialize($raw);
    return is_array($entry) ? $entry : null;
}

function cache_write(string $path, array $entry): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $tmp = $path . '.' . getmypid() . '.' . mt_rand() . '.tmp';
    if (@file_put_contents($tmp, serialize($entry)) !== false) {
        @rename($tmp, $path);  // 先寫暫存檔再改名：別人不會讀到寫一半的檔案
    }
}

/**
 * 有快取就用快取，沒有（或過期）就呼叫 $fetch 重抓。
 * $opt['error_ttl']：失敗後幾秒內不再重試（直接丟出同一個錯誤或給舊資料），預設 30
 * $opt['max_stale']：過期多久以內，抓不到時還可以給舊資料，預設 ttl 的 3 倍 + 60 秒
 */
function cache_get(string $key, float $ttl, callable $fetch, array $opt = [])
{
    $memory = &$GLOBALS['CACHE_MEMORY'];  // 同一個請求裡重複讀同一筆，不用再讀檔
    $memory ??= [];
    $now = microtime(true);
    $errorTtl = $opt['error_ttl'] ?? 30;
    $maxStale = $opt['max_stale'] ?? ($ttl * 3 + 60);
    $path = cache_path($key);

    $entry = $memory[$key] ?? cache_read($path);
    $hasValue = $entry !== null && array_key_exists('v', $entry);
    if ($hasValue && $now - $entry['t'] < $ttl) {
        $memory[$key] = $entry;
        return $entry['v'];
    }
    $stale = $hasValue && $now - $entry['t'] < $ttl + $maxStale;
    if ($entry !== null && isset($entry['e']) && $now - $entry['et'] < cache_error_ttl($entry['status'] ?? 502, $errorTtl)) {
        if ($stale) {
            return $entry['v'];
        }
        throw new AppError($entry['e'], $entry['status'] ?? 502);
    }

    @mkdir(dirname($path), 0777, true);
    $lock = @fopen($path . '.lock', 'c');
    $locked = $lock && flock($lock, LOCK_EX | LOCK_NB);
    if (!$locked) {
        if ($stale) {
            return $entry['v'];  // 別人正在重抓，先給舊的
        }
        if ($lock) {
            flock($lock, LOCK_EX);  // 沒有舊資料：等別人抓完
            $locked = true;
        }
    }
    try {
        $again = cache_read($path);  // 等鎖的時候可能別人已經抓好了
        if ($again !== null && array_key_exists('v', $again) && microtime(true) - $again['t'] < $ttl) {
            $memory[$key] = $again;
            return $again['v'];
        }
        try {
            $value = $fetch();
        } catch (Throwable $e) {
            $status = $e instanceof AppError ? $e->status : 502;
            $failed = ['et' => microtime(true), 'e' => $e->getMessage(), 'status' => $status];
            if ($hasValue) {
                $failed += ['t' => $entry['t'], 'v' => $entry['v']];
            }
            if ($errorTtl > 0 && !($e instanceof Loading)) {
                cache_write($path, $failed);
            }
            if ($stale) {
                return $entry['v'];
            }
            throw $e;
        }
        $memory[$key] = ['t' => microtime(true), 'v' => $value];
        cache_write($path, $memory[$key]);
        return $value;
    } finally {
        if ($locked) {
            flock($lock, LOCK_UN);
        }
        if ($lock) {
            fclose($lock);
        }
    }
}

/**
 * 抓失敗後多久不再試：「沒有這項資料」（400、404）是確定的答案，照 error_ttl（可能好幾小時）；
 * 額度用完、太頻繁、連不上（5xx、429）是暫時的，最多 60 秒就再試，不然一次塞車會讓資料好幾個小時抓不到。
 */
function cache_error_ttl(int $status, float $errorTtl): float
{
    return in_array($status, [400, 404], true) ? $errorTtl : min($errorTtl, 60);
}

/** 只讀快取（不重抓）；沒有或太舊就回傳 null */
function cache_peek(string $key, float $maxAge)
{
    $entry = cache_read(cache_path($key));
    if ($entry === null || !array_key_exists('v', $entry) || microtime(true) - $entry['t'] > $maxAge) {
        return null;
    }
    return $entry['v'];
}

function cache_put(string $key, $value): void
{
    cache_write(cache_path($key), ['t' => microtime(true), 'v' => $value]);
}

/** 簡單的 JSON 狀態檔（例如資料庫建置進度） */
function state_read(string $name): array
{
    $raw = @file_get_contents(DATA_DIR . "/state/$name.json");
    $v = $raw ? json_decode($raw, true) : null;
    return is_array($v) ? $v : [];
}

function state_write(string $name, array $value): void
{
    @mkdir(DATA_DIR . '/state', 0777, true);
    $path = DATA_DIR . "/state/$name.json";
    $tmp = $path . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, $path);
}

/** 清掉這個請求記在記憶體裡的快取（測試用） */
function cache_forget_memory(): void
{
    $GLOBALS['CACHE_MEMORY'] = [];
}
