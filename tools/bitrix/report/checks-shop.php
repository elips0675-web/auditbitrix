<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Магазин»: заказы, оплата, доставка, каталог и
 * обмен с 1С.
 *
 *   elv_report_checks_shop(array $ctx): array
 *
 * Список модулей берётся из manifest (`sale`, `catalog`), факты — из
 * `runtime.shop`, который собирает `export-runtime.php` (только агрегаты и
 * даты). Магазина на сайте нет — одна строка `not_applicable`: пустой отчёт по
 * магазину не должен выглядеть как «проверено, чисто».
 *
 * Порог неоплаченных заказов и давности обмена задаёт сборщик: значения уже
 * лежат в `runtime.shop` (`unpaid_days`, `stale_days`).
 */

function elv_report_checks_shop(array $ctx): array
{
    $manifest = is_array($ctx['manifest'] ?? null) ? $ctx['manifest'] : [];
    $modules = [];
    foreach (($manifest['modules'] ?? []) as $module) {
        if (is_array($module) && (string)($module['ID'] ?? '') !== '') {
            $modules[(string)$module['ID']] = (string)($module['VERSION'] ?? '');
        }
    }
    ksort($modules);
    $hasSale = isset($modules['sale']);
    $hasCatalog = isset($modules['catalog']);
    $shopModules = [];
    foreach (['catalog', 'sale'] as $id) {
        if (isset($modules[$id])) {
            $shopModules[] = $id . ($modules[$id] === '' ? '' : ' ' . $modules[$id]);
        }
    }

    if (!$hasSale && !$hasCatalog) {
        return [[
            'id' => 'shop.modules',
            'group' => 'Магазин',
            'label' => 'Модули магазина установлены',
            'value' => 'sale и catalog не установлены',
            'ok' => false,
            'severity' => 'info',
            'status' => 'not_applicable',
            'reason' => 'на сайте нет интернет-магазина: заказы, оплата и обмен с 1С не проверяются',
        ]];
    }

    $checks = [];
    $checks[] = [
        'id' => 'shop.modules',
        'group' => 'Магазин',
        'label' => 'Модули магазина установлены',
        'value' => implode(', ', $shopModules)
            . ($hasSale ? '' : '; sale нет — заказ не оформить'),
        'ok' => $hasSale,
        'severity' => 'info',
        'finding' => $hasSale ? null : [
            'title' => 'Каталог есть, заказов нет',
            'object' => 'Настройки → Модули',
            'evidence' => 'установлены: ' . implode(', ', $shopModules) . '; sale отсутствует',
            'recommendation' => 'Если продажи планируются, установить модуль sale: без него заказ с сайта не создаётся и оплата не приходит.',
            'recheck' => 'Настройки → Модули → sale',
        ],
    ];

    $shop = is_array($ctx['runtime']['shop'] ?? null) ? $ctx['runtime']['shop'] : null;
    if ($shop === null) {
        $checks[] = [
            'id' => 'shop.data',
            'group' => 'Магазин',
            'label' => 'Данные магазина получены',
            'value' => 'нет данных: раздел shop отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран версией инструментов без раздела shop',
        ];
        return $checks;
    }

    /** Дата из MySQL: «2026-12-01 10:20:30» → «01.12.2026»; null → «—». */
    $date = static function (?string $value): string {
        if ($value === null || strlen($value) < 10) {
            return '—';
        }
        return substr($value, 8, 2) . '.' . substr($value, 5, 2) . '.' . substr($value, 0, 4);
    };
    /** Сколько полных суток назад; null, если дата не разобралась. */
    $daysAgo = static function (?string $value): ?int {
        if ($value === null || $value === '') {
            return null;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }
        return (int)floor((time() - $timestamp) / 86400);
    };

    // 1. Заказы: есть ли они и когда последний. Нет заказов — не дефект,
    // а отсутствие данных для остальных проверок продаж.
    $orders = is_array($shop['orders'] ?? null) ? $shop['orders'] : [];
    $ordersTable = !empty($orders['table']);
    $ordersTotal = (int)($orders['total'] ?? 0);
    if (!$ordersTable) {
        $checks[] = [
            'id' => 'shop.orders_data',
            'group' => 'Магазин',
            'label' => 'Таблица заказов прочитана',
            'value' => 'нет данных: таблица b_sale_order не найдена',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => $hasSale
                ? 'модуль sale установлен, но таблицы b_sale_order нет в схеме: нестандартное имя или таблицы ещё не созданы'
                : 'модуль sale не установлен',
        ];
    }
    if ($ordersTable) {
        if ($ordersTotal === 0) {
            $checks[] = [
                'id' => 'shop.orders',
                'group' => 'Магазин',
                'label' => 'Заказы оформляются',
                'value' => 'в базе нет заказов',
                'ok' => false,
                'severity' => 'info',
                'status' => 'not_applicable',
                'reason' => 'таблица заказов пуста: проверки продаж выполнять не на чем',
            ];
        } else {
            $checks[] = [
                'id' => 'shop.orders',
                'group' => 'Магазин',
                'label' => 'Заказы оформляются',
                'value' => 'всего ' . $ordersTotal
                    . ', за 30 дней ' . (int)($orders['last_30_days'] ?? 0)
                    . ', последний ' . $date($orders['last_date'] ?? null),
                'ok' => true,
                'severity' => 'info',
            ];
        }
    }

    // 2. Неоплаченные заказы старше порога: их никто не дожмёт, а склад
    // считает товар проданным.
    if ($ordersTotal > 0) {
        $unpaidDays = (int)($orders['unpaid_days'] ?? 7);
        $unpaid = (int)($orders['unpaid'] ?? 0);
        $checks[] = [
            'id' => 'shop.orders_unpaid',
            'group' => 'Магазин',
            'label' => 'Нет заказов, висящих неоплаченными',
            'value' => $unpaid === 0
                ? 'да'
                : ($unpaid . ' из ' . $ordersTotal . ' старше ' . $unpaidDays . ' дней'),
            'ok' => $unpaid === 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Заказы висят неоплаченными',
                'object' => 'b_sale_order',
                'evidence' => "PAYED = 'N', CANCELED = 'N'"
                    . (($orders['status_filter'] ?? true) ? ", статус не F (завершённые исключены)" : '')
                    . ", DATE_INSERT старше " . $unpaidDays . ' дней: ' . $unpaid,
                'recommendation' => 'Разобрать зависшие заказы: напомнить об оплате, отменить или перевести на счёт. Иначе склад резервирует товар, а выручка не приходит.',
                'recheck' => 'Магазин → Заказы → фильтр «Не оплачен»',
            ],
        ];
    }

    // 3. Платёжные системы: при живых заказах ноль включённых означает, что
    // оплатить на сайте нечем.
    $paySystems = is_array($shop['pay_systems'] ?? null) ? $shop['pay_systems'] : [];
    if ($ordersTotal > 0 && !empty($paySystems['table'])) {
        $active = (int)($paySystems['active'] ?? 0);
        $checks[] = [
            'id' => 'shop.pay_systems',
            'group' => 'Магазин',
            'label' => 'Платёжные системы включены',
            'value' => 'включено ' . $active . ' из ' . (int)($paySystems['total'] ?? 0),
            'ok' => $active > 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Нет включённых платёжных систем',
                'object' => 'b_sale_pay_system',
                'evidence' => "ACTIVE = 'Y': 0 из " . (int)($paySystems['total'] ?? 0) . '; заказов в базе: ' . $ordersTotal,
                'recommendation' => 'Включить платёжную систему или объяснить на оформлении, что оплата идёт по счёту: иначе заказ создаётся, а деньги не приходят.',
                'recheck' => 'Магазин → Настройки → Платёжные системы',
            ],
        ];
    }

    // 4. Доставка: справочник старых версий называется иначе, имя таблицы
    // попадает в значение — по нему видно, что именно прочитано.
    $delivery = is_array($shop['delivery'] ?? null) ? $shop['delivery'] : [];
    if (($delivery['table'] ?? null) !== null) {
        $active = (int)($delivery['active'] ?? 0);
        $checks[] = [
            'id' => 'shop.delivery',
            'group' => 'Магазин',
            'label' => 'Доставка настроена',
            'value' => 'включено ' . $active . ' из ' . (int)($delivery['total'] ?? 0)
                . ' (' . (string)$delivery['table'] . ')',
            'ok' => $active > 0,
            'severity' => 'info',
            'finding' => [
                'title' => 'Нет включённых служб доставки',
                'object' => (string)$delivery['table'],
                'evidence' => "ACTIVE = 'Y': 0 из " . (int)($delivery['total'] ?? 0),
                'recommendation' => 'Если доставка не нужна (самовывоз, услуги), оставить как есть и указать это на оформлении. Иначе включить хотя бы одну службу.',
                'recheck' => 'Магазин → Настройки → Службы доставки',
            ],
        ];
    }

    // 5. Каталог: пустой каталог при установленном модуле — витрина без товара.
    $catalog = is_array($shop['catalog'] ?? null) ? $shop['catalog'] : [];
    $products = $catalog['products'] ?? null;
    if ($hasCatalog && $products !== null) {
        $products = (int)$products;
        $checks[] = [
            'id' => 'shop.products',
            'group' => 'Магазин',
            'label' => 'В каталоге есть товары',
            'value' => $products . ' товаров',
            'ok' => $products > 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Каталог пуст',
                'object' => 'b_catalog_product',
                'evidence' => 'товаров: ' . $products,
                'recommendation' => 'Проверить, что товары загружены и привязаны к инфоблоку каталога: пустая таблица означает, что витрина не покажет ни одной позиции.',
                'recheck' => 'Магазин → Каталог → Товары',
            ],
        ];

        // 6. Цена: товар без положительной цены нельзя купить — он выпадает из
        // витрины или продаётся за ноль.
        $priced = $catalog['priced'] ?? null;
        if ($products > 0 && $priced !== null) {
            $priced = (int)$priced;
            $missing = max(0, $products - $priced);
            $checks[] = [
                'id' => 'shop.products_price',
                'group' => 'Магазин',
                'label' => 'У товаров задана цена',
                'value' => $missing === 0
                    ? 'да, ' . $priced . ' из ' . $products
                    : 'без цены: ' . $missing . ' из ' . $products,
                'ok' => $missing === 0,
                'severity' => 'warning',
                'finding' => [
                    'title' => 'У части товаров нет цены',
                    'object' => 'b_catalog_price',
                    'evidence' => 'товаров: ' . $products . '; с ценой > 0: ' . $priced,
                    'recommendation' => 'Заполнить цены или отключить товары без цены: позиция без цены не покупается и ломает сортировку по цене.',
                    'recheck' => 'Магазин → Каталог → Товары → фильтр «Без цены»',
                ],
            ];
        }
    }

    // 7. Обмен с 1С: журнал есть — смотрим давность. Обмена нет — это норма
    // для сайта без 1С, поэтому not_applicable, а не находка.
    $exchange = is_array($shop['exchange'] ?? null) ? $shop['exchange'] : [];
    $exchangeRows = (int)($exchange['rows'] ?? 0);
    $staleDays = (int)($exchange['stale_days'] ?? 7);
    if (empty($exchange['table']) || $exchangeRows === 0) {
        $checks[] = [
            'id' => 'shop.exchange_1c',
            'group' => 'Магазин',
            'label' => 'Обмен с 1С работает',
            'value' => empty($exchange['table'])
                ? 'журнала обмена нет'
                : 'журнал есть, записей нет',
            'ok' => false,
            'severity' => 'info',
            'status' => 'not_applicable',
            'reason' => empty($exchange['table'])
                ? 'обмен с 1С не используется: таблицы журнала обмена нет'
                : 'обмен с 1С не запускался: журнал пуст',
        ];
    } else {
        $lastDate = $exchange['last_date'] ?? null;
        $days = $daysAgo($lastDate);
        $stale = $days !== null && $days > $staleDays;
        $checks[] = [
            'id' => 'shop.exchange_1c',
            'group' => 'Магазин',
            'label' => 'Обмен с 1С работает',
            'value' => 'записей ' . $exchangeRows . ', последний ' . $date($lastDate)
                . ($days === null ? '' : ' (' . $days . ' дн. назад)'),
            'ok' => !$stale,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Обмен с 1С не запускался давно',
                'object' => 'b_sale_exchange_log',
                'evidence' => 'последняя запись журнала: ' . ($lastDate === null ? '—' : (string)$lastDate)
                    . '; порог ' . $staleDays . ' дней',
                'recommendation' => 'Проверить cron/агента обмена и права на каталог обмена: без обновления остатки и цены на сайте расходятся с учётной системой.',
                'recheck' => 'Магазин → Настройки → Обмен с 1С → журнал',
            ],
        ];
    }

    return $checks;
}
