<?php

declare(strict_types=1);

/**
 * Провайдер серверных фактов (`data/server.json`) и обновление ручного
 * чек-листа по ним.
 *
 * Источник — opt-in сборщик `tools/bitrix/check-server.php` (формат
 * `elv-bitrix-server/1`): только чтение, без секретов, файл лежит вне
 * DOCUMENT_ROOT. Отчёт читает его так же осторожно, как external.json и
 * lighthouse.json:
 *   - файла нет — отчёт не меняется (старые 87 проверок и 18 ручных пунктов);
 *   - файл битый, неизвестный формат или содержит секреты — одна проверка
 *     `server.file` со статусом `no_data`, без падения отчёта;
 *   - файл валиден — проверки домена «Инфраструктура» и реальные статусы
 *     инфраструктурных пунктов ручного чек-листа.
 */

const ELV_SERVER_REPORT_FORMAT = 'elv-bitrix-server/1';
const ELV_SERVER_REPORT_MAX_JSON = 2097152;

/**
 * Загрузка и проверка `data/server.json`.
 *
 * @return array{present:bool,valid:bool,data:?array,error:string}
 */
function elv_report_server_load(string $dir): array
{
    $file = rtrim(str_replace('\\', '/', $dir), '/') . '/data/server.json';
    if (!is_file($file)) {
        return ['present' => false, 'valid' => false, 'data' => null, 'error' => ''];
    }
    $size = @filesize($file);
    if (is_int($size) && $size > ELV_SERVER_REPORT_MAX_JSON) {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json слишком большой (больше 2 МБ)',
        ];
    }
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json пуст или недоступен для чтения',
        ];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json — некорректный JSON',
        ];
    }
    if (elv_report_server_has_secret($data)) {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json отклонён: обнаружены секретные данные или приватный ключ',
        ];
    }
    if (($data['format'] ?? '') !== ELV_SERVER_REPORT_FORMAT) {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json: неизвестный формат (ожидается ' . ELV_SERVER_REPORT_FORMAT . ')',
        ];
    }
    if (!elv_report_server_valid_schema($data)) {
        return [
            'present' => true,
            'valid' => false,
            'data' => null,
            'error' => 'server.json: структура не соответствует формату ' . ELV_SERVER_REPORT_FORMAT,
        ];
    }

    return ['present' => true, 'valid' => true, 'data' => $data, 'error' => ''];
}

/**
 * Структурная проверка обязательных разделов. Значения не печатаются.
 *
 * @param array<string,mixed> $data
 */
function elv_report_server_valid_schema(array $data): bool
{
    foreach (['collected_at', 'docroot'] as $key) {
        if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '') {
            return false;
        }
    }
    $php = $data['php'] ?? null;
    if (!is_array($php) || !is_array($php['cli'] ?? null)) {
        return false;
    }
    if (array_key_exists('web', $php) && $php['web'] !== null && !is_array($php['web'])) {
        return false;
    }
    $mysql = $data['mysql'] ?? null;
    if (!is_array($mysql)
        || !is_array($mysql['status'] ?? null)
        || !is_array($mysql['replica'] ?? null)
    ) {
        return false;
    }
    $files = $data['files'] ?? null;
    if (!is_array($files)
        || !isset($files['umask'])
        || !is_string($files['umask'])
        || !is_array($files['paths'] ?? null)
    ) {
        return false;
    }
    $cron = $data['cron'] ?? null;
    if (!is_array($cron)
        || !is_array($cron['crontab'] ?? null)
        || !is_array($cron['periodic'] ?? null)
        || !is_array($cron['logs'] ?? null)
    ) {
        return false;
    }
    if (!is_array($data['ssh'] ?? null)) {
        return false;
    }
    $backups = $data['backups'] ?? null;
    if (!is_array($backups)
        || !is_array($backups['items'] ?? null)
        || !is_array($backups['checked_paths'] ?? null)
    ) {
        return false;
    }

    return true;
}

/**
 * Ищет в разобранном JSON запрещённые поля-секреты и явные секреты в
 * значениях. Значения не возвращаются и не попадают в текст ошибки.
 */
function elv_report_server_has_secret(mixed $value, string $key = ''): bool
{
    if (is_array($value)) {
        foreach ($value as $k => $item) {
            if (is_string($k) && elv_report_server_forbidden_key($k)) {
                return true;
            }
            if (elv_report_server_has_secret($item, is_string($k) ? $k : '')) {
                return true;
            }
        }

        return false;
    }
    if (!is_string($value)) {
        return false;
    }
    $text = $value;
    // Сообщение MySQL «(using password: YES/NO)» секретом не является.
    $probe = preg_replace('/\(using password:\s*(?:YES|NO)\)/i', '', $text) ?? $text;
    if (preg_match('/-----BEGIN (?:[A-Z0-9 ]+ )?PRIVATE KEY-----/i', $probe) === 1) {
        return true;
    }
    if (preg_match('~[a-z][a-z0-9+.-]*://[^/\s:@]+:[^/\s@]+@~i', $probe) === 1) {
        return true;
    }
    if (preg_match(
        '/(?i)\b(password|passwd|pwd|secret|token|api[_-]?key|private[_-]?key|pass)\b\s*[=:]\s*(?!\*\*\*)(?:"[^"]+"|\'[^\']+\'|[^\s,;]+)/u',
        $probe
    ) === 1) {
        return true;
    }

    return false;
}

/**
 * Запрещённые сегменты имён полей. Два исключения — флаги sshd_config,
 * которые сборщик пишет намеренно и без значений секретов.
 */
function elv_report_server_forbidden_key(string $key): bool
{
    $lower = strtolower(trim($key));
    if (in_array($lower, ['password_authentication', 'permit_root_login'], true)) {
        return false;
    }
    $compact = preg_replace('/[^a-z0-9]/', '', $lower) ?? $lower;
    foreach ([
        'password', 'passwd', 'pwd', 'pass', 'secret', 'token',
        'apikey', 'privatekey', 'login', 'user', 'crypto', 'username',
    ] as $needle) {
        if (str_contains($compact, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * Размер из php.ini (`512M`, `128M`, `-1`, байты) в байты.
 */
function elv_report_server_bytes(string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^-?\d+$/', $raw) === 1) {
        return (int)$raw;
    }
    if (preg_match('/^(-?\d+(?:[.,]\d+)?)\s*([KMGTP]?)B?$/i', $raw, $m) === 1) {
        $value = (float)str_replace(',', '.', $m[1]);
        if ($value < 0) {
            return -1;
        }
        $units = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776, 'P' => 1125899906842624];
        $factor = $units[strtoupper($m[2])] ?? 1;

        return (int)round($value * $factor);
    }

    return null;
}

/**
 * Оценка лимитов PHP веб-процесса (или CLI, если веб-данных нет).
 *
 * @param array<string,mixed> $server
 * @return array{status:string,state:string,value:string,issues:list<string>,sapi:string}
 */
function elv_report_server_php_limits_eval(array $server): array
{
    $php = is_array($server['php'] ?? null) ? $server['php'] : [];
    $web = is_array($php['web'] ?? null) ? $php['web'] : null;
    $cli = is_array($php['cli'] ?? null) ? $php['cli'] : [];
    if ($web === null) {
        $cliLimits = is_array($cli['limits'] ?? null) ? $cli['limits'] : [];
        if ($cliLimits !== []) {
            $parts = [];
            foreach (['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_input_vars'] as $key) {
                if (isset($cliLimits[$key])) {
                    $parts[] = $key . '=' . (string)$cliLimits[$key];
                }
            }

            return [
                'status' => 'info',
                'state' => 'cli_only',
                'value' => 'CLI ' . (string)($cli['sapi'] ?? 'cli') . ': ' . implode(', ', $parts)
                    . '; веб-лимиты не переданы (нужен --web-php)',
                'issues' => [],
                'sapi' => (string)($cli['sapi'] ?? 'cli'),
            ];
        }

        return [
            'status' => 'no_data',
            'state' => 'no_web',
            'value' => 'нет данных: веб-настройки PHP не переданы',
            'issues' => [],
            'sapi' => '',
        ];
    }

    $sapi = (string)($web['sapi'] ?? '');
    $limits = is_array($web['limits'] ?? null) ? $web['limits'] : [];
    if ($limits === []) {
        return [
            'status' => 'no_data',
            'state' => 'no_limits',
            'value' => 'нет данных: --web-php не содержит лимитов PHP',
            'issues' => [],
            'sapi' => $sapi,
        ];
    }

    $issues = [];
    $memoryRaw = isset($limits['memory_limit']) ? (string)$limits['memory_limit'] : '';
    $memory = elv_report_server_bytes($memoryRaw);
    if ($memoryRaw === '') {
        $issues[] = 'memory_limit не передан';
    } elseif ($memory === null) {
        $issues[] = 'memory_limit=' . $memoryRaw . ' (не распознан)';
    } elseif ($memory >= 0 && $memory < 256 * 1024 * 1024) {
        $issues[] = 'memory_limit=' . $memoryRaw . ' (меньше 256 МБ)';
    }

    $execRaw = isset($limits['max_execution_time']) ? (string)$limits['max_execution_time'] : '';
    if ($execRaw === '') {
        $issues[] = 'max_execution_time не передан';
    } elseif (!is_numeric($execRaw) || (int)$execRaw <= 0) {
        $issues[] = 'max_execution_time=' . $execRaw . ' (не ограничено)';
    }

    $uploadRaw = isset($limits['upload_max_filesize']) ? (string)$limits['upload_max_filesize'] : '';
    $upload = elv_report_server_bytes($uploadRaw);
    if ($uploadRaw === '' || $upload === null || $upload <= 0) {
        $issues[] = 'upload_max_filesize=' . ($uploadRaw !== '' ? $uploadRaw : 'не передан')
            . ' (загрузка файлов недоступна)';
    }

    $postRaw = isset($limits['post_max_size']) ? (string)$limits['post_max_size'] : '';
    $post = elv_report_server_bytes($postRaw);
    if ($postRaw === '' || $post === null || $post <= 0) {
        $issues[] = 'post_max_size=' . ($postRaw !== '' ? $postRaw : 'не передан')
            . ' (POST-запросы недоступны)';
    } elseif ($upload !== null && $upload > 0 && $post < $upload) {
        $issues[] = 'post_max_size=' . $postRaw . ' меньше upload_max_filesize=' . $uploadRaw;
    }

    $inputRaw = isset($limits['max_input_vars']) ? (string)$limits['max_input_vars'] : '';
    if ($inputRaw === '' || !is_numeric($inputRaw) || (int)$inputRaw < 1000) {
        $issues[] = 'max_input_vars=' . ($inputRaw !== '' ? $inputRaw : 'не передан')
            . ' (меньше 1000)';
    }

    $value = ($sapi !== '' ? $sapi . ': ' : '')
        . 'memory_limit=' . ($memoryRaw !== '' ? $memoryRaw : '—')
        . ', max_execution_time=' . ($execRaw !== '' ? $execRaw : '—')
        . ', upload_max_filesize=' . ($uploadRaw !== '' ? $uploadRaw : '—')
        . ', post_max_size=' . ($postRaw !== '' ? $postRaw : '—')
        . ', max_input_vars=' . ($inputRaw !== '' ? $inputRaw : '—');

    if ($issues === []) {
        return ['status' => 'pass', 'state' => 'ok', 'value' => $value, 'issues' => [], 'sapi' => $sapi];
    }

    return ['status' => 'warning', 'state' => 'issues', 'value' => $value, 'issues' => $issues, 'sapi' => $sapi];
}

/**
 * Оценка PHP для ручного пункта php-fpm: OPcache, display_errors и лимиты.
 *
 * @param array<string,mixed> $server
 * @return array{status:string,why:string}
 */
function elv_report_server_php_assess(array $server): array
{
    $php = is_array($server['php'] ?? null) ? $server['php'] : [];
    $web = is_array($php['web'] ?? null) ? $php['web'] : null;
    if ($web === null) {
        return [
            'status' => 'info',
            'why' => 'веб-настройки PHP не переданы: запустите check-server.php с --web-php=…',
        ];
    }
    $issues = [];
    $sapi = (string)($web['sapi'] ?? '');
    if (array_key_exists('opcache', $web) && $web['opcache'] !== null) {
        if (empty($web['opcache'])) {
            $issues[] = 'OPcache выключен';
        }
    } else {
        $issues[] = 'состояние OPcache не передано';
    }
    if (array_key_exists('display_errors', $web) && $web['display_errors'] !== null) {
        $raw = (string)$web['display_errors'];
        if (filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
            $issues[] = 'display_errors=' . ($raw !== '' ? $raw : 'On');
        }
    } else {
        $issues[] = 'display_errors не передан';
    }
    $limits = elv_report_server_php_limits_eval($server);
    if ($limits['status'] === 'no_data') {
        $issues[] = 'лимиты PHP не переданы';
    } elseif ($limits['status'] === 'warning') {
        $issues = array_merge($issues, $limits['issues']);
    }
    $prefix = 'PHP ' . ($sapi !== '' ? $sapi : 'веб-процесс') . ': ';
    if ($issues !== []) {
        return ['status' => 'warning', 'why' => $prefix . implode('; ', $issues)];
    }

    return [
        'status' => 'pass',
        'why' => $prefix . 'OPcache включён, display_errors выключен, ' . $limits['value'],
    ];
}

/**
 * Оценка MySQL для ручного пункта mysql (по server.json и runtime.json).
 *
 * @param array<string,mixed> $server
 * @param array<string,mixed>|null $runtime
 * @return array{status:string,why:string}
 */
function elv_report_server_mysql_assess(array $server, ?array $runtime = null): array
{
    $mysql = is_array($server['mysql'] ?? null) ? $server['mysql'] : [];
    $status = is_array($mysql['status'] ?? null) ? $mysql['status'] : [];
    $replica = is_array($mysql['replica'] ?? null) ? $mysql['replica'] : [];
    $error = trim((string)($status['error'] ?? ''));
    if (empty($status['ok'])) {
        return [
            'status' => 'warning',
            'why' => 'SHOW GLOBAL STATUS не выполнен'
                . ($error !== '' ? ': ' . mb_substr($error, 0, 180) : ''),
        ];
    }

    $issues = [];
    $vars = is_array($runtime['db']['variables'] ?? null) ? $runtime['db']['variables'] : null;
    if ($vars !== null && !empty($vars['available'])) {
        if (array_key_exists('slow_query_log', $vars) && empty($vars['slow_query_log'])) {
            $issues[] = 'slow_query_log выключен (см. db.slow_log)';
        }
        $pool = isset($vars['innodb_buffer_pool_bytes']) ? (int)$vars['innodb_buffer_pool_bytes'] : 0;
        if ($pool > 0 && $pool < 64 * 1024 * 1024) {
            $issues[] = 'InnoDB buffer pool меньше 64 МБ';
        }
    }

    $replicaNote = '';
    if (!empty($replica['ok'])) {
        if (!empty($replica['configured'])) {
            $io = strtolower((string)($replica['io_running'] ?? ''));
            $sql = strtolower((string)($replica['sql_running'] ?? ''));
            $lag = $replica['lag_seconds'] ?? null;
            if ($io !== 'yes' || $sql !== 'yes') {
                $issues[] = 'репликация остановлена (IO=' . ($io !== '' ? $io : '?')
                    . ', SQL=' . ($sql !== '' ? $sql : '?') . ')';
            } elseif ($lag !== null && (int)$lag > 30) {
                $issues[] = 'отставание реплики ' . (int)$lag . ' с';
            }
            $replicaNote = 'реплика настроена';
        } else {
            $replicaNote = 'реплика не настроена';
        }
    } else {
        $replicaError = trim((string)($replica['error'] ?? ''));
        $replicaNote = 'SHOW REPLICA STATUS недоступен'
            . ($replicaError !== '' ? ': ' . mb_substr($replicaError, 0, 160) : '');
    }

    if ($issues !== []) {
        return [
            'status' => 'warning',
            'why' => 'SHOW GLOBAL STATUS снят; ' . implode('; ', $issues)
                . ($replicaNote !== '' ? '; ' . $replicaNote : ''),
        ];
    }
    if (empty($replica['ok'])) {
        return [
            'status' => 'info',
            'why' => 'SHOW GLOBAL STATUS снят; ' . $replicaNote,
        ];
    }

    return [
        'status' => 'pass',
        'why' => 'SHOW GLOBAL STATUS снят; ' . ($replicaNote !== '' ? $replicaNote : 'репликация проверена'),
    ];
}

/**
 * Оценка прав/umask для ручного пункта perms и проверки files_ownership.
 *
 * @param array<string,mixed> $server
 * @return array{status:string,why:string,value:string,world:list<string>,loose_umask:bool}
 */
function elv_report_server_files_assess(array $server): array
{
    $files = is_array($server['files'] ?? null) ? $server['files'] : [];
    $paths = is_array($files['paths'] ?? null) ? $files['paths'] : [];
    $world = [];
    foreach ($paths as $path) {
        if (!is_array($path) || empty($path['world_writable'])) {
            continue;
        }
        $world[] = (string)($path['path'] ?? '?') . ' (' . (string)($path['mode'] ?? '?') . ')';
    }
    $umask = (string)($files['umask'] ?? '');
    $loose = $umask === '' || ((int)octdec($umask) & 0022) !== 0022;
    $issues = [];
    if ($world !== []) {
        $issues[] = 'world-writable: ' . implode(', ', array_slice($world, 0, 5))
            . (count($world) > 5 ? ' и ещё ' . (count($world) - 5) : '');
    }
    if ($umask === '') {
        $issues[] = 'umask не определён';
    } elseif ($loose) {
        $issues[] = 'umask=' . $umask . ' (группе или другим разрешена запись)';
    }
    $value = 'world-writable: ' . count($world) . ', umask ' . ($umask !== '' ? $umask : '—');
    if ($issues !== []) {
        return [
            'status' => 'warning',
            'why' => implode('; ', $issues),
            'value' => $value,
            'world' => $world,
            'loose_umask' => $loose,
        ];
    }

    return [
        'status' => 'pass',
        'why' => 'world-writable нет, umask ' . $umask,
        'value' => $value,
        'world' => [],
        'loose_umask' => false,
    ];
}

/**
 * Сведения о cron: расписание, наличие журнала, свежесть.
 *
 * @param array<string,mixed> $server
 * @return array{available:bool,entries:int,periodic_files:list<string>,logs:list<array<string,mixed>>,log_paths:list<string>,latest_log_minutes:?int}
 */
function elv_report_server_cron_info(array $server): array
{
    $cron = is_array($server['cron'] ?? null) ? $server['cron'] : [];
    $crontab = is_array($cron['crontab'] ?? null) ? $cron['crontab'] : [];
    $periodic = is_array($cron['periodic'] ?? null) ? $cron['periodic'] : [];
    $crontabEntries = is_array($crontab['entries'] ?? null) ? $crontab['entries'] : [];
    $periodicEntries = is_array($periodic['entries'] ?? null) ? $periodic['entries'] : [];
    $logs = is_array($cron['logs'] ?? null) ? $cron['logs'] : [];
    $existing = [];
    $paths = [];
    $latest = null;
    foreach ($logs as $log) {
        if (!is_array($log)) {
            continue;
        }
        $path = (string)($log['path'] ?? '');
        if ($path !== '') {
            $paths[] = $path;
        }
        if (empty($log['exists'])) {
            continue;
        }
        $existing[] = $log;
        $age = $log['age_minutes'] ?? null;
        if (is_numeric($age) && ($latest === null || (int)$age < $latest)) {
            $latest = (int)$age;
        }
    }

    return [
        'available' => !empty($crontab['available']) || !empty($periodic['available']),
        'entries' => count($crontabEntries) + count($periodicEntries),
        'periodic_files' => is_array($periodic['files'] ?? null) ? array_values($periodic['files']) : [],
        'logs' => $existing,
        'log_paths' => $paths,
        'latest_log_minutes' => $latest,
    ];
}

/**
 * Оценка cron для ручного пункта cron.
 *
 * @param array<string,mixed> $server
 * @return array{status:string,why:string}
 */
function elv_report_server_cron_assess(array $server): array
{
    $info = elv_report_server_cron_info($server);
    if (!$info['available']) {
        return [
            'status' => 'info',
            'why' => 'расписание cron недоступно: crontab -l и /etc/cron.d не прочитаны',
        ];
    }
    if ($info['entries'] === 0) {
        return [
            'status' => 'warning',
            'why' => 'задачи cron не найдены (crontab и /etc/cron.d пусты)',
        ];
    }
    if ($info['logs'] === []) {
        return [
            'status' => 'warning',
            'why' => 'задачи cron есть (' . $info['entries'] . '), но журнал выполнения не найден'
                . ($info['log_paths'] !== [] ? ': ' . implode(', ', $info['log_paths']) : ''),
        ];
    }
    $latest = $info['latest_log_minutes'];
    if ($latest !== null && $latest > 2880) {
        return [
            'status' => 'warning',
            'why' => 'журнал cron не обновлялся ' . round($latest / 60, 1) . ' ч',
        ];
    }
    $ageText = $latest === null ? 'возраст не определён' : 'обновлялся ' . $latest . ' мин назад';

    return [
        'status' => 'pass',
        'why' => 'задач cron: ' . $info['entries'] . ', журнал ' . $ageText,
    ];
}

/**
 * Оценка SSH для ручного пункта ssh.
 *
 * @param array<string,mixed> $server
 * @return array{status:string,why:string}
 */
function elv_report_server_ssh_assess(array $server): array
{
    $ssh = is_array($server['ssh'] ?? null) ? $server['ssh'] : [];
    if (empty($ssh['config'])) {
        return [
            'status' => 'not_applicable',
            'why' => 'sshd_config не найден: SSH-доступ на сервере не настроен',
        ];
    }
    $passwordAuth = strtolower(trim((string)($ssh['password_authentication'] ?? '')));
    $permitRoot = strtolower(trim((string)($ssh['permit_root_login'] ?? '')));
    $hasKeys = !empty($ssh['authorized_keys_present']) || (int)($ssh['pub_keys'] ?? 0) > 0;
    $issues = [];
    if ($passwordAuth !== 'no') {
        $issues[] = 'PasswordAuthentication=' . ($passwordAuth !== '' ? $passwordAuth : 'не задано');
    }
    if ($permitRoot !== 'no') {
        $issues[] = 'PermitRootLogin=' . ($permitRoot !== '' ? $permitRoot : 'не задано');
    }
    if (!$hasKeys) {
        $issues[] = 'ключи не найдены';
    }
    if ($issues !== []) {
        return [
            'status' => 'warning',
            'why' => 'SSH: ' . implode(', ', $issues),
        ];
    }

    return [
        'status' => 'pass',
        'why' => 'SSH: PasswordAuthentication=no, PermitRootLogin=no, ключей '
            . (int)($ssh['pub_keys'] ?? 0)
            . (!empty($ssh['authorized_keys_present']) ? ', authorized_keys есть' : ''),
    ];
}

/**
 * Оценка резервных копий для ручного пункта backup.
 *
 * @param array<string,mixed> $server
 * @return array{status:string,why:string,value:string}
 */
function elv_report_server_backups_assess(array $server): array
{
    $backups = is_array($server['backups'] ?? null) ? $server['backups'] : [];
    $checked = is_array($backups['checked_paths'] ?? null) ? $backups['checked_paths'] : [];
    $fresh = !empty($backups['fresh']);
    $verified = !empty($backups['restore_verified']);
    $maxAge = (int)($backups['max_age_days'] ?? 7);
    $latest = $backups['latest_age_days'] ?? null;
    $ageText = is_numeric($latest) ? number_format((float)$latest, 2, '.', ' ') . ' дн.' : '';
    $pathsText = $checked !== [] ? implode(', ', array_map('strval', $checked)) : 'пути не переданы';
    $value = 'свежих копий ' . ($fresh ? 'есть' : 'нет')
        . ($ageText !== '' ? ' (последняя ' . $ageText . ')' : '')
        . ', порог ' . $maxAge . ' дн.';

    if (!$fresh) {
        return [
            'status' => 'warning',
            'why' => 'свежих резервных копий нет (порог ' . $maxAge . ' дн.; проверено: ' . $pathsText . ')'
                . ($ageText !== '' ? ', последняя ' . $ageText : ''),
            'value' => $value,
        ];
    }
    if (!$verified) {
        return [
            'status' => 'manual',
            'why' => 'свежая копия есть' . ($ageText !== '' ? ' (' . $ageText . ')' : '')
                . ', восстановление не подтверждено: отметьте --restore-verified после проверки',
            'value' => $value . ', восстановление не подтверждено',
        ];
    }

    return [
        'status' => 'pass',
        'why' => 'свежая копия есть' . ($ageText !== '' ? ' (' . $ageText . ')' : '')
            . ', восстановление проверено'
            . (!empty($backups['restore_verified_at']) ? ' ' . (string)$backups['restore_verified_at'] : ''),
        'value' => $value . ', восстановление проверено',
    ];
}

/**
 * Обновления ручного чек-листа по валидным серверным фактам.
 *
 * @param array<string,mixed> $server
 * @param array<string,mixed>|null $runtime
 * @return array<string,array{status:string,why:string}>
 */
function elv_server_manual_updates(array $server, ?array $runtime = null): array
{
    $backups = elv_report_server_backups_assess($server);
    $files = elv_report_server_files_assess($server);

    return [
        'ssh' => elv_report_server_ssh_assess($server),
        'php-fpm' => elv_report_server_php_assess($server),
        'mysql' => elv_report_server_mysql_assess($server, $runtime),
        'backup' => ['status' => $backups['status'], 'why' => $backups['why'], 'value' => $backups['value']],
        'perms' => ['status' => $files['status'], 'why' => $files['why'], 'value' => $files['value']],
        'cron' => elv_report_server_cron_assess($server),
    ];
}

/**
 * Провайдер домена «Инфраструктура»: факты server.json.
 *
 * @param array<string,mixed> $ctx
 * @return list<array<string,mixed>>
 */
function elv_report_checks_server(array $ctx): array
{
    $state = is_array($ctx['server_state'] ?? null)
        ? $ctx['server_state']
        : elv_report_server_load((string)($ctx['dir'] ?? ''));
    if (empty($state['present'])) {
        return [];
    }
    $group = 'Инфраструктура';
    if (empty($state['valid']) || !is_array($state['data'] ?? null)) {
        $error = trim((string)($state['error'] ?? 'server.json отклонён'));
        if ($error === '') {
            $error = 'server.json отклонён';
        }

        return [[
            'id' => 'server.file',
            'group' => $group,
            'label' => 'Факты сервера получены',
            'value' => 'нет данных: ' . $error,
            'ok' => false,
            'severity' => 'info',
            'finding' => null,
            'status' => 'no_data',
            'reason' => $error,
        ]];
    }

    $data = $state['data'];
    $checks = [];
    $add = static function (
        array &$checks,
        string $id,
        string $label,
        string $value,
        bool $ok,
        string $severity = 'info',
        ?array $finding = null,
        string $status = '',
        string $reason = ''
    ) use ($group): void {
        $checks[] = [
            'id' => $id,
            'group' => $group,
            'label' => $label,
            'value' => $value,
            'ok' => $ok,
            'severity' => $severity,
            'finding' => $finding,
            'status' => $status,
            'reason' => $reason,
        ];
    };

    $php = is_array($data['php'] ?? null) ? $data['php'] : [];
    $webPhp = is_array($php['web'] ?? null) ? $php['web'] : null;
    $mysql = is_array($data['mysql'] ?? null) ? $data['mysql'] : [];
    $status = is_array($mysql['status'] ?? null) ? $mysql['status'] : [];
    $replica = is_array($mysql['replica'] ?? null) ? $mysql['replica'] : [];
    $backups = is_array($data['backups'] ?? null) ? $data['backups'] : [];
    $ssh = is_array($data['ssh'] ?? null) ? $data['ssh'] : [];

    $collected = (string)($data['collected_at'] ?? '');
    $collectedText = $collected !== '' ? elv_report_date($collected) : '—';
    $add(
        $checks,
        'server.file',
        'Факты сервера получены',
        'server.json: ' . ELV_SERVER_REPORT_FORMAT . ', собрано ' . $collectedText
            . ($webPhp !== null ? ', PHP ' . (string)($webPhp['sapi'] ?? '') : ''),
        true,
        'info',
        null,
        'pass'
    );

    // 1. Лимиты PHP веб-процесса.
    $phpLimits = elv_report_server_php_limits_eval($data);
    if ($phpLimits['status'] === 'warning') {
        $add(
            $checks,
            'server.php_limits',
            'Лимиты PHP веб-процесса в норме',
            $phpLimits['value'],
            false,
            'warning',
            [
                'title' => 'Лимиты PHP веб-процесса нештатные',
                'object' => 'PHP ' . ($phpLimits['sapi'] !== '' ? $phpLimits['sapi'] : 'веб-процесс'),
                'evidence' => implode('; ', $phpLimits['issues']) . ' (' . $phpLimits['value'] . ')',
                'recommendation' => 'Поправить php.ini/php-fpm pool: memory_limit не ниже 256M, max_execution_time больше нуля, upload_max_filesize и post_max_size согласованы, max_input_vars не меньше 1000.',
                'recheck' => 'check-server.php --web-php=… и phpinfo() на сайте',
            ],
            'warning'
        );
    } elseif ($phpLimits['status'] === 'pass' || $phpLimits['status'] === 'info') {
        $add(
            $checks,
            'server.php_limits',
            'Лимиты PHP веб-процесса в норме',
            $phpLimits['value'],
            $phpLimits['status'] === 'pass',
            'info',
            null,
            $phpLimits['status']
        );
    } else {
        $add(
            $checks,
            'server.php_limits',
            'Лимиты PHP веб-процесса в норме',
            'нет данных: ' . $phpLimits['value'],
            false,
            'info',
            null,
            'no_data',
            $phpLimits['value']
        );
    }

    // 2. MySQL SHOW GLOBAL STATUS.
    if (!empty($status['ok'])) {
        $uptime = isset($status['uptime_seconds']) && is_numeric($status['uptime_seconds'])
            ? (int)$status['uptime_seconds']
            : null;
        $uptimeText = $uptime === null ? '—' : round($uptime / 86400, 1) . ' дн.';
        $value = 'uptime ' . $uptimeText
            . ', connections ' . (int)($status['connections'] ?? 0)
            . ', slow_queries ' . (int)($status['slow_queries'] ?? 0)
            . ', threads_running ' . (int)($status['threads_running'] ?? 0)
            . ', aborted_connects ' . (int)($status['aborted_connects'] ?? 0);
        $add(
            $checks,
            'server.mysql_status',
            'MySQL: SHOW GLOBAL STATUS снят',
            $value,
            true,
            'info',
            null,
            'pass'
        );
    } else {
        $error = trim((string)($status['error'] ?? 'SHOW GLOBAL STATUS не выполнен'));
        $add(
            $checks,
            'server.mysql_status',
            'MySQL: SHOW GLOBAL STATUS снят',
            'нет данных: ' . mb_substr($error, 0, 200),
            false,
            'info',
            null,
            'no_data',
            mb_substr($error, 0, 200)
        );
    }

    // 3. Репликация MySQL.
    if (!empty($replica['ok'])) {
        if (empty($replica['configured'])) {
            $add(
                $checks,
                'server.mysql_replica',
                'Репликация MySQL без отставания',
                'не применимо: реплика не настроена (SHOW REPLICA STATUS вернул 0 строк)',
                false,
                'info',
                null,
                'not_applicable',
                'реплика не настроена'
            );
        } else {
            $io = strtolower((string)($replica['io_running'] ?? ''));
            $sql = strtolower((string)($replica['sql_running'] ?? ''));
            $lag = $replica['lag_seconds'] ?? null;
            $value = 'IO=' . ($io !== '' ? $io : '?') . ', SQL=' . ($sql !== '' ? $sql : '?')
                . ', лаг ' . ($lag === null ? '—' : (int)$lag . ' с');
            $critical = $io !== 'yes' || $sql !== 'yes' || ($lag !== null && (int)$lag > 300);
            $warning = !$critical && ($lag === null || (int)$lag > 30);
            if ($critical || $warning) {
                $severity = $critical ? 'critical' : 'warning';
                $add(
                    $checks,
                    'server.mysql_replica',
                    'Репликация MySQL без отставания',
                    $value,
                    false,
                    $severity,
                    [
                        'title' => $critical ? 'Репликация MySQL остановлена или сильно отстаёт' : 'Репликация MySQL отстаёт',
                        'object' => 'SHOW REPLICA STATUS',
                        'evidence' => $value,
                        'recommendation' => 'Проверить потоки репликации (SHOW REPLICA STATUS), журналы MySQL и сеть между master и replica; устранить отставание до 30 с.',
                        'recheck' => 'SHOW REPLICA STATUS на сервере MySQL',
                    ],
                    $severity
                );
            } else {
                $add(
                    $checks,
                    'server.mysql_replica',
                    'Репликация MySQL без отставания',
                    $value,
                    true,
                    'info',
                    null,
                    'pass'
                );
            }
        }
    } else {
        $error = trim((string)($replica['error'] ?? 'SHOW REPLICA STATUS недоступен'));
        $add(
            $checks,
            'server.mysql_replica',
            'Репликация MySQL без отставания',
            'нет данных: ' . mb_substr($error, 0, 200),
            false,
            'info',
            null,
            'no_data',
            mb_substr($error, 0, 200)
        );
    }

    // 4. Владельцы, права и umask.
    $filesAssess = elv_report_server_files_assess($data);
    if ($filesAssess['status'] === 'warning') {
        $add(
            $checks,
            'server.files_ownership',
            'Права на файлах и umask в норме',
            $filesAssess['value'],
            false,
            'warning',
            [
                'title' => 'Слишком открытые права или umask на файлах сайта',
                'object' => 'DOCUMENT_ROOT, umask',
                'evidence' => $filesAssess['why'],
                'recommendation' => 'Убрать world-writable (chmod o-w) с каталогов и файлов сайта, владельца выставить по пользователю PHP, umask 0022 (или строже) в php-fpm/systemd/cron.',
                'recheck' => 'find . -perm -o+w; stat -c "%U:%G %a %n" по каталогам; umask',
            ],
            'warning'
        );
    } else {
        $add(
            $checks,
            'server.files_ownership',
            'Права на файлах и umask в норме',
            $filesAssess['value'],
            true,
            'info',
            null,
            'pass'
        );
    }

    // 5. Расписание cron.
    $cronInfo = elv_report_server_cron_info($data);
    if (!$cronInfo['available']) {
        $add(
            $checks,
            'server.cron_schedule',
            'Расписание cron получено',
            'нет данных: crontab -l и /etc/cron.d недоступны',
            false,
            'info',
            null,
            'no_data',
            'crontab -l и /etc/cron.d недоступны'
        );
    } elseif ($cronInfo['entries'] === 0) {
        $add(
            $checks,
            'server.cron_schedule',
            'Расписание cron получено',
            'задач cron нет: crontab пуст, /etc/cron.d пуст',
            false,
            'warning',
            [
                'title' => 'Задачи cron не найдены',
                'object' => 'crontab -l, /etc/cron.d',
                'evidence' => 'crontab -l и /etc/cron.d не содержат активных строк расписания',
                'recommendation' => 'Настроить запуск cron_events.php по расписанию (или перевести агенты на cron) и проверить журнал выполнения.',
                'recheck' => 'crontab -l; ls -la /etc/cron.d; журнал cron',
            ],
            'warning'
        );
    } else {
        $add(
            $checks,
            'server.cron_schedule',
            'Расписание cron получено',
            'задач: ' . $cronInfo['entries']
                . ($cronInfo['periodic_files'] !== [] ? ', файлы /etc/cron.d: ' . implode(', ', $cronInfo['periodic_files']) : ''),
            true,
            'info',
            null,
            'pass'
        );
    }

    // 6. Журнал cron.
    if ($cronInfo['logs'] === []) {
        $paths = $cronInfo['log_paths'] !== [] ? implode(', ', array_slice($cronInfo['log_paths'], 0, 4)) : 'пути не определены';
        $add(
            $checks,
            'server.cron_log',
            'Журнал cron обновляется',
            'журнал не найден (проверены: ' . $paths . ')',
            false,
            'warning',
            [
                'title' => 'Журнал выполнения cron не найден',
                'object' => $paths,
                'evidence' => 'ни один из кандидатов журнала cron не существует: ' . $paths,
                'recommendation' => 'Убедиться, что cron-задача пишет вывод в журнал (например db/logs/cron.log), и проверить, что задачи действительно выполняются.',
                'recheck' => 'check-server.php --out=… ; ls -la по журналу cron',
            ],
            'warning'
        );
    } elseif ($cronInfo['latest_log_minutes'] !== null && $cronInfo['latest_log_minutes'] > 2880) {
        $age = (int)$cronInfo['latest_log_minutes'];
        $add(
            $checks,
            'server.cron_log',
            'Журнал cron обновляется',
            'журнал не обновлялся ' . round($age / 60, 1) . ' ч',
            false,
            'warning',
            [
                'title' => 'Журнал cron давно не обновлялся',
                'object' => 'журнал cron',
                'evidence' => 'возраст последней записи ' . round($age / 60, 1) . ' ч',
                'recommendation' => 'Проверить, выполняются ли задачи cron и пишут ли они вывод в журнал; посмотреть системный журнал cron.',
                'recheck' => 'check-server.php --out=… ; tail журнала cron',
            ],
            'warning'
        );
    } else {
        $age = $cronInfo['latest_log_minutes'];
        $add(
            $checks,
            'server.cron_log',
            'Журнал cron обновляется',
            $age === null ? 'журнал найден, возраст не определён' : 'журнал обновлялся ' . (int)$age . ' мин назад',
            true,
            'info',
            null,
            'pass'
        );
    }

    // 7. SSH.
    $sshAssess = elv_report_server_ssh_assess($data);
    if ($sshAssess['status'] === 'not_applicable') {
        $add(
            $checks,
            'server.ssh',
            'SSH настроен безопасно',
            'не применимо: sshd_config не найден или недоступен',
            false,
            'info',
            null,
            'not_applicable',
            $sshAssess['why']
        );
    } elseif ($sshAssess['status'] === 'warning') {
        $passwordAuth = (string)($ssh['password_authentication'] ?? '—');
        $permitRoot = (string)($ssh['permit_root_login'] ?? '—');
        $value = 'PasswordAuthentication=' . $passwordAuth . ', PermitRootLogin=' . $permitRoot
            . ', pub_keys=' . (int)($ssh['pub_keys'] ?? 0)
            . ', authorized_keys=' . (!empty($ssh['authorized_keys_present']) ? 'да' : 'нет');
        $add(
            $checks,
            'server.ssh',
            'SSH настроен безопасно',
            $value,
            false,
            'warning',
            [
                'title' => 'SSH настроен небезопасно',
                'object' => '/etc/ssh/sshd_config',
                'evidence' => $sshAssess['why'] . ' (' . $value . ')',
                'recommendation' => 'Отключить вход по паролю (PasswordAuthentication no) и root (PermitRootLogin no), настроить вход по ключам и проверить доступ перед перезапуском sshd.',
                'recheck' => 'sshd -T | grep -Ei "passwordauthentication|permitrootlogin"',
            ],
            'warning'
        );
    } else {
        $add(
            $checks,
            'server.ssh',
            'SSH настроен безопасно',
            $sshAssess['why'],
            true,
            'info',
            null,
            'pass'
        );
    }

    // 8. Резервные копии.
    $checkedPaths = is_array($backups['checked_paths'] ?? null) ? $backups['checked_paths'] : [];
    $backupsAssess = elv_report_server_backups_assess($data);
    if ($checkedPaths === []) {
        $add(
            $checks,
            'server.backups',
            'Свежие резервные копии есть',
            'нет данных: пути бэкапов не переданы (--backup-path=)',
            false,
            'info',
            null,
            'no_data',
            'пути бэкапов не переданы (--backup-path=)'
        );
    } elseif ($backupsAssess['status'] === 'warning') {
        $add(
            $checks,
            'server.backups',
            'Свежие резервные копии есть',
            $backupsAssess['value'],
            false,
            'warning',
            [
                'title' => 'Свежих резервных копий не найдено',
                'object' => implode(', ', array_map('strval', $checkedPaths)),
                'evidence' => $backupsAssess['why'],
                'recommendation' => 'Настроить регулярное резервное копирование сайта и БД, хранить копии вне сервера и проверять восстановление на отдельной копии.',
                'recheck' => 'check-server.php --backup-path=… --out=… ; проверить дату последней копии',
            ],
            'warning'
        );
    } elseif ($backupsAssess['status'] === 'manual') {
        $add(
            $checks,
            'server.backups',
            'Свежие резервные копии есть',
            $backupsAssess['value'],
            false,
            'info',
            null,
            'info',
            $backupsAssess['why']
        );
    } else {
        $add(
            $checks,
            'server.backups',
            'Свежие резервные копии есть',
            $backupsAssess['value'],
            true,
            'info',
            null,
            'pass'
        );
    }

    return $checks;
}
