<?php
// 跑全部測試：php tests/run.php（每個 test_*.php 在獨立的 PHP 行程裡跑，互不影響）
$files = glob(__DIR__ . '/test_*.php');
$only = $argv[1] ?? null;
$pass = $fail = 0;
foreach ($files as $file) {
    if ($only && !str_contains(basename($file), $only)) {
        continue;
    }
    $out = [];
    exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/run_one.php') . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    foreach ($out as $line) {
        if (str_starts_with($line, 'PASS ')) {
            $pass++;
        } elseif (str_starts_with($line, 'FAIL ')) {
            $fail++;
            echo $line, "\n";
        } elseif ($line !== '' && !str_starts_with($line, '[')) {
            echo "  ", $line, "\n";
        }
    }
    if ($code !== 0) {  // 整個檔案當掉（例如語法錯誤）
        $fail++;
        echo "FAIL ", basename($file), "（行程結束碼 {$code}）\n";
    }
}
// 前端的純計算規則（image/src/js/rules.js）：有 node 才跑（Docker 的 PHP 容器裡沒有 node，就跳過並說明）
$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
$js = __DIR__ . '/js/test_rules.js';
if ($node !== '' && is_file($js)) {
    $out = [];  // exec 會接在舊的陣列後面，先清空
    exec(escapeshellarg($node) . ' ' . escapeshellarg($js) . ' 2>&1', $out, $code);
    foreach ($out as $line) {
        if (str_starts_with($line, 'PASS ')) {
            $pass++;
        } elseif (str_starts_with($line, 'FAIL ')) {
            $fail++;
            echo "[js] ", $line, "\n";
        }
    }
} else {
    echo "（沒有 node，跳過前端規則測試 tests/js/test_rules.js）\n";
}
echo "通過 $pass 項，失敗 $fail 項\n";
exit($fail ? 1 : 0);
