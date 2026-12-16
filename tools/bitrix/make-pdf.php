<?php

declare(strict_types=1);

/**
 * PDF из готового report.html: печать через headless Chrome, Edge или Chromium.
 *
 *   php tools/bitrix/make-pdf.php --html=snapshot-2026-12-15/bitrix-snapshot/report.html
 *   php tools/bitrix/make-pdf.php --html=… --pdf=… --browser="C:\…\chrome.exe"
 *
 * По умолчанию PDF кладётся рядом с HTML и заменяет прежний файл. Скрипт ничего
 * не правит в отчёте: только печатает страницу в PDF и проверяет, что файл
 * получился (сигнатура %PDF, размер).
 *
 * Код выхода: 0 — PDF собран, 1 — браузер не найден или печать не удалась,
 * 2 — неверные аргументы.
 */

$root = dirname(__DIR__);
$options = ['html' => '', 'pdf' => '', 'browser' => '', 'quiet' => false];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--html=')) {
        $options['html'] = substr($arg, strlen('--html='));
    } elseif (str_starts_with($arg, '--pdf=')) {
        $options['pdf'] = substr($arg, strlen('--pdf='));
    } elseif (str_starts_with($arg, '--browser=')) {
        $options['browser'] = substr($arg, strlen('--browser='));
    } elseif ($arg === '--quiet') {
        $options['quiet'] = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo 'php tools/bitrix/make-pdf.php --html=ФАЙЛ [--pdf=ФАЙЛ] [--browser=ПУТЬ] [--quiet]' . PHP_EOL;
        exit(0);
    } else {
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . PHP_EOL);
        exit(2);
    }
}

if ($options['html'] === '') {
    fwrite(STDERR, 'Не указан --html=ФАЙЛ' . PHP_EOL);
    exit(2);
}

$html = $options['html'];
if (!is_file($html)) {
    fwrite(STDERR, 'Нет файла отчёта: ' . $html . PHP_EOL);
    exit(1);
}
$html = (string)realpath($html);
$pdf = $options['pdf'] !== ''
    ? $options['pdf']
    : (string)preg_replace('/\.html?$/i', '', $html) . '.pdf';

/** Кандидаты на браузер: сначала --browser, потом переменная окружения, потом типовые пути. */
function pdf_browsers(string $explicit): array
{
    $list = [];
    if ($explicit !== '') {
        $list[] = $explicit;
    }
    $env = getenv('ELV_BROWSER');
    if (is_string($env) && trim($env) !== '') {
        $list[] = $env;
    }
    $programFiles = getenv('ProgramFiles');
    $programFilesX86 = getenv('ProgramFiles(x86)');
    $localAppData = getenv('LOCALAPPDATA');
    foreach ([$programFiles, $programFilesX86] as $base) {
        if (!is_string($base) || $base === '') {
            continue;
        }
        $list[] = $base . '\\Google\\Chrome\\Application\\chrome.exe';
        $list[] = $base . '\\Microsoft\\Edge\\Application\\msedge.exe';
    }
    if (is_string($localAppData) && $localAppData !== '') {
        $list[] = $localAppData . '\\Google\\Chrome\\Application\\chrome.exe';
    }
    $list = array_merge($list, [
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/microsoft-edge',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    ]);
    return $list;
}

$browser = '';
foreach (pdf_browsers($options['browser']) as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $browser = $candidate;
        break;
    }
}
if ($browser === '') {
    fwrite(STDERR, 'Браузер не найден. Укажите --browser=ПУТЬ или ELV_BROWSER.' . PHP_EOL);
    exit(1);
}

$pdfDir = dirname($pdf);
if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0777, true) && !is_dir($pdfDir)) {
    fwrite(STDERR, 'Не удалось создать каталог: ' . $pdfDir . PHP_EOL);
    exit(1);
}

$url = 'file:///' . ltrim(str_replace('\\', '/', $html), '/');
$profile = rtrim(sys_get_temp_dir(), '/\\') . '/elv-pdf-' . bin2hex(random_bytes(4));
@mkdir($profile, 0777, true);
$command = [
    $browser,
    '--headless=new',
    '--disable-gpu',
    '--hide-scrollbars',
    '--no-pdf-header-footer',
    '--no-first-run',
    '--no-default-browser-check',
    '--virtual-time-budget=5000',
    '--user-data-dir=' . $profile,
    '--print-to-pdf=' . $pdf,
    $url,
];

/** Удаляет временный профиль браузера. */
function pdf_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($dir);
}

$descriptors = [
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$process = @proc_open($command, $descriptors, $pipes);
if (!is_resource($process)) {
    pdf_rm($profile);
    fwrite(STDERR, 'Не удалось запустить браузер: ' . $browser . PHP_EOL);
    exit(1);
}
$stdout = (string)stream_get_contents($pipes[1]);
$stderr = (string)stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$code = proc_close($process);
pdf_rm($profile);

$ok = is_file($pdf);
if ($ok) {
    $handle = @fopen($pdf, 'rb');
    $head = $handle !== false ? (string)fread($handle, 5) : '';
    if ($handle !== false) {
        fclose($handle);
    }
    $ok = $head === '%PDF-' && filesize($pdf) > 1024;
}

if (!$ok || $code !== 0) {
    $reason = trim($stdout . PHP_EOL . $stderr);
    if ($reason === '') {
        $reason = 'код ' . $code;
    }
    fwrite(STDERR, 'PDF не собран: ' . mb_substr($reason, 0, 500) . PHP_EOL);
    exit(1);
}

if (!$options['quiet']) {
    echo 'PDF: ' . $pdf . ' (' . number_format((int)filesize($pdf) / 1024, 1, ',', ' ') . ' КБ)' . PHP_EOL;
    echo 'Отчёт: ' . $html . PHP_EOL;
}
exit(0);
