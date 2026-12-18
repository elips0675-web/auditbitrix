<?php

declare(strict_types=1);

/**
 * check-server.php — безопасный серверный сбор для отчёта (opt-in, только чтение).
 *
 * Запускается владельцем/администратором на сервере из CLI:
 *
 *   php check-server.php --docroot=/var/www/html --out=/tmp/server.json
 *       [--web-php=/tmp/web-php.json]
 *       [--db-host=...] [--db-port=3306] [--db-name=...] [--db-user=...]
 *       [--db-settings=/var/www/html/bitrix/.settings.php]
 *       [--backup-path=/var/backups ...] [--backup-max-age=7]
 *       [--restore-verified[=YYYY-MM-DD]]
 *
 * Что делает:
 *   - читает лимиты PHP CLI и (если передан --web-php) веб-процесса;
 *   - делает read-only SHOW GLOBAL STATUS и SHOW REPLICA STATUS в MySQL;
 *   - смотрит владельца/права/umask штатных каталогов сайта (stat, без чтения);
 *   - читает `crontab -l` и `/etc/cron.d` (расписание, без запуска задач) и
 *     проверяет свежесть журнала cron по mtime;
 *   - смотрит флаги PasswordAuthentication/PermitRootLogin в sshd_config и
 *     наличие ключей (glob/stat), не читая тела ключей и authorized_keys;
 *   - проверяет наличие свежих файлов бэкапов по --backup-path (stat, без
 *     чтения содержимого) и переносит отметку --restore-verified.
 *
 * Куда пишет: только в --out, и только вне DOCUMENT_ROOT (иначе код 3).
 * В JSON не попадают пароли, приватные ключи, тела бэкапов и значения
 * секретных настроек. Формат: elv-bitrix-server/1.
 *
 * Прямой веб-вызов получает 404.
 */

const ELV_SERVER_FORMAT = 'elv-bitrix-server/1';
const ELV_SERVER_MAX_JSON = 1048576;

/**
 * Нормализует путь для сравнения (прямые слэши, без хвостового слэша).
 */
function elv_server_norm_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    if ($path !== '/') {
        $path = rtrim($path, '/');
    }

    return $path;
}

/**
 * Лежит ли путь внутри каталога (с учётом реального пути существующего
 * родителя и регистра на Windows).
 */
function elv_server_path_inside(string $path, string $docroot): bool
{
    $docrootReal = realpath($docroot);
    if ($docrootReal === false) {
        return false;
    }
    $docrootNorm = elv_server_norm_path($docrootReal);
    $candidate = elv_server_norm_path($path);
    if (!preg_match('#^([A-Za-z]:)?/#', $candidate)) {
        $candidate = elv_server_norm_path(getcwd() . '/' . $candidate);
    }
    // Реальный путь существующего родителя (или ближайшего существующего предка).
    $probe = $candidate;
    $tail = [];
    while ($probe !== '' && $probe !== '/' && !file_exists($probe)) {
        $base = basename($probe);
        if ($base === '' || $base === '.' || $base === '..') {
            break;
        }
        $tail[] = $base;
        $probe = dirname($probe);
    }
    $realProbe = realpath($probe);
    if ($realProbe !== false) {
        $resolved = rtrim(elv_server_norm_path($realProbe), '/');
        foreach (array_reverse($tail) as $part) {
            $resolved .= '/' . $part;
        }
        $candidate = elv_server_norm_path($resolved);
    }
    $a = DIRECTORY_SEPARATOR === '\\' ? strtolower($candidate) : $candidate;
    $b = DIRECTORY_SEPARATOR === '\\' ? strtolower($docrootNorm) : $docrootNorm;
    if ($a === $b) {
        return true;
    }

    return str_starts_with($a, rtrim($b, '/') . '/');
}

/**
 * Убирает из строки расписания очевидные секреты (пароли/токены в аргументах).
 */
function elv_server_scrub_line(string $line): string
{
    $line = preg_replace('~://[^/@\s:]+:[^/@\s]+@~', '://***@', $line) ?? $line;
    $line = preg_replace(
        '~(?i)\b(password|passwd|pwd|secret|token|api[_-]?key|private[_-]?key|pass)\s*([=:])\s*("[^"]*"|\'[^\']*\'|\S+)~u',
        '$1$2***',
        $line
    ) ?? $line;
    $line = preg_replace(
        '~(?i)(--(?:password|passwd|token|secret|api-key|private-key)(?:=|\s+))("[^"]*"|\'[^\']*\'|\S+)~u',
        '$1***',
        $line
    ) ?? $line;

    return mb_substr($line, 0, 512);
}

/**
 * Запуск короткой read-only команды без shell.
 *
 * @param list<string> $command
 * @return array{code:int,stdout:string,stderr:string}
 */
function elv_server_run(array $command): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'не удалось запустить команду'];
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return ['code' => (int)$code, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** Пять ключевых лимитов PHP (только значения, без путей и секретов). */
function elv_server_php_limits(): array
{
    $out = [];
    foreach (['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_input_vars'] as $key) {
        $out[$key] = (string)ini_get($key);
    }

    return $out;
}

/**
 * Раздел PHP текущего (CLI) процесса: SAPI, версия, лимиты, OPcache, display_errors.
 */
function elv_server_php_cli(): array
{
    $opcacheEnabled = null;
    if (function_exists('opcache_get_status')) {
        $status = @opcache_get_status(false);
        $opcacheEnabled = is_array($status)
            ? !empty($status['opcache_enabled'])
            : filter_var((string)ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    } elseif (extension_loaded('Zend OPcache')) {
        $opcacheEnabled = filter_var((string)ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    }

    return [
        'sapi' => (string)PHP_SAPI,
        'version' => PHP_VERSION,
        'limits' => elv_server_php_limits(),
        'opcache' => $opcacheEnabled,
        'display_errors' => (string)ini_get('display_errors'),
    ];
}

/**
 * Раздел веб-процесса из --web-php (JSON elv-audit.php / export-runtime.php).
 * Берутся только белые поля: без путей сессий и значений секретов.
 *
 * @return array{ok:bool,data:?array,error:string}
 */
function elv_server_php_web(?string $file): array
{
    if ($file === null || trim($file) === '') {
        return ['ok' => false, 'data' => null, 'error' => '--web-php не передан'];
    }
    if (!is_file($file) || !is_readable($file)) {
        return ['ok' => false, 'data' => null, 'error' => 'файл --web-php не найден или не читается'];
    }
    $size = @filesize($file);
    if (is_int($size) && $size > ELV_SERVER_MAX_JSON) {
        return ['ok' => false, 'data' => null, 'error' => 'файл --web-php слишком большой'];
    }
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return ['ok' => false, 'data' => null, 'error' => 'файл --web-php пуст'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'data' => null, 'error' => 'файл --web-php — не JSON'];
    }
    $sapi = isset($data['sapi']) && is_scalar($data['sapi']) ? (string)$data['sapi'] : '';
    // Некоторые обёртки кладут php в ключ php.
    if ($sapi === '' && isset($data['php']) && is_array($data['php'])) {
        $data = $data['php'];
        $sapi = isset($data['sapi']) && is_scalar($data['sapi']) ? (string)$data['sapi'] : '';
    }
    $isWeb = !empty($data['is_web']) || ($sapi !== '' && !in_array($sapi, ['cli', 'phpdbg'], true));
    if (!$isWeb || $sapi === '') {
        return ['ok' => false, 'data' => null, 'error' => 'в --web-php нет данных веб-процесса'];
    }
    $limits = [];
    if (is_array($data['limits'] ?? null)) {
        foreach (['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_input_vars'] as $key) {
            if (isset($data['limits'][$key]) && is_scalar($data['limits'][$key])) {
                $limits[$key] = mb_substr((string)$data['limits'][$key], 0, 64);
            }
        }
    }
    $opcache = null;
    if (is_array($data['opcache'] ?? null)) {
        $opcache = !empty($data['opcache']['available']) && !empty($data['opcache']['enabled']);
    }
    $displayErrors = isset($data['display_errors']) && is_scalar($data['display_errors'])
        ? (string)$data['display_errors']
        : null;

    return [
        'ok' => true,
        'data' => [
            'sapi' => mb_substr($sapi, 0, 64),
            'version' => isset($data['version']) && is_scalar($data['version']) ? (string)$data['version'] : '',
            'limits' => $limits,
            'opcache' => $opcache,
            'display_errors' => $displayErrors,
        ],
        'error' => '',
    ];
}

/**
 * Соединение из bitrix/.settings.php в память (без вывода и без записи).
 *
 * Файл подключается через include: его PHP-код выполняется локально на сервере
 * владельца (как это делает сам Битрикс), но результат в JSON/вывод не попадает.
 *
 * @return array{host:string,port:int,name:string,user:string,password:string}|null
 */
function elv_server_settings_connection(string $file): ?array
{
    if (!is_file($file) || !is_readable($file)) {
        return null;
    }
    $settings = null;
    ob_start();
    try {
        $settings = include $file;
    } catch (Throwable) {
        $settings = null;
    } finally {
        ob_end_clean();
    }
    if (!is_array($settings)) {
        return null;
    }
    $conn = $settings['connections']['value']['default'] ?? null;
    if (!is_array($conn) || empty($conn['database']) || empty($conn['login'])) {
        return null;
    }

    return [
        'host' => (string)($conn['host'] ?? 'localhost'),
        'port' => isset($conn['port']) && is_numeric($conn['port']) ? (int)$conn['port'] : 3306,
        'name' => (string)$conn['database'],
        'user' => (string)$conn['login'],
        'password' => (string)($conn['password'] ?? ''),
    ];
}

/**
 * Убирает из текста ошибки возможные креды (на всякий случай).
 */
function elv_server_safe_error(string $error, array $secrets = []): string
{
    foreach ($secrets as $secret) {
        if (is_string($secret) && $secret !== '') {
            $error = str_replace($secret, '***', $error);
        }
    }
    $error = preg_replace('~://[^/@\s:]+:[^/@\s]+@~', '://***@', $error) ?? $error;

    return mb_substr(trim($error), 0, 240);
}

/**
 * Read-only MySQL: SHOW GLOBAL STATUS и SHOW REPLICA STATUS.
 *
 * @param array{host:string,port:int,name:string,user:string,password:string}|null $creds
 * @return array{status:array<string,mixed>,replica:array<string,mixed>}
 */
function elv_server_mysql(?array $creds): array
{
    $status = [
        'ok' => false,
        'error' => '',
        'uptime_seconds' => null,
        'questions' => null,
        'slow_queries' => null,
        'threads_connected' => null,
        'threads_running' => null,
        'connections' => null,
        'aborted_connects' => null,
    ];
    $replica = ['ok' => false, 'error' => '', 'configured' => false, 'rows' => 0, 'lag_seconds' => null, 'io_running' => null, 'sql_running' => null];

    if ($creds === null) {
        $status['error'] = 'параметры подключения к MySQL не заданы';
        $replica['error'] = $status['error'];

        return ['status' => $status, 'replica' => $replica];
    }
    if (!extension_loaded('mysqli')) {
        $status['error'] = 'расширение mysqli недоступно';
        $replica['error'] = $status['error'];

        return ['status' => $status, 'replica' => $replica];
    }
    $secrets = [$creds['password'], $creds['user'], $creds['name']];
    $previous = mysqli_report(MYSQLI_REPORT_OFF);
    $conn = null;
    try {
        $conn = @new mysqli($creds['host'], $creds['user'], $creds['password'], $creds['name'], $creds['port']);
        if ($conn instanceof mysqli && $conn->connect_errno !== 0) {
            $status['error'] = elv_server_safe_error('подключение не удалось: ' . (string)$conn->connect_error, $secrets);
            $replica['error'] = $status['error'];
            $conn->close();
            $conn = null;
        } elseif (!($conn instanceof mysqli)) {
            $status['error'] = 'не удалось создать подключение mysqli';
            $replica['error'] = $status['error'];
        } else {
            $conn->set_charset('utf8mb4');
            $result = @$conn->query('SHOW GLOBAL STATUS');
            if ($result === false) {
                $status['error'] = elv_server_safe_error((string)$conn->error, $secrets);
            } else {
                $map = [];
                while ($row = $result->fetch_row()) {
                    if (is_array($row) && count($row) >= 2) {
                        $map[strtolower((string)$row[0])] = (string)$row[1];
                    }
                }
                $result->free();
                $status['ok'] = true;
                $status['uptime_seconds'] = isset($map['uptime']) ? (int)$map['uptime'] : null;
                $status['questions'] = isset($map['questions']) ? (int)$map['questions'] : null;
                $status['slow_queries'] = isset($map['slow_queries']) ? (int)$map['slow_queries'] : null;
                $status['threads_connected'] = isset($map['threads_connected']) ? (int)$map['threads_connected'] : null;
                $status['threads_running'] = isset($map['threads_running']) ? (int)$map['threads_running'] : null;
                $status['connections'] = isset($map['connections']) ? (int)$map['connections'] : null;
                $status['aborted_connects'] = isset($map['aborted_connects']) ? (int)$map['aborted_connects'] : null;
            }
            // SHOW REPLICA STATUS: на MySQL 8.4 нужны права REPLICATION CLIENT/SUPER.
            try {
                $rep = @$conn->query('SHOW REPLICA STATUS');
                if ($rep === false) {
                    // MariaDB/старый MySQL знает SHOW SLAVE STATUS, но без прав
                    // честно оставляем ошибку, а не pass.
                    $replica['error'] = elv_server_safe_error((string)$conn->error, $secrets);
                } else {
                    $replica['ok'] = true;
                    $rows = [];
                    while ($row = $rep->fetch_assoc()) {
                        $rows[] = $row;
                    }
                    $rep->free();
                    $replica['rows'] = count($rows);
                    $replica['configured'] = count($rows) > 0;
                    if ($rows !== []) {
                        $r = $rows[0];
                        $lag = $r['Seconds_Behind_Source'] ?? ($r['Seconds_Behind_Master'] ?? null);
                        $replica['lag_seconds'] = $lag === null || $lag === '' ? null : (int)$lag;
                        $auto = static function (mixed $v): ?string {
                            if ($v === null) {
                                return null;
                            }
                            $s = strtolower((string)$v);
                            return $s === '' || $s === 'null' ? null : $s;
                        };
                        $replica['io_running'] = $auto($r['Replica_IO_Running'] ?? ($r['Slave_IO_Running'] ?? null));
                        $replica['sql_running'] = $auto($r['Replica_SQL_Running'] ?? ($r['Slave_SQL_Running'] ?? null));
                    }
                }
            } catch (Throwable $e) {
                $replica['error'] = elv_server_safe_error($e->getMessage(), $secrets);
            }
            $conn->close();
        }
    } catch (Throwable $e) {
        $status['error'] = elv_server_safe_error($e->getMessage(), $secrets);
        $replica['error'] = $status['error'];
    } finally {
        // До PHP 8.4 mysqli_report() возвращает bool, а не прежний режим.
        if (is_int($previous)) {
            mysqli_report($previous);
        }
    }

    return ['status' => $status, 'replica' => $replica];
}

/**
 * Универсальная безопасная проверка владения/прав файлов (stat, без чтения).
 */
function elv_server_file_meta(string $full, string $relative): array
{
    if (!file_exists($full) && !is_link($full)) {
        return [
            'path' => $relative,
            'exists' => false,
            'owner' => null,
            'group' => null,
            'mode' => null,
            'world_writable' => false,
        ];
    }
    $perms = @fileperms($full);
    $uid = @fileowner($full);
    $gid = @filegroup($full);
    $owner = is_int($uid) ? (string)$uid : null;
    $group = is_int($gid) ? (string)$gid : null;
    if (is_int($uid) && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid($uid);
        if (is_array($pw) && isset($pw['name'])) {
            $owner = (string)$pw['name'];
        }
    }
    if (is_int($gid) && function_exists('posix_getgrgid')) {
        $gr = @posix_getgrgid($gid);
        if (is_array($gr) && isset($gr['name'])) {
            $group = (string)$gr['name'];
        }
    }

    return [
        'path' => $relative,
        'exists' => true,
        'owner' => $owner,
        'group' => $group,
        'mode' => is_int($perms) ? sprintf('%04o', $perms & 0777) : null,
        'world_writable' => is_int($perms) ? (($perms & 0002) !== 0) : false,
    ];
}

/**
 * Владелец, права и umask штатных каталогов/файлов сайта.
 */
function elv_server_files(string $docroot): array
{
    $relative = [
        '.',
        'bitrix',
        'bitrix/.settings.php',
        'bitrix/php_interface',
        'bitrix/php_interface/dbconn.php',
        'upload',
        'local',
        'local/php_interface',
        '.htaccess',
        'index.php',
    ];
    $paths = [];
    foreach ($relative as $rel) {
        $full = $rel === '.' ? $docroot : rtrim($docroot, '/\\') . '/' . $rel;
        $paths[] = elv_server_file_meta($full, $rel);
    }
    $umaskValue = @umask();

    return [
        'umask' => sprintf('%04o', is_int($umaskValue) ? $umaskValue : 0),
        'paths' => $paths,
    ];
}

/**
 * Расписание cron и свежесть журнала (только чтение и stat).
 */
function elv_server_cron(string $docroot): array
{
    $crontabEntries = [];
    $crontabAvailable = false;
    $run = elv_server_run(['crontab', '-l']);
    if ($run['code'] === 0) {
        $crontabAvailable = true;
        foreach (preg_split('/\R/u', $run['stdout']) ?: [] as $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, '#') || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $trim) === 1) {
                continue;
            }
            $entry = elv_server_scrub_line($trim);
            if ($entry !== '') {
                $crontabEntries[] = $entry;
            }
        }
    } elseif (stripos($run['stderr'] . $run['stdout'], 'no crontab') !== false) {
        $crontabAvailable = true;
    }

    $periodicFiles = [];
    $periodicEntries = [];
    $periodicAvailable = false;
    $cronDir = '/etc/cron.d';
    if (is_dir($cronDir) && is_readable($cronDir)) {
        $periodicAvailable = true;
        $names = @scandir($cronDir);
        if (is_array($names)) {
            sort($names);
            foreach ($names as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.') {
                    continue;
                }
                $full = $cronDir . '/' . $name;
                if (!is_file($full) || !is_readable($full)) {
                    continue;
                }
                $size = @filesize($full);
                if (!is_int($size) || $size > 65536) {
                    continue;
                }
                $periodicFiles[] = $name;
                $lines = @file($full, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (!is_array($lines)) {
                    continue;
                }
                foreach ($lines as $line) {
                    $trim = trim($line);
                    if ($trim === '' || str_starts_with($trim, '#') || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $trim) === 1) {
                        continue;
                    }
                    $periodicEntries[] = [
                        'source' => 'cron.d/' . $name,
                        'line' => elv_server_scrub_line($trim),
                    ];
                }
            }
        }
    }

    // Кандидаты журнала: известные пути и цели перенаправления из cron.
    $logPaths = [];
    $addLog = static function (string $path) use (&$logPaths, $docroot): void {
        $path = trim($path, " \t\"'");
        if ($path === '' || str_contains($path, '$') || str_contains($path, '..')) {
            return;
        }
        if (!str_starts_with($path, '/')) {
            $path = rtrim($docroot, '/\\') . '/' . $path;
        }
        $norm = elv_server_norm_path($path);
        $inside = elv_server_path_inside($norm, $docroot);
        $display = $inside ? ltrim(substr($norm, strlen(elv_server_norm_path((string)realpath($docroot)))), '/') : $norm;
        if ($display === '') {
            $display = basename($norm);
        }
        $logPaths[$norm] = $display;
    };
    $addLog(rtrim($docroot, '/\\') . '/db/logs/cron.log');
    $addLog('/var/log/cron.log');
    $addLog('/var/log/cron');
    $allLines = $crontabEntries;
    foreach ($periodicEntries as $entry) {
        $allLines[] = $entry['line'];
    }
    foreach ($allLines as $line) {
        if (preg_match_all('~>>?\s*([^\s"\'<>|&;]+)~', $line, $m)) {
            foreach ($m[1] as $target) {
                $addLog($target);
            }
        }
    }
    $logs = [];
    foreach ($logPaths as $full => $display) {
        $exists = is_file($full);
        $mtime = $exists ? @filemtime($full) : false;
        $ageSeconds = is_int($mtime) ? max(0, time() - $mtime) : null;
        $logs[] = [
            'path' => $display,
            'exists' => $exists,
            'size_bytes' => $exists ? (int)@filesize($full) : null,
            'age_minutes' => $ageSeconds === null ? null : (int)floor($ageSeconds / 60),
            'age_days' => $ageSeconds === null ? null : round($ageSeconds / 86400, 2),
        ];
    }

    return [
        'crontab' => [
            'available' => $crontabAvailable,
            'entries' => $crontabEntries,
        ],
        'periodic' => [
            'available' => $periodicAvailable,
            'path' => $cronDir,
            'files' => $periodicFiles,
            'entries' => $periodicEntries,
        ],
        'logs' => $logs,
    ];
}

/**
 * SSH: только два флага и наличие ключей (без чтения тел ключей).
 */
function elv_server_ssh(): array
{
    $out = [
        'config' => false,
        'password_authentication' => null,
        'permit_root_login' => null,
        'pub_keys' => 0,
        'authorized_keys_present' => false,
        'host_keys' => 0,
    ];
    $configFile = '/etc/ssh/sshd_config';
    if (is_file($configFile) && is_readable($configFile)) {
        $out['config'] = true;
        $lines = @file($configFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trim = trim($line);
                if ($trim === '' || str_starts_with($trim, '#')) {
                    continue;
                }
                if (preg_match('/^\s*(PasswordAuthentication|PermitRootLogin)\s+(\S+)/i', $trim, $m) === 1) {
                    $flag = strtolower($m[1]) === 'passwordauthentication'
                        ? 'password_authentication'
                        : 'permit_root_login';
                    if ($out[$flag] === null) {
                        $out[$flag] = strtolower($m[2]);
                    }
                }
            }
        }
    }

    $pubKeys = [];
    $homes = [];
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && isset($pw['dir'])) {
            $homes[] = (string)$pw['dir'];
        }
    }
    $envHome = getenv('HOME');
    if (is_string($envHome) && $envHome !== '') {
        $homes[] = $envHome;
    }
    $homes[] = '/root';
    foreach (array_unique($homes) as $home) {
        $sshDir = rtrim($home, '/') . '/.ssh';
        $found = @glob($sshDir . '/*.pub');
        if (is_array($found)) {
            foreach ($found as $file) {
                if (is_file($file)) {
                    $pubKeys[$file] = true;
                }
            }
        }
        if (is_file($sshDir . '/authorized_keys')) {
            $out['authorized_keys_present'] = true;
        }
    }
    $hostPub = @glob('/etc/ssh/ssh_host_*_key.pub');
    $hostCount = 0;
    if (is_array($hostPub)) {
        foreach ($hostPub as $file) {
            if (is_file($file)) {
                $hostCount++;
            }
        }
    }
    $out['pub_keys'] = count($pubKeys);
    $out['host_keys'] = $hostCount;

    return $out;
}

/**
 * Наличие свежих копий по заданным путям и отметка о проверенном восстановлении.
 */
function elv_server_backups(array $paths, int $maxAgeDays, bool $restoreVerified, ?string $restoreDate): array
{
    $items = [];
    $latestAge = null;
    $freshAny = false;
    foreach ($paths as $path) {
        $item = [
            'path' => $path,
            'exists' => false,
            'type' => null,
            'files' => 0,
            'latest_age_days' => null,
            'fresh' => false,
        ];
        if (is_file($path)) {
            $mtime = @filemtime($path);
            $age = is_int($mtime) ? max(0, (time() - $mtime) / 86400) : null;
            $item['exists'] = true;
            $item['type'] = 'file';
            $item['files'] = 1;
            $item['latest_age_days'] = $age === null ? null : round($age, 2);
            $item['fresh'] = $age !== null && $age <= $maxAgeDays;
        } elseif (is_dir($path)) {
            $item['exists'] = true;
            $item['type'] = 'dir';
            $latestMtime = null;
            $count = 0;
            try {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($iterator as $file) {
                    if (!$file->isFile()) {
                        continue;
                    }
                    $count++;
                    $mtime = @$file->getMTime();
                    if (is_int($mtime) && ($latestMtime === null || $mtime > $latestMtime)) {
                        $latestMtime = $mtime;
                    }
                    if ($count >= 2000) {
                        break;
                    }
                }
            } catch (Throwable) {
                // Каталог недоступен — остаётся exists=true, files=0.
            }
            $item['files'] = $count;
            if ($latestMtime !== null) {
                $age = max(0, (time() - $latestMtime) / 86400);
                $item['latest_age_days'] = round($age, 2);
                $item['fresh'] = $age <= $maxAgeDays;
            }
        }
        if ($item['latest_age_days'] !== null && ($latestAge === null || $item['latest_age_days'] < $latestAge)) {
            $latestAge = $item['latest_age_days'];
        }
        if ($item['fresh']) {
            $freshAny = true;
        }
        $items[] = $item;
    }

    return [
        'max_age_days' => $maxAgeDays,
        'checked_paths' => array_values($paths),
        'items' => $items,
        'latest_age_days' => $latestAge,
        'fresh' => $freshAny,
        'restore_verified' => $restoreVerified,
        'restore_verified_at' => $restoreVerified ? $restoreDate : null,
    ];
}

function elv_server_usage(): void
{
    fwrite(STDOUT, <<<TXT
Безопасный серверный сбор для отчёта (opt-in, только чтение).

  php check-server.php --docroot=/var/www/html --out=/tmp/server.json [флаги]

  --docroot=  DOCUMENT_ROOT сайта (обязательно; только чтение)
  --out=      файл результата JSON (обязательно; только вне DOCUMENT_ROOT)
  --web-php=  JSON веб-процесса (sapi, version, limits, opcache, display_errors)
  --db-host= / --db-port= / --db-name= / --db-user=
              параметры MySQL (или переменные ELV_SERVER_DB_*);
              пароль — только из ELV_SERVER_DB_PASSWORD или --db-settings=
  --db-settings=  файл .settings.php, откуда прочитать соединение в память
                  (подключается через include: PHP-код файла выполняется)
  --backup-path=  путь к файлу/каталогу бэкапов (можно повторять)
  --backup-max-age=  максимальный возраст копии в днях (по умолчанию 7)
  --restore-verified[=YYYY-MM-DD]  отметка, что восстановление проверено вручную

Код выхода: 0 — файл записан, 1 — ошибка выполнения, 2 — аргументы,
3 — --out внутри DOCUMENT_ROOT (запись запрещена).

TXT);
}

/**
 * @return array<string,mixed>
 */
function elv_server_collect(string $docroot, array $options): array
{
    $php = [
        'cli' => elv_server_php_cli(),
        'web' => null,
        'web_error' => '',
    ];
    $web = elv_server_php_web(isset($options['web_php']) ? (string)$options['web_php'] : null);
    if ($web['ok']) {
        $php['web'] = $web['data'];
    } elseif ((string)($options['web_php'] ?? '') !== '') {
        $php['web_error'] = $web['error'];
    }

    $creds = null;
    $dbHost = $options['db_host'] ?? null;
    $dbPort = $options['db_port'] ?? null;
    $dbName = $options['db_name'] ?? null;
    $dbUser = $options['db_user'] ?? null;
    $env = static function (string $name): ?string {
        $value = getenv($name);
        return is_string($value) && $value !== '' ? $value : null;
    };
    $dbHost = $dbHost ?? $env('ELV_SERVER_DB_HOST');
    $dbPort = $dbPort ?? $env('ELV_SERVER_DB_PORT');
    $dbName = $dbName ?? $env('ELV_SERVER_DB_NAME');
    $dbUser = $dbUser ?? $env('ELV_SERVER_DB_USER');
    $dbPassword = $env('ELV_SERVER_DB_PASSWORD');
    if ($dbHost !== null || $dbName !== null || $dbUser !== null) {
        if ($dbHost !== null && $dbName !== null && $dbUser !== null) {
            $creds = [
                'host' => (string)$dbHost,
                'port' => is_numeric($dbPort) ? (int)$dbPort : 3306,
                'name' => (string)$dbName,
                'user' => (string)$dbUser,
                'password' => (string)($dbPassword ?? ''),
            ];
        }
    } elseif (isset($options['db_settings']) && (string)$options['db_settings'] !== '') {
        $creds = elv_server_settings_connection((string)$options['db_settings']);
    } elseif (is_file($docroot . '/bitrix/.settings.php')) {
        $creds = elv_server_settings_connection($docroot . '/bitrix/.settings.php');
    }

    $data = [
        'format' => ELV_SERVER_FORMAT,
        'collected_at' => gmdate('c'),
        'docroot' => elv_server_norm_path($docroot),
        'php' => $php,
        'mysql' => elv_server_mysql($creds),
        'files' => elv_server_files($docroot),
        'cron' => elv_server_cron($docroot),
        'ssh' => elv_server_ssh(),
        'backups' => elv_server_backups(
            $options['backup_paths'] ?? [],
            (int)($options['backup_max_age'] ?? 7),
            (bool)($options['restore_verified'] ?? false),
            $options['restore_date'] ?? null
        ),
    ];

    return $data;
}

function elv_server_main(array $argv): int
{
    $options = [
        'docroot' => null,
        'out' => null,
        'web_php' => null,
        'db_host' => null,
        'db_port' => null,
        'db_name' => null,
        'db_user' => null,
        'db_settings' => null,
        'backup_paths' => [],
        'backup_max_age' => 7,
        'restore_verified' => false,
        'restore_date' => null,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_server_usage();
            return 0;
        }
        if (str_starts_with($arg, '--docroot=')) {
            $options['docroot'] = substr($arg, strlen('--docroot='));
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $options['out'] = substr($arg, strlen('--out='));
            continue;
        }
        if (str_starts_with($arg, '--web-php=')) {
            $options['web_php'] = substr($arg, strlen('--web-php='));
            continue;
        }
        if (str_starts_with($arg, '--db-host=')) {
            $options['db_host'] = substr($arg, strlen('--db-host='));
            continue;
        }
        if (str_starts_with($arg, '--db-port=')) {
            $value = substr($arg, strlen('--db-port='));
            if (!preg_match('/^\d+$/', $value) || (int)$value < 1 || (int)$value > 65535) {
                fwrite(STDERR, "--db-port= должен быть числом 1–65535\n");
                return 2;
            }
            $options['db_port'] = (int)$value;
            continue;
        }
        if (str_starts_with($arg, '--db-name=')) {
            $options['db_name'] = substr($arg, strlen('--db-name='));
            continue;
        }
        if (str_starts_with($arg, '--db-user=')) {
            $options['db_user'] = substr($arg, strlen('--db-user='));
            continue;
        }
        if (str_starts_with($arg, '--db-password=') || $arg === '--db-password') {
            fwrite(STDERR, "Пароль БД в аргументах не принимается (виден в ps): используйте ELV_SERVER_DB_PASSWORD или --db-settings=\n");
            return 2;
        }
        if (str_starts_with($arg, '--db-settings=')) {
            $options['db_settings'] = substr($arg, strlen('--db-settings='));
            continue;
        }
        if (str_starts_with($arg, '--backup-path=')) {
            $value = trim(substr($arg, strlen('--backup-path=')));
            if ($value === '') {
                fwrite(STDERR, "--backup-path= не должен быть пустым\n");
                return 2;
            }
            $options['backup_paths'][] = $value;
            continue;
        }
        if (str_starts_with($arg, '--backup-max-age=')) {
            $value = substr($arg, strlen('--backup-max-age='));
            if (!preg_match('/^\d+$/', $value) || (int)$value < 1 || (int)$value > 3650) {
                fwrite(STDERR, "--backup-max-age= должен быть целым числом дней 1–3650\n");
                return 2;
            }
            $options['backup_max_age'] = (int)$value;
            continue;
        }
        if ($arg === '--restore-verified') {
            $options['restore_verified'] = true;
            $options['restore_date'] = gmdate('Y-m-d');
            continue;
        }
        if (str_starts_with($arg, '--restore-verified=')) {
            $value = trim(substr($arg, strlen('--restore-verified=')));
            $ts = strtotime($value);
            if ($value === '' || $ts === false) {
                fwrite(STDERR, "--restore-verified= ожидает дату (например 2026-12-17)\n");
                return 2;
            }
            $options['restore_verified'] = true;
            $options['restore_date'] = gmdate('Y-m-d', $ts);
            continue;
        }
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . " (см. --help)\n");
        return 2;
    }
    if (!is_string($options['docroot']) || trim($options['docroot']) === ''
        || !is_string($options['out']) || trim($options['out']) === '') {
        fwrite(STDERR, "Нужны --docroot=каталог и --out=файл.json (см. --help)\n");
        return 2;
    }
    $docrootReal = realpath($options['docroot']);
    if ($docrootReal === false || !is_dir($docrootReal)) {
        fwrite(STDERR, 'DOCUMENT_ROOT не найден: ' . $options['docroot'] . "\n");
        return 2;
    }
    $outPath = $options['out'];
    if (elv_server_path_inside($outPath, $docrootReal)) {
        fwrite(STDERR, "--out= не должен быть внутри DOCUMENT_ROOT: запись в сайт запрещена\n");
        return 3;
    }
    $outDir = dirname($outPath);
    if (!is_dir($outDir) && !@mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        fwrite(STDERR, 'Не удалось создать каталог для --out=: ' . $outDir . "\n");
        return 1;
    }
    if (elv_server_path_inside($outPath, $docrootReal)) {
        fwrite(STDERR, "--out= не должен быть внутри DOCUMENT_ROOT: запись в сайт запрещена\n");
        return 3;
    }
    try {
        $data = elv_server_collect($docrootReal, $options);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ошибка сбора: ' . $e->getMessage() . "\n");
        return 1;
    }
    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        fwrite(STDERR, 'Не удалось закодировать JSON: ' . json_last_error_msg() . "\n");
        return 1;
    }
    if (@file_put_contents($outPath, $json . "\n", LOCK_EX) === false) {
        fwrite(STDERR, 'Не удалось записать: ' . $outPath . "\n");
        return 1;
    }
    $cronCount = count($data['cron']['crontab']['entries'] ?? []) + count($data['cron']['periodic']['entries'] ?? []);
    fwrite(STDOUT, 'Готово: ' . $outPath . ' (PHP ' . ($data['php']['web']['sapi'] ?? $data['php']['cli']['sapi'] ?? '?')
        . ', MySQL ' . (!empty($data['mysql']['status']['ok']) ? 'ok' : 'нет данных')
        . ', cron записей ' . $cronCount
        . ', бэкапы ' . (!empty($data['backups']['fresh']) ? 'свежие' : 'нет свежих')
        . ")\n");

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_server_main($argv ?? []));
}
