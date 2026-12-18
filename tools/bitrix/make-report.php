<?php

declare(strict_types=1);

/**
 * make-report.php — отчёт по уже собранному снимку 1С-Битрикс.
 *
 * Читает только файлы снимка (ничего не подключает к Битриксу и не пишет в БД):
 *   manifest.json       что и сколько собрано;
 *   data/runtime.json   шаблон, опции, безопасность, robots, htaccess, .settings.php,
 *                       агенты, события;
 *   db_schema.sql       DDL (проверка на INSERT);
 *   code/               дерево кода (наличие шаблона).
 *
 * Пишет рядом два артефакта из одних и тех же находок:
 *   data/findings.json  машинно-читаемый разбор: проверки, находки, зависимости;
 *   report.html         самодостаточный отчёт для человека (инлайн-CSS, без CDN,
 *                       без JS, печатается в PDF из браузера).
 *
 * Ничего не исправляет: только находит, объясняет и предлагает шаг.
 *
 * Запуск отдельно:
 *   php make-report.php --snapshot=/path/to/bitrix-snapshot [--quiet]
 *   php make-report.php --snapshot=... --html=/tmp/report.html --json=/tmp/findings.json
 *
 * Из make-snapshot.php вызывается как elv_report_generate($payload, $manifest).
 */

const ELV_TOOLS_VERSION = '0.8.8';
const ELV_REPORT_FORMAT = 'elv-bitrix-findings/1';
const ELV_REPORT_PENALTY = ['critical' => 15, 'warning' => 5, 'info' => 1];
const ELV_REPORT_SEVERITY_LABEL = [
    'critical' => 'критично',
    'warning' => 'внимание',
    'info' => 'к сведению',
];

require_once __DIR__ . '/check-external.php';
require_once __DIR__ . '/report/providers.php';
require_once __DIR__ . '/report/checks-server.php';
require_once __DIR__ . '/report/checks-lighthouse.php';

function elv_report_usage(): void
{
    fwrite(STDOUT, <<<TXT
Отчёт по снимку сайта 1С-Битрикс: data/findings.json и report.html.

  php make-report.php --snapshot=/path/to/bitrix-snapshot [--quiet]

  --snapshot=  каталог bitrix-snapshot (где лежат manifest.json и data/runtime.json)
  --external=  файл фактов внешнего контура (по умолчанию <snapshot>/data/external.json)
  --html=      куда писать HTML (по умолчанию <snapshot>/report.html)
  --json=      куда писать JSON (по умолчанию <snapshot>/data/findings.json)
  --no-html    не собирать HTML, только JSON
  --quiet      не печатать итог
  --registry-csv=ФАЙЛ  реестр работ в CSV (Excel: BOM, разделитель «;», CRLF)
  --registry-md=ФАЙЛ   реестр работ в Markdown
  --statuses=JSON      статусы находок: JSON-карта id→open|fixed|accepted или путь к JSON-файлу
  --csv-dir=КАТАЛОГ   пакет из 6 CSV (summary, findings, checks, manual, deps, domains);
                       относительный путь считается от каталога report.html

Рядом с report.html отчёт пишет report.doc (HTML-копия для Word с BOM и MIME
Word.Document) и report-editor.html (правка статусов вне аудит-артефакта);
сам report.html остаётся без JS. В подвале report.html — ссылки на
существующие файлы (Word, PDF, JSON, пакет CSV, редактор статусов).

Отчёт не меняет проект: только читает файлы снимка и пишет артефакты.

TXT);
}

function elv_report_fail(string $message, int $code = 1): void
{
    fwrite(STDERR, 'ОШИБКА: ' . $message . "\n");
    exit($code);
}

function elv_report_read_json(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function elv_report_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Иконка, подпись и CSS-класс исхода проверки.
 *
 * Цвет — не единственный носитель смысла: иконка видна и при ч/б печати.
 * `no_data`, `not_checked` и `not_applicable` — не «норма», у каждого свой
 * класс и своя иконка.
 *
 * @return array<string,array{icon:string,label:string,class:string}>
 */
function elv_report_status_meta(): array
{
    return [
        'pass' => ['icon' => '✓', 'label' => 'норма', 'class' => 'ok'],
        'warning' => ['icon' => '⚠', 'label' => 'внимание', 'class' => 'fail'],
        'critical' => ['icon' => '✗', 'label' => 'критично', 'class' => 'critical'],
        'info' => ['icon' => 'ℹ', 'label' => 'к сведению', 'class' => 'info'],
        'no_data' => ['icon' => '?', 'label' => 'нет данных', 'class' => 'nodata'],
        'not_checked' => ['icon' => '○', 'label' => 'не проверялось', 'class' => 'notchk'],
        'not_applicable' => ['icon' => '—', 'label' => 'не применимо', 'class' => 'na'],
    ];
}

function elv_report_st_icon(string $status): string
{
    return elv_report_status_meta()[$status]['icon'] ?? '•';
}

function elv_report_st_label(string $status): string
{
    return elv_report_status_meta()[$status]['label'] ?? $status;
}

function elv_report_td_class(string $status): string
{
    return elv_report_status_meta()[$status]['class'] ?? 'skip';
}

/**
 * Подпись статуса ручного пункта: `manual` — «вручную», остальные — общая
 * карта статусов отчёта (`not_checked` → «не проверялось», `warning` →
 * «внимание» и т. д.).
 */
function elv_report_manual_status_label(string $status): string
{
    return $status === 'manual' ? 'вручную' : elv_report_st_label($status);
}

/**
 * CSS-класс статуса ручного пункта: `manual` — нейтральный `skip`, остальные
 * — общая карта классов отчёта.
 */
function elv_report_manual_status_class(string $status): string
{
    return $status === 'manual' ? 'skip' : elv_report_td_class($status);
}

/**
 * Допустимые статусы ручного пункта чек-листа (редактор и --statuses).
 *
 * @return list<string>
 */
function elv_report_manual_statuses(): array
{
    return ['manual', 'not_checked', 'pass', 'warning', 'critical', 'info', 'no_data', 'not_applicable'];
}

/**
 * Подписи статусов ручных пунктов.
 *
 * @return array<string,string>
 */
function elv_report_manual_status_labels(): array
{
    $labels = [];
    foreach (elv_report_manual_statuses() as $status) {
        $labels[$status] = elv_report_manual_status_label($status);
    }
    return $labels;
}

/**
 * Все допустимые статусы карты --statuses: находки + ручной чек-лист.
 *
 * @return array<string,string>
 */
function elv_report_all_statuses(): array
{
    return elv_report_registry_statuses() + elv_report_manual_status_labels();
}

/** Бейдж статуса/критичности с иконкой. */
function elv_report_badge(string $status): string
{
    $class = [
        'critical' => 'sev-critical',
        'warning' => 'sev-warning',
        'info' => 'sev-info',
        'pass' => 'st-pass',
        'no_data' => 'st-no_data',
        'not_checked' => 'st-not_checked',
        'not_applicable' => 'st-not_applicable',
    ][$status] ?? 'sev-info';

    return '<span class="badge ' . $class . '">' . elv_report_st_icon($status) . ' '
        . elv_report_h(elv_report_st_label($status)) . '</span>';
}

/**
 * Группа трудозатрат для плана работ и бейджа находки.
 *
 * @return array{0:string,1:string} [класс, подпись]
 */
function elv_report_effort_class(string $effort): array
{
    if (str_contains($effort, '0,25') || str_contains($effort, '0,5')) {
        return ['quick', '⚡ быстро'];
    }
    if (str_contains($effort, 'разработчик') || str_contains($effort, 'DevOps')) {
        return ['big', '⏳ долго'];
    }
    if (str_contains($effort, 'ч')
        && preg_match('/(?<![\d.,])[≈~]?\s*(?:1|2)(?:[.,]\d+)?(?:\s*[–-]\s*\d+(?:[.,]\d+)?)?\s*ч/u', $effort) === 1) {
        return ['mid', '≈1–2 ч'];
    }

    return ['big', '⏳ долго'];
}

function elv_report_effort_badge(string $effort): string
{
    [$class, $label] = elv_report_effort_class($effort);

    return '<span class="effort ' . $class . '">' . elv_report_h($label) . '</span>';
}

/** Иконка домена по подписи группы проверок или домена. */
function elv_report_group_icon(string $name): string
{
    $icons = [
        'Безопасность' => '🔐',
        'Индексация' => '🔍',
        'Файлы и веб-сервер' => '📁',
        'Настройки PHP' => '⚙️',
        'Агенты' => '🤖',
        'Агенты и cron' => '🤖',
        'События' => '🧩',
        'Кеш' => '⚡',
        'Кеш и производительность' => '⚡',
        'Шаблон' => '📐',
        'База данных' => '🗄️',
        'Магазин' => '🛒',
        'Код проекта' => '📦',
        'Снимок' => '📸',
        'Полнота снимка' => '📸',
        'Инфраструктура' => '🛠️',
        'Внешний контур' => '🌐',
        'Не проверялось' => '📋',
        'Ручная проверка' => '📋',
    ];

    return $icons[$name] ?? '📌';
}

/**
 * План работ: те же находки, сгруппированные по трудозатратам.
 *
 * @param array<int,array<string,mixed>> $findings
 */
function elv_report_render_action_plan(array $findings): string
{
    if ($findings === []) {
        return '';
    }
    $buckets = ['quick' => [], 'mid' => [], 'big' => []];
    foreach ($findings as $finding) {
        [$class] = elv_report_effort_class((string)($finding['effort'] ?? ''));
        $buckets[$class][] = '<li>' . elv_report_badge((string)($finding['severity'] ?? 'info'))
            . ' <b>' . elv_report_h($finding['title'] ?? '') . '</b> — '
            . elv_report_h($finding['recommendation'] ?? '') . '</li>';
    }
    $out = ['<section id="action-plan"><h2>План работ</h2>'];
    $out[] = '<p class="formula">Группировка по трудозатратам: начните с «Быстрых побед» — малый труд, заметный эффект. Часы ориентировочные, уточняйте под проект.</p>';
    $titles = [
        'quick' => '⚡ Быстрые победы (до 30 минут)',
        'mid' => '≈ Средне (1–2 часа)',
        'big' => '⏳ Требует разработчика/DevOps',
    ];
    foreach ($titles as $key => $title) {
        if ($buckets[$key] === []) {
            continue;
        }
        $out[] = '<div class="action-plan"><h3>' . elv_report_h($title) . '</h3><ul>'
            . implode('', $buckets[$key]) . '</ul></div>';
    }
    $out[] = '</section>';

    return implode("\n", $out);
}

/**
 * «Что уже сделано хорошо»: 5–7 значимых пройденных проверок, а не первые
 * попавшиеся по порядку рендера.
 *
 * @param array<int,array<string,mixed>> $checks
 */
function elv_report_render_positives(array $checks, int $limit = 7): string
{
    $priority = '/2fa|otp|integrity|целостн|https|secure|upload|прав|777|php.*version/i';
    $passed = array_values(array_filter(
        $checks,
        static fn(array $check): bool => ($check['status'] ?? '') === 'pass'
    ));
    usort($passed, static function (array $a, array $b) use ($priority): int {
        $pa = preg_match(
            $priority,
            (string)($a['id'] ?? '') . ' ' . (string)($a['label'] ?? '')
        ) ? 0 : 1;
        $pb = preg_match(
            $priority,
            (string)($b['id'] ?? '') . ' ' . (string)($b['label'] ?? '')
        ) ? 0 : 1;

        return $pa <=> $pb;
    });
    $passed = array_slice($passed, 0, $limit);
    if ($passed === []) {
        return '';
    }
    $out = ['<section id="positives" class="positives"><h2>✓ Что уже сделано хорошо</h2>'];
    $out[] = '<p class="formula">Пройденные проверки: база в порядке, отчёт — не только список претензий. Показаны '
        . count($passed) . ' значимых.</p><ul>';
    foreach ($passed as $check) {
        $out[] = '<li>' . elv_report_h($check['label'] ?? $check['id'] ?? '')
            . ': <code>' . elv_report_h($check['value'] ?? '') . '</code></li>';
    }
    $out[] = '</ul></section>';

    return implode("\n", $out);
}

/** Сворачиваемая легенда статусов: 7 строк, иконка и смысл каждого. */
function elv_report_render_legend(): string
{
    $hints = [
        'pass' => 'проверка выполнена, отклонений нет',
        'warning' => 'отклонение, штрафует оценку (−5)',
        'critical' => 'серьёзная проблема, штраф −15',
        'info' => 'замечание, штраф −1',
        'no_data' => 'данных для проверки нет — это не «чисто»',
        'not_checked' => 'проверка не выполнялась — это не «чисто»',
        'not_applicable' => 'проверка неприменима к этому сайту',
    ];
    $out = ['<details class="legend" open><summary>Как читать статусы отчёта</summary><ul>'];
    foreach (array_keys(elv_report_status_meta()) as $status) {
        $out[] = '<li>' . elv_report_badge($status) . ' — ' . elv_report_h($hints[$status] ?? '') . '</li>';
    }
    $out[] = '</ul></details>';

    return implode("\n", $out);
}

/**
 * Глоссарий терминов отчёта: печатается вместе с отчётом.
 *
 * @return array<string,string>
 */
function elv_report_glossary_terms(): array
{
    return [
        'TTFB' => 'время до первого байта ответа сервера: сколько ждал посетитель, пока страница начала приходить.',
        'CSP' => 'Content-Security-Policy: заголовок, ограничивающий источники скриптов, стилей и кадров.',
        'HSTS' => 'Strict-Transport-Security: заголовок, который заставляет браузер ходить на сайт только по HTTPS.',
        'InnoDB' => 'основной движок таблиц MySQL: транзакции, блокировки по строкам, буферный пул.',
        'OPcache' => 'кэш скомпилированного PHP-кода: без него каждый запрос заново разбирает файлы.',
        'WAF' => 'Web Application Firewall: внешний фильтр запросов (Cloudflare, ModSecurity и т. п.).',
        'cron' => 'планировщик задач сервера: запускает агентов и фоновые скрипты по расписанию.',
        '.htaccess' => 'файл правил Apache: редиректы, ЧПУ, запрет PHP в upload и листинга каталогов.',
        'robots.txt' => 'файл в корне сайта: какие разделы можно обходить поисковым роботам.',
        'sitemap' => 'карта сайта для поисковиков: список адресов и дат изменения страниц.',
        '2FA' => 'двухфакторная аутентификация администраторов: пароль плюс одноразовый код.',
        'CAPTCHA' => 'проверка «я не робот» в формах и на странице входа.',
        'MyISAM' => 'устаревший движок таблиц MySQL без транзакций и внешних ключей.',
    ];
}

function elv_report_render_glossary(): string
{
    $out = ['<details class="legend glossary" id="glossary" open><summary>Глоссарий терминов</summary><dl>'];
    foreach (elv_report_glossary_terms() as $term => $definition) {
        $out[] = '<dt>' . elv_report_h($term) . '</dt><dd>' . elv_report_h($definition) . '</dd>';
    }
    $out[] = '</dl></details>';

    return implode("\n", $out);
}

/**
 * ISO-время снимка → «15.12.2026 06:28 UTC» (пустое значение — прочерк).
 */
function elv_report_date(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    try {
        $date = new DateTimeImmutable($iso);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('d.m.Y H:i') . ' UTC';
    } catch (Throwable) {
        return $iso;
    }
}

/**
 * Сборщик проверок и находок: одна находка = одна неуспешная проверка.
 */
final class ElvReportBuilder
{
    /** @var array<int,array{id:string,domain:string,group:string,label:string,value:string,ok:bool,status:string,severity:?string,reason:string}> */
    public array $checks = [];

    /** @var array<int,array{id:string,domain:string,group:string,severity:string,title:string,object:string,evidence:string,recommendation:string,effect:string,effort:string,recheck:string}> */
    public array $findings = [];

    /**
     * @param array{title:string,object?:string,evidence?:string,recommendation:string,recheck:string,effect?:string,effort?:string}|null $finding
     * @param string $status pass|fail|warn|info|not_applicable|no_data|not_checked; по умолчанию выводится из $ok и $severity
     * @param string $reason почему проверка не выполнена; обязательно для no_data и not_checked
     */
    public function check(
        string $id,
        string $group,
        string $label,
        mixed $value,
        bool $ok,
        string $severity = 'info',
        ?array $finding = null,
        string $status = '',
        string $reason = ''
    ): void {
        $display = is_bool($value) ? ($value ? 'да' : 'нет') : (is_scalar($value) ? (string)$value : '');
        // Инвариант: warning/critical без карточки находки не штрафует оценку и
        // теряется в отчёте. Такие проверки должны передавать finding; факты
        // без находки допустимы только как info/status.
        if (!$ok && $finding === null && in_array($severity, ['warning', 'critical'], true)) {
            throw new InvalidArgumentException(
                'Проверка ' . $id . ': severity ' . $severity . ' без finding недопустима'
            );
        }
        if ($status === '') {
            $status = $ok ? 'pass' : ($finding === null ? 'info' : $severity);
        }
        [$domain] = elv_report_domain($group);
        $reasonText = '';
        if (in_array($status, ['no_data', 'not_checked'], true)) {
            $reasonText = $reason !== '' ? $reason : ($display !== '' ? $display : 'причина не указана');
        }
        $this->checks[] = [
            'id' => $id,
            'domain' => $domain,
            'group' => $group,
            'label' => $label,
            'value' => $display,
            'ok' => $ok,
            'status' => $status,
            'severity' => $ok ? null : $severity,
            'reason' => $reasonText,
        ];
        if ($ok || $finding === null) {
            return;
        }
        [$effect, $effort] = elv_report_advice($group, $severity);
        $effectText = trim((string)($finding['effect'] ?? ''));
        $this->findings[] = [
            'id' => $id,
            'domain' => $domain,
            'group' => $group,
            'severity' => $severity,
            'title' => $finding['title'],
            'object' => $finding['object'] ?? '',
            'evidence' => $finding['evidence'] ?? ($label . ': ' . $display),
            'recommendation' => $finding['recommendation'],
            'effect' => $effectText !== '' ? $effectText : $effect,
            'effort' => $finding['effort'] ?? $effort,
            'recheck' => $finding['recheck'],
        ];
    }
}

/**
 * Домен проверки: машинный ключ и подпись для отчёта.
 *
 * @return array{0:string,1:string} [ключ, подпись]
 */
function elv_report_domain(string $group): array
{
    return [
        'Безопасность' => ['security', 'Безопасность'],
        'Индексация' => ['seo', 'Индексация'],
        'Файлы и веб-сервер' => ['files', 'Файлы и веб-сервер'],
        'Настройки PHP' => ['config', 'Настройки PHP'],
        'Агенты' => ['agents', 'Агенты и cron'],
        'События' => ['events', 'События'],
        'Кеш' => ['performance', 'Кеш и производительность'],
        'Шаблон' => ['template', 'Шаблон'],
        'База данных' => ['data', 'База данных'],
        'Магазин' => ['shop', 'Магазин'],
        'Код проекта' => ['code', 'Код проекта'],
        'Снимок' => ['snapshot', 'Полнота снимка'],
        'Инфраструктура' => ['infrastructure', 'Инфраструктура'],
        'Внешний контур' => ['external', 'Внешний контур'],
        'Не проверялось' => ['manual', 'Ручная проверка'],
    ][$group] ?? ['other', $group];
}

/**
 * Размер в байтах по-человечески: 512 байт, 1.5 КБ, 12.4 МБ, 1.24 ГБ.
 */
function elv_report_size(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 байт';
    }
    $units = ['байт', 'КБ', 'МБ', 'ГБ', 'ТБ'];
    $value = (float)$bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }
    $formatted = $unit === 0
        ? (string)(int)$value
        : number_format($value, $value < 10 ? 2 : 1, '.', ' ');

    return $formatted . ' ' . $units[$unit];
}

/**
 * Последствие находки и оценка трудозатрат по домену.
 *
 * Это ориентир для карточки ручного аудита, а не замер: часы зависят от
 * проекта и квалификации исполнителя. Точные значения можно передать в
 * $finding['effect'] и $finding['effort'].
 *
 * @return array{0:string,1:string} [последствие, трудозатраты]
 */
function elv_report_advice(string $group, string $severity): array
{
    $map = [
        'Безопасность' => [
            'Настройка входит в базовую защиту сайта: при инциденте она первой окажется слабым звеном.',
            '≈0,5 ч администратора',
        ],
        'Индексация' => [
            'Поисковики видят сайт хуже: теряется поисковый трафик и заказы из него.',
            '≈0,5 ч SEO-специалиста',
        ],
        'Файлы и веб-сервер' => [
            'Конфигурация веб-сервера отличается от штатной: лишний доступ к файлам или неверные ЧПУ.',
            '≈0,5 ч DevOps',
        ],
        'Настройки PHP' => [
            'Режим PHP нештатный: возможна утечка путей и ошибок, сложнее диагностика.',
            '≈0,5 ч DevOps',
        ],
        'Агенты' => [
            'Фоновые задачи идут на хитах или падают: рассылки, очистка и обмен нестабильны, ответ зависит от посетителя.',
            '≈1 ч разработчика',
        ],
        'События' => [
            'Обработчики срабатывают не так, как задумано: двойные записи, письма или потеря данных.',
            '≈1 ч разработчика',
        ],
        'Кеш' => [
            'Страницы собираются дольше: TTFB и нагрузка растут, особенно на каталоге.',
            '≈1–2 ч разработчика',
        ],
        'Шаблон' => [
            'Сайт может отдавать не тот шаблон: правки уходят «в никуда».',
            '≈0,5 ч разработчика',
        ],
        'База данных' => [
            'Схема неполная: структура и связи не разбираются, оценки по таблицам неточны.',
            '≈0,5 ч DevOps',
        ],
        'Магазин' => [
            'Заказ создаётся, а деньги и товар не сходятся: оплата не приходит, остатки расходятся с учётной системой.',
            '≈1–2 ч разработчика',
        ],
        'Код проекта' => [
            'В коде сайта есть следы, которых не должно быть: утечка исходников, обфускация или чуждая вставка.',
            '≈1–2 ч разработчика',
        ],
        'Снимок' => [
            'Снимок неполный: часть проверок не выполнится, отчёт осторожнее обычного.',
            '≈0,25 ч',
        ],
        'Инфраструктура' => [
            'Среда отличается от требований платформы: возможны несовместимости и уязвимости.',
            '≈1 ч DevOps',
        ],
        'Внешний контур' => [
            'Снаружи сайт отдаёт лишнее или отвечает медленно: это видно любому посетителю и сканеру.',
            '≈0,5–1 ч DevOps',
        ],
        'Не проверялось' => [
            'Пункт вне автоматики: без него картина неполная, причина указана в значении.',
            'ручная проверка',
        ],
    ];
    [$effect, $effort] = $map[$group] ?? ['Последствие для этой группы не описано.', 'уточнить'];
    if ($severity === 'critical') {
        $effect = 'Критично. ' . $effect;
    } elseif ($severity === 'info') {
        $effect = 'К сведению. ' . $effect;
    }
    return [$effect, $effort];
}

/**
 * Слои ручного чек-листа.
 *
 * @return array<string,string> ключ слоя => подпись
 */
function elv_report_manual_layers(): array
{
    return [
        'infrastructure' => 'Инфраструктура и сервер',
        'core' => 'Ядро и код',
        'integrations' => 'Интеграции',
        'security' => 'Безопасность и данные',
    ];
}

/**
 * Обновления ручного чек-листа слоя «Безопасность и данные» по фактам
 * автоматических проверок отчёта.
 *
 * Автоматика отвечает только на то, что есть в проверках: без внешнего
 * контура `tls`/`surface` остаются `manual`, без runtime-настроек
 * безопасности `admins` остаётся `manual`. `admins` никогда не получает
 * `pass`: видимые 2FA/политика не заменяют проверку списка пользователей и
 * паролей. `pdn` остаётся ручным пунктом: юридические документы автоматика
 * не оценивает.
 *
 * @param array<int,array<string,mixed>>|null $checks проверки отчёта
 * @return array<string,array{status:string,why:string}>
 */
function elv_report_manual_security_updates(?array $checks): array
{
    if (!is_array($checks) || $checks === []) {
        return [];
    }
    $map = [];
    foreach ($checks as $check) {
        if (is_array($check) && isset($check['id']) && is_string($check['id'])) {
            $map[$check['id']] = $check;
        }
    }
    if ($map === []) {
        return [];
    }
    $has = static function (string $id) use ($map): bool {
        return isset($map[$id]) && is_array($map[$id]);
    };
    $statusOf = static function (string $id) use ($map): string {
        if (!isset($map[$id]) || !is_array($map[$id])) {
            return '';
        }
        $status = trim((string)($map[$id]['status'] ?? ''));
        if ($status !== '') {
            return $status;
        }
        if (!empty($map[$id]['ok'])) {
            return 'pass';
        }
        $severity = trim((string)($map[$id]['severity'] ?? ''));

        return in_array($severity, ['critical', 'warning'], true) ? $severity : 'info';
    };
    $valueOf = static function (string $id) use ($map): string {
        if (!isset($map[$id]) || !is_array($map[$id])) {
            return '';
        }
        $value = trim((string)($map[$id]['value'] ?? ''));
        if ($value === '') {
            $value = trim((string)($map[$id]['reason'] ?? ''));
        }

        return $value;
    };
    $labelOf = static function (string $id) use ($map): string {
        $label = isset($map[$id]) && is_array($map[$id])
            ? trim((string)($map[$id]['label'] ?? ''))
            : '';

        return $label !== '' ? $label : $id;
    };
    $updates = [];

    // Служебные пути и файлы: pass только при полном наборе фактов, иначе manual.
    $pathsStatus = $statusOf('http.paths');
    if (in_array($pathsStatus, ['pass', 'warning', 'critical'], true)) {
        $surfaceChecks = [
            'http.paths', 'robots.closes_admin', 'htaccess.upload',
            'htaccess.upload_php', 'upload.php_files',
        ];
        $issues = [];
        $severity = '';
        foreach ($surfaceChecks as $cid) {
            if (!$has($cid)) {
                continue;
            }
            $st = $statusOf($cid);
            if (!in_array($st, ['warning', 'critical'], true)) {
                continue;
            }
            if ($st === 'critical') {
                $severity = 'critical';
            } elseif ($severity === '') {
                $severity = 'warning';
            }
            $value = $valueOf($cid);
            $issues[] = $labelOf($cid) . ($value !== '' ? ': ' . $value : '');
        }
        if ($issues !== []) {
            $updates['surface'] = [
                'status' => $severity !== '' ? $severity : 'warning',
                'why' => 'автопроверка: ' . implode('; ', $issues),
            ];
        } else {
            $complete = true;
            foreach ($surfaceChecks as $cid) {
                if (!$has($cid) || $statusOf($cid) !== 'pass') {
                    $complete = false;
                    break;
                }
            }
            if ($complete) {
                $updates['surface'] = [
                    'status' => 'pass',
                    'why' => 'автопроверка: служебные пути — ' . $valueOf('http.paths')
                        . '; админка в robots.txt — ' . $valueOf('robots.closes_admin')
                        . '; upload/.htaccess — ' . $valueOf('htaccess.upload')
                        . '; PHP в upload — ' . $valueOf('htaccess.upload_php')
                        . '; PHP-файлов в upload — ' . $valueOf('upload.php_files'),
                ];
            }
        }
    }

    // TLS, редирект и заголовки: HTTP-стенд — not_applicable, не pass.
    $tlsChecks = ['http.tls', 'http.redirect', 'http.headers'];
    $tlsStatuses = [];
    $tlsReady = true;
    foreach ($tlsChecks as $cid) {
        if (!$has($cid)) {
            $tlsReady = false;
            break;
        }
        $st = $statusOf($cid);
        if (!in_array($st, ['pass', 'warning', 'critical', 'not_applicable'], true)) {
            $tlsReady = false;
            break;
        }
        $tlsStatuses[$cid] = $st;
    }
    if ($tlsReady) {
        $httpOnly = $tlsStatuses['http.tls'] === 'not_applicable'
            && $tlsStatuses['http.redirect'] === 'not_applicable';
        if ($httpOnly) {
            $headersStatus = $tlsStatuses['http.headers'];
            if ($headersStatus === 'pass') {
                $updates['tls'] = [
                    'status' => 'not_applicable',
                    'why' => 'автопроверка: сайт работает по HTTP — TLS и редирект на HTTPS не применимы; '
                        . 'защитные заголовки: ' . $valueOf('http.headers'),
                ];
            } elseif (in_array($headersStatus, ['warning', 'critical'], true)) {
                $updates['tls'] = [
                    'status' => 'warning',
                    'why' => 'автопроверка: сайт работает по HTTP (TLS не применим), '
                        . 'но защитные заголовки не на месте: ' . $valueOf('http.headers'),
                ];
            }
        } elseif ($tlsStatuses['http.tls'] !== 'not_applicable'
            && $tlsStatuses['http.redirect'] !== 'not_applicable') {
            $issues = [];
            $severity = '';
            foreach ($tlsChecks as $cid) {
                $st = $tlsStatuses[$cid];
                if (!in_array($st, ['warning', 'critical'], true)) {
                    continue;
                }
                if ($st === 'critical') {
                    $severity = 'critical';
                } elseif ($severity === '') {
                    $severity = 'warning';
                }
                $value = $valueOf($cid);
                $issues[] = $labelOf($cid) . ($value !== '' ? ': ' . $value : '');
            }
            if ($issues !== []) {
                $updates['tls'] = [
                    'status' => $severity !== '' ? $severity : 'warning',
                    'why' => 'автопроверка: ' . implode('; ', $issues),
                ];
            } elseif ($tlsStatuses['http.tls'] === 'pass'
                && $tlsStatuses['http.redirect'] === 'pass'
                && $tlsStatuses['http.headers'] === 'pass') {
                $headersValue = $valueOf('http.headers');
                if (str_starts_with($headersValue, 'нет')) {
                    $updates['tls'] = [
                        'status' => 'info',
                        'why' => 'автопроверка: HTTPS и редирект настроены, но защитные заголовки неполные — '
                            . $headersValue . '; дополнить заголовки и проверить результат',
                    ];
                } else {
                    $updates['tls'] = [
                        'status' => 'pass',
                        'why' => 'автопроверка: TLS — ' . $valueOf('http.tls')
                            . '; редирект — ' . $valueOf('http.redirect')
                            . '; заголовки — ' . ($headersValue !== '' ? $headersValue : 'на месте'),
                    ];
                }
            }
        }
    }

    // Пользователи и 2FA: нужны runtime-настройки безопасности; pass не бывает.
    $coreAdmins = [
        'security.otp_enabled', 'security.otp_mandatory_using',
        'security.otp_allow_recovery_codes', 'security.admin_policy',
    ];
    $coreReady = true;
    foreach ($coreAdmins as $cid) {
        if (!$has($cid)) {
            $coreReady = false;
            break;
        }
        $st = $statusOf($cid);
        if ($st === '' || in_array($st, ['no_data', 'not_checked', 'manual', 'not_applicable'], true)) {
            $coreReady = false;
            break;
        }
    }
    if ($coreReady) {
        $adminChecks = $coreAdmins;
        foreach (['security.users_2fa', 'db.admins_login'] as $cid) {
            if ($has($cid)) {
                $adminChecks[] = $cid;
            }
        }
        $issues = [];
        $infoNotes = [];
        $hasWarning = false;
        foreach ($adminChecks as $cid) {
            $st = $statusOf($cid);
            $value = $valueOf($cid);
            if (in_array($st, ['warning', 'critical'], true)) {
                $hasWarning = true;
                $issues[] = $labelOf($cid) . ($value !== '' ? ': ' . $value : '');
            } elseif ($st === 'info') {
                $infoNotes[] = $labelOf($cid) . ($value !== '' ? ': ' . $value : '');
            }
        }
        if ($hasWarning) {
            $updates['admins'] = [
                'status' => 'warning',
                'why' => 'автопроверка: ' . implode('; ', $issues)
                    . '; полный список пользователей и пароли проверьте вручную',
            ];
        } else {
            $updates['admins'] = [
                'status' => 'info',
                'why' => 'автопроверка: видимые настройки 2FA и политики в норме'
                    . ($infoNotes !== [] ? '; замечания: ' . implode('; ', $infoNotes) : '')
                    . '; полный список пользователей и пароли — только вручную',
            ];
        }
    }

    return $updates;
}

/**
 * Обновления ручного чек-листа слоёв «Ядро и код» и «Интеграции» по фактам
 * автоматических проверок отчёта.
 *
 * Автоматика не выставляет `pass` там, где снимок видит только часть картины:
 * чистые факты дают `info` с перечнем того, что остаётся проверить вручную
 * (лицензия и отложенные обновления, реальное письмо, RPS/Core Web Vitals,
 * полнота обмена и тестовая оплата). Проблемы в проверенных фактах дают
 * `warning`/`critical`. Без магазина (`shop.modules` = `not_applicable`)
 * обмен с 1С и платёжные шлюзы — `not_applicable`. Нет нужной проверки или
 * она `no_data` — пункт остаётся `manual`. `scenarios`, `links`, `services`
 * и `pdn` автоматика не трогает.
 *
 * @param array<int,array<string,mixed>>|null $checks проверки отчёта
 * @return array<string,array{status:string,why:string}>
 */
function elv_report_manual_core_updates(?array $checks): array
{
    if (!is_array($checks) || $checks === []) {
        return [];
    }
    $map = [];
    foreach ($checks as $check) {
        if (is_array($check) && isset($check['id']) && is_string($check['id'])) {
            $map[$check['id']] = $check;
        }
    }
    if ($map === []) {
        return [];
    }
    $has = static function (string $id) use ($map): bool {
        return isset($map[$id]) && is_array($map[$id]);
    };
    $statusOf = static function (string $id) use ($map): string {
        if (!isset($map[$id]) || !is_array($map[$id])) {
            return '';
        }
        $status = trim((string)($map[$id]['status'] ?? ''));
        if ($status !== '') {
            return $status;
        }
        if (!empty($map[$id]['ok'])) {
            return 'pass';
        }
        $severity = trim((string)($map[$id]['severity'] ?? ''));

        return in_array($severity, ['critical', 'warning'], true) ? $severity : 'info';
    };
    $valueOf = static function (string $id) use ($map): string {
        if (!isset($map[$id]) || !is_array($map[$id])) {
            return '';
        }
        $value = trim((string)($map[$id]['value'] ?? ''));
        if ($value === '') {
            $value = trim((string)($map[$id]['reason'] ?? ''));
        }

        return $value;
    };
    $labelOf = static function (string $id) use ($map): string {
        $label = isset($map[$id]) && is_array($map[$id])
            ? trim((string)($map[$id]['label'] ?? ''))
            : '';

        return $label !== '' ? $label : $id;
    };
    $updates = [];

    // Обновления ядра: возраст ядра — только часть пункта, не pass.
    if ($has('core.age')) {
        $st = $statusOf('core.age');
        $value = $valueOf('core.age');
        $part = $labelOf('core.age') . ($value !== '' ? ': ' . $value : '');
        $tail = 'лицензия, установленные модули и отложенные обновления — только вручную';
        if (in_array($st, ['warning', 'critical'], true)) {
            $updates['update'] = [
                'status' => $st,
                'why' => 'автопроверка: ' . $part . '; ' . $tail,
            ];
        } elseif ($st === 'pass') {
            $updates['update'] = [
                'status' => 'info',
                'why' => 'автопроверка: ' . $part . ' — ядро свежее; ' . $tail,
            ];
        }
    }

    // Почта: очередь событий в БД — косвенный факт, реальное письмо вручную.
    if ($has('db.event_queue')) {
        $st = $statusOf('db.event_queue');
        $value = $valueOf('db.event_queue');
        $part = $labelOf('db.event_queue') . ($value !== '' ? ': ' . $value : '');
        $tail = 'реальное тестовое письмо, SMTP и журнал отправки — только вручную';
        if (in_array($st, ['warning', 'critical'], true)) {
            $updates['mail'] = [
                'status' => $st,
                'why' => 'автопроверка: ' . $part . '; ' . $tail,
            ];
        } elseif ($st === 'pass') {
            $updates['mail'] = [
                'status' => 'info',
                'why' => 'автопроверка: ' . $part . '; ' . $tail,
            ];
        }
    }

    // Нагрузка: TTFB — только один замер, RPS и Core Web Vitals вручную.
    if ($has('http.ttfb')) {
        $st = $statusOf('http.ttfb');
        $value = $valueOf('http.ttfb');
        $part = $labelOf('http.ttfb') . ($value !== '' ? ': ' . $value : '');
        $tail = 'нагрузка под целевым RPS и Core Web Vitals (LCP/CLS) — только вручную';
        if (in_array($st, ['warning', 'critical'], true)) {
            $updates['load'] = [
                'status' => $st,
                'why' => 'автопроверка TTFB: ' . $part . '; ' . $tail,
            ];
        } elseif ($st === 'pass') {
            $updates['load'] = [
                'status' => 'info',
                'why' => 'автопроверка TTFB: ' . $part . '; ' . $tail,
            ];
        }
    }

    // Интеграции: без магазина 1С и платёжные шлюзы не применимы; с магазином
    // чистые проверки дают info (полнота обмена и тестовая оплата вручную).
    $shopStatus = $has('shop.modules') ? $statusOf('shop.modules') : '';
    if ($shopStatus === 'not_applicable') {
        $shopValue = $valueOf('shop.modules');
        $shopWhy = 'автопроверка: на сайте нет магазина'
            . ($shopValue !== '' ? ' (' . $shopValue . ')' : '')
            . ' — обмен с 1С и платёжные шлюзы не применимы';
        $updates['1c'] = [
            'status' => 'not_applicable',
            'why' => $shopWhy,
        ];
        $updates['payments'] = [
            'status' => 'not_applicable',
            'why' => $shopWhy . '; при запуске магазина установить sale/catalog и проверить вручную',
        ];
    } elseif ($shopStatus !== '') {
        if ($has('shop.exchange_1c')) {
            $st = $statusOf('shop.exchange_1c');
            $value = $valueOf('shop.exchange_1c');
            $part = $labelOf('shop.exchange_1c') . ($value !== '' ? ': ' . $value : '');
            $tail = 'полноту каталога, заказов и статусов проверьте вручную';
            if (in_array($st, ['warning', 'critical'], true)) {
                $updates['1c'] = [
                    'status' => $st,
                    'why' => 'автопроверка: ' . $part . '; ' . $tail,
                ];
            } elseif ($st === 'pass') {
                $updates['1c'] = [
                    'status' => 'info',
                    'why' => 'автопроверка: ' . $part . ' — журнал обмена свежий; ' . $tail,
                ];
            } elseif ($st === 'not_applicable') {
                $reason = isset($map['shop.exchange_1c']['reason'])
                    ? trim((string)$map['shop.exchange_1c']['reason'])
                    : '';
                $why = $reason !== '' ? $reason : $value;
                if ($why !== '') {
                    $updates['1c'] = [
                        'status' => 'not_applicable',
                        'why' => 'автопроверка: ' . $why,
                    ];
                }
            }
        }

        $payPresent = $has('shop.pay_systems');
        $deliveryPresent = $has('shop.delivery');
        if ($payPresent || $deliveryPresent) {
            $issues = [];
            $notes = [];
            $severity = '';
            foreach (['shop.pay_systems', 'shop.delivery'] as $cid) {
                if (!$has($cid)) {
                    continue;
                }
                $st = $statusOf($cid);
                $value = $valueOf($cid);
                $part = $labelOf($cid) . ($value !== '' ? ': ' . $value : '');
                if (in_array($st, ['warning', 'critical'], true)) {
                    if ($st === 'critical') {
                        $severity = 'critical';
                    } elseif ($severity === '') {
                        $severity = 'warning';
                    }
                    $issues[] = $part;
                } elseif ($st !== '' && !in_array($st, ['no_data', 'not_checked', 'manual'], true)) {
                    $notes[] = $part;
                }
            }
            $missing = [];
            if (!$payPresent) {
                $missing[] = 'платёжные системы';
            }
            if (!$deliveryPresent) {
                $missing[] = 'доставки';
            }
            if ($issues !== []) {
                $updates['payments'] = [
                    'status' => $severity !== '' ? $severity : 'warning',
                    'why' => 'автопроверка: ' . implode('; ', $issues)
                        . ($missing !== [] ? '; без данных: ' . implode(', ', $missing) : '')
                        . '; тестовая оплата, ключи и чеки — вручную',
                ];
            } elseif ($payPresent && $deliveryPresent) {
                $updates['payments'] = [
                    'status' => 'info',
                    'why' => 'автопроверка: '
                        . ($notes !== [] ? implode('; ', $notes) : 'проверки платёжных систем и доставки не выявили проблем')
                        . '; тестовая оплата, ключи и чеки — только вручную',
                ];
            }
        }
    }

    return $updates;
}

/**
 * Ручной чек-лист: то, что автоматика по снимку не проверяет.
 *
 * Статус `manual` — проверяется действием в админке или браузере;
 * `not_checked` — нужен доступ к серверу, которого у снимка нет.
 * `why` объясняет, почему пункт не автоматизирован, `expect` — что считается
 * нормой. Отметку о выполнении ставит человек, отчёт её не выдумывает.
 *
 * @param array<string,mixed>|null $server валидные факты data/server.json
 * @param array<string,mixed>|null $runtime факты снимка для оценки MySQL
 * @param array<int,array<string,mixed>>|null $checks проверки отчёта для слоёв безопасности, ядра и интеграций
 * @return array<int,array{id:string,layer:string,item:string,where:string,expect:string,status:string,why:string}>
 */
function elv_report_manual_checklist(?array $server = null, ?array $runtime = null, ?array $checks = null): array
{
    $manual = 'результат виден только при ручной проверке: в файлах снимка его нет';
    $serverWhy = 'нужен доступ к серверу: снимок читает только файлы сайта и схему БД';
    $items = [
        // Инфраструктура и сервер.
        [
            'id' => 'ssh',
            'layer' => 'infrastructure',
            'item' => 'Вход по SSH: ключи, запрет пароля и root',
            'where' => 'сервер: /etc/ssh/sshd_config, /var/log/auth.log, список ключей',
            'expect' => 'вход по ключам, PasswordAuthentication и PermitRootLogin выключены',
            'status' => 'not_checked',
            'why' => $serverWhy,
        ],
        [
            'id' => 'php-fpm',
            'layer' => 'infrastructure',
            'item' => 'PHP-FPM: пул, OPcache, лимиты памяти и времени',
            'where' => 'сервер: php-fpm.d/*.conf, phpinfo() на сайте, панель хостинга',
            'expect' => 'OPcache включён, memory_limit не ниже 256 МБ, display_errors выключен',
            'status' => 'not_checked',
            'why' => 'снимок видит версию процесса сбора, но не настройки пула PHP-FPM, OPcache и лимиты веб-процесса',
        ],
        [
            'id' => 'mysql',
            'layer' => 'infrastructure',
            'item' => 'Тюнинг MySQL: буферы, медленные запросы, репликация',
            'where' => 'MySQL: SHOW VARIABLES, SHOW GLOBAL STATUS, slow_query_log',
            'expect' => 'innodb_buffer_pool_size под размер базы, медленные запросы разобраны, репликация без отставания',
            'status' => 'not_checked',
            'why' => 'снимок видит размеры таблиц из information_schema, но не значения и статистику сервера',
        ],
        [
            'id' => 'backup',
            'layer' => 'infrastructure',
            'item' => 'Резервные копии и проверка восстановления',
            'where' => 'панель хостинга и бэкапов: последняя копия, тестовое восстановление',
            'expect' => 'копия свежая, восстановление проверено на отдельной копии сайта',
            'status' => 'not_checked',
            'why' => 'наличие копии и её пригодность не видны по файлам и схеме',
        ],
        [
            'id' => 'perms',
            'layer' => 'infrastructure',
            'item' => 'Права на файлах: 777, владелец, umask',
            'where' => 'SSH: find . -perm -o+w, ls -la по upload/ и bitrix/',
            'expect' => 'нет 777 на файлах и каталогах, владелец совпадает с пользователем PHP',
            'status' => 'not_checked',
            'why' => 'в снимке нет прав и владельцев файлов ОС',
        ],
        [
            'id' => 'cron',
            'layer' => 'infrastructure',
            'item' => 'Cron и системные задачи',
            'where' => 'SSH: crontab -l, /etc/cron.d, журнал выполнения',
            'expect' => 'агенты идут по cron без дублей с хит-режимом, задачи не падают',
            'status' => 'not_checked',
            'why' => 'режим cron виден по опции, а расписание и журнал запусков — нет',
        ],
        // Ядро и код.
        [
            'id' => 'update',
            'layer' => 'core',
            'item' => 'Обновления ядра и модулей, лицензия',
            'where' => 'админка: Marketplace → Обновление, Настройки → Лицензия',
            'expect' => 'ядро и модули обновлены, лицензия активна, обновления не отложены',
            'status' => 'manual',
            'why' => 'возраст ядра по дате сборки проверяется, а состояние обновлений, лицензия и отложенные обновления — нет',
        ],
        [
            'id' => 'scenarios',
            'layer' => 'core',
            'item' => 'Ключевые сценарии: заявка, заказ, оплата, регистрация',
            'where' => 'сайт в браузере под тестовым пользователем, письма и статусы',
            'expect' => 'сценарий проходит до конца, письма приходят, статусы меняются',
            'status' => 'manual',
            'why' => $manual,
        ],
        [
            'id' => 'mail',
            'layer' => 'core',
            'item' => 'Почтовые отправки: тестовое письмо и журнал',
            'where' => 'админка: Настройки → Почта, журнал b_event, тестовое письмо',
            'expect' => 'письма уходят, ошибок отправки нет',
            'status' => 'manual',
            'why' => 'отправку подтверждает только реальное письмо; состояние очереди b_event проверяет db.event_queue',
        ],
        [
            'id' => 'links',
            'layer' => 'core',
            'item' => 'Битые ссылки, 404 и цепочки редиректов',
            'where' => 'Яндекс.Вебмастер, access-логи, сканер ссылок по сайту',
            'expect' => 'важные страницы отдают 200, цепочек 301 и мягких 404 нет',
            'status' => 'manual',
            'why' => 'нужен обход сайта по HTTP, снимок коды ответов не видит',
        ],
        [
            'id' => 'load',
            'layer' => 'core',
            'item' => 'Нагрузка и Core Web Vitals',
            'where' => 'Lighthouse, ab или JMeter, мониторинг сервера под нагрузкой',
            'expect' => 'TTFB и LCP в норме, сайт держит целевой RPS без 502',
            'status' => 'manual',
            'why' => 'поведение под нагрузкой проверяется только на трафике или стенде',
        ],
        // Интеграции.
        [
            'id' => '1c',
            'layer' => 'integrations',
            'item' => 'Обмен с 1С: каталог, заказы, статусы',
            'where' => 'админка: Настройки → Обмен с 1С, журнал обмена, тестовая выгрузка',
            'expect' => 'обмен завершается без ошибок, дублей и потерянных заказов нет',
            'status' => 'manual',
            'why' => 'модуля обмена может не быть в снимке, а журнал обмена в него не входит',
        ],
        [
            'id' => 'payments',
            'layer' => 'integrations',
            'item' => 'Платёжные шлюзы и доставки',
            'where' => 'админка магазина: платёжные системы, тестовый заказ и оплата',
            'expect' => 'тестовая оплата проходит, статус заказа и чек меняются',
            'status' => 'manual',
            'why' => 'внешний шлюз требует тестового платежа, ключи в снимок не попадают',
        ],
        [
            'id' => 'services',
            'layer' => 'integrations',
            'item' => 'Внешние сервисы: Битрикс24, карты, CAPTCHA, CDN',
            'where' => 'настройки модулей и ключи, ответы сервисов в журнале',
            'expect' => 'ключи действуют, интеграция отвечает, ошибок в журнале нет',
            'status' => 'manual',
            'why' => 'ответы внешних сервисов не входят в снимок',
        ],
        // Безопасность и данные.
        [
            'id' => 'admins',
            'layer' => 'security',
            'item' => 'Пользователи и права: лишние администраторы, 2FA, пароли',
            'where' => 'админка: Пользователи, группы, политика паролей',
            'expect' => 'администраторов по минимуму, 2FA у всех, пароли по политике',
            'status' => 'manual',
            'why' => 'снимок видит галки 2FA и администраторов без входа, но не список всех пользователей и их пароли',
        ],
        [
            'id' => 'tls',
            'layer' => 'security',
            'item' => 'TLS, HSTS и security-заголовки',
            'where' => 'curl -I по сайту, SSL Labs, сканер заголовков',
            'expect' => 'HTTPS без ошибок, HSTS, CSP, X-Frame-Options, Referrer-Policy',
            'status' => 'manual',
            'why' => 'заголовки отдаёт веб-сервер и CDN, а не файлы снимка',
        ],
        [
            'id' => 'surface',
            'layer' => 'security',
            'item' => 'Служебные пути по HTTP: админка, upload/, .git/',
            'where' => 'curl по списку путей: /bitrix/admin/, /upload/, /.git/',
            'expect' => 'админка закрыта, листинг и .git недоступны, PHP в upload/ не исполняется',
            'status' => 'manual',
            'why' => 'доступность путей проверяется запросом к живому сайту',
        ],
        [
            'id' => 'pdn',
            'layer' => 'security',
            'item' => 'Персональные данные: согласия, политика, сроки хранения',
            'where' => 'страницы сайта, формы, договор и политика обработки ПДн',
            'expect' => 'согласие на обработку есть, политика опубликована, сроки заданы',
            'status' => 'manual',
            'why' => 'юридическая часть вне автоматики: нужен человек и документы',
        ],
    ];
    $serverUpdates = is_array($server)
        ? elv_server_manual_updates($server, $runtime)
        : [];
    if ($serverUpdates !== []) {
        foreach ($items as &$item) {
            $id = (string)($item['id'] ?? '');
            if (!isset($serverUpdates[$id]) || !is_array($serverUpdates[$id])) {
                continue;
            }
            $status = trim((string)($serverUpdates[$id]['status'] ?? ''));
            $why = trim((string)($serverUpdates[$id]['why'] ?? ''));
            if ($status !== '') {
                $item['status'] = $status;
            }
            if ($why !== '') {
                $item['why'] = $why;
            }
        }
        unset($item);
    }
    $securityUpdates = elv_report_manual_security_updates($checks);
    if ($securityUpdates !== []) {
        foreach ($items as &$item) {
            $id = (string)($item['id'] ?? '');
            if (!isset($securityUpdates[$id]) || !is_array($securityUpdates[$id])) {
                continue;
            }
            $status = trim((string)($securityUpdates[$id]['status'] ?? ''));
            $why = trim((string)($securityUpdates[$id]['why'] ?? ''));
            if ($status !== '') {
                $item['status'] = $status;
            }
            if ($why !== '') {
                $item['why'] = $why;
            }
        }
        unset($item);
    }
    $coreUpdates = elv_report_manual_core_updates($checks);
    if ($coreUpdates !== []) {
        foreach ($items as &$item) {
            $id = (string)($item['id'] ?? '');
            if (!isset($coreUpdates[$id]) || !is_array($coreUpdates[$id])) {
                continue;
            }
            $status = trim((string)($coreUpdates[$id]['status'] ?? ''));
            $why = trim((string)($coreUpdates[$id]['why'] ?? ''));
            if ($status !== '') {
                $item['status'] = $status;
            }
            if ($why !== '') {
                $item['why'] = $why;
            }
        }
        unset($item);
    }

    return $items;
}

/**
 * Статусы реестра работ: что стало с находкой после аудита.
 *
 * @return array<string,string> ключ => подпись
 */
function elv_report_registry_statuses(): array
{
    return [
        'open' => 'открыт',
        'fixed' => 'исправлен',
        'accepted' => 'принят: решено не исправлять',
    ];
}

/**
 * Реестр работ: находки автоматических проверок и ручной чек-лист одной
 * таблицей «проблема → место → что сделать → статус».
 *
 * Находки идут первыми, ручные пункты — следом с пометкой раздела: у них своя
 * природа (проверяет человек), поэтому статусы `manual`/`not_checked` не
 * смешиваются со статусами находок. Карта $statuses задаёт статус находки по
 * id; неизвестные id и недопустимые статусы игнорируются — по умолчанию
 * находка «открыта», отчёт ничего не придумывает.
 *
 * @param array<string,mixed> $report
 * @param array<string,string> $statuses id находки => open|fixed|accepted
 * @return array<int,array<string,string|int>>
 */
function elv_report_registry_rows(array $report, array $statuses = []): array
{
    $statusLabels = elv_report_registry_statuses();
    $severityLabels = ['critical' => 'критично', 'warning' => 'внимание', 'info' => 'к сведению'];
    $layers = elv_report_manual_layers();
    $rows = [];
    $n = 0;

    foreach (($report['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $id = (string)($finding['id'] ?? '');
        $status = $statuses[$id] ?? 'open';
        if (!isset($statusLabels[$status])) {
            $status = 'open';
        }
        $severity = (string)($finding['severity'] ?? '');
        $n++;
        $rows[] = [
            'section' => 'auto',
            'section_label' => 'Авто',
            'n' => $n,
            'id' => $id,
            'group' => (string)($finding['group'] ?? ''),
            'title' => (string)($finding['title'] ?? ''),
            'where' => (string)($finding['object'] ?? ''),
            'severity' => $severity,
            'severity_label' => $severityLabels[$severity] ?? $severity,
            'recommendation' => (string)($finding['recommendation'] ?? ''),
            'effect' => (string)($finding['effect'] ?? ''),
            'effort' => (string)($finding['effort'] ?? ''),
            'recheck' => (string)($finding['recheck'] ?? ''),
            'status' => $status,
            'status_label' => $statusLabels[$status],
        ];
    }

    foreach (($report['manual']['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $layer = (string)($item['layer'] ?? '');
        $status = (string)($item['status'] ?? 'manual');
        $itemId = (string)($item['id'] ?? '');
        if ($itemId !== '' && isset($statuses[$itemId]) && in_array($statuses[$itemId], elv_report_manual_statuses(), true)) {
            $status = $statuses[$itemId];
        }
        $n++;
        $rows[] = [
            'section' => 'manual',
            'section_label' => 'Вручную',
            'n' => $n,
            'id' => (string)($item['id'] ?? ''),
            'group' => $layers[$layer] ?? $layer,
            'title' => (string)($item['item'] ?? ''),
            'where' => (string)($item['where'] ?? ''),
            'severity' => '',
            'severity_label' => '—',
            'recommendation' => (string)($item['expect'] ?? ''),
            'effect' => (string)($item['why'] ?? ''),
            'effort' => '',
            'recheck' => '',
            'status' => $status,
            'status_label' => elv_report_manual_status_label($status),
        ];
    }

    return $rows;
}

/**
 * Счётчики реестра: сколько находок открыто, исправлено, принято.
 *
 * @param array<int,array<string,string|int>> $rows
 * @return array{auto:int,manual:int,open:int,fixed:int,accepted:int,manual_items:int,not_checked:int,pass:int,warning:int,critical:int,info:int,no_data:int,not_applicable:int}
 */
function elv_report_registry_summary(array $rows): array
{
    $sum = [
        'auto' => 0, 'manual' => 0, 'open' => 0, 'fixed' => 0, 'accepted' => 0,
        'manual_items' => 0, 'not_checked' => 0,
        'pass' => 0, 'warning' => 0, 'critical' => 0, 'info' => 0,
        'no_data' => 0, 'not_applicable' => 0,
    ];
    foreach ($rows as $row) {
        if (($row['section'] ?? '') === 'manual') {
            $sum['manual']++;
            $status = (string)($row['status'] ?? 'manual');
            if ($status === 'not_checked') {
                $sum['not_checked']++;
            } elseif ($status === 'manual' || $status === '') {
                $sum['manual_items']++;
            } elseif (isset($sum[$status])) {
                $sum[$status]++;
            } else {
                $sum['manual_items']++;
            }
            continue;
        }
        $sum['auto']++;
        if (isset($sum[(string)$row['status']]) && in_array($row['status'], ['open', 'fixed', 'accepted'], true)) {
            $sum[(string)$row['status']]++;
        }
    }

    return $sum;
}

/**
 * Разбор --statuses: JSON-карта id→статус или путь к JSON-файлу.
 *
 * @return array<string,string>
 */
function elv_report_registry_parse_statuses(?string $raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }
    if (is_file($raw)) {
        $raw = (string)file_get_contents($raw);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('--statuses: ожидается JSON-карта id→статус или путь к JSON-файлу');
    }
    $allowed = elv_report_all_statuses();
    $map = [];
    foreach ($data as $id => $status) {
        if (is_string($id) && is_string($status) && isset($allowed[$status])) {
            $map[$id] = $status;
        }
    }

    return $map;
}

/**
 * Нормализует карту статусов: готовый массив или сырой JSON/путь из --statuses.
 *
 * @return array<string,string>
 */
function elv_report_normalize_statuses(mixed $statuses): array
{
    if ($statuses === null || $statuses === '' || $statuses === []) {
        return [];
    }
    if (is_string($statuses)) {
        return elv_report_registry_parse_statuses($statuses);
    }
    if (!is_array($statuses)) {
        return [];
    }
    $allowed = elv_report_all_statuses();
    $map = [];
    foreach ($statuses as $id => $status) {
        if (is_string($id) && is_string($status) && isset($allowed[$status])) {
            $map[$id] = $status;
        }
    }

    return $map;
}

/**
 * Значение для CSV: экранирование кавычек/разделителя и защита от формул.
 */
function elv_report_csv_escape(string $value): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    // CSV-инъекция: значения из снимка (пути, строки robots) с такими
    // начальными символами Excel выполнит как формулу.
    if ($value !== '' && strpbrk($value[0], "=+-@\t") !== false) {
        $value = "'" . $value;
    }
    if (strpbrk($value, ";\n\"") !== false) {
        return '"' . str_replace('"', '""', $value) . '"';
    }
    return $value;
}

/**
 * CSV-документ для Excel: UTF-8 BOM, разделитель «;», переводы строк CRLF.
 *
 * @param list<string> $header
 * @param list<list<string|int|null>> $rows
 */
function elv_report_csv_document(array $header, array $rows): string
{
    $lines = [implode(';', array_map('elv_report_csv_escape', $header))];
    foreach ($rows as $row) {
        $lines[] = implode(';', array_map(
            static fn(mixed $cell): string => elv_report_csv_escape((string)($cell ?? '')),
            $row
        ));
    }

    return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
}

/**
 * CSV реестра для Excel: UTF-8 BOM, разделитель «;», переводы строк CRLF.
 *
 * @param array<int,array<string,string|int>> $rows
 */
function elv_report_registry_csv(array $rows): string
{
    $data = [];
    foreach ($rows as $row) {
        $data[] = [
            (string)$row['n'],
            (string)$row['section_label'],
            (string)$row['id'],
            (string)$row['title'],
            (string)$row['where'],
            (string)$row['group'],
            (string)$row['severity_label'],
            (string)$row['recommendation'],
            (string)$row['effect'],
            (string)$row['effort'],
            (string)$row['recheck'],
            (string)$row['status_label'],
        ];
    }

    return elv_report_csv_document([
        '№', 'Раздел', 'id', 'Проблема', 'Где', 'Блок', 'Критичность',
        'Рекомендация / норма', 'Последствие / почему', 'Трудозатраты', 'Как перепроверить', 'Статус',
    ], $data);
}

/**
 * Пакет CSV отчёта: summary, findings, checks, manual, deps, domains.
 * Формат тот же, что у реестра: BOM, «;», CRLF, защита от формул.
 *
 * @param array<string,mixed> $report
 * @return array<string,string> имя файла => содержимое
 */
function elv_report_csv_package(array $report): array
{
    $sum = is_array($report['summary'] ?? null) ? $report['summary'] : [];
    $snap = is_array($report['snapshot'] ?? null) ? $report['snapshot'] : [];
    $cov = is_array($sum['coverage'] ?? null) ? $sum['coverage'] : [];

    $summaryRows = [];
    foreach (['score', 'penalty', 'critical', 'warning', 'info', 'checks', 'checks_ok'] as $key) {
        $summaryRows[] = [$key, (string)($sum[$key] ?? 0)];
    }
    foreach ([
        'checked', 'total', 'critical', 'warning', 'info', 'pass',
        'no_data', 'not_checked', 'not_applicable',
    ] as $key) {
        $summaryRows[] = ['coverage_' . $key, (string)($cov[$key] ?? 0)];
    }
    foreach ([
        'format', 'collected_at', 'docroot', 'bitrix_version', 'php_version',
        'files', 'code_bytes', 'db_tables', 'db_schema', 'active_template',
    ] as $key) {
        $summaryRows[] = ['snapshot_' . $key, (string)($snap[$key] ?? '')];
    }
    $manualCounts = [
        'manual' => 0, 'not_checked' => 0, 'pass' => 0, 'warning' => 0,
        'critical' => 0, 'info' => 0, 'not_applicable' => 0, 'no_data' => 0,
    ];
    $manualItems = is_array($report['manual']['items'] ?? null) ? $report['manual']['items'] : [];
    foreach ($manualItems as $manualItem) {
        if (!is_array($manualItem)) {
            continue;
        }
        $manualStatus = (string)($manualItem['status'] ?? '');
        if (isset($manualCounts[$manualStatus])) {
            $manualCounts[$manualStatus]++;
        }
    }
    $summaryRows[] = ['manual_total', (string)count($manualItems)];
    foreach ($manualCounts as $manualStatus => $manualCount) {
        $summaryRows[] = ['manual_' . $manualStatus, (string)$manualCount];
    }

    $findingsRows = [];
    foreach (($report['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $findingsRows[] = [
            (string)($finding['id'] ?? ''),
            (string)($finding['domain'] ?? ''),
            (string)($finding['severity'] ?? ''),
            (string)($finding['title'] ?? ''),
            (string)($finding['object'] ?? ''),
            (string)($finding['evidence'] ?? ''),
            (string)($finding['recommendation'] ?? ''),
            (string)($finding['effect'] ?? ''),
            (string)($finding['effort'] ?? ''),
            (string)($finding['recheck'] ?? ''),
        ];
    }

    $checksRows = [];
    foreach (($report['checks'] ?? []) as $check) {
        if (!is_array($check)) {
            continue;
        }
        $checksRows[] = [
            (string)($check['id'] ?? ''),
            (string)($check['group'] ?? ''),
            (string)($check['label'] ?? ''),
            (string)($check['value'] ?? ''),
            (string)($check['status'] ?? ''),
            (string)($check['severity'] ?? ''),
            (string)($check['reason'] ?? ''),
        ];
    }

    $manualRows = [];
    foreach (($report['manual']['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $manualRows[] = [
            (string)($item['id'] ?? ''),
            (string)($item['layer'] ?? ''),
            (string)($item['item'] ?? ''),
            (string)($item['where'] ?? ''),
            (string)($item['expect'] ?? ''),
            (string)($item['status'] ?? ''),
            (string)($item['why'] ?? ''),
        ];
    }

    $depsRows = [];
    foreach (($report['dependencies'] ?? []) as $dep) {
        if (!is_array($dep)) {
            continue;
        }
        $depsRows[] = [
            (string)($dep['name'] ?? ''),
            (string)($dep['agents'] ?? 0),
            (string)($dep['events_to'] ?? 0),
            (string)($dep['events_from'] ?? 0),
            (string)($dep['options'] ?? 0),
            (string)($dep['total'] ?? 0),
        ];
    }

    $domainsRows = [];
    foreach (($report['domains'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $domainsRows[] = [
            (string)($row['domain'] ?? ''),
            (string)($row['label'] ?? ''),
            (string)($row['checks'] ?? 0),
            (string)($row['checked'] ?? 0),
            (string)($row['pass'] ?? 0),
            (string)($row['no_data'] ?? 0),
            (string)($row['not_checked'] ?? 0),
            (string)($row['not_applicable'] ?? 0),
            (string)($row['critical'] ?? 0),
            (string)($row['warning'] ?? 0),
            (string)($row['info'] ?? 0),
            $row['score'] === null ? '' : (string)(int)$row['score'],
        ];
    }

    return [
        'summary.csv' => elv_report_csv_document(['metric', 'value'], $summaryRows),
        'findings.csv' => elv_report_csv_document([
            'id', 'domain', 'severity', 'title', 'object', 'evidence',
            'recommendation', 'effect', 'effort', 'recheck',
        ], $findingsRows),
        'checks.csv' => elv_report_csv_document([
            'id', 'group', 'label', 'value', 'status', 'severity', 'reason',
        ], $checksRows),
        'manual.csv' => elv_report_csv_document([
            'id', 'layer', 'item', 'where', 'expect', 'status', 'why',
        ], $manualRows),
        'deps.csv' => elv_report_csv_document([
            'module', 'agents', 'events_in', 'events_out', 'options', 'total',
        ], $depsRows),
        'domains.csv' => elv_report_csv_document([
            'domain', 'label', 'checks', 'checked', 'pass', 'no_data',
            'not_checked', 'not_applicable', 'critical', 'warning', 'info', 'score',
        ], $domainsRows),
    ];
}

function elv_report_registry_md_cell(string $value): string
{
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? $value;

    return str_replace('|', '\\|', $value);
}

/**
 * Markdown реестра: два раздела (находки и ручной чек-лист) и счётчики.
 *
 * @param array<int,array<string,string|int>> $rows
 * @param array<string,mixed> $report
 */
function elv_report_registry_md(array $rows, array $report): string
{
    $sum = elv_report_registry_summary($rows);
    $snapshot = is_array($report['snapshot'] ?? null) ? $report['snapshot'] : [];
    $summary = is_array($report['summary'] ?? null) ? $report['summary'] : [];
    $cell = 'elv_report_registry_md_cell';

    $auto = [];
    $manual = [];
    foreach ($rows as $row) {
        if (($row['section'] ?? '') === 'manual') {
            $manual[] = $row;
        } else {
            $auto[] = $row;
        }
    }

    $out = [];
    $out[] = '# Реестр работ и акт приёмки';
    $out[] = '';
    $out[] = 'Снимок: ' . $cell((string)($snapshot['docroot'] ?? '—'))
        . ' · собран: ' . $cell(elv_report_date($snapshot['collected_at'] ?? null))
        . ' · Bitrix ' . $cell((string)($snapshot['bitrix_version'] ?? '—'))
        . ' · PHP ' . $cell((string)($snapshot['php_version'] ?? '—')) . '.';
    $out[] = 'Оценка отчёта: ' . (int)($summary['score'] ?? 0) . '/100'
        . ' (критично ' . (int)($summary['critical'] ?? 0)
        . ', внимание ' . (int)($summary['warning'] ?? 0)
        . ', к сведению ' . (int)($summary['info'] ?? 0) . ').';
    $out[] = '';
    $out[] = 'Находок автоматических проверок: ' . $sum['auto']
        . ' — открыто ' . $sum['open'] . ', исправлено ' . $sum['fixed'] . ', принято ' . $sum['accepted'] . '.';
    $manualSummaryParts = [
        'вручную ' . $sum['manual_items'],
        'нужен доступ к серверу ' . $sum['not_checked'],
    ];
    foreach ([
        'pass' => 'в норме',
        'warning' => 'внимание',
        'critical' => 'критично',
        'info' => 'к сведению',
        'not_applicable' => 'не применимо',
        'no_data' => 'нет данных',
    ] as $manualStatusKey => $manualStatusLabel) {
        if ((int)($sum[$manualStatusKey] ?? 0) > 0) {
            $manualSummaryParts[] = $manualStatusLabel . ' ' . (int)$sum[$manualStatusKey];
        }
    }
    $out[] = 'Ручных пунктов: ' . $sum['manual']
        . ' — ' . implode(', ', $manualSummaryParts) . '.';
    $out[] = '';
    $out[] = 'Статус ставит исполнитель после работы: «исправлен» — проверка пройдена повторно,'
        . ' «принят» — решено не исправлять (риск осознан). Отчёт статусы не выдумывает.'
        . ' Ручные пункты отмечает человек: снимок их не проверяет.';
    $out[] = '';
    $out[] = '## Находки автоматических проверок';
    $out[] = '';
    if ($auto === []) {
        $out[] = 'Находок нет.';
    } else {
        $out[] = '| № | Проблема | Где | Блок | Критичность | Рекомендация | Трудозатраты | Перепроверка | Статус |';
        $out[] = '|---|---|---|---|---|---|---|---|---|';
        foreach ($auto as $row) {
            $out[] = '| ' . (int)$row['n']
                . ' | ' . $cell((string)$row['title'])
                . ' | ' . $cell((string)$row['where'])
                . ' | ' . $cell((string)$row['group'])
                . ' | ' . $cell((string)$row['severity_label'])
                . ' | ' . $cell((string)$row['recommendation'])
                . ' | ' . $cell((string)$row['effort'])
                . ' | ' . $cell((string)$row['recheck'])
                . ' | ' . $cell((string)$row['status_label']) . ' |';
        }
    }
    $out[] = '';
    $out[] = '## Ручной чек-лист';
    $out[] = '';
    $out[] = 'Пункты, которые снимок не проверяет: сервер, обновления, сценарии, интеграции, права и ПДн.'
        . ' Норма — что должно быть; «почему вручную» — почему это не автоматизировано.';
    $out[] = '';
    if ($manual === []) {
        $out[] = 'Пунктов нет.';
    } else {
        $out[] = '| № | Пункт | Где | Норма | Почему вручную | Статус |';
        $out[] = '|---|---|---|---|---|---|';
        foreach ($manual as $row) {
            $out[] = '| ' . (int)$row['n']
                . ' | ' . $cell((string)$row['title'])
                . ' | ' . $cell((string)$row['where'])
                . ' | ' . $cell((string)$row['recommendation'])
                . ' | ' . $cell((string)$row['effect'])
                . ' | ' . $cell((string)$row['status_label']) . ' |';
        }
    }
    $out[] = '';

    return implode("\n", $out);
}

/**
 * Нормализует путь к виду `c:/a/b` без хвостового слэша.
 */
function elv_report_normalize_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $drive = '';
    if (preg_match('#^([A-Za-z]:)(/.*)?$#', $path, $m)) {
        $drive = strtolower($m[1]);
        $path = $m[2] ?? '/';
    } elseif (str_starts_with($path, '//')) {
        $drive = '//';
        $path = substr($path, 2);
    }
    $parts = [];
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

    return $drive . '/' . implode('/', $parts);
}

/**
 * Относительный href из каталога $fromDir к файлу $toPath (для подвала отчёта).
 */
function elv_report_relative_href(string $fromDir, string $toPath): string
{
    $fromParts = explode('/', trim(elv_report_normalize_path($fromDir), '/'));
    $toParts = explode('/', trim(elv_report_normalize_path($toPath), '/'));
    if (($fromParts[0] ?? '') !== ($toParts[0] ?? '')) {
        return elv_report_normalize_path($toPath);
    }
    $common = 0;
    $max = min(count($fromParts), count($toParts));
    while ($common < $max && strcasecmp($fromParts[$common], $toParts[$common]) === 0) {
        $common++;
        if ($common === count($fromParts)) {
            break;
        }
    }
    $up = count($fromParts) - $common;
    $rest = array_slice($toParts, $common);
    $rel = str_repeat('../', max(0, $up)) . implode('/', $rest);

    return $rel === '' ? '.' : $rel;
}

/**
 * HTML-копия отчёта для Word: MIME/ProgId и UTF-8 BOM.
 */
function elv_report_doc_html(string $html): string
{
    $meta = '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . "\n"
        . '<meta name="ProgId" content="Word.Document">' . "\n"
        . '<meta name="Generator" content="Microsoft Word 15">' . "\n";
    $withMeta = preg_replace(
        '/<meta\s+charset="utf-8"\s*>/i',
        '<meta charset="utf-8">' . "\n" . $meta,
        $html,
        1
    );

    return "\xEF\xBB\xBF" . ($withMeta ?? $html);
}

/**
 * Команда пересборки отчёта со статусами для редактора.
 */
function elv_report_rebuild_command(string $snapshotDir): string
{
    $dir = str_replace('\\', '/', $snapshotDir);
    $arg = preg_match('/\s/u', $dir) === 1 ? '"' . $dir . '"' : $dir;

    return 'php make-report.php --snapshot=' . $arg . ' --statuses=statuses.json';
}

/**
 * Ключ черновика report-editor.html в localStorage. Одинаков для одного и
 * того же снимка с тем же набором находок и разный у разных отчётов, даже
 * если первая находка у них совпадает.
 *
 * @param array<string,mixed> $report
 * @param list<array<string,mixed>> $findings
 */
function elv_report_editor_store_key(array $report, array $findings): string
{
    $ids = [];
    foreach ($findings as $finding) {
        $id = (string)($finding['id'] ?? '');
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    sort($ids);
    $snapshot = is_array($report['snapshot'] ?? null) ? $report['snapshot'] : [];
    $identity = [
        'docroot' => (string)($snapshot['docroot'] ?? ''),
        'collected_at' => (string)($snapshot['collected_at'] ?? ''),
        'ids' => $ids,
    ];
    $json = json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hash = hash('sha256', is_string($json) ? $json : implode('|', $ids));

    return 'elv-statuses-' . substr($hash, 0, 16);
}

/**
 * report-editor.html — компаньон для правки статусов вне аудит-артефакта.
 * Самостоятельный файл с инлайн-CSS/JS, работает по file://; JSON встроен.
 *
 * @param array<string,mixed> $report
 * @param array<string,string> $statuses
 */
function elv_report_editor_html(array $report, array $statuses, string $command): string
{
    $statuses = elv_report_normalize_statuses($statuses);
    $registryStatuses = elv_report_registry_statuses();
    $manualStatusKeys = elv_report_manual_statuses();
    $manualStatusLabels = elv_report_manual_status_labels();

    $findings = [];
    $knownFindingIds = [];
    foreach (($report['findings'] ?? []) as $finding) {
        if (!is_array($finding) || (string)($finding['id'] ?? '') === '') {
            continue;
        }
        $id = (string)$finding['id'];
        $knownFindingIds[$id] = true;
        $group = (string)($finding['group'] ?? '');
        $domainLabel = $group !== '' ? elv_report_domain($group)[1] : (string)($finding['domain'] ?? '');
        [$effortClass] = elv_report_effort_class((string)($finding['effort'] ?? ''));
        $findings[] = [
            'id' => $id,
            'severity' => (string)($finding['severity'] ?? 'info'),
            'domain' => (string)($finding['domain'] ?? ''),
            'domainLabel' => $domainLabel,
            'title' => (string)($finding['title'] ?? ''),
            'object' => (string)($finding['object'] ?? ''),
            'recommendation' => (string)($finding['recommendation'] ?? ''),
            'effort' => (string)($finding['effort'] ?? ''),
            'effortClass' => $effortClass,
        ];
    }
    $findingStatuses = [];
    foreach ($statuses as $id => $status) {
        if (isset($knownFindingIds[$id]) && isset($registryStatuses[$status])) {
            $findingStatuses[$id] = $status;
        }
    }
    $manual = [];
    $layers = is_array($report['manual']['layers'] ?? null)
        ? $report['manual']['layers']
        : elv_report_manual_layers();
    foreach (($report['manual']['items'] ?? []) as $item) {
        if (!is_array($item) || (string)($item['id'] ?? '') === '') {
            continue;
        }
        $id = (string)$item['id'];
        $status = (string)($item['status'] ?? 'manual');
        if (isset($statuses[$id]) && in_array($statuses[$id], $manualStatusKeys, true)) {
            $status = $statuses[$id];
        }
        if (!in_array($status, $manualStatusKeys, true)) {
            $status = 'manual';
        }
        $layer = (string)($item['layer'] ?? '');
        $manual[] = [
            'id' => $id,
            'layer' => $layer,
            'layerLabel' => (string)($layers[$layer] ?? $layer),
            'item' => (string)($item['item'] ?? ''),
            'where' => (string)($item['where'] ?? ''),
            'expect' => (string)($item['expect'] ?? ''),
            'why' => (string)($item['why'] ?? ''),
            'status' => $status,
        ];
    }
    $data = [
        'findings' => $findings,
        // Пустая карта должна стать {}, а не [] — формат statuses.json
        // плоский объект id → статус.
        'statuses' => (object)$findingStatuses,
        'statusLabels' => $registryStatuses,
        'manual' => $manual,
        'manualStatuses' => $manualStatusLabels,
        'manualStatusKeys' => $manualStatusKeys,
        'storeKey' => elv_report_editor_store_key($report, $findings),
        'command' => $command,
    ];
    $json = json_encode(
        $data,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        $json = '{"findings":[],"statuses":{},"statusLabels":{},"manual":[],"manualStatuses":{},"manualStatusKeys":[],"storeKey":"elv-statuses-x","command":""}';
    }

    $css = <<<'CSS'
:root{--ink:#1c2430;--muted:#5b6776;--line:#dfe5ec;--bg:#f5f7fa;--card:#fff;--accent:#2b6cb0;--warn:#b54708}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 "Segoe UI",system-ui,-apple-system,Arial,sans-serif}
.wrap{max-width:1120px;margin:0 auto;padding:28px 18px 48px}
h1{margin:0 0 8px;font-size:26px}
h2{margin:0 0 10px;font-size:19px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:18px 20px;margin:0 0 16px}
.formula{color:var(--muted);font-size:13px;margin:8px 0}
code{background:#f4f6f9;border:1px solid #e6ebf1;border-radius:5px;padding:1px 5px;font:13px/1.4 Consolas,Menlo,monospace;word-break:break-word}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:8px 8px;border-top:1px solid var(--line);vertical-align:top}
th{background:#f7f9fb;color:var(--muted);font-weight:600}
select,input[type=text],input[type=search]{width:100%;padding:6px 8px;border:1px solid var(--line);border-radius:6px;font:14px/1.4 inherit;background:#fff;color:var(--ink)}
input[type=text]{min-width:180px}
.sev-critical{color:#b42318;font-weight:600}.sev-warning{color:#b54708;font-weight:600}.sev-info{color:#475467}
.toolbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0 0}
.filters{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0 0 12px}
.filters label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:var(--muted);min-width:130px}
button,label.btn{border:1px solid var(--line);background:#fff;color:var(--ink);border-radius:8px;padding:7px 12px;font:14px/1.4 inherit;cursor:pointer}
button:hover,label.btn:hover{border-color:var(--accent)}
button.primary{background:var(--accent);border-color:var(--accent);color:#fff}
button.mini{padding:4px 8px;font-size:12px}
label.btn input{display:none}
pre{background:#f7f9fb;border:1px solid var(--line);border-radius:8px;padding:10px 12px;overflow:auto;font:12px/1.45 Consolas,Menlo,monospace}
.ok{color:#1c7c46}
.progress{font-weight:600;color:var(--ink);font-variant-numeric:tabular-nums}
tr.dirty td{background:#fff8e1}
tr.dirty td:first-child{box-shadow:inset 3px 0 0 #d69e2e}
tr:hover td{background:#f8fafc}
tr.dirty:hover td{background:#fff4cc}
CSS;

    $js = <<<'JS'
(function () {
  var DATA = JSON.parse(document.getElementById('editor-data').textContent);
  var STORE_KEY = DATA.storeKey || ('elv-statuses-' + ((DATA.findings[0] && DATA.findings[0].id) || 'x'));
  var STATUSES = ['open', 'fixed', 'accepted'];
  var MANUAL_KEYS = DATA.manualStatusKeys || Object.keys(DATA.manualStatuses || {});
  var MANUAL_LABELS = DATA.manualStatuses || {};
  var state = {};
  var comments = {};
  var manualState = {};
  var known = {};
  var knownManual = {};
  var rows = {};
  var rowMeta = {};
  var manualRows = {};
  var note = document.getElementById('io-note');
  function setNote(text) { if (note) { note.textContent = text || ''; } }
  function allowedStatus(value) { return STATUSES.indexOf(value) !== -1; }
  function allowedManualStatus(value) { return MANUAL_KEYS.indexOf(value) !== -1; }
  Object.keys(DATA.statuses || {}).forEach(function (id) { state[id] = DATA.statuses[id]; });
  DATA.findings.forEach(function (f) { known[f.id] = true; });
  DATA.manual = DATA.manual || [];
  DATA.manual.forEach(function (m) {
    knownManual[m.id] = true;
    manualState[m.id] = allowedManualStatus(m.status) ? m.status : (MANUAL_KEYS[0] || 'manual');
  });
  try {
    var saved = JSON.parse(localStorage.getItem(STORE_KEY) || 'null');
    if (saved && typeof saved === 'object') {
      if (saved.statuses && typeof saved.statuses === 'object') {
        Object.keys(saved.statuses).forEach(function (id) {
          if (known[id] && allowedStatus(saved.statuses[id])) { state[id] = saved.statuses[id]; }
        });
      }
      if (saved.comments && typeof saved.comments === 'object') {
        Object.keys(saved.comments).forEach(function (id) {
          if (known[id] && typeof saved.comments[id] === 'string') { comments[id] = saved.comments[id]; }
        });
      }
      if (saved.manual && typeof saved.manual === 'object') {
        Object.keys(saved.manual).forEach(function (id) {
          if (knownManual[id] && allowedManualStatus(saved.manual[id])) { manualState[id] = saved.manual[id]; }
        });
      }
    }
  } catch (e) {}
  function saveDraft() {
    try { localStorage.setItem(STORE_KEY, JSON.stringify({ statuses: state, comments: comments, manual: manualState })); } catch (e) {}
  }
  function effectiveStatus(f) { return allowedStatus(state[f.id]) ? state[f.id] : 'open'; }
  function effectiveManualStatus(m) { return allowedManualStatus(manualState[m.id]) ? manualState[m.id] : m.status; }
  function flatStatuses() {
    var out = {};
    DATA.findings.forEach(function (f) { out[f.id] = effectiveStatus(f); });
    DATA.manual.forEach(function (m) { out[m.id] = effectiveManualStatus(m); });
    return out;
  }
  function updatePreview() {
    document.getElementById('preview').textContent = JSON.stringify(flatStatuses(), null, 2);
  }
  function syncControls() {
    DATA.findings.forEach(function (f) {
      var row = rows[f.id];
      if (!row) { return; }
      row.select.value = effectiveStatus(f);
      row.input.value = comments[f.id] || '';
    });
    DATA.manual.forEach(function (m) {
      var row = manualRows[m.id];
      if (row) { row.select.value = effectiveManualStatus(m); }
    });
  }
  function downloadFile(name, text, mime) {
    var blob = new Blob([text], { type: mime || 'application/json' });
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
  }
  function downloadJson(name, text) {
    downloadFile(name, text, 'application/json');
  }
  function copyText(text, ok, fail) {
    function fallback() {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      var copied = false;
      try { copied = document.execCommand('copy'); } catch (e) {}
      ta.remove();
      if (copied) { ok(); } else if (fail) { fail(); }
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(ok, fallback);
    } else {
      fallback();
    }
  }
  function findingPayload(f) {
    return {
      id: f.id,
      severity: f.severity,
      domain: f.domain,
      title: f.title,
      object: f.object,
      recommendation: f.recommendation,
      status: effectiveStatus(f),
      comment: comments[f.id] || ''
    };
  }
  function updateProgress() {
    var done = 0;
    DATA.manual.forEach(function (m) {
      if (effectiveManualStatus(m) !== m.status) { done++; }
    });
    var el = document.getElementById('progress');
    if (el) { el.textContent = 'Заполнено ' + done + ' из ' + DATA.manual.length; }
  }
  function applyDirty() {
    DATA.findings.forEach(function (f) {
      var meta = rowMeta[f.id];
      if (!meta) { return; }
      var initial = (DATA.statuses && DATA.statuses[f.id]) || 'open';
      var dirty = effectiveStatus(f) !== initial || (comments[f.id] || '') !== '';
      meta.tr.classList.toggle('dirty', dirty);
    });
    DATA.manual.forEach(function (m) {
      var meta = manualRows[m.id];
      if (!meta) { return; }
      meta.tr.classList.toggle('dirty', effectiveManualStatus(m) !== m.status);
    });
  }
  var tbody = document.querySelector('#tbl tbody');
  if (!DATA.findings.length) {
    var empty = document.createElement('tr');
    var emptyCell = document.createElement('td');
    emptyCell.colSpan = 6;
    emptyCell.textContent = 'Находок нет: все проверки в норме.';
    empty.appendChild(emptyCell);
    tbody.appendChild(empty);
  }
  DATA.findings.forEach(function (f) {
    var tr = document.createElement('tr');
    tr.setAttribute('data-row-id', f.id);
    var tdId = document.createElement('td');
    var code = document.createElement('code');
    code.textContent = f.id;
    tdId.appendChild(code);
    tr.appendChild(tdId);
    var tdSev = document.createElement('td');
    tdSev.className = 'sev-' + f.severity;
    tdSev.textContent = f.severity;
    tr.appendChild(tdSev);
    var tdTitle = document.createElement('td');
    var strong = document.createElement('strong');
    strong.textContent = f.title;
    tdTitle.appendChild(strong);
    if (f.domainLabel) {
      var dom = document.createElement('div');
      dom.className = 'formula';
      dom.textContent = f.domainLabel;
      tdTitle.appendChild(dom);
    }
    if (f.object) {
      var obj = document.createElement('div');
      obj.className = 'formula';
      obj.textContent = f.object;
      tdTitle.appendChild(obj);
    }
    tr.appendChild(tdTitle);
    var tdStatus = document.createElement('td');
    var select = document.createElement('select');
    select.setAttribute('data-id', f.id);
    STATUSES.forEach(function (st) {
      var opt = document.createElement('option');
      opt.value = st;
      opt.textContent = (DATA.statusLabels && DATA.statusLabels[st]) || st;
      select.appendChild(opt);
    });
    select.value = effectiveStatus(f);
    select.addEventListener('change', function () {
      state[f.id] = select.value;
      saveDraft();
      updatePreview();
      applyDirty();
      applyFilters();
    });
    tdStatus.appendChild(select);
    tr.appendChild(tdStatus);
    var tdComment = document.createElement('td');
    var input = document.createElement('input');
    input.type = 'text';
    input.setAttribute('data-id', f.id);
    input.placeholder = 'Комментарий (черновик)';
    input.value = comments[f.id] || '';
    input.addEventListener('input', function () {
      comments[f.id] = input.value;
      saveDraft();
      applyDirty();
    });
    tdComment.appendChild(input);
    tr.appendChild(tdComment);
    var tdCopy = document.createElement('td');
    var copyBtn = document.createElement('button');
    copyBtn.type = 'button';
    copyBtn.className = 'mini';
    copyBtn.setAttribute('data-copy', f.id);
    copyBtn.textContent = 'Копировать';
    copyBtn.addEventListener('click', function () {
      copyText(JSON.stringify(findingPayload(f), null, 2), function () {
        copyBtn.textContent = 'Скопировано';
        setNote('Находка ' + f.id + ' скопирована в буфер (JSON)');
        setTimeout(function () { copyBtn.textContent = 'Копировать'; }, 1500);
      }, function () {
        setNote('Не удалось скопировать находку ' + f.id + ': буфер обмена недоступен');
      });
    });
    tdCopy.appendChild(copyBtn);
    tr.appendChild(tdCopy);
    tbody.appendChild(tr);
    rows[f.id] = { select: select, input: input };
    rowMeta[f.id] = { tr: tr };
  });
  var manualBody = document.querySelector('#manual-tbl tbody');
  if (manualBody) {
    if (!DATA.manual.length) {
      var mEmpty = document.createElement('tr');
      var mEmptyCell = document.createElement('td');
      mEmptyCell.colSpan = 5;
      mEmptyCell.textContent = 'Ручных пунктов нет.';
      mEmpty.appendChild(mEmptyCell);
      manualBody.appendChild(mEmpty);
    }
    DATA.manual.forEach(function (m) {
      var tr = document.createElement('tr');
      tr.setAttribute('data-manual-row', m.id);
      var tdLayer = document.createElement('td');
      tdLayer.textContent = m.layerLabel || m.layer;
      tr.appendChild(tdLayer);
      var tdItem = document.createElement('td');
      var strong = document.createElement('strong');
      strong.textContent = m.item;
      tdItem.appendChild(strong);
      if (m.why) {
        var why = document.createElement('div');
        why.className = 'formula';
        why.textContent = m.why;
        tdItem.appendChild(why);
      }
      tr.appendChild(tdItem);
      var tdWhere = document.createElement('td');
      tdWhere.textContent = m.where || '';
      tr.appendChild(tdWhere);
      var tdExpect = document.createElement('td');
      tdExpect.textContent = m.expect || '';
      tr.appendChild(tdExpect);
      var tdStatus = document.createElement('td');
      var select = document.createElement('select');
      select.setAttribute('data-manual-id', m.id);
      MANUAL_KEYS.forEach(function (st) {
        var opt = document.createElement('option');
        opt.value = st;
        opt.textContent = MANUAL_LABELS[st] || st;
        select.appendChild(opt);
      });
      select.value = effectiveManualStatus(m);
      select.addEventListener('change', function () {
        manualState[m.id] = select.value;
        saveDraft();
        updatePreview();
        updateProgress();
        applyDirty();
      });
      tdStatus.appendChild(select);
      tr.appendChild(tdStatus);
      manualBody.appendChild(tr);
      manualRows[m.id] = { tr: tr, select: select };
    });
  }
  function uniqueDomains() {
    var seen = {};
    var out = [];
    DATA.findings.forEach(function (f) {
      var key = f.domain || '';
      if (!seen[key]) { seen[key] = true; out.push({ key: key, label: f.domainLabel || key }); }
    });
    return out;
  }
  function fillSelect(id, items, firstLabel) {
    var sel = document.getElementById(id);
    if (!sel) { return; }
    var first = document.createElement('option');
    first.value = '';
    first.textContent = firstLabel;
    sel.appendChild(first);
    items.forEach(function (it) {
      var opt = document.createElement('option');
      opt.value = it.key;
      opt.textContent = it.label;
      sel.appendChild(opt);
    });
  }
  fillSelect('filter-domain', uniqueDomains(), 'Все домены');
  fillSelect('filter-severity', [
    { key: 'critical', label: 'критично' },
    { key: 'warning', label: 'внимание' },
    { key: 'info', label: 'к сведению' }
  ], 'Любая критичность');
  fillSelect('filter-effort', [
    { key: 'quick', label: 'быстро' },
    { key: 'mid', label: '≈1–2 ч' },
    { key: 'big', label: 'долго' }
  ], 'Любые трудозатраты');
  fillSelect('filter-status', [
    { key: 'open', label: (DATA.statusLabels && DATA.statusLabels.open) || 'open' },
    { key: 'fixed', label: (DATA.statusLabels && DATA.statusLabels.fixed) || 'fixed' },
    { key: 'accepted', label: (DATA.statusLabels && DATA.statusLabels.accepted) || 'accepted' }
  ], 'Любой статус');
  var SEV_ORDER = { critical: 0, warning: 1, info: 2 };
  var EFFORT_ORDER = { quick: 0, mid: 1, big: 2 };
  function applyFilters() {
    var domain = document.getElementById('filter-domain');
    var severity = document.getElementById('filter-severity');
    var effort = document.getElementById('filter-effort');
    var status = document.getElementById('filter-status');
    var sortBy = document.getElementById('sort-by');
    var fDomain = domain ? domain.value : '';
    var fSeverity = severity ? severity.value : '';
    var fEffort = effort ? effort.value : '';
    var fStatus = status ? status.value : '';
    DATA.findings.forEach(function (f) {
      var meta = rowMeta[f.id];
      if (!meta) { return; }
      var match = (!fDomain || f.domain === fDomain)
        && (!fSeverity || f.severity === fSeverity)
        && (!fEffort || f.effortClass === fEffort)
        && (!fStatus || effectiveStatus(f) === fStatus);
      meta.tr.style.display = match ? '' : 'none';
    });
    var sort = sortBy ? sortBy.value : 'severity';
    var sorted = DATA.findings.slice().sort(function (a, b) {
      var cmp = 0;
      if (sort === 'domain') {
        cmp = String(a.domainLabel || a.domain).localeCompare(String(b.domainLabel || b.domain), 'ru');
      } else if (sort === 'effort') {
        cmp = (EFFORT_ORDER[a.effortClass] === undefined ? 9 : EFFORT_ORDER[a.effortClass])
          - (EFFORT_ORDER[b.effortClass] === undefined ? 9 : EFFORT_ORDER[b.effortClass]);
      } else if (sort === 'status') {
        cmp = effectiveStatus(a).localeCompare(effectiveStatus(b));
      } else if (sort === 'title') {
        cmp = String(a.title).localeCompare(String(b.title), 'ru');
      } else {
        cmp = (SEV_ORDER[a.severity] === undefined ? 9 : SEV_ORDER[a.severity])
          - (SEV_ORDER[b.severity] === undefined ? 9 : SEV_ORDER[b.severity]);
      }
      if (cmp === 0) { cmp = a.id.localeCompare(b.id); }
      return cmp;
    });
    sorted.forEach(function (f) {
      if (rowMeta[f.id]) { tbody.appendChild(rowMeta[f.id].tr); }
    });
    applyDirty();
  }
  ['filter-domain', 'filter-severity', 'filter-effort', 'filter-status', 'sort-by'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) { el.addEventListener('change', applyFilters); }
  });
  var bulkApply = document.getElementById('bulk-apply');
  if (bulkApply) {
    bulkApply.addEventListener('click', function () {
      var bulkSel = document.getElementById('bulk-status');
      var bulkStatus = bulkSel ? bulkSel.value : '';
      if (!allowedStatus(bulkStatus)) {
        setNote('Выберите статус для массового действия');
        return;
      }
      var changed = 0;
      DATA.findings.forEach(function (f) {
        var meta = rowMeta[f.id];
        if (!meta || meta.tr.style.display === 'none') { return; }
        state[f.id] = bulkStatus;
        changed++;
      });
      syncControls();
      saveDraft();
      updatePreview();
      applyFilters();
      applyDirty();
      setNote('Применено находок: ' + changed);
    });
  }
  function csvCell(value) {
    var v = String(value === null || value === undefined ? '' : value).replace(/\r\n?/g, '\n');
    if (v !== '' && /^[=+\-@\t]/.test(v)) { v = "'" + v; }
    if (/[;\n"]/.test(v)) { v = '"' + v.replace(/"/g, '""') + '"'; }
    return v;
  }
  function buildCsv() {
    var lines = [['section', 'id', 'severity', 'domain', 'title', 'effort', 'status', 'comment'].join(';')];
    DATA.findings.forEach(function (f) {
      lines.push([
        'finding',
        f.id,
        f.severity,
        f.domainLabel || f.domain,
        f.title,
        f.effort,
        effectiveStatus(f),
        comments[f.id] || ''
      ].map(csvCell).join(';'));
    });
    DATA.manual.forEach(function (m) {
      lines.push([
        'manual',
        m.id,
        '',
        m.layerLabel || m.layer,
        m.item,
        '',
        effectiveManualStatus(m),
        ''
      ].map(csvCell).join(';'));
    });
    return '\uFEFF' + lines.join('\r\n') + '\r\n';
  }
  var exportCsv = document.getElementById('export-csv');
  if (exportCsv) {
    exportCsv.addEventListener('click', function () {
      downloadFile('editor-statuses.csv', buildCsv(), 'text/csv;charset=utf-8');
      setNote('CSV сохранён: editor-statuses.csv');
    });
  }
  var copyLink = document.getElementById('copy-link');
  if (copyLink) {
    copyLink.addEventListener('click', function () {
      copyText(location.href, function () {
        setNote('Ссылка скопирована');
      }, function () {
        setNote('Не удалось скопировать ссылку: буфер обмена недоступен');
      });
    });
  }
  syncControls();
  updatePreview();
  updateProgress();
  applyFilters();
  document.getElementById('export').addEventListener('click', function () {
    downloadJson('statuses.json', JSON.stringify(flatStatuses(), null, 2) + '\n');
  });
  document.getElementById('export-draft').addEventListener('click', function () {
    downloadJson('editor-draft.json', JSON.stringify({ statuses: state, comments: comments, manual: manualState }, null, 2) + '\n');
  });
  function applyImport(raw) {
    var parsed;
    try {
      parsed = JSON.parse(raw);
    } catch (e) {
      setNote('Не удалось прочитать JSON: ' + e.message);
      return;
    }
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      setNote('Ожидается объект id → статус или черновик редактора');
      return;
    }
    var importedStatuses = {};
    var importedComments = {};
    var importedManual = {};
    if (parsed.statuses && typeof parsed.statuses === 'object' && !Array.isArray(parsed.statuses)) {
      importedStatuses = parsed.statuses;
      if (parsed.comments && typeof parsed.comments === 'object' && !Array.isArray(parsed.comments)) {
        importedComments = parsed.comments;
      }
      if (parsed.manual && typeof parsed.manual === 'object' && !Array.isArray(parsed.manual)) {
        importedManual = parsed.manual;
      }
    } else {
      importedStatuses = parsed;
    }
    var applied = 0;
    var commentApplied = 0;
    var skipped = 0;
    Object.keys(importedStatuses).forEach(function (id) {
      if (known[id] && allowedStatus(importedStatuses[id])) {
        state[id] = importedStatuses[id];
        applied++;
      } else if (knownManual[id] && allowedManualStatus(importedStatuses[id])) {
        manualState[id] = importedStatuses[id];
        applied++;
      } else {
        skipped++;
      }
    });
    Object.keys(importedManual).forEach(function (id) {
      if (knownManual[id] && allowedManualStatus(importedManual[id])) {
        manualState[id] = importedManual[id];
        applied++;
      } else {
        skipped++;
      }
    });
    Object.keys(importedComments).forEach(function (id) {
      if (!known[id] || typeof importedComments[id] !== 'string') {
        skipped++;
        return;
      }
      comments[id] = importedComments[id];
      commentApplied++;
    });
    syncControls();
    saveDraft();
    updatePreview();
    updateProgress();
    applyFilters();
    setNote('Загружено статусов: ' + applied
      + (commentApplied ? ', комментариев: ' + commentApplied : '')
      + (skipped ? ', пропущено: ' + skipped : ''));
  }
  var importInput = document.getElementById('import');
  importInput.addEventListener('change', function () {
    var file = importInput.files && importInput.files[0];
    if (!file) { return; }
    var reader = new FileReader();
    reader.onload = function () {
      applyImport(String(reader.result || ''));
      importInput.value = '';
    };
    reader.onerror = function () {
      setNote('Не удалось прочитать файл');
      importInput.value = '';
    };
    reader.readAsText(file);
  });
  document.getElementById('reset').addEventListener('click', function () {
    try { localStorage.removeItem(STORE_KEY); } catch (e) {}
    location.reload();
  });
  document.getElementById('copy-command').addEventListener('click', function () {
    var text = DATA.command || '';
    copyText(text, function () {
      setNote('Команда скопирована');
    }, function () {
      setNote('Не удалось скопировать команду: буфер обмена недоступен');
    });
  });
})();
JS;

    $h = 'elv_report_h';
    $out = [];
    $out[] = '<!doctype html><html lang="ru"><head><meta charset="utf-8">';
    $out[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
    $out[] = '<meta name="robots" content="noindex, nofollow">';
    $out[] = '<title>Редактор статусов находок — отчёт по снимку</title>';
    $out[] = '<style>' . $css . '</style></head><body><div class="wrap">';
    $out[] = '<h1>Редактор статусов находок</h1>';
    $out[] = '<div class="card"><p class="formula">Этот файл — рабочий компаньон отчёта: сам <code>report.html</code> остаётся неизменяемым аудит-артефактом без JS. '
        . 'Выберите статус каждой находки и отметьте ручной чек-лист, затем скачайте <code>statuses.json</code> '
        . '(плоская карта <code>id → статус</code>) или CSV и передайте <code>statuses.json</code> в <code>make-report.php --statuses=</code>. '
        . 'Черновик с комментариями и статусами ручных пунктов хранится в localStorage этого отчёта; '
        . 'кнопка «Скачать черновик» сохраняет его в <code>editor-draft.json</code> (в <code>statuses.json</code> комментарии не попадают). '
        . 'Загрузить можно как <code>statuses.json</code>, так и <code>editor-draft.json</code>: известные id и допустимые статусы применяются, остальные пропускаются.</p>';
    $out[] = '<p class="formula">Команда пересборки: <code id="command">' . $h($command) . '</code></p>';
    $out[] = '<div class="toolbar"><button type="button" class="primary" id="export">Скачать statuses.json</button>'
        . '<button type="button" id="export-draft">Скачать черновик</button>'
        . '<button type="button" id="export-csv">Скачать CSV</button>'
        . '<label class="btn">Загрузить statuses.json / черновик<input type="file" id="import" accept=".json,application/json"></label>'
        . '<button type="button" id="copy-command">Скопировать команду</button>'
        . '<button type="button" id="copy-link">Скопировать ссылку</button>'
        . '<button type="button" id="reset">Сбросить черновик</button>'
        . '<span class="formula ok" id="io-note"></span></div></div>';
    $out[] = '<div class="card"><h2>Находки</h2>';
    $out[] = '<div class="filters">'
        . '<label>Домен<select id="filter-domain"></select></label>'
        . '<label>Критичность<select id="filter-severity"></select></label>'
        . '<label>Трудозатраты<select id="filter-effort"></select></label>'
        . '<label>Статус<select id="filter-status"></select></label>'
        . '<label>Сортировка<select id="sort-by">'
        . '<option value="severity">по критичности</option>'
        . '<option value="domain">по домену</option>'
        . '<option value="effort">по трудозатратам</option>'
        . '<option value="status">по статусу</option>'
        . '<option value="title">по названию</option>'
        . '</select></label></div>';
    $out[] = '<div class="toolbar"><label class="formula" for="bulk-status">Массово для видимых находок:</label>'
        . '<select id="bulk-status" style="width:auto"><option value="">статус…</option>'
        . '<option value="open">открыт</option><option value="fixed">исправлен</option>'
        . '<option value="accepted">принят: решено не исправлять</option></select>'
        . '<button type="button" class="mini" id="bulk-apply">Применить к видимым</button></div>';
    $out[] = '<table id="tbl"><thead><tr><th>ID</th><th>Критичность</th><th>Находка</th><th>Статус</th><th>Комментарий</th><th>Jira</th></tr></thead><tbody></tbody></table></div>';
    $out[] = '<div class="card"><h2>Ручной чек-лист</h2>'
        . '<p class="formula">Отмечено вручную: <span class="progress" id="progress">Заполнено 0 из ' . count($manual) . '</span>. '
        . 'Статусы пунктов сохраняются в черновике и <code>statuses.json</code>.</p>'
        . '<table id="manual-tbl"><thead><tr><th>Слой</th><th>Пункт</th><th>Где смотреть</th><th>Норма</th><th>Статус</th></tr></thead><tbody></tbody></table></div>';
    $out[] = '<div class="card"><h2>statuses.json</h2><p class="formula">Предпросмотр файла, который скачается кнопкой выше:</p><pre id="preview"></pre></div>';
    $out[] = '<script type="application/json" id="editor-data">' . $json . '</script>';
    $out[] = '<script>' . "\n" . $js . "\n" . '</script>';
    $out[] = '</div></body></html>';

    return implode("\n", $out) . "\n";
}

function elv_report_count_files(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $count = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $count++;
        }
    }
    return $count;
}

/**
 * @param array<string,mixed> $manifest
 * @param array<string,mixed>|null $runtime
 * @return array<string,mixed>
 */
function elv_report_build(array $manifest, ?array $runtime, ?string $ddl, string $dir, ?array $external = null): array
{
    $b = new ElvReportBuilder();
    $counts = is_array($manifest['counts'] ?? null) ? $manifest['counts'] : [];
    $runtimeCounts = is_array($runtime['security']['counts'] ?? null) ? $runtime['security']['counts'] : [];
    $lighthouse = elv_report_lighthouse_load($dir);
    $serverState = elv_report_server_load($dir);

    // Контекст провайдеров проверок: факты снимка, без сборщика и без записи.
    $ctx = [
        'manifest' => $manifest,
        'runtime' => $runtime,
        'ddl' => $ddl,
        'dir' => $dir,
        'external' => $external,
        'counts' => $counts,
        'runtime_counts' => $runtimeCounts,
        'lighthouse' => $lighthouse,
        'server_state' => $serverState,
    ];

    // 1. Безопасность: галки панели — report/checks-security.php.
    elv_report_apply_checks($b, elv_report_provider_checks('security', $ctx));

    // 2. Индексация: robots.txt и карта сайта — report/checks-indexing.php.
    elv_report_apply_checks($b, elv_report_provider_checks('indexing', $ctx));

    // 3. Файлы и веб-сервер — report/checks-files.php.
    elv_report_apply_checks($b, elv_report_provider_checks('files', $ctx));

    // 4. Код проекта: живое дерево вне снимка — report/checks-code.php.
    elv_report_apply_checks($b, elv_report_provider_checks('code', $ctx));

    // 5. bitrix/.settings.php и PHP-настройки — report/checks-settings-php.php.
    elv_report_apply_checks($b, elv_report_provider_checks('settings_php', $ctx));

    // 6. Агенты — report/checks-agents.php.
    elv_report_apply_checks($b, elv_report_provider_checks('agents', $ctx));

    // 7. События — report/checks-events.php.
    elv_report_apply_checks($b, elv_report_provider_checks('events', $ctx));

    // 8. Кеш — report/checks-cache.php.
    elv_report_apply_checks($b, elv_report_provider_checks('cache', $ctx));

    // 9. Шаблон. Активный шаблон нужен и сводке findings.json, поэтому
    // считается здесь, а провайдер получает готовое значение.
    $activeTemplate = null;
    foreach (($runtime['sites'] ?? []) as $site) {
        if (!empty($site['ACTIVE_TEMPLATE'])) {
            $activeTemplate = (string)$site['ACTIVE_TEMPLATE'];
            break;
        }
    }
    if ($activeTemplate === null && is_array($manifest['runtime'] ?? null)) {
        $activeTemplate = $manifest['runtime']['active_template'] ?? null;
    }
    // Нет строки в b_site_template — Bitrix берёт .default. Это норма,
    // а не «шаблон не найден» (рецензия 15.12.2026).
    if ($activeTemplate === null) {
        $activeTemplate = '.default';
    }
    $ctx['active_template'] = $activeTemplate;
    elv_report_apply_checks($b, elv_report_provider_checks('template', $ctx));

    // 10. База данных — report/checks-db.php; счётчик таблиц нужен сводке.
    $dbTables = (int)($counts['db_tables'] ?? 0);
    elv_report_apply_checks($b, elv_report_provider_checks('db', $ctx));

    // 11. Магазин: заказы, оплата, доставка, каталог, обмен с 1С —
    // report/checks-shop.php. Домен появляется только при модулях sale/catalog.
    elv_report_apply_checks($b, elv_report_provider_checks('shop', $ctx));

    // 12. Счётчики безопасности — report/checks-security.php.
    elv_report_apply_checks($b, elv_report_provider_checks('security_extra', $ctx));

    // 13. Паспорт снимка: проверки домена — в report/checks-snapshot.php.
    elv_report_apply_checks($b, elv_report_provider_checks('snapshot', $ctx));

    // 14. PHP и ядро: проверки домена — в report/checks-infrastructure.php.
    elv_report_apply_checks($b, elv_report_provider_checks('infrastructure', $ctx));

    // 15. Внешний контур: проверки домена — в report/checks-external.php.
    elv_report_apply_checks($b, elv_report_provider_checks('external', $ctx));

    // 16. Серверные факты (opt-in data/server.json) — report/checks-server.php.
    elv_report_apply_checks($b, elv_report_provider_checks('server', $ctx));

    // 17. Ручные направления — report/checks-manual.php.
    elv_report_apply_checks($b, elv_report_provider_checks('manual', $ctx));

    // 18. Скорость (лабораторный Lighthouse) — report/checks-lighthouse.php.
    // Проверок и находок не добавляет: только отдельный блок отчёта.
    elv_report_apply_checks($b, elv_report_provider_checks('lighthouse', $ctx));

    // Зависимости: сколько связей у каждого модуля в снимке.
    $dependencies = [];
    $bump = static function (string $name, string $kind) use (&$dependencies): void {
        if ($name === '') {
            return;
        }
        if (!isset($dependencies[$name])) {
            $dependencies[$name] = ['name' => $name, 'agents' => 0, 'events_from' => 0, 'events_to' => 0, 'options' => 0];
        }
        $dependencies[$name][$kind]++;
    };
    if ($runtime !== null) {
        foreach (($runtime['agents']['by_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'agents');
            }
        }
        foreach (($runtime['events']['by_from_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'events_from');
            }
        }
        foreach (($runtime['events']['items'] ?? []) as $event) {
            $bump((string)($event['TO_MODULE_ID'] ?? ''), 'events_to');
        }
        foreach (($runtime['options']['total_by_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'options');
            }
        }
    }
    foreach ($dependencies as &$row) {
        $row['total'] = $row['agents'] + $row['events_from'] + $row['events_to'] + $row['options'];
    }
    unset($row);
    $dependencies = array_values($dependencies);
    usort($dependencies, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

    // Сводка.
    $summary = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($b->findings as $finding) {
        $summary[$finding['severity']] = ($summary[$finding['severity']] ?? 0) + 1;
    }
    $penalty = 0;
    foreach (ELV_REPORT_PENALTY as $severity => $weight) {
        $penalty += ($summary[$severity] ?? 0) * $weight;
    }
    $score = max(0, 100 - $penalty);
    $checksOk = 0;
    $coverage = [
        'checked' => 0,
        'total' => count($b->checks),
        'critical' => 0,
        'warning' => 0,
        'info' => 0,
        'pass' => 0,
        'no_data' => 0,
        'not_checked' => 0,
        'not_applicable' => 0,
    ];
    $domains = [];
    foreach ($b->checks as $check) {
        $status = (string)($check['status'] ?? '');
        $groupLabel = (string)($check['group'] ?? '');
        [$domainKey, $domainLabel] = elv_report_domain($groupLabel);
        if (!isset($domains[$domainKey])) {
            $domains[$domainKey] = [
                'domain' => $domainKey,
                'label' => $domainLabel,
                'checks' => 0,
                'checked' => 0,
                'pass' => 0,
                'no_data' => 0,
                'not_checked' => 0,
                'not_applicable' => 0,
                'critical' => 0,
                'warning' => 0,
                'info' => 0,
                'score' => null,
            ];
        }
        $domains[$domainKey]['checks']++;
        if ($status === 'pass') {
            $checksOk++;
            $domains[$domainKey]['pass']++;
        }
        if (isset($coverage[$status]) && in_array($status, [
            'critical', 'warning', 'info', 'pass', 'no_data', 'not_checked', 'not_applicable',
        ], true)) {
            $coverage[$status]++;
        }
        if (in_array($status, ['no_data', 'not_checked', 'not_applicable'], true)) {
            $domains[$domainKey][$status]++;
        } else {
            $coverage['checked']++;
            $domains[$domainKey]['checked']++;
        }
    }
    foreach ($b->findings as $finding) {
        $domainKey = (string)($finding['domain'] ?? '');
        if (!isset($domains[$domainKey])) {
            continue;
        }
        $severity = (string)$finding['severity'];
        if (isset($domains[$domainKey][$severity]) && in_array($severity, ['critical', 'warning', 'info'], true)) {
            $domains[$domainKey][$severity]++;
        }
    }
    foreach ($domains as &$domainRow) {
        if ((int)$domainRow['checked'] === 0) {
            // Непроверенный домен не «зелёный»: балла у него нет.
            $domainRow['score'] = null;
            continue;
        }
        $domainPenalty = 0;
        foreach (ELV_REPORT_PENALTY as $severity => $weight) {
            $domainPenalty += ($domainRow[$severity] ?? 0) * $weight;
        }
        $domainRow['score'] = max(0, 100 - $domainPenalty);
    }
    unset($domainRow);

    // Домены с наибольшим штрафом — первыми, чтобы «что чинить» было видно
    // без прокрутки; домены без штрафа — по алфавиту.
    usort($domains, static function (array $a, array $b): int {
        $penaltyOf = static function (array $row): int {
            $sum = 0;
            foreach (ELV_REPORT_PENALTY as $severity => $weight) {
                $sum += (int)($row[$severity] ?? 0) * (int)$weight;
            }
            return $sum;
        };
        $pa = $penaltyOf($a);
        $pb = $penaltyOf($b);
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        return strcmp((string)$a['label'], (string)$b['label']);
    });

    $applicable = max(0, count($b->checks) - (int)($coverage['not_applicable'] ?? 0));

    $report = [
        'format' => ELV_REPORT_FORMAT,
        'tools_version' => ELV_TOOLS_VERSION,
        'generated_at' => gmdate('c'),
        'snapshot' => [
            'format' => $manifest['format'] ?? null,
            'collected_at' => $manifest['collected_at'] ?? null,
            'docroot' => $manifest['docroot'] ?? null,
            'bitrix_version' => $manifest['bitrix_version'] ?? null,
            'php_version' => $manifest['php_version'] ?? null,
            'files' => (int)($manifest['files'] ?? 0),
            'code_bytes' => (int)($manifest['code_bytes'] ?? 0),
            'db_tables' => $dbTables,
            'db_schema' => $manifest['db_schema'] ?? null,
            'runtime' => $runtime !== null,
            'active_template' => $activeTemplate,
        ],
        'summary' => [
            'score' => $score,
            'penalty' => $penalty,
            'critical' => $summary['critical'] ?? 0,
            'warning' => $summary['warning'] ?? 0,
            'info' => $summary['info'] ?? 0,
            'checks' => count($b->checks),
            'checks_ok' => $checksOk,
            'applicable' => $applicable,
            'passed' => $checksOk,
            'coverage' => $coverage,
        ],
        'domains' => array_values($domains),
        'checks' => $b->checks,
        'findings' => $b->findings,
        'manual' => [
            'layers' => elv_report_manual_layers(),
            'items' => elv_report_manual_checklist(
                !empty($serverState['valid']) && is_array($serverState['data'] ?? null)
                    ? $serverState['data']
                    : null,
                $runtime,
                $b->checks
            ),
        ],
        'dependencies' => $dependencies,
        'notes' => [
            'Оценка: 100 − 15×критично − 5×внимание − 1×к сведению, не ниже 0. Это не «рейтинг сайта», а сводка найденного. no_data и not_checked штраф не дают, поэтому оценку смотрите вместе с покрытием: сколько проверок реально выполнено.',
            'Индекс зависимостей: число связей модуля в снимке — агенты + события (входящие и исходящие) + опции. Чем больше, тем дороже ошибка в модуле.',
            'Время NEXT_EXEC агентов хранится в часовом поясе сервера, поэтому просрочка по нему не считается: проверяются только RETRY_COUNT и режим cron.',
            'Отчёт ничего не исправляет и не пишет в БД: автофикс не входит в снимок.',
            'Домен, последствие и трудозатраты в карточке находки — ориентир для ручной работы: часы по домену, а не замер. Уточняйте под проект; команда «Как перепроверить» — минимальная проверка после исправления.',
            'Ручной чек-лист — то, что снимок не проверяет полностью: сервер, обновления, сценарии, интеграции, права и ПДн. Часть пунктов получает статус по автоматическим проверкам, но окончательную картину (лицензию, реальное письмо, RPS, тестовую оплату, документы) подтверждает человек. Пункт «вручную» проверяется в админке или браузере, «не проверялось» требует доступа к серверу. Отметку о выполнении ставит человек: отчёт её не выдумывает. Список прикладывается к акту.',
        ],
    ];
    if ($lighthouse !== null) {
        $report['lighthouse'] = $lighthouse;
    }
    $report['ai_summary'] = elv_report_ai_summary($report);

    return $report;
}

/**
 * Короткая выжимка отчёта для ИИ-аналитика: 1–2 абзаца фактов (версия,
 * шаблон, счётчики, покрытие, главные находки). Собирается из готового
 * отчёта, а не пишется руками; попадает в findings.json и manifest.json.
 *
 * @param array<string,mixed> $report
 */
function elv_report_ai_summary(array $report): string
{
    $snap = is_array($report['snapshot'] ?? null) ? $report['snapshot'] : [];
    $sum = is_array($report['summary'] ?? null) ? $report['summary'] : [];
    $cov = is_array($sum['coverage'] ?? null) ? $sum['coverage'] : [];
    $findings = is_array($report['findings'] ?? null) ? $report['findings'] : [];
    $version = trim((string)($snap['bitrix_version'] ?? ''));
    $php = trim((string)($snap['php_version'] ?? ''));
    $template = trim((string)($snap['active_template'] ?? ''));
    $first = 'Сайт на 1С-Битрикс' . ($version !== '' ? ' ' . $version : ' (версия не определена)')
        . ($php !== '' ? ', PHP ' . $php : '')
        . ($template !== '' ? ', активный шаблон ' . $template : '')
        . '. В снимке: файлов ' . (int)($snap['files'] ?? 0)
        . ', таблиц БД ' . (int)($snap['db_tables'] ?? 0)
        . '. Оценка ' . (int)($sum['score'] ?? 0) . '/100: критично '
        . (int)($sum['critical'] ?? 0) . ', внимание ' . (int)($sum['warning'] ?? 0)
        . ', к сведению ' . (int)($sum['info'] ?? 0) . '. Покрытие: проверено '
        . (int)($cov['checked'] ?? 0) . ' из ' . (int)($cov['total'] ?? ($sum['checks'] ?? 0)) . ' проверок'
        . ((int)($cov['no_data'] ?? 0) > 0 || (int)($cov['not_checked'] ?? 0) > 0
            ? ', нет данных ' . (int)($cov['no_data'] ?? 0)
                . ', не проверялось ' . (int)($cov['not_checked'] ?? 0)
            : '')
        . '.';

    $top = [];
    foreach ($findings as $finding) {
        $severity = (string)($finding['severity'] ?? '');
        if (!in_array($severity, ['critical', 'warning'], true)) {
            continue;
        }
        $top[] = ($severity === 'critical' ? 'критично' : 'внимание') . ': '
            . (string)($finding['title'] ?? '');
        if (count($top) >= 5) {
            break;
        }
    }
    $second = $top !== []
        ? 'Главные находки (' . count($top) . ' из ' . (int)(($sum['critical'] ?? 0) + ($sum['warning'] ?? 0)) . '): '
            . implode('; ', $top) . '.'
        : 'Критичных находок и предупреждений нет.';

    return $first . "\n\n" . $second;
}

/**
 * @param array<string,mixed> $report
 * @param array<string,string> $statuses id находки => open|fixed|accepted
 * @param list<array{href:string,label:string,download?:bool}> $links ссылки на артефакты для подвала
 */
function elv_report_render_html(array $report, array $statuses = [], array $links = []): string
{
    $h = 'elv_report_h';
    $statuses = elv_report_normalize_statuses($statuses);
    $statusLabels = elv_report_registry_statuses();
    $snap = $report['snapshot'];
    $sum = $report['summary'];
    $findings = $report['findings'];
    $checks = $report['checks'];
    $deps = $report['dependencies'];
    $lighthouse = is_array($report['lighthouse'] ?? null) ? $report['lighthouse'] : null;
    $score = (int)$sum['score'];

    usort($findings, static function (array $a, array $b): int {
        $order = ['critical' => 0, 'warning' => 1, 'info' => 2];
        return ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9);
    });
    $hasStatuses = $statuses !== [];
    $statusCounts = ['open' => 0, 'fixed' => 0, 'accepted' => 0];
    if ($hasStatuses) {
        foreach ($findings as $finding) {
            $st = $statuses[(string)($finding['id'] ?? '')] ?? 'open';
            if (!isset($statusLabels[$st])) {
                $st = 'open';
            }
            $statusCounts[$st]++;
        }
    }

    $groups = [];
    foreach ($checks as $check) {
        $groups[$check['group']][] = $check;
    }

    $css = <<<'CSS'
:root{--ink:#1c2430;--muted:#5b6776;--line:#dfe5ec;--bg:#f5f7fa;--card:#fff;--accent:#2b6cb0;--crit:#b42318;--warn:#b54708;--info:#456;--ok:#1c7c46}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 "Segoe UI",system-ui,-apple-system,Arial,sans-serif;font-variant-numeric:tabular-nums}
th,td,.counts b,.score b,.hero-score b,.formula{font-variant-numeric:tabular-nums}
.wrap{max-width:1060px;margin:0 auto;padding:32px 20px 56px}
header.page-head{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:28px 30px}
.eyebrow{margin:0 0 6px;color:var(--muted);font-size:12px;letter-spacing:.12em;text-transform:uppercase}
h1{margin:0 0 8px;font-size:30px;line-height:1.2}
.lede{margin:0;color:var(--muted)}
.chips{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 0;padding:0;list-style:none}
.chips li{border:1px solid var(--line);border-radius:999px;padding:4px 11px;font-size:13px;color:var(--muted);background:#fbfcfe}
nav.toc{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;gap:8px 14px;margin:18px 0 22px;padding:8px 12px;background:var(--bg);border-bottom:1px solid var(--line);font-size:14px}
nav.toc a{color:var(--accent);text-decoration:none;border-bottom:1px solid transparent}
nav.toc a:hover{border-color:currentColor}
section,.finding,.full-report{scroll-margin-top:64px}
section:target,.finding:target{outline:2px solid var(--accent);outline-offset:2px}
.finding:hover{border-color:#b9c9dc;box-shadow:0 2px 10px rgba(28,36,48,.07)}
tr:hover td{background:#f8fafc}
details.group summary:hover{background:#f3f7fb}
.to-top{position:fixed;right:18px;bottom:18px;z-index:6;display:inline-block;padding:7px 12px;border:1px solid var(--line);border-radius:999px;background:var(--card);color:var(--accent);text-decoration:none;font-size:13px;box-shadow:0 2px 8px rgba(28,36,48,.08)}
.to-top:hover{border-color:var(--accent)}
section{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:24px 26px;margin:0 0 18px}
section h2{margin:0 0 14px;font-size:20px}
.hero{display:flex;gap:22px;align-items:flex-start;background:linear-gradient(135deg,#f7fbff,#eef6ff);border:1px solid #c9ddf2;border-radius:14px;padding:20px 24px;margin:14px 0 0}
.hero-score{display:flex;align-items:baseline;gap:6px;min-width:120px}
.hero-score b{font-size:46px;line-height:1;font-weight:700}
.hero-score small{color:var(--muted)}
.hero-text{flex:1;min-width:240px}
.hero-line{margin:0 0 4px}
.hero-note{margin:0 0 10px;color:var(--muted);font-size:14px}
.hero-top3 ol{margin:6px 0 0;padding-left:20px}
.hero-top3 li{margin:4px 0}
.exec-summary{border-left:4px solid var(--accent)}
.exec-summary p{margin:6px 0}
.summary{display:flex;flex-wrap:wrap;gap:26px;align-items:center}
.score{display:flex;align-items:baseline;gap:6px;min-width:150px}
.score b{font-size:52px;line-height:1;font-weight:700}
.score small{color:var(--muted)}
.score-bar{flex:1;min-width:220px}
.bar{height:10px;border-radius:999px;background:#e8edf3;overflow:hidden}
.bar span{display:block;height:100%;background:var(--accent)}
.counts{display:flex;flex-wrap:wrap;gap:10px;margin:14px 0 0;padding:0;list-style:none}
.counts li{border-radius:10px;padding:8px 12px;font-size:14px;border:1px solid var(--line)}
.counts .c{border-color:#f3c2bd;background:#fff4f3;color:var(--crit)}
.counts .w{border-color:#f5d6a8;background:#fff8ee;color:var(--warn)}
.counts .i{border-color:#d7dde5;background:#f7f9fb;color:var(--info)}
.counts .o{border-color:#c7e3d2;background:#f2faf5;color:var(--ok)}
.formula{margin:14px 0 0;color:var(--muted);font-size:13px}
.finding{border:1px solid var(--line);border-left-width:4px;border-radius:10px;padding:16px 18px;margin:0 0 14px;background:#fff}
.finding.sev-critical{border-left-color:var(--crit)}
.finding.sev-warning{border-left-color:var(--warn)}
.finding.sev-info{border-left-color:#98a2b3}
.finding h3{margin:0 0 10px;font-size:17px}
.finding-id{color:var(--muted);font-size:12px;font-weight:400;margin-left:6px;white-space:nowrap}
.finding.status-fixed{border-left-color:var(--ok);background:#fbfefc}
.finding.status-accepted{border-left-color:#7a869a;background:#fbfcfd}
.reg-status{display:inline-block;margin:0 8px 0 0;padding:1px 8px;border-radius:999px;font-size:12px;border:1px solid var(--line);vertical-align:middle}
.reg-status.reg-open{background:#fff8ee;color:var(--warn);border-color:#f5d6a8}
.reg-status.reg-fixed{background:#f2faf5;color:var(--ok);border-color:#c7e3d2}
.reg-status.reg-accepted{background:#f7f9fb;color:#475467;border-color:#d7dde5}
.full-report{margin:16px 0 0;padding:14px 16px;border:1px solid #c9d8ea;border-radius:10px;background:#f7fbff}
.full-report h3{margin:0 0 8px;font-size:15px}
.full-report ol{margin:0;padding-left:1.4em}
.full-report li{margin:5px 0;font-size:14px}
.full-report .warn-note{margin:10px 0 0;padding:8px 10px;border-left:4px solid var(--warn);background:#fff8ee;border-radius:0 6px 6px 0;font-size:13px}
.badge{display:inline-block;margin-right:8px;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;vertical-align:middle}
.badge.sev-critical,.sev-critical .badge{background:#fff4f3;color:var(--crit);border:1px solid #f3c2bd}
.badge.sev-warning,.sev-warning .badge{background:#fff8ee;color:var(--warn);border:1px solid #f5d6a8}
.badge.sev-info,.sev-info .badge{background:#f2f4f7;color:#475467;border:1px solid #d7dde5}
.badge.st-pass{background:#f2faf5;color:var(--ok);border:1px solid #c7e3d2}
.badge.st-no_data{background:#f5f7fa;color:#5b6776;border:1px dashed #98a2b3}
.badge.st-not_checked{background:#fafbfc;color:#7a869a;border:1px dotted #b6c0cc}
.badge.st-not_applicable{background:#f5f7fa;color:#98a2b3;border:1px solid var(--line)}
dl.meta{display:grid;grid-template-columns:150px 1fr;gap:6px 14px;margin:0;font-size:14px}
dl.meta dt{color:var(--muted)}
dl.meta dd{margin:0}
code{background:#f4f6f9;border:1px solid #e6ebf1;border-radius:5px;padding:1px 5px;font:13px/1.4 Consolas,Menlo,monospace;word-break:break-word}
details.group{border:1px solid var(--line);border-radius:10px;margin:0 0 10px;background:#fcfdfe}
details.group summary{cursor:pointer;padding:11px 14px;font-weight:600;list-style:none}
details.group summary::-webkit-details-marker{display:none}
details.group summary span{float:right;color:var(--muted);font-weight:400}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:8px 10px;border-top:1px solid var(--line);vertical-align:top}
th{background:#f7f9fb;color:var(--muted);font-weight:600}
td.st{white-space:nowrap;font-weight:600}
td.st.ok{color:var(--ok)}
td.st.fail{color:var(--warn)}
td.st.critical{color:var(--crit)}
td.st.info{color:var(--muted)}
td.st.nodata{color:#5b6776;font-weight:600;background:repeating-linear-gradient(135deg,#f3f6fa 0 4px,#e1e8f0 4px 8px);border-left:3px dashed #7a869a}
td.st.notchk{color:#64748b;font-weight:600;background:radial-gradient(#cbd5df 1px,transparent 1px);background-size:6px 6px;border-left:3px dotted #98a2b3}
td.st.na{color:#98a2b3;font-weight:400}
td.st.skip{color:var(--muted);font-weight:400}
td.st.ok::before{content:"✓ ";color:var(--ok);font-weight:700}
td.st.fail::before{content:"⚠ ";color:var(--warn);font-weight:700}
td.st.critical::before{content:"✗ ";color:var(--crit);font-weight:700}
td.st.info::before{content:"ℹ ";color:var(--info);font-weight:700}
td.st.nodata::before{content:"? ";color:#5b6776;font-weight:700}
td.st.notchk::before{content:"○ ";color:#7a869a;font-weight:700}
td.st.na::before{content:"— ";color:#98a2b3;font-weight:700}
td.st.skip::before{content:"○ ";color:#98a2b3;font-weight:700}
.empty{color:var(--muted);margin:0}
.reason{color:var(--muted);font-size:13px;margin-top:4px}
h3.layer{margin:22px 0 8px;font-size:16px}
h3.layer span{float:right;color:var(--muted);font-weight:400;font-size:13px}
td.mark{width:64px;text-align:center;font-size:17px;color:#98a2b3}
table.manual th:nth-child(1){width:28%}table.manual th:nth-child(2){width:26%}table.manual th:nth-child(3){width:26%}table.manual th:nth-child(4){width:12%}table.manual th:nth-child(5){width:8%}
footer{color:var(--muted);font-size:13px;padding:0 4px}
footer p{margin:0 0 8px}
.cov{margin:16px 0 0;padding:14px 16px;border:1px solid var(--line);border-radius:10px;background:#fbfcfe}
.cov-head{margin:0 0 6px;font-size:14px}
.cov .bar{height:8px}
.cov-detail{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px;font-size:12px}
.cov-detail span{border:1px solid var(--line);border-radius:999px;padding:3px 10px;color:var(--muted);background:#fff}
.cov-detail .d-crit{border-color:#f3c2bd;color:var(--crit);background:#fff4f3}
.cov-detail .d-warn{border-color:#f5d6a8;color:var(--warn);background:#fff8ee}
.cov-detail .d-info{border-color:#d7dde5;color:var(--info);background:#f7f9fb}
.cov-detail .d-ok{border-color:#c7e3d2;color:var(--ok);background:#f2faf5}
.cov-detail .d-nodata{border-style:dashed}
.cov-detail .d-notchk{border-style:dotted}
.cov-detail .d-na{border-style:solid;color:#98a2b3}
.top3{margin:16px 0 0;padding:14px 16px;border:1px solid var(--line);border-radius:10px;background:#fffdf8}
.top3 h3{margin:0 0 8px;font-size:15px}
.top3 ol{margin:0;padding-left:1.4em}
.top3 li{margin:6px 0;font-size:14px}
.action-plan{border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin:0 0 14px;background:#fff}
.action-plan h3{margin:14px 0 6px;font-size:15px}
.action-plan h3:first-child{margin-top:0}
.action-plan ul{margin:0;padding-left:1.3em}
.action-plan li{margin:4px 0;font-size:14px}
.action-plan .qw{color:var(--ok);font-weight:600}
.action-plan .mid{color:var(--warn);font-weight:600}
.action-plan .big{color:var(--crit);font-weight:600}
.positives{border:1px solid #c7e3d2;border-radius:10px;padding:14px 16px;background:#f2faf5}
.positives h2{color:var(--ok);margin:0 0 10px}
.positives ul{margin:0;padding-left:1.3em}
.positives li{margin:4px 0;font-size:14px}
.risk-callout{border-left:4px solid var(--warn);background:#fff8ee;border-radius:0 8px 8px 0;padding:8px 12px;font-size:14px;line-height:1.5}
.risk-callout.sev-critical{border-left-color:var(--crit);background:#fff4f3}
.risk-callout.sev-warning{border-left-color:var(--warn);background:#fff8ee}
.risk-callout.sev-info{border-left-color:#98a2b3;background:#f7f9fb}
.risk-callout b{color:var(--ink)}
.legend{border:1px solid var(--line);border-radius:10px;padding:12px 16px;margin:0 0 18px;background:#fcfdfe}
.legend summary{cursor:pointer;font-weight:600}
.legend ul{list-style:none;padding:0;margin:10px 0 0}
.legend li{margin:6px 0;font-size:13px}
.glossary dl{display:grid;grid-template-columns:170px 1fr;gap:4px 12px;margin:10px 0 0;font-size:13px}
.glossary dt{font-weight:600;color:var(--ink)}
.glossary dd{margin:0}
.effort{display:inline-block;margin-right:8px;padding:1px 8px;border-radius:999px;font-size:12px;border:1px solid var(--line);color:var(--muted);background:#fff;vertical-align:middle}
.effort.quick{border-color:#c7e3d2;color:var(--ok);background:#f2faf5}
.effort.mid{border-color:#f5d6a8;color:var(--warn);background:#fff8ee}
.effort.big{border-color:#f3c2bd;color:var(--crit);background:#fff4f3}
.dom-ico{display:inline-block;margin-right:6px;font-size:1.05em;vertical-align:-2px}
.dom-bar{height:6px;width:90px;display:inline-block;vertical-align:middle;margin-right:6px}
@media (max-width:720px){header.page-head{padding:18px 16px}.hero{flex-direction:column;gap:12px}.hero-score{min-width:0}.hero-text{min-width:0}section{padding:18px 14px}.wrap{padding:20px 12px 44px}dl.meta{grid-template-columns:1fr}dl.meta dt{margin-top:8px}.summary{gap:16px}.glossary dl{grid-template-columns:1fr}nav.toc{gap:6px 10px;font-size:13px;padding:6px 8px}table{font-size:13px}th,td{padding:6px 7px}.counts li{font-size:13px}.to-top{right:10px;bottom:10px}}
@media print{
body{background:#fff}.wrap{max-width:none;padding:0}
section,header.page-head{border-color:#ccc;break-inside:avoid}
nav.toc{position:static;display:flex;flex-wrap:wrap;background:#fff;border:1px solid #ccc;border-radius:8px;padding:6px 10px;gap:6px 12px;font-size:12px;break-inside:avoid}
nav.toc a{color:#000}
details.group{break-inside:avoid}
details.group>*{display:block}
.to-top{display:none}
.badge,.counts li,.cov-detail span{background:#fff !important;color:#000 !important;border:1px solid #888 !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.badge.sev-critical,td.st.critical{color:#b42318 !important;border-color:#b42318 !important}
.badge.sev-warning,td.st.fail{color:#b54708 !important;border-color:#b54708 !important}
.badge.sev-info,td.st.info{color:#456 !important;border-color:#456 !important}
.badge.st-pass,td.st.ok{color:#1c7c46 !important;border-color:#1c7c46 !important}
td.st.nodata,td.st.notchk,td.st.na,td.st.skip{color:#555 !important;border-color:#555 !important;border-style:dashed !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
td.st.nodata{background:repeating-linear-gradient(135deg,#fff 0 3px,#d9dde3 3px 6px) !important}
td.st.notchk{background:radial-gradient(#c3c9d1 1px,transparent 1px) !important;background-size:5px 5px !important}
.finding{border-left-width:6px !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.finding.sev-critical{border-left-color:#b42318 !important}
.finding.sev-warning{border-left-color:#b54708 !important}
.finding.sev-info{border-left-color:#98a2b3 !important}
.top3,.legend,.cov,.action-plan,.positives,.risk-callout,.full-report,.hero,.exec-summary{break-inside:avoid}
.full-report{break-inside:avoid}
.hero{background:#fff;border-color:#999}
.exec-summary{break-after:page}
}
@media (prefers-reduced-motion:reduce){html{scroll-behavior:auto}*{transition:none!important;animation:none!important}}
CSS;

    if ($lighthouse !== null) {
        $css .= "\n" . elv_report_lighthouse_css();
    }

    $chips = [
        'Ядро: ' . ($snap['bitrix_version'] ?: '—'),
        'PHP: ' . ($snap['php_version'] ?: '—'),
        'Файлов кода: ' . (int)$snap['files'],
        'Таблиц: ' . (int)$snap['db_tables'],
        'Шаблон: ' . ($snap['active_template'] ?: '—'),
        'Собрано: ' . elv_report_date($snap['collected_at'] ? (string)$snap['collected_at'] : null),
    ];
    $out = [];
    $out[] = '<!doctype html><html lang="ru"><head><meta charset="utf-8">';
    $out[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
    $out[] = '<title>Срез конфигурации 1С-Битрикс — отчёт по снимку</title>';
    $out[] = '<style>' . $css . '</style></head><body><div class="wrap" id="top">';
    $out[] = '<header class="page-head">';
    $out[] = '<p class="eyebrow">Снимок проекта · срез конфигурации и карта проекта</p>';
    $out[] = '<h1>Срез конфигурации сайта на 1С-Битрикс</h1>';
    $out[] = '<p class="lede">' . $h($snap['docroot'] ?: 'DOCUMENT_ROOT не указан') . ' · сформировано ' . $h(elv_report_date((string)$report['generated_at'])) . '</p>';
    $out[] = '<ul class="chips">';
    foreach ($chips as $chip) {
        $out[] = '<li>' . $h($chip) . '</li>';
    }
    $out[] = '</ul></header>';

    // Hero-блок первого экрана: оценка, прохождение, покрытие и топ-3.
    $heroCov = is_array($sum['coverage'] ?? null) ? $sum['coverage'] : [];
    $heroTotal = (int)($heroCov['total'] ?? ($sum['checks'] ?? 0));
    $heroChecked = (int)($heroCov['checked'] ?? 0);
    $heroApplicable = (int)($sum['applicable'] ?? max(0, $heroTotal - (int)($heroCov['not_applicable'] ?? 0)));
    $heroPassed = (int)($sum['passed'] ?? ($sum['checks_ok'] ?? 0));
    $out[] = '<section class="hero" id="hero">';
    $out[] = '<div class="hero-score"><b>' . $score . '</b><small>из 100</small></div>';
    $out[] = '<div class="hero-text"><p class="hero-line"><strong>Пройдено ' . $heroPassed
        . ' из ' . $heroApplicable . ' применимых</strong> · Покрытие ' . $heroChecked
        . ' из ' . $heroTotal . '</p>';
    $out[] = '<p class="hero-note">Оценка по найденному, не рейтинг сайта.</p>';
    if ($findings !== []) {
        $out[] = '<div class="hero-top3"><span>Что чинить первым:</span><ol>';
        foreach (array_slice($findings, 0, 3) as $topFinding) {
            $out[] = '<li>' . elv_report_badge((string)$topFinding['severity']) . ' <b>'
                . $h($topFinding['title']) . '</b>' . elv_report_effort_badge((string)$topFinding['effort']) . '</li>';
        }
        $out[] = '</ol></div>';
    }
    $out[] = '</div></section>';

    $positivesHtml = elv_report_render_positives($checks);
    $actionPlanHtml = elv_report_render_action_plan($findings);
    $legendHtml = elv_report_render_legend();
    $glossaryHtml = elv_report_render_glossary();
    $toc = ['<a href="#summary">Сводка</a>'];
    if ($positivesHtml !== '') {
        $toc[] = '<a href="#positives">Что уже хорошо</a>';
    }
    if ($actionPlanHtml !== '') {
        $toc[] = '<a href="#action-plan">План работ</a>';
    }
    if ($lighthouse !== null) {
        $toc[] = '<a href="#lighthouse">Скорость</a>';
    }
    $toc[] = '<a href="#findings">Находки</a>';
    $toc[] = '<a href="#manual">Ручной чек-лист</a>';
    $toc[] = '<a href="#checks">Что проверялось</a>';
    $toc[] = '<a href="#deps">Зависимости</a>';
    $toc[] = '<a href="#passport">Паспорт снимка</a>';
    $out[] = '<nav class="toc">' . implode('', $toc) . '</nav>';

    // Выжимка для ИИ: 1–2 абзаца фактов из отчёта.
    $aiSummary = trim((string)($report['ai_summary'] ?? ''));
    if ($aiSummary !== '') {
        $out[] = '<section id="ai-summary"><h2>Кратко для ИИ</h2>';
        foreach (preg_split('/\n\s*\n/', $aiSummary) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $out[] = '<p class="formula">' . $h($paragraph) . '</p>';
            }
        }
        $out[] = '</section>';
    }

    // Сводка.
    $critN = (int)$sum['critical'];
    $warnN = (int)$sum['warning'];
    $infoN = (int)$sum['info'];
    $scoreFormula = '100 − 15×критично − 5×внимание − 1×к сведению = ' . $score;
    $scoreCalc = 'max(0, 100 − 15×' . $critN . ' − 5×' . $warnN . ' − 1×' . $infoN . ') = max(0, 100 − '
        . (15 * $critN) . ' − ' . (5 * $warnN) . ' − ' . $infoN . ') = ' . $score;
    $out[] = '<section id="summary"><h2>Сводка</h2><div class="summary">';
    $out[] = '<div class="score"><b>' . $score . '</b><small>из 100</small></div>';
    $out[] = '<div class="score-bar"><div class="bar"><span style="width:' . $score . '%"></span></div>';
    $out[] = '<p class="formula">Проверок: ' . (int)$sum['checks'] . ', в норме: ' . (int)$sum['checks_ok'] . '. Штраф: ' . (int)$sum['penalty'] . '.</p>';
    $out[] = '<p class="formula score-formula">' . $h($scoreFormula) . '<br>' . $h($scoreCalc) . '</p></div></div>';
    $out[] = '<ul class="counts">';
    $out[] = '<li class="c">критичных находок: <b>' . $critN . '</b></li>';
    $out[] = '<li class="w">находок «внимание»: <b>' . $warnN . '</b></li>';
    $out[] = '<li class="i">находок «к сведению»: <b>' . $infoN . '</b></li>';
    $out[] = '<li class="o">проверок в норме: <b>' . (int)$sum['checks_ok'] . '</b> из ' . (int)$sum['checks'] . '</li>';
    $out[] = '</ul>';
    if ($hasStatuses) {
        $out[] = '<ul class="counts status-counts">';
        $out[] = '<li>открыто находок: <b>' . $statusCounts['open'] . '</b></li>';
        $out[] = '<li class="o">исправлено находок: <b>' . $statusCounts['fixed'] . '</b></li>';
        $out[] = '<li>принято находок: <b>' . $statusCounts['accepted'] . '</b></li>';
        $out[] = '</ul>';
    }
    $cov = is_array($sum['coverage'] ?? null) ? $sum['coverage'] : [];
    $covTotal = (int)($cov['total'] ?? ($sum['checks'] ?? 0));
    $covChecked = (int)($cov['checked'] ?? 0);
    $covPct = $covTotal > 0 ? (int)round($covChecked / $covTotal * 100) : 0;
    $out[] = '<div class="cov" id="coverage"><p class="cov-head"><strong>Покрытие: проверено ' . $covChecked
        . ' из ' . $covTotal . ' (' . $covPct . '%)</strong> — доля проверок, которые реально выполнены. '
        . 'Остальные не считаются «нормой».</p>';
    $out[] = '<div class="bar"><span style="width:' . $covPct . '%"></span></div>';
    $out[] = '<div class="cov-detail">';
    $out[] = '<span class="d-crit">✗ критично: <b>' . (int)($cov['critical'] ?? 0) . '</b> проверок</span>';
    $out[] = '<span class="d-warn">⚠ внимание: <b>' . (int)($cov['warning'] ?? 0) . '</b> проверок</span>';
    $out[] = '<span class="d-info">ℹ к сведению: <b>' . (int)($cov['info'] ?? 0) . '</b> проверок</span>';
    $out[] = '<span class="d-ok">✓ в норме: <b>' . (int)($cov['pass'] ?? ($sum['checks_ok'] ?? 0)) . '</b> проверок</span>';
    $out[] = '<span class="d-nodata">? нет данных: <b>' . (int)($cov['no_data'] ?? 0) . '</b> проверок</span>';
    $out[] = '<span class="d-notchk">○ не проверялось: <b>' . (int)($cov['not_checked'] ?? 0) . '</b> проверок</span>';
    $out[] = '<span class="d-na">— не применимо: <b>' . (int)($cov['not_applicable'] ?? 0) . '</b> проверок</span>';
    $out[] = '</div></div>';
    if ($findings !== []) {
        $out[] = '<div class="top3"><h3>Что чинить первым</h3><ol>';
        foreach (array_slice($findings, 0, 3) as $topFinding) {
            $out[] = '<li>' . elv_report_badge((string)$topFinding['severity']) . ' <b>'
                . $h($topFinding['title']) . '</b>' . elv_report_effort_badge((string)$topFinding['effort']) . '</li>';
        }
        $out[] = '</ol></div>';
    }
    $noDataChecks = [];
    foreach ($checks as $check) {
        if (($check['status'] ?? '') === 'no_data') {
            $noDataChecks[] = $check;
        }
    }
    if ($noDataChecks !== []) {
        $fullActions = [
            1 => [
                'label' => 'Пересобрать снимок свежим <code>export-runtime.php</code> (разделы tree, code, db, core.hashes, agents.crontab)',
                'count' => 0,
            ],
            2 => [
                'label' => 'Запустить сборку с <code>--url=</code> или <code>check-external.php --url=…</code> (внешний контур)',
                'count' => 0,
            ],
            3 => [
                'label' => 'Собрать PHP-настройки из веб-процесса через <code>elv-audit.php</code>',
                'count' => 0,
            ],
            4 => [
                'label' => 'Разобраться с датой сборки ядра (<code>SM_VERSION_DATE</code>)',
                'count' => 0,
            ],
        ];
        foreach ($noDataChecks as $check) {
            $cid = (string)($check['id'] ?? '');
            $action = 0;
            if (str_starts_with($cid, 'http.')) {
                $action = 2;
            } elseif (in_array($cid, ['php.web_version', 'php.opcache', 'php.display_errors', 'php.session'], true)) {
                $action = 3;
            } elseif ($cid === 'core.age') {
                $action = 4;
            } elseif (str_starts_with($cid, 'tree.') || str_starts_with($cid, 'code.')
                || str_starts_with($cid, 'db.') || in_array($cid, ['core.hashes', 'agents.crontab'], true)) {
                $action = 1;
            }
            if ($action > 0) {
                $fullActions[$action]['count']++;
            }
        }
        $noDataTotal = count($noDataChecks);
        $covered = array_sum(array_column($fullActions, 'count'));
        $remaining = $noDataTotal - $covered;
        $out[] = '<div class="full-report" id="full-report"><h3>Как получить полный отчёт</h3>';
        $out[] = '<p class="formula">Проверок «нет данных»: ' . $noDataTotal
            . '. Часть из них закрывают действия ниже:</p><ol>';
        foreach ($fullActions as $action) {
            if ($action['count'] <= 0) {
                continue;
            }
            $out[] = '<li>' . $action['label'] . ' — <b>' . $action['count'] . '</b> проверок</li>';
        }
        $out[] = '</ol>';
        if ($covered > 0) {
            $out[] = '<p class="formula">Эти действия закрывают <b>' . $covered . ' из ' . $noDataTotal
                . '</b> проверок «нет данных».'
                . ($remaining > 0 ? ' Ещё ' . $remaining . ' — причина видна в разделе «Что проверялось».' : '')
                . '</p>';
        } else {
            $out[] = '<p class="formula">Эти действия не закрывают текущие проверки «нет данных»: их причины видны в разделе «Что проверялось».</p>';
        }
        $out[] = '<p class="warn-note"><b>Важно:</b> статусы проверок не меняются, а после пересборки оценка может снизиться: '
            . 'сейчас <code>no_data</code> не штрафует, а новые находки — штрафуют.</p></div>';
    }
    $out[] = '<p class="formula">' . $h($report['notes'][0]) . '</p>';
    $domainRows = is_array($report['domains'] ?? null) ? $report['domains'] : [];
    if ($domainRows !== []) {
        $out[] = '<h3>По доменам</h3><table><thead><tr><th scope="col">Домен</th><th scope="col">Проверок</th><th scope="col">Проверено</th><th scope="col">В норме</th>'
            . '<th scope="col">Нет данных</th><th scope="col">Не проверялось</th><th scope="col">Не применимо</th><th scope="col">Покрытие</th><th scope="col">Балл</th></tr></thead><tbody>';
        foreach ($domainRows as $row) {
            $domChecks = (int)$row['checks'];
            $domChecked = (int)$row['checked'];
            $domPct = $domChecks > 0 ? (int)round($domChecked / $domChecks * 100) : 0;
            $domScore = $row['score'] ?? null;
            $out[] = '<tr><td><span class="dom-ico">' . elv_report_group_icon((string)$row['label']) . '</span>'
                . $h((string)$row['label']) . '</td><td>' . $domChecks . '</td><td>'
                . $domChecked . '</td><td>' . (int)($row['pass'] ?? 0) . '</td><td>' . (int)$row['no_data'] . '</td><td>'
                . (int)$row['not_checked'] . '</td><td>' . (int)$row['not_applicable'] . '</td><td>'
                . '<div class="bar dom-bar"><span style="width:' . $domPct . '%"></span></div>'
                . $domChecked . ' из ' . $domChecks . '</td><td>'
                . ($domScore === null ? '—' : (string)(int)$domScore) . '</td></tr>';
        }
        $out[] = '</tbody></table>';
    }
    $out[] = '</section>';

    // Одностраничное резюме для печати в PDF.
    $out[] = '<section id="exec-summary" class="exec-summary"><h2>Резюме для руководителя</h2>';
    $out[] = '<p><b>Оценка: ' . $score . '/100</b> (штраф ' . (int)$sum['penalty'] . '). Пройдено '
        . $heroPassed . ' из ' . $heroApplicable . ' применимых проверок; покрытие '
        . $heroChecked . ' из ' . $heroTotal . '.</p>';
    $out[] = '<p>Критично: ' . $critN . ', внимание: ' . $warnN . ', к сведению: ' . $infoN
        . '. Оценка по найденному, не рейтинг сайта.</p>';
    if ($findings !== []) {
        $execTop = [];
        foreach (array_slice($findings, 0, 3) as $topFinding) {
            $execTop[] = $h($topFinding['title']);
        }
        $out[] = '<p><b>Что чинить первым:</b> ' . implode('; ', $execTop) . '.</p>';
    }
    $out[] = '<p class="formula">Версия инструментов: ' . $h(ELV_TOOLS_VERSION) . '.</p></section>';

    $out[] = $legendHtml;
    if ($positivesHtml !== '') {
        $out[] = $positivesHtml;
    }
    if ($actionPlanHtml !== '') {
        $out[] = $actionPlanHtml;
    }
    if ($lighthouse !== null) {
        $out[] = elv_report_lighthouse_html($lighthouse);
    }

    // Находки.
    $out[] = '<section id="findings"><h2>Находки</h2>';
    $out[] = '<p class="formula">' . $h($report['notes'][4]) . '</p>';
    if ($findings === []) {
        $out[] = '<p class="empty">Находок нет: все проверки в норме.</p>';
    }
    foreach ($findings as $finding) {
        $severity = (string)$finding['severity'];
        $findingId = (string)($finding['id'] ?? '');
        $findingStatus = '';
        if ($hasStatuses) {
            $findingStatus = $statuses[$findingId] ?? 'open';
            if (!isset($statusLabels[$findingStatus])) {
                $findingStatus = 'open';
            }
        }
        $articleClass = 'finding sev-' . $severity . ($findingStatus !== '' ? ' status-' . $findingStatus : '');
        $out[] = '<article class="' . $h($articleClass) . '" id="finding-' . $h($findingId) . '">';
        $out[] = '<h3>' . elv_report_badge($severity) . elv_report_effort_badge((string)$finding['effort'])
            . $h($finding['title']) . ' <span class="finding-id">[' . $h($findingId) . ']</span></h3>';
        $out[] = '<dl class="meta">';
        if ($findingStatus !== '') {
            $out[] = '<dt>Статус</dt><dd><span class="reg-status reg-' . $h($findingStatus) . '">'
                . $h($statusLabels[$findingStatus]) . '</span></dd>';
        }
        $out[] = '<dt>Домен</dt><dd>' . $h(elv_report_domain((string)$finding['group'])[1]) . '</dd>';
        if ($finding['object'] !== '') {
            $out[] = '<dt>Объект</dt><dd><code>' . $h($finding['object']) . '</code></dd>';
        }
        $out[] = '<dt>Доказательство</dt><dd>' . $h($finding['evidence']) . '</dd>';
        $out[] = '<dt>Что будет, если не чинить</dt><dd><div class="risk-callout sev-' . $h($severity)
            . '"><b>⚠ Риск:</b> ' . $h($finding['effect']) . '</div></dd>';
        $out[] = '<dt>Что сделать</dt><dd>' . $h($finding['recommendation']) . '</dd>';
        $out[] = '<dt>Трудозатраты</dt><dd>' . $h($finding['effort']) . '</dd>';
        $out[] = '<dt>Как перепроверить</dt><dd>' . $h($finding['recheck']) . '</dd>';
        $out[] = '</dl></article>';
    }
    $out[] = '</section>';

    // Ручной чек-лист: то, что автоматика не проверяет.
    $manual = $report['manual'] ?? ['layers' => [], 'items' => []];
    $manualItems = is_array($manual['items'] ?? null) ? $manual['items'] : [];
    $manualStatusesAllowed = elv_report_manual_statuses();
    foreach ($manualItems as &$manualItem) {
        if (!is_array($manualItem)) {
            continue;
        }
        $manualItemId = (string)($manualItem['id'] ?? '');
        if ($manualItemId !== '' && isset($statuses[$manualItemId])
            && in_array($statuses[$manualItemId], $manualStatusesAllowed, true)) {
            $manualItem['status'] = $statuses[$manualItemId];
        }
        if (!in_array((string)($manualItem['status'] ?? ''), $manualStatusesAllowed, true)) {
            $manualItem['status'] = 'manual';
        }
    }
    unset($manualItem);
    $manualByLayer = [];
    foreach ($manualItems as $item) {
        $manualByLayer[(string)$item['layer']][] = $item;
    }
    $manualStatusCounts = [
        'manual' => 0, 'not_checked' => 0, 'pass' => 0, 'warning' => 0,
        'critical' => 0, 'info' => 0, 'no_data' => 0, 'not_applicable' => 0,
    ];
    foreach ($manualItems as $item) {
        $manualStatus = (string)($item['status'] ?? '');
        if (isset($manualStatusCounts[$manualStatus])) {
            $manualStatusCounts[$manualStatus]++;
        }
    }
    $manualSummary = 'вручную — ' . $manualStatusCounts['manual']
        . ', нужен доступ к серверу — ' . $manualStatusCounts['not_checked'];
    foreach (['pass', 'warning', 'critical', 'info', 'no_data', 'not_applicable'] as $manualStatusKey) {
        if ($manualStatusCounts[$manualStatusKey] > 0) {
            $manualSummary .= ', ' . elv_report_st_label($manualStatusKey) . ' — '
                . $manualStatusCounts[$manualStatusKey];
        }
    }
    $out[] = '<section id="manual"><h2>Ручной чек-лист</h2>';
    $out[] = '<p class="formula">Пунктов: ' . count($manualItems) . ' (' . $manualSummary
        . '). ' . $h($report['notes'][5]) . '</p>';
    foreach (($manual['layers'] ?? []) as $layerKey => $layerLabel) {
        $items = $manualByLayer[$layerKey] ?? [];
        if ($items === []) {
            continue;
        }
        $out[] = '<h3 class="layer">' . $h($layerLabel) . ' <span>' . count($items) . '</span></h3>';
        $out[] = '<table class="manual"><thead><tr><th scope="col">Что смотреть</th><th scope="col">Где смотреть</th><th scope="col">Норма</th><th scope="col">Статус</th><th scope="col">Отметка</th></tr></thead><tbody>';
        foreach ($items as $item) {
            $status = (string)($item['status'] ?? '');
            $statusText = elv_report_manual_status_label($status);
            $statusClass = elv_report_manual_status_class($status);
            $out[] = '<tr><td>' . $h($item['item'] ?? '')
                . '<div class="reason">' . $h($item['why'] ?? '') . '</div></td>'
                . '<td>' . $h($item['where'] ?? '') . '</td>'
                . '<td>' . $h($item['expect'] ?? '') . '</td>'
                . '<td class="st ' . $h($statusClass) . '" aria-label="Статус пункта: ' . $h($statusText) . '">' . $h($statusText) . '</td>'
                . '<td class="mark">☐</td></tr>';
        }
        $out[] = '</tbody></table>';
    }
    $out[] = '</section>';

    // Что проверялось.
    $out[] = '<section id="checks"><h2>Что проверялось</h2>';
    $out[] = '<p class="formula">Видно не только «плохо», но и «проверено и в норме»: это отличает отчёт от списка претензий.</p>';
    foreach ($groups as $group => $groupChecks) {
        $ok = 0;
        foreach ($groupChecks as $check) {
            if (($check['status'] ?? '') === 'pass') {
                $ok++;
            }
        }
        $out[] = '<details class="group" open><summary><span class="dom-ico">' . elv_report_group_icon((string)$group)
            . '</span>' . $h($group) . ' <span>' . $ok . ' из ' . count($groupChecks) . '</span></summary>';
        $out[] = '<table><thead><tr><th scope="col">Проверка</th><th scope="col">Значение</th><th scope="col">Итог</th></tr></thead><tbody>';
        foreach ($groupChecks as $check) {
            $status = (string)($check['status'] ?? '');
            $statusClass = elv_report_td_class($status);
            $statusText = elv_report_st_label($status);
            $reason = (string)($check['reason'] ?? '');
            $out[] = '<tr><td>' . $h($check['label']) . '</td><td><code>' . $h($check['value']) . '</code>'
                . ($reason !== '' && $reason !== $check['value'] ? '<div class="reason">причина: ' . $h($reason) . '</div>' : '')
                . '</td><td class="st ' . $statusClass . '" aria-label="Статус проверки: ' . $h($statusText) . '">' . $h($statusText) . '</td></tr>';
        }
        $out[] = '</tbody></table></details>';
    }
    $out[] = '</section>';

    // Зависимости.
    $out[] = '<section id="deps"><h2>Индекс зависимостей</h2>';
    $out[] = '<p class="formula">' . $h($report['notes'][1]) . '</p>';
    if ($deps === []) {
        $out[] = '<p class="empty">Связей не найдено: настроечный слой пуст.</p>';
    } else {
        $out[] = '<table><thead><tr><th scope="col">Модуль</th><th scope="col">Агенты</th><th scope="col">События →</th><th scope="col">События ←</th><th scope="col">Опции</th><th scope="col">Всего</th></tr></thead><tbody>';
        foreach (array_slice($deps, 0, 15) as $dep) {
            $out[] = '<tr><td><code>' . $h($dep['name']) . '</code></td><td>' . (int)$dep['agents'] . '</td><td>' . (int)$dep['events_from'] . '</td><td>' . (int)$dep['events_to'] . '</td><td>' . (int)$dep['options'] . '</td><td><b>' . (int)$dep['total'] . '</b></td></tr>';
        }
        $out[] = '</tbody></table>';
    }
    $out[] = '</section>';

    // Паспорт снимка.
    $out[] = '<section id="passport"><h2>Паспорт снимка</h2><dl class="meta">';
    $passport = [
        'Формат снимка' => (string)($snap['format'] ?? '—'),
        'Собрано' => elv_report_date($snap['collected_at'] ? (string)$snap['collected_at'] : null),
        'Корень сайта' => (string)($snap['docroot'] ?? '—'),
        'Ядро' => (string)($snap['bitrix_version'] ?? '—'),
        'PHP' => (string)($snap['php_version'] ?? '—'),
        'Файлов кода' => (string)(int)$snap['files'],
        'Размер кода' => number_format(((int)$snap['code_bytes']) / 1048576, 2, '.', ' ') . ' МБ',
        'DDL' => (string)($snap['db_schema'] ?? 'не снималась') . ', таблиц: ' . (int)$snap['db_tables'],
        'Настроечный слой' => $snap['runtime'] ? 'есть (data/runtime.json)' : 'нет',
        'Активный шаблон' => (string)($snap['active_template'] ?? '—'),
        'Формат отчёта' => (string)$report['format'],
    ];
    foreach ($passport as $key => $value) {
        $out[] = '<dt>' . $h($key) . '</dt><dd>' . $h($value) . '</dd>';
    }
    $out[] = '</dl><p class="formula">' . $h($report['notes'][2]) . ' ' . $h($report['notes'][3]) . '</p></section>';

    $out[] = '<footer><p>Отчёт собран из файлов снимка: manifest.json, data/runtime.json, db_schema.sql, code/.';
    $out[] = 'Ничего не исправлялось и не записывалось в базу сайта.</p>';
    $out[] = '<p>data/findings.json — те же проверки и находки для машинной обработки. Версия инструментов: '
        . $h(ELV_TOOLS_VERSION) . '. <a href="#top">Наверх</a></p>';
    $out[] = '<p class="formula">💡 Нужен список задач для подрядчика? Сформируйте реестр работ: '
        . '<code>php make-report.php --snapshot=... --registry-csv=tasks.csv --registry-md=tasks.md</code></p>';
    if ($links !== []) {
        $linkItems = [];
        foreach ($links as $link) {
            if (!is_array($link) || trim((string)($link['href'] ?? '')) === '') {
                continue;
            }
            $label = (string)($link['label'] ?? $link['href']);
            $linkItems[] = '<a href="' . $h((string)$link['href']) . '"'
                . (!empty($link['download']) ? ' download' : '') . '>' . $h($label) . '</a>';
        }
        if ($linkItems !== []) {
            $out[] = '<p class="downloads"><b>Файлы отчёта:</b> ' . implode(' · ', $linkItems) . '</p>';
        }
    }
    $out[] = $glossaryHtml . '</footer>';
    $out[] = '<a class="to-top" href="#top" aria-label="Наверх">Наверх</a>';
    $out[] = '</div></body></html>';

    return implode("\n", $out) . "\n";
}

/**
 * Собирает отчёт по каталогу снимка.
 *
 * @param array<string,mixed>|null $manifest передаётся из make-snapshot.php, иначе читается manifest.json
 * @param array{html?:string|null,json?:string|null,no_html?:bool,statuses?:mixed,csv_dir?:string|null,registry_csv?:string|null,registry_md?:string|null} $options
 * @return array<string,mixed> отчёт (как записан в findings.json)
 */
function elv_report_generate(string $dir, ?array $manifest = null, array $options = []): array
{
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    if ($manifest === null) {
        $manifest = elv_report_read_json($dir . '/manifest.json');
        if ($manifest === null) {
            throw new RuntimeException('Не найден manifest.json в ' . $dir);
        }
    }
    $runtime = elv_report_read_json($dir . '/data/runtime.json');
    $externalPath = $options['external'] ?? ($dir . '/data/external.json');
    $external = $externalPath !== null && is_string($externalPath) ? elv_report_read_json($externalPath) : null;
    $ddl = is_file($dir . '/db_schema.sql') ? (string)file_get_contents($dir . '/db_schema.sql') : null;

    $report = elv_report_build($manifest, $runtime, $ddl, $dir, $external);
    $statuses = elv_report_normalize_statuses($options['statuses'] ?? null);

    $jsonPath = $options['json'] ?? ($dir . '/data/findings.json');
    if ($jsonPath !== null) {
        $jsonDir = dirname($jsonPath);
        if (!is_dir($jsonDir) && !mkdir($jsonDir, 0775, true) && !is_dir($jsonDir)) {
            throw new RuntimeException('Не удалось создать каталог для findings.json: ' . $jsonDir);
        }
        $json = json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new RuntimeException('Не удалось закодировать findings.json: ' . json_last_error_msg());
        }
        file_put_contents($jsonPath, $json . "\n");
    }

    $htmlPath = $options['html'] ?? ($dir . '/report.html');
    $htmlDir = dirname($htmlPath);

    // CSV-пакет: относительный --csv-dir считается от каталога report.html.
    $csvDir = null;
    $csvDirOption = isset($options['csv_dir']) && is_string($options['csv_dir'])
        ? trim($options['csv_dir'])
        : '';
    if ($csvDirOption !== '') {
        $isAbsolute = preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/])#', $csvDirOption) === 1;
        if ($isAbsolute) {
            $csvDir = rtrim(str_replace('\\', '/', $csvDirOption), '/');
        } else {
            $csvDir = rtrim(str_replace('\\', '/', $htmlDir), '/') . '/'
                . ltrim(str_replace('\\', '/', $csvDirOption), '/');
        }
        if (!is_dir($csvDir) && !mkdir($csvDir, 0775, true) && !is_dir($csvDir)) {
            throw new RuntimeException('Не удалось создать каталог для CSV: ' . $csvDir);
        }
        foreach (elv_report_csv_package($report) as $name => $content) {
            if (file_put_contents($csvDir . '/' . $name, $content) === false) {
                throw new RuntimeException('Не удалось записать CSV: ' . $csvDir . '/' . $name);
            }
        }
    }

    if (empty($options['no_html'])) {
        if (!is_dir($htmlDir) && !mkdir($htmlDir, 0775, true) && !is_dir($htmlDir)) {
            throw new RuntimeException('Не удалось создать каталог для report.html: ' . $htmlDir);
        }
        $links = [];
        $links[] = ['href' => 'report.doc', 'label' => 'report.doc', 'download' => true];
        if (is_file($htmlDir . '/report.pdf')) {
            $links[] = ['href' => 'report.pdf', 'label' => 'report.pdf', 'download' => false];
        }
        if ($jsonPath !== null && is_file($jsonPath)) {
            $links[] = [
                'href' => elv_report_relative_href($htmlDir, $jsonPath),
                'label' => 'findings.json',
                'download' => true,
            ];
        }
        $tasksSummary = null;
        if ($csvDir !== null && is_file($csvDir . '/summary.csv')) {
            $tasksSummary = $csvDir . '/summary.csv';
        } elseif (is_file($htmlDir . '/tasks/summary.csv')) {
            $tasksSummary = $htmlDir . '/tasks/summary.csv';
        }
        if ($tasksSummary !== null) {
            $tasksHref = elv_report_relative_href($htmlDir, $tasksSummary);
            $links[] = ['href' => $tasksHref, 'label' => $tasksHref, 'download' => true];
        }
        $links[] = ['href' => 'report-editor.html', 'label' => 'редактор статусов', 'download' => false];

        $html = elv_report_render_html($report, $statuses, $links);
        if (file_put_contents($htmlPath, $html) === false) {
            throw new RuntimeException('Не удалось записать report.html: ' . $htmlPath);
        }
        if (file_put_contents($htmlDir . '/report.doc', elv_report_doc_html($html)) === false) {
            throw new RuntimeException('Не удалось записать report.doc: ' . $htmlDir . '/report.doc');
        }
        $command = elv_report_rebuild_command($dir);
        if (file_put_contents($htmlDir . '/report-editor.html', elv_report_editor_html($report, $statuses, $command)) === false) {
            throw new RuntimeException('Не удалось записать report-editor.html: ' . $htmlDir . '/report-editor.html');
        }
    }

    if (!empty($options['registry_csv']) || !empty($options['registry_md'])) {
        $registryRows = elv_report_registry_rows($report, $statuses);
        if (!empty($options['registry_csv'])) {
            $path = (string)$options['registry_csv'];
            $registryDir = dirname($path);
            if (!is_dir($registryDir) && !mkdir($registryDir, 0775, true) && !is_dir($registryDir)) {
                throw new RuntimeException('Не удалось создать каталог для registry.csv: ' . $registryDir);
            }
            file_put_contents($path, elv_report_registry_csv($registryRows));
        }
        if (!empty($options['registry_md'])) {
            $path = (string)$options['registry_md'];
            $registryDir = dirname($path);
            if (!is_dir($registryDir) && !mkdir($registryDir, 0775, true) && !is_dir($registryDir)) {
                throw new RuntimeException('Не удалось создать каталог для registry.md: ' . $registryDir);
            }
            file_put_contents($path, elv_report_registry_md($registryRows, $report));
        }
    }

    return $report;
}

function elv_report_main(array $argv): int
{
    $options = ['snapshot' => null, 'html' => null, 'json' => null, 'no_html' => false, 'quiet' => false, 'registry_csv' => null, 'registry_md' => null, 'statuses' => null, 'external' => null, 'csv_dir' => null];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_report_usage();
            return 0;
        }
        if ($arg === '--quiet') {
            $options['quiet'] = true;
            continue;
        }
        if ($arg === '--no-html') {
            $options['no_html'] = true;
            continue;
        }
        if (str_starts_with($arg, '--snapshot=')) {
            $options['snapshot'] = substr($arg, strlen('--snapshot='));
            continue;
        }
        if (str_starts_with($arg, '--html=')) {
            $options['html'] = substr($arg, strlen('--html='));
            continue;
        }
        if (str_starts_with($arg, '--external=')) {
            $options['external'] = substr($arg, strlen('--external='));
            continue;
        }
        if (str_starts_with($arg, '--json=')) {
            $options['json'] = substr($arg, strlen('--json='));
            continue;
        }
        if (str_starts_with($arg, '--registry-csv=')) {
            $options['registry_csv'] = substr($arg, strlen('--registry-csv='));
            continue;
        }
        if (str_starts_with($arg, '--registry-md=')) {
            $options['registry_md'] = substr($arg, strlen('--registry-md='));
            continue;
        }
        if (str_starts_with($arg, '--statuses=')) {
            $options['statuses'] = substr($arg, strlen('--statuses='));
            continue;
        }
        if (str_starts_with($arg, '--csv-dir=')) {
            $options['csv_dir'] = substr($arg, strlen('--csv-dir='));
            continue;
        }
        elv_report_fail('Неизвестный аргумент: ' . $arg . ' (см. --help)', 2);
    }
    if ($options['snapshot'] === null) {
        elv_report_usage();
        ;return 2;
    }
    try {
        $options['statuses'] = elv_report_registry_parse_statuses($options['statuses']);
    } catch (Throwable $e) {
        elv_report_fail($e->getMessage(), 2);
        return 2;
    }
    $dir = realpath($options['snapshot']);
    if ($dir === false || !is_file($dir . '/manifest.json')) {
        elv_report_fail('Каталог снимка не найден или в нём нет manifest.json: ' . $options['snapshot'], 3);
    }

    try {
        $report = elv_report_generate($dir, null, $options);
    } catch (Throwable $e) {
        elv_report_fail($e->getMessage(), 4);
        return 4;
    }

    if (!$options['quiet']) {
        $sum = $report['summary'];
        $htmlPath = $options['html'] ?? ($dir . '/report.html');
        $jsonPath = $options['json'] ?? ($dir . '/data/findings.json');
        $htmlInfo = empty($options['no_html'])
            ? 'report.html (' . number_format((int)@filesize($htmlPath) / 1024, 1, '.', ' ') . ' КБ)'
            : 'HTML пропущен';
        fwrite(STDOUT, 'Отчёт: ' . $htmlInfo . '; findings.json; оценка ' . $sum['score'] . '/100'
            . ' (критично ' . $sum['critical'] . ', внимание ' . $sum['warning'] . ', к сведению ' . $sum['info']
            . '; проверок ' . $sum['checks'] . ', в норме ' . $sum['checks_ok'] . ")\n");
        fwrite(STDOUT, 'JSON: ' . $jsonPath . "\n");
        if (!empty($options['registry_csv'])) {
            fwrite(STDOUT, 'Реестр CSV: ' . $options['registry_csv'] . "\n");
        }
        if (!empty($options['registry_md'])) {
            fwrite(STDOUT, 'Реестр Markdown: ' . $options['registry_md'] . "\n");
        }
        if (!empty($options['csv_dir'])) {
            fwrite(STDOUT, 'CSV-пакет: ' . $options['csv_dir'] . "\n");
        }
    }
    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_report_main($argv ?? []));
}
