<?php
// 檢查臺北捷運 API 帳號能不能用（不會顯示帳號密碼）
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once LIB_DIR . '/trtc.php';

run_api(fn() => trtc_check());
