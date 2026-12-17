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
require_once __DIR__ . '/../make-snapshot.php';
require_once __DIR__ . '/../make-report.php';
require_once __DIR__ . '/../compare-reports.php';

$fail = 0;
$total = 0;

function smoke_check(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $total;
    $total++;
    if (!$ok) {
        $fail++;
    }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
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
    'infrastructure', 'external', 'manual',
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
        && str_contains($checksSection, '<td class="st nodata">нет данных</td>')
        && str_contains($checksSection, '<td class="st notchk">не проверялось</td>')
        && !str_contains($checksSection, 'st skip')
        && preg_match('/<td class="st ok">(?:нет данных|не проверялось)/u', $checksSection) === 0,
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
] as $toolFile) {
    $toolSource = (string)file_get_contents(__DIR__ . '/../' . $toolFile);
    if (!str_contains($toolSource, "PHP_SAPI !== 'cli'")
        || !str_contains($toolSource, 'http_response_code(404)')
    ) {
        $guardMissing[] = $toolFile;
    }
}
smoke_check(
    'инструменты: HTTP-запуск закрыт 404 во всех шести',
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
    str_contains($polishHtml, '<th>Проверено</th><th>В норме</th>')
        && substr_count($polishHtml, '<th>В норме</th>') === 1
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
$noDataChecks9[] = $mkNoDataCheck('security.checks', 'Безопасность');
$withNoData9 = $polishReport;
$withNoData9['checks'] = $noDataChecks9;
$withNoDataHtml9 = elv_report_render_html($withNoData9);
$fullReportBlock9 = preg_match('/<div class="full-report" id="full-report">.*?<\/div>/s', $withNoDataHtml9, $frM9)
    ? $frM9[0]
    : '';
smoke_check(
    'п.9 блок «Как получить полный отчёт»: 4 действия, 26 из 27, предупреждение',
    $fullReportBlock9 !== ''
        && substr_count($fullReportBlock9, '<li>') === 4
        && str_contains($fullReportBlock9, '<b>13</b> проверок')
        && str_contains($fullReportBlock9, '<b>8</b> проверок')
        && str_contains($fullReportBlock9, '<b>4</b> проверок')
        && str_contains($fullReportBlock9, '<b>1</b> проверок')
        && str_contains($fullReportBlock9, '<b>26 из 27</b> проверок «нет данных»')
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
        && str_contains($editor14, "a.download = 'statuses.json'")
        && str_contains($editor14, 'navigator.clipboard')
        && str_contains($editor14, "setAttribute('data-id'")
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

smoke_rm($root);

echo PHP_EOL . ($fail === 0 ? 'Все проверки прошли: ' . $total : 'Провалов: ' . $fail . ' из ' . $total) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
