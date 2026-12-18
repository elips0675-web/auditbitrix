<?php

declare(strict_types=1);

/**
 * Дымовой тест инструментов: robots по группам, фильтры снимка, статусы отчёта.
 *
 *   php tools/bitrix/tests/smoke.php
 *
 * Ничего не трогает на сайте: собирает фикстуры во временном каталоге.
 * Код выхода 0 — все проверки прошли, 1 — есть провал.
 */

require_once __DIR__ . '/../export-meta.php';
require_once __DIR__ . '/../export-runtime.php';
require_once __DIR__ . '/../check-external.php';
require_once __DIR__ . '/../check-server.php';
require_once __DIR__ . '/../make-snapshot.php';
require_once __DIR__ . '/../make-report.php';
require_once __DIR__ . '/../compare-reports.php';
require_once __DIR__ . '/../check-lighthouse.php';
define('ELV_AUDIT_LIB_ONLY', true);
require_once __DIR__ . '/../elv-audit.php';

$fail = 0;
$total = 0;
$skipped = 0;

function smoke_check(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $total;
    $total++;
    if (!$ok) {
        $fail++;
    }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

function smoke_skip(string $label, string $reason = ''): void
{
    global $skipped;
    $skipped++;
    echo 'SKIP ' . $label . ($reason !== '' ? ' — ' . $reason : '') . PHP_EOL;
}

function smoke_rm(string $dir): void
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

function smoke_copy_tree(string $src, string $dst): void
{
    @mkdir($dst, 0777, true);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $target = $dst . '/' . substr(str_replace('\\', '/', $file->getPathname()), strlen(rtrim(str_replace('\\', '/', $src), '/')) + 1);
        if ($file->isDir()) {
            @mkdir($target, 0777, true);
        } else {
            @copy($file->getPathname(), $target);
        }
    }
}

$root = rtrim(sys_get_temp_dir(), '/\\') . '/elv-smoke-' . bin2hex(random_bytes(4));
@mkdir($root, 0777, true);

// 1. robots.txt: правила считаются по группам User-agent.
$robotsCases = [
    'badbot' => [
        "User-agent: *\nDisallow: /bitrix/\nAllow: /\n\nUser-agent: BadBot\nDisallow: /\n",
        ['blocks_all' => false, 'blocks_all_bots' => 1, 'closes_admin' => true],
    ],
    'all-closed' => ["User-agent: *\nDisallow: /\n", ['blocks_all' => true, 'blocks_all_bots' => 0]],
    'allow-root' => ["User-agent: *\nDisallow: /\nAllow: /\n", ['blocks_all' => false]],
    'no-ua' => ["Disallow: /bitrix/\nDisallow: /search\n", ['blocks_all' => false, 'closes_admin' => true, 'closes_service' => true, 'user_agents' => ['*']]],
    'yandex-closed' => ["User-agent: *\nDisallow:\n\nUser-agent: Yandex\nDisallow: /\n", ['blocks_all' => true]],
];
foreach ($robotsCases as $name => [$text, $expect]) {
    $dir = $root . '/robots-' . $name;
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/robots.txt', $text);
    $parsed = elv_runtime_parse_robots($dir);
    foreach ($expect as $key => $want) {
        smoke_check(
            'robots ' . $name . ': ' . $key,
            ($parsed[$key] ?? null) === $want,
            'ждали ' . json_encode($want, JSON_UNESCAPED_UNICODE) . ', получили ' . json_encode($parsed[$key] ?? null, JSON_UNESCAPED_UNICODE)
        );
    }
    smoke_check('robots ' . $name . ': группы разобраны', ($parsed['groups'] ?? []) !== []);
}

// 2. Снимок: кеш-каталоги и аудит-файлы не попадают в архив, классы остаются.
$site = $root . '/site';
@mkdir($site . '/bitrix/templates/.default', 0777, true);
@mkdir($site . '/local/modules/vendor/lib/cache', 0777, true);
@mkdir($site . '/local/php_interface', 0777, true);
@mkdir($site . '/local/cache', 0777, true);
@mkdir($site . '/local/tmp', 0777, true);
@mkdir($site . '/upload', 0777, true);
@mkdir($site . '/elv-audit/tools', 0777, true);
file_put_contents($site . '/local/modules/vendor/lib/cache/Class.php', "<?php class V { const OK = 1; }\n");
file_put_contents($site . '/local/php_interface/init.php', "<?php // agent\n");
file_put_contents($site . '/local/cache/page.html', 'cache');
file_put_contents($site . '/local/tmp/x.tmp', 'tmp');
file_put_contents($site . '/upload/big.php', 'php');
file_put_contents($site . '/.env', 'SECRET=1');
file_put_contents($site . '/index.php', 'public');
file_put_contents($site . '/urlrewrite.php', "<?php // маршруты\n");
file_put_contents($site . '/.access.php', "<?php // права root\n");
file_put_contents($site . '/local/.access.php', "<?php // права local\n");
file_put_contents($site . '/elv-audit.php', "<?php const ELV_AUDIT_KEY = 'smoke-test-key';\n");
file_put_contents($site . '/elv-audit/tools/make-snapshot.php', 'tool');

$archive = $root . '/snapshot.tar.gz';
$code = elv_snapshot_main([
    'make-snapshot.php',
    '--docroot=' . $site,
    '--out=' . $archive,
    '--skip-db',
    '--skip-meta',
    '--skip-runtime',
]);
smoke_check('снимок собран', $code === 0 && is_file($archive), 'код ' . $code);

$entries = [];
if (is_file($archive)) {
    try {
        foreach (new RecursiveIteratorIterator(new PharData($archive)) as $file) {
            $entries[] = str_replace('\\', '/', $file->getPathname());
        }
    } catch (Throwable $e) {
        smoke_check('архив читается', false, $e->getMessage());
    }
}
$joined = implode("\n", $entries);
smoke_check('local/.../lib/cache/Class.php сохранён', str_contains($joined, 'lib/cache/Class.php'));
smoke_check('local/cache не попал', !str_contains($joined, '/local/cache/'));
smoke_check('local/tmp не попал', !str_contains($joined, '/local/tmp/'));
smoke_check('.env не попал', !str_contains($joined, '/.env'));
smoke_check('upload не попал', !str_contains($joined, '/upload/'));
smoke_check('elv-audit.php не попал', !str_contains($joined, '/elv-audit.php'));
smoke_check('elv-audit/ не попал', !str_contains($joined, '/elv-audit/'));
smoke_check('urlrewrite.php попал в снимок', str_contains($joined, '/code/public/urlrewrite.php'));
smoke_check('.access.php попал в снимок', str_contains($joined, '/code/public/.access.php'));
smoke_check('local/.access.php попал в снимок', str_contains($joined, '/code/local/.access.php'));

// 2b. Живое дерево upload: PHP-файлы считаются, чистый каталог даёт 0.
$uploadScan = elv_runtime_upload_php($site);
smoke_check(
    'upload: php-файл найден',
    ($uploadScan['present'] ?? false) === true && ($uploadScan['count'] ?? -1) === 1,
    json_encode($uploadScan, JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'upload: путь в списке',
    str_contains((string)($uploadScan['php'][0] ?? ''), 'upload/big.php'),
    (string)($uploadScan['php'][0] ?? '')
);
$cleanSite = $root . '/clean-site';
@mkdir($cleanSite . '/upload/iblock', 0777, true);
file_put_contents($cleanSite . '/upload/iblock/a.jpg', 'img');
$cleanScan = elv_runtime_upload_php($cleanSite);
smoke_check(
    'upload: чистый каталог — 0 php',
    ($cleanScan['present'] ?? false) === true && ($cleanScan['count'] ?? -1) === 0,
    json_encode($cleanScan, JSON_UNESCAPED_UNICODE)
);
$missingScan = elv_runtime_upload_php($root . '/missing-site');
smoke_check('upload: каталога нет — present=false', ($missingScan['present'] ?? true) === false);

// 2c. dbconn.php: константы читаются как текст, пароли в выгрузку не попадают.
$dbconnSite = $root . '/dbconn-site';
@mkdir($dbconnSite . '/bitrix/php_interface', 0777, true);
file_put_contents(
    $dbconnSite . '/bitrix/php_interface/dbconn.php',
    "<?php\n\$DBLogin = 'root';\n\$DBPassword = 'secret-pass-123';\n"
    . "define('BX_CRONTAB_SUPPORT', true);\ndefine('DBDebug', false);\ndefine('BX_FILE_PERMISSIONS', 0644);\n"
);
$dbconn = elv_runtime_dbconn($dbconnSite);
$dbconnByName = [];
foreach (($dbconn['constants'] ?? []) as $constant) {
    $dbconnByName[(string)$constant['name']] = $constant;
}
smoke_check(
    'dbconn: три константы найдены',
    ($dbconn['present'] ?? false) === true && count($dbconnByName) === 3,
    'найдено ' . count($dbconnByName)
);
smoke_check(
    'dbconn: значения true/false/0644',
    ($dbconnByName['BX_CRONTAB_SUPPORT']['value'] ?? null) === true
        && ($dbconnByName['DBDebug']['value'] ?? null) === false
        && ($dbconnByName['BX_FILE_PERMISSIONS']['value'] ?? null) === 420
        && ($dbconnByName['BX_FILE_PERMISSIONS']['literal'] ?? '') === '0644',
    json_encode($dbconnByName, JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'dbconn: пароль в выгрузке отсутствует',
    !str_contains(json_encode($dbconn, JSON_UNESCAPED_UNICODE), 'secret-pass-123')
        && !str_contains(json_encode($dbconn, JSON_UNESCAPED_UNICODE), 'DBPassword'),
    'в выгрузке есть строка пароля'
);
$dbconnMissing = elv_runtime_dbconn($root . '/missing-site');
smoke_check('dbconn: файла нет — present=false', ($dbconnMissing['present'] ?? true) === false);
$exprSite = $root . '/dbconn-expr';
@mkdir($exprSite . '/bitrix/php_interface', 0777, true);
file_put_contents(
    $exprSite . '/bitrix/php_interface/dbconn.php',
    "<?php\ndefine('DBDebug', getenv('DB_DEBUG'));\n"
);
$expr = elv_runtime_dbconn($exprSite);
smoke_check(
    'dbconn: выражение не вычисляется',
    is_array($expr['constants'][0] ?? null)
        && array_key_exists('value', $expr['constants'][0])
        && $expr['constants'][0]['value'] === null
        && ($expr['constants'][0]['literal'] ?? '') === 'expression',
    json_encode($expr['constants'][0] ?? [], JSON_UNESCAPED_UNICODE)
);

// 2d. Живое дерево вне снимка: служебные пути, код в local/, init.php.
$treeSite = $root . '/tree-site';
@mkdir($treeSite . '/.git/objects', 0777, true);
@mkdir($treeSite . '/.svn', 0777, true);
@mkdir($treeSite . '/local/php_interface/include', 0777, true);
@mkdir($treeSite . '/local/cache', 0777, true);
file_put_contents($treeSite . '/.git/HEAD', "ref: refs/heads/main\n");
file_put_contents($treeSite . '/.git/objects/aa', str_repeat('x', 4096));
file_put_contents($treeSite . '/.svn/entries', '12');
file_put_contents($treeSite . '/.env', "APP_KEY=1\n");
file_put_contents($treeSite . '/local/php_interface/init.php', "<?php\nrequire_once __DIR__ . '/a.php';\n");
file_put_contents($treeSite . '/local/php_interface/include/x.php', "<?php\neval(\$a);\nbase64_decode(\$b);\n");
file_put_contents($treeSite . '/local/cache/cached.php', "<?php eval(\$a);\n");

$exposed = elv_runtime_exposed_paths($treeSite);
$exposedNames = array_column($exposed['found'] ?? [], 'name');
smoke_check(
    'дерево: .git, .svn и .env найдены',
    $exposedNames === ['.git', '.svn', '.env'],
    implode(', ', $exposedNames)
);
smoke_check(
    'дерево: .git считает файлы и объём',
    (int)($exposed['found'][0]['files'] ?? 0) === 2 && (int)($exposed['found'][0]['bytes'] ?? 0) >= 4096,
    json_encode($exposed['found'][0] ?? [], JSON_UNESCAPED_UNICODE)
);
smoke_check('дерево: .htaccess не закрывает пути', ($exposed['closed_by_htaccess'] ?? true) === false);
file_put_contents($treeSite . '/.htaccess', "RewriteRule ^\\.git - [F,L]\n");
$exposedClosed = elv_runtime_exposed_paths($treeSite);
smoke_check(
    'дерево: .htaccess упоминает служебный каталог',
    ($exposedClosed['closed_by_htaccess'] ?? false) === true,
    'closed_by_htaccess=' . var_export($exposedClosed['closed_by_htaccess'] ?? null, true)
);

$codeScan = elv_runtime_code_scan($treeSite);
smoke_check(
    'код: eval и base64_decode найдены',
    (int)($codeScan['files_with_hits'] ?? 0) === 1
        && (int)($codeScan['matches'][0]['tokens']['eval'] ?? 0) === 1
        && (int)($codeScan['matches'][0]['tokens']['base64_decode'] ?? 0) === 1,
    json_encode($codeScan['matches'] ?? [], JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'код: local/cache пропущен',
    (int)($codeScan['scanned'] ?? -1) === 2,
    'scanned=' . (int)($codeScan['scanned'] ?? -1)
);
$initFiles = elv_runtime_init_files($treeSite);
smoke_check(
    'init.php: размер, строки и include',
    (int)($initFiles[0]['bytes'] ?? 0) > 0
        && (int)($initFiles[0]['lines'] ?? 0) === 2
        && (int)($initFiles[0]['includes'] ?? 0) === 1
        && ($initFiles[1]['present'] ?? true) === false,
    json_encode($initFiles, JSON_UNESCAPED_UNICODE)
);

// 2e. Процесс сбора и ядро: SAPI, версия PHP, дата сборки из version.php.
$phpProcess = elv_runtime_php_process();
smoke_check(
    'php: версия и SAPI процесса',
    ($phpProcess['version'] ?? '') === PHP_VERSION
        && ($phpProcess['sapi'] ?? '') === PHP_SAPI
        && ($phpProcess['is_web'] ?? true) === (PHP_SAPI !== 'cli'),
    json_encode($phpProcess, JSON_UNESCAPED_UNICODE)
);
$coreSite = $root . '/core-site';
@mkdir($coreSite . '/bitrix/modules/main/classes/general', 0777, true);
file_put_contents(
    $coreSite . '/bitrix/modules/main/classes/general/version.php',
    "<?php\ndefine(\"SM_VERSION_DATE\", \"2025-01-01 00:00:00\");\n"
);
$coreInfo = elv_runtime_core($coreSite);
smoke_check(
    'ядро: дата из version.php и возраст',
    ($coreInfo['date'] ?? '') === '2025-01-01' && (int)($coreInfo['age_days'] ?? 0) > 180,
    json_encode($coreInfo, JSON_UNESCAPED_UNICODE)
);
$coreHashes = elv_runtime_core_hashes($coreSite);
smoke_check(
    'ядро: хеши ключевых файлов сняты, отсутствующие перечислены',
    ($coreHashes['collected'] ?? -1) === 1
        && ($coreHashes['files']['bitrix/modules/main/classes/general/version.php'] ?? '')
            === hash_file('sha256', $coreSite . '/bitrix/modules/main/classes/general/version.php')
        && count($coreHashes['missing'] ?? []) === 5,
    json_encode($coreHashes, JSON_UNESCAPED_UNICODE)
);
$coreMissing = elv_runtime_core($root . '/missing-site');
smoke_check(
    'ядро: файла нет — date=null',
    array_key_exists('date', $coreMissing) && $coreMissing['date'] === null,
    json_encode($coreMissing, JSON_UNESCAPED_UNICODE)
);

// 3. Отчёт без runtime и DDL: no_data вместо ложных «норма» и «внимание».
$payload = $root . '/payload';
@mkdir($payload, 0777, true);
if (is_file($archive)) {
    try {
        (new PharData($archive))->extractTo($payload);
    } catch (Throwable $e) {
        smoke_check('архив распакован', false, $e->getMessage());
    }
}
$snapshotDir = $payload . '/bitrix-snapshot';
if (is_dir($snapshotDir)) {
    elv_report_generate($snapshotDir);
    $findings = json_decode((string)file_get_contents($snapshotDir . '/data/findings.json'), true);
    $byId = [];
    foreach (($findings['checks'] ?? []) as $check) {
        $byId[(string)$check['id']] = $check;
    }
    foreach (['security.checks', 'security.checks_total', 'robots.data', 'db.schema'] as $id) {
        smoke_check('отчёт ' . $id . ': no_data', ($byId[$id]['status'] ?? '') === 'no_data', (string)($byId[$id]['status'] ?? ''));
    }
    $notChecked = 0;
    $falseSecurityFinding = false;
    foreach (($findings['checks'] ?? []) as $check) {
        if (($check['status'] ?? '') === 'not_checked') {
            $notChecked++;
        }
    }
    foreach (($findings['findings'] ?? []) as $finding) {
        if (($finding['title'] ?? '') === 'Чек-лист безопасности не собран') {
            $falseSecurityFinding = true;
        }
    }
    smoke_check('блок «Не проверялось»: 5 пунктов', $notChecked === 5, 'найдено ' . $notChecked);
    smoke_check('нет находки про отсутствие runtime', !$falseSecurityFinding);
    smoke_check('checks_ok не считает no_data нормой', (int)($findings['summary']['checks_ok'] ?? 0) === 2, 'checks_ok=' . (int)($findings['summary']['checks_ok'] ?? 0));
    $aiSummary = trim((string)($findings['ai_summary'] ?? ''));
    smoke_check(
        'отчёт: ai_summary — версия, покрытие и оценка',
        $aiSummary !== ''
            && str_contains($aiSummary, 'Оценка')
            && str_contains($aiSummary, 'Покрытие')
            && str_contains($aiSummary, 'файлов'),
        mb_substr($aiSummary, 0, 160)
    );
    $manifest = json_decode((string)file_get_contents($snapshotDir . '/manifest.json'), true);
    smoke_check(
        'manifest.json: ai_summary из отчёта',
        trim((string)($manifest['ai_summary'] ?? '')) !== ''
            && (string)($manifest['ai_summary'] ?? '') === $aiSummary,
        mb_substr((string)($manifest['ai_summary'] ?? ''), 0, 100)
    );
} else {
    smoke_check('снимок распакован', false);
}

// 3b. Отчёт: MyISAM в DDL и php в upload дают ожидаемые проверки.
$checksSnap = $root . '/checks-snapshot';
@mkdir($checksSnap . '/data', 0777, true);
file_put_contents($checksSnap . '/manifest.json', json_encode([
    'format' => 'elv-bitrix-snapshot/1',
    'db_schema' => 'mysqldump',
    'counts' => ['db_tables' => 1],
    'files' => 1,
    'code_bytes' => 1,
], JSON_UNESCAPED_UNICODE));
file_put_contents(
    $checksSnap . '/db_schema.sql',
    "CREATE TABLE `b_demo` (\n  `ID` int NOT NULL\n) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;\n"
);
file_put_contents($checksSnap . '/data/runtime.json', json_encode([
    'htaccess' => [
        'root' => ['present' => true, 'rewrite_rules' => 1, 'no_indexes' => true, 'limit_request_body' => true],
        'upload' => ['present' => true, 'php_disabled' => true, 'bytes' => 100],
        'bitrix' => ['present' => true],
    ],
    'upload' => ['present' => true, 'scanned' => 2, 'count' => 1, 'php' => ['upload/x.php'], 'truncated' => false],
], JSON_UNESCAPED_UNICODE));
$checkReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$checkById = [];
foreach ($checkReport['checks'] as $check) {
    $checkById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт db.engine_myisam: MyISAM найден',
    ($checkById['db.engine_myisam']['status'] ?? '') === 'warning',
    (string)($checkById['db.engine_myisam']['status'] ?? '')
);
smoke_check(
    'отчёт upload.php_files: php в upload найден',
    ($checkById['upload.php_files']['status'] ?? '') === 'warning',
    (string)($checkById['upload.php_files']['status'] ?? '')
);

// 3c. База данных по runtime: размеры, зависшая очередь, администраторы.
$runtimeBase = [
    'htaccess' => [
        'root' => ['present' => true, 'rewrite_rules' => 1, 'no_indexes' => true, 'limit_request_body' => true],
        'upload' => ['present' => true, 'php_disabled' => true, 'bytes' => 100],
        'bitrix' => ['present' => true],
    ],
    'upload' => ['present' => true, 'scanned' => 2, 'count' => 0, 'php' => [], 'truncated' => false],
];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($runtimeBase + [
    'db' => [
        'size' => [
            'available' => true,
            'database' => 'elv_test',
            'tables' => 457,
            'rows_approx' => 120000,
            'data_bytes' => 3 * 1024 * 1024,
            'index_bytes' => 1024 * 1024,
            'total_bytes' => 4 * 1024 * 1024,
            'top' => [
                ['name' => 'b_iblock_element', 'engine' => 'InnoDB', 'rows' => 90000, 'data_bytes' => 2 * 1024 * 1024, 'index_bytes' => 1024 * 1024, 'total_bytes' => 3 * 1024 * 1024],
            ],
        ],
        'event_queue' => [
            'present' => true,
            'total' => 12,
            'pending' => 4,
            'stuck' => 2,
            'older_than_hours' => 24,
            'oldest_pending' => '2026-12-10 03:00:00',
        ],
        'admins' => [
            'available' => true,
            'admins' => 3,
            'never_logged_in' => [5],
            'stale' => [['id' => 3, 'days' => 240]],
            'stale_days' => 180,
        ],
    ],
], JSON_UNESCAPED_UNICODE));
$dbReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$dbById = [];
foreach ($dbReport['checks'] as $check) {
    $dbById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт db.size: размер и крупнейшая таблица',
    ($dbById['db.size']['status'] ?? '') === 'pass'
        && str_contains((string)($dbById['db.size']['value'] ?? ''), '4.00 МБ')
        && str_contains((string)($dbById['db.size']['value'] ?? ''), 'b_iblock_element'),
    (string)($dbById['db.size']['value'] ?? '')
);
smoke_check(
    'отчёт db.event_queue: зависшая очередь — warning',
    ($dbById['db.event_queue']['status'] ?? '') === 'warning'
        && str_contains((string)($dbById['db.event_queue']['value'] ?? ''), 'зависло 2'),
    (string)($dbById['db.event_queue']['value'] ?? '')
);
smoke_check(
    'отчёт db.admins_login: администратор без входа — warning',
    ($dbById['db.admins_login']['status'] ?? '') === 'warning'
        && str_contains((string)($dbById['db.admins_login']['value'] ?? ''), 'без входа: 1'),
    (string)($dbById['db.admins_login']['value'] ?? '')
);

// Чистая база: очередь пуста, все администраторы входили — проверки проходят.
$cleanDb = $runtimeBase;
$cleanDb['db'] = [
    'size' => ['available' => true, 'tables' => 1, 'rows_approx' => 0, 'data_bytes' => 0, 'index_bytes' => 0, 'total_bytes' => 0, 'top' => []],
    'event_queue' => ['present' => true, 'total' => 0, 'pending' => 0, 'stuck' => 0, 'older_than_hours' => 24, 'oldest_pending' => null],
    'admins' => ['available' => true, 'admins' => 2, 'never_logged_in' => [], 'stale' => [], 'stale_days' => 180],
    'variables' => [
        'available' => true,
        'variables' => ['innodb_buffer_pool_size' => '268435456', 'slow_query_log' => 'ON'],
        'innodb_buffer_pool_bytes' => 256 * 1024 * 1024,
        'key_buffer_bytes' => 16 * 1024 * 1024,
        'slow_query_log' => true,
        'long_query_time' => 2.0,
        'max_connections' => 100,
        'sql_mode' => 'STRICT_TRANS_TABLES',
        'error' => null,
    ],
];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($cleanDb, JSON_UNESCAPED_UNICODE));
$cleanDbReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$cleanDbById = [];
foreach ($cleanDbReport['checks'] as $check) {
    $cleanDbById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт db.event_queue: пустая очередь — pass',
    ($cleanDbById['db.event_queue']['status'] ?? '') === 'pass',
    (string)($cleanDbById['db.event_queue']['status'] ?? '')
);
smoke_check(
    'отчёт db.admins_login: все входили — pass',
    ($cleanDbById['db.admins_login']['status'] ?? '') === 'pass',
    (string)($cleanDbById['db.admins_login']['status'] ?? '')
);
smoke_check(
    'отчёт db.innodb_buffer/db.slow_log: настроено — pass',
    ($cleanDbById['db.innodb_buffer']['status'] ?? '') === 'pass'
        && ($cleanDbById['db.slow_log']['status'] ?? '') === 'pass'
        && str_contains((string)($cleanDbById['db.innodb_buffer']['value'] ?? ''), 'InnoDB buffer pool'),
    (string)($cleanDbById['db.innodb_buffer']['value'] ?? '') . ' / '
        . (string)($cleanDbById['db.slow_log']['status'] ?? '')
);
$badDbVars = $cleanDb;
$badDbVars['db']['variables']['innodb_buffer_pool_bytes'] = 8 * 1024 * 1024;
$badDbVars['db']['variables']['slow_query_log'] = false;
file_put_contents($checksSnap . '/data/runtime.json', json_encode($badDbVars, JSON_UNESCAPED_UNICODE));
$badDbById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $badDbById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт db.innodb_buffer/db.slow_log: мало буфера и slow log выкл — warning',
    ($badDbById['db.innodb_buffer']['status'] ?? '') === 'warning'
        && ($badDbById['db.slow_log']['status'] ?? '') === 'warning',
    (string)($badDbById['db.innodb_buffer']['status'] ?? '') . ' / '
        . (string)($badDbById['db.slow_log']['status'] ?? '')
);

// Снимок без раздела db: честный no_data, а не «норма».
file_put_contents($checksSnap . '/data/runtime.json', json_encode($runtimeBase, JSON_UNESCAPED_UNICODE));
$oldDbReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$oldDbById = [];
foreach ($oldDbReport['checks'] as $check) {
    $oldDbById[(string)$check['id']] = $check;
}
$noDataIds = [];
foreach (['db.size', 'db.event_queue', 'db.admins_login'] as $id) {
    if (($oldDbById[$id]['status'] ?? '') === 'no_data' && trim((string)($oldDbById[$id]['reason'] ?? '')) !== '') {
        $noDataIds[] = $id;
    }
}
$missingNoData = array_values(array_diff(['db.size', 'db.event_queue', 'db.admins_login'], $noDataIds));
smoke_check(
    'отчёт db.*: без раздела db — три no_data с причиной',
    $missingNoData === [],
    $missingNoData === [] ? '' : 'не no_data: ' . implode(', ', $missingNoData)
);
smoke_check(
    'отчёт db.innodb_buffer/db.slow_log: без раздела db — no_data с причиной',
    ($oldDbById['db.innodb_buffer']['status'] ?? '') === 'no_data'
        && ($oldDbById['db.slow_log']['status'] ?? '') === 'no_data'
        && trim((string)($oldDbById['db.slow_log']['reason'] ?? '')) !== '',
    (string)($oldDbById['db.innodb_buffer']['status'] ?? '') . ' / '
        . (string)($oldDbById['db.slow_log']['status'] ?? '')
);
smoke_check(
    'размер: 0 байт и 1.5 КБ',
    elv_report_size(0) === '0 байт' && elv_report_size(1536) === '1.50 КБ',
    elv_report_size(0) . ', ' . elv_report_size(1536)
);

// 3d. Отчёт по живому дереву: служебные пути, код в local/, init.php.
$treeRuntime = $runtimeBase;
$treeRuntime['tree'] = [
    'exposed' => [
        'checked' => ['.git', '.env'],
        'found' => [
            ['name' => '.git', 'type' => 'dir', 'files' => 12, 'bytes' => 2 * 1024 * 1024, 'truncated' => false],
            ['name' => '.env', 'type' => 'file', 'files' => 1, 'bytes' => 240, 'truncated' => false],
        ],
        'closed_by_htaccess' => false,
        'htaccess_bytes' => 512,
    ],
    'code' => [
        'present' => true,
        'scanned' => 40,
        'files_with_hits' => 1,
        'matches' => [
            ['path' => 'local/php_interface/include/x.php', 'tokens' => ['eval' => 2, 'base64_decode' => 1]],
        ],
        'skipped_large' => 0,
        'truncated' => false,
    ],
    'init' => [
        ['file' => 'local/php_interface/init.php', 'present' => true, 'bytes' => 200 * 1024, 'lines' => 400, 'includes' => 5, 'sha256' => 'abc'],
        ['file' => 'bitrix/php_interface/init.php', 'present' => false, 'bytes' => 0, 'lines' => 0, 'includes' => 0, 'sha256' => null],
    ],
];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($treeRuntime, JSON_UNESCAPED_UNICODE));
$treeReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$treeById = [];
foreach ($treeReport['checks'] as $check) {
    $treeById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт code.exposed: служебные пути — warning',
    ($treeById['code.exposed']['status'] ?? '') === 'warning'
        && ($treeById['code.exposed']['domain'] ?? '') === 'code'
        && str_contains((string)($treeById['code.exposed']['value'] ?? ''), '.git'),
    (string)($treeById['code.exposed']['status'] ?? '') . ' / ' . (string)($treeById['code.exposed']['value'] ?? '')
);
smoke_check(
    'отчёт code.suspicious: eval в local — warning',
    ($treeById['code.suspicious']['status'] ?? '') === 'warning'
        && str_contains((string)($treeById['code.suspicious']['value'] ?? ''), 'вызовов: 3'),
    (string)($treeById['code.suspicious']['value'] ?? '')
);
smoke_check(
    'отчёт code.init_size: 200 КБ — warning',
    ($treeById['code.init_size']['status'] ?? '') === 'warning'
        && str_contains((string)($treeById['code.init_size']['value'] ?? ''), '200.0 КБ'),
    (string)($treeById['code.init_size']['value'] ?? '')
);

// Служебные пути закрыты .htaccess: находка остаётся, но к сведению.
$treeRuntime['tree']['exposed']['closed_by_htaccess'] = true;
file_put_contents($checksSnap . '/data/runtime.json', json_encode($treeRuntime, JSON_UNESCAPED_UNICODE));
$closedReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$closedById = [];
foreach ($closedReport['checks'] as $check) {
    $closedById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт code.exposed: закрыто .htaccess — info',
    ($closedById['code.exposed']['status'] ?? '') === 'info',
    (string)($closedById['code.exposed']['status'] ?? '')
);

// Чистое дерево: путей нет, вызовов нет, init.php небольшой — всё проходит.
$cleanTree = $runtimeBase;
$cleanTree['tree'] = [
    'exposed' => ['checked' => ['.git', '.env'], 'found' => [], 'closed_by_htaccess' => false, 'htaccess_bytes' => 0],
    'code' => ['present' => true, 'scanned' => 10, 'files_with_hits' => 0, 'matches' => [], 'skipped_large' => 0, 'truncated' => false],
    'init' => [
        ['file' => 'local/php_interface/init.php', 'present' => true, 'bytes' => 2048, 'lines' => 40, 'includes' => 1, 'sha256' => 'abc'],
    ],
];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($cleanTree, JSON_UNESCAPED_UNICODE));
$cleanTreeReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$cleanTreeById = [];
foreach ($cleanTreeReport['checks'] as $check) {
    $cleanTreeById[(string)$check['id']] = $check;
}
$cleanTreeStatuses = [];
foreach (['code.exposed', 'code.suspicious', 'code.init_size'] as $id) {
    if (($cleanTreeById[$id]['status'] ?? '') === 'pass') {
        $cleanTreeStatuses[] = $id;
    }
}
smoke_check(
    'отчёт code.*: чистое дерево — три pass',
    count($cleanTreeStatuses) === 3,
    'не pass: ' . implode(', ', array_diff(['code.exposed', 'code.suspicious', 'code.init_size'], $cleanTreeStatuses))
);

// Снимок без раздела tree: честный no_data, а не «норма».
file_put_contents($checksSnap . '/data/runtime.json', json_encode($runtimeBase, JSON_UNESCAPED_UNICODE));
$oldTreeReport = elv_report_generate($checksSnap, null, ['no_html' => true]);
$oldTreeById = [];
foreach ($oldTreeReport['checks'] as $check) {
    $oldTreeById[(string)$check['id']] = $check;
}
$treeNoData = [];
foreach (['code.exposed', 'code.suspicious', 'code.init_size'] as $id) {
    if (($oldTreeById[$id]['status'] ?? '') === 'no_data' && trim((string)($oldTreeById[$id]['reason'] ?? '')) !== '') {
        $treeNoData[] = $id;
    }
}
smoke_check(
    'отчёт code.*: без раздела tree — три no_data с причиной',
    count($treeNoData) === 3,
    'не no_data: ' . implode(', ', array_diff(['code.exposed', 'code.suspicious', 'code.init_size'], $treeNoData))
);
smoke_check(
    'отчёт tree.*: без tree.hygiene — четыре no_data с причиной',
    ($oldTreeById['tree.world_writable']['status'] ?? '') === 'no_data'
        && ($oldTreeById['tree.dumps']['status'] ?? '') === 'no_data'
        && ($oldTreeById['tree.cache_size']['status'] ?? '') === 'no_data'
        && ($oldTreeById['tree.disk_free']['status'] ?? '') === 'no_data'
        && trim((string)($oldTreeById['tree.world_writable']['reason'] ?? '')) !== '',
    (string)($oldTreeById['tree.world_writable']['status'] ?? '') . ' / '
        . (string)($oldTreeById['tree.disk_free']['status'] ?? '')
);

// Гигиена живого дерева: сборщик и проверки.
$hygieneSite = $root . '/hygiene-site';
@mkdir($hygieneSite . '/upload', 0777, true);
@mkdir($hygieneSite . '/local/cache', 0777, true);
file_put_contents($hygieneSite . '/dump.sql', 'CREATE TABLE x (id int);');
file_put_contents($hygieneSite . '/backup.zip', 'zip');
file_put_contents($hygieneSite . '/local/cache/a.php', str_repeat('x', 2048));
$hygieneFacts = elv_runtime_tree_hygiene($hygieneSite);
$hygieneDumpNames = array_column($hygieneFacts['dumps'] ?? [], 'name');
smoke_check(
    'гигиена дерева: дампы в корне и размер кеша найдены',
    in_array('dump.sql', $hygieneDumpNames, true)
        && in_array('backup.zip', $hygieneDumpNames, true)
        && (int)($hygieneFacts['cache']['local/cache']['bytes'] ?? 0) === 2048
        && (int)($hygieneFacts['cache_total_bytes'] ?? 0) === 2048
        && ($hygieneFacts['disk_free_bytes'] ?? null) !== null,
    json_encode([
        'dumps' => $hygieneDumpNames,
        'cache' => $hygieneFacts['cache'] ?? [],
        'free' => $hygieneFacts['disk_free_bytes'] ?? null,
    ], JSON_UNESCAPED_UNICODE)
);
$hygieneBad = $cleanTree;
$hygieneBad['tree']['hygiene'] = [
    'world_writable' => ['upload/tmp'],
    'world_writable_truncated' => false,
    'dumps' => [['name' => 'dump.sql', 'bytes' => 100]],
    'dumps_truncated' => false,
    'cache' => ['local/cache' => ['bytes' => 4096, 'files' => 1, 'truncated' => false]],
    'cache_total_bytes' => 4096,
    'disk_free_bytes' => 100 * 1024 * 1024,
    'disk_total_bytes' => 100 * 1024 * 1024 * 100,
    'disk_free_percent' => 1.0,
];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($hygieneBad, JSON_UNESCAPED_UNICODE));
$hygieneBadById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $hygieneBadById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт tree.world_writable/tree.dumps/tree.disk_free: проблемы — warning',
    ($hygieneBadById['tree.world_writable']['status'] ?? '') === 'warning'
        && ($hygieneBadById['tree.dumps']['status'] ?? '') === 'warning'
        && ($hygieneBadById['tree.disk_free']['status'] ?? '') === 'warning',
    (string)($hygieneBadById['tree.world_writable']['status'] ?? '') . ' / '
        . (string)($hygieneBadById['tree.dumps']['status'] ?? '') . ' / '
        . (string)($hygieneBadById['tree.disk_free']['status'] ?? '')
);
$hygieneGood = $hygieneBad;
$hygieneGood['tree']['hygiene']['world_writable'] = [];
$hygieneGood['tree']['hygiene']['dumps'] = [];
$hygieneGood['tree']['hygiene']['disk_free_bytes'] = 50 * 1024 * 1024 * 1024;
$hygieneGood['tree']['hygiene']['disk_free_percent'] = 50.0;
file_put_contents($checksSnap . '/data/runtime.json', json_encode($hygieneGood, JSON_UNESCAPED_UNICODE));
$hygieneGoodById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $hygieneGoodById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт tree.*: чистое дерево — pass/pass/pass/pass',
    ($hygieneGoodById['tree.world_writable']['status'] ?? '') === 'pass'
        && ($hygieneGoodById['tree.dumps']['status'] ?? '') === 'pass'
        && ($hygieneGoodById['tree.cache_size']['status'] ?? '') === 'pass'
        && ($hygieneGoodById['tree.disk_free']['status'] ?? '') === 'pass',
    (string)($hygieneGoodById['tree.world_writable']['status'] ?? '') . ' / '
        . (string)($hygieneGoodById['tree.dumps']['status'] ?? '') . ' / '
        . (string)($hygieneGoodById['tree.cache_size']['status'] ?? '') . ' / '
        . (string)($hygieneGoodById['tree.disk_free']['status'] ?? '')
);

// 3e. Отчёт: версия PHP веб-процесса и возраст ядра.
$procRuntime = $runtimeBase;
$procRuntime['php'] = [
    'sapi' => 'fpm-fcgi', 'version' => '8.3.36', 'version_id' => 80336, 'is_web' => true,
    'opcache' => [
        'available' => true, 'enabled' => true, 'memory_used_bytes' => 2097152,
        'memory_free_bytes' => 8388608, 'wasted_percentage' => 1.5, 'hit_rate' => 99.2,
    ],
    'display_errors' => 'Off',
    'session' => [
        'save_path' => '', 'cookie_httponly' => true, 'cookie_secure' => true,
        'use_only_cookies' => true, 'use_strict_mode' => true,
    ],
];
$procRuntime['core'] = ['version' => '26.150.0', 'date' => '2025-01-01', 'age_days' => 300, 'source' => 'SM_VERSION_DATE'];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($procRuntime, JSON_UNESCAPED_UNICODE));
$procById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $procById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт php.web_version: 8.3.36 fpm — pass',
    ($procById['php.web_version']['status'] ?? '') === 'pass'
        && str_contains((string)($procById['php.web_version']['value'] ?? ''), 'fpm-fcgi'),
    (string)($procById['php.web_version']['value'] ?? '')
);
smoke_check(
    'отчёт php.opcache/display_errors/session: веб-настройки в норме — pass',
    ($procById['php.opcache']['status'] ?? '') === 'pass'
        && ($procById['php.display_errors']['status'] ?? '') === 'pass'
        && ($procById['php.session']['status'] ?? '') === 'pass',
    (string)($procById['php.opcache']['status'] ?? '') . ' / '
        . (string)($procById['php.display_errors']['status'] ?? '') . ' / '
        . (string)($procById['php.session']['status'] ?? '')
);
$coreHashesRuntime = $procRuntime;
$coreHashesRuntime['core']['hashes'] = $coreHashes;
file_put_contents($checksSnap . '/data/runtime.json', json_encode($coreHashesRuntime, JSON_UNESCAPED_UNICODE));
$coreHashById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $coreHashById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт core.hashes: хеши сняты — info/pass',
    ($coreHashById['core.hashes']['status'] ?? '') === 'pass'
        && str_contains((string)($coreHashById['core.hashes']['value'] ?? ''), 'файлов с хешем: 1'),
    (string)($coreHashById['core.hashes']['value'] ?? '')
);
$badWebPhp = $procRuntime;
$badWebPhp['php']['display_errors'] = '1';
$badWebPhp['php']['opcache']['enabled'] = false;
$badWebPhp['php']['session']['cookie_httponly'] = false;
file_put_contents($checksSnap . '/data/runtime.json', json_encode($badWebPhp, JSON_UNESCAPED_UNICODE));
$badWebById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $badWebById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт php.opcache/display_errors/session: плохие веб-настройки — warning',
    ($badWebById['php.opcache']['status'] ?? '') === 'warning'
        && ($badWebById['php.display_errors']['status'] ?? '') === 'warning'
        && ($badWebById['php.session']['status'] ?? '') === 'warning',
    (string)($badWebById['php.opcache']['status'] ?? '') . ' / '
        . (string)($badWebById['php.display_errors']['status'] ?? '') . ' / '
        . (string)($badWebById['php.session']['status'] ?? '')
);
smoke_check(
    'отчёт core.age: 300 дней — warning',
    ($procById['core.age']['status'] ?? '') === 'warning'
        && str_contains((string)($procById['core.age']['value'] ?? ''), '300 дн.'),
    (string)($procById['core.age']['value'] ?? '')
);

// Сбор из CLI: веб-версия неизвестна, это no_data с причиной.
$procRuntime['php'] = ['sapi' => 'cli', 'version' => '8.3.36', 'version_id' => 80336, 'is_web' => false];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($procRuntime, JSON_UNESCAPED_UNICODE));
$cliById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $cliById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт php.web_version: CLI — no_data с причиной',
    ($cliById['php.web_version']['status'] ?? '') === 'no_data'
        && trim((string)($cliById['php.web_version']['reason'] ?? '')) !== '',
    (string)($cliById['php.web_version']['reason'] ?? '')
);
smoke_check(
    'отчёт php.opcache/display_errors/session: CLI — три no_data с причиной',
    ($cliById['php.opcache']['status'] ?? '') === 'no_data'
        && ($cliById['php.display_errors']['status'] ?? '') === 'no_data'
        && ($cliById['php.session']['status'] ?? '') === 'no_data'
        && trim((string)($cliById['php.session']['reason'] ?? '')) !== '',
    (string)($cliById['php.opcache']['status'] ?? '') . ' / '
        . (string)($cliById['php.display_errors']['status'] ?? '') . ' / '
        . (string)($cliById['php.session']['status'] ?? '')
);

// Старый PHP в вебе и свежее ядро: warning у версии, pass у возраста.
$procRuntime['php'] = ['sapi' => 'apache2handler', 'version' => '7.4.33', 'version_id' => 70433, 'is_web' => true];
$procRuntime['core'] = ['version' => '26.150.0', 'date' => '2026-12-12', 'age_days' => 3, 'source' => 'SM_VERSION_DATE'];
file_put_contents($checksSnap . '/data/runtime.json', json_encode($procRuntime, JSON_UNESCAPED_UNICODE));
$oldPhpById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $oldPhpById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт php.web_version: 7.4 — warning',
    ($oldPhpById['php.web_version']['status'] ?? '') === 'warning',
    (string)($oldPhpById['php.web_version']['status'] ?? '')
);
smoke_check(
    'отчёт core.age: 3 дня — pass',
    ($oldPhpById['core.age']['status'] ?? '') === 'pass',
    (string)($oldPhpById['core.age']['status'] ?? '')
);

// Снимок без разделов php/core: два no_data с причиной.
file_put_contents($checksSnap . '/data/runtime.json', json_encode($runtimeBase, JSON_UNESCAPED_UNICODE));
$noProcById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $noProcById[(string)$check['id']] = $check;
}
$noProc = [];
foreach (['php.web_version', 'core.age'] as $id) {
    if (($noProcById[$id]['status'] ?? '') === 'no_data' && trim((string)($noProcById[$id]['reason'] ?? '')) !== '') {
        $noProc[] = $id;
    }
}
smoke_check(
    'отчёт php/web и core: без разделов — два no_data',
    count($noProc) === 2,
    'не no_data: ' . implode(', ', array_diff(['php.web_version', 'core.age'], $noProc))
);
smoke_check(
    'отчёт php.*/core.hashes: без разделов — no_data с причиной',
    ($noProcById['php.opcache']['status'] ?? '') === 'no_data'
        && ($noProcById['php.display_errors']['status'] ?? '') === 'no_data'
        && ($noProcById['php.session']['status'] ?? '') === 'no_data'
        && ($noProcById['core.hashes']['status'] ?? '') === 'no_data',
    'opcache=' . (string)($noProcById['php.opcache']['status'] ?? '')
        . ', core.hashes=' . (string)($noProcById['core.hashes']['status'] ?? '')
);

// 3f. Провайдеры проверок: реестр, формат описаний, ошибки и сборка находок.
$providers = elv_report_providers();
$providerIds = array_keys($providers);
$expectedProviders = [
    'security', 'indexing', 'files', 'code', 'settings_php', 'agents', 'events',
    'cache', 'template', 'db', 'shop', 'security_extra', 'snapshot',
    'infrastructure', 'external', 'server', 'manual', 'lighthouse',
];
$providersOk = $providerIds === $expectedProviders;
foreach ($providers as $provider) {
    $providersOk = $providersOk
        && is_file($provider['file'])
        && function_exists($provider['function'])
        && $provider['title'] !== '';
}
smoke_check(
    'провайдеры: реестр, файлы и функции',
    $providersOk,
    implode(', ', $providerIds)
);

$providerCtx = [
    'manifest' => ['files' => 12, 'warnings' => []],
    'runtime' => [],
    'ddl' => '',
    'dir' => $checksSnap,
    'external' => null,
    'counts' => [],
    'runtime_counts' => [],
];
$snapshotChecks = elv_report_provider_checks('snapshot', $providerCtx);
$externalChecks = elv_report_provider_checks('external', $providerCtx);
$formatOk = count($snapshotChecks) === 2
    && array_column($snapshotChecks, 'id') === ['snapshot.files', 'snapshot.runtime']
    && count($externalChecks) === 8
    && count(array_filter($externalChecks, static fn (array $c): bool => str_starts_with((string)$c['id'], 'http.'))) === 8;
smoke_check(
    'провайдеры: описания в общем формате',
    $formatOk,
    'snapshot: ' . count($snapshotChecks) . ', external: ' . count($externalChecks)
);

$securityChecks = elv_report_provider_checks('security', $providerCtx);
$codeChecks = elv_report_provider_checks('code', $providerCtx);
$manualChecks = elv_report_provider_checks('manual', $providerCtx);
$domainsOk = count($securityChecks) === 2
    && ($securityChecks[0]['id'] ?? '') === 'security.checks'
    && ($securityChecks[0]['status'] ?? '') === 'no_data'
    && array_column($codeChecks, 'id') === ['code.exposed', 'code.suspicious', 'code.init_size']
    && count(array_filter($codeChecks, static fn (array $c): bool => ($c['status'] ?? '') === 'no_data')) === 3
    && count($manualChecks) === 5
    && count(array_filter($manualChecks, static fn (array $c): bool => ($c['status'] ?? '') === 'not_checked')) === 5;
smoke_check(
    'провайдеры: домены без данных дают no_data, ручные пункты на месте',
    $domainsOk,
    'security: ' . count($securityChecks) . ', code: ' . count($codeChecks) . ', manual: ' . count($manualChecks)
);

$unknownProvider = false;
try {
    elv_report_provider_checks('нет-такого', $providerCtx);
} catch (InvalidArgumentException) {
    $unknownProvider = true;
}
smoke_check('провайдеры: неизвестный домен — исключение', $unknownProvider);

// 3g. Магазин: нет модулей — одна честная строка, а не восемь «чисто».
$shopEmpty = elv_report_provider_checks('shop', $providerCtx);
smoke_check(
    'провайдеры: магазин без модулей — not_applicable',
    count($shopEmpty) === 1
        && ($shopEmpty[0]['id'] ?? '') === 'shop.modules'
        && ($shopEmpty[0]['status'] ?? '') === 'not_applicable'
        && str_contains((string)($shopEmpty[0]['value'] ?? ''), 'не установлены'),
    'проверок: ' . count($shopEmpty)
);

// 3h. Магазин с модулями: заказы, неоплаченные, оплата, доставка, каталог,
// цены и обмен с 1С — каждый статус на своей фикстуре.
$shopCtx = $providerCtx;
$shopCtx['manifest'] = [
    'files' => 12,
    'warnings' => [],
    'modules' => [
        ['ID' => 'catalog', 'VERSION' => '25.0.0'],
        ['ID' => 'sale', 'VERSION' => '25.0.0'],
    ],
];
$shopCtx['runtime'] = ['shop' => [
    'orders' => [
        'table' => true,
        'total' => 40,
        'last_date' => gmdate('Y-m-d H:i:s', time() - 2 * 86400),
        'last_30_days' => 12,
        'unpaid' => 3,
        'unpaid_days' => 7,
        'canceled' => 2,
    ],
    'pay_systems' => ['table' => true, 'total' => 2, 'active' => 0],
    'delivery' => ['table' => 'b_sale_delivery', 'total' => 3, 'active' => 0],
    'catalog' => ['products' => 120, 'priced' => 90],
    'exchange' => [
        'table' => true,
        'rows' => 5,
        'last_date' => gmdate('Y-m-d H:i:s', time() - 40 * 86400),
        'stale_days' => 7,
    ],
]];
$shopChecks = elv_report_provider_checks('shop', $shopCtx);
$shopById = [];
foreach ($shopChecks as $check) {
    $shopById[(string)$check['id']] = $check;
}
$shopBuilder = new ElvReportBuilder();
elv_report_apply_checks($shopBuilder, $shopChecks);
$shopStatus = [];
foreach ($shopBuilder->checks as $check) {
    $shopStatus[(string)$check['id']] = (string)$check['status'];
}
$shopStatusesOk = array_column($shopChecks, 'id') === [
    'shop.modules', 'shop.orders', 'shop.orders_unpaid', 'shop.pay_systems',
    'shop.delivery', 'shop.products', 'shop.products_price', 'shop.exchange_1c',
]
    && ($shopStatus['shop.modules'] ?? '') === 'pass'
    && ($shopStatus['shop.orders'] ?? '') === 'pass'
    && ($shopStatus['shop.orders_unpaid'] ?? '') === 'warning'
    && ($shopStatus['shop.pay_systems'] ?? '') === 'warning'
    && ($shopStatus['shop.delivery'] ?? '') === 'info'
    && ($shopStatus['shop.products'] ?? '') === 'pass'
    && ($shopStatus['shop.products_price'] ?? '') === 'warning'
    && ($shopStatus['shop.exchange_1c'] ?? '') === 'warning'
    && str_contains((string)($shopById['shop.products_price']['value'] ?? ''), 'без цены: 30');
smoke_check(
    'провайдеры: магазин с данными — заказы, оплата, каталог, обмен',
    $shopStatusesOk,
    'статусы: ' . implode(', ', $shopStatus)
);

$shopCleanCtx = $shopCtx;
$shopCleanCtx['runtime'] = ['shop' => [
    'orders' => [
        'table' => true,
        'total' => 10,
        'last_date' => gmdate('Y-m-d H:i:s', time() - 3600),
        'last_30_days' => 10,
        'unpaid' => 0,
        'unpaid_days' => 7,
        'canceled' => 0,
    ],
    'pay_systems' => ['table' => true, 'total' => 1, 'active' => 1],
    'delivery' => ['table' => 'b_sale_delivery', 'total' => 2, 'active' => 2],
    'catalog' => ['products' => 50, 'priced' => 50],
    'exchange' => [
        'table' => true,
        'rows' => 9,
        'last_date' => gmdate('Y-m-d H:i:s', time() - 3600),
        'stale_days' => 7,
    ],
]];
$shopClean = elv_report_provider_checks('shop', $shopCleanCtx);
$shopCleanBuilder = new ElvReportBuilder();
elv_report_apply_checks($shopCleanBuilder, $shopClean);
$shopCleanStatus = array_column($shopCleanBuilder->checks, 'status');
$shopCleanOk = count($shopClean) === 8
    && count(array_filter($shopCleanStatus, static fn (string $s): bool => $s === 'pass')) === 8
    && ($shopCleanStatus[0] ?? '') === 'pass';
smoke_check(
    'провайдеры: магазин без замечаний — pass',
    $shopCleanOk,
    'статусы: ' . implode(', ', $shopCleanStatus)
);

$shopNoDataCtx = $shopCtx;
$shopNoDataCtx['runtime'] = [];
$shopNoData = elv_report_provider_checks('shop', $shopNoDataCtx);
smoke_check(
    'провайдеры: магазин без раздела shop — no_data с причиной',
    count($shopNoData) === 2
        && ($shopNoData[1]['id'] ?? '') === 'shop.data'
        && ($shopNoData[1]['status'] ?? '') === 'no_data'
        && trim((string)($shopNoData[1]['reason'] ?? '')) !== '',
    'проверок: ' . count($shopNoData)
);

$shopNoOrdersCtx = $shopCtx;
$shopNoOrdersCtx['runtime'] = ['shop' => [
    'orders' => ['table' => false, 'total' => 0],
    'pay_systems' => ['table' => false, 'total' => 0, 'active' => 0],
    'delivery' => ['table' => null, 'total' => 0, 'active' => 0],
    'catalog' => ['products' => null, 'priced' => null],
    'exchange' => ['table' => false, 'rows' => 0, 'last_date' => null, 'stale_days' => 7],
]];
$shopNoOrders = [];
foreach (elv_report_provider_checks('shop', $shopNoOrdersCtx) as $check) {
    $shopNoOrders[(string)$check['id']] = $check;
}
smoke_check(
    'провайдеры: sale есть, таблицы заказов нет — shop.orders_data no_data',
    ($shopNoOrders['shop.orders_data']['status'] ?? '') === 'no_data'
        && str_contains((string)($shopNoOrders['shop.orders_data']['reason'] ?? ''), 'b_sale_order')
        && !isset($shopNoOrders['shop.orders']),
    (string)($shopNoOrders['shop.orders_data']['reason'] ?? '')
);

$providerBuilder = new ElvReportBuilder();
elv_report_apply_checks($providerBuilder, [[
    'id' => 'snapshot.files',
    'group' => 'Снимок',
    'label' => 'Код проекта собран',
    'value' => '0 файлов',
    'ok' => false,
    'severity' => 'critical',
    'finding' => [
        'title' => 'В снимке нет файлов кода',
        'recommendation' => 'Проверить docroot.',
        'recheck' => 'file_tree.txt',
    ],
]]);
$appliedFinding = $providerBuilder->findings[0] ?? [];
smoke_check(
    'провайдеры: провал описания становится находкой',
    count($providerBuilder->checks) === 1
        && ($providerBuilder->checks[0]['status'] ?? '') === 'critical'
        && ($appliedFinding['title'] ?? '') === 'В снимке нет файлов кода'
        && ($appliedFinding['effect'] ?? '') !== ''
        && ($appliedFinding['effort'] ?? '') !== '',
    (string)($appliedFinding['title'] ?? 'находки нет')
);

// 3g. Внешний контур: факты → проверки без сети.
$headersFull = [
    'strict-transport-security' => 'max-age=31536000',
    'x-content-type-options' => 'nosniff',
    'x-frame-options' => 'SAMEORIGIN',
    'content-security-policy' => "default-src 'self'; frame-ancestors 'self'",
    'referrer-policy' => 'strict-origin-when-cross-origin',
];
$headersFullMissing = elv_external_missing_headers($headersFull, 'https');
smoke_check(
    'внешний слой: все заголовки на месте',
    $headersFullMissing === [],
    implode(', ', $headersFullMissing)
);
$missingHttp = elv_external_missing_headers([], 'http');
smoke_check(
    'внешний слой: по HTTP HSTS не требуется',
    !in_array('Strict-Transport-Security', $missingHttp, true)
        && in_array('Content-Security-Policy', $missingHttp, true),
    implode(', ', $missingHttp)
);

$baseline404 = ['status' => 404, 'body' => 'not found'];
$verdictCases = [
    ['vcs', '/.git/HEAD', 200, "ref: refs/heads/main\n", 'exposed'],
    ['vcs', '/.git/config', 200, "[core]\n\trepositoryformatversion = 0\n", 'exposed'],
    ['vcs', '/.svn/entries', 200, "12\n\ndir\n", 'exposed'],
    ['vcs', '/.hg/requires', 200, "revlogv1\nstore\n", 'exposed'],
    ['vcs', '/.git/HEAD', 200, "<!doctype html><html><body>directory</body></html>", 'unknown'],
    ['vcs', '/probe', 200, "ref: refs/heads/main\n", 'unknown'],
    ['vcs', '/.git/HEAD', 200, "spa", 'unknown'],
    ['secret', '/.env', 200, "APP_KEY=secret\n", 'exposed'],
    ['secret', '/.env', 200, 'просто текст без присваиваний', 'unknown'],
    ['secret', '/.env', 403, 'Forbidden', 'blocked'],
    ['php', '/bitrix/php_interface/dbconn.php', 200, '<?php echo 1;', 'exposed'],
    ['php', '/bitrix/php_interface/dbconn.php', 200, '<html><body>ok</body></html>', 'executes'],
    ['php', '/bitrix/php_interface/dbconn.php', 200, '', 'neutral'],
    ['dir', '/upload/', 200, '<h1>Index of /upload</h1>', 'listing'],
    ['dir', '/upload/', 403, '', 'blocked'],
];
foreach ($verdictCases as [$type, $path, $status, $body, $expected]) {
    $verdict = elv_external_path_verdict(
        ['path' => $path, 'type' => $type],
        ['status' => $status, 'body' => $body, 'bytes' => strlen($body), 'headers' => []],
        $baseline404
    );
    smoke_check('внешний слой: ' . $type . ' ' . $path . ' ' . $status . ' → ' . $expected, $verdict === $expected, $verdict);
}
smoke_check(
    'внешний слой: софт-404 распознан',
    elv_external_path_verdict(
        ['path' => '/.git/HEAD', 'type' => 'vcs'],
        ['status' => 200, 'body' => 'spa', 'bytes' => 3, 'headers' => []],
        ['status' => 200, 'body' => 'spa']
    ) === 'soft_404'
);

$badFacts = [
    'format' => ELV_EXTERNAL_FORMAT,
    'url' => 'https://example.com/',
    'scheme' => 'https',
    'host' => 'example.com',
    'port' => 443,
    'tls' => [
        'attempted' => true, 'ok' => true, 'protocol' => 'TLSv1.3',
        'cipher' => 'TLS_AES_256_GCM_SHA384', 'subject' => 'example.com',
        'issuer' => 'Test CA', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-24',
        'days_left' => 8, 'verified' => true, 'error' => null,
    ],
    'redirect' => ['attempted' => true, 'http_status' => 200, 'location' => null, 'https_ok' => false],
    'headers' => [
        'attempted' => true, 'status' => 200, 'values' => [],
        'missing' => ['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options или CSP frame-ancestors'],
    ],
    'paths' => [
        'checked' => 2,
        'items' => [
            ['path' => '/.git/HEAD', 'type' => 'vcs', 'status' => 200, 'bytes' => 20, 'verdict' => 'exposed'],
            ['path' => '/.env', 'type' => 'secret', 'status' => 404, 'bytes' => 0, 'verdict' => 'blocked'],
        ],
        'exposed' => [
            ['path' => '/.git/HEAD', 'type' => 'vcs', 'status' => 200, 'bytes' => 20, 'verdict' => 'exposed'],
        ],
        'baseline' => ['path' => '/probe/', 'status' => 404, 'bytes' => 10],
        'inconclusive' => false,
    ],
    'ttfb' => ['samples' => [1500, 1600], 'median_ms' => 1550, 'p90_ms' => 1600],
];
$badById = [];
foreach (elv_external_checks($badFacts) as $check) {
    $badById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: плохие факты — четыре warning и один critical',
    ($badById['http.tls']['status'] ?? '') === ''
        && ($badById['http.tls']['ok'] ?? true) === false
        && ($badById['http.tls']['severity'] ?? '') === 'warning'
        && ($badById['http.redirect']['severity'] ?? '') === 'warning'
        && ($badById['http.headers']['severity'] ?? '') === 'warning'
        && ($badById['http.paths']['severity'] ?? '') === 'critical'
        && ($badById['http.ttfb']['severity'] ?? '') === 'warning',
    json_encode(array_map(static fn($c) => $c['severity'], $badById), JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'внешний слой: 8 дней сертификата — находка',
    is_array($badById['http.tls']['finding'] ?? null)
        && str_contains((string)$badById['http.tls']['finding']['title'], 'истекает'),
    (string)($badById['http.tls']['finding']['title'] ?? '')
);
$ttfbConnectFacts = $badFacts;
$ttfbConnectFacts['ttfb']['connect_median_ms'] = 50;
$ttfbConnectById = [];
foreach (elv_external_checks($ttfbConnectFacts) as $check) {
    $ttfbConnectById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: TTFB и подключение разделены',
    str_contains((string)($ttfbConnectById['http.ttfb']['value'] ?? ''), 'подключение 50'),
    (string)($ttfbConnectById['http.ttfb']['value'] ?? '')
);

$tlsReasonFacts = $badFacts;
$tlsReasonFacts['tls'] = [
    'attempted' => true, 'ok' => false, 'protocol' => 'версия не определена',
    'cipher' => null, 'verified' => false,
    'error' => 'сертификат не получен из контекста потока',
];
$tlsReasonById = [];
foreach (elv_external_checks($tlsReasonFacts) as $check) {
    $tlsReasonById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: причина отказа TLS в no_data и reason',
    ($tlsReasonById['http.tls']['status'] ?? '') === 'no_data'
        && str_contains((string)($tlsReasonById['http.tls']['reason'] ?? ''), 'сертификат не получен из контекста потока'),
    (string)($tlsReasonById['http.tls']['reason'] ?? '')
);

$goodFacts = $badFacts;
$goodFacts['tls']['days_left'] = 120;
$goodFacts['tls']['valid_to'] = '2027-04-01';
$goodFacts['redirect'] = ['attempted' => true, 'http_status' => 301, 'location' => 'https://example.com/', 'https_ok' => true];
$goodFacts['headers'] = ['attempted' => true, 'status' => 200, 'values' => $headersFull, 'missing' => []];
$goodFacts['paths'] = [
    'checked' => 1,
    'items' => [['path' => '/.git/HEAD', 'type' => 'vcs', 'status' => 404, 'bytes' => 0, 'verdict' => 'blocked']],
    'exposed' => [],
    'baseline' => ['path' => '/probe/', 'status' => 404, 'bytes' => 10],
    'inconclusive' => false,
];
$goodFacts['ttfb'] = ['samples' => [180, 200, 210], 'median_ms' => 200, 'p90_ms' => 210];
$goodFacts['static'] = [
    'attempted' => true, 'url' => 'https://example.com/local/assets/app.css', 'type' => 'css',
    'status' => 200, 'compressed' => true, 'content_encoding' => 'br',
    'cache_control' => 'public, max-age=31536000', 'expires' => '', 'cache_ttl' => 31536000,
    'cacheable' => true,
];
$goodFacts['seo'] = [
    'attempted' => true, 'title' => 'Example — главная', 'title_length' => 18,
    'has_description' => true, 'description_length' => 80,
    'has_canonical' => true, 'canonical' => 'https://example.com/', 'canonical_host' => 'example.com',
    'canonical_host_match' => true, 'h1_count' => 1, 'images' => 3, 'images_without_alt' => 0,
];
$goodFacts['sitemap'] = [
    'attempted' => true, 'url' => 'https://example.com/sitemap.xml', 'status' => 200,
    'content_type' => 'application/xml', 'is_index' => false, 'urls' => 12, 'error' => null,
];
$goodPass = [];
foreach (elv_external_checks($goodFacts) as $check) {
    if (($check['ok'] ?? false) === true) {
        $goodPass[] = (string)$check['id'];
    }
}
$expectedPassIds = [
    'http.tls', 'http.redirect', 'http.headers', 'http.paths', 'http.ttfb',
    'http.static', 'http.seo', 'http.sitemap',
];
smoke_check(
    'внешний слой: хорошие факты — восемь pass',
    count($goodPass) === 8,
    'не pass: ' . implode(', ', array_diff($expectedPassIds, $goodPass))
);

// 3h. Веб-страница: внешний контур только из белого списка или готового файла.
$auditWhitelist = ['https://site.example', 'https://site.example/'];
$auditDataDir = $root . '/elv-audit-data';
@mkdir($auditDataDir, 0777, true);
smoke_check(
    'elv-audit SSRF: канонический корень URL',
    elv_audit_external_canonical_url('HTTPS://Site.Example:443') === 'https://site.example/'
        && elv_audit_external_canonical_url('https://site.example/sub/') === null
        && elv_audit_external_canonical_url('https://user@site.example/') === null
        && elv_audit_external_canonical_url('javascript:alert(1)') === null,
    (string)elv_audit_external_canonical_url('HTTPS://Site.Example:443')
);
smoke_check(
    'elv-audit SSRF: свой URL разрешён, чужой и метаданные облака отклонены',
    elv_audit_external_allowed('https://SITE.example/', $auditWhitelist)
        && !elv_audit_external_allowed('https://evil.example/', $auditWhitelist)
        && !elv_audit_external_allowed('http://169.254.169.254/', $auditWhitelist),
    'evil=' . json_encode(elv_audit_external_allowed('https://evil.example/', $auditWhitelist))
);
$choiceAllowed = elv_audit_external_choice('url:https://site.example/', $auditWhitelist, $auditDataDir);
$choiceForeign = elv_audit_external_choice('url:https://evil.example/', $auditWhitelist, $auditDataDir);
smoke_check(
    'elv-audit SSRF: URL из формы — только из белого списка',
    ($choiceAllowed['ok'] ?? false) === true
        && ($choiceAllowed['url'] ?? '') === 'https://site.example/'
        && ($choiceForeign['ok'] ?? true) === false
        && str_contains((string)($choiceForeign['error'] ?? ''), 'белый список'),
    (string)($choiceForeign['error'] ?? '')
);

$auditExternalFile = $auditDataDir . '/external.json';
file_put_contents($auditExternalFile, '{"format":');
$brokenState = elv_audit_external_file_state($auditExternalFile);
$brokenChoice = elv_audit_external_choice('file', $auditWhitelist, $auditDataDir);
smoke_check(
    'elv-audit: битый external.json отклонён',
    ($brokenState['ok'] ?? true) === false
        && ($brokenChoice['ok'] ?? true) === false
        && str_contains((string)($brokenChoice['error'] ?? ''), 'external.json отклонён'),
    (string)($brokenChoice['error'] ?? '')
);
file_put_contents($auditExternalFile, json_encode([
    'format' => ELV_EXTERNAL_FORMAT,
    'url' => 'https://site.example/',
    'scheme' => 'https',
], JSON_UNESCAPED_UNICODE));
$incompleteChoice = elv_audit_external_choice('file', $auditWhitelist, $auditDataDir);
smoke_check(
    'elv-audit: external.json без разделов отклонён',
    ($incompleteChoice['ok'] ?? true) === false
        && str_contains((string)($incompleteChoice['error'] ?? ''), 'нет раздела'),
    (string)($incompleteChoice['error'] ?? '')
);
file_put_contents($auditExternalFile, json_encode($goodFacts, JSON_UNESCAPED_UNICODE));
$validState = elv_audit_external_file_state($auditExternalFile);
$validChoice = elv_audit_external_choice('file', $auditWhitelist, $auditDataDir);
smoke_check(
    'elv-audit: готовый external.json принят',
    ($validState['ok'] ?? false) === true
        && ($validChoice['ok'] ?? false) === true
        && ($validChoice['file'] ?? '') === str_replace('\\', '/', $auditExternalFile),
    (string)($validChoice['error'] ?? '')
);
$extArchive = $root . '/snapshot-ext.tar.gz';
$extCode = elv_snapshot_main([
    'make-snapshot.php',
    '--docroot=' . $site,
    '--out=' . $extArchive,
    '--skip-db',
    '--skip-meta',
    '--skip-runtime',
    '--external-file=' . $auditExternalFile,
]);
$extHasExternal = false;
if (is_file($extArchive)) {
    foreach (new RecursiveIteratorIterator(new PharData($extArchive)) as $extFile) {
        $extPath = str_replace('\\', '/', $extFile->getPathname());
        if (str_ends_with($extPath, '/data/external.json')) {
            $extHasExternal = true;
            break;
        }
    }
}
smoke_check(
    'снимок: --external-file кладёт готовый data/external.json',
    $extCode === 0 && $extHasExternal,
    'код ' . $extCode . ', external=' . ($extHasExternal ? 'да' : 'нет')
);

$cspOnlyFacts = $goodFacts;
$cspOnlyFacts['headers']['missing'] = ['Content-Security-Policy', 'Referrer-Policy'];
$cspOnlyById = [];
foreach (elv_external_checks($cspOnlyFacts) as $check) {
    $cspOnlyById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: CSP и Referrer-Policy — мягкая проверка (info, без находки)',
    ($cspOnlyById['http.headers']['ok'] ?? false) === true
        && ($cspOnlyById['http.headers']['severity'] ?? null) === 'info'
        && ($cspOnlyById['http.headers']['finding'] ?? null) === null,
    (string)($cspOnlyById['http.headers']['status'] ?? '') . ' / ' . (string)($cspOnlyById['http.headers']['severity'] ?? '')
);

$httpFacts = $goodFacts;
$httpFacts['scheme'] = 'http';
$httpFacts['url'] = 'http://example.com/';
$httpFacts['tls'] = ['attempted' => false, 'ok' => false, 'error' => null];
$httpFacts['redirect'] = ['attempted' => false, 'http_status' => 0, 'location' => null, 'https_ok' => false];
$httpById = [];
foreach (elv_external_checks($httpFacts) as $check) {
    $httpById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: HTTP — TLS и редирект неприменимы',
    ($httpById['http.tls']['status'] ?? '') === 'not_applicable'
        && ($httpById['http.redirect']['status'] ?? '') === 'not_applicable'
        && ($httpById['http.headers']['ok'] ?? false) === true,
    (string)($httpById['http.tls']['status'] ?? '') . ', ' . (string)($httpById['http.redirect']['status'] ?? '')
);

$wafFacts = $goodFacts;
$wafItems = [];
foreach (['/.git/HEAD', '/.env', '/bitrix/tools/', '/upload/', '/1c/'] as $path) {
    $wafItems[] = ['path' => $path, 'type' => 'vcs', 'status' => 403, 'bytes' => 0, 'verdict' => 'blocked'];
}
$wafFacts['paths'] = [
    'checked' => count($wafItems),
    'items' => $wafItems,
    'exposed' => [],
    'baseline' => ['path' => '/probe/', 'status' => 403, 'bytes' => 10],
    'inconclusive' => false,
];
$wafById = [];
foreach (elv_external_checks($wafFacts) as $check) {
    $wafById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: массовые 403 — предупреждение WAF/CDN, не critical',
    ($wafById['http.paths']['ok'] ?? true) === false
        && ($wafById['http.paths']['severity'] ?? '') === 'warning'
        && str_contains((string)($wafById['http.paths']['finding']['title'] ?? ''), 'WAF/CDN'),
    (string)($wafById['http.paths']['severity'] ?? '') . ' / ' . (string)($wafById['http.paths']['finding']['title'] ?? '')
);
smoke_check(
    'внешний слой: exposed на фоне 403 остаётся critical',
    ($badById['http.paths']['severity'] ?? '') === 'critical',
    (string)($badById['http.paths']['severity'] ?? '')
);

$softFacts = $goodFacts;
$softFacts['paths']['inconclusive'] = true;
$softFacts['paths']['items'] = [];
$softFacts['paths']['exposed'] = [];
$softById = [];
foreach (elv_external_checks($softFacts) as $check) {
    $softById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: софт-404 — paths no_data с причиной',
    ($softById['http.paths']['status'] ?? '') === 'no_data'
        && trim((string)($softById['http.paths']['reason'] ?? '')) !== '',
    (string)($softById['http.paths']['reason'] ?? '')
);

$unknownFormat = $goodFacts;
$unknownFormat['format'] = 'unknown/1';
$unknownById = elv_external_checks($unknownFormat);
smoke_check(
    'внешний слой: чужой формат — no_data',
    ($unknownById[0]['id'] ?? '') === 'http.tls' && ($unknownById[0]['status'] ?? '') === 'no_data',
    (string)($unknownById[0]['status'] ?? '')
);

$noExternal = elv_external_checks(null);
$noExternalNoData = 0;
foreach ($noExternal as $check) {
    if (($check['status'] ?? '') === 'no_data' && trim((string)($check['reason'] ?? '')) !== '') {
        $noExternalNoData++;
    }
}
smoke_check('внешний слой: без external.json — восемь no_data', $noExternalNoData === 8, 'no_data=' . $noExternalNoData);

$parsedSeo = elv_external_parse_html_facts(
    '<html><head><title> Привет </title><meta name="description" content="Описание">'
    . '<link rel="canonical" href="https://example.com/"></head>'
    . '<body><h1>Заголовок</h1><img src="/a.jpg" alt=""><img src="/b.jpg"></body></html>',
    'example.com'
);
smoke_check(
    'внешний слой: разбор SEO главной',
    ($parsedSeo['title'] ?? '') === 'Привет'
        && ($parsedSeo['has_description'] ?? false) === true
        && ($parsedSeo['canonical_host_match'] ?? false) === true
        && ($parsedSeo['h1_count'] ?? 0) === 1
        && ($parsedSeo['images_without_alt'] ?? -1) === 1,
    json_encode($parsedSeo, JSON_UNESCAPED_UNICODE)
);

$badStaticFacts = $goodFacts;
$badStaticFacts['static']['compressed'] = false;
$badStaticFacts['static']['cacheable'] = false;
$badSeoFacts = $goodFacts;
$badSeoFacts['seo']['h1_count'] = 2;
$badSeoFacts['seo']['canonical_host_match'] = false;
$badSitemapFacts = $goodFacts;
$badSitemapFacts['sitemap']['status'] = 404;
$badSitemapFacts['sitemap']['urls'] = 0;
$newBadById = [];
foreach (elv_external_checks($badStaticFacts + ['x' => 1]) as $check) {
    $newBadById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: статика без сжатия и кэша — warning',
    ($newBadById['http.static']['severity'] ?? '') === 'warning'
        && ($newBadById['http.static']['ok'] ?? true) === false
        && is_array($newBadById['http.static']['finding'] ?? null),
    (string)($newBadById['http.static']['severity'] ?? '')
);
$badSeoById = [];
foreach (elv_external_checks($badSeoFacts) as $check) {
    $badSeoById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: неполная SEO-разметка — warning',
    ($badSeoById['http.seo']['severity'] ?? '') === 'warning'
        && ($badSeoById['http.seo']['ok'] ?? true) === false
        && str_contains((string)($badSeoById['http.seo']['value'] ?? ''), 'canonical'),
    (string)($badSeoById['http.seo']['value'] ?? '')
);
$badSitemapById = [];
foreach (elv_external_checks($badSitemapFacts) as $check) {
    $badSitemapById[(string)$check['id']] = $check;
}
smoke_check(
    'внешний слой: sitemap 404 — warning',
    ($badSitemapById['http.sitemap']['severity'] ?? '') === 'warning'
        && ($badSitemapById['http.sitemap']['ok'] ?? true) === false,
    (string)($badSitemapById['http.sitemap']['severity'] ?? '')
);

$externalFindings = elv_external_findings($badFacts);
smoke_check(
    'внешний слой: находки в формате отчёта',
    count($externalFindings['findings']) === 5
        && ($externalFindings['findings'][0]['domain'] ?? '') === 'external'
        && ($externalFindings['findings'][0]['effect'] ?? '') !== ''
        && ($externalFindings['findings'][0]['effort'] ?? '') !== '',
    'находок ' . count($externalFindings['findings'])
);

// Отчёт подхватывает data/external.json и отдаёт проверки домена external.
file_put_contents($checksSnap . '/data/external.json', json_encode($badFacts, JSON_UNESCAPED_UNICODE));
$extById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $extById[(string)$check['id']] = $check;
}
smoke_check(
    'отчёт http.paths: домен external и critical',
    ($extById['http.paths']['domain'] ?? '') === 'external'
        && ($extById['http.paths']['status'] ?? '') === 'critical',
    (string)($extById['http.paths']['domain'] ?? '') . ' / ' . (string)($extById['http.paths']['status'] ?? '')
);
smoke_check(
    'отчёт http.tls: 8 дней — warning',
    ($extById['http.tls']['status'] ?? '') === 'warning',
    (string)($extById['http.tls']['status'] ?? '')
);
unlink($checksSnap . '/data/external.json');
$noExtById = [];
foreach (elv_report_generate($checksSnap, null, ['no_html' => true])['checks'] as $check) {
    $noExtById[(string)$check['id']] = $check;
}
$noExtNoData = 0;
foreach ([
    'http.tls', 'http.redirect', 'http.headers', 'http.paths', 'http.ttfb',
    'http.static', 'http.seo', 'http.sitemap',
] as $id) {
    if (($noExtById[$id]['status'] ?? '') === 'no_data') {
        $noExtNoData++;
    }
}
smoke_check(
    'отчёт http.*: без external.json — восемь no_data',
    $noExtNoData === 8,
    'no_data=' . $noExtNoData
);
$coverage = is_array($checkReport['summary']['coverage'] ?? null) ? $checkReport['summary']['coverage'] : [];
$domainRows = is_array($checkReport['domains'] ?? null) ? $checkReport['domains'] : [];
$domainChecks = array_sum(array_map(static fn(array $row): int => (int)($row['checks'] ?? 0), $domainRows));
smoke_check(
    'отчёт: покрытие и домены в summary',
    count(array_filter(
        ['checked', 'total', 'no_data', 'not_checked', 'not_applicable'],
        static fn(string $key): bool => array_key_exists($key, $coverage)
    )) === 5
        && (int)($coverage['total'] ?? -1) === count($checkReport['checks'])
        && (int)($coverage['checked'] ?? 0) + (int)($coverage['no_data'] ?? 0)
            + (int)($coverage['not_checked'] ?? 0) + (int)($coverage['not_applicable'] ?? 0) === count($checkReport['checks'])
        && $domainRows !== []
        && $domainChecks === count($checkReport['checks']),
    json_encode($coverage, JSON_UNESCAPED_UNICODE) . '; доменов ' . count($domainRows)
);

// 4. Карточка находки: домен, рекомендация, последствие, трудозатраты, перепроверка.
$b = new ElvReportBuilder();
$b->check('smoke.finding', 'Безопасность', 'Тестовая проверка', 'плохо', false, 'warning', [
    'title' => 'Тестовая находка',
    'recommendation' => 'Включить настройку',
    'recheck' => 'Открыть настройки',
]);
$card = $b->findings[0] ?? [];
$missing = [];
foreach (['domain', 'recommendation', 'effect', 'effort', 'recheck'] as $field) {
    if (trim((string)($card[$field] ?? '')) === '') {
        $missing[] = $field;
    }
}
smoke_check('карточка находки: поля заполнены', $missing === [], 'пусто: ' . implode(', ', $missing));
smoke_check('карточка находки: домен группы', ($card['domain'] ?? '') === 'security', 'domain=' . (string)($card['domain'] ?? ''));

$b->check('smoke.no_data', 'Не проверялось', 'Тест без данных', 'нет доступа', false, 'info', null, 'no_data');
$noData = $b->checks[array_key_last($b->checks)];
smoke_check('no_data: причина указана', trim((string)($noData['reason'] ?? '')) !== '');

$b->check('smoke.not_checked', 'Не проверялось', 'Тест без проверки', 'нет SSH', false, 'info', null, 'not_checked', 'нет доступа к серверу');
$notChecked = $b->checks[array_key_last($b->checks)];
smoke_check('not_checked: причина из аргумента', ($notChecked['reason'] ?? '') === 'нет доступа к серверу', (string)($notChecked['reason'] ?? ''));
foreach (['warning', 'critical'] as $badSeverity) {
    $invariantCaught = false;
    try {
        $b->check('smoke.invariant', 'Безопасность', 'Тест', 'плохо', false, $badSeverity, null);
    } catch (InvalidArgumentException) {
        $invariantCaught = true;
    }
    smoke_check(
        'инвариант check(): ' . $badSeverity . ' без finding отвергается',
        $invariantCaught
    );
}

// 5. Ручной чек-лист: слои, поля, статусы, уникальность, раздел в отчёте.
$layers = elv_report_manual_layers();
$manualItems = elv_report_manual_checklist();
$manualMissing = [];
$manualIds = [];
$manualStatuses = [];
$layerHits = [];
foreach ($manualItems as $index => $item) {
    foreach (['id', 'layer', 'item', 'where', 'expect', 'status', 'why'] as $field) {
        if (trim((string)($item[$field] ?? '')) === '') {
            $manualMissing[] = $index . ':' . $field;
        }
    }
    $manualIds[] = (string)($item['id'] ?? '');
    $manualStatuses[(string)($item['status'] ?? '')] = true;
    $layerHits[(string)($item['layer'] ?? '')] = true;
}
smoke_check('ручной чек-лист: поля заполнены', $manualMissing === [], 'пусто: ' . implode(', ', $manualMissing));
smoke_check('ручной чек-лист: 18 пунктов в 4 слоях', count($manualItems) === 18 && count($layerHits) === count($layers), 'пунктов ' . count($manualItems) . ', слоёв ' . count($layerHits));
smoke_check('ручной чек-лист: id уникальны', count(array_unique($manualIds)) === count($manualIds));
smoke_check('ручной чек-лист: статусы manual и not_checked', isset($manualStatuses['manual'], $manualStatuses['not_checked']) && count($manualStatuses) === 2, implode(', ', array_keys($manualStatuses)));
$findings = is_array($findings ?? null) ? $findings : [];
$manualInReport = is_array($findings['manual']['items'] ?? null) ? $findings['manual']['items'] : [];
smoke_check('отчёт: ручной чек-лист в findings.json', count($manualInReport) === count($manualItems), 'в отчёте ' . count($manualInReport));

// 5b. Визуальный слой report.html: статусы, легенда, сводка, план, домены, подвал.
$snapshotHtml = is_file($snapshotDir . '/report.html')
    ? (string)file_get_contents($snapshotDir . '/report.html')
    : '';
$checkHtml = elv_report_render_html($checkReport);
$statusMeta = elv_report_status_meta();
smoke_check(
    'отчёт-вид: 7 статусов с иконками, подписями и классами',
    count($statusMeta) === 7
        && array_keys($statusMeta) === ['pass', 'warning', 'critical', 'info', 'no_data', 'not_checked', 'not_applicable']
        && count(array_unique(array_column($statusMeta, 'icon'))) === 7
        && count(array_unique(array_column($statusMeta, 'label'))) === 7
        && ($statusMeta['no_data']['class'] ?? '') !== 'ok'
        && ($statusMeta['not_checked']['class'] ?? '') !== 'ok'
        && ($statusMeta['no_data']['label'] ?? '') !== 'норма'
        && ($statusMeta['not_checked']['label'] ?? '') !== 'норма',
    json_encode($statusMeta, JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'отчёт-вид: самодостаточность — без <script> и внешних <link>',
    $snapshotHtml !== ''
        && !preg_match('/<\s*(script|link)\b/i', $snapshotHtml)
        && !str_contains($snapshotHtml, '@import')
        && str_contains($snapshotHtml, '<style>')
        && !preg_match('/<\s*(script|link)\b/i', $checkHtml),
    'snapshot ' . strlen($snapshotHtml) . ' байт, карточка ' . strlen($checkHtml) . ' байт'
);
$legendHtml = preg_match('/<details class="legend" open>.*?<\/details>/s', $snapshotHtml, $legendM)
    ? $legendM[0]
    : '';
$legendBadges = true;
foreach (['sev-critical', 'sev-warning', 'sev-info', 'st-pass', 'st-no_data', 'st-not_checked', 'st-not_applicable'] as $badgeClass) {
    if (!str_contains($snapshotHtml, 'class="badge ' . $badgeClass . '"')) {
        $legendBadges = false;
    }
}
smoke_check(
    'отчёт-вид: легенда из 7 строк и 7 статусов',
    $legendHtml !== '' && substr_count($legendHtml, '<li>') === 7
        && substr_count($legendHtml, 'class="badge') === 7
        && $legendBadges,
    'строк ' . substr_count($legendHtml, '<li>')
);
$cssOk = true;
foreach ([
    'td.st.ok::before', 'td.st.fail::before', 'td.st.critical::before', 'td.st.info::before',
    'td.st.nodata::before', 'td.st.notchk::before', 'td.st.na::before',
    '@media print', 'print-color-adjust:exact', 'td.st.nodata', 'td.st.notchk',
    '.risk-callout.sev-critical', '.risk-callout.sev-warning', '.risk-callout.sev-info',
] as $cssNeedle) {
    if (!str_contains($snapshotHtml, $cssNeedle)) {
        $cssOk = false;
    }
}
smoke_check('отчёт-вид: CSS иконок статусов и печать без цветовой зависимости', $cssOk);
$checksSection = preg_match('/<section id="checks">.*?<\/section>/s', $snapshotHtml, $checksM)
    ? $checksM[0]
    : '';
smoke_check(
    'отчёт-вид: no_data и not_checked — свои классы, не «норма»',
    $checksSection !== ''
        && str_contains($checksSection, '<td class="st nodata" aria-label="Статус проверки: нет данных">нет данных</td>')
        && str_contains($checksSection, '<td class="st notchk" aria-label="Статус проверки: не проверялось">не проверялось</td>')
        && !str_contains($checksSection, 'st skip')
        && preg_match('/<td class="st ok"[^>]*>(?:нет данных|не проверялось)/u', $checksSection) === 0,
    'nodata ' . substr_count($checksSection, 'class="st nodata"')
        . ', notchk ' . substr_count($checksSection, 'class="st notchk"')
);
$cov = is_array($findings['summary']['coverage'] ?? null) ? $findings['summary']['coverage'] : [];
$covOk = $cov !== []
    && str_contains($snapshotHtml, 'class="cov" id="coverage"')
    && str_contains(
        $snapshotHtml,
        'проверено ' . (int)($cov['checked'] ?? -1) . ' из ' . (int)($cov['total'] ?? -1)
    )
    && preg_match_all('/class="d-(?:crit|warn|info|ok|nodata|notchk|na)"/', $snapshotHtml) === 7;
smoke_check(
    'отчёт-вид: блок покрытия и 7 статусов в сводке',
    $covOk,
    'checked ' . (int)($cov['checked'] ?? -1) . ' из ' . (int)($cov['total'] ?? -1)
);
$topFindings = min(3, count($checkReport['findings']));
$topHtml = preg_match('/<div class="top3">(.*?)<\/div>/s', $checkHtml, $topM) ? $topM[1] : '';
smoke_check(
    'отчёт-вид: топ-3 «что чинить первым»',
    $topFindings > 0 && $topHtml !== '' && substr_count($topHtml, '<li>') === $topFindings,
    'находок ' . $topFindings . ', в топе ' . substr_count($topHtml, '<li>')
);
$effortClasses = elv_report_effort_class('≈0,5 ч администратора')[0] === 'quick'
    && elv_report_effort_class('≈0,5–1 ч DevOps')[0] === 'quick'
    && elv_report_effort_class('≈1 ч администратора')[0] === 'mid'
    && elv_report_effort_class('≈2 ч администратора')[0] === 'mid'
    && elv_report_effort_class('≈1 ч разработчика')[0] === 'big'
    && elv_report_effort_class('≈1 ч DevOps')[0] === 'big'
    && elv_report_effort_class('≈10 ч администратора')[0] === 'big';
smoke_check('отчёт-вид: группы трудозатрат quick/mid/big', $effortClasses);
$syntheticFindings = [
    ['id' => 'q1', 'severity' => 'warning', 'title' => 'Q1', 'recommendation' => 'R1', 'effort' => '≈0,5 ч администратора'],
    ['id' => 'q2', 'severity' => 'info', 'title' => 'Q2', 'recommendation' => 'R2', 'effort' => '≈0,25 ч администратора'],
    ['id' => 'q3', 'severity' => 'info', 'title' => 'Q3', 'recommendation' => 'R3', 'effort' => '≈0,5 ч DevOps'],
    ['id' => 'b1', 'severity' => 'critical', 'title' => 'B1', 'recommendation' => 'R4', 'effort' => '≈8 ч разработчика'],
];
$syntheticPlan = elv_report_render_action_plan($syntheticFindings);
$quickBucket = preg_match('/Быстрые победы.*?<ul>(.*?)<\/ul>/s', $syntheticPlan, $quickM)
    ? substr_count($quickM[1], '<li>')
    : 0;
smoke_check(
    'отчёт-вид: «Быстрые победы» — ≥3 находки и группа разработчика',
    $quickBucket === 3
        && str_contains($syntheticPlan, 'Требует разработчика/DevOps')
        && substr_count($syntheticPlan, '<li>') === 4,
    'быстрых ' . $quickBucket . ', всего ' . substr_count($syntheticPlan, '<li>')
);
$planHtml = preg_match('/<section id="action-plan">.*?<\/section>/s', $checkHtml, $planM) ? $planM[0] : '';
smoke_check(
    'отчёт-вид: план работ перечисляет все находки',
    $planHtml !== ''
        && substr_count($planHtml, '<li>') === count($checkReport['findings'])
        && str_contains($planHtml, 'class="action-plan"'),
    'находок ' . count($checkReport['findings']) . ', в плане ' . substr_count($planHtml, '<li>')
);
$findingCount = count($checkReport['findings']);
smoke_check(
    'отчёт-вид: блок риска на каждой находке',
    $findingCount > 0
        && substr_count($checkHtml, 'class="risk-callout sev-') === $findingCount
        && substr_count($checkHtml, 'class="risk-callout') === $findingCount,
    'находок ' . $findingCount . ', блоков ' . substr_count($checkHtml, 'class="risk-callout')
);
$passCount = 0;
foreach ($checkReport['checks'] as $check) {
    if (($check['status'] ?? '') === 'pass') {
        $passCount++;
    }
}
$positiveExpected = min(7, $passCount);
$positivesHtml = preg_match('/<section id="positives".*?<\/section>/s', $checkHtml, $posM) ? $posM[0] : '';
smoke_check(
    'отчёт-вид: «Что уже сделано хорошо» — до 7 значимых pass',
    $positiveExpected > 0
        && $positivesHtml !== ''
        && substr_count($positivesHtml, '<li>') === $positiveExpected
        && !str_contains($positivesHtml, 'нет данных'),
    'pass ' . $passCount . ', показано ' . substr_count($positivesHtml, '<li>')
);
$domainCount = count($checkReport['domains']);
smoke_check(
    'отчёт-вид: иконки и полосы покрытия у всех доменов',
    $domainCount > 0
        && preg_match_all('/<td><span class="dom-ico">.*?<\/span>/u', $checkHtml) === $domainCount
        && substr_count($checkHtml, 'class="bar dom-bar"') === $domainCount
        && substr_count($checkHtml, 'class="dom-bar"') === 0,
    'доменов ' . $domainCount
        . ', иконок в таблице ' . preg_match_all('/<td><span class="dom-ico">.*?<\/span>/u', $checkHtml)
        . ', полос ' . substr_count($checkHtml, 'class="bar dom-bar"')
);
$footerHtml = preg_match('/<footer>.*?<\/footer>/s', $checkHtml, $footerM) ? $footerM[0] : '';
$glossaryHtml = preg_match('/<details class="legend glossary" id="glossary" open>.*?<\/details>/s', $checkHtml, $glossaryM)
    ? $glossaryM[0]
    : '';
smoke_check(
    'отчёт-вид: подвал — команда реестра и глоссарий ≥12 терминов',
    $footerHtml !== ''
        && str_contains($footerHtml, '--snapshot=... --registry-csv=tasks.csv --registry-md=tasks.md')
        && str_contains($footerHtml, 'id="glossary"')
        && substr_count($glossaryHtml, '<dt>') >= 12,
    'терминов ' . substr_count($glossaryHtml, '<dt>')
);
$orderOk = true;
if ($positiveExpected > 0) {
    $pSummary = strpos($checkHtml, 'id="summary"');
    $pPositive = strpos($checkHtml, 'id="positives"');
    $pPlan = strpos($checkHtml, 'id="action-plan"');
    $pFindings = strpos($checkHtml, 'id="findings"');
    $orderOk = $pSummary !== false && $pPositive !== false && $pPlan !== false && $pFindings !== false
        && $pSummary < $pPositive && $pPositive < $pPlan && $pPlan < $pFindings;
}
smoke_check('отчёт-вид: порядок — сводка → хорошо → план → находки', $orderOk);

// 6. Сравнение отчётов: новые, закрытые, оставшиеся, смена критичности и проверок.
$cmpBefore = [
    'snapshot' => ['collected_at' => '2026-01-01T00:00:00+00:00', 'docroot' => '/site'],
    'summary' => ['score' => 40, 'checks' => 10, 'checks_ok' => 5, 'critical' => 1, 'warning' => 2, 'info' => 1],
    'checks' => [
        ['id' => 'a', 'group' => 'Безопасность', 'label' => 'A', 'value' => 'x', 'status' => 'pass'],
        ['id' => 'b', 'group' => 'Безопасность', 'label' => 'B', 'value' => 'y', 'status' => 'warning'],
        ['id' => 'gone', 'group' => 'Кеш', 'label' => 'Gone', 'value' => 'z', 'status' => 'pass'],
    ],
    'findings' => [
        ['id' => 'f.keep', 'group' => 'Безопасность', 'severity' => 'warning', 'title' => 'Keep', 'object' => 'o1', 'recommendation' => 'r1', 'effort' => 'e1'],
        ['id' => 'f.closed', 'group' => 'Безопасность', 'severity' => 'critical', 'title' => 'Closed', 'object' => 'o2', 'recommendation' => 'r2', 'effort' => 'e2'],
        ['id' => 'f.sev', 'group' => 'Кеш', 'severity' => 'info', 'title' => 'Sev', 'object' => 'o3', 'recommendation' => 'r3', 'effort' => 'e3'],
    ],
];
$cmpAfter = [
    'snapshot' => ['collected_at' => '2026-01-02T00:00:00+00:00', 'docroot' => '/site'],
    'summary' => ['score' => 55, 'checks' => 11, 'checks_ok' => 6, 'critical' => 0, 'warning' => 3, 'info' => 1],
    'checks' => [
        ['id' => 'a', 'group' => 'Безопасность', 'label' => 'A', 'value' => 'x', 'status' => 'pass'],
        ['id' => 'b', 'group' => 'Безопасность', 'label' => 'B', 'value' => 'y', 'status' => 'info'],
        ['id' => 'new', 'group' => 'Кеш', 'label' => 'New', 'value' => 'v', 'status' => 'pass'],
    ],
    'findings' => [
        ['id' => 'f.keep', 'group' => 'Безопасность', 'severity' => 'warning', 'title' => 'Keep', 'object' => 'o1', 'recommendation' => 'r1', 'effort' => 'e1'],
        ['id' => 'f.sev', 'group' => 'Кеш', 'severity' => 'warning', 'title' => 'Sev', 'object' => 'o3', 'recommendation' => 'r3', 'effort' => 'e3'],
        ['id' => 'f.new', 'group' => 'Кеш', 'severity' => 'critical', 'title' => 'New', 'object' => 'o4', 'recommendation' => 'r4', 'effort' => 'e4'],
    ],
];
$cmp = elv_compare_reports($cmpBefore, $cmpAfter);
$cmpIds = static function (array $rows): array {
    return array_map(static fn(array $row): string => (string)($row['id'] ?? ''), $rows);
};
smoke_check('сравнение: новая находка', $cmpIds($cmp['findings']['new']) === ['f.new'], implode(',', $cmpIds($cmp['findings']['new'])));
smoke_check('сравнение: закрытая находка', $cmpIds($cmp['findings']['closed']) === ['f.closed'], implode(',', $cmpIds($cmp['findings']['closed'])));
smoke_check('сравнение: оставшаяся находка', $cmpIds($cmp['findings']['remaining']) === ['f.keep'], implode(',', $cmpIds($cmp['findings']['remaining'])));
$sev = $cmp['findings']['severity_changed'][0] ?? [];
smoke_check(
    'сравнение: смена критичности',
    count($cmp['findings']['severity_changed']) === 1 && ($sev['id'] ?? '') === 'f.sev'
        && ($sev['severity_before'] ?? '') === 'info' && ($sev['severity'] ?? '') === 'warning',
    (string)($sev['id'] ?? '') . ': ' . (string)($sev['severity_before'] ?? '') . '→' . (string)($sev['severity'] ?? '')
);
smoke_check(
    'сравнение: дельта из summary',
    (int)($cmp['delta']['score'] ?? 0) === 15 && (int)($cmp['delta']['critical'] ?? 0) === -1
        && (int)($cmp['delta']['checks'] ?? 0) === 1 && (int)($cmp['delta']['checks_ok'] ?? 0) === 1,
    json_encode($cmp['delta'], JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'сравнение: проверки появились, исчезли, сменили статус',
    $cmpIds($cmp['checks']['appeared']) === ['new']
        && $cmpIds($cmp['checks']['disappeared']) === ['gone']
        && ($cmp['checks']['status_changed'][0]['id'] ?? '') === 'b'
        && ($cmp['checks']['status_changed'][0]['status_before'] ?? '') === 'warning',
    'appeared ' . count($cmp['checks']['appeared']) . ', disappeared ' . count($cmp['checks']['disappeared']) . ', changed ' . count($cmp['checks']['status_changed'])
);
$domains = [];
foreach ($cmp['domains'] as $domain) {
    $domains[(string)$domain['group']] = $domain;
}
smoke_check(
    'сравнение: домены считают находки и проверки',
    (int)($domains['Кеш']['findings_before'] ?? -1) === 1 && (int)($domains['Кеш']['findings_after'] ?? -1) === 2
        && (int)($domains['Безопасность']['checks_before'] ?? -1) === 2 && (int)($domains['Безопасность']['checks_after'] ?? -1) === 2,
    json_encode(array_keys($domains), JSON_UNESCAPED_UNICODE)
);
$self = elv_compare_reports($checkReport, $checkReport);
smoke_check(
    'сравнение: отчёт сам с собой — без изменений',
    $self['findings']['new'] === [] && $self['findings']['closed'] === []
        && $self['findings']['severity_changed'] === [] && $self['checks']['status_changed'] === []
        && $self['checks']['appeared'] === [] && $self['checks']['disappeared'] === []
        && (int)$self['delta']['score'] === 0,
    'new ' . count($self['findings']['new']) . ', closed ' . count($self['findings']['closed'])
);
try {
    $loaded = elv_compare_load($checksSnap);
    smoke_check('сравнение: снимок читается по каталогу', ($loaded['format'] ?? '') === ELV_REPORT_FORMAT, (string)($loaded['format'] ?? ''));
} catch (Throwable $e) {
    smoke_check('сравнение: снимок читается по каталогу', false, $e->getMessage());
}
$cmpHtml = elv_compare_render_html($cmp);
$cmpJson = elv_compare_json($cmp);
$cmpDecoded = json_decode($cmpJson, true);
smoke_check(
    'сравнение: HTML и JSON собираются',
    str_contains($cmpHtml, 'Сравнение отчётов')
        && str_contains($cmpHtml, 'Новые находки')
        && ($cmpDecoded['format'] ?? '') === ELV_COMPARE_FORMAT
        && (int)($cmpDecoded['delta']['score'] ?? 0) === 15,
    'HTML ' . strlen($cmpHtml) . ' байт, JSON ' . strlen($cmpJson) . ' байт'
);

// 7. Реестр работ: строки, статусы, CSV для Excel и Markdown.
$registryRows = elv_report_registry_rows($checkReport);
$registrySum = elv_report_registry_summary($registryRows);
smoke_check(
    'реестр: находки + ручной чек-лист',
    count($registryRows) === count($checkReport['findings']) + count($checkReport['manual']['items'])
        && $registrySum['auto'] === count($checkReport['findings'])
        && $registrySum['manual'] === count($checkReport['manual']['items']),
    'строк ' . count($registryRows) . ', авто ' . $registrySum['auto'] . ', ручных ' . $registrySum['manual']
);
smoke_check(
    'реестр: по умолчанию находки открыты',
    $registrySum['open'] === count($checkReport['findings']) && $registrySum['fixed'] === 0 && $registrySum['accepted'] === 0,
    json_encode($registrySum, JSON_UNESCAPED_UNICODE)
);
$statusMap = [];
$findingIds = array_map(static fn(array $finding): string => (string)($finding['id'] ?? ''), $checkReport['findings']);
if (isset($findingIds[0])) {
    $statusMap[$findingIds[0]] = 'fixed';
}
if (isset($findingIds[1])) {
    $statusMap[$findingIds[1]] = 'accepted';
}
$statusMap['missing.finding'] = 'fixed';
$statusMap[$findingIds[0] . '_typo'] = 'bogus';
$statusPage = elv_report_registry_rows($checkReport, $statusMap);
$statusSum = elv_report_registry_summary($statusPage);
smoke_check(
    'реестр: статусы из карты, неизвестные id и значения игнорируются',
    $statusSum['fixed'] === 1 && $statusSum['accepted'] === 1
        && $statusSum['open'] === count($checkReport['findings']) - 2
        && count($statusPage) === count($registryRows),
    json_encode($statusSum, JSON_UNESCAPED_UNICODE)
);
$csv = elv_report_registry_csv($statusPage);
$csvLines = explode("\r\n", rtrim($csv, "\r\n"));
smoke_check(
    'реестр CSV: BOM, «;», CRLF, шапка и строки',
    str_starts_with($csv, "\xEF\xBB\xBF")
        && count($csvLines) === count($statusPage) + 1
        && str_contains($csvLines[0], 'Проблема;Где;')
        && str_contains($csv, 'исправлен')
        && str_contains($csv, 'принят'),
    'строк ' . count($csvLines) . ', BOM ' . (str_starts_with($csv, "\xEF\xBB\xBF") ? 'да' : 'нет')
);
$injectRow = [
    'n' => 1,
    'section_label' => 'x',
    'id' => 'inj',
    'title' => '=SUM(A1:A2)',
    'where' => '+cmd',
    'group' => '-1+1',
    'severity_label' => '@eval',
    'recommendation' => 'normal',
    'effect' => '',
    'effort' => '',
    'recheck' => '',
    'status_label' => 'открыт',
];
$injectCsv = elv_report_registry_csv([$injectRow]);
smoke_check(
    'реестр CSV: формулы экранированы апострофом',
    str_contains($injectCsv, "'=SUM(A1:A2)")
        && str_contains($injectCsv, "'+cmd")
        && str_contains($injectCsv, "'-1+1")
        && str_contains($injectCsv, "'@eval"),
    'строка: ' . trim(explode("\r\n", trim($injectCsv))[1] ?? '')
);
$md = elv_report_registry_md($statusPage, $checkReport);
smoke_check(
    'реестр Markdown: два раздела и статусы',
    str_contains($md, '# Реестр работ и акт приёмки')
        && str_contains($md, '## Находки автоматических проверок')
        && str_contains($md, '## Ручной чек-лист')
        && substr_count($md, "\n| ") === count($statusPage) + 2
        && str_contains($md, 'исправлен'),
    substr_count($md, "\n| ") . ' строк таблиц'
);
try {
    smoke_check(
        'реестр: --statuses из JSON-строки',
        elv_report_registry_parse_statuses('{"a":"fixed","b":"bad","c":"accepted"}') === ['a' => 'fixed', 'c' => 'accepted']
    );
    $statusFile = $root . '/statuses.json';
    file_put_contents($statusFile, '{"x":"accepted"}');
    smoke_check('реестр: --statuses из файла', elv_report_registry_parse_statuses($statusFile) === ['x' => 'accepted']);
} catch (Throwable $e) {
    smoke_check('реестр: --statuses разбирается', false, $e->getMessage());
}
try {
    elv_report_registry_parse_statuses('не json');
    smoke_check('реестр: битый --statuses отвергается', false);
} catch (RuntimeException) {
    smoke_check('реестр: битый --statuses отвергается', true);
}

// 8. Защита инструментов от запуска по HTTP и секреты-заглушки.
$guardMissing = [];
foreach ([
    'export-meta.php', 'export-runtime.php', 'make-snapshot.php',
    'make-report.php', 'check-external.php', 'compare-reports.php',
    'check-lighthouse.php', 'check-server.php',
] as $toolFile) {
    $toolSource = (string)file_get_contents(__DIR__ . '/../' . $toolFile);
    if (!str_contains($toolSource, "PHP_SAPI !== 'cli'")
        || !str_contains($toolSource, 'http_response_code(404)')
    ) {
        $guardMissing[] = $toolFile;
    }
}
smoke_check(
    'инструменты: HTTP-запуск закрыт 404 во всех восьми',
    $guardMissing === [],
    implode(', ', $guardMissing)
);

$secretDir = $root . '/secret-scan';
@mkdir($secretDir, 0777, true);
file_put_contents(
    $secretDir . '/config.php',
    "<?php\n\$password = \"Prod-test-2026!\";\n\$apiKey = 'your_api_key_here';\n\$mock = 'test';\n"
);
$secretFindings = elv_snapshot_scan_secrets($secretDir);
smoke_check(
    'секреты: Prod-test-2026! не заглушка, your_api_key_here — заглушка',
    count($secretFindings) === 1
        && ($secretFindings[0]['rule'] ?? '') === 'generic-assignment'
        && ($secretFindings[0]['line'] ?? 0) === 2,
    json_encode($secretFindings, JSON_UNESCAPED_UNICODE)
);

// 9. Доработки по оценкам экспорта и улучшений отчёта (пункты 3–14).

// 9.1. Пункт 3: безопасная рекомендация для bitrix/.htaccess.
$bitrixHtChecks = elv_report_checks_files([
    'runtime' => [
        'htaccess' => [
            'root' => ['present' => false],
            'upload' => ['present' => false],
            'bitrix' => ['present' => false],
        ],
    ],
]);
$bitrixHt = null;
foreach ($bitrixHtChecks as $candidate) {
    if (($candidate['id'] ?? '') === 'htaccess.bitrix') {
        $bitrixHt = $candidate;
        break;
    }
}
$bitrixHtRec = (string)($bitrixHt['finding']['recommendation'] ?? '');
$bitrixHtRecheck = (string)($bitrixHt['finding']['recheck'] ?? '');
smoke_check(
    'п.3 файлы: bitrix/.htaccess — без «deny from all», про подкаталоги и стенд',
    $bitrixHt !== null
        && stripos($bitrixHtRec, 'deny from all') === false
        && str_contains($bitrixHtRec, 'подкаталог')
        && str_contains($bitrixHtRec, 'стенд')
        && str_contains($bitrixHtRecheck, 'стенд'),
    $bitrixHtRec
);

// Общая фикстура для пунктов 4–14: старый порядок OTP в снимке, null у
// agents_use_crontab, удалённая БД и cookie без Secure.
$polishSnap = $root . '/polish-snapshot';
@mkdir($polishSnap . '/data', 0777, true);
file_put_contents($polishSnap . '/manifest.json', json_encode([
    'format' => 'elv-bitrix-snapshot/1',
    'db_schema' => 'mysqldump',
    'counts' => ['db_tables' => 1],
    'files' => 1,
    'code_bytes' => 1,
], JSON_UNESCAPED_UNICODE));
file_put_contents(
    $polishSnap . '/db_schema.sql',
    "CREATE TABLE `b_demo` (\n  `ID` int NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n"
);
file_put_contents($polishSnap . '/data/runtime.json', json_encode([
    'htaccess' => [
        'root' => [
            'present' => true,
            'rewrite_rules' => 1,
            'no_indexes' => true,
            'limit_request_body' => true,
            'https_redirect' => true,
        ],
        'upload' => ['present' => true, 'php_disabled' => true, 'bytes' => 120],
        'bitrix' => ['present' => false],
    ],
    'upload' => ['present' => true, 'scanned' => 1, 'count' => 0, 'php' => [], 'truncated' => false],
    'security' => [
        'checks' => [
            ['key' => 'otp_mandatory_using', 'label' => '2FA обязательна для админов', 'value' => 'N', 'ok' => false],
            ['key' => 'otp_enabled', 'label' => 'Двухфакторная авторизация включена', 'value' => 'Y', 'ok' => true],
            ['key' => 'otp_allow_recovery_codes', 'label' => 'Резервные коды 2FA разрешены', 'value' => 'N', 'ok' => false],
            ['key' => 'session_db', 'label' => 'Сессии хранятся в БД', 'value' => 'N', 'ok' => false],
            ['key' => 'use_secure_password_cookies', 'label' => 'Защищённые cookie паролей', 'value' => 'N', 'ok' => false],
            ['key' => 'update_use_https', 'label' => 'HTTPS для обновлений и авторизации', 'value' => 'Y', 'ok' => true],
        ],
        'settings' => [],
    ],
    'settings_php' => [
        'present' => true,
        'safe_values' => ['exception_handling.debug' => false, 'cookies.secure' => false],
        'connections' => [['host' => 'local'], ['host' => 'remote']],
    ],
    'agents' => ['total' => 1, 'active' => 1, 'items' => []],
], JSON_UNESCAPED_UNICODE));
$polishReport = elv_report_generate($polishSnap, null, ['no_html' => true]);
$polishById = [];
foreach ($polishReport['checks'] as $polishCheck) {
    $polishById[(string)$polishCheck['id']] = $polishCheck;
}
$polishFindingsById = [];
foreach ($polishReport['findings'] as $polishFinding) {
    $polishFindingsById[(string)$polishFinding['id']] = $polishFinding;
}
$polishIds = array_map(static fn(array $f): string => (string)$f['id'], $polishReport['findings']);
$polishHtml = elv_report_render_html($polishReport);

// 9.2. Пункт 4: порядок 2FA — резервные коды → включение → обязательная.
$secDefs = elv_runtime_security_checks();
$secDefKeys = array_column($secDefs, 'key');
$posRec = array_search('otp_allow_recovery_codes', $secDefKeys, true);
$posEn = array_search('otp_enabled', $secDefKeys, true);
$posMan = array_search('otp_mandatory_using', $secDefKeys, true);
smoke_check(
    'п.4 2FA: канонический порядок в export-runtime — резервные, включение, обязательная',
    $posRec !== false && $posEn !== false && $posMan !== false && $posRec < $posEn && $posEn < $posMan,
    'позиции: ' . var_export($posRec, true) . '/' . var_export($posEn, true) . '/' . var_export($posMan, true)
);
$otpCheckOrder = [];
foreach ($polishReport['checks'] as $polishCheck) {
    if (str_starts_with((string)$polishCheck['id'], 'security.otp_')) {
        $otpCheckOrder[] = (string)$polishCheck['id'];
    }
}
smoke_check(
    'п.4 2FA: порядок проверок не зависит от порядка в снимке',
    $otpCheckOrder === ['security.otp_allow_recovery_codes', 'security.otp_enabled', 'security.otp_mandatory_using'],
    implode(', ', $otpCheckOrder)
);
$recFinding = $polishFindingsById['security.otp_allow_recovery_codes'] ?? [];
$manFinding = $polishFindingsById['security.otp_mandatory_using'] ?? [];
smoke_check(
    'п.4 2FA: резервные коды — warning, обязательность — info',
    ($recFinding['severity'] ?? '') === 'warning' && ($manFinding['severity'] ?? '') === 'info',
    (string)($recFinding['severity'] ?? '') . ' / ' . (string)($manFinding['severity'] ?? '')
);
$recText = (string)($recFinding['recommendation'] ?? '');
$manText = (string)($manFinding['recommendation'] ?? '');
smoke_check(
    'п.4 2FA: рекомендации ссылаются на предыдущий шаг',
    str_contains($recText, 'Шаг 1') && str_contains($recText, 'Следующий шаг')
        && str_contains($manText, 'Шаг 3') && str_contains($manText, 'после того, как вход'),
    'резервные: ' . mb_substr($recText, 0, 80) . '; обязательная: ' . mb_substr($manText, 0, 80)
);
$polishPlanHtml = preg_match('/<section id="action-plan">.*?<\/section>/s', $polishHtml, $planPolishM)
    ? $planPolishM[0]
    : '';
$posRecPlan = $polishPlanHtml === '' ? false : strpos($polishPlanHtml, 'Резервные коды 2FA запрещены');
$posManPlan = $polishPlanHtml === '' ? false : strpos($polishPlanHtml, '2FA не обязательна для администраторов');
smoke_check(
    'п.4 2FA: в плане работ резервные коды раньше обязательной 2FA',
    $polishPlanHtml !== '' && $posRecPlan !== false && $posManPlan !== false && $posRecPlan < $posManPlan,
    'позиции в плане: ' . var_export($posRecPlan, true) . ' / ' . var_export($posManPlan, true)
);

// 9.3. Пункт 5: домен без проверенных проверок не имеет балла.
$zeroDomains = array_values(array_filter(
    $polishReport['domains'],
    static fn(array $row): bool => (int)($row['checked'] ?? 0) === 0
));
$zeroScoresOk = $zeroDomains !== [];
foreach ($zeroDomains as $zeroDomain) {
    if (!array_key_exists('score', $zeroDomain) || $zeroDomain['score'] !== null) {
        $zeroScoresOk = false;
    }
}
$zeroRowsOk = $zeroDomains !== [];
foreach ($zeroDomains as $zeroDomain) {
    $zeroLabel = elv_report_h((string)$zeroDomain['label']);
    if (!preg_match(
        '/<tr><td><span class="dom-ico">.*?<\/span>' . preg_quote($zeroLabel, '/') . '<\/td>.*?<td>—<\/td><\/tr>/su',
        $polishHtml
    )) {
        $zeroRowsOk = false;
    }
}
smoke_check(
    'п.5 домен без проверок не имеет балла: score=null и «—» в HTML',
    $zeroScoresOk && $zeroRowsOk,
    'доменов без проверок ' . count($zeroDomains)
);

// 9.4. Пункт 6: сумма 7 статусов покрытия и раздельные подписи.
$cov6 = is_array($polishReport['summary']['coverage'] ?? null) ? $polishReport['summary']['coverage'] : [];
$covStatusKeys = ['critical', 'warning', 'info', 'pass', 'no_data', 'not_checked', 'not_applicable'];
$covSum6 = 0;
foreach ($covStatusKeys as $covStatusKey) {
    $covSum6 += (int)($cov6[$covStatusKey] ?? 0);
}
$covChips6 = preg_match_all(
    '/class="d-(?:crit|warn|info|ok|nodata|notchk|na)">[^<]*<b>\d+<\/b> проверок<\/span>/u',
    $polishHtml
);
smoke_check(
    'п.6 покрытие: 7 плашек по статусам в сумме дают число проверок',
    $covSum6 === count($polishReport['checks'])
        && (int)($cov6['total'] ?? -1) === count($polishReport['checks'])
        && (int)($cov6['checked'] ?? -1) === (int)($cov6['critical'] ?? 0)
            + (int)($cov6['warning'] ?? 0) + (int)($cov6['info'] ?? 0) + (int)($cov6['pass'] ?? 0)
        && $covChips6 === 7,
    'сумма ' . $covSum6 . ' из ' . count($polishReport['checks']) . ', плашек ' . $covChips6
);
smoke_check(
    'п.6 подписи: находки и проверки различаются',
    str_contains($polishHtml, 'критичных находок: <b>')
        && str_contains($polishHtml, 'находок «внимание»: <b>')
        && str_contains($polishHtml, 'находок «к сведению»: <b>')
        && str_contains($polishHtml, 'проверок в норме: <b>')
);
$domPassSum = array_sum(array_map(
    static fn(array $row): int => (int)($row['pass'] ?? 0),
    $polishReport['domains']
));
smoke_check(
    'п.6 таблица доменов: колонки «Проверено» и «В норме» раздельно',
    str_contains($polishHtml, '<th scope="col">Проверено</th><th scope="col">В норме</th>')
        && substr_count($polishHtml, '<th scope="col">В норме</th>') === 1
        && $domPassSum === (int)($cov6['pass'] ?? -1)
        && $domPassSum === (int)($polishReport['summary']['checks_ok'] ?? -1),
    'pass по доменам ' . $domPassSum
);

// 9.5. Пункт 7: effect по конкретной находке, а не по группе.
$emptyEffects = [];
foreach ($polishReport['findings'] as $polishFinding) {
    if (trim((string)($polishFinding['effect'] ?? '')) === '') {
        $emptyEffects[] = (string)($polishFinding['id'] ?? '');
    }
}
smoke_check('п.7 последствие effect заполнено у всех находок', $emptyEffects === [], implode(', ', $emptyEffects));
$cookiesSettingEffect = (string)($polishFindingsById['settings_php.cookies_secure']['effect'] ?? '');
$dbLocalEffect = (string)($polishFindingsById['settings_php.db_local']['effect'] ?? '');
smoke_check(
    'п.7 effect настроек PHP — про cookie и удалённую БД, без «утечки путей и ошибок»',
    $cookiesSettingEffect !== '' && $dbLocalEffect !== ''
        && !str_contains($cookiesSettingEffect, 'утечки путей и ошибок')
        && !str_contains($dbLocalEffect, 'утечки путей и ошибок')
        && stripos($cookiesSettingEffect, 'cookie') !== false
        && str_contains($dbLocalEffect, 'запрос')
        && str_contains($dbLocalEffect, 'сети'),
    rawurlencode($cookiesSettingEffect) . ' / ' . rawurlencode($dbLocalEffect)
);
$sessionEffect = (string)($polishFindingsById['security.session_db']['effect'] ?? '');
$cookieSecEffect = (string)($polishFindingsById['security.use_secure_password_cookies']['effect'] ?? '');
smoke_check(
    'п.7 effect безопасности: сессии — про разлогин и серверы, cookie — про перехват',
    str_contains($sessionEffect, 'сесси')
        && str_contains($sessionEffect, 'разлогин')
        && stripos($cookieSecEffect, 'cookie') !== false
        && str_contains($cookieSecEffect, 'перехвач'),
    mb_substr($sessionEffect, 0, 90)
);

// 9.6. Пункт 8: agents_use_crontab = null — no_data, N — находка, Y — pass.
$agentsFixtureReport = static function (?string $crontab): array {
    $builder = new ElvReportBuilder();
    foreach (elv_report_checks_agents([
        'runtime' => [
            'agents' => ['total' => 1, 'active' => 1, 'items' => []],
            'cache' => ['agents_use_crontab' => $crontab],
        ],
    ]) as $agentCheck) {
        $builder->check(
            (string)$agentCheck['id'],
            (string)$agentCheck['group'],
            (string)$agentCheck['label'],
            $agentCheck['value'],
            (bool)($agentCheck['ok'] ?? false),
            (string)($agentCheck['severity'] ?? 'info'),
            isset($agentCheck['finding']) && is_array($agentCheck['finding']) ? $agentCheck['finding'] : null,
            (string)($agentCheck['status'] ?? ''),
            (string)($agentCheck['reason'] ?? '')
        );
    }
    return ['checks' => $builder->checks, 'findings' => $builder->findings];
};
$agentsCheckById = static function (array $report): ?array {
    foreach ($report['checks'] as $agentCheck) {
        if (($agentCheck['id'] ?? '') === 'agents.crontab') {
            return $agentCheck;
        }
    }
    return null;
};
$agentsFindingById = static function (array $report): ?array {
    foreach ($report['findings'] as $agentFinding) {
        if (($agentFinding['id'] ?? '') === 'agents.crontab') {
            return $agentFinding;
        }
    }
    return null;
};
$agNullReport = $agentsFixtureReport(null);
$agNReport = $agentsFixtureReport('N');
$agYReport = $agentsFixtureReport('Y');
$agNullCheck = $agentsCheckById($agNullReport);
smoke_check(
    'п.8 агенты: null — no_data с причиной и без находки про хиты',
    $agNullCheck !== null
        && ($agNullCheck['status'] ?? '') === 'no_data'
        && trim((string)($agNullCheck['reason'] ?? '')) !== ''
        && $agentsFindingById($agNullReport) === null,
    (string)($agNullCheck['status'] ?? '') . ' / ' . (string)($agNullCheck['reason'] ?? '')
);
$agNCheck = $agentsCheckById($agNReport);
$agNFind = $agentsFindingById($agNReport);
$agYCheck = $agentsCheckById($agYReport);
smoke_check(
    'п.8 агенты: N — находка про хиты, Y — pass',
    $agNCheck !== null && ($agNCheck['status'] ?? '') === 'info'
        && $agNFind !== null && str_contains((string)($agNFind['title'] ?? ''), 'хитах')
        && $agYCheck !== null && ($agYCheck['status'] ?? '') === 'pass'
        && $agentsFindingById($agYReport) === null,
    'N=' . (string)($agNCheck['status'] ?? '') . ', Y=' . (string)($agYCheck['status'] ?? '')
);

smoke_check(
    'export-runtime: agents_use_crontab — дефолт N при known_absent, null у старого снимка, Y сохраняется',
    elv_runtime_effective_crontab(null, ['main.agents_use_crontab']) === 'N'
        && elv_runtime_effective_crontab(null, []) === null
        && elv_runtime_effective_crontab('Y', ['main.agents_use_crontab']) === 'Y'
);

// 9.7. Пункт 9: блок «Как получить полный отчёт» только при no_data.
$mkNoDataCheck = static fn(string $id, string $group): array => [
    'id' => $id,
    'domain' => 'other',
    'group' => $group,
    'label' => 'Проверка ' . $id,
    'value' => 'нет данных',
    'ok' => false,
    'status' => 'no_data',
    'severity' => 'info',
    'reason' => 'нет данных в фикстуре',
];
$noDataChecks9 = [];
for ($i = 0; $i < 6; $i++) {
    $noDataChecks9[] = $mkNoDataCheck('tree.item' . $i, 'Файлы и веб-сервер');
}
for ($i = 0; $i < 3; $i++) {
    $noDataChecks9[] = $mkNoDataCheck('code.item' . $i, 'Код проекта');
}
for ($i = 0; $i < 3; $i++) {
    $noDataChecks9[] = $mkNoDataCheck('db.item' . $i, 'База данных');
}
$noDataChecks9[] = $mkNoDataCheck('core.hashes', 'Инфраструктура');
for ($i = 0; $i < 8; $i++) {
    $noDataChecks9[] = $mkNoDataCheck('http.item' . $i, 'Внешний контур');
}
foreach (['php.web_version', 'php.opcache', 'php.display_errors', 'php.session'] as $phpNoDataId) {
    $noDataChecks9[] = $mkNoDataCheck($phpNoDataId, 'Настройки PHP');
}
$noDataChecks9[] = $mkNoDataCheck('core.age', 'Инфраструктура');
$noDataChecks9[] = $mkNoDataCheck('agents.crontab', 'Агенты');
$noDataChecks9[] = $mkNoDataCheck('security.checks', 'Безопасность');
$withNoData9 = $polishReport;
$withNoData9['checks'] = $noDataChecks9;
$withNoDataHtml9 = elv_report_render_html($withNoData9);
$fullReportBlock9 = preg_match('/<div class="full-report" id="full-report">.*?<\/div>/s', $withNoDataHtml9, $frM9)
    ? $frM9[0]
    : '';
smoke_check(
    'п.9 блок «Как получить полный отчёт»: 4 действия, agents.crontab в действии 1, 27 из 28, предупреждение',
    $fullReportBlock9 !== ''
        && substr_count($fullReportBlock9, '<li>') === 4
        && str_contains($fullReportBlock9, '<b>14</b> проверок')
        && str_contains($fullReportBlock9, '<b>8</b> проверок')
        && str_contains($fullReportBlock9, '<b>4</b> проверок')
        && str_contains($fullReportBlock9, '<b>1</b> проверок')
        && str_contains($fullReportBlock9, '<b>27 из 28</b> проверок «нет данных»')
        && str_contains($fullReportBlock9, 'Ещё 1')
        && str_contains($fullReportBlock9, 'оценка может снизиться')
        && str_contains($withNoDataHtml9, '.full-report{break-inside:avoid}'),
    strip_tags($fullReportBlock9)
);
$withoutNoData9 = $polishReport;
$withoutNoData9['checks'] = array_values(array_filter(
    $polishReport['checks'],
    static fn(array $check): bool => ($check['status'] ?? '') !== 'no_data'
));
$withoutNoDataHtml9 = elv_report_render_html($withoutNoData9);
smoke_check(
    'п.9 без no_data блока «Как получить полный отчёт» нет',
    !str_contains($withoutNoDataHtml9, 'class="full-report"')
        && !str_contains($withoutNoDataHtml9, 'Как получить полный отчёт')
);

// 9.8. Пункт 10: --statuses доходит до report.html, без карты HTML не меняется.
$fixId10 = $polishIds[0] ?? '';
$accId10 = $polishIds[1] ?? '';
$statusMap10 = [];
if ($fixId10 !== '') {
    $statusMap10[$fixId10] = 'fixed';
}
if ($accId10 !== '') {
    $statusMap10[$accId10] = 'accepted';
}
$statusFile10 = $root . '/statuses-norm.json';
file_put_contents($statusFile10, json_encode($statusMap10, JSON_UNESCAPED_UNICODE));
smoke_check(
    'п.10 статусы: нормализация из массива, JSON-строки и файла, мусор отброшен',
    count($statusMap10) === 2
        && elv_report_normalize_statuses(['a' => 'fixed', 'b' => 'bad', 'c' => 'accepted']) === ['a' => 'fixed', 'c' => 'accepted']
        && elv_report_normalize_statuses('{"x":"fixed","y":"bad"}') === ['x' => 'fixed']
        && elv_report_normalize_statuses($statusFile10) === $statusMap10,
    json_encode($statusMap10, JSON_UNESCAPED_UNICODE)
);
$plainHtml10 = elv_report_render_html($polishReport);
$plainHtml10Again = elv_report_render_html($polishReport, []);
smoke_check(
    'п.10 статусы: без карты HTML без статусов и не меняется',
    $plainHtml10 === $plainHtml10Again
        && !str_contains($plainHtml10, 'class="reg-status')
        && preg_match('/class="finding [^"]*status-(?:fixed|accepted)/', $plainHtml10) === 0
        && !str_contains($plainHtml10, 'class="counts status-counts"')
        && !str_contains($plainHtml10, 'исправлено находок'),
    'длина ' . strlen($plainHtml10)
);
$statusHtml10 = elv_report_render_html($polishReport, $statusMap10);
smoke_check(
    'п.10 статусы: fixed/accepted видны в карточке и сводке',
    str_contains($statusHtml10, 'id="finding-' . $fixId10 . '"')
        && preg_match('/class="[^"]*status-fixed[^"]*"/', $statusHtml10) === 1
        && preg_match('/class="[^"]*status-accepted[^"]*"/', $statusHtml10) === 1
        && str_contains($statusHtml10, 'class="reg-status reg-fixed">исправлен</span>')
        && str_contains($statusHtml10, 'class="reg-status reg-accepted">принят: решено не исправлять</span>')
        && str_contains($statusHtml10, '<li>открыто находок: <b>' . (count($polishIds) - 2) . '</b></li>')
        && str_contains($statusHtml10, '<li class="o">исправлено находок: <b>1</b></li>')
        && str_contains($statusHtml10, '<li>принято находок: <b>1</b></li>'),
    'исправлен ' . $fixId10 . ', принят ' . $accId10
);
$statusOut10 = $root . '/status-out';
$statusReport10 = elv_report_generate($polishSnap, null, [
    'html' => $statusOut10 . '/report.html',
    'json' => $statusOut10 . '/findings.json',
    'statuses' => $statusMap10,
]);
$statusOutHtml10 = (string)file_get_contents($statusOut10 . '/report.html');
smoke_check(
    'п.10 статусы: generate передаёт карту в report.html',
    (int)($statusReport10['summary']['checks'] ?? -1) === count($polishReport['checks'])
        && str_contains($statusOutHtml10, 'class="reg-status reg-fixed"')
        && str_contains($statusOutHtml10, 'class="reg-status reg-accepted"')
);

// 9.9. Пункт 11: слияние веб-настроек PHP и --web-php.
$webPhp11 = [
    'is_web' => true,
    'sapi' => 'fpm-fcgi',
    'version' => '8.4.27',
    'version_id' => 80427,
    'opcache' => ['enabled' => true],
    'display_errors' => '0',
    'session' => ['save_path' => '/var/lib/php/sessions'],
];
$cliPhp11 = ['sapi' => 'cli', 'version' => '8.3.30', 'version_id' => 80330, 'is_web' => false];
$merged11 = elv_snapshot_merge_web_php(['php' => $cliPhp11, 'stage' => 'x'], $webPhp11);
smoke_check(
    'п.11 runtime: раздел php заменяется веб-настройками, прочее сохраняется',
    ($merged11['php'] ?? null) === $webPhp11 && ($merged11['stage'] ?? '') === 'x'
);
smoke_check(
    'п.11 runtime: null или CLI-данные не подменяют php',
    elv_snapshot_merge_web_php(['php' => $cliPhp11], null) === ['php' => $cliPhp11]
        && elv_snapshot_merge_web_php(['php' => $cliPhp11], $cliPhp11) === ['php' => $cliPhp11]
);
$webPhpFile11 = $root . '/web-php.json';
$cliPhpFile11 = $root . '/cli-php.json';
$garbageWebPhp11 = $root . '/garbage-web-php.json';
file_put_contents($webPhpFile11, json_encode($webPhp11, JSON_UNESCAPED_UNICODE));
file_put_contents($cliPhpFile11, json_encode($cliPhp11, JSON_UNESCAPED_UNICODE));
file_put_contents($garbageWebPhp11, '{"is_web":true}');
smoke_check(
    'п.11 --web-php: валидный JSON веб-процесса читается, CLI и мусор игнорируются',
    elv_snapshot_read_web_php($webPhpFile11) === $webPhp11
        && elv_snapshot_read_web_php($cliPhpFile11) === null
        && elv_snapshot_read_web_php($garbageWebPhp11) === null
        && elv_snapshot_read_web_php($root . '/missing-web-php.json') === null
);
$auditSource11 = (string)file_get_contents(__DIR__ . '/../elv-audit.php');
smoke_check(
    'п.11 elv-audit.php: собирает php в веб-процессе и передаёт --web-php',
    str_contains($auditSource11, 'elv_runtime_php_process()')
        && str_contains($auditSource11, "--web-php=' . \$path")
        && str_contains($auditSource11, '@unlink($webPhpFile)')
        && str_contains($auditSource11, "if (empty(\$_POST['skip_runtime']))")
);

// 9.10. Пункт 12: report.doc, CSV-пакет, ссылки в подвале.
$exportDir = $root . '/export-out';
$exportOptions = [
    'html' => $exportDir . '/report.html',
    'json' => $exportDir . '/findings.json',
    'csv_dir' => 'tasks',
    'statuses' => $statusMap10,
];
elv_report_generate($polishSnap, null, $exportOptions);
$expectedCsvNames = ['summary.csv', 'findings.csv', 'checks.csv', 'manual.csv', 'deps.csv', 'domains.csv'];
$csvMissing = [];
foreach ($expectedCsvNames as $csvName) {
    if (!is_file($exportDir . '/tasks/' . $csvName)) {
        $csvMissing[] = $csvName;
    }
}
smoke_check(
    'п.12 --csv-dir: 6 CSV рядом с отчётом, относительный путь от report.html',
    $csvMissing === []
        && is_file($exportDir . '/report.html')
        && is_file($exportDir . '/report.doc')
        && is_file($exportDir . '/report-editor.html'),
    'нет: ' . implode(', ', $csvMissing)
);
$csvHeaders12 = [
    'summary.csv' => 'metric;value',
    'findings.csv' => 'id;domain;severity;title;object;evidence;recommendation;effect;effort;recheck',
    'checks.csv' => 'id;group;label;value;status;severity;reason',
    'manual.csv' => 'id;layer;item;where;expect;status;why',
    'deps.csv' => 'module;agents;events_in;events_out;options;total',
    'domains.csv' => 'domain;label;checks;checked;pass;no_data;not_checked;not_applicable;critical;warning;info;score',
];
$csvExpectedRows12 = [
    'findings.csv' => count($polishReport['findings']) + 1,
    'checks.csv' => count($polishReport['checks']) + 1,
    'manual.csv' => count($polishReport['manual']['items'] ?? []) + 1,
    'deps.csv' => count($polishReport['dependencies'] ?? []) + 1,
    'domains.csv' => count($polishReport['domains'] ?? []) + 1,
];
$csvOk12 = true;
$csvProblem12 = '';
foreach ($csvHeaders12 as $csvName => $csvHeader) {
    $csvContent = (string)file_get_contents($exportDir . '/tasks/' . $csvName);
    $csvBody = str_starts_with($csvContent, "\xEF\xBB\xBF") ? substr($csvContent, 3) : $csvContent;
    $csvLines = explode("\r\n", rtrim($csvBody, "\r\n"));
    if (!str_starts_with($csvContent, "\xEF\xBB\xBF")
        || ($csvLines[0] ?? '') !== $csvHeader
        || !str_contains($csvContent, "\r\n")) {
        $csvOk12 = false;
        $csvProblem12 = $csvName . ': BOM/шапка/CRLF';
        break;
    }
    if (isset($csvExpectedRows12[$csvName]) && count($csvLines) !== $csvExpectedRows12[$csvName]) {
        $csvOk12 = false;
        $csvProblem12 = $csvName . ': строк ' . count($csvLines) . ' вместо ' . $csvExpectedRows12[$csvName];
        break;
    }
}
smoke_check('п.12 CSV: BOM, «;», CRLF, шапки и число строк', $csvOk12, $csvProblem12);
$summaryCsv12 = (string)file_get_contents($exportDir . '/tasks/summary.csv');
smoke_check(
    'п.12 summary.csv: оценка, покрытие и снимок',
    str_contains($summaryCsv12, "metric;value\r\nscore;")
        && str_contains($summaryCsv12, "\r\ncoverage_pass;")
        && str_contains($summaryCsv12, "\r\nsnapshot_format;")
);
$csvEscape12 = elv_report_csv_document(['a', 'b', 'c'], [
    ['=SUM(A1:A2)', 'x;y', 'q"z'],
    ['-1+1', '@cmd', '+1'],
    ["line1\nline2", '', 'ok'],
]);
smoke_check(
    'п.12 CSV: экранирование формул, кавычек, «;» и переводов строк',
    str_starts_with($csvEscape12, "\xEF\xBB\xBF")
        && str_contains($csvEscape12, "'=SUM(A1:A2);\"x;y\";\"q\"\"z\"")
        && str_contains($csvEscape12, "'-1+1;'@cmd;'+1")
        && str_contains($csvEscape12, "\"line1\nline2\";;ok")
        && substr_count($csvEscape12, "\r\n") === 4
);
$exportDoc12 = (string)file_get_contents($exportDir . '/report.doc');
smoke_check(
    'п.12 report.doc: HTML-копия с Word Meta и UTF-8 BOM',
    str_starts_with($exportDoc12, "\xEF\xBB\xBF<!doctype html>")
        && str_contains($exportDoc12, '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">')
        && str_contains($exportDoc12, '<meta name="ProgId" content="Word.Document">')
        && str_contains($exportDoc12, '<meta name="Generator" content="Microsoft Word 15">'),
    'байт ' . strlen($exportDoc12)
);
$exportHtml12 = (string)file_get_contents($exportDir . '/report.html');
$exportFooter12 = preg_match('/<footer>.*?<\/footer>/s', $exportHtml12, $footerExportM)
    ? $footerExportM[0]
    : '';
smoke_check(
    'п.12 подвал: ссылки на Word, JSON, CSV и редактор; PDF только при наличии',
    str_contains($exportFooter12, '<a href="report.doc" download>report.doc</a>')
        && str_contains($exportFooter12, '<a href="findings.json" download>findings.json</a>')
        && str_contains($exportFooter12, '<a href="tasks/summary.csv" download>tasks/summary.csv</a>')
        && str_contains($exportFooter12, '<a href="report-editor.html">редактор статусов</a>')
        && !str_contains($exportFooter12, 'report.pdf'),
    strip_tags($exportFooter12)
);
file_put_contents($exportDir . '/report.pdf', "%PDF-1.4 smoke");
elv_report_generate($polishSnap, null, $exportOptions);
$exportHtmlPdf12 = (string)file_get_contents($exportDir . '/report.html');
smoke_check(
    'п.12 подвал: report.pdf подхватывается, если файл есть',
    str_contains($exportHtmlPdf12, '<a href="report.pdf">report.pdf</a>')
);
$nested12 = $exportDir . '/nested';
@mkdir($nested12, 0777, true);
elv_report_generate($polishSnap, null, [
    'html' => $nested12 . '/report.html',
    'json' => $exportDir . '/findings.json',
]);
$nestedHtml12 = (string)file_get_contents($nested12 . '/report.html');
smoke_check(
    'п.12 относительные ссылки подвала: JSON из вложенного каталога',
    elv_report_relative_href('C:\\tmp\\a\\b', 'C:/tmp/a/c/d.json') === '../c/d.json'
        && elv_report_relative_href('C:\\tmp\\a', 'C:/tmp/a/d.json') === 'd.json'
        && str_contains($nestedHtml12, '<a href="../findings.json" download>findings.json</a>')
);
smoke_check(
    'п.12 report.html: без JS, внешних стилей, select/input и contenteditable',
    !preg_match('/<\s*(script|link)\b/i', $exportHtmlPdf12)
        && !str_contains($exportHtmlPdf12, '@import')
        && !preg_match('/href="https?:/i', $exportHtmlPdf12)
        && !preg_match('/<\s*(select|input)\b/i', $exportHtmlPdf12)
        && stripos($exportHtmlPdf12, 'contenteditable') === false,
    'HTML ' . strlen($exportHtmlPdf12) . ' байт'
);

// 9.11. Пункт 13: якоря/ID находок, формула оценки, sticky TOC.
$anchors13Ok = $polishReport['findings'] !== [];
foreach ($polishReport['findings'] as $polishFinding) {
    $fid13 = (string)$polishFinding['id'];
    if (!str_contains($polishHtml, 'id="finding-' . elv_report_h($fid13) . '"')
        || !str_contains($polishHtml, '<span class="finding-id">[' . elv_report_h($fid13) . ']</span>')) {
        $anchors13Ok = false;
        break;
    }
}
smoke_check(
    'п.13 якоря и видимые ID у всех находок',
    $anchors13Ok
        && preg_match_all('/id="finding-[^"]+"/', $polishHtml) === count($polishReport['findings']),
    'находок ' . count($polishReport['findings'])
);
$sum13 = $polishReport['summary'];
$expectedFormula13 = '100 − 15×критично − 5×внимание − 1×к сведению = ' . (int)$sum13['score'];
$expectedCalc13 = 'max(0, 100 − 15×' . (int)$sum13['critical'] . ' − 5×' . (int)$sum13['warning']
    . ' − 1×' . (int)$sum13['info'] . ') = max(0, 100 − ' . (15 * (int)$sum13['critical'])
    . ' − ' . (5 * (int)$sum13['warning']) . ' − ' . (int)$sum13['info'] . ') = ' . (int)$sum13['score'];
smoke_check(
    'п.13 формула оценки совпадает с summary.score',
    str_contains($polishHtml, $expectedFormula13) && str_contains($polishHtml, $expectedCalc13),
    $expectedCalc13
);
$zeroReport13 = $polishReport;
$zeroReport13['summary']['critical'] = 0;
$zeroReport13['summary']['warning'] = 0;
$zeroReport13['summary']['info'] = 0;
$zeroReport13['summary']['score'] = 100;
$zeroReport13['summary']['penalty'] = 0;
$zeroHtml13 = elv_report_render_html($zeroReport13);
$clampReport13 = $polishReport;
$clampReport13['summary']['critical'] = 8;
$clampReport13['summary']['warning'] = 0;
$clampReport13['summary']['info'] = 0;
$clampReport13['summary']['score'] = 0;
$clampReport13['summary']['penalty'] = 120;
$clampHtml13 = elv_report_render_html($clampReport13);
smoke_check(
    'п.13 формула оценки: нули не скрываются, штраф больше 100 даёт 0',
    str_contains($zeroHtml13, 'max(0, 100 − 15×0 − 5×0 − 1×0) = max(0, 100 − 0 − 0 − 0) = 100')
        && str_contains($clampHtml13, '100 − 15×критично − 5×внимание − 1×к сведению = 0')
        && str_contains($clampHtml13, 'max(0, 100 − 15×8 − 5×0 − 1×0) = max(0, 100 − 120 − 0 − 0) = 0')
);
$printStart13 = strpos($polishHtml, '@media print{');
$styleEnd13 = $printStart13 === false ? false : strpos($polishHtml, '</style>', $printStart13);
$printCss13 = ($printStart13 !== false && $styleEnd13 !== false)
    ? substr($polishHtml, $printStart13, $styleEnd13 - $printStart13)
    : '';
smoke_check(
    'п.13 оглавление: sticky на экране, видимо в печати и на узком экране',
    str_contains($polishHtml, 'nav.toc{position:sticky;top:0;')
        && $printCss13 !== ''
        && str_contains($printCss13, 'nav.toc{position:static;display:flex;')
        && preg_match('/nav\.toc\{[^}]*display\s*:\s*none/', $printCss13) === 0
        && str_contains($polishHtml, '@media (max-width:720px)')
        && str_contains($polishHtml, 'nav.toc{gap:6px 10px;font-size:13px;padding:6px 8px}'),
    'print CSS ' . strlen($printCss13) . ' байт'
);

// 9.12. Пункт 14: report-editor.html — компаньон статусов.
$editor14 = (string)file_get_contents($exportDir . '/report-editor.html');
$editorJson14Ok = preg_match(
    '/<script type="application\/json" id="editor-data">(.*?)<\/script>/s',
    $editor14,
    $editorM14
) === 1;
$editorData14 = $editorJson14Ok ? json_decode($editorM14[1], true) : null;
$editorIds14 = is_array($editorData14['findings'] ?? null)
    ? array_map(static fn(array $row): string => (string)($row['id'] ?? ''), $editorData14['findings'])
    : [];
smoke_check(
    'п.14 редактор: встроенный JSON с находками, статусами и командой',
    $editorJson14Ok && is_array($editorData14)
        && $editorIds14 === $polishIds
        && ($editorData14['statuses'] ?? null) === $statusMap10
        && isset(
            $editorData14['statusLabels']['open'],
            $editorData14['statusLabels']['fixed'],
            $editorData14['statusLabels']['accepted']
        )
        && str_contains((string)($editorData14['command'] ?? ''), '--statuses=statuses.json')
        && !str_contains($editorM14[1], '<'),
    'находок ' . count($editorIds14)
);
smoke_check(
    'п.14 редактор: open/fixed/accepted, комментарий, localStorage, экспорт и команда',
    str_contains($editor14, 'id="export"')
        && str_contains($editor14, 'id="reset"')
        && str_contains($editor14, 'id="copy-command"')
        && str_contains($editor14, "['open', 'fixed', 'accepted']")
        && str_contains($editor14, 'input.placeholder')
        && str_contains($editor14, 'localStorage.getItem')
        && str_contains($editor14, 'localStorage.setItem')
        && str_contains($editor14, 'function flatStatuses()')
        && str_contains($editor14, "downloadJson('statuses.json'")
        && str_contains($editor14, 'a.download = name')
        && str_contains($editor14, 'navigator.clipboard')
        && str_contains($editor14, "setAttribute('data-id'")
);
$editorKey14 = (string)($editorData14['storeKey'] ?? '');
$altSnapshot14 = ['docroot' => '/var/www/other-site', 'collected_at' => '2030-01-01T00:00:00+00:00'];
$altReport14 = ['findings' => is_array($editorData14['findings'] ?? null) ? $editorData14['findings'] : [], 'snapshot' => $altSnapshot14];
$altKey14 = elv_report_editor_store_key($altReport14, $altReport14['findings']);
$altEditor14 = elv_report_editor_html($altReport14, [], 'cmd');
$altJson14Ok = preg_match(
    '/<script type="application\/json" id="editor-data">(.*?)<\/script>/s',
    $altEditor14,
    $altEditorM14
) === 1;
$altData14 = $altJson14Ok ? json_decode($altEditorM14[1], true) : null;
$firstId14 = (string)($editorData14['findings'][0]['id'] ?? '');
$altFirstId14 = (string)($altData14['findings'][0]['id'] ?? '');
smoke_check(
    'п.14 редактор: ключ черновика уникален для отчёта, даже если первая находка совпадает',
    $editorKey14 !== '' && str_starts_with($editorKey14, 'elv-statuses-')
        && $firstId14 !== '' && $firstId14 === $altFirstId14
        && $altKey14 !== $editorKey14
        && is_array($altData14)
        && ($altData14['storeKey'] ?? null) === $altKey14
        && str_contains($editor14, 'var STORE_KEY = DATA.storeKey')
        && !str_contains($editor14, "var STORE_KEY = 'elv-statuses-' + ((DATA.findings[0]"),
    'ключ ' . $editorKey14 . ' / ' . $altKey14
);
smoke_check(
    'п.14 редактор: импорт statuses.json/черновика, экспорт комментариев и копирование находки',
    str_contains($editor14, 'id="export-draft"')
        && str_contains($editor14, 'id="import"')
        && str_contains($editor14, 'id="io-note"')
        && str_contains($editor14, 'function applyImport(raw)')
        && str_contains($editor14, 'function allowedStatus(value)')
        && str_contains($editor14, 'FileReader')
        && str_contains($editor14, "downloadJson('editor-draft.json'")
        && str_contains($editor14, 'comments: comments')
        && str_contains($editor14, "setAttribute('data-copy'")
        && str_contains($editor14, 'function findingPayload(f)')
);
smoke_check(
    'п.14 report.html остаётся read-only: без JS, select, input и contenteditable',
    !preg_match('/<\s*script\b/i', $exportHtml12)
        && !preg_match('/<\s*(select|input)\b/i', $exportHtml12)
        && stripos($exportHtml12, 'contenteditable') === false
);
$cycleDir14 = $root . '/cycle-out';
elv_report_generate($polishSnap, null, [
    'html' => $cycleDir14 . '/report.html',
    'json' => $cycleDir14 . '/findings.json',
    'statuses' => is_array($editorData14['statuses'] ?? null) ? $editorData14['statuses'] : [],
]);
$cycleHtml14 = (string)file_get_contents($cycleDir14 . '/report.html');
smoke_check(
    'п.14 цикл: статусы из редактора доходят до report.html через --statuses',
    str_contains($cycleHtml14, 'class="reg-status reg-fixed"')
        && str_contains($cycleHtml14, 'class="reg-status reg-accepted"'),
    'статусов в карте ' . count($statusMap10)
);

// 10. P1-3/P2-4: Lighthouse — сборщик, флаг снимка и блок отчёта.

// 10.1. Разбор JSON Lighthouse и подсказки по ошибкам.
$lhSample = json_encode([
    'lighthouseVersion' => '12.6.1',
    'finalDisplayedUrl' => 'https://example.test/',
    'categories' => [
        'performance' => ['score' => 0.72],
        'accessibility' => ['score' => 0.9],
        'best-practices' => ['score' => 0.83],
        'seo' => ['score' => 1.0],
    ],
    'audits' => [
        'first-contentful-paint' => ['numericValue' => 1200.4],
        'largest-contentful-paint' => ['numericValue' => 2500],
        'total-blocking-time' => ['numericValue' => 200],
        'cumulative-layout-shift' => ['numericValue' => 0.1],
        'speed-index' => ['numericValue' => 1800.2],
    ],
], JSON_UNESCAPED_UNICODE);
$lhParsed = elv_lighthouse_parse((string)$lhSample);
smoke_check(
    'Lighthouse: JSON разобран — версия, оценки, пять метрик',
    $lhParsed['version'] === '12.6.1'
        && $lhParsed['final_url'] === 'https://example.test/'
        && ($lhParsed['scores']['performance'] ?? null) === 72
        && ($lhParsed['scores']['accessibility'] ?? null) === 90
        && ($lhParsed['scores']['best-practices'] ?? null) === 83
        && (int)($lhParsed['metrics']['lcp_ms'] ?? 0) === 2500
        && (int)($lhParsed['metrics']['tbt_ms'] ?? 0) === 200
        && abs((float)($lhParsed['metrics']['cls'] ?? 0) - 0.1) < 0.0001
        && (int)($lhParsed['metrics']['speed_index_ms'] ?? 0) === 1800,
    json_encode($lhParsed, JSON_UNESCAPED_UNICODE)
);
$lhParseErrors = [];
foreach ([
    'не json' => 'не JSON-отчёт',
    '{"runtimeError":{"code":"ERROR","message":"Chrome failed"},"categories":{}}' => 'Chrome failed',
    '{"categories":{"accessibility":{"score":1}}}' => 'performance',
] as $badRaw => $needle) {
    try {
        elv_lighthouse_parse((string)$badRaw);
        $lhParseErrors[] = 'принят: ' . $needle;
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), $needle)) {
            $lhParseErrors[] = $needle . ' -> ' . $e->getMessage();
        }
    }
}
smoke_check(
    'Lighthouse: битый JSON, runtimeError и нет performance — понятная ошибка',
    $lhParseErrors === [],
    implode('; ', $lhParseErrors)
);
$lhHintMissing = elv_lighthouse_error_hint("'lighthouse' is not recognized as an internal or external command");
$lhHintChrome = elv_lighthouse_error_hint('Chrome could not be found');
$lhHintConn = elv_lighthouse_error_hint('net::ERR_CONNECTION_REFUSED at http://localhost');
smoke_check(
    'Lighthouse: подсказки — нет lighthouse, нет Chrome, адрес недоступен',
    str_contains($lhHintMissing, 'lighthouse не найден')
        && str_contains($lhHintMissing, 'npm install -g lighthouse')
        && str_contains($lhHintChrome, 'Chrome не найден')
        && str_contains($lhHintConn, 'адрес недоступен')
);

// 10.2. Медиана и сборка: 1–9 прогонов, ошибки отдельных прогонов.
$lhRuns = [
    ['scores' => ['performance' => 90], 'marker' => 'high'],
    ['scores' => ['performance' => 50], 'marker' => 'low'],
    ['scores' => ['performance' => 70], 'marker' => 'mid'],
];
$lhMedian = elv_lighthouse_median($lhRuns);
$lhMedianEven = elv_lighthouse_median([$lhRuns[0], $lhRuns[1]]);
smoke_check(
    'Lighthouse: медиана по performance — середина из трёх, нижний из двух',
    ($lhMedian['marker'] ?? '') === 'mid'
        && ($lhMedianEven['marker'] ?? '') === 'low'
);

$lhDir = $root . '/lighthouse';
@mkdir($lhDir, 0777, true);
$lhFixtureRun = static function (int $perf, array $metrics = []): array {
    return [
        'version' => '12.6.1',
        'final_url' => 'http://localhost:8081/',
        'scores' => [
            'performance' => $perf,
            'accessibility' => 90,
            'best-practices' => 83,
            'seo' => 100,
        ],
        'metrics' => $metrics + [
            'fcp_ms' => 1100,
            'lcp_ms' => 2400,
            'tbt_ms' => 180,
            'cls' => 0.08,
            'speed_index_ms' => 1700,
        ],
    ];
};
$lhRunsCount = 0;
$lhMobileFile = $lhDir . '/mobile.json';
$lhCollected = elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhMobileFile,
    3,
    false,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhRunsCount, $lhFixtureRun): array {
        $lhRunsCount++;
        $perf = [61, 72, 80][$lhRunsCount - 1] ?? 72;
        return $lhFixtureRun($perf);
    }
);
$lhMobileData = json_decode((string)@file_get_contents($lhMobileFile), true);
smoke_check(
    'Lighthouse: сборка 3 прогонов — медиана 72, mobile, файл формата /1',
    $lhRunsCount === 3
        && ($lhCollected['median']['scores']['performance'] ?? null) === 72
        && is_array($lhMobileData)
        && ($lhMobileData['format'] ?? '') === 'elv-bitrix-lighthouse/1'
        && ($lhMobileData['device'] ?? '') === 'mobile'
        && ($lhMobileData['runs_ok'] ?? 0) === 3
        && ($lhMobileData['runs_failed'] ?? -1) === 0
        && ($lhMobileData['errors'] ?? ['x']) === []
        && ($lhMobileData['median']['version'] ?? '') === '12.6.1'
        && count(array_intersect_key(
            (array)($lhMobileData['median']['metrics'] ?? []),
            array_flip(['fcp_ms', 'lcp_ms', 'tbt_ms', 'cls', 'speed_index_ms'])
        )) === 5,
    json_encode($lhCollected['median']['scores'] ?? null, JSON_UNESCAPED_UNICODE)
);

$lhDesktopArgs = [];
$lhDesktopFile = $lhDir . '/desktop.json';
$lhDesktopCollected = elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhDesktopFile,
    2,
    true,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhDesktopArgs, $lhFixtureRun): array {
        $lhDesktopArgs[] = $desktop;
        return $lhFixtureRun(88, ['tbt_ms' => 900]);
    }
);
$lhDesktopData = json_decode((string)@file_get_contents($lhDesktopFile), true);
smoke_check(
    'Lighthouse: desktop-прогон не смешивается с mobile — отдельный device и 2 прогона',
    $lhDesktopArgs === [true, true]
        && ($lhDesktopCollected['device'] ?? '') === 'desktop'
        && ($lhDesktopData['device'] ?? '') === 'desktop'
        && ($lhDesktopData['runs_ok'] ?? 0) === 2
        && ($lhDesktopData['median']['scores']['performance'] ?? null) === 88
);

$lhPartialCalls = 0;
$lhPartialFile = $lhDir . '/partial.json';
$lhPartial = elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhPartialFile,
    3,
    false,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhPartialCalls, $lhFixtureRun): array {
        $lhPartialCalls++;
        if ($lhPartialCalls === 2) {
            throw new RuntimeException('прогон упал');
        }
        return $lhFixtureRun(65);
    }
);
smoke_check(
    'Lighthouse: часть прогонов упала — runs_ok 2, runs_failed 1, причина в errors',
    ($lhPartial['runs_ok'] ?? 0) === 2
        && ($lhPartial['runs_failed'] ?? 0) === 1
        && count((array)($lhPartial['errors'] ?? [])) === 1
        && str_contains((string)($lhPartial['errors'][0] ?? ''), 'прогон упал')
        && is_file($lhPartialFile)
);

$lhAllFailFile = $lhDir . '/all-fail.json';
$lhAllFailError = '';
try {
    elv_lighthouse_collect(
        'http://localhost:8081/',
        $lhAllFailFile,
        2,
        false,
        20,
        static function (string $u, bool $desktop, int $timeout): array {
            throw new RuntimeException('нет связи');
        }
    );
} catch (Throwable $e) {
    $lhAllFailError = $e->getMessage();
}
smoke_check(
    'Lighthouse: все прогоны упали — исключение, файл не пишется',
    str_contains($lhAllFailError, 'Ни один прогон не удался')
        && !is_file($lhAllFailFile)
);

$lhClampCalls = 0;
elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhDir . '/clamp.json',
    20,
    false,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhClampCalls, $lhFixtureRun): array {
        $lhClampCalls++;
        return $lhFixtureRun(70);
    }
);
$lhClampLowCalls = 0;
elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhDir . '/clamp-low.json',
    0,
    false,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhClampLowCalls, $lhFixtureRun): array {
        $lhClampLowCalls++;
        return $lhFixtureRun(70);
    }
);
$lhBadUrlError = '';
try {
    elv_lighthouse_collect('ftp://example.test/', $lhDir . '/bad-url.json', 1, false, 20, static fn(): array => []);
} catch (InvalidArgumentException $e) {
    $lhBadUrlError = $e->getMessage();
}
smoke_check(
    'Lighthouse: 1–9 прогонов (20→9, 0→1), не http(s)-адрес отвергается',
    $lhClampCalls === 9
        && $lhClampLowCalls === 1
        && str_contains($lhBadUrlError, '--url=http')
);

$lhTimeoutLog = $lhDir . '/timeout.log';
$lhTimeoutStart = microtime(true);
$lhTimeout = elv_lighthouse_exec([PHP_BINARY, '-r', 'sleep(5);'], $lhTimeoutLog, 0.3);
$lhTimeoutElapsed = microtime(true) - $lhTimeoutStart;
smoke_check(
    'Lighthouse: зависший прогон останавливается по таймауту',
    ($lhTimeout['timed_out'] ?? false) === true && $lhTimeoutElapsed < 4.0,
    'прошло ' . number_format($lhTimeoutElapsed, 2, '.', '') . ' с'
);
@unlink($lhTimeoutLog);

// 10.3. make-snapshot.php --lighthouse: фейковый lighthouse в PATH.
$lhFakeBin = $lhDir . '/bin';
@mkdir($lhFakeBin, 0777, true);
$lhFakeScript = $lhDir . '/fake-lighthouse.php';
file_put_contents($lhFakeScript, <<<'PHP'
<?php
$out = '';
$desktop = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--output-path=')) {
        $out = substr($arg, 14);
    }
    if ($arg === '--preset=desktop') {
        $desktop = true;
    }
}
if ($out === '') {
    fwrite(STDERR, "no --output-path\n");
    exit(2);
}
$json = [
    'lighthouseVersion' => '12.6.1-fake',
    'finalDisplayedUrl' => 'http://localhost:8081/',
    'categories' => [
        'performance' => ['score' => 0.72],
        'accessibility' => ['score' => 0.9],
        'best-practices' => ['score' => 0.83],
        'seo' => ['score' => 1.0],
    ],
    'audits' => [
        'first-contentful-paint' => ['numericValue' => 1200],
        'largest-contentful-paint' => ['numericValue' => $desktop ? 1900 : 2400],
        'total-blocking-time' => ['numericValue' => 150],
        'cumulative-layout-shift' => ['numericValue' => 0.05],
        'speed-index' => ['numericValue' => 1700],
    ],
];
file_put_contents($out, json_encode($json));
PHP);
if (PHP_OS_FAMILY === 'Windows') {
    file_put_contents(
        $lhFakeBin . '/lighthouse.cmd',
        "@echo off\r\n\"" . PHP_BINARY . "\" \"" . $lhFakeScript . "\" %*\r\n"
    );
} else {
    file_put_contents(
        $lhFakeBin . '/lighthouse',
        "#!/bin/sh\nexec \"" . PHP_BINARY . "\" \"" . $lhFakeScript . "\" \"\$@\"\n"
    );
    @chmod($lhFakeBin . '/lighthouse', 0755);
}

$lhOldPath = getenv('PATH');
$lhOldBin = getenv('ELV_LIGHTHOUSE_BIN');
putenv('PATH=' . $lhFakeBin . PATH_SEPARATOR . (string)$lhOldPath);
putenv('ELV_LIGHTHOUSE_BIN=');

$lhSite = $root . '/lh-site';
@mkdir($lhSite . '/bitrix', 0777, true);
$lhOutDir = $root . '/lh-snap-out';
@mkdir($lhOutDir, 0777, true);
$lhPayloadFor = static function (string $outDir): ?string {
    foreach (scandir($outDir) ?: [] as $entry) {
        if (str_starts_with($entry, '.bitrix-snapshot-')) {
            $candidate = $outDir . '/' . $entry . '/bitrix-snapshot';
            if (is_dir($candidate)) {
                return $candidate;
            }
        }
    }
    return null;
};
$lhSnapCode = elv_snapshot_main([
    'make-snapshot.php',
    '--docroot=' . $lhSite,
    '--out=' . $lhOutDir . '/site.tar.gz',
    '--skip-db',
    '--skip-meta',
    '--skip-runtime',
    '--skip-external',
    '--url=http://localhost:8081/',
    '--lighthouse',
    '--keep',
]);
$lhSnapshotPayload = $lhPayloadFor($lhOutDir);
$lhSnapFile = $lhSnapshotPayload !== null ? $lhSnapshotPayload . '/data/lighthouse.json' : '';
$lhSnapData = $lhSnapFile !== '' && is_file($lhSnapFile)
    ? json_decode((string)file_get_contents($lhSnapFile), true)
    : null;
$lhSnapManifest = $lhSnapshotPayload !== null && is_file($lhSnapshotPayload . '/manifest.json')
    ? json_decode((string)file_get_contents($lhSnapshotPayload . '/manifest.json'), true)
    : null;
$lhSnapHtml = $lhSnapshotPayload !== null && is_file($lhSnapshotPayload . '/report.html')
    ? (string)file_get_contents($lhSnapshotPayload . '/report.html')
    : '';
$lhSnapFindings = $lhSnapshotPayload !== null && is_file($lhSnapshotPayload . '/data/findings.json')
    ? json_decode((string)file_get_contents($lhSnapshotPayload . '/data/findings.json'), true)
    : null;
smoke_check(
    'Lighthouse: make-snapshot --lighthouse --url= кладёт data/lighthouse.json в снимок',
    $lhSnapCode === 0
        && is_array($lhSnapData)
        && ($lhSnapData['format'] ?? '') === 'elv-bitrix-lighthouse/1'
        && ($lhSnapData['device'] ?? '') === 'mobile'
        && ($lhSnapData['runs_ok'] ?? 0) === 3
        && ($lhSnapData['median']['version'] ?? '') === '12.6.1-fake'
        && is_array($lhSnapManifest)
        && ($lhSnapManifest['lighthouse']['runs_ok'] ?? 0) === 3
        && ($lhSnapManifest['lighthouse']['performance'] ?? null) === 72
        && is_array($lhSnapFindings)
        && ($lhSnapFindings['lighthouse']['ok'] ?? false) === true
        && str_contains($lhSnapHtml, 'id="lighthouse"'),
    'код ' . $lhSnapCode . ', payload ' . (string)$lhSnapshotPayload
);

$lhOutDir2 = $root . '/lh-snap-out-nourl';
@mkdir($lhOutDir2, 0777, true);
$lhSnapCode2 = elv_snapshot_main([
    'make-snapshot.php',
    '--docroot=' . $lhSite,
    '--out=' . $lhOutDir2 . '/site.tar.gz',
    '--skip-db',
    '--skip-meta',
    '--skip-runtime',
    '--skip-external',
    '--lighthouse',
    '--keep',
]);
$lhPayload2 = $lhPayloadFor($lhOutDir2);
$lhManifest2 = $lhPayload2 !== null && is_file($lhPayload2 . '/manifest.json')
    ? json_decode((string)file_get_contents($lhPayload2 . '/manifest.json'), true)
    : null;
$lhWarnings2 = is_array($lhManifest2) ? implode("\n", (array)($lhManifest2['warnings'] ?? [])) : '';
smoke_check(
    'Lighthouse: --lighthouse без --url= — предупреждение, файла нет',
    $lhSnapCode2 === 0
        && $lhPayload2 !== null
        && !is_file($lhPayload2 . '/data/lighthouse.json')
        && str_contains($lhWarnings2, 'Lighthouse пропущен')
        && is_array($lhManifest2)
        && !isset($lhManifest2['lighthouse']),
    'код ' . $lhSnapCode2
);

$lhOutDir3 = $root . '/lh-snap-out-noflag';
@mkdir($lhOutDir3, 0777, true);
$lhSnapCode3 = elv_snapshot_main([
    'make-snapshot.php',
    '--docroot=' . $lhSite,
    '--out=' . $lhOutDir3 . '/site.tar.gz',
    '--skip-db',
    '--skip-meta',
    '--skip-runtime',
    '--skip-external',
    '--url=http://localhost:8081/',
    '--keep',
]);
$lhPayload3 = $lhPayloadFor($lhOutDir3);
$lhManifest3 = $lhPayload3 !== null && is_file($lhPayload3 . '/manifest.json')
    ? json_decode((string)file_get_contents($lhPayload3 . '/manifest.json'), true)
    : null;
$lhWarnings3 = is_array($lhManifest3) ? implode("\n", (array)($lhManifest3['warnings'] ?? [])) : '';
smoke_check(
    'Lighthouse: без флага --lighthouse поведение снимка прежнее',
    $lhSnapCode3 === 0
        && $lhPayload3 !== null
        && !is_file($lhPayload3 . '/data/lighthouse.json')
        && is_array($lhManifest3)
        && !isset($lhManifest3['lighthouse'])
        && !str_contains($lhWarnings3, 'Lighthouse'),
    'код ' . $lhSnapCode3
);

putenv('PATH=' . (string)$lhOldPath);
putenv('ELV_LIGHTHOUSE_BIN=' . (is_string($lhOldBin) ? $lhOldBin : ''));

// 10.4. Отчёт на копии эталонного снимка: без файла, mobile, desktop, ошибки.
$lhRefSource = dirname(__DIR__, 3) . '/snapshot-2026-12-15/bitrix-snapshot';
if (is_dir($lhRefSource)) {
    $lhSnapCopy = $root . '/lh-report-snapshot';
    smoke_copy_tree($lhRefSource, $lhSnapCopy);
$lhReportOut = $root . '/lh-report-out';
@mkdir($lhReportOut, 0777, true);
$lhProviderChecks = elv_report_provider_checks('lighthouse', $providerCtx);

$lhBaseReport = elv_report_generate($lhSnapCopy, null, [
    'json' => $lhReportOut . '/base.json',
    'html' => $lhReportOut . '/base.html',
]);
$lhBaseHtml = (string)@file_get_contents($lhReportOut . '/base.html');
$lhBaseFindings = json_decode((string)@file_get_contents($lhReportOut . '/base.json'), true);
smoke_check(
    'Lighthouse: без data/lighthouse.json — блок и CSS не добавляются, проверки 87, оценка 48',
    $lhProviderChecks === []
        && ($lhBaseReport['summary']['checks'] ?? 0) === 87
        && ($lhBaseReport['summary']['score'] ?? 0) === 48
        && count((array)($lhBaseReport['findings'] ?? [])) === 16
        && is_array($lhBaseFindings)
        && !array_key_exists('lighthouse', $lhBaseFindings)
        && $lhBaseHtml !== ''
        && !str_contains($lhBaseHtml, 'id="lighthouse"')
        && !str_contains($lhBaseHtml, 'href="#lighthouse"')
        && !str_contains($lhBaseHtml, '.lh-note'),
    'checks=' . (int)($lhBaseReport['summary']['checks'] ?? 0)
        . ', score=' . (int)($lhBaseReport['summary']['score'] ?? 0)
);

if (is_file($lhSnapCopy . '/data/lighthouse.json')) {
    @unlink($lhSnapCopy . '/data/lighthouse.json');
}
@mkdir($lhSnapCopy . '/data', 0777, true);
copy($lhMobileFile, $lhSnapCopy . '/data/lighthouse.json');
$lhMobileReport = elv_report_generate($lhSnapCopy, null, [
    'json' => $lhReportOut . '/mobile.json',
    'html' => $lhReportOut . '/mobile.html',
]);
$lhMobileHtml = (string)@file_get_contents($lhReportOut . '/mobile.html');
$lhMobileFindings = json_decode((string)@file_get_contents($lhReportOut . '/mobile.json'), true);
smoke_check(
    'Lighthouse: mobile-блок — URL, дата, устройство, версия, прогоны, оценки, метрики',
    ($lhMobileReport['summary']['checks'] ?? 0) === 87
        && ($lhMobileReport['summary']['score'] ?? 0) === 48
        && count((array)($lhMobileReport['findings'] ?? [])) === 16
        && is_array($lhMobileFindings)
        && ($lhMobileFindings['lighthouse']['ok'] ?? false) === true
        && ($lhMobileFindings['lighthouse']['url'] ?? '') === 'http://localhost:8081/'
        && ($lhMobileFindings['lighthouse']['device'] ?? '') === 'mobile'
        && ($lhMobileFindings['lighthouse']['version'] ?? '') === '12.6.1'
        && ($lhMobileFindings['lighthouse']['runs_ok'] ?? 0) === 3
        && ($lhMobileFindings['lighthouse']['scores']['performance'] ?? null) === 72
        && isset($lhMobileFindings['lighthouse']['metrics']['fcp_ms'])
        && isset($lhMobileFindings['lighthouse']['metrics']['cls'])
        && ($lhMobileFindings['lighthouse']['verdicts']['lcp']['level'] ?? '') === 'ok'
        && str_contains($lhMobileHtml, 'id="lighthouse"')
        && str_contains($lhMobileHtml, 'href="#lighthouse"')
        && str_contains($lhMobileHtml, 'Скорость (лабораторный замер)')
        && str_contains($lhMobileHtml, 'Лабораторный замер')
        && str_contains($lhMobileHtml, 'http://localhost:8081/')
        && str_contains($lhMobileHtml, 'mobile (смартфон)')
        && str_contains($lhMobileHtml, '12.6.1')
        && str_contains($lhMobileHtml, 'удачных: 3')
        && str_contains($lhMobileHtml, 'performance')
        && str_contains($lhMobileHtml, 'FCP')
        && str_contains($lhMobileHtml, 'LCP')
        && str_contains($lhMobileHtml, 'TBT')
        && str_contains($lhMobileHtml, 'CLS')
        && str_contains($lhMobileHtml, 'lh-note'),
    'checks=' . (int)($lhMobileReport['summary']['checks'] ?? 0)
        . ', score=' . (int)($lhMobileReport['summary']['score'] ?? 0)
);
smoke_check(
    'Lighthouse: report.html с блоком — без JS, CDN, внешних стилей, select/input',
    $lhMobileHtml !== ''
        && !preg_match('/<\s*(script|link|select|input)\b/i', $lhMobileHtml)
        && !str_contains($lhMobileHtml, '@import')
        && stripos($lhMobileHtml, 'contenteditable') === false
        && !str_contains($lhMobileHtml, 'cdn.')
);

// Пороги LCP/CLS/TBT на границах и desktop TBT справочно.
$lhBoundaryOk = true;
$lhBoundaryDetail = [];
foreach ([
    ['lcp', 2500, 'mobile', 'ok', 'норма'],
    ['lcp', 2501, 'mobile', 'warn', 'внимание'],
    ['lcp', 4000, 'mobile', 'warn', 'внимание'],
    ['lcp', 4001, 'mobile', 'bad', 'плохо'],
    ['cls', 0.1, 'mobile', 'ok', 'норма'],
    ['cls', 0.101, 'mobile', 'warn', 'внимание'],
    ['cls', 0.25, 'mobile', 'warn', 'внимание'],
    ['cls', 0.251, 'mobile', 'bad', 'плохо'],
    ['tbt', 200, 'mobile', 'ok', 'норма'],
    ['tbt', 201, 'mobile', 'warn', 'внимание'],
    ['tbt', 600, 'mobile', 'warn', 'внимание'],
    ['tbt', 601, 'mobile', 'bad', 'плохо'],
    ['tbt', 9999, 'desktop', 'na', 'справочно'],
] as [$metric, $value, $device, $level, $label]) {
    if ($metric === 'lcp') {
        $got = elv_report_lighthouse_verdict_lcp((float)$value);
    } elseif ($metric === 'cls') {
        $got = elv_report_lighthouse_verdict_cls((float)$value);
    } else {
        $got = elv_report_lighthouse_verdict_tbt((float)$value, $device);
    }
    if (($got['level'] ?? '') !== $level || ($got['label'] ?? '') !== $label) {
        $lhBoundaryOk = false;
        $lhBoundaryDetail[] = $metric . '=' . $value . '/' . $device . ' -> ' . json_encode($got, JSON_UNESCAPED_UNICODE);
    }
}
smoke_check(
    'Lighthouse: пороги LCP 2500/4000, CLS 0.1/0.25, TBT 200/600; desktop — справочно',
    $lhBoundaryOk,
    implode('; ', $lhBoundaryDetail)
);

// Нарушения порогов показываются в блоке: warning и bad.
$lhEdgeFile = $lhSnapCopy . '/data/lighthouse.json';
$lhEdgeCollected = elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhEdgeFile,
    1,
    false,
    20,
    static function (string $u, bool $desktop, int $timeout) use ($lhFixtureRun): array {
        return $lhFixtureRun(50, ['lcp_ms' => 3200, 'tbt_ms' => 500, 'cls' => 0.3]);
    }
);
$lhEdgeReport = elv_report_generate($lhSnapCopy, null, [
    'json' => $lhReportOut . '/edge.json',
    'html' => $lhReportOut . '/edge.html',
]);
$lhEdgeHtml = (string)@file_get_contents($lhReportOut . '/edge.html');
smoke_check(
    'Lighthouse: внимание и плохо — в findings.json и HTML-блоке',
    ($lhEdgeCollected['device'] ?? '') === 'mobile'
        && ($lhEdgeReport['lighthouse']['verdicts']['lcp']['level'] ?? '') === 'warn'
        && ($lhEdgeReport['lighthouse']['verdicts']['tbt']['level'] ?? '') === 'warn'
        && ($lhEdgeReport['lighthouse']['verdicts']['cls']['level'] ?? '') === 'bad'
        && str_contains($lhEdgeHtml, 'class="lh-verdict warn">внимание</span>')
        && str_contains($lhEdgeHtml, 'class="lh-verdict bad">плохо</span>')
);

// Desktop: TBT справочно, прогоны не смешиваются с предыдущим mobile-файлом.
$lhDesktopSeen = [];
$lhDeskCollected = elv_lighthouse_collect(
    'http://localhost:8081/',
    $lhEdgeFile,
    2,
    true,
    20,
    static function (string $u, bool $desktop, int $timeout) use (&$lhDesktopSeen, $lhFixtureRun): array {
        $lhDesktopSeen[] = $desktop;
        return $lhFixtureRun(88, ['lcp_ms' => 2000, 'tbt_ms' => 900, 'cls' => 0.05]);
    }
);
$lhDeskReport = elv_report_generate($lhSnapCopy, null, [
    'json' => $lhReportOut . '/desktop.json',
    'html' => $lhReportOut . '/desktop.html',
]);
$lhDeskHtml = (string)@file_get_contents($lhReportOut . '/desktop.html');
smoke_check(
    'Lighthouse: desktop — TBT справочно, device desktop, 2 прогона без примеси mobile',
    $lhDesktopSeen === [true, true]
        && ($lhDeskCollected['device'] ?? '') === 'desktop'
        && ($lhDeskReport['lighthouse']['device'] ?? '') === 'desktop'
        && ($lhDeskReport['lighthouse']['runs_ok'] ?? 0) === 2
        && ($lhDeskReport['lighthouse']['scores']['performance'] ?? null) === 88
        && ($lhDeskReport['lighthouse']['verdicts']['tbt']['level'] ?? '') === 'na'
        && ($lhDeskReport['lighthouse']['verdicts']['tbt']['label'] ?? '') === 'справочно'
        && str_contains($lhDeskHtml, 'desktop (компьютер)')
        && str_contains($lhDeskHtml, 'class="lh-verdict na">справочно</span>')
        && str_contains($lhDeskHtml, 'desktop — справочно, без вердикта'),
    'runs_ok=' . (int)($lhDeskReport['lighthouse']['runs_ok'] ?? 0)
);

// Битый и неполный JSON не валят отчёт, причина видна в блоке.
file_put_contents($lhEdgeFile, '{"format":');
$lhBrokenOk = true;
$lhBrokenReport = [];
try {
    $lhBrokenReport = elv_report_generate($lhSnapCopy, null, [
        'json' => $lhReportOut . '/broken.json',
        'html' => $lhReportOut . '/broken.html',
    ]);
} catch (Throwable $e) {
    $lhBrokenOk = false;
}
$lhBrokenHtml = (string)@file_get_contents($lhReportOut . '/broken.html');
smoke_check(
    'Lighthouse: битый JSON не валит отчёт — причина в блоке, оценка та же',
    $lhBrokenOk
        && ($lhBrokenReport['lighthouse']['ok'] ?? true) === false
        && str_contains((string)($lhBrokenReport['lighthouse']['error'] ?? ''), 'не JSON')
        && ($lhBrokenReport['summary']['checks'] ?? 0) === 87
        && ($lhBrokenReport['summary']['score'] ?? 0) === 48
        && count((array)($lhBrokenReport['findings'] ?? [])) === 16
        && str_contains($lhBrokenHtml, 'id="lighthouse"')
        && str_contains($lhBrokenHtml, 'Замер не разобран')
        && str_contains($lhBrokenHtml, 'не JSON')
);

file_put_contents($lhEdgeFile, json_encode([
    'format' => 'elv-bitrix-lighthouse/1',
    'url' => 'http://localhost:8081/',
    'collected_at' => '2026-12-17T10:00:00+00:00',
    'device' => 'mobile',
    'runs_ok' => 1,
    'runs_failed' => 0,
    'median' => [
        'version' => '12.6.1',
        'scores' => ['performance' => 50],
        'metrics' => ['fcp_ms' => 1000, 'lcp_ms' => 2000, 'cls' => 0.1, 'speed_index_ms' => 1500],
    ],
], JSON_UNESCAPED_UNICODE));
$lhIncompleteReport = elv_report_generate($lhSnapCopy, null, [
    'json' => $lhReportOut . '/incomplete.json',
    'html' => $lhReportOut . '/incomplete.html',
]);
$lhIncompleteHtml = (string)@file_get_contents($lhReportOut . '/incomplete.html');
smoke_check(
    'Lighthouse: неполный JSON — в блоке названа недостающая метрика',
    ($lhIncompleteReport['lighthouse']['ok'] ?? true) === false
        && str_contains((string)($lhIncompleteReport['lighthouse']['error'] ?? ''), 'median.metrics.tbt_ms')
        && ($lhIncompleteReport['summary']['checks'] ?? 0) === 87
        && ($lhIncompleteReport['summary']['score'] ?? 0) === 48
        && str_contains($lhIncompleteHtml, 'median.metrics.tbt_ms')
);

// compare-reports не видит ложных дельт от блока lighthouse.
$lhDiff = elv_compare_reports($lhBaseReport, $lhMobileReport);
$lhCompareClean = true;
foreach ((array)($lhDiff['delta'] ?? []) as $deltaValue) {
    if ((int)$deltaValue !== 0) {
        $lhCompareClean = false;
    }
}
foreach (['new', 'closed', 'severity_changed'] as $sectionKey) {
    if (((array)($lhDiff['findings'][$sectionKey] ?? [])) !== []) {
        $lhCompareClean = false;
    }
}
foreach (['appeared', 'disappeared', 'status_changed'] as $sectionKey) {
    if (((array)($lhDiff['checks'][$sectionKey] ?? [])) !== []) {
        $lhCompareClean = false;
    }
}
smoke_check(
    'Lighthouse: compare-reports — без новых находок, проверок и дельты оценки',
    $lhCompareClean,
    json_encode($lhDiff['delta'] ?? null, JSON_UNESCAPED_UNICODE)
);

} else {
    smoke_skip('Lighthouse: блок отчёта по эталонному снимку', 'нет каталога snapshot-2026-12-15/bitrix-snapshot');
}

// 11. P1-3: серверный opt-in сбор (check-server.php) и данные в отчёте.
$srvSource = (string)file_get_contents(__DIR__ . '/../check-server.php');
smoke_check(
    'сервер: check-server.php — CLI-guard 404, формат /1 и только read-only сбор',
    str_contains($srvSource, "PHP_SAPI !== 'cli'")
        && str_contains($srvSource, 'http_response_code(404)')
        && str_contains($srvSource, "ELV_SERVER_FORMAT = 'elv-bitrix-server/1'")
        && str_contains($srvSource, 'SHOW GLOBAL STATUS')
        && str_contains($srvSource, 'SHOW REPLICA STATUS')
        && str_contains($srvSource, 'crontab')
        && str_contains($srvSource, 'sshd_config')
        && str_contains($srvSource, 'DOCUMENT_ROOT')
);

$srvSite = $root . '/server-site';
@mkdir($srvSite . '/bitrix/php_interface', 0777, true);
@mkdir($srvSite . '/upload', 0777, true);
file_put_contents($srvSite . '/index.php', "<?php\n");
$srvBackups = $root . '/server-backups';
@mkdir($srvBackups, 0777, true);
file_put_contents($srvBackups . '/site-db.sql.gz', 'not-a-real-backup');
$srvWebFile = $root . '/server-web-php.json';
$srvGoodLimits = [
    'memory_limit' => '512M',
    'max_execution_time' => '30',
    'upload_max_filesize' => '128M',
    'post_max_size' => '128M',
    'max_input_vars' => '10000',
];
file_put_contents($srvWebFile, json_encode([
    'sapi' => 'apache2handler',
    'version' => '8.3.36',
    'is_web' => true,
    'opcache' => ['available' => true, 'enabled' => true],
    'display_errors' => '',
    'limits' => $srvGoodLimits,
], JSON_UNESCAPED_UNICODE));
$srvSettingsDir = $root . '/server-settings';
@mkdir($srvSettingsDir, 0777, true);
$srvSettingsFile = $srvSettingsDir . '/.settings.php';
file_put_contents(
    $srvSettingsFile,
    "<?php\necho 'LEAKED-SETTINGS';\nreturn ['connections' => ['value' => ['default' => ["
        . "'host' => '127.0.0.1', 'port' => 1, 'database' => 'bitrix_test', "
        . "'login' => 'fakeuser', 'password' => 'fake-secret-pass'"
        . "]]]];\n"
);

$srvMissingArgs = elv_server_main(['check-server.php']);
$srvUnknownArg = elv_server_main(['check-server.php', '--bogus=1']);
$srvInside = elv_server_main([
    'check-server.php',
    '--docroot=' . $srvSite,
    '--out=' . $srvSite . '/server.json',
]);
smoke_check(
    'сервер: CLI-коды 2 (аргументы) и 3 (--out внутри DOCUMENT_ROOT)',
    $srvMissingArgs === 2 && $srvUnknownArg === 2 && $srvInside === 3
        && !is_file($srvSite . '/server.json'),
    $srvMissingArgs . '/' . $srvUnknownArg . '/' . $srvInside
);
$srvBadAge = elv_server_main([
    'check-server.php', '--docroot=' . $srvSite,
    '--out=' . $root . '/server-out/bad-age.json', '--backup-max-age=0',
]);
$srvBadPort = elv_server_main([
    'check-server.php', '--docroot=' . $srvSite,
    '--out=' . $root . '/server-out/bad-port.json', '--db-port=abc',
]);
$srvBadRestore = elv_server_main([
    'check-server.php', '--docroot=' . $srvSite,
    '--out=' . $root . '/server-out/bad-restore.json', '--restore-verified=not-a-date',
]);
smoke_check(
    'сервер: неверные --backup-max-age, --db-port и --restore-verified — код 2',
    $srvBadAge === 2 && $srvBadPort === 2 && $srvBadRestore === 2
        && !is_file($root . '/server-out/bad-age.json')
        && !is_file($root . '/server-out/bad-port.json')
        && !is_file($root . '/server-out/bad-restore.json'),
    $srvBadAge . '/' . $srvBadPort . '/' . $srvBadRestore
);

$srvOut = $root . '/server-out/server.json';
$srvCollect = elv_server_main([
    'check-server.php',
    '--docroot=' . $srvSite,
    '--out=' . $srvOut,
    '--web-php=' . $srvWebFile,
    '--db-settings=' . $srvSettingsFile,
    '--backup-path=' . $srvBackups,
    '--backup-max-age=7',
]);
$srvRaw = is_file($srvOut) ? (string)file_get_contents($srvOut) : '';
$srvData = json_decode($srvRaw, true);
smoke_check(
    'сервер: сборщик пишет валидный server.json вне сайта и без секретов',
    $srvCollect === 0
        && is_array($srvData)
        && ($srvData['format'] ?? '') === 'elv-bitrix-server/1'
        && ($srvData['php']['web']['sapi'] ?? '') === 'apache2handler'
        && ($srvData['php']['web']['limits']['memory_limit'] ?? '') === '512M'
        && ($srvData['mysql']['status']['ok'] ?? true) === false
        && ($srvData['backups']['fresh'] ?? false) === true
        && ($srvData['backups']['restore_verified'] ?? true) === false
        && elv_report_server_valid_schema($srvData)
        && !elv_report_server_has_secret($srvData)
        && !str_contains($srvRaw, 'fake-secret-pass')
        && !str_contains($srvRaw, 'fakeuser')
        && !str_contains($srvRaw, 'LEAKED-SETTINGS')
        && !str_contains($srvRaw, '"password"')
        && !str_contains($srvRaw, 'PRIVATE KEY'),
    'код ' . $srvCollect . ', размер ' . strlen($srvRaw)
);

$srvOutVerified = $root . '/server-out/verified.json';
$srvCollectVerified = elv_server_main([
    'check-server.php',
    '--docroot=' . $srvSite,
    '--out=' . $srvOutVerified,
    '--backup-path=' . $srvBackups,
    '--restore-verified=2026-12-17',
]);
$srvVerified = json_decode((string)@file_get_contents($srvOutVerified), true);
smoke_check(
    'сервер: --restore-verified пишет дату, свежий бэкап отмечен',
    $srvCollectVerified === 0
        && ($srvVerified['backups']['restore_verified'] ?? false) === true
        && ($srvVerified['backups']['restore_verified_at'] ?? '') === '2026-12-17'
        && ($srvVerified['backups']['fresh'] ?? false) === true,
    'код ' . $srvCollectVerified . ', restore=' . var_export($srvVerified['backups']['restore_verified'] ?? null, true)
);

$srvScrubbed = elv_server_scrub_line(
    'php backup.php --password=TopSecret1 token=abc123 mysql://user:pa55@db.local/app'
);
smoke_check(
    'сервер: cron-строки чистятся от паролей и токенов',
    !str_contains($srvScrubbed, 'TopSecret1')
        && !str_contains($srvScrubbed, 'abc123')
        && !str_contains($srvScrubbed, 'pa55')
        && str_contains($srvScrubbed, 'password=***'),
    $srvScrubbed
);

$srvCliOnlyFile = $root . '/server-web-cli.json';
file_put_contents($srvCliOnlyFile, json_encode(['sapi' => 'cli', 'is_web' => false]));
$srvBadWebFile = $root . '/server-web-bad.json';
file_put_contents($srvBadWebFile, '{"sapi":');
$srvWrappedWebFile = $root . '/server-web-wrapped.json';
file_put_contents($srvWrappedWebFile, json_encode([
    'php' => [
        'sapi' => 'fpm-fcgi',
        'is_web' => true,
        'limits' => ['memory_limit' => '256M'],
    ],
]));
$srvWebGood = elv_server_php_web($srvWebFile);
$srvWebCli = elv_server_php_web($srvCliOnlyFile);
$srvWebBad = elv_server_php_web($srvBadWebFile);
$srvWebWrapped = elv_server_php_web($srvWrappedWebFile);
smoke_check(
    'сервер: --web-php берёт только веб-процесс и белые поля',
    $srvWebGood['ok'] && ($srvWebGood['data']['limits']['memory_limit'] ?? '') === '512M'
        && !$srvWebCli['ok'] && !$srvWebBad['ok']
        && $srvWebWrapped['ok'] && ($srvWebWrapped['data']['sapi'] ?? '') === 'fpm-fcgi'
        && ($srvWebWrapped['data']['limits']['memory_limit'] ?? '') === '256M',
    'good=' . var_export($srvWebGood['ok'], true) . ', cli=' . var_export($srvWebCli['ok'], true)
        . ', bad=' . var_export($srvWebBad['ok'], true)
);

ob_start();
$srvCreds = elv_server_settings_connection($srvSettingsFile);
$srvSettingsLeak = (string)ob_get_clean();
smoke_check(
    'сервер: .settings.php читается в память без вывода и секретов',
    is_array($srvCreds)
        && ($srvCreds['host'] ?? '') === '127.0.0.1'
        && ($srvCreds['port'] ?? 0) === 1
        && ($srvCreds['name'] ?? '') === 'bitrix_test'
        && ($srvCreds['user'] ?? '') === 'fakeuser'
        && ($srvCreds['password'] ?? '') === 'fake-secret-pass'
        && $srvSettingsLeak === '',
    'leak=' . $srvSettingsLeak
);

smoke_check(
    'сервер: скан секретов — ключи/DSN/приватный ключ отклоняются, SSH-флаги и MySQL-текст разрешены',
    !elv_report_server_has_secret(['ssh' => ['password_authentication' => 'no', 'permit_root_login' => 'no']])
        && !elv_report_server_has_secret(['error' => 'Access denied (using password: YES)'])
        && elv_report_server_has_secret(['db_password' => 'x'])
        && elv_report_server_has_secret(['nested' => ['login' => 'user']])
        && elv_report_server_has_secret(['error' => 'password=topsecret'])
        && elv_report_server_has_secret(['dsn' => 'mysql://u:p@host/db'])
        && elv_report_server_has_secret(['key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc"])
);

$srvGoodWeb = [
    'sapi' => 'apache2handler',
    'version' => '8.3.36',
    'is_web' => true,
    'opcache' => ['available' => true, 'enabled' => true],
    'display_errors' => '',
    'limits' => $srvGoodLimits,
];
$srvFacts = [
    'format' => 'elv-bitrix-server/1',
    'collected_at' => '2026-12-17T12:00:00+00:00',
    'docroot' => '/var/www/html',
    'php' => [
        'cli' => [
            'sapi' => 'cli', 'version' => '8.3.36', 'limits' => $srvGoodLimits,
            'opcache' => false, 'display_errors' => '1',
        ],
        'web' => $srvGoodWeb,
        'web_error' => '',
    ],
    'mysql' => [
        'status' => [
            'ok' => true, 'error' => '', 'uptime_seconds' => 864000, 'questions' => 1000,
            'slow_queries' => 0, 'threads_connected' => 1, 'threads_running' => 1,
            'connections' => 500, 'aborted_connects' => 0,
        ],
        'replica' => [
            'ok' => true, 'error' => '', 'configured' => false, 'rows' => 0,
            'lag_seconds' => null, 'io_running' => null, 'sql_running' => null,
        ],
    ],
    'files' => [
        'umask' => '0022',
        'paths' => [
            ['path' => '.', 'exists' => true, 'owner' => 'www-data', 'group' => 'www-data', 'mode' => '0755', 'world_writable' => false],
            ['path' => 'upload', 'exists' => true, 'owner' => 'www-data', 'group' => 'www-data', 'mode' => '0755', 'world_writable' => false],
        ],
    ],
    'cron' => [
        'crontab' => ['available' => true, 'entries' => ['* * * * * php cron_events.php >> db/logs/cron.log']],
        'periodic' => ['available' => true, 'path' => '/etc/cron.d', 'files' => ['bitrix'], 'entries' => []],
        'logs' => [
            ['path' => 'db/logs/cron.log', 'exists' => true, 'size_bytes' => 120, 'age_minutes' => 5, 'age_days' => 0.003],
        ],
    ],
    'ssh' => [
        'config' => false, 'password_authentication' => null, 'permit_root_login' => null,
        'pub_keys' => 0, 'authorized_keys_present' => false, 'host_keys' => 0,
    ],
    'backups' => [
        'max_age_days' => 7,
        'checked_paths' => ['/var/backups'],
        'items' => [
            ['path' => '/var/backups', 'exists' => true, 'type' => 'dir', 'files' => 0, 'latest_age_days' => null, 'fresh' => false],
        ],
        'latest_age_days' => null,
        'fresh' => false,
        'restore_verified' => false,
        'restore_verified_at' => null,
    ],
];

$serverSnap = $root . '/server-snapshot';
smoke_copy_tree($checksSnap, $serverSnap);
$srvAbsentState = elv_report_server_load($serverSnap);
smoke_check(
    'сервер: без server.json — файла нет, loader возвращает present=false',
    $srvAbsentState === ['present' => false, 'valid' => false, 'data' => null, 'error' => ''],
    json_encode($srvAbsentState, JSON_UNESCAPED_UNICODE)
);
$srvBaseline = elv_report_generate($serverSnap, null, ['no_html' => true]);
$srvBaselineById = [];
foreach ($srvBaseline['checks'] as $check) {
    $srvBaselineById[(string)$check['id']] = $check;
}
$srvBaselineChecks = (int)($srvBaseline['summary']['checks'] ?? 0);
$srvBaselineFindings = count((array)($srvBaseline['findings'] ?? []));
$srvBaselineScore = (int)($srvBaseline['summary']['score'] ?? -1);
$srvBaselineServer = array_values(array_filter(
    array_keys($srvBaselineById),
    static fn (string $id): bool => str_starts_with($id, 'server.')
));
$srvBaselineNotChecked = [];
foreach (['server', 'db', 'backup', 'integrations', 'load'] as $skipId) {
    $srvBaselineNotChecked['not_checked.' . $skipId] = (string)($srvBaselineById['not_checked.' . $skipId]['status'] ?? '');
}
$srvBaselineManualOk = true;
foreach ((array)($srvBaseline['manual']['items'] ?? []) as $mi) {
    $miId = (string)($mi['id'] ?? '');
    $miStatus = (string)($mi['status'] ?? '');
    $miOk = in_array($miStatus, ['manual', 'not_checked'], true)
        || (in_array($miId, ['1c', 'payments'], true) && $miStatus === 'not_applicable');
    if (!$miOk) {
        $srvBaselineManualOk = false;
    }
}
smoke_check(
    'сервер: без server.json — нет server.*, «Не проверялось» честно not_checked',
    $srvBaselineServer === []
        && $srvBaselineNotChecked === [
            'not_checked.server' => 'not_checked',
            'not_checked.db' => 'not_checked',
            'not_checked.backup' => 'not_checked',
            'not_checked.integrations' => 'not_checked',
            'not_checked.load' => 'not_checked',
        ]
        && $srvBaselineManualOk
        && count((array)($srvBaseline['manual']['items'] ?? [])) === 18,
    'checks=' . $srvBaselineChecks . ', not_checked=' . json_encode($srvBaselineNotChecked, JSON_UNESCAPED_UNICODE)
);

$srvById = static function (array $report): array {
    $map = [];
    foreach ((array)($report['checks'] ?? []) as $check) {
        $map[(string)$check['id']] = $check;
    }
    return $map;
};
$srvReportFor = static function (array $facts, array $options = []) use ($serverSnap): array {
    file_put_contents(
        $serverSnap . '/data/server.json',
        json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
    return elv_report_generate($serverSnap, null, $options);
};

// Невалидные server.json не валят отчёт и не меняют оценку.
$srvInvalidCases = [
    'битый JSON' => '{"format":',
    'чужой формат' => json_encode(['format' => 'elv-bitrix-server/9']),
    'неполная структура' => json_encode([
        'format' => 'elv-bitrix-server/1',
        'collected_at' => '2026-12-17T12:00:00+00:00',
        'docroot' => '/var/www/html',
    ]),
];
$srvInvalidOk = true;
$srvInvalidDetail = [];
foreach ($srvInvalidCases as $caseLabel => $caseRaw) {
    file_put_contents($serverSnap . '/data/server.json', $caseRaw);
    $state = elv_report_server_load($serverSnap);
    $rep = elv_report_generate($serverSnap, null, ['no_html' => true]);
    $map = $srvById($rep);
    $serverIds = array_values(array_filter(
        array_keys($map),
        static fn (string $id): bool => str_starts_with($id, 'server.')
    ));
    if (!($state['present'] === true && $state['valid'] === false && trim((string)$state['error']) !== '')
        || $serverIds !== ['server.file']
        || ($map['server.file']['status'] ?? '') !== 'no_data'
        || (int)($rep['summary']['score'] ?? -1) !== $srvBaselineScore
        || count((array)($rep['findings'] ?? [])) !== $srvBaselineFindings
    ) {
        $srvInvalidOk = false;
        $srvInvalidDetail[] = $caseLabel . ': valid=' . var_export($state['valid'], true)
            . ', server=' . implode(',', $serverIds) . ', error=' . (string)$state['error'];
    }
}
smoke_check(
    'сервер: битый/чужой/неполный server.json — одна no_data, оценка та же',
    $srvInvalidOk,
    implode('; ', $srvInvalidDetail)
);

$srvLeakFacts = $srvFacts;
$srvLeakFacts['db_password'] = 'super-secret-pass-12345';
file_put_contents(
    $serverSnap . '/data/server.json',
    json_encode($srvLeakFacts, JSON_UNESCAPED_UNICODE)
);
$srvLeakState = elv_report_server_load($serverSnap);
$srvLeakDir = $root . '/server-leak-out';
$srvLeakReport = elv_report_generate($serverSnap, null, [
    'html' => $srvLeakDir . '/report.html',
    'json' => $srvLeakDir . '/findings.json',
]);
$srvLeakHtml = (string)@file_get_contents($srvLeakDir . '/report.html');
$srvLeakJson = (string)@file_get_contents($srvLeakDir . '/findings.json');
$srvLeakMap = $srvById($srvLeakReport);
$srvLeakManualOk = true;
foreach ((array)($srvLeakReport['manual']['items'] ?? []) as $mi) {
    $miId = (string)($mi['id'] ?? '');
    $miStatus = (string)($mi['status'] ?? '');
    $miOk = in_array($miStatus, ['manual', 'not_checked'], true)
        || (in_array($miId, ['1c', 'payments'], true) && $miStatus === 'not_applicable');
    if (!$miOk) {
        $srvLeakManualOk = false;
    }
}
smoke_check(
    'сервер: server.json с секретом отклонён — отчёт не падает, значение не утекает',
    $srvLeakState['present'] === true
        && $srvLeakState['valid'] === false
        && str_contains((string)$srvLeakState['error'], 'секрет')
        && ($srvLeakMap['server.file']['status'] ?? '') === 'no_data'
        && count(array_filter(
            array_keys($srvLeakMap),
            static fn (string $id): bool => str_starts_with($id, 'server.')
        )) === 1
        && (int)($srvLeakReport['summary']['score'] ?? -1) === $srvBaselineScore
        && count((array)($srvLeakReport['findings'] ?? [])) === $srvBaselineFindings
        && $srvLeakManualOk
        && !str_contains($srvLeakHtml, 'super-secret-pass-12345')
        && !str_contains($srvLeakJson, 'super-secret-pass-12345')
        && !str_contains((string)$srvLeakState['error'], 'super-secret-pass-12345'),
    'error=' . (string)$srvLeakState['error']
);

// Валидный server.json: 9 проверок, ручной чек-лист и «Не проверялось».
$srvValidDir = $root . '/server-valid-out';
$srvValid = $srvReportFor($srvFacts, [
    'html' => $srvValidDir . '/report.html',
    'json' => $srvValidDir . '/findings.json',
    'csv_dir' => $srvValidDir . '/tasks',
    'registry_csv' => $srvValidDir . '/registry.csv',
    'registry_md' => $srvValidDir . '/registry.md',
]);
$srvValidState = elv_report_server_load($serverSnap);
$srvValidById = $srvById($srvValid);
$srvServerIds = array_values(array_filter(
    array_keys($srvValidById),
    static fn (string $id): bool => str_starts_with($id, 'server.')
));
smoke_check(
    'сервер: валидный server.json — 9 проверок «Инфраструктура» с реальными статусами',
    $srvValidState['valid'] === true
        && $srvServerIds === [
            'server.file', 'server.php_limits', 'server.mysql_status', 'server.mysql_replica',
            'server.files_ownership', 'server.cron_schedule', 'server.cron_log', 'server.ssh', 'server.backups',
        ]
        && (int)($srvValid['summary']['checks'] ?? 0) === $srvBaselineChecks + 9
        && ($srvValidById['server.file']['status'] ?? '') === 'pass'
        && ($srvValidById['server.php_limits']['status'] ?? '') === 'pass'
        && ($srvValidById['server.mysql_status']['status'] ?? '') === 'pass'
        && ($srvValidById['server.mysql_replica']['status'] ?? '') === 'not_applicable'
        && ($srvValidById['server.files_ownership']['status'] ?? '') === 'pass'
        && ($srvValidById['server.cron_schedule']['status'] ?? '') === 'pass'
        && ($srvValidById['server.cron_log']['status'] ?? '') === 'pass'
        && ($srvValidById['server.ssh']['status'] ?? '') === 'not_applicable'
        && ($srvValidById['server.backups']['status'] ?? '') === 'warning'
        && ($srvValidById['server.file']['group'] ?? '') === 'Инфраструктура',
    implode(', ', array_map(
        static fn (string $id): string => $id . '=' . ($srvValidById[$id]['status'] ?? '?'),
        $srvServerIds
    ))
);
$srvValidManual = [];
foreach ((array)($srvValid['manual']['items'] ?? []) as $mi) {
    $srvValidManual[(string)$mi['id']] = $mi;
}
$srvValidNotChecked = [];
foreach ((array)($srvValid['checks'] ?? []) as $check) {
    if (str_starts_with((string)$check['id'], 'not_checked.')) {
        $srvValidNotChecked[(string)$check['id']] = (string)$check['status'];
    }
}
smoke_check(
    'сервер: «Не проверялось» — server/db/backup по фактам, integrations/load остаются not_checked',
    $srvValidNotChecked === [
        'not_checked.server' => 'pass',
        'not_checked.db' => 'pass',
        'not_checked.backup' => 'warning',
        'not_checked.integrations' => 'not_checked',
        'not_checked.load' => 'not_checked',
    ],
    json_encode($srvValidNotChecked, JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'сервер: ручной чек-лист обновлён по фактам, остальные пункты не тронуты',
    count((array)($srvValid['manual']['items'] ?? [])) === 18
        && ($srvValidManual['ssh']['status'] ?? '') === 'not_applicable'
        && ($srvValidManual['php-fpm']['status'] ?? '') === 'pass'
        && ($srvValidManual['mysql']['status'] ?? '') === 'pass'
        && ($srvValidManual['backup']['status'] ?? '') === 'warning'
        && ($srvValidManual['perms']['status'] ?? '') === 'pass'
        && ($srvValidManual['cron']['status'] ?? '') === 'pass'
        && ($srvValidManual['update']['status'] ?? '') === 'manual'
        && ($srvValidManual['pdn']['status'] ?? '') === 'manual',
    json_encode(array_map(
        static fn (array $mi): string => $mi['id'] . '=' . $mi['status'],
        (array)($srvValid['manual']['items'] ?? [])
    ), JSON_UNESCAPED_UNICODE)
);
smoke_check(
    'сервер: находка по бэкапам добавляется, оценка снижается на 5',
    count((array)($srvValid['findings'] ?? [])) === $srvBaselineFindings + 1
        && (int)($srvValid['summary']['score'] ?? 0) === $srvBaselineScore - 5,
    'findings ' . count((array)($srvValid['findings'] ?? [])) . ' vs ' . $srvBaselineFindings
        . ', score ' . (int)($srvValid['summary']['score'] ?? 0) . ' vs ' . $srvBaselineScore
);

$srvValidHtml = (string)@file_get_contents($srvValidDir . '/report.html');
$srvManualSection = preg_match('/<section id="manual">.*?<\/section>/s', $srvValidHtml, $srvManualM)
    ? $srvManualM[0]
    : '';
smoke_check(
    'сервер: HTML — статусы ручного чек-листа и сводка с реальными статусами',
    $srvManualSection !== ''
        && str_contains($srvManualSection, '<td class="st na" aria-label="Статус пункта: не применимо">не применимо</td>')
        && str_contains($srvManualSection, '<td class="st fail" aria-label="Статус пункта: внимание">внимание</td>')
        && str_contains($srvManualSection, '<td class="st ok" aria-label="Статус пункта: норма">норма</td>')
        && !str_contains($srvManualSection, 'st notchk')
        && str_contains($srvManualSection, 'вручную — 10')
        && str_contains($srvManualSection, 'не применимо — 3')
        && str_contains($srvManualSection, 'внимание — 1'),
    'длина секции ' . strlen($srvManualSection)
);
$srvSummaryCsv = (string)@file_get_contents($srvValidDir . '/tasks/summary.csv');
$srvManualCsv = (string)@file_get_contents($srvValidDir . '/tasks/manual.csv');
smoke_check(
    'сервер: CSV — ручные статусы в manual.csv и счётчики в summary.csv',
    str_contains($srvSummaryCsv, "\r\nmanual_total;18\r\n")
        && str_contains($srvSummaryCsv, "\r\nmanual_manual;10\r\n")
        && str_contains($srvSummaryCsv, "\r\nmanual_pass;4\r\n")
        && str_contains($srvSummaryCsv, "\r\nmanual_warning;1\r\n")
        && str_contains($srvSummaryCsv, "\r\nmanual_not_applicable;3\r\n")
        && str_contains($srvSummaryCsv, "\r\nmanual_not_checked;0\r\n")
        && str_contains($srvManualCsv, 'not_applicable')
        && str_contains($srvManualCsv, 'warning')
        && !str_contains($srvManualCsv, ';not_checked;'),
    'summary=' . strlen($srvSummaryCsv) . ', manual=' . strlen($srvManualCsv)
);
$srvRegRows = elv_report_registry_rows($srvValid);
$srvRegSum = elv_report_registry_summary($srvRegRows);
$srvRegManual = [];
foreach ($srvRegRows as $row) {
    if (($row['section'] ?? '') === 'manual') {
        $srvRegManual[(string)$row['id']] = $row;
    }
}
$srvRegCsv = (string)@file_get_contents($srvValidDir . '/registry.csv');
$srvRegMd = (string)@file_get_contents($srvValidDir . '/registry.md');
smoke_check(
    'сервер: реестр — подписи статусов, счётчики и summary в Markdown',
    ($srvRegManual['ssh']['status_label'] ?? '') === 'не применимо'
        && ($srvRegManual['backup']['status_label'] ?? '') === 'внимание'
        && ($srvRegManual['update']['status_label'] ?? '') === 'вручную'
        && $srvRegSum['manual'] === 18
        && $srvRegSum['manual_items'] === 10
        && $srvRegSum['not_checked'] === 0
        && $srvRegSum['pass'] === 4
        && $srvRegSum['warning'] === 1
        && $srvRegSum['not_applicable'] === 3
        && str_contains($srvRegMd, 'Ручных пунктов: 18 — вручную 10, нужен доступ к серверу 0, в норме 4, внимание 1, не применимо 3.')
        && str_contains($srvRegCsv, 'не применимо')
        && str_contains($srvRegCsv, 'внимание'),
    json_encode([
        'manual' => $srvRegSum['manual'], 'manual_items' => $srvRegSum['manual_items'],
        'not_checked' => $srvRegSum['not_checked'], 'pass' => $srvRegSum['pass'],
        'warning' => $srvRegSum['warning'], 'not_applicable' => $srvRegSum['not_applicable'],
    ], JSON_UNESCAPED_UNICODE)
);

// Бэкапы: свежий без подтверждения восстановления — info/manual, не pass.
$srvFresh = $srvFacts;
$srvFresh['backups']['fresh'] = true;
$srvFresh['backups']['latest_age_days'] = 1.5;
$srvFresh['backups']['items'] = [[
    'path' => '/var/backups', 'exists' => true, 'type' => 'dir', 'files' => 3,
    'latest_age_days' => 1.5, 'fresh' => true,
]];
$srvFreshReport = $srvReportFor($srvFresh, ['no_html' => true]);
$srvFreshById = $srvById($srvFreshReport);
$srvFreshManual = [];
foreach ((array)($srvFreshReport['manual']['items'] ?? []) as $mi) {
    $srvFreshManual[(string)$mi['id']] = $mi;
}
$srvFreshFinding = false;
foreach ((array)($srvFreshReport['findings'] ?? []) as $finding) {
    if (($finding['title'] ?? '') === 'Свежих резервных копий не найдено') {
        $srvFreshFinding = true;
    }
}
smoke_check(
    'сервер: свежий бэкап без проверки восстановления — info/manual, не pass и без находки',
    ($srvFreshById['server.backups']['status'] ?? '') === 'info'
        && ($srvFreshById['server.backups']['ok'] ?? true) === false
        && str_contains((string)($srvFreshById['server.backups']['value'] ?? ''), 'восстановление не подтверждено')
        && ($srvFreshManual['backup']['status'] ?? '') === 'manual'
        && !$srvFreshFinding,
    'server=' . (string)($srvFreshById['server.backups']['status'] ?? '')
        . ', manual=' . (string)($srvFreshManual['backup']['status'] ?? '')
);
$srvVerifiedFacts = $srvFresh;
$srvVerifiedFacts['backups']['restore_verified'] = true;
$srvVerifiedFacts['backups']['restore_verified_at'] = '2026-12-17';
$srvVerifiedReport = $srvReportFor($srvVerifiedFacts, ['no_html' => true]);
$srvVerifiedById = $srvById($srvVerifiedReport);
$srvVerifiedManual = [];
foreach ((array)($srvVerifiedReport['manual']['items'] ?? []) as $mi) {
    $srvVerifiedManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: свежий бэкап + подтверждённое восстановление — pass',
    ($srvVerifiedById['server.backups']['status'] ?? '') === 'pass'
        && ($srvVerifiedManual['backup']['status'] ?? '') === 'pass',
    'server=' . (string)($srvVerifiedById['server.backups']['status'] ?? '')
        . ', manual=' . (string)($srvVerifiedManual['backup']['status'] ?? '')
);
$srvNoBackupPaths = $srvFacts;
$srvNoBackupPaths['backups']['checked_paths'] = [];
$srvNoBackupPaths['backups']['items'] = [];
$srvNoBackupReport = $srvReportFor($srvNoBackupPaths, ['no_html' => true]);
$srvNoBackupById = $srvById($srvNoBackupReport);
smoke_check(
    'сервер: без --backup-path — no_data, а не pass',
    ($srvNoBackupById['server.backups']['status'] ?? '') === 'no_data'
        && str_contains((string)($srvNoBackupById['server.backups']['value'] ?? ''), 'пути бэкапов не переданы'),
    (string)($srvNoBackupById['server.backups']['status'] ?? '')
);

// PHP: плохие лимиты, только CLI, веб без лимитов.
$srvBadPhp = $srvFacts;
$srvBadPhp['php']['web']['limits']['memory_limit'] = '128M';
$srvBadPhp['php']['web']['limits']['max_execution_time'] = '0';
$srvBadPhp['php']['web']['limits']['post_max_size'] = '16M';
$srvBadPhpReport = $srvReportFor($srvBadPhp, ['no_html' => true]);
$srvBadPhpById = $srvById($srvBadPhpReport);
$srvBadPhpManual = [];
foreach ((array)($srvBadPhpReport['manual']['items'] ?? []) as $mi) {
    $srvBadPhpManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: плохие лимиты PHP — warning в проверке и ручном пункте',
    ($srvBadPhpById['server.php_limits']['status'] ?? '') === 'warning'
        && str_contains((string)($srvBadPhpById['server.php_limits']['value'] ?? ''), 'memory_limit=128M')
        && ($srvBadPhpManual['php-fpm']['status'] ?? '') === 'warning'
        && str_contains((string)($srvBadPhpManual['php-fpm']['why'] ?? ''), 'memory_limit=128M'),
    'server=' . (string)($srvBadPhpById['server.php_limits']['status'] ?? '')
        . ', manual=' . (string)($srvBadPhpManual['php-fpm']['status'] ?? '')
);
$srvCliFacts = $srvFacts;
$srvCliFacts['php']['web'] = null;
$srvCliFacts['php']['web_error'] = '--web-php не передан';
$srvCliReport = $srvReportFor($srvCliFacts, ['no_html' => true]);
$srvCliById = $srvById($srvCliReport);
$srvCliManual = [];
foreach ((array)($srvCliReport['manual']['items'] ?? []) as $mi) {
    $srvCliManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: без --web-php — лимиты CLI как info, ручной пункт просит --web-php',
    ($srvCliById['server.php_limits']['status'] ?? '') === 'info'
        && str_contains((string)($srvCliById['server.php_limits']['value'] ?? ''), 'веб-лимиты не переданы')
        && ($srvCliManual['php-fpm']['status'] ?? '') === 'info'
        && str_contains((string)($srvCliManual['php-fpm']['why'] ?? ''), '--web-php'),
    'server=' . (string)($srvCliById['server.php_limits']['status'] ?? '')
        . ', manual=' . (string)($srvCliManual['php-fpm']['status'] ?? '')
);
$srvNoLimitsFacts = $srvFacts;
$srvNoLimitsFacts['php']['web']['limits'] = [];
$srvNoLimitsReport = $srvReportFor($srvNoLimitsFacts, ['no_html' => true]);
$srvNoLimitsById = $srvById($srvNoLimitsReport);
$srvNoLimitsManual = [];
foreach ((array)($srvNoLimitsReport['manual']['items'] ?? []) as $mi) {
    $srvNoLimitsManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: веб-процесс без лимитов — no_data в проверке, warning в ручном пункте',
    ($srvNoLimitsById['server.php_limits']['status'] ?? '') === 'no_data'
        && str_contains((string)($srvNoLimitsById['server.php_limits']['value'] ?? ''), 'не содержит лимитов')
        && ($srvNoLimitsManual['php-fpm']['status'] ?? '') === 'warning'
        && str_contains((string)($srvNoLimitsManual['php-fpm']['why'] ?? ''), 'лимиты PHP не переданы'),
    'server=' . (string)($srvNoLimitsById['server.php_limits']['status'] ?? '')
        . ', manual=' . (string)($srvNoLimitsManual['php-fpm']['status'] ?? '')
);

// MySQL: нет доступа, реплика остановлена; текст «using password: YES» не секрет.
$srvDbDown = $srvFacts;
$srvDbDown['mysql']['status']['ok'] = false;
$srvDbDown['mysql']['status']['error'] = "Access denied for user '***'@'localhost' (using password: YES)";
$srvDbDown['mysql']['replica']['ok'] = false;
$srvDbDown['mysql']['replica']['error'] = 'Access denied (using password: YES)';
$srvDbDownReport = $srvReportFor($srvDbDown, ['no_html' => true]);
$srvDbDownState = elv_report_server_load($serverSnap);
$srvDbDownById = $srvById($srvDbDownReport);
$srvDbDownManual = [];
foreach ((array)($srvDbDownReport['manual']['items'] ?? []) as $mi) {
    $srvDbDownManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: MySQL недоступен — no_data с причиной, ручной пункт warning, секрета нет',
    $srvDbDownState['valid'] === true
        && ($srvDbDownById['server.mysql_status']['status'] ?? '') === 'no_data'
        && str_contains((string)($srvDbDownById['server.mysql_status']['value'] ?? ''), 'using password: YES')
        && ($srvDbDownById['server.mysql_replica']['status'] ?? '') === 'no_data'
        && ($srvDbDownManual['mysql']['status'] ?? '') === 'warning',
    'valid=' . var_export($srvDbDownState['valid'], true) . ', error=' . (string)$srvDbDownState['error']
);
$srvReplica = $srvFacts;
$srvReplica['mysql']['replica'] = [
    'ok' => true, 'error' => '', 'configured' => true, 'rows' => 1,
    'lag_seconds' => 45, 'io_running' => 'yes', 'sql_running' => 'no',
];
$srvReplicaReport = $srvReportFor($srvReplica, ['no_html' => true]);
$srvReplicaById = $srvById($srvReplicaReport);
$srvReplicaManual = [];
foreach ((array)($srvReplicaReport['manual']['items'] ?? []) as $mi) {
    $srvReplicaManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: остановленная реплика MySQL — critical в проверке, warning в ручном пункте',
    ($srvReplicaById['server.mysql_replica']['status'] ?? '') === 'critical'
        && ($srvReplicaManual['mysql']['status'] ?? '') === 'warning'
        && str_contains((string)($srvReplicaManual['mysql']['why'] ?? ''), 'репликация остановлена'),
    'server=' . (string)($srvReplicaById['server.mysql_replica']['status'] ?? '')
        . ', manual=' . (string)($srvReplicaManual['mysql']['status'] ?? '')
);

// Права, cron, SSH.
$srvPerms = $srvFacts;
$srvPerms['files']['umask'] = '0002';
$srvPerms['files']['paths'][0]['world_writable'] = true;
$srvPerms['files']['paths'][0]['mode'] = '0777';
$srvPermsReport = $srvReportFor($srvPerms, ['no_html' => true]);
$srvPermsById = $srvById($srvPermsReport);
$srvPermsManual = [];
foreach ((array)($srvPermsReport['manual']['items'] ?? []) as $mi) {
    $srvPermsManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: world-writable и umask 0002 — warning в проверке и ручном пункте',
    ($srvPermsById['server.files_ownership']['status'] ?? '') === 'warning'
        && str_contains((string)($srvPermsById['server.files_ownership']['value'] ?? ''), 'world-writable: 1')
        && ($srvPermsManual['perms']['status'] ?? '') === 'warning'
        && str_contains((string)($srvPermsManual['perms']['why'] ?? ''), 'world-writable'),
    'server=' . (string)($srvPermsById['server.files_ownership']['status'] ?? '')
        . ', manual=' . (string)($srvPermsManual['perms']['status'] ?? '')
);
$srvCronMissing = $srvFacts;
$srvCronMissing['cron']['logs'] = [[
    'path' => 'db/logs/cron.log', 'exists' => false, 'size_bytes' => null,
    'age_minutes' => null, 'age_days' => null,
]];
$srvCronMissingReport = $srvReportFor($srvCronMissing, ['no_html' => true]);
$srvCronMissingById = $srvById($srvCronMissingReport);
$srvCronMissingManual = [];
foreach ((array)($srvCronMissingReport['manual']['items'] ?? []) as $mi) {
    $srvCronMissingManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: журнал cron не найден — warning в проверке и ручном пункте',
    ($srvCronMissingById['server.cron_schedule']['status'] ?? '') === 'pass'
        && ($srvCronMissingById['server.cron_log']['status'] ?? '') === 'warning'
        && str_contains((string)($srvCronMissingById['server.cron_log']['value'] ?? ''), 'журнал не найден')
        && ($srvCronMissingManual['cron']['status'] ?? '') === 'warning'
        && str_contains((string)($srvCronMissingManual['cron']['why'] ?? ''), 'журнал выполнения не найден'),
    'log=' . (string)($srvCronMissingById['server.cron_log']['status'] ?? '')
        . ', manual=' . (string)($srvCronMissingManual['cron']['status'] ?? '')
);
$srvNoCron = $srvFacts;
$srvNoCron['cron']['crontab'] = ['available' => true, 'entries' => []];
$srvNoCron['cron']['periodic'] = ['available' => true, 'path' => '/etc/cron.d', 'files' => [], 'entries' => []];
$srvNoCronReport = $srvReportFor($srvNoCron, ['no_html' => true]);
$srvNoCronById = $srvById($srvNoCronReport);
$srvNoCronManual = [];
foreach ((array)($srvNoCronReport['manual']['items'] ?? []) as $mi) {
    $srvNoCronManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: задач cron нет — warning в проверке и ручном пункте',
    ($srvNoCronById['server.cron_schedule']['status'] ?? '') === 'warning'
        && ($srvNoCronManual['cron']['status'] ?? '') === 'warning'
        && str_contains((string)($srvNoCronManual['cron']['why'] ?? ''), 'задачи cron не найдены'),
    'schedule=' . (string)($srvNoCronById['server.cron_schedule']['status'] ?? '')
        . ', manual=' . (string)($srvNoCronManual['cron']['status'] ?? '')
);
$srvCronUnavailable = $srvFacts;
$srvCronUnavailable['cron']['crontab'] = ['available' => false, 'entries' => []];
$srvCronUnavailable['cron']['periodic'] = ['available' => false, 'path' => '/etc/cron.d', 'files' => [], 'entries' => []];
$srvCronUnavailableReport = $srvReportFor($srvCronUnavailable, ['no_html' => true]);
$srvCronUnavailableById = $srvById($srvCronUnavailableReport);
$srvCronUnavailableManual = [];
foreach ((array)($srvCronUnavailableReport['manual']['items'] ?? []) as $mi) {
    $srvCronUnavailableManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: cron недоступен — no_data в проверке, info в ручном пункте',
    ($srvCronUnavailableById['server.cron_schedule']['status'] ?? '') === 'no_data'
        && ($srvCronUnavailableManual['cron']['status'] ?? '') === 'info'
        && str_contains((string)($srvCronUnavailableManual['cron']['why'] ?? ''), 'расписание cron недоступно'),
    'schedule=' . (string)($srvCronUnavailableById['server.cron_schedule']['status'] ?? '')
        . ', manual=' . (string)($srvCronUnavailableManual['cron']['status'] ?? '')
);
$srvSshWarn = $srvFacts;
$srvSshWarn['ssh'] = [
    'config' => true, 'password_authentication' => 'yes', 'permit_root_login' => 'yes',
    'pub_keys' => 0, 'authorized_keys_present' => false, 'host_keys' => 2,
];
$srvSshWarnReport = $srvReportFor($srvSshWarn, ['no_html' => true]);
$srvSshWarnById = $srvById($srvSshWarnReport);
$srvSshWarnManual = [];
foreach ((array)($srvSshWarnReport['manual']['items'] ?? []) as $mi) {
    $srvSshWarnManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: SSH с паролем и root — warning в проверке и ручном пункте',
    ($srvSshWarnById['server.ssh']['status'] ?? '') === 'warning'
        && ($srvSshWarnManual['ssh']['status'] ?? '') === 'warning'
        && str_contains((string)($srvSshWarnManual['ssh']['why'] ?? ''), 'PasswordAuthentication=yes'),
    'server=' . (string)($srvSshWarnById['server.ssh']['status'] ?? '')
        . ', manual=' . (string)($srvSshWarnManual['ssh']['status'] ?? '')
);
$srvSshGood = $srvFacts;
$srvSshGood['ssh'] = [
    'config' => true, 'password_authentication' => 'no', 'permit_root_login' => 'no',
    'pub_keys' => 1, 'authorized_keys_present' => true, 'host_keys' => 2,
];
$srvSshGoodReport = $srvReportFor($srvSshGood, ['no_html' => true]);
$srvSshGoodById = $srvById($srvSshGoodReport);
$srvSshGoodManual = [];
foreach ((array)($srvSshGoodReport['manual']['items'] ?? []) as $mi) {
    $srvSshGoodManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: SSH только по ключам — pass в проверке и ручном пункте',
    ($srvSshGoodById['server.ssh']['status'] ?? '') === 'pass'
        && ($srvSshGoodManual['ssh']['status'] ?? '') === 'pass',
    'server=' . (string)($srvSshGoodById['server.ssh']['status'] ?? '')
        . ', manual=' . (string)($srvSshGoodManual['ssh']['status'] ?? '')
);

// Ручной чек-лист напрямую: статусы из фактов and подписи статусов.
$srvDirectManual = [];
foreach (elv_report_manual_checklist($srvFacts, $runtimeBase) as $mi) {
    $srvDirectManual[(string)$mi['id']] = $mi;
}
smoke_check(
    'сервер: elv_report_manual_checklist($server) обновляет инфраструктурные пункты',
    ($srvDirectManual['ssh']['status'] ?? '') === 'not_applicable'
        && ($srvDirectManual['php-fpm']['status'] ?? '') === 'pass'
        && ($srvDirectManual['mysql']['status'] ?? '') === 'pass'
        && ($srvDirectManual['backup']['status'] ?? '') === 'warning'
        && ($srvDirectManual['perms']['status'] ?? '') === 'pass'
        && ($srvDirectManual['cron']['status'] ?? '') === 'pass'
        && elv_report_manual_status_label('manual') === 'вручную'
        && elv_report_manual_status_label('warning') === 'внимание'
        && elv_report_manual_status_label('not_checked') === 'не проверялось'
        && elv_report_manual_status_class('manual') === 'skip'
        && elv_report_manual_status_class('warning') === 'fail'
        && elv_report_manual_status_class('not_applicable') === 'na',
    json_encode(array_map(
        static fn (array $mi): string => $mi['id'] . '=' . $mi['status'],
        array_values($srvDirectManual)
    ), JSON_UNESCAPED_UNICODE)
);

// 21. Ручной чек-лист «Безопасность и данные»: автоматика по проверкам отчёта.
$manualMapOf = static function (array $report): array {
    $map = [];
    foreach ((array)($report['manual']['items'] ?? []) as $item) {
        if (is_array($item)) {
            $map[(string)($item['id'] ?? '')] = $item;
        }
    }
    return $map;
};
$manualStatusesOf = static function (array $items, array $ids): array {
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = (string)($items[$id]['status'] ?? '');
    }
    return $out;
};
$secIds = ['admins', 'tls', 'surface', 'pdn'];
$secManualNoFacts = $manualStatusesOf($manualMapOf(['manual' => ['items' => elv_report_manual_checklist()]]), $secIds);
smoke_check(
    'безопасность: без проверок admins/tls/surface/pdn остаются manual',
    elv_report_manual_security_updates(null) === []
        && elv_report_manual_security_updates([]) === []
        && elv_report_manual_security_updates([['foo' => 'bar']]) === []
        && $secManualNoFacts === [
            'admins' => 'manual',
            'tls' => 'manual',
            'surface' => 'manual',
            'pdn' => 'manual',
        ]
        && count(elv_report_manual_checklist()) === 18,
    json_encode($secManualNoFacts, JSON_UNESCAPED_UNICODE)
);

$secSnap = $root . '/security-snapshot';
smoke_copy_tree($checksSnap, $secSnap);
$secWrite = static function (array $runtime, ?array $external) use ($secSnap): void {
    file_put_contents(
        $secSnap . '/data/runtime.json',
        json_encode($runtime, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
    $extPath = $secSnap . '/data/external.json';
    if ($external === null) {
        if (is_file($extPath)) {
            unlink($extPath);
        }
    } else {
        file_put_contents(
            $extPath,
            json_encode($external, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }
};
$secRuntimeClean = [
    'robots' => ['present' => true, 'blocks_all' => false, 'closes_admin' => true, 'sitemap' => []],
    'sitemap' => ['files_total' => 0, 'seo' => ['sitemap' => 0]],
    'htaccess' => [
        'root' => ['present' => true, 'rewrite_rules' => 1, 'no_indexes' => true, 'limit_request_body' => true],
        'upload' => ['present' => true, 'php_disabled' => true, 'bytes' => 100],
        'bitrix' => ['present' => true],
    ],
    'upload' => ['present' => true, 'scanned' => 1, 'count' => 0, 'php' => [], 'truncated' => false],
    'security' => [
        'checks' => [
            ['key' => 'otp_allow_recovery_codes', 'label' => 'Резервные коды 2FA разрешены', 'value' => 'Y', 'ok' => true],
            ['key' => 'otp_enabled', 'label' => 'Двухфакторная авторизация включена', 'value' => 'Y', 'ok' => true],
            ['key' => 'otp_mandatory_using', 'label' => '2FA обязательна для админов', 'value' => 'Y', 'ok' => true],
        ],
        'admin_policy_level' => 'high',
        'admin_group_policy' => ['PASSWORD_LENGTH' => 12],
        'counts' => [
            'users_with_2fa' => 2,
            'groups_with_policy' => 1,
            'antivirus_findings' => 0,
            'sitecheck_results' => 1,
        ],
    ],
    'db' => [
        'admins' => [
            'available' => true,
            'admins' => 1,
            'never_logged_in' => [],
            'stale' => [],
            'stale_days' => 180,
        ],
    ],
];
$secRuntimeWarn = $secRuntimeClean;
$secRuntimeWarn['security']['checks'] = [
    ['key' => 'otp_allow_recovery_codes', 'label' => 'Резервные коды 2FA разрешены', 'value' => 'N', 'ok' => false],
    ['key' => 'otp_enabled', 'label' => 'Двухфакторная авторизация включена', 'value' => 'N', 'ok' => false],
    ['key' => 'otp_mandatory_using', 'label' => '2FA обязательна для админов', 'value' => 'N', 'ok' => false],
];
unset($secRuntimeWarn['security']['admin_group_policy']);
$secRuntimeWarn['security']['admin_policy_level'] = 'low';
$secRuntimeWarn['security']['counts'] = [
    'users_with_2fa' => 0,
    'groups_with_policy' => 0,
    'antivirus_findings' => 0,
    'sitecheck_results' => 1,
];
$secRuntimeWarn['db']['admins'] = [
    'available' => true,
    'admins' => 1,
    'never_logged_in' => [1],
    'stale' => [],
    'stale_days' => 180,
];

$secWrite($secRuntimeWarn, $httpFacts);
$secStandManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
$secStandStatuses = $manualStatusesOf($secStandManual, $secIds);
smoke_check(
    'безопасность: HTTP-стенд — admins=warning, tls=not_applicable, surface=pass, pdn=manual',
    $secStandStatuses === [
        'admins' => 'warning',
        'tls' => 'not_applicable',
        'surface' => 'pass',
        'pdn' => 'manual',
    ]
        && str_contains((string)($secStandManual['admins']['why'] ?? ''), 'Двухфакторная авторизация включена')
        && str_contains((string)($secStandManual['admins']['why'] ?? ''), 'вручную')
        && str_contains((string)($secStandManual['tls']['why'] ?? ''), 'HTTP')
        && str_contains((string)($secStandManual['surface']['why'] ?? ''), 'открытых нет')
        && str_contains((string)($secStandManual['pdn']['why'] ?? ''), 'юридическая'),
    json_encode($secStandStatuses, JSON_UNESCAPED_UNICODE)
);

$secWrite($secRuntimeClean, $goodFacts);
$secCleanManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
$secCleanStatuses = $manualStatusesOf($secCleanManual, $secIds);
smoke_check(
    'безопасность: HTTPS всё в норме — tls=pass, surface=pass, admins=info (не pass), pdn=manual',
    $secCleanStatuses === [
        'admins' => 'info',
        'tls' => 'pass',
        'surface' => 'pass',
        'pdn' => 'manual',
    ]
        && ($secCleanManual['admins']['status'] ?? '') !== 'pass'
        && str_contains((string)($secCleanManual['admins']['why'] ?? ''), 'вручную'),
    json_encode($secCleanStatuses, JSON_UNESCAPED_UNICODE)
);

$secWrite($secRuntimeClean, $cspOnlyFacts);
$secSoftManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
smoke_check(
    'безопасность: HTTPS с мягкими заголовками — tls=info, не pass',
    ($secSoftManual['tls']['status'] ?? '') === 'info'
        && str_contains((string)($secSoftManual['tls']['why'] ?? ''), 'неполные'),
    (string)($secSoftManual['tls']['status'] ?? '') . ' / ' . (string)($secSoftManual['tls']['why'] ?? '')
);

$secWrite($secRuntimeClean, $badFacts);
$secBadManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
$secBadStatuses = $manualStatusesOf($secBadManual, ['admins', 'tls', 'surface']);
smoke_check(
    'безопасность: HTTPS с ошибками — tls=warning, surface=critical (открытый .git)',
    $secBadStatuses === [
        'admins' => 'info',
        'tls' => 'warning',
        'surface' => 'critical',
    ]
        && str_contains((string)($secBadManual['surface']['why'] ?? ''), '/.git/HEAD'),
    json_encode($secBadStatuses, JSON_UNESCAPED_UNICODE)
);

$httpBadHeaders = $httpFacts;
$httpBadHeaders['headers']['missing'] = ['X-Content-Type-Options'];
$secWrite($secRuntimeClean, $httpBadHeaders);
$secHttpBadManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
smoke_check(
    'безопасность: HTTP с плохими заголовками — tls=warning, не not_applicable',
    ($secHttpBadManual['tls']['status'] ?? '') === 'warning'
        && str_contains((string)($secHttpBadManual['tls']['why'] ?? ''), 'заголовки'),
    (string)($secHttpBadManual['tls']['status'] ?? '') . ' / ' . (string)($secHttpBadManual['tls']['why'] ?? '')
);

$secRuntimeNoSec = $secRuntimeClean;
unset($secRuntimeNoSec['security']);
$secWrite($secRuntimeNoSec, $goodFacts);
$secNoSecManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
$secRuntimeNoSurface = $secRuntimeClean;
unset($secRuntimeNoSurface['upload']);
$secWrite($secRuntimeNoSurface, $goodFacts);
$secNoSurfaceManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
$secWrite($secRuntimeClean, $softFacts);
$secSoftPathsManual = $manualMapOf(elv_report_generate($secSnap, null, ['no_html' => true]));
smoke_check(
    'безопасность: неполные данные — admins/surface остаются manual (security, upload.php_files, http.paths no_data)',
    ($secNoSecManual['admins']['status'] ?? '') === 'manual'
        && ($secNoSecManual['tls']['status'] ?? '') === 'pass'
        && ($secNoSurfaceManual['surface']['status'] ?? '') === 'manual'
        && ($secNoSurfaceManual['admins']['status'] ?? '') === 'info'
        && ($secSoftPathsManual['surface']['status'] ?? '') === 'manual'
        && ($secSoftPathsManual['pdn']['status'] ?? '') === 'manual',
    json_encode([
        'no_security' => $secNoSecManual['admins']['status'] ?? '',
        'no_upload' => $secNoSurfaceManual['surface']['status'] ?? '',
        'soft_paths' => $secSoftPathsManual['surface']['status'] ?? '',
    ], JSON_UNESCAPED_UNICODE)
);

// 22. Ручной чек-лист «Ядро и код» / «Интеграции»: безопасная частичная автоматика.
$coreIds = ['update', 'scenarios', 'mail', 'links', 'load', '1c', 'payments', 'services', 'pdn'];
$coreManualNoFacts = $manualStatusesOf(
    $manualMapOf(['manual' => ['items' => elv_report_manual_checklist()]]),
    $coreIds
);
$coreNoFactsOk = true;
foreach ($coreIds as $cid) {
    if (($coreManualNoFacts[$cid] ?? '') !== 'manual') {
        $coreNoFactsOk = false;
    }
}
smoke_check(
    'ядро/интеграции: без проверок пункты остаются manual',
    $coreNoFactsOk
        && elv_report_manual_core_updates(null) === []
        && elv_report_manual_core_updates([]) === []
        && elv_report_manual_core_updates([['foo' => 'bar']]) === [],
    json_encode($coreManualNoFacts, JSON_UNESCAPED_UNICODE)
);

$coreEvidenceBad = [
    ['id' => 'core.age', 'label' => 'Ядро обновлялось за последние полгода', 'value' => '26.100.0 от 2025-01-01: 400 дн.', 'status' => 'warning'],
    ['id' => 'db.event_queue', 'label' => 'Очередь событий не зависла', 'value' => 'зависло 2 из 4, всего 12', 'status' => 'warning'],
    ['id' => 'http.ttfb', 'label' => 'Сервер отвечает быстро', 'value' => 'медиана ожидания 900 мс из 3 запросов', 'status' => 'warning'],
    ['id' => 'shop.modules', 'label' => 'Модули магазина установлены', 'value' => 'catalog 24.0.0, sale 24.0.0', 'status' => 'pass'],
    ['id' => 'shop.exchange_1c', 'label' => 'Обмен с 1С работает', 'value' => 'записей 10, последний 01.12.2026 (16 дн. назад)', 'status' => 'warning'],
    ['id' => 'shop.pay_systems', 'label' => 'Платёжные системы включены', 'value' => 'включено 0 из 3', 'status' => 'warning'],
    ['id' => 'shop.delivery', 'label' => 'Доставка настроена', 'value' => 'включено 1 из 2 (b_sale_delivery)', 'status' => 'pass'],
];
$coreBadUpdates = elv_report_manual_core_updates($coreEvidenceBad);
$coreBadUpdatesStatuses = array_map(static fn (array $u): string => $u['status'], $coreBadUpdates);
smoke_check(
    'ядро/интеграции: проблемы в проверках дают warning, pass не выдумывается',
    ($coreBadUpdates['update']['status'] ?? '') === 'warning'
        && ($coreBadUpdates['mail']['status'] ?? '') === 'warning'
        && ($coreBadUpdates['load']['status'] ?? '') === 'warning'
        && ($coreBadUpdates['1c']['status'] ?? '') === 'warning'
        && ($coreBadUpdates['payments']['status'] ?? '') === 'warning'
        && !in_array('pass', $coreBadUpdatesStatuses, true)
        && !isset($coreBadUpdates['scenarios'], $coreBadUpdates['links'], $coreBadUpdates['services'], $coreBadUpdates['pdn'])
        && str_contains((string)($coreBadUpdates['update']['why'] ?? ''), 'лицензия')
        && str_contains((string)($coreBadUpdates['mail']['why'] ?? ''), 'письмо')
        && str_contains((string)($coreBadUpdates['load']['why'] ?? ''), 'RPS')
        && str_contains((string)($coreBadUpdates['1c']['why'] ?? ''), 'вручную')
        && str_contains((string)($coreBadUpdates['payments']['why'] ?? ''), 'тестовая оплата'),
    json_encode($coreBadUpdatesStatuses, JSON_UNESCAPED_UNICODE)
);

$coreEvidenceClean = [
    ['id' => 'core.age', 'label' => 'Ядро обновлялось за последние полгода', 'value' => '26.1200.0 от 2026-10-28: 50 дн.', 'status' => 'pass'],
    ['id' => 'db.event_queue', 'label' => 'Очередь событий не зависла', 'value' => 'в ожидании 0 из 0', 'status' => 'pass'],
    ['id' => 'http.ttfb', 'label' => 'Сервер отвечает быстро', 'value' => 'медиана ожидания 200 мс из 3 запросов', 'status' => 'pass'],
    ['id' => 'shop.modules', 'label' => 'Модули магазина установлены', 'value' => 'catalog 24.0.0, sale 24.0.0', 'status' => 'pass'],
    ['id' => 'shop.exchange_1c', 'label' => 'Обмен с 1С работает', 'value' => 'записей 10, последний 16.12.2026 (1 дн. назад)', 'status' => 'pass'],
    ['id' => 'shop.pay_systems', 'label' => 'Платёжные системы включены', 'value' => 'включено 2 из 2', 'status' => 'pass'],
    ['id' => 'shop.delivery', 'label' => 'Доставка настроена', 'value' => 'включено 2 из 2 (b_sale_delivery)', 'status' => 'pass'],
];
$coreCleanUpdates = elv_report_manual_core_updates($coreEvidenceClean);
$coreCleanUpdatesStatuses = array_map(static fn (array $u): string => $u['status'], $coreCleanUpdates);
smoke_check(
    'ядро/интеграции: чистые частичные факты — info, не pass, с ручным остатком',
    array_keys($coreCleanUpdates) === ['update', 'mail', 'load', '1c', 'payments']
        && $coreCleanUpdatesStatuses === [
            'update' => 'info',
            'mail' => 'info',
            'load' => 'info',
            '1c' => 'info',
            'payments' => 'info',
        ]
        && !in_array('pass', $coreCleanUpdatesStatuses, true)
        && str_contains((string)($coreCleanUpdates['update']['why'] ?? ''), 'лицензия')
        && str_contains((string)($coreCleanUpdates['mail']['why'] ?? ''), 'только вручную')
        && str_contains((string)($coreCleanUpdates['load']['why'] ?? ''), 'Core Web Vitals')
        && str_contains((string)($coreCleanUpdates['1c']['why'] ?? ''), 'полноту')
        && str_contains((string)($coreCleanUpdates['payments']['why'] ?? ''), 'тестовая оплата'),
    json_encode($coreCleanUpdatesStatuses, JSON_UNESCAPED_UNICODE)
);

$coreEvidenceSoft = [
    ['id' => 'core.age', 'status' => 'no_data', 'value' => 'нет данных: SM_VERSION_DATE не определён'],
    ['id' => 'db.event_queue', 'status' => 'no_data', 'value' => 'нет данных: раздел db.event_queue отсутствует'],
    ['id' => 'http.ttfb', 'status' => 'no_data', 'value' => 'нет данных: внешний контур не снят'],
    ['id' => 'shop.modules', 'label' => 'Модули магазина установлены', 'value' => 'sale и catalog не установлены', 'status' => 'not_applicable', 'reason' => 'на сайте нет интернет-магазина'],
];
$coreSoftUpdates = elv_report_manual_core_updates($coreEvidenceSoft);
smoke_check(
    'ядро/интеграции: no_data остаётся manual, без магазина 1c/payments not_applicable',
    array_keys($coreSoftUpdates) === ['1c', 'payments']
        && ($coreSoftUpdates['1c']['status'] ?? '') === 'not_applicable'
        && ($coreSoftUpdates['payments']['status'] ?? '') === 'not_applicable'
        && str_contains((string)($coreSoftUpdates['1c']['why'] ?? ''), 'нет магазина')
        && str_contains((string)($coreSoftUpdates['payments']['why'] ?? ''), 'нет магазина'),
    json_encode($coreSoftUpdates, JSON_UNESCAPED_UNICODE)
);

$coreEvidencePartial = [
    ['id' => 'shop.modules', 'label' => 'Модули магазина установлены', 'value' => 'sale 24.0.0', 'status' => 'pass'],
    ['id' => 'shop.pay_systems', 'label' => 'Платёжные системы включены', 'value' => 'включено 0 из 2', 'status' => 'warning'],
];
$corePartialUpdates = elv_report_manual_core_updates($coreEvidencePartial);
$corePartialClean = elv_report_manual_core_updates([
    ['id' => 'shop.modules', 'label' => 'Модули магазина установлены', 'value' => 'sale 24.0.0', 'status' => 'pass'],
    ['id' => 'shop.pay_systems', 'label' => 'Платёжные системы включены', 'value' => 'включено 2 из 2', 'status' => 'pass'],
]);
smoke_check(
    'интеграции: частичные данные — проблема видна, неполный чистый набор остаётся manual',
    ($corePartialUpdates['payments']['status'] ?? '') === 'warning'
        && str_contains((string)($corePartialUpdates['payments']['why'] ?? ''), 'без данных: доставки')
        && str_contains((string)($corePartialUpdates['payments']['why'] ?? ''), 'вручную')
        && !isset($corePartialUpdates['1c'])
        && $corePartialClean === [],
    json_encode($corePartialUpdates, JSON_UNESCAPED_UNICODE)
);

$coreSnap = $root . '/core-snapshot';
smoke_copy_tree($checksSnap, $coreSnap);
$coreWrite = static function (array $runtime, array $external) use ($coreSnap): void {
    file_put_contents(
        $coreSnap . '/data/runtime.json',
        json_encode($runtime, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
    file_put_contents(
        $coreSnap . '/data/external.json',
        json_encode($external, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
};
$coreRuntimeClean = $runtimeBase + [
    'core' => ['version' => '26.1200.0', 'date' => '2026-10-28', 'age_days' => 50, 'source' => 'SM_VERSION_DATE'],
    'db' => [
        'event_queue' => [
            'present' => true, 'total' => 0, 'pending' => 0, 'stuck' => 0,
            'older_than_hours' => 24, 'oldest_pending' => null,
        ],
    ],
];
$coreWrite($coreRuntimeClean, $goodFacts);
$coreCleanReport = elv_report_generate($coreSnap, null, ['no_html' => true]);
$coreCleanReportManual = $manualMapOf($coreCleanReport);
$coreCleanReportStatuses = $manualStatusesOf($coreCleanReportManual, $coreIds);
smoke_check(
    'ядро/интеграции: отчёт с чистыми фактами — info/not_applicable, остальное manual',
    $coreCleanReportStatuses === [
        'update' => 'info',
        'scenarios' => 'manual',
        'mail' => 'info',
        'links' => 'manual',
        'load' => 'info',
        '1c' => 'not_applicable',
        'payments' => 'not_applicable',
        'services' => 'manual',
        'pdn' => 'manual',
    ]
        && !in_array('pass', $coreCleanReportStatuses, true)
        && str_contains((string)($coreCleanReportManual['update']['why'] ?? ''), 'лицензия')
        && str_contains((string)($coreCleanReportManual['load']['why'] ?? ''), 'RPS'),
    json_encode($coreCleanReportStatuses, JSON_UNESCAPED_UNICODE)
);

$coreRuntimeBad = $runtimeBase + [
    'core' => ['version' => '26.1.0', 'date' => '2025-01-01', 'age_days' => 400, 'source' => 'SM_VERSION_DATE'],
    'db' => [
        'event_queue' => [
            'present' => true, 'total' => 12, 'pending' => 4, 'stuck' => 2,
            'older_than_hours' => 24, 'oldest_pending' => '2026-12-10 03:00:00',
        ],
    ],
];
$coreWrite($coreRuntimeBad, $badFacts);
$coreBadReport = elv_report_generate($coreSnap, null, ['no_html' => true]);
$coreBadReportManual = $manualMapOf($coreBadReport);
$coreBadReportStatuses = $manualStatusesOf($coreBadReportManual, ['update', 'mail', 'load', '1c', 'payments']);
smoke_check(
    'ядро/интеграции: отчёт с проблемами — update/mail/load warning, без магазина not_applicable',
    $coreBadReportStatuses === [
        'update' => 'warning',
        'mail' => 'warning',
        'load' => 'warning',
        '1c' => 'not_applicable',
        'payments' => 'not_applicable',
    ]
        && str_contains((string)($coreBadReportManual['update']['why'] ?? ''), '400 дн.')
        && str_contains((string)($coreBadReportManual['mail']['why'] ?? ''), 'зависло 2')
        && str_contains((string)($coreBadReportManual['load']['why'] ?? ''), 'TTFB'),
    json_encode($coreBadReportStatuses, JSON_UNESCAPED_UNICODE)
);

// 23. Закрытие пунктов 3–15 бэклога 0.8.8.
// 23.0. Пункт 3: http_code = 0 — no_data без находки, --insecure только явным флагом.
$zeroFacts = $badFacts;
$zeroFacts['redirect'] = [
    'attempted' => true, 'http_status' => 0, 'location' => null,
    'https_ok' => false, 'error' => 'timeout',
];
$zeroFacts['headers'] = [
    'attempted' => true, 'status' => 0, 'values' => [], 'missing' => [], 'error' => 'timeout',
];
$zeroFacts['paths'] = [
    'checked' => 2,
    'items' => [
        ['path' => '/.git/HEAD', 'type' => 'vcs', 'status' => 0, 'bytes' => 0, 'verdict' => 'unknown', 'error' => 'timeout'],
        ['path' => '/.env', 'type' => 'secret', 'status' => 0, 'bytes' => 0, 'verdict' => 'unknown', 'error' => 'timeout'],
    ],
    'exposed' => [],
    'baseline' => ['path' => '/probe/', 'status' => 0, 'bytes' => 0, 'error' => 'timeout'],
    'inconclusive' => false,
];
$zeroById = [];
foreach (elv_external_checks($zeroFacts) as $zeroCheck) {
    $zeroById[(string)$zeroCheck['id']] = $zeroCheck;
}
$zeroStatusesOk = true;
foreach (['http.redirect', 'http.headers', 'http.paths'] as $zeroId) {
    $zeroCheck = $zeroById[$zeroId] ?? [];
    if (($zeroCheck['status'] ?? '') !== 'no_data'
        || ($zeroCheck['ok'] ?? true) !== false
        || !array_key_exists('finding', $zeroCheck)
        || $zeroCheck['finding'] !== null) {
        $zeroStatusesOk = false;
    }
}
$extSource3 = (string)file_get_contents(__DIR__ . '/../check-external.php');
smoke_check(
    'п.3 внешний слой: код 0 — no_data без находки, не «чисто»; --insecure только явным флагом',
    $zeroStatusesOk
        && str_contains((string)($zeroById['http.redirect']['reason'] ?? ''), 'запрос вернул код 0')
        && str_contains((string)($zeroById['http.headers']['reason'] ?? ''), 'главная страница не ответила: код 0')
        && str_contains((string)($zeroById['http.paths']['reason'] ?? ''), 'код 0 у 2 из 2 служебных путей')
        && str_contains($extSource3, '--insecure')
        && str_contains($extSource3, '$insecure = true;')
        && str_contains($extSource3, '\'insecure\' => $insecure')
        && str_contains($extSource3, 'CURLOPT_SSL_VERIFYPEER => !$insecure')
        && str_contains($extSource3, '\'verify_peer\' => !$insecure')
        && str_contains($extSource3, 'самоподписанным'),
    json_encode(array_map(
        static fn(array $z): string => (string)($z['status'] ?? '') . '/' . (is_array($z['finding'] ?? null) ? 'finding' : 'null'),
        $zeroById
    ), JSON_UNESCAPED_UNICODE)
);

// 23.1. Пункт 4: строгая проверка заглушек в сканере секретов.
$secretDir15 = $root . '/secret-scan-strict';
@mkdir($secretDir15, 0777, true);
file_put_contents(
    $secretDir15 . '/config.php',
    "<?php\n\$password = 'Test-Prod2026!';\n\$auth_token = 'secret_9fA3kQ7mNp2';\n"
);
$secretStrict = elv_snapshot_scan_secrets($secretDir15);
$secretLines = array_map(static fn(array $f): int => (int)($f['line'] ?? 0), $secretStrict);
$placeholderDir4 = $root . '/secret-scan-placeholders';
@mkdir($placeholderDir4, 0777, true);
file_put_contents(
    $placeholderDir4 . '/config.php',
    "<?php\n\$a = 'your_api_key_here';\n\$b = 'xxxxxxxxxxxx';\n\$c = 'placeholder_here';\n"
        . "\$d = 'mock_auth_token_here';\n\$e = 'changeme';\n"
);
smoke_check(
    'п.4 сканер секретов: Test-Prod2026! и secret_9fA3kQ… — две находки, заглушки пропущены',
    count($secretStrict) === 2
        && $secretLines === [2, 3]
        && ($secretStrict[0]['rule'] ?? '') === 'generic-assignment'
        && ($secretStrict[1]['rule'] ?? '') === 'generic-assignment'
        && elv_snapshot_scan_secrets($placeholderDir4) === [],
    json_encode($secretStrict, JSON_UNESCAPED_UNICODE)
);

// 23.2. Пункт 5: легенда info — штраф −1, формула оценки та же.
$legend5 = elv_report_render_legend();
smoke_check(
    'п.5 легенда: info — штраф −1, не «без штрафа»; формула оценки явная',
    str_contains($legend5, 'замечание, штраф −1')
        && !str_contains($legend5, 'без штрафа')
        && str_contains($polishHtml, '100 − 15×критично − 5×внимание − 1×к сведению')
);

// 23.3. Пункт 6: граница «1–2 ч» в elv_report_effort_class().
smoke_check(
    'п.6 трудозатраты: 1–2 ч — mid, 10–12 ч — big, 0,5 ч — quick',
    elv_report_effort_class('1 ч')[0] === 'mid'
        && elv_report_effort_class('2 ч')[0] === 'mid'
        && elv_report_effort_class('≈1–2 ч')[0] === 'mid'
        && elv_report_effort_class('10 ч')[0] === 'big'
        && elv_report_effort_class('12 ч')[0] === 'big'
        && elv_report_effort_class('≈12 ч администратора')[0] === 'big'
        && elv_report_effort_class('0,5 ч')[0] === 'quick'
);

// 23.4. Пункт 7: check-server.php не принимает пароль БД в argv.
$srvPassOut7 = $root . '/server-out/bad-pass.json';
$srvPass7 = elv_server_main([
    'check-server.php',
    '--docroot=' . $srvSite,
    '--out=' . $srvPassOut7,
    '--db-password=SmokeSecret123',
]);
$srvHelp7 = elv_snapshot_run([PHP_BINARY, '-d', 'short_open_tag=1', __DIR__ . '/../check-server.php', '--help']);
$srvSource7 = (string)file_get_contents(__DIR__ . '/../check-server.php');
$srvHelpOut7 = (string)($srvHelp7['stdout'] ?? '');
smoke_check(
    'п.7 сервер: --db-password отклоняется (код 2), справка про ELV_SERVER_DB_PASSWORD и include',
    $srvPass7 === 2
        && !is_file($srvPassOut7)
        && (int)($srvHelp7['code'] ?? -1) === 0
        && str_contains($srvHelpOut7, 'ELV_SERVER_DB_PASSWORD')
        && str_contains($srvHelpOut7, '--db-settings=')
        && str_contains($srvHelpOut7, 'include')
        && !str_contains($srvHelpOut7, '--db-password')
        && str_contains($srvSource7, 'Пароль БД в аргументах не принимается')
        && str_contains($srvSource7, 'include'),
    'код ' . $srvPass7 . ', help ' . (int)($srvHelp7['code'] ?? -1)
);

// 23.5. Пункт 8: единая версия инструментов в отчёте, manifest.json, findings.json, CHANGELOG.
$changelog8 = (string)file_get_contents(dirname(__DIR__, 3) . '/CHANGELOG.md');
$changelogTop8 = preg_match('/^## \[([^\]]+)\]/m', $changelog8, $changelogM8) === 1 ? $changelogM8[1] : '';
$reportSource8 = (string)file_get_contents(__DIR__ . '/../make-report.php');
smoke_check(
    'п.8 версия инструментов: 0.8.8 в отчёте, findings.json, manifest.json, подвале и CHANGELOG',
    ELV_TOOLS_VERSION === '0.8.8'
        && ($manifest['tools_version'] ?? '') === ELV_TOOLS_VERSION
        && ($findings['tools_version'] ?? '') === ELV_TOOLS_VERSION
        && ($polishReport['tools_version'] ?? '') === ELV_TOOLS_VERSION
        && str_contains($polishHtml, 'Версия инструментов: 0.8.8')
        && str_contains($polishHtml, '<a href="#top">Наверх</a>')
        && str_contains($exportHtml12, 'Версия инструментов: 0.8.8')
        && str_contains($exportHtml12, '<a href="#top">Наверх</a>')
        && str_contains($reportSource8, "const ELV_TOOLS_VERSION = '0.8.8';")
        && $changelogTop8 === '0.8.8',
    $changelogTop8 . ' / ' . ELV_TOOLS_VERSION
);

// 23.6. Пункт 9: tests/baseline.json — эталонные счётчики и подписи.
$baselinePath9 = __DIR__ . '/baseline.json';
$baseline9 = is_file($baselinePath9)
    ? json_decode((string)file_get_contents($baselinePath9), true)
    : null;
smoke_check(
    'п.9 baseline.json: формат, версия, счётчики smoke/отчёта и подписи',
    is_array($baseline9)
        && ($baseline9['format'] ?? '') === 'elv-bitrix-baseline/1'
        && ($baseline9['tools_version'] ?? '') === ELV_TOOLS_VERSION
        && (int)($baseline9['smoke_checks'] ?? 0) > 0
        && (int)($baseline9['report']['checks'] ?? 0) === 87
        && (int)($baseline9['report']['score'] ?? 0) === 48
        && (int)($baseline9['report']['findings'] ?? 0) === 16
        && ($baseline9['labels']['legend_info'] ?? '') === 'замечание, штраф −1'
        && ($baseline9['labels']['formula'] ?? '') === '100 − 15×критично − 5×внимание − 1×к сведению'
        && ($baseline9['labels']['hero_note'] ?? '') === 'Оценка по найденному, не рейтинг сайта.'
        && ($baseline9['labels']['privacy_warning'] ?? '') === 'приватность: передача снимка (код, DDL, настройки) в ИИ-сервисы требует согласия заказчика'
        && str_contains($legend5, (string)($baseline9['labels']['legend_info'] ?? ''))
        && str_contains($polishHtml, (string)($baseline9['labels']['formula'] ?? ''))
        && str_contains($polishHtml, (string)($baseline9['labels']['hero_note'] ?? ''))
        && in_array((string)($baseline9['labels']['privacy_warning'] ?? ''), (array)($manifest['warnings'] ?? []), true),
    is_array($baseline9) ? json_encode($baseline9['report'] ?? [], JSON_UNESCAPED_UNICODE) : 'нет файла'
);

// 23.7. Пункт 10: пропуск блока Lighthouse без эталонного снимка не валит smoke.
$smokeSource10 = (string)file_get_contents(__FILE__);
smoke_check(
    'п.10 smoke: без эталонного снимка блок Lighthouse пропускается, код выхода 0',
    str_contains($smokeSource10, 'if (is_dir($lhRefSource)) {')
        && str_contains($smokeSource10, 'нет каталога snapshot-2026-12-15/bitrix-snapshot')
        && str_contains($smokeSource10, '(пропущено: ')
        && str_contains($smokeSource10, 'exit($fail === 0 ? 0 : 1)')
        && ($skipped === 0 || $skipped === 1),
    'пропущено: ' . $skipped
);

// 23.8. Пункт 11: heartbeat, shutdown-handler и stale-прогоны.
$runsRoot11 = $root . '/audit-runs';
$run11 = $runsRoot11 . '/2026-12-18_10-00-00';
@mkdir($run11, 0777, true);
file_put_contents($run11 . '/meta.json', json_encode([
    'state' => 'running',
    'started' => '2026-12-18T10:00:00+00:00',
], JSON_UNESCAPED_UNICODE));
$touch11 = elv_audit_meta_touch($run11);
$heartbeat11 = elv_audit_heartbeat_tick($run11, true);
$fatal11 = elv_audit_record_fatal($run11, [
    'type' => E_ERROR, 'message' => 'boom', 'file' => 'x.php', 'line' => 7,
]);
$fatalAgain11 = elv_audit_record_fatal($run11, [
    'type' => E_ERROR, 'message' => 'again', 'file' => 'x.php', 'line' => 8,
]);
$meta11 = json_decode((string)file_get_contents($run11 . '/meta.json'), true);
$runWarn11 = $runsRoot11 . '/2026-12-18_10-05-00';
@mkdir($runWarn11, 0777, true);
file_put_contents($runWarn11 . '/meta.json', json_encode(['state' => 'running'], JSON_UNESCAPED_UNICODE));
$warnResult11 = elv_audit_record_fatal($runWarn11, [
    'type' => E_WARNING, 'message' => 'warn', 'file' => 'x.php', 'line' => 2,
]);
$warnMeta11 = json_decode((string)file_get_contents($runWarn11 . '/meta.json'), true);
$runOld11 = $runsRoot11 . '/2026-12-18_09-00-00';
@mkdir($runOld11, 0777, true);
file_put_contents($runOld11 . '/meta.json', json_encode([
    'state' => 'running',
    'heartbeat' => date('c', time() - 2000),
], JSON_UNESCAPED_UNICODE));
$runsByName11 = [];
foreach (elv_audit_runs($runsRoot11) as $runRow11) {
    $runsByName11[(string)$runRow11['name']] = $runRow11;
}
$auditSource11 = (string)file_get_contents(__DIR__ . '/../elv-audit.php');
smoke_check(
    'п.11 прогон: heartbeat и shutdown-handler переводят running в failed/stale',
    $touch11 && $heartbeat11 && $fatal11 && !$fatalAgain11 && !$warnResult11
        && ($meta11['state'] ?? '') === 'failed'
        && (int)($meta11['code'] ?? 0) === 500
        && ($meta11['error_type'] ?? '') === 'fatal'
        && ($meta11['error'] ?? '') === 'boom'
        && ($meta11['error_file'] ?? '') === 'x.php'
        && (int)($meta11['error_line'] ?? 0) === 7
        && !empty($meta11['heartbeat'])
        && ($warnMeta11['state'] ?? '') === 'running'
        && ($runsByName11['2026-12-18_09-00-00']['state'] ?? '') === 'stale'
        && str_contains($auditSource11, 'register_shutdown_function')
        && str_contains($auditSource11, 'ELV_AUDIT_MEMORY_LIMIT'),
    json_encode([
        'meta' => $meta11['state'] ?? '',
        'warn' => $warnMeta11['state'] ?? '',
        'old' => $runsByName11['2026-12-18_09-00-00']['state'] ?? '',
    ], JSON_UNESCAPED_UNICODE)
);

// 23.9. Пункт 12: hero и резюме для печати; три числа и сопоставимость сравнения.
$sum12 = $polishReport['summary'];
$cov12 = is_array($sum12['coverage'] ?? null) ? $sum12['coverage'] : [];
$heroTotal12 = (int)($cov12['total'] ?? $sum12['checks']);
$heroChecked12 = (int)($cov12['checked'] ?? 0);
$heroApplicable12 = (int)($sum12['applicable'] ?? max(0, $heroTotal12 - (int)($cov12['not_applicable'] ?? 0)));
$heroPassed12 = (int)($sum12['passed'] ?? $sum12['checks_ok']);
smoke_check(
    'п.12 отчёт: hero — пройдено из применимых, покрытие из всех, топ-3 и оговорка',
    str_contains($polishHtml, '<section class="hero" id="hero">')
        && str_contains($polishHtml, 'Пройдено ' . $heroPassed12 . ' из ' . $heroApplicable12 . ' применимых')
        && str_contains($polishHtml, 'Покрытие ' . $heroChecked12 . ' из ' . $heroTotal12)
        && str_contains($polishHtml, 'Оценка по найденному, не рейтинг сайта.')
        && ($polishReport['findings'] === [] || str_contains($polishHtml, 'class="hero-top3"'))
        && str_contains($polishHtml, '<section id="exec-summary" class="exec-summary">')
        && str_contains($polishHtml, 'Версия инструментов: ' . ELV_TOOLS_VERSION)
        && str_contains($polishHtml, '.exec-summary{break-after:page}'),
    'пройдено ' . $heroPassed12 . ' из ' . $heroApplicable12 . ', покрытие ' . $heroChecked12 . ' из ' . $heroTotal12
);
$cmpBeforeThree12 = $cmp['three']['before'] ?? [];
$cmpAfterThree12 = $cmp['three']['after'] ?? [];
smoke_check(
    'п.12 сравнение: три числа до/после, целая дельта и несопоставимость при смене проверок',
    is_array($cmpBeforeThree12) && is_array($cmpAfterThree12)
        && ($cmpBeforeThree12['score'] ?? null) === 40
        && ($cmpBeforeThree12['passed'] ?? null) === 5
        && ($cmpBeforeThree12['applicable'] ?? null) === 10
        && ($cmpBeforeThree12['coverage_checked'] ?? null) === 9
        && ($cmpBeforeThree12['coverage_total'] ?? null) === 10
        && ($cmpAfterThree12['passed'] ?? null) === 6
        && ($cmpAfterThree12['applicable'] ?? null) === 11
        && ($cmpAfterThree12['coverage_checked'] ?? null) === 10
        && ($cmpAfterThree12['coverage_total'] ?? null) === 11
        && ($cmp['before']['three'] ?? null) === $cmpBeforeThree12
        && ($cmp['after']['three'] ?? null) === $cmpAfterThree12
        && is_int($cmp['delta']['score'] ?? null)
        && ($cmp['delta']['score'] ?? null) === 15
        && ($cmp['comparability']['comparable'] ?? true) === false
        && ($cmp['comparability']['label'] ?? '') === 'набор проверок изменился — дельта не сопоставима'
        && str_contains($cmpHtml, 'class="warn"')
        && str_contains($cmpHtml, 'набор проверок изменился — дельта не сопоставима')
        && str_contains($cmpHtml, 'До: пройдено 5 из 10 применимых, покрытие 9 из 10')
        && str_contains($cmpHtml, 'После: пройдено 6 из 11 применимых, покрытие 10 из 11'),
    json_encode([$cmpBeforeThree12, $cmpAfterThree12], JSON_UNESCAPED_UNICODE)
);
$selfHtml12 = elv_compare_render_html($self);
smoke_check(
    'п.12 сравнение: без изменений набора проверок дельта сопоставима',
    ($self['comparability']['comparable'] ?? false) === true
        && ($self['comparability']['label'] ?? '') === 'набор проверок не изменился'
        && str_contains($selfHtml12, 'набор проверок не изменился')
        && !str_contains($selfHtml12, 'class="warn"')
);

// 23.10. Пункт 13: ручной чек-лист в редакторе, фильтры, массовое действие, CSV.
$editor13IdsOk = str_contains($editor14, 'id="manual-tbl"')
    && str_contains($editor14, 'id="filter-domain"')
    && str_contains($editor14, 'id="filter-severity"')
    && str_contains($editor14, 'id="filter-effort"')
    && str_contains($editor14, 'id="filter-status"')
    && str_contains($editor14, 'id="sort-by"')
    && str_contains($editor14, 'id="bulk-status"')
    && str_contains($editor14, 'id="bulk-apply"')
    && str_contains($editor14, 'id="progress"')
    && str_contains($editor14, 'id="copy-link"')
    && str_contains($editor14, 'id="export-csv"')
    && str_contains($editor14, "downloadFile('editor-statuses.csv'")
    && str_contains($editor14, 'location.href')
    && str_contains($editor14, 'manual: manualState')
    && str_contains($editor14, 'DATA.manualStatuses')
    && str_contains($editor14, 'function allowedManualStatus')
    && str_contains($editor14, 'function effectiveManualStatus')
    && str_contains($editor14, "'Заполнено '")
    && str_contains($editor14, "setAttribute('data-manual-row'")
    && str_contains($editor14, "setAttribute('data-manual-id'")
    && str_contains($editor14, "lines.join('\\r\\n')")
    && str_contains($editor14, "'\\uFEFF'");
$editorManual13 = is_array($editorData14['manual'] ?? null) ? $editorData14['manual'] : [];
$manualReportItems13 = is_array($polishReport['manual']['items'] ?? null) ? $polishReport['manual']['items'] : [];
$manualData13Ok = $editorManual13 !== [] && count($editorManual13) === count($manualReportItems13);
foreach ($editorManual13 as $manualRow13) {
    if (!is_array($manualRow13)
        || (string)($manualRow13['id'] ?? '') === ''
        || (string)($manualRow13['layer'] ?? '') === ''
        || (string)($manualRow13['layerLabel'] ?? '') === ''
        || (string)($manualRow13['item'] ?? '') === ''
        || (string)($manualRow13['where'] ?? '') === ''
        || (string)($manualRow13['expect'] ?? '') === ''
        || (string)($manualRow13['why'] ?? '') === ''
        || (string)($manualRow13['status'] ?? '') === '') {
        $manualData13Ok = false;
    }
}
smoke_check(
    'п.13 редактор: ручной чек-лист, фильтры, сортировка, массовое действие, прогресс и CSV',
    $editor13IdsOk && $manualData13Ok
        && ($editorData14['manualStatuses'] ?? null) === elv_report_manual_status_labels()
        && ($editorData14['manualStatusKeys'] ?? null) === elv_report_manual_statuses()
        && ($editorData14['manualStatuses']['manual'] ?? '') === 'вручную'
        && ($editorData14['manualStatuses']['not_checked'] ?? '') === 'не проверялось'
        && ($editorData14['statuses'] ?? null) === $statusMap10,
    'ручных пунктов ' . count($editorManual13)
);
$manualId13 = (string)($editorManual13[0]['id'] ?? '');
$manualOverrideHtml13 = $manualId13 !== ''
    ? elv_report_render_html($polishReport, [$manualId13 => 'pass'])
    : '';
smoke_check(
    'п.13 ручной чек-лист: статус из --statuses доходит до report.html',
    $manualId13 !== ''
        && str_contains($manualOverrideHtml13, 'aria-label="Статус пункта: норма">норма</td>')
        && elv_report_render_html($polishReport, $statusMap10) !== ''
);

// 23.11. Пункт 14: визуальный слой, печать, доступность, порядок доменов.
$thTags14 = [];
$thCount14 = preg_match_all('/<th\b[^>]*>/', $polishHtml, $thTags14);
$thScoped14 = 0;
foreach ($thTags14[0] ?? [] as $thTag14) {
    if (str_contains($thTag14, 'scope="col"')) {
        $thScoped14++;
    }
}
$domainPenalty14 = static function (array $row14): int {
    $penalty14 = 0;
    foreach (ELV_REPORT_PENALTY as $sev14 => $weight14) {
        $penalty14 += (int)($row14[$sev14] ?? 0) * (int)$weight14;
    }
    return $penalty14;
};
$domainRows14 = is_array($polishReport['domains'] ?? null) ? $polishReport['domains'] : [];
$domainSorted14 = $domainRows14 !== [];
$prevPenalty14 = PHP_INT_MAX;
$prevLabel14 = '';
foreach ($domainRows14 as $row14) {
    $penalty14 = $domainPenalty14($row14);
    if ($penalty14 > $prevPenalty14) {
        $domainSorted14 = false;
    } elseif ($penalty14 === $prevPenalty14 && strcmp((string)$row14['label'], $prevLabel14) < 0) {
        $domainSorted14 = false;
    }
    $prevPenalty14 = $penalty14;
    $prevLabel14 = (string)$row14['label'];
}
$domPos14 = strpos($polishHtml, '<h3>По доменам</h3>');
$domTable14 = '';
if ($domPos14 !== false) {
    $domEnd14 = strpos($polishHtml, '</table>', $domPos14);
    if ($domEnd14 !== false) {
        $domTable14 = substr($polishHtml, $domPos14, $domEnd14 - $domPos14);
    }
}
$domainHtmlOrder14 = $domTable14 !== '';
$prevPos14 = -1;
foreach ($domainRows14 as $row14) {
    $pos14 = strpos($domTable14, elv_report_h((string)$row14['label']), $prevPos14 + 1);
    if ($pos14 === false) {
        $domainHtmlOrder14 = false;
        break;
    }
    $prevPos14 = $pos14;
}
smoke_check(
    'п.14 отчёт: плавная прокрутка, hover/:target, мобильный и печатный CSS, доступность таблиц',
    str_contains($polishHtml, 'scroll-behavior:smooth')
        && str_contains($polishHtml, 'prefers-reduced-motion:reduce')
        && str_contains($polishHtml, ':hover')
        && str_contains($polishHtml, ':target')
        && str_contains($polishHtml, 'id="top"')
        && str_contains($polishHtml, 'class="to-top"')
        && str_contains($polishHtml, '@media (max-width:720px)')
        && str_contains($polishHtml, 'font-variant-numeric:tabular-nums')
        && str_contains($polishHtml, 'td.st.nodata{')
        && str_contains($polishHtml, 'td.st.notchk{')
        && str_contains($polishHtml, 'repeating-linear-gradient(135deg,#f3f6fa')
        && str_contains($polishHtml, 'radial-gradient(#cbd5df')
        && str_contains($polishHtml, 'break-inside:avoid')
        && str_contains($polishHtml, '.full-report{break-inside:avoid}')
        && str_contains($polishHtml, 'details.group>*{display:block}')
        && str_contains($polishHtml, 'aria-label="Статус проверки:')
        && str_contains($polishHtml, 'aria-label="Статус пункта:')
        && $thCount14 > 0 && $thScoped14 === $thCount14,
    'th ' . $thScoped14 . ' из ' . $thCount14
);
smoke_check(
    'п.14 отчёт: домены отсортированы по штрафу (больше — раньше), в данных и HTML',
    $domainSorted14 && $domainHtmlOrder14,
    'доменов ' . count($domainRows14)
);

// 23.12. Пункт 15: согласие заказчика на передачу снимка в ИИ-сервисы.
$auditSource15 = (string)file_get_contents(__DIR__ . '/../elv-audit.php');
$snapSource15 = (string)file_get_contents(__DIR__ . '/../make-snapshot.php');
smoke_check(
    'п.15 приватность: manifest.json, предупреждение сборщика и веб-форма требуют согласия на ИИ',
    is_array($manifest['privacy'] ?? null)
        && ($manifest['privacy']['ai_transfer_requires_consent'] ?? false) === true
        && str_contains((string)($manifest['privacy']['note'] ?? ''), 'ИИ')
        && str_contains((string)($manifest['privacy']['note'] ?? ''), 'согласия')
        && in_array('приватность: передача снимка (код, DDL, настройки) в ИИ-сервисы требует согласия заказчика', (array)($manifest['warnings'] ?? []), true)
        && str_contains($auditSource15, 'Приватность:')
        && str_contains($auditSource15, 'Передавать его во внешние ИИ-сервисы можно только с согласия заказчика')
        && str_contains($snapSource15, 'приватность: передача снимка (код, DDL, настройки) в ИИ-сервисы требует согласия заказчика')
        && str_contains($snapSource15, "'ai_transfer_requires_consent' => true"),
    'privacy=' . var_export($manifest['privacy']['ai_transfer_requires_consent'] ?? null, true)
);

smoke_rm($root);

echo PHP_EOL . ($fail === 0 ? 'Все проверки прошли: ' . $total : 'Провалов: ' . $fail . ' из ' . $total)
    . ($skipped > 0 ? ' (пропущено: ' . $skipped . ')' : '') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
