<?php

declare(strict_types=1);

/**
 * Компактный снимок проекта текстом для AI-чата: test/ai-chat/compact.
 *
 *   php scripts/make-compact-snapshot.php
 *
 * Полный снимок (`make-test-snapshot.php`) — 10 файлов и 1,6 МБ. Этот скрипт
 * собирает те же исходники в четыре тематических файла, чтобы они влезали в
 * чат с лимитом вложений. `01-context.txt` пишется руками и не перезаписывается:
 * это проза о проекте, состоянии и ограничениях.
 *
 * Код выхода: 0 — собрано, 1 — нет файла из состава или нет 01-context,
 * 2 — нет git.
 */

$root = dirname(__DIR__);
$outDir = $root . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'ai-chat' . DIRECTORY_SEPARATOR . 'compact';

/**
 * Запускает команду без оболочки: кириллица в пути не зависит от кодовой
 * страницы консоли.
 *
 * @param list<string> $command
 */
function compact_run(array $command, string $cwd): ?string
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return null;
    }
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        fwrite(STDERR, 'Команда не выполнилась: ' . implode(' ', $command) . PHP_EOL . trim($stderr) . PHP_EOL);
        return null;
    }

    return trim($stdout);
}

$commit = compact_run(['git', 'rev-parse', '--short', 'HEAD'], $root);
$date = compact_run(['git', 'log', '-1', '--format=%cd', '--date=format:%d.%m.%Y'], $root);
if ($commit === null || $commit === '' || $date === null || $date === '') {
    fwrite(STDERR, 'Нет git или репозиторий пуст: снимок не собран.' . PHP_EOL);
    exit(2);
}
$stamp = 'Срез: ' . $date . '. Коммит: `' . $commit . '`.';

$trackedRaw = compact_run(['git', '-c', 'core.quotepath=false', 'ls-files'], $root);
if ($trackedRaw === null) {
    fwrite(STDERR, 'Не удалось прочитать список файлов git.' . PHP_EOL);
    exit(2);
}
$tracked = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $trackedRaw)), static fn (string $line): bool => $line !== ''));

/** Читает файл проекта как UTF-8-текст с переводами строк LF. */
function compact_read(string $root, string $relative): string
{
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('Нет файла: ' . $relative);
    }

    return str_replace(["\r\n", "\r"], "\n", $raw);
}

$groups = [
    [
        'file' => '02-report.txt',
        'title' => 'Отчёт: сборка, реестр провайдеров и проверки всех доменов',
        'files' => [
            'tools/bitrix/make-report.php',
            'tools/bitrix/report/providers.php',
            'tools/bitrix/report/checks-security.php',
            'tools/bitrix/report/checks-indexing.php',
            'tools/bitrix/report/checks-files.php',
            'tools/bitrix/report/checks-code.php',
            'tools/bitrix/report/checks-settings-php.php',
            'tools/bitrix/report/checks-agents.php',
            'tools/bitrix/report/checks-events.php',
            'tools/bitrix/report/checks-cache.php',
            'tools/bitrix/report/checks-template.php',
            'tools/bitrix/report/checks-db.php',
            'tools/bitrix/report/checks-shop.php',
            'tools/bitrix/report/checks-snapshot.php',
            'tools/bitrix/report/checks-infrastructure.php',
            'tools/bitrix/report/checks-external.php',
            'tools/bitrix/report/checks-server.php',
            'tools/bitrix/report/checks-manual.php',
            'tools/bitrix/report/checks-lighthouse.php',
        ],
    ],
    [
        'file' => '03-snapshot-external.txt',
        'title' => 'Сбор снимка, метаданные, внешний контур и сервер',
        'files' => [
            'tools/bitrix/make-snapshot.php',
            'tools/bitrix/export-meta.php',
            'tools/bitrix/check-external.php',
            'tools/bitrix/check-server.php',
            'tools/bitrix/check-lighthouse.php',
        ],
    ],
    [
        'file' => '04-tests-gate.txt',
        'title' => 'Дымовой тест, гейт, зеркало и CI',
        'files' => [
            'tools/bitrix/tests/smoke.php',
            'tools/bitrix/tests/editor-browser.mjs',
            'scripts/gate.php',
            'scripts/mirror.php',
            '.github/workflows/gate.yml',
        ],
    ],
    [
        'file' => '05-docs-plans.txt',
        'title' => 'Документация инструментов, тест-план, бэклог и история',
        'files' => [
            'tools/bitrix/README.md',
            'docs/Тест-план.md',
            'Что доделать.txt',
            'CHANGELOG.md',
        ],
    ],
];

$missing = [];
foreach ($groups as $group) {
    foreach ($group['files'] as $file) {
        if (!is_file($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file))) {
            $missing[] = $file;
        }
    }
}
if ($missing !== []) {
    fwrite(STDERR, 'Нет файлов состава:' . PHP_EOL . '- ' . implode(PHP_EOL . '- ', $missing) . PHP_EOL);
    exit(1);
}

$contextFile = $outDir . DIRECTORY_SEPARATOR . '01-context.txt';
if (!is_file($contextFile)) {
    fwrite(STDERR, 'Нет 01-context.txt: сначала положите прозу контекста в ' . $outDir . PHP_EOL);
    exit(1);
}

if (!is_dir($outDir) && !@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
    fwrite(STDERR, 'Не удалось создать каталог: ' . $outDir . PHP_EOL);
    exit(1);
}

$count = static fn (string $prefix): int => count(array_filter(
    $tracked,
    static fn (string $file): bool => str_starts_with($file, $prefix)
));

$summary = implode("\n", [
    'Структура (`git ls-files`), снимки — сводкой:',
    '- `snapshot-p0` — ' . $count('snapshot-p0/') . ' файл(ов): снимки «до/после» P0 и их сравнения;',
    '- `snapshot-2026-12-15` — ' . $count('snapshot-2026-12-15/') . ' файл(ов): эталонный снимок стенда 04 ' .
        '(код, DDL, `runtime.json`, `report.html`, `report.pdf`, `registry.*`);',
    '- `tools` — ' . $count('tools/') . ' файл(ов): инструменты и дымовой тест;',
    '- `scripts` — ' . $count('scripts/') . ': гейт (`gate.php`, `gate.bat`), зеркало (`mirror.php`), снимки для AI-чата;',
    '- `docs` — ' . $count('docs/') . ': карта, правила, бриф, тест-план, грабли, архив;',
    '- `templates` — ' . $count('templates/') . ': чек-лист проверки;',
    '- корень — ' . count(array_filter($tracked, static fn (string $file): bool => !str_contains($file, '/'))) .
        ': вход, правила, бэклог, журнал, changelog, промты.',
    'Всего отслеживаемых файлов: ' . count($tracked) . '.',
]);

/** Пишет файл и печатает размер. */
function compact_write(string $path, string $content): void
{
    if (file_put_contents($path, $content) === false) {
        throw new RuntimeException('Не записался файл: ' . $path);
    }
    echo basename($path) . ': ' . number_format(strlen($content) / 1024, 1, ',', ' ') . ' КБ' . PHP_EOL;
}

foreach ($groups as $group) {
    $parts = [];
    foreach ($group['files'] as $file) {
        $parts[] = '===== FILE: ' . $file . ' =====' . "\n\n" . rtrim(compact_read($root, $file)) . "\n";
    }

    $header = ['# ' . $group['title'], '', $stamp, '', 'Состав (' . count($group['files']) . '):'];
    foreach ($group['files'] as $file) {
        $header[] = '- `' . $file . '`';
    }
    $header[] = '';
    if ($group['file'] === '05-docs-plans.txt') {
        $header[] = $summary;
        $header[] = '';
    }

    compact_write(
        $outDir . DIRECTORY_SEPARATOR . $group['file'],
        implode("\n", $header) . "\n" . implode("\n", $parts)
    );
}

$total = (int)filesize($contextFile);
foreach (array_column($groups, 'file') as $name) {
    $total += (int)filesize($outDir . DIRECTORY_SEPARATOR . $name);
}
echo PHP_EOL . 'Готово: 5 файлов (01-context + 4 тематических), всего '
    . number_format($total / 1024, 1, ',', ' ') . ' КБ.' . PHP_EOL;
echo 'Каталог: ' . $outDir . PHP_EOL;
