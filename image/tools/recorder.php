<?php
// 背景記錄服務（docker compose 的 recorder）：一直執行，定時把即時資料記進資料庫
//   每 10 分鐘：各縣市公共自行車每站的車數 → bike_history、bike_stats
//   每 3 分鐘：北捷車廂擁擠度（有設定北捷帳號才會記）→ crowd_history、crowd_stats
// 記得越久，「星期幾幾點容易沒車」「這時候通常多擠」越準
require_once __DIR__ . '/../lib/bootstrap.php';
require_once LIB_DIR . '/transit.php';
require_once LIB_DIR . '/history.php';

$GLOBALS['TDX_PRIORITY'] = 'low';  // 讓網頁的請求優先
function note(string $text): void
{
    fwrite(STDOUT, '[' . date('H:i:s') . "] $text\n");
}

note('背景記錄開始：公共自行車 ' . implode('、', array_map(fn($c) => CITY_NAMES[$c] ?? $c, RECORD_CITIES)) . '；北捷擁擠度' . (trtc_enabled() ? '' : '（沒有設定北捷帳號，不記）'));
$next = ['bike' => 0, 'crowd' => 0, 'clean' => 0];
/** 程式檔最後修改時間：換了新版就重新啟動，才會用到新的程式 */
function code_stamp(): int
{
    $m = 0;
    foreach (array_merge(glob(LIB_DIR . '/*.php') ?: [], [__FILE__]) as $f) {
        $m = max($m, (int) @filemtime($f));
    }
    return $m;
}
$stamp = code_stamp();
while (true) {
    $t = time();
    clearstatcache();
    if (code_stamp() !== $stamp) {
        note('程式更新了，重新啟動');
        exit(0);  // docker compose 的 restart: unless-stopped 會馬上重新啟動
    }
    if (!db_ready()) {
        note('資料庫還沒準備好，一分鐘後再試');
        sleep(60);
        continue;
    }
    $state = state_read('recorder') ?? [];
    $state['bike'] = array_intersect_key($state['bike'] ?? [], array_flip(RECORD_CITIES));  // 不再記的縣市（例如金門）從後台拿掉
    if ($t >= $next['bike']) {
        foreach (RECORD_CITIES as $city) {
            try {
                $n = record_bike($city);
                $src = $GLOBALS['BIKE_LAST_SOURCE'][$city] ?? 'tdx';
                $state['bike'][$city] = ['at' => iso_time(now_taipei()), 'stations' => $n, 'source' => $src];
                note((CITY_NAMES[$city] ?? $city) . "公共自行車：{$n} 站（" . ($src === 'open' ? '市政府開放資料' : 'TDX') . '）');
            } catch (Throwable $e) {
                $state['bike'][$city] = ['at' => iso_time(now_taipei()), 'error' => $e->getMessage()];
                note((CITY_NAMES[$city] ?? $city) . '公共自行車失敗：' . $e->getMessage());
            }
        }
        $next['bike'] = $t + RECORD_BIKE_MINUTES * 60;
    }
    if ($t >= $next['crowd'] && trtc_enabled()) {
        try {
            $n = record_crowd();
            $state['crowd'] = ['at' => iso_time(now_taipei()), 'trains' => $n];
        } catch (Throwable $e) {
            $state['crowd'] = ['at' => iso_time(now_taipei()), 'error' => $e->getMessage()];
            note('擁擠度失敗：' . $e->getMessage());
        }
        $next['crowd'] = $t + RECORD_CROWD_MINUTES * 60;
    }
    if ($t >= $next['clean']) {
        try {
            history_cleanup();
        } catch (Throwable $e) {
        }
        $next['clean'] = $t + 6 * 3600;
    }
    $state['heartbeat'] = iso_time(now_taipei());
    state_write('recorder', $state);
    sleep(20);
}
