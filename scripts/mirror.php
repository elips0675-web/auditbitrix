<?php

declare(strict_types=1);

/**
 * Синхронизация зеркала инструментов: tools/bitrix → D:\info-main\00-Общее\tools\bitrix.
 *
 *   php scripts/mirror.php [--check] [--prune] [--target=ПУТЬ]
 *
 * Режимы:
 *   (без флагов) — скопировать новые и изменённые файлы, проверить SHA-256;
 *   --check      — ничего не писать, только показать расхождения;
 *   --prune      — удалить из зеркала файлы, которых нет в источнике.
 *
 * Код выхода: 0 — зеркало совпадает (или синхронизировано), 1 — расхождения
 * (в режиме --check) или ошибка копирования, 2 — неверные аргументы.
 * Источник не изменяется никогда; за пределы каталога-цели скрипт не пишет.
 */

$root = dirname(__DIR__);
$source = $root . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitrix';
$target = getenv('ELV_MIRROR_DIR');
if (!is_string($target) || trim($target) === '') {
    $target = 'D:\\info-main\\00-Общее\\tools\\bitrix';
}

$options = ['check' => false, 'prune' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--check') {
        $options['check'] = true;
    } elseif ($arg === '--prune') {
        $options['prune'] = true;
    } elseif (str_starts_with($arg, '--target=')) {
        $target = substr($arg, strlen('--target='));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo 'php scripts/mirror.php [--check] [--prune] [--target=ПУТЬ]' . PHP_EOL;
        exit(0);
    } else {
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . PHP_EOL);
        exit(2);
    }
}

/** Нормализует путь: без завершающего слэша, прямые слэши для вывода. */
function mirror_norm(string $path): string
{
    return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
}

/** Список файлов каталога относительно его корня, с прямыми слэшами. */
function mirror_list(string $base): array
{
    if (!is_dir($base)) {
        return [];
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
        }
    }
    sort($files);
    return $files;
}

function mirror_sha(string $path): string
{
    $hash = @hash_file('sha256', $path);
    return is_string($hash) ? $hash : '';
}

/** Копирует файл через временный и переименование, чтобы не оставить половину. */
function mirror_copy(string $from, string $to): bool
{
    $dir = dirname($to);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $to . '.elv-tmp';
    if (!@copy($from, $tmp)) {
        return false;
    }
    if (!@rename($tmp, $to)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

$source = mirror_norm($source);
$target = mirror_norm($target);

if (!is_dir($source)) {
    fwrite(STDERR, 'Нет источника: ' . $source . PHP_EOL);
    exit(2);
}
if (count(mirror_list($source)) === 0) {
    fwrite(STDERR, 'Источник пуст: ' . $source . PHP_EOL);
    exit(2);
}

$sourceReal = realpath($source);
$targetReal = realpath($target);
if ($targetReal !== false && $sourceReal !== false) {
    $targetPrefix = rtrim(strtolower(str_replace('/', '\\', $targetReal)), '\\') . '\\';
    $sourcePrefix = rtrim(strtolower(str_replace('/', '\\', $sourceReal)), '\\') . '\\';
    if (str_starts_with($targetPrefix, $sourcePrefix) || str_starts_with($sourcePrefix, $targetPrefix)) {
        fwrite(STDERR, 'Цель и источник вложены друг в друга: ' . $target . PHP_EOL);
        exit(2);
    }
}

echo 'Зеркало: ' . $source . ' → ' . $target . PHP_EOL;
echo $options['check'] ? 'Режим: только проверка' . PHP_EOL : 'Режим: синхронизация' . PHP_EOL;

$sourceFiles = mirror_list($source);
$targetFiles = mirror_list($target);

$missing = array_values(array_diff($sourceFiles, $targetFiles));
$extra = array_values(array_diff($targetFiles, $sourceFiles));
$changed = [];
foreach (array_intersect($sourceFiles, $targetFiles) as $file) {
    if (mirror_sha($source . '/' . $file) !== mirror_sha($target . '/' . $file)) {
        $changed[] = $file;
    }
}

foreach ($missing as $file) {
    echo '  + ' . $file . PHP_EOL;
}
foreach ($changed as $file) {
    echo '  ~ ' . $file . PHP_EOL;
}
foreach ($extra as $file) {
    echo '  - ' . $file . ' (лишний)' . PHP_EOL;
}

if ($options['check']) {
    $diff = count($missing) + count($changed) + count($extra);
    echo PHP_EOL . ($diff === 0
        ? 'Зеркало совпадает: ' . count($sourceFiles) . ' файлов.'
        : 'Расхождений: ' . $diff . ' (файлов в источнике ' . count($sourceFiles) . ').') . PHP_EOL;
    exit($diff === 0 ? 0 : 1);
}

if (!is_dir($target) && !@mkdir($target, 0777, true) && !is_dir($target)) {
    fwrite(STDERR, 'Не удалось создать каталог зеркала: ' . $target . PHP_EOL);
    exit(1);
}

$failed = 0;
$copied = 0;
foreach (array_merge($missing, $changed) as $file) {
    $from = $source . '/' . $file;
    $to = $target . '/' . $file;
    if (mirror_copy($from, $to) && mirror_sha($from) === mirror_sha($to)) {
        $copied++;
        continue;
    }
    $failed++;
    fwrite(STDERR, 'Не скопирован: ' . $file . PHP_EOL);
}

$removed = 0;
if ($options['prune']) {
    foreach ($extra as $file) {
        if (@unlink($target . '/' . $file)) {
            $removed++;
        } else {
            $failed++;
            fwrite(STDERR, 'Не удалён: ' . $file . PHP_EOL);
        }
    }
}

// Финальная сверка: после копирования файлы должны совпадать побайтово.
$afterSource = mirror_list($source);
$afterTarget = mirror_list($target);
$afterMissing = array_diff($afterSource, $afterTarget);
$afterExtra = array_diff($afterTarget, $afterSource);
$afterChanged = [];
foreach (array_intersect($afterSource, $afterTarget) as $file) {
    if (mirror_sha($source . '/' . $file) !== mirror_sha($target . '/' . $file)) {
        $afterChanged[] = $file;
    }
}

echo PHP_EOL . 'Скопировано: ' . $copied . ', удалено: ' . $removed
    . ', ошибок: ' . $failed . '.' . PHP_EOL;

if ($failed > 0 || $afterMissing !== [] || $afterChanged !== [] || $afterExtra !== []) {
    $problems = [];
    if ($afterMissing !== []) {
        $problems[] = 'нет в зеркале: ' . implode(', ', $afterMissing);
    }
    if ($afterChanged !== []) {
        $problems[] = 'изменены: ' . implode(', ', $afterChanged);
    }
    if ($afterExtra !== []) {
        $problems[] = 'лишние: ' . implode(', ', $afterExtra) . ' (удаляются с --prune)';
    }
    fwrite(STDERR, 'Зеркало не совпадает. ' . implode('; ', $problems) . PHP_EOL);
    exit(1);
}

echo 'Зеркало совпадает: ' . count($afterSource) . ' файлов.' . PHP_EOL;
exit(0);
