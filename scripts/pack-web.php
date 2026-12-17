<?php

declare(strict_types=1);

/**
 * Собирает минимальный набор файлов для загрузки на сайт с elv-audit.php.
 *
 *   php scripts/pack-web.php --out=<каталог>
 *
 * Копирует elv-audit.php в корень каталога, инструменты — в elv-audit/tools,
 * провайдеры проверок — в elv-audit/tools/report. Тесты и снимки не копируются.
 * Код выхода: 0 — набор собран, 1 — ошибка копирования, 2 — неверные аргументы.
 */

$root = dirname(__DIR__);
$out = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo 'php scripts/pack-web.php --out=<каталог>' . PHP_EOL;
        exit(0);
    } else {
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . PHP_EOL);
        exit(2);
    }
}
if ($out === null || $out === '') {
    fwrite(STDERR, 'Укажите --out=<каталог>' . PHP_EOL);
    exit(2);
}

$tools = $root . '/tools/bitrix';
$files = ['elv-audit.php' => $tools . '/elv-audit.php'];
foreach ([
    'make-snapshot.php',
    'make-report.php',
    'check-external.php',
    'check-server.php',
    'export-meta.php',
    'export-runtime.php',
] as $name) {
    $files['elv-audit/tools/' . $name] = $tools . '/' . $name;
}
foreach (glob($tools . '/report/*.php') ?: [] as $file) {
    $files['elv-audit/tools/report/' . basename($file)] = $file;
}
foreach ($files as $relative => $source) {
    if (!is_file($source)) {
        fwrite(STDERR, 'Исходного файла нет: ' . $source . PHP_EOL);
        exit(1);
    }
    $destination = rtrim($out, '/\\') . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $dir = dirname($destination);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, 'Не удалось создать каталог: ' . $dir . PHP_EOL);
        exit(1);
    }
    if (!copy($source, $destination)) {
        fwrite(STDERR, 'Не скопирован: ' . $relative . PHP_EOL);
        exit(1);
    }
}
echo 'Готово: ' . count($files) . ' файлов в ' . $out . PHP_EOL;
exit(0);
