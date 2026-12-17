<?php

declare(strict_types=1);

/**
 * Сбор результатов Lighthouse в компактный JSON (лабораторный замер скорости).
 *
 * Запуск только из CLI: нужны Node.js 22+, Chrome и `lighthouse` в PATH
 * (`npm install -g lighthouse`). На хостинге и в веб-режиме не используется.
 *
 *   php check-lighthouse.php --url=http://localhost:8081/ --out=data/lighthouse.json
 *       [--runs=3] [--desktop] [--timeout=120]
 *
 * Несколько прогонов (1–9, по умолчанию 3), медиана по performance, компактный
 * JSON формата `elv-bitrix-lighthouse/1`. Если все прогоны не удались, код 1 и
 * файл не пишется. Прямой веб-вызов получает 404.
 */

const ELV_LIGHTHOUSE_FORMAT = 'elv-bitrix-lighthouse/1';
const ELV_LIGHTHOUSE_TIMEOUT = 120;

function elv_lighthouse_valid_url(string $url): bool
{
    return preg_match('~^https?://[^\s"&|<>^%]+$~i', $url) === 1;
}

/**
 * Разбирает JSON-отчёт Lighthouse в компактный вид: версия, оценки категорий
 * (0–100), метрики FCP/LCP/TBT/CLS/speed-index.
 *
 * @return array{version:?string,final_url:?string,scores:array<string,int|null>,metrics:array<string,float|null>}
 */
function elv_lighthouse_parse(string $raw): array
{
    $d = json_decode($raw, true);
    if (!is_array($d) || !is_array($d['categories'] ?? null)) {
        throw new RuntimeException('это не JSON-отчёт Lighthouse');
    }
    if (!empty($d['runtimeError']['code']) && $d['runtimeError']['code'] !== 'NO_ERROR') {
        throw new RuntimeException((string)($d['runtimeError']['message'] ?? $d['runtimeError']['code']));
    }
    $scores = [];
    foreach ($d['categories'] as $id => $category) {
        if (!is_array($category)) {
            continue;
        }
        $s = $category['score'] ?? null;
        $scores[(string)$id] = is_numeric($s) ? (int)round((float)$s * 100) : null;
    }
    if (!isset($scores['performance']) || !is_int($scores['performance'])) {
        throw new RuntimeException('нет оценки performance');
    }
    $metrics = [];
    foreach ([
        'fcp_ms' => 'first-contentful-paint',
        'lcp_ms' => 'largest-contentful-paint',
        'tbt_ms' => 'total-blocking-time',
        'cls' => 'cumulative-layout-shift',
        'speed_index_ms' => 'speed-index',
    ] as $key => $id) {
        $v = $d['audits'][$id]['numericValue'] ?? null;
        $metrics[$key] = is_numeric($v) ? round((float)$v, $key === 'cls' ? 3 : 0) : null;
    }
    $version = $d['lighthouseVersion'] ?? null;
    $finalUrl = $d['finalDisplayedUrl'] ?? ($d['finalUrl'] ?? null);

    return [
        'version' => is_string($version) && $version !== '' ? $version : null,
        'final_url' => is_string($finalUrl) && $finalUrl !== '' ? $finalUrl : null,
        'scores' => $scores,
        'metrics' => $metrics,
    ];
}

/**
 * Подсказка по выводу неудачного запуска: чего не хватает (lighthouse, Node,
 * Chrome) или адрес недоступен. Пустая строка — вывод не распознан.
 */
function elv_lighthouse_error_hint(string $output): string
{
    $lower = strtolower($output);
    if ($lower === '') {
        return '';
    }
    if (str_contains($lower, 'not recognized')
        || str_contains($lower, 'command not found')
        || str_contains($lower, 'enoent')
        || str_contains($lower, 'no such file or directory')
        || str_contains($lower, 'не является внутренней или внешней')
        || str_contains($lower, 'lighthouse: not found')
        || str_contains($lower, 'lighthouse не найден')
    ) {
        return 'lighthouse не найден в PATH: установите Node.js 22+, Chrome и выполните npm install -g lighthouse';
    }
    if (str_contains($lower, 'chrome')
        && (str_contains($lower, 'not found')
            || str_contains($lower, 'could not find')
            || str_contains($lower, 'could not be found')
            || str_contains($lower, 'cannot find')
            || str_contains($lower, 'failed to launch')
            || str_contains($lower, 'no chrome')
            || str_contains($lower, 'chrome-launcher')
            || str_contains($lower, 'не найден'))
    ) {
        return 'Chrome не найден: установите Google Chrome или задайте путь в CHROME_PATH';
    }
    if (str_contains($lower, 'econnrefused') || str_contains($lower, 'err_connection_refused')) {
        return 'адрес недоступен (ECONNREFUSED): проверьте, что страница открывается в браузере';
    }

    return '';
}

/**
 * Команда запуска Lighthouse массивом аргументов (без shell-склейки URL).
 *
 * @return list<string>
 */
function elv_lighthouse_command(string $url, bool $desktop, string $outputPath): array
{
    $bin = getenv('ELV_LIGHTHOUSE_BIN');
    if (is_string($bin) && trim($bin) !== '') {
        $cmd = [trim($bin)];
    } else {
        $cmd = PHP_OS_FAMILY === 'Windows' ? ['cmd', '/c', 'lighthouse'] : ['lighthouse'];
    }
    array_push(
        $cmd,
        $url,
        '--output=json',
        '--output-path=' . $outputPath,
        '--quiet',
        '--chrome-flags=--headless=new'
    );
    if ($desktop) {
        $cmd[] = '--preset=desktop';
    }

    return $cmd;
}

/**
 * Останавливает зависший процесс (на Windows вместе с дочерними).
 *
 * @param resource $process
 */
function elv_lighthouse_terminate($process, int $pid): void
{
    if (PHP_OS_FAMILY === 'Windows' && $pid > 0 && function_exists('exec')) {
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        if (!in_array('exec', $disabled, true)) {
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
        }
    }
    @proc_terminate($process);
    usleep(100000);
    $status = @proc_get_status($process);
    if (is_array($status) && !empty($status['running'])) {
        @proc_terminate($process, 9);
    }
}

/**
 * Запуск внешней команды с таймаутом; stdout и stderr пишутся в файлы.
 *
 * @param list<string> $command
 * @return array{code:int,output:string,error:string,timed_out:bool}
 */
function elv_lighthouse_exec(array $command, string $logPath, float $timeoutSeconds): array
{
    $result = ['code' => -1, 'output' => '', 'error' => '', 'timed_out' => false];
    if (!function_exists('proc_open')) {
        $result['error'] = 'proc_open недоступен: нужен PHP CLI с разрешённым proc_open';
        return $result;
    }
    $errPath = $logPath . '.err';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $logPath, 'w'],
        2 => ['file', $errPath, 'w'],
    ];
    $pipes = [];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        $result['error'] = 'не удалось запустить ' . ($command[0] ?? 'процесс')
            . ': проверьте Node.js, Chrome и lighthouse в PATH';
        @unlink($errPath);
        return $result;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        @fclose($pipes[0]);
    }
    $deadline = microtime(true) + max(0.05, $timeoutSeconds);
    $exitCode = -1;
    while (true) {
        $status = proc_get_status($process);
        if (!is_array($status) || empty($status['running'])) {
            $exitCode = is_array($status) ? (int)($status['exitcode'] ?? -1) : -1;
            break;
        }
        if (microtime(true) >= $deadline) {
            $result['timed_out'] = true;
            elv_lighthouse_terminate($process, (int)($status['pid'] ?? 0));
            break;
        }
        usleep(50000);
    }
    $closeCode = proc_close($process);
    if (!$result['timed_out'] && $exitCode < 0) {
        $exitCode = $closeCode;
    }
    $result['code'] = $result['timed_out'] ? -1 : $exitCode;
    $stdout = @file_get_contents($logPath);
    $stderr = @file_get_contents($errPath);
    $result['output'] = trim((string)$stdout . "\n" . (string)$stderr);
    @unlink($errPath);

    return $result;
}

/**
 * Один прогон Lighthouse для URL. Возвращает разобранный результат или
 * бросает RuntimeException с понятной причиной (нет lighthouse/Chrome, таймаут,
 * ошибка Lighthouse).
 *
 * @return array{version:?string,final_url:?string,scores:array<string,int|null>,metrics:array<string,float|null>}
 */
function elv_lighthouse_run(string $url, bool $desktop, int $timeoutSeconds = ELV_LIGHTHOUSE_TIMEOUT): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'elv-lh-');
    $log = tempnam(sys_get_temp_dir(), 'elv-lh-log-');
    if ($tmp === false || $log === false) {
        throw new RuntimeException('не удалось создать временный файл для Lighthouse');
    }
    $command = elv_lighthouse_command($url, $desktop, $tmp);
    try {
        $run = elv_lighthouse_exec($command, $log, (float)$timeoutSeconds);
        if ($run['timed_out']) {
            throw new RuntimeException('таймаут Lighthouse (' . $timeoutSeconds . ' с): прогон остановлен');
        }
        if ($run['code'] !== 0) {
            $hint = elv_lighthouse_error_hint($run['output']);
            $tail = trim(substr($run['output'], -800));
            if ($hint !== '') {
                throw new RuntimeException($hint . ($tail !== '' ? ' (' . $tail . ')' : ''));
            }
            if ($run['error'] !== '' && $run['code'] < 0) {
                throw new RuntimeException($run['error']);
            }
            throw new RuntimeException('Lighthouse завершился с кодом ' . $run['code']
                . ($tail !== '' ? ': ' . $tail : ''));
        }
        $raw = @file_get_contents($tmp);
        if ($raw === false || trim($raw) === '') {
            $hint = elv_lighthouse_error_hint($run['output']);
            throw new RuntimeException(
                $hint !== ''
                    ? $hint
                    : 'Lighthouse не записал JSON-отчёт'
                        . ($run['output'] !== '' ? ': ' . substr($run['output'], -400) : ' (пустой вывод)')
            );
        }
        return elv_lighthouse_parse($raw);
    } finally {
        @unlink($tmp);
        @unlink($log);
        @unlink($log . '.err');
    }
}

/**
 * Медиана прогонов по оценке performance: берётся весь прогон, ближайший
 * снизу при чётном числе прогонов (как в рецензии).
 *
 * @param list<array<string,mixed>> $runs
 * @return array<string,mixed>
 */
function elv_lighthouse_median(array $runs): array
{
    if ($runs === []) {
        throw new RuntimeException('нет удачных прогонов Lighthouse');
    }
    $sorted = array_values($runs);
    usort($sorted, static function (array $a, array $b): int {
        return ((int)($a['scores']['performance'] ?? 0)) <=> ((int)($b['scores']['performance'] ?? 0));
    });
    return $sorted[intdiv(count($sorted) - 1, 2)];
}

/**
 * Несколько прогонов подряд, медиана и запись компактного JSON.
 *
 * @param callable(string,bool,int):array<string,mixed>|null $runner подмена для тестов
 * @param callable(int,int,?array,?string):void|null $onRun прогресс по прогону
 * @return array<string,mixed> записанный результат
 */
function elv_lighthouse_collect(
    string $url,
    string $out,
    int $runs = 3,
    bool $desktop = false,
    int $timeoutSeconds = ELV_LIGHTHOUSE_TIMEOUT,
    ?callable $runner = null,
    ?callable $onRun = null
): array {
    if (!elv_lighthouse_valid_url($url)) {
        throw new InvalidArgumentException('нужен --url=http(s)://... (без пробелов, &, |, <, >, ^, %)');
    }
    if (trim($out) === '') {
        throw new InvalidArgumentException('нужен путь --out=файл.json');
    }
    $count = max(1, min(9, $runs));
    if ($runner === null) {
        $runner = static function (string $u, bool $d, int $t): array {
            return elv_lighthouse_run($u, $d, $t);
        };
    }
    $ok = [];
    $errors = [];
    for ($i = 1; $i <= $count; $i++) {
        try {
            $result = $runner($url, $desktop, $timeoutSeconds);
            if (!is_array($result) || !isset($result['scores']['performance'])) {
                throw new RuntimeException('прогон вернул неполный результат');
            }
            $ok[] = $result;
            if ($onRun !== null) {
                $onRun($i, $count, $result, null);
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
            if ($onRun !== null) {
                $onRun($i, $count, null, $e->getMessage());
            }
        }
    }
    if ($ok === []) {
        throw new RuntimeException(
            'Ни один прогон не удался, файл не записан'
            . ($errors !== [] ? ': ' . implode('; ', array_slice($errors, 0, 3)) : '')
        );
    }
    $result = [
        'format' => ELV_LIGHTHOUSE_FORMAT,
        'collected_at' => gmdate('c'),
        'url' => $url,
        'device' => $desktop ? 'desktop' : 'mobile',
        'runs_ok' => count($ok),
        'runs_failed' => count($errors),
        'median' => elv_lighthouse_median($ok),
        'errors' => $errors,
    ];
    $dir = dirname($out);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать каталог: ' . $dir);
    }
    $json = json_encode(
        $result,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false || @file_put_contents($out, $json . "\n") === false) {
        throw new RuntimeException('Не удалось записать ' . $out);
    }

    return $result;
}

function elv_lighthouse_usage(): void
{
    fwrite(STDOUT, <<<TXT
Лабораторный замер скорости сайта через Lighthouse (нужны Node.js 22+, Chrome
и `lighthouse` в PATH: npm install -g lighthouse).

  php check-lighthouse.php --url=http(s)://... --out=файл.json
      [--runs=3] [--desktop] [--timeout=120]

  --url=      адрес страницы (http или https, без пробелов, &, %, |, <, >)
  --out=      куда записать компактный JSON (формат elv-bitrix-lighthouse/1)
  --runs=     число прогонов, 1–9 (по умолчанию 3); берётся медиана по performance
  --desktop   десктопный пресет (--preset=desktop); не смешивается с mobile
  --timeout=  таймаут одного прогона в секундах (по умолчанию 120)
  --help      эта справка

Если все прогоны не удались, файл не пишется, код выхода 1.
Прямой веб-вызов получает 404: инструмент только для CLI.

TXT);
}

/**
 * CLI-точка входа: разбор аргументов, прогоны, запись файла.
 *
 * @param list<string> $argv
 */
function elv_lighthouse_cli(array $argv): int
{
    $url = '';
    $out = '';
    $runs = 3;
    $timeout = ELV_LIGHTHOUSE_TIMEOUT;
    $desktop = false;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_lighthouse_usage();
            return 0;
        }
        if ($arg === '--desktop') {
            $desktop = true;
            continue;
        }
        if (str_starts_with($arg, '--url=')) {
            $url = substr($arg, strlen('--url='));
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $out = substr($arg, strlen('--out='));
            continue;
        }
        if (str_starts_with($arg, '--runs=')) {
            $value = substr($arg, strlen('--runs='));
            if (!preg_match('/^\d+$/', $value) || (int)$value < 1 || (int)$value > 9) {
                fwrite(STDERR, "--runs= должен быть целым числом 1–9\n");
                return 2;
            }
            $runs = (int)$value;
            continue;
        }
        if (str_starts_with($arg, '--timeout=')) {
            $value = substr($arg, strlen('--timeout='));
            if (!preg_match('/^\d+$/', $value) || (int)$value < 1 || (int)$value > 3600) {
                fwrite(STDERR, "--timeout= должен быть целым числом секунд 1–3600\n");
                return 2;
            }
            $timeout = (int)$value;
            continue;
        }
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . " (см. --help)\n");
        return 2;
    }
    if (!elv_lighthouse_valid_url($url) || trim($out) === '') {
        fwrite(STDERR, "Нужны --url=http(s)://... (без пробелов, &, %, |, <, >) и --out=файл.json\n");
        return 2;
    }
    try {
        $result = elv_lighthouse_collect(
            $url,
            $out,
            $runs,
            $desktop,
            $timeout,
            null,
            static function (int $index, int $count, ?array $result, ?string $error): void {
                echo 'Прогон ' . $index . ' из ' . $count . '... ';
                if ($result !== null) {
                    echo 'performance ' . $result['scores']['performance'] . PHP_EOL;
                } else {
                    echo 'ошибка: ' . $error . PHP_EOL;
                }
            }
        );
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        return 1;
    }
    echo 'Готово: ' . $out . ' (прогонов ' . $result['runs_ok'] . ', медиана performance '
        . $result['median']['scores']['performance'] . ')' . PHP_EOL;

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_lighthouse_cli($argv ?? ($_SERVER['argv'] ?? [])));
}
