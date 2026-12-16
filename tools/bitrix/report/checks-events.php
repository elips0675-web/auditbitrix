<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «События»: обработчики и их дубли.
 *
 *   elv_report_checks_events(array $ctx): array
 */

function elv_report_checks_events(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['events'] ?? null)) {
        $events = $runtime['events'];
        $total = (int)($events['total'] ?? 0);
        $checks[] = [
            'id' => 'events.total',
            'group' => 'События',
            'label' => 'Обработчики событий зарегистрированы',
            'value' => $total . ' шт.',
            'ok' => $total > 0,
            'severity' => 'info',
            'finding' => [
                'title' => 'Нет обработчиков событий',
                'object' => 'b_module_to_module',
                'evidence' => 'всего 0',
                'recommendation' => 'Проверить, что модули установлены и штатные обработчики не удалены.',
                'recheck' => 'Настройки → Обработчики событий',
            ],
        ];
        $seen = [];
        foreach (($events['items'] ?? []) as $event) {
            $key = implode('|', [
                (string)($event['FROM_MODULE_ID'] ?? ''),
                (string)($event['MESSAGE_ID'] ?? ''),
                (string)($event['TO_CLASS'] ?? ''),
                (string)($event['TO_METHOD'] ?? ''),
            ]);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
        }
        $dups = array_filter($seen, static fn(int $n): bool => $n > 1);
        $checks[] = [
            'id' => 'events.duplicates',
            'group' => 'События',
            'label' => 'Нет дублей обработчиков',
            'value' => $dups === [] ? 'да' : (count($dups) . ' ключей'),
            'ok' => $dups === [],
            'severity' => 'warning',
            'finding' => [
                'title' => 'Один обработчик зарегистрирован несколько раз',
                'object' => 'b_module_to_module',
                'evidence' => count($dups) . ' повторяющихся ключей, например: ' . implode(', ', array_slice(array_keys($dups), 0, 3)),
                'recommendation' => 'Убрать дубли: обработчик выполнится дважды (двойная запись, двойная почта).',
                'recheck' => 'Настройки → Обработчики событий',
            ],
        ];
    }

    return $checks;
}
