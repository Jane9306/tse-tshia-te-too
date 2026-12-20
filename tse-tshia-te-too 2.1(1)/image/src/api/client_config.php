<?php
// 網頁一打開就要知道的設定（index.html 用 <script> 載入，比地圖程式早）：
// 只放本來就會出現在瀏覽器裡的東西。CARTO 的底圖金鑰本來就要加在每一張圖磚的網址上，所以可以給瀏覽器；
// TDX、北捷、資料庫、後台密碼等等絕對不放這裡。
require_once __DIR__ . '/../../lib/config.php';

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-store');
echo 'window.APP_CONFIG = ' . json_encode(['carto_key' => CARTO_API_KEY !== '' ? CARTO_API_KEY : null], JSON_UNESCAPED_SLASHES) . ";\n";
