<?php

declare(strict_types=1);

/**
 * elv-audit.php — снимок и отчёт по сайту 1С-Битрикс «одной кнопкой» из браузера.
 *
 * Кладётся в корень сайта, рядом с index.php. Инструменты — в elv-audit/tools/
 * (make-snapshot.php, make-report.php, check-external.php, check-server.php,
 * export-meta.php, export-runtime.php и report/ с провайдерами проверок).
 *
 * Что делает страница:
 *   «Сделать снимок» — запускает make-snapshot.php, показывает журнал, кладёт
 *                      архив и распакованный снимок в папку прогона;
 *   «Собрать отчёт»  — запускает make-report.php по выбранному снимку и даёт
 *                      ссылки на report.html и findings.json.
 *
 * Результаты по умолчанию лежат ВНЕ DOCUMENT_ROOT (рядом с корнем сайта),
 * поэтому архив и отчёт не открываются по прямой ссылке. Скачивание — только
 * после входа, по этой странице.
 *
 * Доступ закрыт, пока не заменён ELV_AUDIT_KEY: строка 'CHANGE_ME' ниже.
 * Ключ должен быть не короче 12 символов. Сессия живёт до закрытия браузера.
 *
 * Требования: PHP 8.0+, те же расширения, что у сайта (mysqli, mbstring, json).
 * Если хостинг разрешает proc_open, инструменты запускаются отдельным процессом
 * PHP CLI (как в командной строке). Если запрещает — вызываются внутри страницы.
 *
 * После работы страницу и папку elv-audit/ с сервера лучше удалить.
 */

// ---------------------------------------------------------------------------
// Настройки
// ---------------------------------------------------------------------------

/** Пароль на страницу. Замените CHANGE_ME на свой ключ (12+ символов). */
const ELV_AUDIT_KEY = 'CHANGE_ME';

/** Где лежат инструменты. Пусто — искать автоматически (см. ниже). */
const ELV_AUDIT_TOOLS_DIR = '';

/** Куда складывать снимки. Пусто — рядом с корнем сайта, вне DOCUMENT_ROOT. */
const ELV_AUDIT_DATA_DIR = '';

/**
 * Белый список адресов для внешней проверки (TTFB, заголовки, пути, TLS).
 * Произвольный URL из формы не принимается: только адреса из этого списка.
 * Например: ['https://site.ru/']. Пустой список — внешний контур не собирается.
 */
const ELV_AUDIT_EXTERNAL_URLS = [];

/** Имя готового external.json в папке результатов (снят CLI check-external.php). */
const ELV_AUDIT_EXTERNAL_FILE = 'external.json';

/** Сколько прогонов показывать в списке. */
const ELV_AUDIT_MAX_RUNS = 20;

// ---------------------------------------------------------------------------
// Помощники
// ---------------------------------------------------------------------------

function elv_audit_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function elv_audit_norm(string $path): string
{
    return rtrim(str_replace('\\', '/', $path), '/');
}

function elv_audit_inside(string $path, string $root): bool
{
    $path = elv_audit_norm($path);
    $root = elv_audit_norm($root);
    return $path === $root || str_starts_with($path . '/', $root . '/');
}

/**
 * Разрешённый путь. Строковая проверка префикса не годится: «runs/../../www»
 * начинается с «runs/», но указывает на сайт. Поэтому всё, что удаляем или
 * отдаём, сверяем по realpath и по прямому родителю.
 */
function elv_audit_real(string $path): string
{
    $real = realpath($path);
    return $real === false ? '' : elv_audit_norm($real);
}

/** Файл или каталог лежит непосредственно внутри $root. */
function elv_audit_direct_child(string $path, string $root): bool
{
    $real = elv_audit_real($path);
    $rootReal = elv_audit_real($root);
    if ($real === '' || $rootReal === '') {
        return false;
    }
    return elv_audit_norm(dirname($real)) === $rootReal;
}

function elv_audit_size(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2, '.', ' ') . ' МБ';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 0, '.', ' ') . ' КБ';
    }
    return $bytes . ' Б';
}

function elv_audit_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isDir() && !$file->isLink()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

function elv_audit_dirsize(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $total = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $total += (int)$file->getSize();
        }
    }
    return $total;
}

function elv_audit_json(string $file): ?array
{
    if (!is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function elv_audit_write_json(string $file, array $data): void
{
    // Пишем во временный файл и переименовываем: при обрыве процесса
    // meta.json не остаётся битым.
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $json) === false) {
        return;
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
    }
}

/** Канонический корень URL для белого списка внешней проверки. */
function elv_audit_external_canonical_url(string $url): ?string
{
    return function_exists('elv_external_canonical_url') ? elv_external_canonical_url($url) : null;
}

/** Адрес входит в белый список (SSRF-гард для веб-режима). */
function elv_audit_external_allowed(string $url, array $whitelist): bool
{
    return function_exists('elv_external_url_allowed') ? elv_external_url_allowed($url, $whitelist) : false;
}

/**
 * Белый список из настроек: только корректные канонические корни без дублей.
 *
 * @return list<string>
 */
function elv_audit_external_allowed_list(array $whitelist): array
{
    $list = [];
    foreach ($whitelist as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $canonical = elv_audit_external_canonical_url($entry);
        if ($canonical !== null && !in_array($canonical, $list, true)) {
            $list[] = $canonical;
        }
    }
    return $list;
}

/** Путь к готовому external.json в папке результатов. */
function elv_audit_external_file(string $dataDir): string
{
    return $dataDir === '' ? '' : elv_audit_norm($dataDir) . '/' . ELV_AUDIT_EXTERNAL_FILE;
}

/**
 * Проверка готового external.json: битый файл не прикладывается.
 *
 * @return array{ok:bool,error:string,facts:?array}
 */
function elv_audit_external_file_state(string $path): array
{
    if (!function_exists('elv_external_read_file')) {
        return ['ok' => false, 'error' => 'нет check-external.php', 'facts' => null];
    }
    return elv_external_read_file($path);
}

/**
 * Выбор источника внешнего контура из формы (только белый список или файл).
 * Возвращает url/file для make-snapshot.php или ошибку; произвольный URL из
 * $_POST отклоняется, даже если он не похож на адрес сайта.
 *
 * @return array{ok:bool,error:string,url:?string,file:?string}
 */
function elv_audit_external_choice(string $source, array $whitelist, string $dataDir): array
{
    $source = trim($source);
    $result = ['ok' => true, 'error' => '', 'url' => null, 'file' => null];
    if ($source === '') {
        return $result;
    }
    if ($source === 'file') {
        $path = elv_audit_external_file($dataDir);
        if ($path === '' || !is_file($path)) {
            $result['ok'] = false;
            $result['error'] = 'Файл external.json не найден в папке результатов.';
            return $result;
        }
        $state = elv_audit_external_file_state($path);
        if (empty($state['ok'])) {
            $result['ok'] = false;
            $result['error'] = 'external.json отклонён: ' . (string)($state['error'] ?? 'ошибка');
            return $result;
        }
        $result['file'] = elv_audit_norm($path);
        return $result;
    }
    if (str_starts_with($source, 'url:')) {
        $url = trim(substr($source, 4));
        if (!elv_audit_external_allowed($url, $whitelist)) {
            $result['ok'] = false;
            $result['error'] = 'Внешний адрес не входит в белый список ELV_AUDIT_EXTERNAL_URLS; произвольный URL из формы запрещён.';
            return $result;
        }
        $result['url'] = elv_audit_external_canonical_url($url);
        return $result;
    }
    $result['ok'] = false;
    $result['error'] = 'Неизвестный источник внешнего контура.';
    return $result;
}

/**
 * Счётчик неудачных попыток входа: файл по IP в папке результатов.
 * Раньше лимит жил в сессии, и сброс cookie снимал блокировку.
 *
 * @return array<string,array{fails:int,until:int}>
 */
function elv_audit_auth_read(string $file): array
{
    $data = elv_audit_json($file);
    return is_array($data) ? $data : [];
}

/** @param array<string,array{fails:int,until:int}> $state */
function elv_audit_auth_write(string $file, array $state): void
{
    // Старые записи не нужны: 500 IP более чем достаточно.
    if (count($state) > 500) {
        $state = array_slice($state, -500, null, true);
    }
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    $json = json_encode($state, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
}

/**
 * Путь к PHP CLI. В FPM и mod_php PHP_BINARY — это php-fpm или Apache,
 * поэтому сначала смотрим PHP_BINDIR: там же лежит обычный php.
 */
function elv_audit_php_cli(): ?string
{
    $candidates = [];
    $binDir = defined('PHP_BINDIR') ? PHP_BINDIR : '';
    if ($binDir !== '') {
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'php';
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'php.exe';
    }
    if (in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true)) {
        $candidates[] = PHP_BINARY;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        foreach ((array)@glob('C:/laragon/bin/php/php-8.*', GLOB_ONLYDIR) as $dir) {
            $candidates[] = $dir . '/php.exe';
        }
        $candidates[] = 'C:/xampp/php/php.exe';
        $candidates[] = 'C:/php/php.exe';
    } else {
        foreach (['/usr/bin/php', '/usr/local/bin/php', '/opt/php/bin/php'] as $path) {
            $candidates[] = $path;
        }
    }
    foreach (array_unique($candidates) as $candidate) {
        if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    if (function_exists('shell_exec')) {
        $found = trim((string)@shell_exec('command -v php 2>/dev/null'));
        if ($found !== '' && is_file($found) && is_executable($found)) {
            return $found;
        }
    }
    return null;
}

/** Вывод строк журнала по мере готовности; хвост без \n остаётся в буфере. */
function elv_audit_flush_lines(string &$buffer, bool $force = false): void
{
    $last = strrpos($buffer, "\n");
    if ($force) {
        $out = $buffer;
        $buffer = '';
    } elseif ($last !== false) {
        $out = substr($buffer, 0, $last + 1);
        $buffer = substr($buffer, $last + 1);
    } else {
        return;
    }
    if ($out !== '') {
        echo elv_audit_h($out);
        @flush();
    }
}

/**
 * Запуск инструмента отдельным процессом PHP CLI с выводом в страницу.
 * Возвращает код выхода; null — если процесс запустить нельзя.
 *
 * @param string[] $args
 */
function elv_audit_spawn(string $php, string $script, array $args, string $cwd): ?int
{
    if (!function_exists('proc_open')) {
        return null;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        // stream_select() с каналами proc_open на Windows не работает,
        // поэтому там честнее запасной путь внутри страницы.
        return null;
    }
    $command = array_merge([$php, $script], $args);
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return null;
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $buffers = [1 => '', 2 => ''];
    $deadline = time() + 3600;
    $exitCode = null;
    while (true) {
        elv_audit_heartbeat_tick();
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 200000);
        if ($ready > 0) {
            foreach ($read as $stream) {
                $index = $stream === $pipes[2] ? 2 : 1;
                $chunk = @fread($stream, 8192);
                if ($chunk !== false && $chunk !== '') {
                    $buffers[$index] .= $chunk;
                    if ($index === 2) {
                        // Ошибки пишем сразу, пометив цветом.
                        $text = $buffers[2];
                        $buffers[2] = '';
                        if ($text !== '') {
                            echo '<span class="err">', elv_audit_h($text), '</span>';
                            @flush();
                        }
                    } else {
                        elv_audit_flush_lines($buffers[1]);
                    }
                }
            }
        }
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int)$status['exitcode'];
            break;
        }
        if (time() > $deadline) {
            @proc_terminate($process);
            echo "\nОстановлено по времени (1 час).\n";
            $exitCode = 124;
            break;
        }
    }
    foreach ([1, 2] as $index) {
        $stream = $pipes[$index];
        $rest = @stream_get_contents($stream);
        if ($rest !== false && $rest !== '') {
            $buffers[$index] .= $rest;
        }
        @fclose($stream);
    }
    elv_audit_flush_lines($buffers[1], true);
    if ($buffers[2] !== '') {
        echo '<span class="err">', elv_audit_h($buffers[2]), '</span>';
    }
    @proc_close($process);
    return $exitCode;
}

/**
 * Запасной путь: инструмент вызывается внутри страницы. Так работает, если
 * хостинг запрещает proc_open. STDOUT/STDERR направляем в вывод страницы.
 *
 * @param string[] $args
 */
function elv_audit_inline(string $script, array $args): int
{
    if (!defined('STDOUT')) {
        define('STDOUT', fopen('php://output', 'w'));
    }
    if (!defined('STDERR')) {
        define('STDERR', STDOUT);
    }
    require_once $script;
    $argv = array_merge([$script], $args);
    $code = 1;
    ob_start();
    try {
        if (str_ends_with($script, 'make-snapshot.php')) {
            $code = elv_snapshot_main($argv);
        } else {
            $code = elv_report_main($argv);
        }
    } finally {
        $text = (string)ob_get_clean();
        if ($text !== '') {
            echo elv_audit_h($text);
            @flush();
        }
    }
    return (int)$code;
}

/** Общий запуск: сначала отдельным процессом, иначе внутри страницы. */
function elv_audit_run_tool(string $script, array $args, string $cwd, ?string &$runner = null): int
{
    $php = elv_audit_php_cli();
    if ($php !== null) {
        $code = elv_audit_spawn($php, $script, $args, $cwd);
        if ($code !== null) {
            $runner = 'spawn';
            return $code;
        }
    }
    $runner = 'inline';
    return elv_audit_inline($script, $args);
}

/**
 * Отметка времени последней активности прогона в meta.json.
 * Нужна, чтобы отличить живой долгий прогон от оборванного воркера FPM.
 */
function elv_audit_meta_touch(string $runPath, array $extra = []): bool
{
    $metaFile = rtrim($runPath, '/\\') . '/meta.json';
    if (!is_file($metaFile)) {
        return false;
    }
    $meta = elv_audit_json($metaFile);
    if ($meta === null) {
        return false;
    }
    $meta['heartbeat'] = date('c');
    foreach ($extra as $key => $value) {
        $meta[$key] = $value;
    }
    elv_audit_write_json($metaFile, $meta);

    return true;
}

/**
 * Heartbeat во время сборки: пишется не чаще раза в 5 секунд.
 * Без аргумента берёт активный прогон, зарегистрированный для shutdown.
 */
function elv_audit_heartbeat_tick(string $runPath = '', bool $force = false): bool
{
    static $lastAt = 0.0;
    if ($runPath === '') {
        $runPath = isset($GLOBALS['elv_audit_active_run']) && is_string($GLOBALS['elv_audit_active_run'])
            ? $GLOBALS['elv_audit_active_run']
            : '';
    }
    if ($runPath === '' || !is_dir($runPath)) {
        return false;
    }
    $now = microtime(true);
    if (!$force && $lastAt > 0.0 && ($now - $lastAt) < 5.0) {
        return false;
    }
    $lastAt = $now;

    return elv_audit_meta_touch($runPath);
}

/**
 * Фатальная ошибка PHP (memory_limit и т. п.) не ловится try/catch:
 * shutdown-handler дописывает meta.json, чтобы прогон не висел «выполняется».
 */
function elv_audit_record_fatal(string $runPath, ?array $error = null): bool
{
    $metaFile = rtrim($runPath, '/\\') . '/meta.json';
    if (!is_file($metaFile)) {
        return false;
    }
    $meta = elv_audit_json($metaFile);
    if ($meta === null || (string)($meta['state'] ?? '') !== 'running') {
        return false;
    }
    $error = $error ?? error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if (!is_array($error) || !in_array((int)($error['type'] ?? 0), $fatalTypes, true)) {
        return false;
    }
    $meta['state'] = 'failed';
    $meta['code'] = 500;
    $meta['finished'] = date('c');
    $meta['error'] = (string)($error['message'] ?? 'фатальная ошибка PHP');
    $meta['error_file'] = (string)($error['file'] ?? '');
    $meta['error_line'] = (int)($error['line'] ?? 0);
    $meta['error_type'] = 'fatal';
    elv_audit_write_json($runPath . '/meta.json', $meta);

    return true;
}

function elv_audit_shutdown_handler(): void
{
    $runPath = isset($GLOBALS['elv_audit_active_run']) && is_string($GLOBALS['elv_audit_active_run'])
        ? $GLOBALS['elv_audit_active_run']
        : '';
    if ($runPath !== '') {
        elv_audit_record_fatal($runPath, error_get_last());
    }
}

/**
 * Запоминает активный прогон и один раз вешает shutdown-handler.
 */
function elv_audit_register_shutdown(string $runPath): void
{
    $GLOBALS['elv_audit_active_run'] = $runPath;
    if (empty($GLOBALS['elv_audit_shutdown_registered'])) {
        $GLOBALS['elv_audit_shutdown_registered'] = true;
        register_shutdown_function('elv_audit_shutdown_handler');
    }
}

/** @return array<int,array<string,mixed>> */
function elv_audit_runs(string $runsDir): array
{
    if (!is_dir($runsDir)) {
        return [];
    }
    $runs = [];
    foreach ((array)@scandir($runsDir) as $entry) {
        if ($entry === '.' || $entry === '..' || !is_dir($runsDir . '/' . $entry)) {
            continue;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(-\d+)?$/', $entry)) {
            continue;
        }
        $path = $runsDir . '/' . $entry;
        $meta = elv_audit_json($path . '/meta.json') ?? [];
        $findings = elv_audit_json($path . '/findings.json');
        $score = isset($findings['summary']['score'])
            ? (int)$findings['summary']['score']
            : (isset($meta['summary']['score']) ? (int)$meta['summary']['score'] : null);
        $state = (string)($meta['state'] ?? '');
        $metaTime = is_file($path . '/meta.json') ? (int)@filemtime($path . '/meta.json') : 0;
        $heartbeat = isset($meta['heartbeat']) ? strtotime((string)$meta['heartbeat']) : false;
        if ($heartbeat === false) {
            $heartbeat = $metaTime;
        }
        // FPM мог убить запрос: без heartbeat дольше 15 минут прогон
        // считается прерванным, а не бесконечно «выполняется».
        if ($state === 'running' && $heartbeat > 0 && $heartbeat < time() - 900) {
            $state = 'stale';
        }
        // Размер каталога считается один раз и хранится в meta.json:
        // иначе каждая загрузка страницы обходила бы все прогоны.
        $size = isset($meta['size_bytes']) ? (int)$meta['size_bytes'] : elv_audit_dirsize($path);
        if ($meta !== [] && !isset($meta['size_bytes']) && $state !== 'running') {
            // Первый показ старого прогона: запоминаем размер, чтобы не считать
            // его на каждой загрузке. Во время сборки файл ещё растёт — не пишем.
            $meta['size_bytes'] = $size;
            elv_audit_write_json($path . '/meta.json', $meta);
            if ($metaTime > 0) {
                // Иначе запись сбросит mtime, и «зависший» прогон снова
                // станет «выполняется» ещё на два часа.
                @touch($path . '/meta.json', $metaTime);
            }
        }
        $runs[] = [
            'name' => $entry,
            'path' => $path,
            'meta' => $meta,
            'state' => $state,
            'score' => $score,
            'has_report' => is_file($path . '/report.html'),
            'has_json' => is_file($path . '/findings.json'),
            'has_archive' => is_file($path . '/bitrix-snapshot.tar.gz'),
            'has_payload' => is_dir($path . '/bitrix-snapshot'),
            'size' => $size,
            'time' => (int)@filemtime($path),
        ];
    }
    usort($runs, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    return array_slice($runs, 0, ELV_AUDIT_MAX_RUNS);
}

/** Распакованный снимок кладём рядом с архивом, отчёт копируем наверх. */
function elv_audit_finalize_snapshot(string $runPath): void
{
    $staging = glob($runPath . '/.bitrix-snapshot-*', GLOB_ONLYDIR) ?: [];
    $payload = $runPath . '/bitrix-snapshot';
    foreach ($staging as $dir) {
        if (is_dir($dir . '/bitrix-snapshot') && !is_dir($payload)) {
            @rename($dir . '/bitrix-snapshot', $payload);
        }
        elv_audit_rmtree($dir);
    }
    foreach (['report.html' => 'report.html', 'findings.json' => 'data/findings.json'] as $to => $from) {
        if (is_file($payload . '/' . $from)) {
            @copy($payload . '/' . $from, $runPath . '/' . $to);
        }
    }
}

/** Отчёт по снимку; при необходимости снимок распаковывается из архива. */
function elv_audit_prepare_report(string $runPath): string
{
    $payload = $runPath . '/bitrix-snapshot';
    if (!is_dir($payload)) {
        $archive = $runPath . '/bitrix-snapshot.tar.gz';
        if (!is_file($archive)) {
            throw new RuntimeException('В прогоне нет ни распакованного снимка, ни архива.');
        }
        echo "Распаковываю архив снимка...\n";
        @flush();
        $phar = new PharData($archive);
        $phar->extractTo($runPath, null, true);
    }
    if (!is_file($payload . '/manifest.json')) {
        throw new RuntimeException('В снимке нет manifest.json — это не снимок Elv Kit.');
    }
    return $payload;
}

// Только функции для дымового теста: без запуска страницы и без выхода.
if (defined('ELV_AUDIT_LIB_ONLY')) {
    return;
}

// ---------------------------------------------------------------------------
// Окружение: корень сайта, инструменты, папка результатов
// ---------------------------------------------------------------------------

if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><p>Нужен PHP 8.0 или новее. Сейчас: ' . PHP_VERSION . '.</p>';
    exit;
}

$siteRoot = '';
foreach ([(string)($_SERVER['DOCUMENT_ROOT'] ?? ''), __DIR__] as $candidate) {
    if ($candidate === '') {
        continue;
    }
    $real = realpath($candidate);
    if ($real !== false && is_dir($real . DIRECTORY_SEPARATOR . 'bitrix')) {
        $siteRoot = elv_audit_norm($real);
        break;
    }
}
if ($siteRoot === '') {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><p>Рядом нет папки bitrix/. Положите elv-audit.php в корень сайта, рядом с index.php.</p>';
    exit;
}

$toolsDir = '';
$toolCandidates = [];
if (ELV_AUDIT_TOOLS_DIR !== '') {
    $toolCandidates[] = ELV_AUDIT_TOOLS_DIR;
}
$toolCandidates[] = $siteRoot . '/elv-audit/tools';
$toolCandidates[] = $siteRoot . '/tools/bitrix';
$toolCandidates[] = elv_audit_norm(dirname($siteRoot)) . '/elv-audit/tools';
$toolCandidates[] = elv_audit_norm(dirname($siteRoot)) . '/tools/bitrix';
$toolCandidates[] = __DIR__ . '/elv-audit/tools';
$requiredTools = [
    'make-snapshot.php',
    'make-report.php',
    'check-external.php',
    'check-server.php',
    'export-meta.php',
    'export-runtime.php',
    'report/providers.php',
];
$toolsMissing = [];
foreach ($toolCandidates as $candidate) {
    $candidate = elv_audit_norm($candidate);
    if (!is_file($candidate . '/make-snapshot.php')) {
        continue;
    }
    $missing = [];
    foreach ($requiredTools as $required) {
        if (!is_file($candidate . '/' . $required)) {
            $missing[] = $required;
        }
    }
    if (is_dir($candidate . '/report') && (glob($candidate . '/report/checks-*.php') ?: []) === []) {
        $missing[] = 'report/checks-*.php';
    }
    if ($missing === []) {
        $toolsDir = $candidate;
        $toolsMissing = [];
        break;
    }
    if ($toolsMissing === []) {
        $toolsMissing = $missing;
    }
}

if ($toolsDir !== '') {
    // Канонизация URL и проверка готового external.json живут в check-external.php.
    require_once $toolsDir . '/check-external.php';
}

$dataDir = '';
$dataCandidates = [];
if (ELV_AUDIT_DATA_DIR !== '') {
    $dataCandidates[] = ELV_AUDIT_DATA_DIR;
}
$dataCandidates[] = elv_audit_norm(dirname($siteRoot)) . '/elv-audit-data';
$dataCandidates[] = rtrim(sys_get_temp_dir(), '/\\') . '/elv-audit-data';
foreach ($dataCandidates as $candidate) {
    $candidate = elv_audit_norm($candidate);
    if (!is_dir($candidate)) {
        // 0700: на shared-хостинге сосед не должен читать архив с кодом сайта.
        @mkdir($candidate, 0700, true);
    }
    if (is_dir($candidate) && is_writable($candidate)) {
        $dataDir = $candidate;
        break;
    }
}
if ($dataDir !== '') {
    @chmod($dataDir, 0700);
    // Для Apache: прямой доступ к архивам и отчётам закрыт, даже если папка
    // окажется внутри DOCUMENT_ROOT. На nginx файл безвреден.
    $deny = $dataDir . '/.htaccess';
    if (!is_file($deny)) {
        @file_put_contents($deny, "Require all denied\nDeny from all\n");
    }
}
$runsDir = $dataDir !== '' ? $dataDir . '/runs' : '';
if ($runsDir !== '') {
    @mkdir($runsDir, 0700, true);
}

// ---------------------------------------------------------------------------
// Сессия и доступ
// ---------------------------------------------------------------------------

if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.use_strict_mode', '1');
    @session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    @session_name('elv_audit');
    @session_start();
}

// Плейсхолдер собран из двух частей: массовая замена CHANGE_ME по файлу
// не должна задевать саму проверку, иначе заданный ключ считается дефолтным.
$authConfigured = ELV_AUDIT_KEY !== 'CHANGE' . '_ME' && strlen(ELV_AUDIT_KEY) >= 12;
$error = '';
$self = (string)($_SERVER['SCRIPT_NAME'] ?? '/elv-audit.php');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Простой сессии: два часа без запросов — снова вход. Раньше
// $_SESSION['elv_audit_seen'] писался, но не проверялся.
$logged = !empty($_SESSION['elv_audit_ok']);
if ($logged) {
    $seen = (int)($_SESSION['elv_audit_seen'] ?? 0);
    if ($seen > 0 && $seen < time() - 7200) {
        $_SESSION = [];
        @session_destroy();
        $logged = false;
        $error = 'Сессия закрыта после двух часов простоя.';
    } else {
        $_SESSION['elv_audit_seen'] = time();
    }
}

// Токен формы: нужен и для входа, и для действий после него.
if (empty($_SESSION['elv_audit_csrf'])) {
    $_SESSION['elv_audit_csrf'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['elv_audit_csrf'];

$authFile = $dataDir !== '' ? $dataDir . '/auth.json' : '';
$authState = $authFile !== '' ? elv_audit_auth_read($authFile) : [];
$ipKey = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));

if ($authConfigured && $method === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $entry = is_array($authState[$ipKey] ?? null) ? $authState[$ipKey] : ['fails' => 0, 'until' => 0];
    $lockUntil = (int)($entry['until'] ?? 0);
    $postToken = (string)($_POST['token'] ?? '');
    if ($lockUntil > time()) {
        $error = 'Слишком много попыток. Попробуйте через ' . (int)ceil(($lockUntil - time()) / 60) . ' мин.';
    } elseif (!hash_equals($csrf, $postToken)) {
        $error = 'Страница устарела. Обновите её и повторите.';
    } elseif (hash_equals(ELV_AUDIT_KEY, (string)($_POST['key'] ?? ''))) {
        unset($authState[$ipKey]);
        if ($authFile !== '') {
            elv_audit_auth_write($authFile, $authState);
        }
        @session_regenerate_id(true);
        $_SESSION['elv_audit_ok'] = true;
        $_SESSION['elv_audit_csrf'] = bin2hex(random_bytes(16));
        $_SESSION['elv_audit_seen'] = time();
        header('Location: ' . $self);
        exit;
    } else {
        $entry['fails'] = (int)($entry['fails'] ?? 0) + 1;
        if ($entry['fails'] >= 5) {
            $entry['until'] = time() + 300;
            $entry['fails'] = 0;
            $error = 'Пять неудачных попыток. Вход закрыт на 5 минут.';
        } else {
            $error = 'Неверный ключ.';
        }
        $authState[$ipKey] = $entry;
        if ($authFile !== '') {
            elv_audit_auth_write($authFile, $authState);
        }
    }
}

$getDo = (string)($_GET['do'] ?? '');

if ($logged && $getDo === 'logout') {
    $_SESSION = [];
    @session_destroy();
    header('Location: ' . $self);
    exit;
}

// ---------------------------------------------------------------------------
// Скачивание файлов прогона (только после входа)
// ---------------------------------------------------------------------------

if ($logged && $getDo === 'download') {
    $run = (string)($_GET['run'] ?? '');
    $file = (string)($_GET['file'] ?? '');
    $allowed = ['bitrix-snapshot.tar.gz', 'report.html', 'findings.json'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(-\d+)?$/', $run)) {
        http_response_code(404);
        exit('Неизвестный прогон.');
    }
    $filePath = $runsDir . '/' . $run . '/' . $file;
    if (!in_array($file, $allowed, true) || !is_file($filePath)) {
        http_response_code(404);
        exit('Файла нет.');
    }
    $real = realpath($filePath);
    if ($real === false
        || !elv_audit_inside(elv_audit_norm($real), elv_audit_norm($runsDir))
        || !elv_audit_direct_child($filePath, $runsDir . '/' . $run)) {
        http_response_code(404);
        exit('Файла нет.');
    }
    $types = [
        'bitrix-snapshot.tar.gz' => 'application/gzip',
        'report.html' => 'text/html; charset=utf-8',
        'findings.json' => 'application/json; charset=utf-8',
    ];
    header('Content-Type: ' . $types[$file]);
    header('Content-Length: ' . filesize($real));
    header('Content-Disposition: ' . ($file === 'report.html' ? 'inline' : 'attachment') . '; filename="' . $file . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if ($file === 'report.html') {
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'");
    }
    $handle = fopen($real, 'rb');
    if ($handle !== false) {
        // Сессия больше не нужна: не держим её на время передачи большого архива.
        @session_write_close();
        @set_time_limit(0);
        while (!feof($handle)) {
            echo fread($handle, 262144);
            @flush();
        }
        fclose($handle);
    }
    exit;
}

// ---------------------------------------------------------------------------
// Удаление прогона
// ---------------------------------------------------------------------------

if ($logged && $method === 'POST' && ($_POST['do'] ?? '') === 'delete') {
    $runName = (string)($_POST['run'] ?? '');
    if (!hash_equals($csrf, (string)($_POST['token'] ?? ''))) {
        $error = 'Страница устарела. Обновите её и повторите.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(-\d+)?$/', $runName)) {
        $error = 'Неизвестный прогон.';
    } else {
        $runPath = $runsDir . '/' . $runName;
        if (elv_audit_direct_child($runPath, $runsDir) && is_dir($runPath)) {
            elv_audit_rmtree($runPath);
        }
        header('Location: ' . $self);
        exit;
    }
}

// ---------------------------------------------------------------------------
// Проверка запроса на снимок или отчёт (до вывода страницы)
// ---------------------------------------------------------------------------

$action = null;
$postDo = (string)($_POST['do'] ?? '');
if ($logged && $method === 'POST' && in_array($postDo, ['snapshot', 'report'], true)) {
    if (!hash_equals($csrf, (string)($_POST['token'] ?? ''))) {
        $error = 'Страница устарела. Обновите её и повторите.';
    } elseif ($toolsDir === '') {
        $error = $toolsMissing !== []
            ? 'В elv-audit/tools/ не хватает файлов: ' . implode(', ', $toolsMissing) . '.'
            : 'Не найдены инструменты. Скопируйте каталог tools/bitrix в elv-audit/tools/.';
    } elseif ($runsDir === '' || !is_dir($runsDir) || !is_writable($runsDir)) {
        $error = 'Папка результатов недоступна для записи.';
    } else {
        $action = ['kind' => $postDo, 'run' => (string)($_POST['run'] ?? '')];
        if ($postDo === 'snapshot') {
            // Внешний контур: только готовый файл или URL из белого списка,
            // произвольный URL из формы отклоняется (SSRF).
            $external = elv_audit_external_choice(
                (string)($_POST['external_source'] ?? ''),
                ELV_AUDIT_EXTERNAL_URLS,
                $dataDir
            );
            if (empty($external['ok'])) {
                $action = null;
                $error = (string)$external['error'];
            } else {
                $action['external'] = $external;
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Разметка: общая оболочка
// ---------------------------------------------------------------------------

function elv_audit_css(): string
{
    return <<<'CSS'
:root{--ink:#16181d;--muted:#5b6472;--line:#dde2ea;--bg:#f4f6f9;--card:#fff;--acc:#1f6feb;--ok:#1a7f37;--warn:#9a6700;--bad:#b42318}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 -apple-system,"Segoe UI",Roboto,Arial,sans-serif}
main{max-width:960px;margin:0 auto;padding:28px 18px 60px}
h1{font-size:22px;margin:0 0 4px}
h2{font-size:17px;margin:26px 0 10px}
p{margin:8px 0}
a{color:var(--acc)}
.muted{color:var(--muted);font-size:13px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin:14px 0}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:720px){.grid{grid-template-columns:1fr}}
button,.btn{display:inline-block;border:1px solid transparent;border-radius:8px;background:var(--acc);color:#fff;font:inherit;font-weight:600;padding:10px 18px;cursor:pointer;text-decoration:none}
button.ghost,.btn.ghost{background:#fff;color:var(--acc);border-color:#b9cdf0}
button.small{padding:5px 10px;font-size:13px;font-weight:500}
label{display:flex;gap:8px;align-items:flex-start;margin:6px 0;font-size:14px}
label input{margin-top:3px}
input[type=password],select{font:inherit;padding:9px 11px;border:1px solid var(--line);border-radius:8px;background:#fff;width:100%}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
pre{background:#0f1420;color:#dbe4f3;border-radius:10px;padding:14px;overflow:auto;font:13px/1.45 ui-monospace,Consolas,"Courier New",monospace;white-space:pre-wrap;word-break:break-word}
pre .err{color:#ffb4ab}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--muted);font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
tr:last-child td{border-bottom:0}
.badge{display:inline-block;border-radius:6px;padding:2px 8px;font-size:12px;font-weight:700}
.badge.ok{background:#e7f6ec;color:var(--ok)}
.badge.warn{background:#fff4d6;color:var(--warn)}
.badge.bad{background:#fde8e6;color:var(--bad)}
.badge.skip{background:#eef1f6;color:var(--muted)}
.alert{border-radius:8px;padding:10px 14px;margin:10px 0;font-size:14px}
.alert.bad{background:#fde8e6;color:#7a1a13;border:1px solid #f3c2bd}
.alert.ok{background:#e7f6ec;color:#14532d;border:1px solid #bfe3c9}
code{background:#eef1f6;border-radius:4px;padding:1px 5px;font:13px ui-monospace,Consolas,monospace}
details{margin:10px 0}
summary{cursor:pointer;color:var(--acc);font-size:14px}
CSS;
}

function elv_audit_head(string $title, bool $stream = false): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    if ($stream) {
        header('X-Accel-Buffering: no');
        @ini_set('zlib.output_compression', '0');
    }
    echo '<!doctype html>', "\n", '<html lang="ru">', "\n", '<head>', "\n",
        '<meta charset="utf-8">', "\n",
        '<meta name="viewport" content="width=device-width, initial-scale=1">', "\n",
        '<meta name="robots" content="noindex, nofollow">', "\n",
        '<title>', elv_audit_h($title), '</title>', "\n",
        '<style>', elv_audit_css(), '</style>', "\n",
        '</head>', "\n", '<body>', "\n", '<main>', "\n";
}

function elv_audit_foot(): void
{
    echo '</main>', "\n", '</body>', "\n", '</html>', "\n";
}

// ---------------------------------------------------------------------------
// Выполнение снимка или отчёта — с живым журналом
// ---------------------------------------------------------------------------

// Один прогон за раз: два параллельных снимка забьют диск и нагружают БД.
// flock снимается сам, даже если FPM убьёт запрос.
if ($action !== null) {
    $lockHandle = $dataDir !== '' ? @fopen($dataDir . '/run.lock', 'c') : false;
    if ($lockHandle !== false && !@flock($lockHandle, LOCK_EX | LOCK_NB)) {
        $action = null;
        $error = 'Уже выполняется другой прогон. Дождитесь его окончания и обновите страницу.';
    }
}

if ($action !== null) {
    $kind = $action['kind'];
    @set_time_limit(0);
    $memoryLimit = getenv('ELV_AUDIT_MEMORY_LIMIT');
    if (!is_string($memoryLimit) || trim($memoryLimit) === '') {
        $memoryLimit = '512M';
    }
    @ini_set('memory_limit', trim($memoryLimit));
    ignore_user_abort(true);
    @session_write_close();

    if ($kind === 'snapshot') {
        $stamp = date('Y-m-d_H-i-s');
        $runPath = $runsDir . '/' . $stamp;
        $suffix = 2;
        while (is_dir($runPath)) {
            $runPath = $runsDir . '/' . $stamp . '-' . $suffix++;
        }
        @mkdir($runPath, 0700, true);
        $meta = [
            'kind' => 'snapshot',
            'state' => 'running',
            'started' => date('c'),
            'docroot' => $siteRoot,
            'php' => PHP_VERSION,
            'php_cli' => elv_audit_php_cli(),
            'flags' => [],
        ];
        // Флаги пишем в meta.json до запуска: после прогона файл перечитывается.
        foreach ([
            'skip_db' => '--skip-db',
            'skip_meta' => '--skip-meta',
            'skip_runtime' => '--skip-runtime',
            'no_report' => '--no-report',
        ] as $field => $flag) {
            if (!empty($_POST[$field])) {
                $meta['flags'][] = $flag;
            }
        }
        if (!empty($action['external']['url'])) {
            $meta['external'] = ['source' => 'url', 'url' => (string)$action['external']['url']];
        } elseif (!empty($action['external']['file'])) {
            $meta['external'] = ['source' => 'file', 'file' => basename((string)$action['external']['file'])];
        }
    } else {
        $runName = $action['run'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(-\d+)?$/', $runName)
            || !elv_audit_direct_child($runsDir . '/' . $runName, $runsDir)) {
            $action = null;
            $error = 'Выбранный прогон не найден.';
            $kind = '';
        } else {
            $runPath = $runsDir . '/' . $runName;
            $meta = elv_audit_json($runPath . '/meta.json') ?? [];
            $meta['kind'] = $meta['kind'] ?? 'snapshot';
            $meta['state'] = 'running';
            $meta['report_started'] = date('c');
        }
    }

    if ($action !== null) {
        elv_audit_write_json($runPath . '/meta.json', $meta);
        elv_audit_register_shutdown($runPath);
        $runName = basename($runPath);

        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        elv_audit_head(($kind === 'snapshot' ? 'Снимок' : 'Отчёт') . ' — Elv Kit', true);
        echo '<h1>', $kind === 'snapshot' ? 'Снимок сайта' : 'Отчёт по снимку', '</h1>',
            '<p class="muted">Сайт <code>', elv_audit_h($siteRoot), '</code> · прогон <code>', elv_audit_h($runName), '</code></p>',
            '<pre id="log">';
        @flush();

        $exitCode = 1;
        $runner = null;
        $webPhpFile = null;
        try {
            if ($kind === 'snapshot') {
                $args = [
                    '--docroot=' . $siteRoot,
                    '--out=' . $runPath . '/bitrix-snapshot.tar.gz',
                    '--keep',
                    // Сама страница с ключом и её инструменты в снимок не попадают.
                    '--exclude=' . __FILE__,
                    '--exclude=' . $toolsDir,
                ];
                // Если инструменты лежат в elv-audit/tools, убираем и пустую папку.
                $toolsParent = dirname($toolsDir);
                if (basename($toolsParent) === 'elv-audit') {
                    $args[] = '--exclude=' . $toolsParent;
                }
                // Папка результатов может оказаться внутри DOCUMENT_ROOT — тогда
                // прошлые прогоны в снимок не попадают.
                if ($dataDir !== '' && elv_audit_inside(elv_audit_real($dataDir), $siteRoot)) {
                    $args[] = '--exclude=' . $dataDir;
                }
                foreach ([
                    'skip_db' => '--skip-db',
                    'skip_meta' => '--skip-meta',
                    'skip_runtime' => '--skip-runtime',
                    'no_report' => '--no-report',
                ] as $field => $flag) {
                    if (!empty($_POST[$field])) {
                        // В meta.json флаги уже записаны до запуска — второй раз не добавляем.
                        $args[] = $flag;
                    }
                }
                // Внешний контур: разрешённый URL (белый список) или готовый
                // external.json из папки результатов (проверен выше).
                if (!empty($action['external']['url'])) {
                    $args[] = '--url=' . (string)$action['external']['url'];
                } elseif (!empty($action['external']['file'])) {
                    $args[] = '--external-file=' . (string)$action['external']['file'];
                }
                // Веб-настройки PHP (SAPI, OPcache, display_errors, сессии)
                // собираем здесь, в веб-процессе: CLI-сборщик их не видит.
                if (empty($_POST['skip_runtime'])) {
                    $runtimeLib = $toolsDir . '/export-runtime.php';
                    if (is_file($runtimeLib)) {
                        require_once $runtimeLib;
                        if (function_exists('elv_runtime_php_process')) {
                            $phpFacts = elv_runtime_php_process();
                            if (!empty($phpFacts['is_web'])) {
                                $path = $runPath . '/.web-php.json';
                                $encoded = json_encode(
                                    $phpFacts,
                                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                                );
                                if ($encoded !== false && @file_put_contents($path, $encoded) !== false) {
                                    $webPhpFile = $path;
                                    $args[] = '--web-php=' . $path;
                                }
                            }
                        }
                    }
                }
                $exitCode = elv_audit_run_tool($toolsDir . '/make-snapshot.php', $args, $toolsDir, $runner);
                if ($webPhpFile !== null) {
                    @unlink($webPhpFile);
                    $webPhpFile = null;
                }
                if ($exitCode === 0) {
                    elv_audit_finalize_snapshot($runPath);
                }
            } else {
                $payload = elv_audit_prepare_report($runPath);
                $exitCode = elv_audit_run_tool(
                    $toolsDir . '/make-report.php',
                    ['--snapshot=' . $payload],
                    $toolsDir,
                    $runner
                );
                foreach (['report.html' => 'report.html', 'findings.json' => 'data/findings.json'] as $to => $from) {
                    if (is_file($payload . '/' . $from)) {
                        @copy($payload . '/' . $from, $runPath . '/' . $to);
                    }
                }
            }
        } catch (Throwable $e) {
            echo '<span class="err">', elv_audit_h($e->getMessage()), "</span>\n";
            $exitCode = 1;
        }
        if ($webPhpFile !== null) {
            @unlink($webPhpFile);
        }

        echo '</pre>';

        $meta = elv_audit_json($runPath . '/meta.json') ?? $meta;
        $findings = elv_audit_json($runPath . '/findings.json');
        if ($runner !== null) {
            $meta['runner'] = $runner;
        }
        $meta['state'] = $exitCode === 0 ? 'done' : 'failed';
        $meta['code'] = $exitCode;
        $meta['finished'] = date('c');
        if (isset($findings['summary'])) {
            $meta['summary'] = $findings['summary'];
        }
        $meta['size_bytes'] = elv_audit_dirsize($runPath);
        elv_audit_write_json($runPath . '/meta.json', $meta);

        $download = $self . '?do=download&run=' . rawurlencode($runName) . '&file=';
        $sum = $meta['summary'] ?? null;
        echo '<div class="card">';
        if ($exitCode === 0) {
            echo '<div class="alert ok">Готово.';
            if (is_array($sum)) {
                echo ' Оценка <strong>', (int)$sum['score'], '/100</strong> (критично ',
                    (int)$sum['critical'], ', внимание ', (int)$sum['warning'], ', к сведению ', (int)$sum['info'],
                    '; проверок ', (int)$sum['checks'], ', в норме ', (int)$sum['checks_ok'], ').';
            }
            echo '</div>';
        } else {
            echo '<div class="alert bad">Инструмент завершился с кодом ', (int)$exitCode,
                '. Журнал выше, частичные файлы остались в папке прогона.</div>';
        }
        echo '<div class="row">';
        if (is_file($runPath . '/report.html')) {
            echo '<a class="btn" target="_blank" rel="noopener" href="', elv_audit_h($download . 'report.html'), '">Открыть report.html</a>';
        }
        if (is_file($runPath . '/findings.json')) {
            echo '<a class="btn ghost" href="', elv_audit_h($download . 'findings.json'), '">findings.json</a>';
        }
        if (is_file($runPath . '/bitrix-snapshot.tar.gz')) {
            echo '<a class="btn ghost" href="', elv_audit_h($download . 'bitrix-snapshot.tar.gz'), '">Архив снимка</a>';
        }
        echo '</div><p class="muted">Папка прогона: <code>', elv_audit_h($runPath), '</code></p></div>';

        echo '<p><a class="btn ghost" href="', elv_audit_h($self), '">Вернуться к списку</a></p>';
        elv_audit_foot();
        exit;
    }
}

// ---------------------------------------------------------------------------
// Основная страница
// ---------------------------------------------------------------------------

$runs = $logged ? elv_audit_runs($runsDir) : [];
$totalSize = 0;
foreach ($runs as $run) {
    $totalSize += $run['size'];
}
$phpCli = $logged ? elv_audit_php_cli() : null;
$externalAllowed = $logged ? elv_audit_external_allowed_list(ELV_AUDIT_EXTERNAL_URLS) : [];
$externalFile = $logged ? elv_audit_external_file($dataDir) : '';
$externalFileState = $externalFile !== '' && is_file($externalFile)
    ? elv_audit_external_file_state($externalFile)
    : null;
$defaultExternalSource = '';
if ($externalFileState !== null && !empty($externalFileState['ok'])) {
    $defaultExternalSource = 'file';
} elseif ($externalAllowed !== []) {
    $defaultExternalSource = 'url:' . $externalAllowed[0];
}

elv_audit_head('Снимок и отчёт — Elv Kit');
?>
<h1>Снимок и отчёт по сайту</h1>
<p class="muted">1С-Битрикс · корень сайта <code><?= $logged ? elv_audit_h($siteRoot) : 'скрыт до входа' ?></code></p>

<?php if (!$authConfigured): ?>
    <div class="card">
        <h2 style="margin-top:0">Страница закрыта до настройки ключа</h2>
        <p>Откройте <code>elv-audit.php</code> на сервере и замените в начале файла строку:</p>
        <pre>const ELV_AUDIT_KEY = 'CHANGE_ME';</pre>
        <p>на свой ключ — не короче 12 символов, например:</p>
        <pre>const ELV_AUDIT_KEY = '<?= elv_audit_h(bin2hex(random_bytes(16))) ?>';</pre>
        <p class="muted">Пока ключ не задан, страница ничего не показывает и ничего не запускает. Ключ хранится только в файле и на сервер не уходит.</p>
    </div>
<?php elseif (!$logged): ?>
    <div class="card" style="max-width:520px">
        <h2 style="margin-top:0">Вход</h2>
        <?php if ($error !== ''): ?><div class="alert bad"><?= elv_audit_h($error) ?></div><?php endif; ?>
        <form method="post">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="token" value="<?= elv_audit_h($csrf) ?>">
            <p><input type="password" name="key" placeholder="Ключ доступа" autofocus autocomplete="current-password"></p>
            <button type="submit">Войти</button>
        </form>
    </div>
<?php else: ?>
    <?php if ($error !== ''): ?><div class="alert bad"><?= elv_audit_h($error) ?></div><?php endif; ?>

    <div class="row" style="justify-content:space-between">
        <span class="muted">PHP <?= elv_audit_h(PHP_VERSION) ?> · <?= elv_audit_h(PHP_SAPI) ?> ·
            <?= $phpCli !== null ? 'CLI найден' : 'CLI не найден — запуск внутри страницы' ?></span>
        <a class="btn ghost small" href="<?= elv_audit_h($self) ?>">Обновить</a>
    </div>

    <div class="grid">
        <div class="card">
            <h2 style="margin-top:0">1. Снимок</h2>
            <p class="muted">Код сайта, дерево файлов, проверка секретов, метаданные, схема БД и настроечный слой. В конце сразу собирается отчёт.</p>
            <form method="post">
                <input type="hidden" name="do" value="snapshot">
                <input type="hidden" name="token" value="<?= elv_audit_h($csrf) ?>">
                <details>
                    <summary>Если база или командная строка недоступны</summary>
                    <label><input type="checkbox" name="skip_db"> без схемы БД <span class="muted">— mysqldump не запускается</span></label>
                    <label><input type="checkbox" name="skip_meta"> без метаданных <span class="muted">— если ядро Битрикса не грузится</span></label>
                    <label><input type="checkbox" name="skip_runtime"> без настроечного слоя</label>
                    <label><input type="checkbox" name="no_report"> без отчёта <span class="muted">— собрать отдельно кнопкой 2</span></label>
                </details>
                <?php if ($externalFileState !== null || $externalAllowed !== []): ?>
                    <p><label for="external_source">Внешний контур</label>
                    <select id="external_source" name="external_source">
                        <option value="">не прикладывать</option>
                        <?php if ($externalFileState !== null && !empty($externalFileState['ok'])): ?>
                            <option value="file"<?= $defaultExternalSource === 'file' ? ' selected' : '' ?>>external.json из папки результатов (<?= elv_audit_h((string)($externalFileState['facts']['url'] ?? '')) ?>)</option>
                        <?php endif; ?>
                        <?php foreach ($externalAllowed as $allowedUrl): ?>
                            <option value="url:<?= elv_audit_h($allowedUrl) ?>"<?= $defaultExternalSource === 'url:' . $allowedUrl ? ' selected' : '' ?>>проверить по URL: <?= elv_audit_h($allowedUrl) ?></option>
                        <?php endforeach; ?>
                    </select></p>
                    <?php if ($externalFileState !== null && empty($externalFileState['ok'])): ?>
                        <p class="muted">Файл <code><?= elv_audit_h(ELV_AUDIT_EXTERNAL_FILE) ?></code> в папке результатов отклонён: <?= elv_audit_h((string)($externalFileState['error'] ?? 'ошибка')) ?></p>
                    <?php endif; ?>
                    <p class="muted">URL берётся только из белого списка <code>ELV_AUDIT_EXTERNAL_URLS</code> в <code>elv-audit.php</code>. Готовый файл кладут в папку результатов командой <code>check-external.php --url=… --out=…</code>.</p>
                <?php else: ?>
                    <p class="muted">Внешний контур не настроен: добавьте адрес в <code>ELV_AUDIT_EXTERNAL_URLS</code> или положите готовый <code><?= elv_audit_h(ELV_AUDIT_EXTERNAL_FILE) ?></code> в папку результатов.</p>
                <?php endif; ?>
                <p class="muted">Если в коде найдутся секреты, снимок не упакуется: сборка секретов из веба не отключается. На стенде — запустите <code>make-snapshot.php --no-secret-check</code> в CLI.</p>
                <p class="muted"><strong>Приватность:</strong> снимок содержит код сайта, DDL и настройки. Передавать его во внешние ИИ-сервисы можно только с согласия заказчика.</p>
                <p><button type="submit">Сделать снимок</button></p>
                <p class="muted">Большой сайт собирается минутами. Не закрывайте вкладку до конца журнала.</p>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-top:0">2. Отчёт</h2>
            <p class="muted">Читает готовый снимок и делает <code>report.html</code> и <code>findings.json</code>. К базе и серверу не обращается.</p>
            <?php if (!$runs): ?>
                <p class="muted">Пока нет ни одного прогона. Сначала сделайте снимок.</p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="do" value="report">
                    <input type="hidden" name="token" value="<?= elv_audit_h($csrf) ?>">
                    <p><select name="run">
                        <?php foreach ($runs as $i => $run): ?>
                            <option value="<?= elv_audit_h($run['name']) ?>"<?= $i === 0 ? ' selected' : '' ?>>
                                <?= elv_audit_h($run['name']) ?><?= $run['has_report'] ? ' — отчёт есть' : ' — без отчёта' ?>
                            </option>
                        <?php endforeach; ?>
                    </select></p>
                    <p><button type="submit">Собрать отчёт</button></p>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <h2>Прогоны <span class="muted">— <?= count($runs) ?>, всего <?= elv_audit_h(elv_audit_size($totalSize)) ?></span></h2>
    <div class="card" style="padding:6px 10px">
        <?php if (!$runs): ?>
            <p class="muted" style="padding:10px">Пока пусто.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Когда</th><th>Оценка</th><th>Файлы</th><th>Размер</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($runs as $run):
                    $score = $run['score'];
                    $badge = $score === null ? 'skip' : ($score >= 85 ? 'ok' : ($score >= 60 ? 'warn' : 'bad'));
                    $state = (string)($run['state'] ?? '');
                    $dl = $self . '?do=download&run=' . rawurlencode($run['name']) . '&file=';
                    ?>
                    <tr>
                        <td>
                            <strong><?= elv_audit_h($run['name']) ?></strong>
                            <?php if ($state === 'failed'): ?><br><span class="badge bad">ошибка</span><?php endif; ?>
                            <?php if ($state === 'running'): ?><br><span class="badge warn">выполняется</span><?php endif; ?>
                            <?php if ($state === 'stale'): ?><br><span class="badge warn">прерван</span><?php endif; ?>
                        </td>
                        <td><?= $score !== null ? '<span class="badge ' . $badge . '">' . $score . '/100</span>' : '<span class="muted">—</span>' ?></td>
                        <td>
                            <?php if ($run['has_report']): ?><a href="<?= elv_audit_h($dl . 'report.html') ?>" target="_blank" rel="noopener">отчёт</a><?php endif; ?>
                            <?php if ($run['has_json']): ?> · <a href="<?= elv_audit_h($dl . 'findings.json') ?>">json</a><?php endif; ?>
                            <?php if ($run['has_archive']): ?> · <a href="<?= elv_audit_h($dl . 'bitrix-snapshot.tar.gz') ?>">архив</a><?php endif; ?>
                            <?php if (!$run['has_report'] && $run['has_payload']): ?>
                                <form method="post" style="display:inline">
                                    <input type="hidden" name="do" value="report">
                                    <input type="hidden" name="token" value="<?= elv_audit_h($csrf) ?>">
                                    <input type="hidden" name="run" value="<?= elv_audit_h($run['name']) ?>">
                                    <button class="small ghost" type="submit">собрать отчёт</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td class="muted"><?= elv_audit_h(elv_audit_size($run['size'])) ?></td>
                        <td>
                            <form method="post" onsubmit="return confirm('Удалить прогон <?= elv_audit_h($run['name']) ?>?')">
                                <input type="hidden" name="do" value="delete">
                                <input type="hidden" name="token" value="<?= elv_audit_h($csrf) ?>">
                                <input type="hidden" name="run" value="<?= elv_audit_h($run['name']) ?>">
                                <button class="small ghost" type="submit">удалить</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card">
        <p style="margin:0"><strong>Где что лежит.</strong> Инструменты: <code><?= elv_audit_h($toolsDir !== '' ? $toolsDir : 'не найдены') ?></code>.
            Результаты: <code><?= elv_audit_h($dataDir !== '' ? $dataDir : 'нет папки для записи') ?></code>.
            <?= $dataDir !== '' && elv_audit_inside(elv_audit_real($dataDir), $siteRoot) ? 'Папка результатов внутри DOCUMENT_ROOT — файлы доступны по прямой ссылке, лучше вынести её наружу.' : 'Папка результатов вне DOCUMENT_ROOT, по прямой ссылке файлы не открываются.' ?></p>
        <p class="muted" style="margin:10px 0 0">Ключ задан в файле страницы. После работы удалите <code>elv-audit.php</code> и папку <code>elv-audit/</code> с сервера — снимок содержит код сайта. <a href="<?= elv_audit_h($self) ?>?do=logout">Выйти</a></p>
    </div>
<?php endif; ?>
<?php
elv_audit_foot();
