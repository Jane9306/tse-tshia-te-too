<?php
// 後台：資料庫、資料下載、TDX 用量、背景記錄的狀態；可以重新下載資料、清除快取
// 密碼放在 .env 的 ADMIN_PASSWORD（沒設定就不能用後台）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/history.php';
require_once LIB_DIR . '/open_bus.php';
require_once LIB_DIR . '/metro.php';
require_once LIB_DIR . '/ship.php';
require_once LIB_DIR . '/custom_routes.php';

const ADMIN_TABLES = ['place', 'tra_station', 'thsr_station', 'metro_station', 'metro_line', 'metro_exit', 'bus_route', 'bus_stop', 'bus_route_stop',
    'bus_service_hours', 'bike_station', 'transfer_hub', 'transfer_path', 'terminal', 'bus_trail', 'trip_pattern', 'bike_history', 'bike_stats',
    'crowd_history', 'crowd_stats', 'custom_route', 'custom_route_leg', 'seed_log'];

function admin_session(): void
{
    session_name('ttm_admin');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
    session_start();
}

function admin_require(): void
{
    if (empty($_SESSION['admin'])) {
        throw new AppError('請先登入後台', 401);
    }
}

function dir_size(string $dir): array
{
    $n = $bytes = 0;
    if (is_dir($dir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            $n++;
            $bytes += $f->getSize();
        }
    }
    return ['files' => $n, 'bytes' => $bytes];
}

function admin_report(): array
{
    custom_routes_ensure();
    $tables = [];
    foreach (ADMIN_TABLES as $t) {
        $r = db_query("SELECT COUNT(*) AS n FROM $t", [], true);
        $tables[] = ['table' => $t, 'rows' => $r ? (int) $r[0]['n'] : null];
    }
    $size = null;
    if (db() && !db_is_sqlite()) {
        $r = db_query('SELECT SUM(data_length + index_length) AS b FROM information_schema.tables WHERE table_schema = DATABASE()', [], true);
        $size = $r ? (int) $r[0]['b'] : null;
    }
    $topTrips = db_query('SELECT signature, SUM(times_chosen) AS n, MAX(last_chosen) AS last FROM trip_pattern GROUP BY signature ORDER BY n DESC LIMIT 8', [], true) ?? [];
    $trail = db_query('SELECT MAX(gps_time) AS last FROM bus_trail', [], true);
    return [
        'generated' => iso_time(now_taipei()),
        'database' => ['connected' => db() !== null, 'driver' => db() ? (db_is_sqlite() ? 'SQLite' : 'MariaDB') : null, 'bytes' => $size, 'tables' => $tables],
        'seed' => ['state' => state_read('seed'), 'steps' => db_query('SELECT step, finished, result FROM seed_log ORDER BY finished DESC', [], true) ?? []],
        'tdx' => ['configured' => tdx_configured(), 'usage' => tdx_usage(), 'per_minute' => tdx_limit(), 'keys' => tdx_key_status(),
            'accounts' => tdx_account_status(), 'max_keys' => TDX_MAX_KEYS, 'guard' => TDX_POINT_GUARD],
        'trtc' => trtc_status(),
        'ship' => ship_status(),
        'open_bus' => open_bus_status(),
        'recorder' => recorder_status(),
        'trips' => array_map(fn($r) => ['signature' => $r['signature'], 'times' => (int) $r['n'], 'last' => $r['last']], $topTrips),
        'bus_trail_last' => $trail[0]['last'] ?? null,
        'custom_routes' => custom_admin_list(40),
        'cache' => dir_size(DATA_DIR),
        'config' => ['cities' => count(DB_CITIES), 'intercity' => DB_INTERCITY, 'metro' => DB_METRO_OPERATORS, 'record_cities' => RECORD_CITIES,
            'osm_shapes' => OSM_SHAPES, 'google' => (string) GOOGLE_MAPS_API_KEY !== '', 'carto' => CARTO_API_KEY !== ''],
    ];
}

run_api(function () {
    admin_session();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = (string) param('action', 'status');
    if (ADMIN_PASSWORD === '') {
        throw new AppError('後台還沒啟用：請在 .env 設定 ADMIN_PASSWORD，再重新啟動', 503);
    }
    if ($method === 'POST') {
        $body = json_body();
        $action = (string) ($body['action'] ?? $action);
        if ($action === 'login') {
            if (!hash_equals(ADMIN_PASSWORD, (string) ($body['password'] ?? ''))) {
                usleep(500000);
                throw new AppError('密碼不對', 403);
            }
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            return ['ok' => true];
        }
        admin_require();
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            return ['ok' => true];
        }
        if ($action === 'reseed') {  // 在背景重新下載全部資料
            exec('php ' . escapeshellarg(dirname(LIB_DIR) . '/tools/seed.php') . ' --force > /dev/null 2>&1 &');
            return ['ok' => true, 'message' => '已開始重新下載，進度會顯示在「資料下載」'];
        }
        if ($action === 'rebuild_metro') {  // 只清捷運、輕軌的路線模型和 OSM 軌道形狀，下次打開時重建
            $n = 0;
            foreach (array_keys(METRO_OPERATORS) as $op) {
                foreach ([METRO_MODEL_KEY . $op, "osm:metro:$op"] as $key) {
                    $n += @unlink(cache_path($key)) ? 1 : 0;
                }
                @unlink(DATA_DIR . "/state/metro-build-$op");
            }
            return ['ok' => true, 'message' => "清掉 {$n} 個，打開地圖時會重建"];
        }
        if ($action === 'custom_hide' || $action === 'custom_delete') {  // 使用者自訂路線：隱藏（大家看不到）、恢復、刪除
            $id = (string) ($body['id'] ?? '');
            if (!preg_match('/^[0-9a-f]{10}$/', $id)) {
                throw new AppError('路線代號不對', 400);
            }
            $ok = $action === 'custom_delete' ? custom_delete($id) : custom_set_hidden($id, !empty($body['hidden']));
            return ['ok' => $ok, 'message' => $action === 'custom_delete' ? '已刪除' : (!empty($body['hidden']) ? '已隱藏' : '已恢復顯示')];
        }
        if ($action === 'clear_cache') {  // 清掉快取（TDX 金鑰的 token、用量紀錄不動）
            $n = 0;
            foreach (glob(DATA_DIR . '/cache/*/*') ?: [] as $f) {
                $n += @unlink($f) ? 1 : 0;
            }
            return ['ok' => true, 'message' => "清除了 {$n} 個快取檔"];
        }
        throw new AppError('不認得的動作', 400);
    }
    admin_require();
    return admin_report();
});
