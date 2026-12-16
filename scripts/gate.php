<?php

declare(strict_types=1);

/**
 * Гейт проекта: состав документации, синтаксис PHP, дымовой тест, отчёт,
 * сверка зеркала инструментов.
 *
 *   php scripts/gate.php [--no-mirror] [--no-report]
 *
 * Код выхода: 0 — всё прошло, 1 — есть провал, 2 — неверные аргументы.
 * Ничего не пишет в сайт и в зеркало; отчёт собирается во временный каталог.
 */

$root = dirname(__DIR__);
$mirror = getenv('ELV_MIRROR_DIR');
if (!is_string($mirror) || $mirror === '') {
    $mirror = 'D:\\info-main\\00-Общее\\tools\\bitrix';
}

$options = ['mirror' => true, 'report' => true];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--no-mirror') {
        $options['mirror'] = false;
    } elseif ($arg === '--no-report') {
        $options['report'] = false;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo 'php scripts/gate.php [--no-mirror] [--no-report]' . PHP_EOL;
        exit(0);
    } else {
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . PHP_EOL);
        exit(2);
    }
}

$failed = 0;
$total = 0;

function gate_check(string $label, bool $ok, string $detail = ''): void
{
    global $failed, $total;
    $total++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label
        . (!$ok && $detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

/**
 * Запускает процесс без оболочки, чтобы кириллица в путях не зависела от
 * кодовой страницы cmd.
 *
 * @param list<string> $command
 */
function gate_run(array $command, ?int &$code = null): string
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        $code = 127;
        return 'не удалось запустить: ' . implode(' ', $command);
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    $text = trim((string) $stdout);
    if (trim((string) $stderr) !== '') {
        $text .= ($text !== '' ? PHP_EOL : '') . trim((string) $stderr);
    }
    return $text;
}

/** Удаляет временный каталог. */
function gate_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $file->isDir() && !$file->isLink()
            ? @rmdir($file->getPathname())
            : @unlink($file->getPathname());
    }
    @rmdir($dir);
}

function gate_path(string $root, string $relative): string
{
    return $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
}

echo 'Гейт: ' . $root . PHP_EOL . PHP_EOL;

// 1. Состав: обязательные документы и инструменты на месте.
$required = [
    'ЧИТАЙ.md',
    'README.md',
    'AGENTS.md',
    'project-context.md',
    'CHANGELOG.md',
    'prompts.md',
    'Что доделать.txt',
    'Что сделано.txt',
    'docs/README.md',
    'docs/AGENTS-workflow.md',
    'docs/AGENTS-pitfalls.md',
    'docs/Бриф.md',
    'docs/Тест-план.md',
    'templates/verify-checklist.md',
    'tools/bitrix/README.md',
    'tools/bitrix/check-external.php',
    'tools/bitrix/make-pdf.php',
    'tools/bitrix/report/providers.php',
    'tools/bitrix/tests/smoke.php',
    'scripts/gate.php',
    'scripts/gate.bat',
    'scripts/mirror.php',
    '.github/workflows/gate.yml',
];
foreach ($required as $relative) {
    $path = gate_path($root, $relative);
    gate_check(
        'состав: ' . $relative,
        is_file($path) && filesize($path) > 0,
        is_file($path) ? 'файл пуст' : 'файла нет'
    );
}

// 2. Синтаксис PHP: только исходники инструментов и тестов.
$phpFiles = glob($root . '/tools/bitrix/*.php') ?: [];
$testFiles = glob($root . '/tools/bitrix/tests/*.php') ?: [];
$providerFiles = glob($root . '/tools/bitrix/report/*.php') ?: [];
$phpFiles = array_merge($phpFiles, $testFiles, $providerFiles);
sort($phpFiles);
gate_check('синтаксис: найдены PHP-файлы', $phpFiles !== [], 'ни одного файла');
foreach ($phpFiles as $file) {
    $output = gate_run([PHP_BINARY, '-l', $file], $code);
    $short = str_replace($root . DIRECTORY_SEPARATOR, '', $file);
    gate_check('php -l ' . $short, $code === 0, $code === 0 ? '' : $output);
}

// 3. Дымовой тест: фикстуры без живого сайта.
$smoke = gate_path($root, 'tools/bitrix/tests/smoke.php');
$smokeOut = gate_run([PHP_BINARY, '-d', 'short_open_tag=1', $smoke], $code);
$smokeChecks = 0;
if (preg_match('/Все проверки прошли:\s*(\d+)/u', $smokeOut, $m)) {
    $smokeChecks = (int) $m[1];
}
gate_check(
    'smoke: код выхода 0',
    $code === 0,
    $code === 0 ? '' : trim(substr($smokeOut, -600))
);
gate_check(
    'smoke: проверки выполнились — ' . $smokeChecks,
    $smokeChecks > 0,
    'проверок не найдено в выводе'
);

// 4. Отчёт по эталонному снимку во временном каталоге.
if ($options['report']) {
    $snapshot = gate_path($root, 'snapshot-2026-12-15/bitrix-snapshot');
    if (!is_dir($snapshot)) {
        gate_check('отчёт: эталонный снимок', false, 'каталога нет: ' . $snapshot);
    } else {
        $tmp = rtrim(sys_get_temp_dir(), '/\\') . '/elv-gate-' . bin2hex(random_bytes(4));
        @mkdir($tmp, 0777, true);
        $html = $tmp . '/report.html';
        $json = $tmp . '/findings.json';
        $reportOut = gate_run([
            PHP_BINARY,
            gate_path($root, 'tools/bitrix/make-report.php'),
            '--snapshot=' . $snapshot,
            '--html=' . $html,
            '--json=' . $json,
            '--quiet',
        ], $code);
        gate_check(
            'отчёт: make-report.php',
            $code === 0,
            $code === 0 ? '' : trim(substr($reportOut, -600))
        );
        gate_check('отчёт: report.html', is_file($html) && filesize($html) > 0);
        gate_check('отчёт: findings.json', is_file($json) && filesize($json) > 0);
        if (is_file($json)) {
            $data = json_decode((string) file_get_contents($json), true);
            $checks = is_array($data) ? (int) ($data['summary']['checks'] ?? 0) : 0;
            gate_check('отчёт: проверки в summary — ' . $checks, $checks > 0, 'checks=0');
        }
        gate_rm($tmp);
    }
}

// 5. Зеркало: SHA-256 совпадает с копией в базе знаний.
if ($options['mirror']) {
    if (!is_dir($mirror)) {
        echo 'INFO зеркало не найдено: ' . $mirror . ' (проверка пропущена)' . PHP_EOL;
    } else {
        $source = gate_path($root, 'tools/bitrix');
        $list = static function (string $base): array {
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
        };
        $sourceFiles = $list($source);
        $mirrorFiles = $list($mirror);
        $missing = array_diff($sourceFiles, $mirrorFiles);
        $extra = array_diff($mirrorFiles, $sourceFiles);
        $changed = [];
        foreach (array_intersect($sourceFiles, $mirrorFiles) as $file) {
            $a = hash_file('sha256', $source . '/' . $file);
            $b = hash_file('sha256', $mirror . '/' . $file);
            if ($a !== $b) {
                $changed[] = $file;
            }
        }
        gate_check(
            'зеркало: файлы совпадают',
            $missing === [] && $extra === [] && $changed === [],
            implode('; ', array_filter([
                $missing !== [] ? 'нет в зеркале: ' . implode(', ', $missing) : '',
                $extra !== [] ? 'лишние: ' . implode(', ', $extra) : '',
                $changed !== [] ? 'изменены: ' . implode(', ', $changed) : '',
            ]))
        );
        gate_check('зеркало: файлов — ' . count($sourceFiles), count($sourceFiles) > 0, 'файлов нет');
    }
}

echo PHP_EOL . 'Итог: проверок ' . $total . ', провалов ' . $failed . '.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
