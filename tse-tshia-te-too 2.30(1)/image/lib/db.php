<?php
// MariaDB 連線（PDO）。連不上時 db() 回傳 null，其他功能照常（只是不能搜尋站點）。
//
// 連線資訊在 docker-compose.yml：主機 db、資料庫 transit、帳號 transit。
// 測試時可以用 DB_DSN=sqlite:... 換成 SQLite。

function db(): ?PDO
{
    static $pdo = null;
    static $failedAt = 0;
    if ($pdo !== null) {
        return $pdo;
    }
    if ($failedAt && time() - $failedAt < 10) {
        return null;
    }
    $dsn = env('DB_DSN') ?: sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', 'db'), env('DB_PORT', '3306'), env('DB_NAME', 'transit'));
    try {
        $pdo = new PDO($dsn, env('DB_USER', 'transit'), env('DB_PASSWORD', 'transit'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } catch (PDOException $e) {
        $failedAt = time();
        error_log('資料庫連不上：' . $e->getMessage());
        return null;
    }
    return $pdo;
}

function db_is_sqlite(): bool
{
    return db() !== null && db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

/** 查詢，回傳每一列（關聯陣列）；資料庫不能用回傳 null */
function db_query(string $sql, array $params = [], bool $quiet = false): ?array
{
    $pdo = db();
    if (!$pdo) {
        return null;
    }
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (PDOException $e) {
        if (!$quiet) {  // 資料表還沒建好時的檢查不用記錄
            error_log('SQL 錯誤：' . $e->getMessage());
        }
        return null;
    }
}

/** 資料庫已經有車站資料了嗎（搜尋功能要不要用資料庫） */
function db_ready(): bool
{
    static $ready = false;  // 建好了就一直是好的；還沒建好的話每次重新檢查
    if (!$ready) {
        $rows = db_query('SELECT COUNT(*) AS n FROM place', [], true);
        $ready = $rows !== null && (int) $rows[0]['n'] > 0;
    }
    return $ready;
}

/**
 * 一次寫入很多列：「有就更新、沒有就新增」。
 * MariaDB 和 SQLite 都支援 REPLACE INTO（主鍵相同的舊資料會被取代）。
 */
function db_save(PDO $pdo, string $table, array $cols, array $rows): int
{
    if (!$rows) {
        return 0;
    }
    $place = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $chunk = max(1, intdiv(900, count($cols)));  // SQLite 一次最多 999 個參數
    foreach (array_chunk($rows, $chunk) as $part) {
        $sql = "REPLACE INTO $table (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($part), $place));
        $values = [];
        foreach ($part as $r) {
            foreach ($cols as $c) {
                $v = $r[$c] ?? null;
                $values[] = is_bool($v) ? (int) $v : $v;
            }
        }
        $pdo->prepare($sql)->execute($values);
    }
    return count($rows);
}

/** 執行一整個 .sql 檔（用分號切開；註解行跳過） */
function db_run_file(PDO $pdo, string $path): void
{
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($path));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if (db_is_sqlite()) {  // SQLite 不認得 MariaDB 專用的寫法
            $statement = preg_replace('/\)\s*ENGINE\s*=.*$/is', ')', $statement);
            $statement = preg_replace('/\bDOUBLE\b/i', 'REAL', $statement);
        }
        $pdo->exec($statement);
    }
}
