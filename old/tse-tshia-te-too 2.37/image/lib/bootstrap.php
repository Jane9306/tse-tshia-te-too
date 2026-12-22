<?php
// 每個 api/*.php 第一行都 require 這個檔案：設定時區、載入共用函式、統一錯誤格式。

date_default_timezone_set('Asia/Taipei');
mb_internal_encoding('UTF-8');

define('LIB_DIR', __DIR__);
// 快取、TDX 存檔放這裡（docker compose 掛成一個 volume，重新啟動還在）
define('DATA_DIR', rtrim(getenv('DATA_DIR') ?: dirname(__DIR__) . '/data', '/'));

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/tdx.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/osm.php';

/** 錯誤：status 是要回給瀏覽器的 HTTP 狀態碼 */
class AppError extends Exception
{
    public int $status;

    public function __construct(string $message, int $status = 502)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

/** 資料還在準備（例如捷運路線第一次下載）：前端看到 202 會稍後再試 */
class Loading extends AppError
{
    public function __construct(string $message)
    {
        parent::__construct($message, 202);
    }
}

/** 輸出 JSON（中文不跳脫、斜線不跳脫），然後結束 */
function json_out($data, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** 讀網址上的參數：param('lat') 等於 $_GET['lat']，沒給就用預設值 */
function param(string $name, $default = null)
{
    $v = $_GET[$name] ?? $_POST[$name] ?? null;
    return ($v === null || $v === '') ? $default : $v;
}

function param_float(string $name, ?float $default = null, ?float $min = null, ?float $max = null): ?float
{
    $v = param($name);
    if ($v === null) {
        return $default;
    }
    if (!is_numeric($v)) {
        throw new AppError("參數 $name 要是數字", 400);
    }
    $v = (float) $v;
    if (($min !== null && $v < $min) || ($max !== null && $v > $max)) {
        throw new AppError("參數 $name 超出範圍", 400);
    }
    return $v;
}

function param_int(string $name, ?int $default = null, ?int $min = null, ?int $max = null): ?int
{
    $v = param_float($name, $default === null ? null : (float) $default, $min, $max);
    return $v === null ? null : (int) $v;
}

/** POST 送來的 JSON */
function json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) {
        throw new AppError('送來的資料不是 JSON', 400);
    }
    return $data;
}

/** 把整支 API 包起來：例外變成 {"detail": "錯誤說明"} */
function run_api(callable $fn): void
{
    try {
        json_out($fn());
    } catch (AppError $e) {
        json_out(['detail' => $e->getMessage()], $e->status);
    } catch (Throwable $e) {
        error_log((string) $e);
        json_out(['detail' => '伺服器錯誤：' . $e->getMessage()], 500);
    }
}
