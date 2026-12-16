<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Код проекта»: живое дерево вне снимка.
 *
 *   elv_report_checks_code(array $ctx): array
 *
 * Снимок служебные пути не копирует, поэтому проверяем данные runtime:
 * раздел `tree` — служебные пути в корне (`exposed`), подозрительные вызовы
 * в `local/` (`code`) и размер `init.php` (`init`). Нет раздела — `no_data`,
 * а не «чисто».
 */

function elv_report_checks_code(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];
    if ($runtime === null) {
        return $checks;
    }

    $tree = is_array($runtime['tree'] ?? null) ? $runtime['tree'] : [];

    $exposed = is_array($tree['exposed'] ?? null) ? $tree['exposed'] : null;
    if ($exposed === null) {
        $checks[] = [
            'id' => 'code.exposed',
            'group' => 'Код проекта',
            'label' => 'Служебные пути в корне: данные получены',
            'value' => 'нет данных: раздел tree.exposed отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела tree',
        ];
    } else {
        $found = is_array($exposed['found'] ?? null) ? $exposed['found'] : [];
        $closed = !empty($exposed['closed_by_htaccess']);
        $names = [];
        $details = [];
        foreach ($found as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = (string)($item['name'] ?? '');
            $names[] = $name;
            $details[] = $name
                . ' (' . (int)($item['files'] ?? 0) . ' файлов, '
                . elv_report_size((int)($item['bytes'] ?? 0))
                . (!empty($item['truncated']) ? ', обход прерван' : '') . ')';
        }
        $checks[] = [
            'id' => 'code.exposed',
            'group' => 'Код проекта',
            'label' => 'Служебных путей в корне нет',
            'value' => $names === [] ? 'нет' : implode(', ', $names),
            'ok' => $names === [],
            'severity' => $closed ? 'info' : 'warning',
            'finding' => [
                'title' => 'В корне сайта лежат служебные файлы',
                'object' => implode(', ', $names),
                'evidence' => implode('; ', $details)
                    . '; .htaccess ' . ($closed ? 'упоминает эти имена' : 'не закрывает их'),
                'recommendation' => 'Убрать каталог контроля версий и .env из веб-доступного корня: перенести выше docroot или удалить. Если оставить нельзя — закрыть правилом в .htaccess и проверить ответ 404.',
                'recheck' => 'Открыть в браузере /.git/HEAD и /.env — должно быть 404 или 403',
            ],
        ];
    }

    $code = is_array($tree['code'] ?? null) ? $tree['code'] : null;
    if ($code === null) {
        $checks[] = [
            'id' => 'code.suspicious',
            'group' => 'Код проекта',
            'label' => 'Код в local/: данные получены',
            'value' => 'нет данных: раздел tree.code отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела tree',
        ];
    } elseif (empty($code['present'])) {
        $checks[] = [
            'id' => 'code.suspicious',
            'group' => 'Код проекта',
            'label' => 'Подозрительных вызовов в local/ нет',
            'value' => 'каталога local/ нет — проверять нечего',
            'ok' => true,
            'severity' => 'warning',
            'status' => 'not_applicable',
        ];
    } else {
        $hits = is_array($code['matches'] ?? null) ? $code['matches'] : [];
        $filesWithHits = (int)($code['files_with_hits'] ?? 0);
        $calls = 0;
        $samples = [];
        foreach ($hits as $match) {
            if (!is_array($match)) {
                continue;
            }
            $tokens = is_array($match['tokens'] ?? null) ? $match['tokens'] : [];
            $parts = [];
            foreach ($tokens as $token => $count) {
                $parts[] = $token . ' ×' . (int)$count;
                $calls += (int)$count;
            }
            $samples[] = (string)($match['path'] ?? '') . ': ' . implode(', ', $parts);
        }
        $value = $filesWithHits === 0
            ? 'вызовов нет, файлов: ' . (int)($code['scanned'] ?? 0)
            : 'файлов: ' . $filesWithHits . ', вызовов: ' . $calls
                . (!empty($code['truncated']) ? ' (список частичный)' : '');
        $checks[] = [
            'id' => 'code.suspicious',
            'group' => 'Код проекта',
            'label' => 'В local/ нет eval, base64_decode и gzinflate',
            'value' => $value,
            'ok' => $filesWithHits === 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'В local/ есть eval, base64_decode или gzinflate',
                'object' => 'local/',
                'evidence' => implode('; ', array_slice($samples, 0, 5)),
                'recommendation' => 'Проверить каждый файл: в штатном коде эти вызовы редки. Если файл не знаком — сверить дату изменения с журналом доступа и запустить проверку целостности в панели «Безопасность».',
                'recheck' => 'grep -RnE "\\b(eval|base64_decode|gzinflate)\\s*\\(" local/',
            ],
        ];
    }

    $init = is_array($tree['init'] ?? null) ? $tree['init'] : null;
    if ($init === null) {
        $checks[] = [
            'id' => 'code.init_size',
            'group' => 'Код проекта',
            'label' => 'Размер init.php: данные получены',
            'value' => 'нет данных: раздел tree.init отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела tree',
        ];
    } else {
        $limit = 131072;
        $parts = [];
        $big = [];
        foreach ($init as $file) {
            if (!is_array($file) || empty($file['present'])) {
                continue;
            }
            $bytes = (int)($file['bytes'] ?? 0);
            $parts[] = (string)($file['file'] ?? '') . ' — ' . elv_report_size($bytes);
            if ($bytes > $limit) {
                $big[] = (string)($file['file'] ?? '');
            }
        }
        $checks[] = [
            'id' => 'code.init_size',
            'group' => 'Код проекта',
            'label' => 'init.php не разросся',
            'value' => $parts === [] ? 'файлов init.php нет' : implode(', ', $parts),
            'ok' => $big === [],
            'severity' => 'warning',
            'finding' => [
                'title' => 'init.php слишком большой',
                'object' => implode(', ', $big),
                'evidence' => 'больше 128 КБ: ' . implode(', ', $big),
                'recommendation' => 'Разнести логику из init.php по отдельным файлам и подключать их: в большом init.php трудно найти вставку, а его правка затрагивает весь сайт.',
                'recheck' => 'wc -c local/php_interface/init.php bitrix/php_interface/init.php',
            ],
        ];
    }

    return $checks;
}
