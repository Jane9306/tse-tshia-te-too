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
echo "通過 $pass 項，失敗 $fail 項\n";
exit($fail ? 1 : 0);
