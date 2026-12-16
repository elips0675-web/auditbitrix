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
    '--no-report',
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

// 3e. Отчёт: версия PHP веб-процесса и возраст ядра.
$procRuntime = $runtimeBase;
$procRuntime['php'] = ['sapi' => 'fpm-fcgi', 'version' => '8.3.36', 'version_id' => 80336, 'is_web' => true];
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
    && count($externalChecks) === 5
    && count(array_filter($externalChecks, static fn (array $c): bool => str_starts_with((string)$c['id'], 'http.'))) === 5;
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
    ['vcs', 200, "ref: refs/heads/main\n", 'exposed'],
    ['secret', 200, "APP_KEY=secret\n", 'exposed'],
    ['secret', 403, 'Forbidden', 'blocked'],
    ['php', 200, '<?php echo 1;', 'exposed'],
    ['php', 200, '', 'neutral'],
    ['dir', 200, '<h1>Index of /upload</h1>', 'listing'],
    ['dir', 403, '', 'blocked'],
];
foreach ($verdictCases as [$type, $status, $body, $expected]) {
    $verdict = elv_external_path_verdict(
        ['path' => '/probe', 'type' => $type],
        ['status' => $status, 'body' => $body, 'bytes' => strlen($body), 'headers' => []],
        $baseline404
    );
    smoke_check('внешний слой: ' . $type . ' ' . $status . ' → ' . $expected, $verdict === $expected, $verdict);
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
$goodPass = [];
foreach (elv_external_checks($goodFacts) as $check) {
    if (($check['ok'] ?? false) === true) {
        $goodPass[] = (string)$check['id'];
    }
}
smoke_check(
    'внешний слой: хорошие факты — пять pass',
    count($goodPass) === 5,
    'не pass: ' . implode(', ', array_diff(
        ['http.tls', 'http.redirect', 'http.headers', 'http.paths', 'http.ttfb'],
        $goodPass
    ))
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
smoke_check('внешний слой: без external.json — пять no_data', $noExternalNoData === 5, 'no_data=' . $noExternalNoData);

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
foreach (['http.tls', 'http.redirect', 'http.headers', 'http.paths', 'http.ttfb'] as $id) {
    if (($noExtById[$id]['status'] ?? '') === 'no_data') {
        $noExtNoData++;
    }
}
smoke_check(
    'отчёт http.*: без external.json — пять no_data',
    $noExtNoData === 5,
    'no_data=' . $noExtNoData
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

smoke_rm($root);

echo PHP_EOL . ($fail === 0 ? 'Все проверки прошли: ' . $total : 'Провалов: ' . $fail . ' из ' . $total) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
