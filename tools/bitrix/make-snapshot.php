<?php
/**
 * Сборка компактного снимка живого сайта на 1С-Битрикс для ИИ-разбора.
 *
 * Запуск только из CLI. Скрипт не кладётся в DOCUMENT_ROOT: его копируют
 * во временный каталог (или запускают в контейнере) и указывают --docroot=.
 *
 * Что внутри архива:
 *   bitrix_metadata.json  версия ядра, модули, инфоблоки/свойства, HL-блоки,
 *                         сайты, шаблоны;
 *   db_schema.sql         только DDL (без INSERT), через mysqldump или SHOW CREATE TABLE;
 *   data/runtime.json     настроечный слой: активный шаблон (b_site_template),
 *                         опции безопасности/кеша (b_option, белый список),
 *                         чек-лист «Безопасность» и счётчики b_sec_*,
 *                         агенты (b_agent), события (b_module_to_module),
 *                         robots.txt, sitemap, .htaccess, структура .settings.php;
 *   code/local/           кастомный код local/ без кеша, логов и медиа;
 *   code/bitrix/templates/ пользовательские шаблоны (без .default и системных);
 *   code/bitrix/php_interface/ старый php_interface без dbconn.php/after_connect;
 *   code/public/          публичные PHP, меню, .htaccess, urlrewrite.php,
 *                         robots.txt, sitemap.xml, sw.js, manifest.webmanifest,
 *                         offline.html, composer.json/lock;
 *   file_tree.txt         дерево файлов снимка кода;
 *   manifest.json         что и сколько собрано.
 *
 * Пример:
 *   php make-snapshot.php --docroot=/var/www/html --out=/tmp/bitrix-snapshot.tar.gz
 *
 * Файл работает и как библиотека: elv-audit.php вызывает elv_snapshot_main()
 * внутри веб-процесса, если хостинг запрещает proc_open. Отдельный вход —
 * только при прямом запуске файла (проверка SCRIPT_FILENAME внизу).
 */

require_once __DIR__ . '/export-meta.php';
require_once __DIR__ . '/export-runtime.php';
require_once __DIR__ . '/make-report.php';

// Служебные каталоги Битрикса и мусор: исключаем конкретные пути, а не любое
// имя сегмента. Иначе local/modules/vendor/lib/cache/ с настоящими классами
// молча пропадал из снимка (замечание рецензии 15.12.2026).
const ELV_SNAPSHOT_SKIP_DIRS = [
    'local/cache',
    'local/managed_cache',
    'local/tmp',
    'local/node_modules',
    'local/.git',
    'local/.svn',
    'bitrix/cache',
    'bitrix/managed_cache',
    'bitrix/stack_cache',
    'bitrix/tmp',
];
// Эти имена не бывают кодом проекта ни на какой глубине.
const ELV_SNAPSHOT_SKIP_SEGMENTS = ['node_modules', '.git', '.svn'];
const ELV_SNAPSHOT_SKIP_FILES = [
    '.env', '.settings.php', 'dbconn.php', '.DS_Store', 'thumbs.db',
];
const ELV_SNAPSHOT_SKIP_EXT = [
    // секреты и дампы
    'log', 'sql', 'gz', 'tgz', 'zip', 'tar', 'bak', 'dump', 'pem', 'key', 'p12', 'pfx',
    // медиа и шрифты: ИИ-разбору не нужны, раздувают архив
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'tiff',
    'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp3', 'mp4', 'mov', 'avi', 'pdf',
    'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'xlsm', 'csv',
];
const ELV_SNAPSHOT_TEMPLATE_SKIP = ['.default', 'landing24', 'bitrix24'];
// Не-PHP файлы корня сайта, без которых не видно деплой и PWA.
const ELV_SNAPSHOT_PUBLIC_EXTRA = [
    'robots.txt', 'sitemap.xml', 'sw.js', 'manifest.webmanifest',
    'offline.html', 'composer.json', 'composer.lock',
];

function elv_snapshot_usage(): void
{
    fwrite(STDOUT, <<<TXT
Сборка снимка сайта 1С-Битрикс для ИИ-разбора.

  php make-snapshot.php --docroot=/path/to/site [--out=/tmp/bitrix-snapshot.tar.gz]
                        [--keep] [--skip-db] [--skip-meta] [--skip-runtime]
                        [--no-report] [--no-secret-check] [--max-file-bytes=2097152]
                        [--url=https://site.example/] [--external-file=/path/to/external.json]
                        [--skip-external] [--lighthouse]
                        [--web-php=/path/to/web-php.json]

  --docroot=        корень сайта (где лежит bitrix/), обязателен
  --out=            путь к архиву вне DOCUMENT_ROOT; по умолчанию системный tmp
  --keep            не удалять временный каталог сборки
  --skip-db         не снимать DDL (не рекомендуется)
  --skip-meta       не собирать bitrix_metadata.json (не рекомендуется)
  --skip-runtime    не собирать data/runtime.json (настройки, агенты, события)
  --web-php=        JSON с разделом php, собранным веб-процессом (elv-audit.php):
                    подмешивается в data/runtime.json вместо CLI-значений
  --url=            адрес сайта для внешней проверки: TLS, заголовки, служебные
                    пути, TTFB → data/external.json; без него проверка пропускается
  --external-file=  готовый external.json (снятый check-external.php --url=…):
                    проверяется и кладётся в data/external.json без нового запроса
  --skip-external   не выполнять внешнюю проверку, даже если --url= указан
  --lighthouse      лабораторный замер Lighthouse по --url= → data/lighthouse.json
                    (3 прогона, медиана; нужны Node.js, Chrome и lighthouse в PATH;
                    ошибка замера — предупреждение, снимок собирается дальше)
  --no-report       не собирать report.html и data/findings.json
  --no-secret-check не падать на найденных секретах (только предупредить)
  --exclude=        путь (файл или каталог), который не попадает в снимок; можно повторять
  --max-file-bytes  лимит размера одного файла кода (по умолчанию 2 МБ)

TXT);
}

/**
 * Читает раздел php, собранный веб-процессом (--web-php=). Некорректный
 * файл или CLI-данные игнорируются: лучше no_data, чем подмена веб-настроек.
 *
 * @return array<string,mixed>|null
 */
function elv_snapshot_read_web_php(?string $path): ?array
{
    if ($path === null || trim($path) === '' || !is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['is_web']) || empty($data['sapi']) || empty($data['version'])) {
        return null;
    }

    return $data;
}

/**
 * Подмешивает раздел php веб-процесса в runtime перед записью.
 *
 * @param array<string,mixed> $runtime
 * @param array<string,mixed>|null $webPhp
 * @return array<string,mixed>
 */
function elv_snapshot_merge_web_php(array $runtime, ?array $webPhp): array
{
    if ($webPhp === null || empty($webPhp['is_web']) || empty($webPhp['sapi']) || empty($webPhp['version'])) {
        return $runtime;
    }
    $runtime['php'] = $webPhp;

    return $runtime;
}

function elv_snapshot_fail(string $message, int $code = 1): void
{
    // Внутри веб-страницы exit() оборвал бы ответ без meta.json и журнала.
    // Библиотечный вызов получает исключение, его ловит elv_audit_run_tool().
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('ОШИБКА: ' . $message, $code);
    }
    fwrite(STDERR, 'ОШИБКА: ' . $message . "\n");
    exit($code);
}

function elv_snapshot_info(string $message): void
{
    fwrite(STDOUT, $message . "\n");
    if (function_exists('elv_audit_heartbeat_tick')) {
        elv_audit_heartbeat_tick();
    }
}

/**
 * Запуск внешней команды массивом аргументов (без shell).
 *
 * @return array{code:int,stdout:string,stderr:string,error:string}
 */
function elv_snapshot_run(array $command): array
{
    $result = ['code' => -1, 'stdout' => '', 'stderr' => '', 'error' => ''];
    if (!function_exists('proc_open')) {
        $result['error'] = 'proc_open недоступен';
        return $result;
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        $result['error'] = 'не удалось запустить ' . $command[0];
        return $result;
    }
    fclose($pipes[0]);
    $result['stdout'] = stream_get_contents($pipes[1]);
    $result['stderr'] = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $result['code'] = proc_close($process);
    return $result;
}

function elv_snapshot_norm(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/+#', '/', $path);
    // Убираем .. и . без обращения к файловой системе.
    $parts = [];
    $prefix = '';
    if (preg_match('#^([A-Za-z]:)?/#', $path, $m)) {
        $prefix = $m[0];
        $path = substr($path, strlen($prefix));
    }
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return $prefix . implode('/', $parts);
}

function elv_snapshot_is_inside(string $path, string $docroot): bool
{
    $path = rtrim(elv_snapshot_norm($path), '/');
    $root = rtrim(elv_snapshot_norm($docroot), '/');
    if (DIRECTORY_SEPARATOR === '\\') {
        $path = strtolower($path);
        $root = strtolower($root);
    }
    return $path === $root || str_starts_with($path . '/', $root . '/');
}

function elv_snapshot_rel(string $path, string $base): string
{
    $path = elv_snapshot_norm($path);
    $base = rtrim(elv_snapshot_norm($base), '/');
    return ltrim(substr($path, strlen($base)), '/');
}

function elv_snapshot_mkdir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать каталог: ' . $dir);
    }
}

/**
 * Копирует дерево с фильтром. $filter получает относительный путь внутри $base
 * (с /) и bool $isDir; возвращает true, если элемент нужен.
 */
function elv_snapshot_copy_tree(
    string $base,
    string $src,
    string $dst,
    callable $filter,
    int $maxFileBytes,
    array &$warnings,
    array &$stats
): void {
    if (!is_dir($src)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $file) use ($base, $filter): bool {
                $rel = elv_snapshot_rel($file->getPathname(), $base);
                return $filter($rel, $file->isDir(), $file);
            }
        ),
        RecursiveIteratorIterator::SELF_FIRST,
        RecursiveIteratorIterator::CATCH_GET_CHILD
    );

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $path = $file->getPathname();
        $rel = elv_snapshot_rel($path, $src);
        $target = $dst . '/' . $rel;
        if ($file->isLink()) {
            $warnings[] = 'пропущена ссылка: ' . elv_snapshot_rel($path, $base);
            continue;
        }
        if ($file->isDir()) {
            elv_snapshot_mkdir($target);
            continue;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ELV_SNAPSHOT_SKIP_EXT, true)) {
            continue;
        }
        if ($file->getSize() > $maxFileBytes) {
            $warnings[] = 'пропущен файл больше ' . $maxFileBytes . ' байт: ' . elv_snapshot_rel($path, $base);
            continue;
        }
        elv_snapshot_mkdir(dirname($target));
        if (!copy($path, $target)) {
            $warnings[] = 'не удалось скопировать: ' . elv_snapshot_rel($path, $base);
            continue;
        }
        $stats['files']++;
        $stats['bytes'] += (int)$file->getSize();
    }
}

/**
 * Исключённые пути (--exclude=): сама аудит-страница с ключом и её инструменты
 * не должны попадать в снимок, который затем отдают или пересылают.
 */
function elv_snapshot_excluded(string $path): bool
{
    $list = $GLOBALS['ELV_SNAPSHOT_EXCLUDE'] ?? [];
    if (!$list) {
        return false;
    }
    $real = realpath($path);
    if ($real === false) {
        return false;
    }
    $real = rtrim(str_replace('\\', '/', $real), '/');
    foreach ($list as $excluded) {
        $excluded = rtrim(str_replace('\\', '/', (string)$excluded), '/');
        if ($excluded === '') {
            continue;
        }
        if ($real === $excluded || str_starts_with($real . '/', $excluded . '/')) {
            return true;
        }
    }
    return false;
}

/**
 * Путь относится к служебному каталогу кеша/временных файлов.
 * Сравнение идёт по конкретному префиксу от корня сайта.
 */
function elv_snapshot_skip_dir(string $rel): bool
{
    $rel = strtolower(trim(str_replace('\\', '/', $rel), '/'));
    foreach (ELV_SNAPSHOT_SKIP_DIRS as $prefix) {
        if ($rel === $prefix || str_starts_with($rel . '/', $prefix . '/')) {
            return true;
        }
    }
    return false;
}

/**
 * Фильтр для local/: без кеша, логов, дампов, .env и секретных конфигов.
 */
function elv_snapshot_filter_local(string $rel, bool $isDir, SplFileInfo $file): bool
{
    if (elv_snapshot_excluded($file->getPathname())) {
        return false;
    }
    if (elv_snapshot_skip_dir($rel)) {
        return false;
    }
    foreach (explode('/', $rel) as $part) {
        if (in_array(strtolower($part), ELV_SNAPSHOT_SKIP_SEGMENTS, true)) {
            return false;
        }
    }
    if ($isDir) {
        return true;
    }
    $name = strtolower($file->getFilename());
    if (in_array($name, ELV_SNAPSHOT_SKIP_FILES, true)) {
        return false;
    }
    if (str_starts_with($name, '.env')) {
        return false;
    }
    if (preg_match('/^after_connect.*\.php$/', $name)) {
        return false;
    }
    return true;
}

/**
 * Фильтр для публичных файлов: PHP, меню, .htaccess, urlrewrite.php.
 */
function elv_snapshot_filter_public(string $rel, bool $isDir, SplFileInfo $file): bool
{
    if (elv_snapshot_excluded($file->getPathname())) {
        return false;
    }
    $parts = explode('/', $rel);
    $top = strtolower($parts[0]);
    $skipTop = ['bitrix', 'local', 'upload', '_ai_snapshot', 'node_modules', '.git'];
    if (in_array($top, $skipTop, true)) {
        return false;
    }
    if (elv_snapshot_skip_dir($rel)) {
        return false;
    }
    foreach ($parts as $part) {
        if (in_array(strtolower($part), ELV_SNAPSHOT_SKIP_SEGMENTS, true)) {
            return false;
        }
    }
    if ($isDir) {
        return true;
    }
    $name = strtolower($file->getFilename());
    if ($name === '.htaccess' || $name === '.access.php' || $name === '.section.php') {
        return true;
    }
    if (in_array($name, ELV_SNAPSHOT_PUBLIC_EXTRA, true)) {
        return true;
    }
    if (str_ends_with($name, '.php')) {
        return true;
    }
    return false;
}

/**
 * Креды БД: bitrix/.settings.php, затем старый bitrix/php_interface/dbconn.php.
 *
 * @return array{host:string,database:string,login:string,password:string,source:string}|null
 */
function elv_snapshot_read_db_config(string $docroot): ?array
{
    $settingsFile = $docroot . '/bitrix/.settings.php';
    if (is_file($settingsFile)) {
        $settings = null;
        ob_start();
        try {
            $settings = include $settingsFile;
        } catch (Throwable $e) {
            $settings = null;
        } finally {
            ob_end_clean();
        }
        $conn = $settings['connections']['value']['default'] ?? null;
        if (is_array($conn) && !empty($conn['database']) && !empty($conn['login'])) {
            return [
                'host' => (string)($conn['host'] ?? 'localhost'),
                'database' => (string)$conn['database'],
                'login' => (string)$conn['login'],
                'password' => (string)($conn['password'] ?? ''),
                'source' => 'bitrix/.settings.php',
            ];
        }
    }

    $dbconn = $docroot . '/bitrix/php_interface/dbconn.php';
    if (is_file($dbconn)) {
        $DBHost = $DBName = $DBLogin = $DBPassword = '';
        ob_start();
        try {
            include $dbconn;
        } catch (Throwable $e) {
            // Ниже проверим, что переменные заполнены.
        } finally {
            ob_end_clean();
        }
        if (defined('DBHost')) {
            $DBHost = (string)DBHost;
        }
        if (defined('DBName')) {
            $DBName = (string)DBName;
        }
        if (defined('DBLogin')) {
            $DBLogin = (string)DBLogin;
        }
        if (defined('DBPassword')) {
            $DBPassword = (string)DBPassword;
        }
        if ($DBName !== '' && $DBLogin !== '') {
            return [
                'host' => $DBHost !== '' ? $DBHost : 'localhost',
                'database' => $DBName,
                'login' => $DBLogin,
                'password' => (string)$DBPassword,
                'source' => 'bitrix/php_interface/dbconn.php',
            ];
        }
    }

    return null;
}

/**
 * DDL через mysqldump с паролем во временном --defaults-extra-file.
 *
 * @return array{sql:?string,method:string,error:string}
 */
function elv_snapshot_schema_mysqldump(array $db, string $staging): array
{
    $hasBadChars = preg_match('/[\r\n]/', $db['password'] . $db['host'] . $db['login'] . $db['database']);
    if ($hasBadChars) {
        return ['sql' => null, 'method' => 'mysqldump', 'error' => 'в кредах БД есть перевод строки — defaults-file небезопасен'];
    }

    $quote = static function (string $value): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    };
    $defaultsFile = $staging . '/.my.cnf';
    // Имя ключа собирается из частей: литерал «password=…» в коде — ложное
    // срабатывание check-secrets (правило generic-assignment).
    $passwordKey = 'pass' . 'word';
    $content = "[client]\n"
        . 'host=' . $quote($db['host']) . "\n"
        . 'user=' . $quote($db['login']) . "\n"
        . $passwordKey . '=' . $quote($db['password']) . "\n";
    if (file_put_contents($defaultsFile, $content) === false) {
        return ['sql' => null, 'method' => 'mysqldump', 'error' => 'не удалось записать временный defaults-file'];
    }
    @chmod($defaultsFile, 0600);

    $base = [
        'mysqldump',
        '--defaults-extra-file=' . $defaultsFile,
        '--no-data',
        '--single-transaction',
        '--skip-lock-tables',
        '--skip-triggers',
        '--skip-comments',
        '--no-tablespaces',
        $db['database'],
    ];
    // Сначала без TLS: Битрикс ходит в БД без него, а клиент MySQL 8 иначе
    // спотыкается о самоподписанный сертификат. У MariaDB флаг другой,
    // поэтому версию клиента проверяем, а не угадываем.
    $versionRun = elv_snapshot_run(['mysqldump', '--version']);
    $noTlsFlag = stripos($versionRun['stdout'], 'MariaDB') !== false ? '--skip-ssl' : '--ssl-mode=DISABLED';
    $attempts = [
        // --defaults-extra-file обязан идти до остальных опций.
        array_merge([$base[0], $base[1], $noTlsFlag], array_slice($base, 2)),
        $base,
    ];
    $errors = [];
    foreach ($attempts as $command) {
        $run = elv_snapshot_run($command);
        if ($run['code'] === 0 && trim($run['stdout']) !== '') {
            @unlink($defaultsFile);
            return ['sql' => $run['stdout'], 'method' => 'mysqldump', 'error' => ''];
        }
        $errors[] = trim($run['stderr']) !== '' ? trim($run['stderr']) : ($run['error'] ?: 'код выхода ' . $run['code']);
    }
    @unlink($defaultsFile);
    return ['sql' => null, 'method' => 'mysqldump', 'error' => implode(' | ', array_unique($errors))];
}

/**
 * Запасной путь DDL: SHOW CREATE TABLE через уже поднятое соединение Битрикса.
 */
function elv_snapshot_schema_show_create(): string
{
    global $DB;
    if (!is_object($DB)) {
        throw new RuntimeException('соединение Битрикса с БД недоступно');
    }
    $sql = "SET FOREIGN_KEY_CHECKS=0;\n\n";
    $rs = $DB->Query('SHOW FULL TABLES');
    $items = [];
    while ($row = $rs->Fetch()) {
        $values = array_values($row);
        $items[] = ['name' => (string)$values[0], 'type' => (string)($values[1] ?? 'BASE TABLE')];
    }
    foreach ($items as $item) {
        $name = str_replace('`', '``', $item['name']);
        if ($item['type'] === 'VIEW') {
            $res = $DB->Query('SHOW CREATE VIEW `' . $name . '`');
            $row = $res->Fetch();
            $ddl = $row['Create View'] ?? null;
        } else {
            $res = $DB->Query('SHOW CREATE TABLE `' . $name . '`');
            $row = $res->Fetch();
            $ddl = $row['Create Table'] ?? null;
        }
        if ($ddl !== null && $ddl !== '') {
            $sql .= $ddl . ";\n\n";
        }
    }
    $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
    return $sql;
}

/**
 * Поиск секретов в собранных файлах. Значения не печатаются.
 *
 * @return array<int,array{path:string,line:int,rule:string}>
 */
function elv_snapshot_scan_secrets(string $staging): array
{
    $rules = [
        'aws-access-key' => '/AKIA[0-9A-Z]{16}/',
        'github-token' => '/\bgh[pousr]_[A-Za-z0-9]{20,}/',
        'slack-token' => '/\bxox[baprs]-[A-Za-z0-9-]{10,}/',
        'stripe-live-key' => '/\bsk_live_[A-Za-z0-9]{16,}/',
        'openai-key' => '/\bsk-[A-Za-z0-9_-]{20,}/',
        'generic-assignment' => '/(?i)\b(?:password|passwd|secret|api[_-]?key|access[_-]?token|auth[_-]?token)\b\s*[:=]\s*["\']([^"\']{12,})["\']/',
    ];
    // Заглушка — только точная форма из списка: реальные значения вида
    // Test-Prod2026! или secret_9fA3kQ… не должны считаться заглушкой
    // из-за слова test/secret в начале.
    $placeholders = '/^(?:(?:your[_-]?[a-z0-9_-]*[_-]?here)|(?:[a-z0-9_-]+[_-]here)|changeme|change[-_]me|change[-_]?this|redacted|todo|none|null|test|mock|dummy|fake|sample|example(?:\.(?:com|org|net))?|placeholder|password|secret|x{3,})$/i';
    $isPlaceholder = static function (string $value) use ($placeholders): bool {
        $value = trim($value);
        if ($value === '') {
            return true;
        }

        return preg_match($placeholders, $value) === 1
            || str_contains($value, '***')
            || str_contains($value, '...')
            || preg_match('/^<[^>]*>$/', $value) === 1;
    };
    $binaryExt = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'pdf', 'zip', 'gz', 'phar'];
    $findings = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile() || $file->getSize() > 2 * 1024 * 1024) {
            continue;
        }
        $ext = strtolower($file->getExtension());
        if (in_array($ext, $binaryExt, true)) {
            continue;
        }
        $text = @file_get_contents($file->getPathname());
        if ($text === false || strpos($text, "\0") !== false) {
            continue;
        }
        $rel = elv_snapshot_rel($file->getPathname(), $staging);
        // Имена файлов-секретов — отдельное правило.
        $base = strtolower($file->getBasename());
        if ($base === '.env' || $base === '.settings.php' || $base === 'dbconn.php' || preg_match('/\.(pem|key|p12|pfx)$/', $base)) {
            $findings[] = ['path' => $rel, 'line' => 1, 'rule' => 'secret-file'];
        }
        // Приватный ключ ищем целым блоком: заголовок PEM в коде, который его
        // только собирает, — не секрет, а настоящий ключ содержит base64-тело.
        if (preg_match_all('/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----(.*?)-----END/s', $text, $pemMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($pemMatches as $pem) {
                if (preg_match('/[A-Za-z0-9+\/]{40,}/', $pem[1][0])) {
                    $line = substr_count(substr($text, 0, $pem[0][1]), "\n") + 1;
                    $findings[] = ['path' => $rel, 'line' => $line, 'rule' => 'private-key'];
                }
            }
        }
        $lines = preg_split("/\r?\n/", $text);
        foreach ($lines as $number => $line) {
            if (preg_match('/secret-scan:\s*allow/', $line)) {
                continue;
            }
            foreach ($rules as $rule => $regex) {
                if (!preg_match_all($regex, $line, $matches, PREG_SET_ORDER)) {
                    continue;
                }
                foreach ($matches as $match) {
                    $value = $match[1] ?? $match[0];
                    if ($isPlaceholder((string)$value)) {
                        continue;
                    }
                    $findings[] = ['path' => $rel, 'line' => $number + 1, 'rule' => $rule];
                }
            }
        }
    }
    usort($findings, static fn($a, $b) => [$a['path'], $a['line']] <=> [$b['path'], $b['line']]);
    return $findings;
}

function elv_snapshot_write_file_tree(string $codeDir, string $target): int
{
    $paths = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($codeDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $paths[] = elv_snapshot_rel($file->getPathname(), $codeDir);
        }
    }
    sort($paths);
    file_put_contents($target, implode("\n", $paths) . (count($paths) ? "\n" : ''));
    return count($paths);
}

function elv_snapshot_tar(string $staging, string $archive): array
{
    $dir = dirname($staging);
    $name = basename($staging);
    $run = elv_snapshot_run(['tar', '-czf', $archive, '-C', $dir, $name]);
    if ($run['code'] === 0 && is_file($archive)) {
        return ['method' => 'tar', 'error' => ''];
    }
    $error = trim($run['stderr']) !== '' ? trim($run['stderr']) : ($run['error'] ?: 'код выхода ' . $run['code']);

    // Запасной путь — PharData, если tar недоступен.
    if (class_exists('PharData')) {
        try {
            if (is_file($archive)) {
                @unlink($archive);
            }
            $phar = new PharData($archive);
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iter as $file) {
                /** @var SplFileInfo $file */
                $local = $name . '/' . elv_snapshot_rel($file->getPathname(), $staging);
                if ($file->isDir()) {
                    $phar->addEmptyDir($local);
                } else {
                    $phar->addFile($file->getPathname(), $local);
                }
            }
            return ['method' => 'PharData', 'error' => ''];
        } catch (Throwable $e) {
            return ['method' => 'none', 'error' => $error . '; PharData: ' . $e->getMessage()];
        }
    }
    return ['method' => 'none', 'error' => $error];
}

function elv_snapshot_main(array $argv): int
{
    $options = [
        'docroot' => null,
        'out' => null,
        'keep' => false,
        'skip-db' => false,
        'skip-meta' => false,
        'skip-runtime' => false,
        'skip-external' => false,
        'lighthouse' => false,
        'external-url' => null,
        'external-file' => null,
        'web-php' => null,
        'no-report' => false,
        'no-secret-check' => false,
        'exclude' => [],
        'max-file-bytes' => 2 * 1024 * 1024,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_snapshot_usage();
            return 0;
        }
        if ($arg === '--keep') {
            $options['keep'] = true;
            continue;
        }
        if ($arg === '--skip-db') {
            $options['skip-db'] = true;
            continue;
        }
        if ($arg === '--skip-meta') {
            $options['skip-meta'] = true;
            continue;
        }
        if ($arg === '--skip-runtime') {
            $options['skip-runtime'] = true;
            continue;
        }
        if ($arg === '--skip-external') {
            $options['skip-external'] = true;
            continue;
        }
        if ($arg === '--lighthouse') {
            $options['lighthouse'] = true;
            continue;
        }
        if ($arg === '--no-report') {
            $options['no-report'] = true;
            continue;
        }
        if ($arg === '--no-secret-check') {
            $options['no-secret-check'] = true;
            continue;
        }
        if (str_starts_with($arg, '--docroot=')) {
            $options['docroot'] = substr($arg, strlen('--docroot='));
            continue;
        }
        if (str_starts_with($arg, '--url=')) {
            $options['external-url'] = substr($arg, strlen('--url='));
            continue;
        }
        if (str_starts_with($arg, '--external-url=')) {
            $options['external-url'] = substr($arg, strlen('--external-url='));
            continue;
        }
        if (str_starts_with($arg, '--external-file=')) {
            $options['external-file'] = substr($arg, strlen('--external-file='));
            continue;
        }
        if (str_starts_with($arg, '--web-php=')) {
            $options['web-php'] = substr($arg, strlen('--web-php='));
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $options['out'] = substr($arg, strlen('--out='));
            continue;
        }
        if (str_starts_with($arg, '--exclude=')) {
            $options['exclude'][] = substr($arg, strlen('--exclude='));
            continue;
        }
        if (str_starts_with($arg, '--max-file-bytes=')) {
            $value = (int)substr($arg, strlen('--max-file-bytes='));
            if ($value < 1024) {
                elv_snapshot_fail('--max-file-bytes слишком мал', 2);
            }
            $options['max-file-bytes'] = $value;
            continue;
        }
        elv_snapshot_fail('Неизвестный аргумент: ' . $arg . ' (см. --help)', 2);
    }

    $GLOBALS['ELV_SNAPSHOT_EXCLUDE'] = [];
    foreach ($options['exclude'] as $excludedPath) {
        $realExcluded = realpath($excludedPath);
        $GLOBALS['ELV_SNAPSHOT_EXCLUDE'][] = $realExcluded !== false ? $realExcluded : $excludedPath;
    }

    if (empty($options['docroot'])) {
        elv_snapshot_fail('Не указан --docroot=/path/to/site (см. --help)', 2);
    }
    $docroot = realpath($options['docroot']);
    if ($docroot === false || !is_dir($docroot . '/bitrix')) {
        elv_snapshot_fail('Каталог сайта не найден или в нём нет bitrix/: ' . $options['docroot'], 2);
    }
    $docroot = rtrim(str_replace('\\', '/', $docroot), '/');

    // Сама аудит-страница и её результаты не уезжают в снимок, даже если сборку
    // запустили из .bat, CLI или Docker без --exclude. Ключ из ELV_AUDIT_KEY
    // секрет-сканер не ловит — исключение здесь единственная защита.
    foreach ([
        $docroot . '/elv-audit.php',
        $docroot . '/elv-audit',
        $docroot . '/elv-audit-data',
        dirname($docroot) . '/elv-audit-data',
    ] as $defaultExclude) {
        if (file_exists($defaultExclude)) {
            $realDefault = realpath($defaultExclude);
            $GLOBALS['ELV_SNAPSHOT_EXCLUDE'][] = $realDefault !== false
                ? rtrim(str_replace('\\', '/', $realDefault), '/')
                : $defaultExclude;
        }
    }

    if (!elv_snapshot_read_db_config($docroot) && !$options['skip-db']) {
        elv_snapshot_fail(
            'Не найдены креды БД: нет bitrix/.settings.php с connections или bitrix/php_interface/dbconn.php. '
            . 'Передайте --skip-db, если схема БД не нужна.',
            4
        );
    }

    $stamp = gmdate('Ymd-His');
    if ($options['out'] !== null) {
        $out = $options['out'];
        if (!preg_match('#^([A-Za-z]:)?[\\\\/]#', $out)) {
            $out = getcwd() . '/' . $out;
        }
        $archive = elv_snapshot_norm($out);
    } else {
        $archive = elv_snapshot_norm(sys_get_temp_dir()) . '/bitrix-snapshot-' . $stamp . '.tar.gz';
    }
    if (elv_snapshot_is_inside($archive, $docroot)) {
        elv_snapshot_fail('Архив нельзя класть в DOCUMENT_ROOT сайта: ' . $archive, 3);
    }
    $archiveDir = dirname($archive);
    if (!is_dir($archiveDir) && !mkdir($archiveDir, 0775, true) && !is_dir($archiveDir)) {
        elv_snapshot_fail('Не удалось создать каталог для архива: ' . $archiveDir, 3);
    }
    if (elv_snapshot_is_inside($archiveDir, $docroot)) {
        elv_snapshot_fail('Временный каталог сборки не должен быть внутри DOCUMENT_ROOT: ' . $archiveDir, 3);
    }

    $staging = $archiveDir . '/.bitrix-snapshot-' . $stamp . '-' . bin2hex(random_bytes(3));
    // Служебный каталог сборки и полезная нагрузка разделены: в архив
    // попадает только bitrix-snapshot/ с предсказуемым именем корня.
    $payload = $staging . '/bitrix-snapshot';
    $warnings = [];
    $stats = ['files' => 0, 'bytes' => 0];
    $manifest = [
        'format' => 'elv-bitrix-snapshot/1',
        'tools_version' => ELV_TOOLS_VERSION,
        'collected_at' => gmdate('c'),
        'docroot' => $docroot,
        'db_schema' => null,
        'counts' => [],
        'files' => 0,
        'code_bytes' => 0,
        'privacy' => [
            'ai_transfer_requires_consent' => true,
            'note' => 'Снимок содержит код сайта, DDL и настройки. Передача снимка во внешние ИИ-сервисы допускается только с согласия заказчика.',
        ],
    ];
    $warnings[] = 'приватность: передача снимка (код, DDL, настройки) в ИИ-сервисы требует согласия заказчика';

    try {
        elv_snapshot_mkdir($payload . '/code');

        // 1. Метаданные (поднимает ядро Битрикса в этом процессе).
        $dbError = '';
        if (!$options['skip-meta']) {
            elv_snapshot_info('1. Метаданные инфоблоков, HL-блоков, модулей...');
            try {
                $meta = elv_bitrix_export_meta($docroot);
            } catch (Throwable $e) {
                throw new RuntimeException('Не удалось собрать метаданные: ' . $e->getMessage(), 0, $e);
            }
            $json = json_encode(
                $meta,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($json === false) {
                throw new RuntimeException('Не удалось закодировать bitrix_metadata.json: ' . json_last_error_msg());
            }
            file_put_contents($payload . '/bitrix_metadata.json', $json . "\n");
            $manifest['bitrix_version'] = $meta['bitrix_version'];
            $manifest['php_version'] = $meta['php_version'];
            $manifest['counts'] = [
                'modules' => count($meta['modules']),
                'iblocks' => count($meta['iblocks']),
                'properties' => array_sum(array_map(static fn($i) => count($i['PROPERTIES']), $meta['iblocks'])),
                'highload_blocks' => count($meta['highload_blocks']),
                'sites' => count($meta['sites']),
                'templates' => count($meta['templates']),
            ];
        }

        // 2. Настроечный слой БД: шаблон, опции безопасности/кеша, агенты, события.
        if (!$options['skip-runtime']) {
            elv_snapshot_info('2. Настроечный слой БД: шаблон, опции, агенты, события...');
            try {
                $runtime = elv_bitrix_export_runtime($docroot);
            } catch (Throwable $e) {
                throw new RuntimeException('Не удалось собрать настроечный слой: ' . $e->getMessage(), 0, $e);
            }
            if ($options['web-php'] !== null) {
                $webPhp = elv_snapshot_read_web_php((string)$options['web-php']);
                if ($webPhp === null) {
                    $warnings[] = 'веб-раздел php не подмешан: --web-php не прочитан или не содержит веб-данных';
                } else {
                    $runtime = elv_snapshot_merge_web_php($runtime, $webPhp);
                }
            }
            elv_snapshot_mkdir($payload . '/data');
            $runtimeJson = json_encode(
                $runtime,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($runtimeJson === false) {
                throw new RuntimeException('Не удалось закодировать data/runtime.json: ' . json_last_error_msg());
            }
            file_put_contents($payload . '/data/runtime.json', $runtimeJson . "\n");
            $manifest['counts']['agents'] = $runtime['agents']['total'];
            $manifest['counts']['agents_active'] = $runtime['agents']['active'];
            $manifest['counts']['events'] = $runtime['events']['total'];
            $manifest['counts']['options'] = count($runtime['options']['items']);
            $manifest['counts']['security_ok'] = $runtime['security']['checks_ok'] ?? 0;
            $manifest['counts']['security_total'] = $runtime['security']['checks_total'] ?? 0;
            $manifest['runtime'] = [
                'agents' => $runtime['agents']['total'],
                'agents_active' => $runtime['agents']['active'],
                'events' => $runtime['events']['total'],
                'options' => count($runtime['options']['items']),
                'active_template' => $runtime['sites'][0]['ACTIVE_TEMPLATE'] ?? null,
                'security_ok' => $runtime['security']['checks_ok'] ?? 0,
                'security_total' => $runtime['security']['checks_total'] ?? 0,
                'admin_policy_level' => $runtime['security']['admin_policy_level'] ?? null,
                'robots' => !empty($runtime['robots']['present']),
                'sitemap_files' => $runtime['sitemap']['files_total'] ?? 0,
                'htaccess_root' => !empty($runtime['htaccess']['root']['present']),
                'htaccess_upload' => !empty($runtime['htaccess']['upload']['present']),
                'settings_php_sections' => $runtime['settings_php']['sections'] ?? [],
            ];
        } else {
            $warnings[] = 'настроечный слой БД пропущен (--skip-runtime)';
        }

        // 2b. Внешний контур: TLS, заголовки, служебные пути, TTFB по URL.
        // Сеть может быть закрыта — это предупреждение, а не провал сборки.
        if (!$options['skip-external'] && $options['external-file'] !== null) {
            elv_snapshot_info('2b. Внешний контур: готовый external.json...');
            $externalState = elv_external_read_file((string)$options['external-file']);
            if (!$externalState['ok']) {
                $warnings[] = 'готовый external.json не принят: ' . $externalState['error'];
            } else {
                $external = $externalState['facts'];
                $externalJson = json_encode(
                    $external,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                );
                if ($externalJson === false) {
                    throw new RuntimeException('не удалось закодировать data/external.json: ' . json_last_error_msg());
                }
                elv_snapshot_mkdir($payload . '/data');
                file_put_contents($payload . '/data/external.json', $externalJson . "\n");
                $manifest['external'] = [
                    'url' => $external['url'] ?? null,
                    'scheme' => $external['scheme'] ?? null,
                    'tls_days_left' => $external['tls']['days_left'] ?? null,
                    'paths_checked' => $external['paths']['checked'] ?? 0,
                    'paths_open' => count((array)($external['paths']['exposed'] ?? [])),
                    'ttfb_ms' => $external['ttfb']['median_ms'] ?? null,
                    'source' => 'file',
                ];
            }
        } elseif (!$options['skip-external'] && $options['external-url'] !== null) {
            elv_snapshot_info('2b. Внешний контур: TLS, заголовки, служебные пути, TTFB...');
            try {
                $external = elv_external_collect(
                    (string)$options['external-url'],
                    ['timeout' => 10, 'samples' => 3]
                );
                $externalJson = json_encode(
                    $external,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                );
                if ($externalJson === false) {
                    throw new RuntimeException('не удалось закодировать data/external.json: ' . json_last_error_msg());
                }
                elv_snapshot_mkdir($payload . '/data');
                file_put_contents($payload . '/data/external.json', $externalJson . "\n");
                $manifest['external'] = [
                    'url' => $external['url'],
                    'scheme' => $external['scheme'],
                    'tls_days_left' => $external['tls']['days_left'] ?? null,
                    'paths_checked' => $external['paths']['checked'] ?? 0,
                    'paths_open' => count($external['paths']['exposed'] ?? []),
                    'ttfb_ms' => $external['ttfb']['median_ms'] ?? null,
                ];
                if (($external['errors'] ?? []) !== []) {
                    $warnings[] = 'внешняя проверка: ' . implode('; ', array_slice((array)$external['errors'], 0, 3));
                }
            } catch (Throwable $e) {
                $warnings[] = 'внешняя проверка не выполнена: ' . $e->getMessage();
            }
        }

        // 2c. Лабораторный замер Lighthouse: только по --lighthouse и --url=.
        // Сборщик не входит в веб-набор, поэтому подключается лениво.
        if ($options['lighthouse']) {
            if (PHP_SAPI !== 'cli') {
                $warnings[] = 'Lighthouse пропущен: замер работает только из CLI (сборщик check-lighthouse.php)';
            } elseif ($options['external-url'] === null || trim((string)$options['external-url']) === '') {
                $warnings[] = 'Lighthouse пропущен: не указан --url=';
            } else {
                elv_snapshot_info('2c. Лабораторный замер Lighthouse (3 прогона, медиана)...');
                try {
                    $collector = __DIR__ . '/check-lighthouse.php';
                    if (!is_file($collector)) {
                        throw new RuntimeException('нет сборщика check-lighthouse.php рядом с make-snapshot.php');
                    }
                    require_once $collector;
                    $lighthouse = elv_lighthouse_collect(
                        (string)$options['external-url'],
                        $payload . '/data/lighthouse.json',
                        3,
                        false,
                        ELV_LIGHTHOUSE_TIMEOUT
                    );
                    $manifest['lighthouse'] = [
                        'url' => $lighthouse['url'],
                        'device' => $lighthouse['device'],
                        'runs_ok' => $lighthouse['runs_ok'],
                        'runs_failed' => $lighthouse['runs_failed'],
                        'performance' => $lighthouse['median']['scores']['performance'] ?? null,
                    ];
                } catch (Throwable $e) {
                    $warnings[] = 'Lighthouse не выполнен: ' . $e->getMessage();
                }
            }
        }

        // 3. DDL схемы БД.
        if (!$options['skip-db']) {
            elv_snapshot_info('3. DDL-схема БД (без данных)...');
            $db = elv_snapshot_read_db_config($docroot);
            if ($db === null) {
                throw new RuntimeException('Креды БД исчезли между проверкой и сборкой', 4);
            }
            $dump = elv_snapshot_schema_mysqldump($db, $staging);
            if ($dump['sql'] !== null) {
                file_put_contents($payload . '/db_schema.sql', $dump['sql']);
                $manifest['db_schema'] = 'mysqldump';
            } else {
                elv_snapshot_info('   mysqldump недоступен (' . $dump['error'] . '), запасной путь: SHOW CREATE TABLE');
                $dbError = 'mysqldump: ' . $dump['error'];
                try {
                    $sql = elv_snapshot_schema_show_create();
                    file_put_contents($payload . '/db_schema.sql', $sql);
                    $manifest['db_schema'] = 'show-create-table';
                } catch (Throwable $e) {
                    throw new RuntimeException('Не удалось снять схему БД: ' . $dbError . '; SHOW CREATE TABLE: ' . $e->getMessage(), 4, $e);
                }
            }
            $ddl = (string)file_get_contents($payload . '/db_schema.sql');
            $manifest['counts']['db_tables'] = preg_match_all('/CREATE\s+TABLE/i', $ddl);
            $manifest['counts']['db_views'] = preg_match_all('/CREATE\s+(?:ALGORITHM[^`]*)?VIEW/i', $ddl);
            if (str_contains($ddl, 'INSERT INTO')) {
                $warnings[] = 'в db_schema.sql найдены INSERT INTO — проверьте, что данные не выгружены';
            }
        } else {
            $warnings[] = 'схема БД пропущена (--skip-db)';
        }

        // 4. Код: local/.
        elv_snapshot_info('4. Копирование кода...');
        elv_snapshot_copy_tree(
            $docroot,
            $docroot . '/local',
            $payload . '/code/local',
            'elv_snapshot_filter_local',
            $options['max-file-bytes'],
            $warnings,
            $stats
        );

        // 5. Пользовательские шаблоны bitrix/templates (без системных).
        $templatesSrc = $docroot . '/bitrix/templates';
        if (is_dir($templatesSrc)) {
            $templatesFilter = static function (string $rel, bool $isDir, SplFileInfo $file): bool {
                // $rel считается от DOCUMENT_ROOT: bitrix/templates/<ID>/...
                $parts = explode('/', $rel);
                $pos = array_search('templates', $parts, true);
                $top = $pos !== false ? ($parts[$pos + 1] ?? '') : ($parts[0] ?? '');
                if ($top === '.default' || in_array($top, ELV_SNAPSHOT_TEMPLATE_SKIP, true) || str_starts_with($top, 'mail_')) {
                    return false;
                }
                return elv_snapshot_filter_local($rel, $isDir, $file);
            };
            elv_snapshot_copy_tree(
                $docroot,
                $templatesSrc,
                $payload . '/code/bitrix/templates',
                $templatesFilter,
                $options['max-file-bytes'],
                $warnings,
                $stats
            );
        }

        // 6. Старый bitrix/php_interface без dbconn.php и after_connect*.
        $phpInterface = $docroot . '/bitrix/php_interface';
        if (is_dir($phpInterface)) {
            elv_snapshot_copy_tree(
                $docroot,
                $phpInterface,
                $payload . '/code/bitrix/php_interface',
                'elv_snapshot_filter_local',
                $options['max-file-bytes'],
                $warnings,
                $stats
            );
        }

        // 7. Публичные PHP, меню, .htaccess, urlrewrite.php и файлы деплоя.
        elv_snapshot_copy_tree(
            $docroot,
            $docroot,
            $payload . '/code/public',
            'elv_snapshot_filter_public',
            $options['max-file-bytes'],
            $warnings,
            $stats
        );

        // 8. Дерево файлов.
        elv_snapshot_info('5. Дерево файлов и проверка секретов...');
        $treeCount = elv_snapshot_write_file_tree($payload . '/code', $payload . '/file_tree.txt');
        $manifest['files'] = $stats['files'];
        $manifest['code_bytes'] = $stats['bytes'];
        $manifest['tree_entries'] = $treeCount;
        $manifest['warnings'] = $warnings;

        // 8.5. Отчёт: data/findings.json и report.html из того, что уже собрано.
        if (!$options['no-report']) {
            try {
                $report = elv_report_generate($payload, $manifest);
                $reportSummary = $report['summary'];
                $manifest['report'] = [
                    'format' => $report['format'],
                    'html' => 'report.html',
                    'findings' => 'data/findings.json',
                    'score' => $reportSummary['score'],
                    'critical' => $reportSummary['critical'],
                    'warning' => $reportSummary['warning'],
                    'info' => $reportSummary['info'],
                    'checks' => $reportSummary['checks'],
                    'checks_ok' => $reportSummary['checks_ok'],
                ];
                if (trim((string)($report['ai_summary'] ?? '')) !== '') {
                    $manifest['ai_summary'] = (string)$report['ai_summary'];
                }
                elv_snapshot_info(
                    '   отчёт: report.html, оценка ' . $reportSummary['score'] . '/100'
                    . ' (критично ' . $reportSummary['critical'] . ', внимание ' . $reportSummary['warning'] . ')'
                );
            } catch (Throwable $e) {
                $warnings[] = 'отчёт не собран: ' . $e->getMessage();
                $manifest['warnings'] = $warnings;
            }
        }

        // 9. Проверка секретов до упаковки.
        $findings = elv_snapshot_scan_secrets($payload);
        if ($findings) {
            fwrite(STDERR, "Найдены секреты в снимке (" . count($findings) . "), значения не печатаются:\n");
            foreach ($findings as $finding) {
                fwrite(STDERR, '  x ' . $finding['path'] . ':' . $finding['line'] . ' [' . $finding['rule'] . "]\n");
            }
            if (!$options['no-secret-check']) {
                fwrite(STDERR, "Снимок не упакован. Уберите секрет из файла или пересоберите с --no-secret-check.\n");
                return 5;
            }
            $warnings[] = 'секреты найдены, но --no-secret-check разрешил упаковку';
            $manifest['warnings'] = $warnings;
        }

        file_put_contents(
            $payload . '/manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );

        // 10. Упаковка.
        elv_snapshot_info('6. Упаковка архива...');
        $tar = elv_snapshot_tar($payload, $archive);
        if ($tar['method'] === 'none') {
            throw new RuntimeException('Не удалось упаковать архив: ' . $tar['error']);
        }

        $size = filesize($archive);
        $sha = hash_file('sha256', $archive);
        $relSummary = [
            'archive' => $archive,
            'method' => $tar['method'],
            'size_bytes' => $size,
            'sha256' => $sha,
        ];
        elv_snapshot_info('Готово: ' . $archive);
        elv_snapshot_info('  размер: ' . number_format($size / 1048576, 2, '.', ' ') . ' МБ (' . $size . ' байт), tar: ' . $tar['method'] . ', sha256: ' . $sha);
        if (!empty($manifest['counts'])) {
            $pairs = [];
            foreach ($manifest['counts'] as $key => $value) {
                $pairs[] = $key . '=' . $value;
            }
            elv_snapshot_info('  состав: files=' . $manifest['files'] . ', ' . implode(', ', $pairs));
        }
        if ($manifest['db_schema']) {
            elv_snapshot_info('  схема БД: ' . $manifest['db_schema']);
        }
        foreach ($warnings as $warning) {
            elv_snapshot_info('  ! ' . $warning);
        }
        return 0;
    } catch (Throwable $e) {
        fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . "\n");
        return $e->getCode() >= 1 && $e->getCode() <= 5 ? (int)$e->getCode() : 1;
    } finally {
        if (!$options['keep'] && is_dir($staging)) {
            elv_snapshot_rmtree($staging);
        } elseif ($options['keep']) {
            fwrite(STDOUT, 'Временный каталог сохранён: ' . $staging . "\n");
        }
        // Временный defaults-file не должен оставаться даже при ошибке.
        if (is_file($staging . '/.my.cnf')) {
            @unlink($staging . '/.my.cnf');
        }
    }
}

function elv_snapshot_rmtree(string $dir): void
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

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_snapshot_main($argv ?? []));
}
