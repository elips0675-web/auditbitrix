<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Безопасность».
 *
 * Две функции, потому что домен печатается в двух местах отчёта: галки панели
 * идут первыми, счётчики и политика — после базы данных. Реестр подключает
 * обе, `elv_report_build()` вызывает их в прежнем порядке, поэтому порядок
 * проверок в `findings.json` не меняется.
 *
 *   elv_report_checks_security(array $ctx): array
 *   elv_report_checks_security_extra(array $ctx): array
 */

/**
 * Правила для 20 галок панели «Безопасность».
 *
 * Порядок ключей в карте — канонический порядок вывода проверок: сначала
 * резервные коды 2FA, затем включение 2FA с проверкой входа на одном
 * администраторе, и только потом обязательная 2FA для всех.
 *
 * @return array<string,array{0:string,1:string,2:string,3:string,4?:string}> [severity, заголовок находки, рекомендация, где перепроверить, последствие]
 */
function elv_report_security_rules(): array
{
    return [
        'filter_action' => ['critical', 'Проактивный фильтр выключен', 'Включить проактивную защиту: Настройки → Проактивная защита → «Агрессивность» = filter (или clear).', 'Панель «Безопасность» → Проактивный фильтр'],
        'filter_log' => ['warning', 'Фильтр не пишет события в журнал', 'Включить запись срабатываний фильтра в журнал.', 'Панель «Безопасность» → Проактивный фильтр → журнал'],
        'otp_allow_recovery_codes' => ['warning', 'Резервные коды 2FA запрещены', 'Шаг 1: сначала разрешить резервные коды 2FA — иначе потеря телефона блокирует вход администратора. Следующий шаг — включить 2FA и проверить вход на одном администраторе.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'otp_enabled' => ['warning', 'Двухфакторная авторизация выключена', 'Шаг 2: после разрешения резервных кодов включить двухфакторную авторизацию и проверить вход на одном администраторе. Следующий шаг — сделать 2FA обязательной для всех администраторов.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'otp_mandatory_using' => ['info', '2FA не обязательна для администраторов', 'Шаг 3: сделать 2FA обязательной для групп администраторов после того, как вход на одном администраторе проверен с резервными кодами.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'redirect_href_sign' => ['warning', 'Внешние ссылки не подписаны', 'Включить подпись внешних ссылок (redirect_href_sign = Y).', 'Настройки → Безопасность → Редиректы'],
        'redirect_referer_check' => ['info', 'Нет проверки Referer при редиректе', 'Включить проверку Referer при редиректе.', 'Настройки → Безопасность → Редиректы'],
        'redirect_log' => ['info', 'Редиректы не пишутся в журнал', 'Включить журнал редиректов.', 'Настройки → Безопасность → Редиректы'],
        'session_db' => ['info', 'Сессии не хранятся в БД', 'Хранить сессии в БД: нужно при нескольких серверах и для принудительного разлогина.', 'Настройки → Безопасность → Сессии', 'Без хранения сессий в БД при нескольких серверах пользователь «теряет» вход между ними, а принудительно разлогинить администратора со всех устройств не получится.'],
        'security_event_db_active' => ['warning', 'События безопасности не пишутся в БД', 'Включить запись событий безопасности в БД.', 'Настройки → Безопасность → Журнал событий'],
        'checker_region_kernel' => ['warning', 'Проверка целостности ядра выключена', 'Включить проверку целостности ядра.', 'Настройки → Безопасность → Проверка целостности'],
        'checker_region_public' => ['warning', 'Проверка целостности публичной части выключена', 'Включить проверку целостности публичной части.', 'Настройки → Безопасность → Проверка целостности'],
        'captcha_registration' => ['warning', 'CAPTCHA при регистрации выключена', 'Включить CAPTCHA при регистрации или защитить форму внешним сервисом.', 'Настройки → Безопасность → CAPTCHA'],
        'captcha_restoring_password' => ['warning', 'CAPTCHA при восстановлении пароля выключена', 'Включить CAPTCHA при восстановлении пароля.', 'Настройки → Безопасность → CAPTCHA'],
        'secure_logout' => ['warning', 'Нет разлогина при смене IP или браузера', 'Включить разлогин при смене IP или браузера (secure_logout).', 'Настройки → Безопасность → Сессии'],
        'secure_auth_forms' => ['warning', 'Формы входа не защищены (secure_auth_forms)', 'Включить защиту форм входа (secure_auth_forms).', 'Настройки → Безопасность → Авторизация'],
        'use_secure_password_cookies' => ['info', 'Cookie паролей без Secure', 'Включить Secure-cookie для паролей, если сайт работает по HTTPS.', 'Настройки → Безопасность → Авторизация', 'Cookie с данными авторизации могут передаться по открытому HTTP и быть перехвачены: чужой человек получит доступ к аккаунту.'],
        'session_auth_only' => ['info', 'Сессия доступна неавторизованным', 'Ограничить сессию только авторизованными пользователями.', 'Настройки → Безопасность → Сессии'],
        'update_use_https' => ['warning', 'HTTPS не обязателен для обновлений и авторизации', 'Включить HTTPS для обновлений и авторизации.', 'Настройки → Безопасность → Авторизация'],
        'event_log_login' => ['warning', 'Журнал входов выключен', 'Включить журнал успешных и неуспешных входов.', 'Настройки → Безопасность → Журнал событий'],
    ];
}

function elv_report_checks_security(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];
    $total = 0;
    $ok = 0;

    if ($runtime !== null && is_array($runtime['security']['checks'] ?? null)) {
        $rules = elv_report_security_rules();
        // Канонический порядок вывода не зависит от порядка в старом снимке:
        // сначала резервные коды 2FA, затем включение, затем обязательность.
        $runtimeChecks = $runtime['security']['checks'];
        $byKey = [];
        foreach ($runtimeChecks as $runtimeCheck) {
            $runtimeKey = (string)($runtimeCheck['key'] ?? '');
            if ($runtimeKey !== '' && !isset($byKey[$runtimeKey])) {
                $byKey[$runtimeKey] = $runtimeCheck;
            }
        }
        $orderedChecks = [];
        foreach (array_keys($rules) as $ruleKey) {
            if (isset($byKey[$ruleKey])) {
                $orderedChecks[] = $byKey[$ruleKey];
                unset($byKey[$ruleKey]);
            }
        }
        foreach ($byKey as $runtimeCheck) {
            $orderedChecks[] = $runtimeCheck;
        }
        foreach ($orderedChecks as $check) {
            $key = (string)($check['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $label = (string)($check['label'] ?? $key);
            if ($key === 'captcha_registration'
                && (string)($runtime['security']['settings']['new_user_registration'] ?? 'Y') === 'N') {
                // Регистрация выключена — CAPTCHA на ней не нужна. Раньше это
                // давало ложное «внимание» и минус в оценке.
                $checks[] = [
                    'id' => 'security.' . $key,
                    'group' => 'Безопасность',
                    'label' => $label,
                    'value' => 'регистрация выключена',
                    'ok' => true,
                    'severity' => 'info',
                    'status' => 'not_applicable',
                ];
                continue;
            }
            $total++;
            $passed = !empty($check['ok']);
            if ($passed) {
                $ok++;
            }
            $rule = $rules[$key] ?? ['warning', 'Не выполнена проверка: ' . $label, 'Проверить настройку ' . $key . ' в панели «Безопасность».', 'Панель «Безопасность»'];
            $finding = [
                'title' => $rule[1],
                'object' => 'Опция ' . $key . ' модуля security/main',
                'evidence' => 'security.checks["' . $key . '"] = ' . (is_scalar($check['value'] ?? null) ? (string)$check['value'] : '—'),
                'recommendation' => $rule[2],
                'recheck' => $rule[3],
            ];
            if (isset($rule[4]) && trim($rule[4]) !== '') {
                $finding['effect'] = $rule[4];
            }
            $checks[] = [
                'id' => 'security.' . $key,
                'group' => 'Безопасность',
                'label' => $label,
                'value' => $check['value'] ?? '',
                'ok' => $passed,
                'severity' => $rule[0],
                'finding' => $finding,
            ];
        }
    } else {
        // Снимок собран с --skip-runtime: это не «плохо», а отсутствие данных.
        $checks[] = [
            'id' => 'security.checks',
            'group' => 'Безопасность',
            'label' => 'Чек-лист панели «Безопасность»',
            'value' => 'нет данных: снимок собран без --skip-runtime',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
        ];
    }

    $checks[] = [
        'id' => 'security.checks_total',
        'group' => 'Безопасность',
        'label' => 'Галок безопасности включено',
        'value' => $total > 0 ? ($ok . ' из ' . $total) : 'нет данных',
        'ok' => $total > 0 && $ok === $total,
        'severity' => 'info',
        'status' => $total > 0 ? '' : 'no_data',
    ];

    return $checks;
}

/**
 * Счётчики безопасности. null значит «таблицы нет / модуль не установлен»;
 * это no_data, а не «0 находок, чисто» (рецензия 15.12.2026).
 */
function elv_report_checks_security_extra(array $ctx): array
{
    $runtime = is_array($ctx['runtime'] ?? null) ? $ctx['runtime'] : [];
    $runtimeCounts = is_array($ctx['runtime_counts'] ?? null) ? $ctx['runtime_counts'] : [];
    $checks = [];
    if ($runtimeCounts === []) {
        return $checks;
    }

    if (array_key_exists('antivirus_findings', $runtimeCounts) && $runtimeCounts['antivirus_findings'] !== null) {
        $antivirus = (int)$runtimeCounts['antivirus_findings'];
        $checks[] = [
            'id' => 'security.antivirus',
            'group' => 'Безопасность',
            'label' => 'Антивирус без находок',
            'value' => $antivirus . ' находок',
            'ok' => $antivirus === 0,
            'severity' => 'critical',
            'finding' => [
                'title' => 'Антивирус нашёл подозрительные файлы',
                'object' => 'b_sec_virus / журнал',
                'evidence' => 'antivirus_findings = ' . $antivirus,
                'recommendation' => 'Разобрать находки в панели «Безопасность» → Антивирус, начиная с изменённых файлов ядра.',
                'recheck' => 'Панель «Безопасность» → Антивирус',
            ],
        ];
    } else {
        $checks[] = [
            'id' => 'security.antivirus',
            'group' => 'Безопасность',
            'label' => 'Антивирус: данные получены',
            'value' => 'нет данных: модуль security не установлен или таблицы b_sec_virus нет',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
        ];
    }

    if (array_key_exists('sitecheck_results', $runtimeCounts) && $runtimeCounts['sitecheck_results'] !== null) {
        $sitecheck = (int)$runtimeCounts['sitecheck_results'];
        $checks[] = [
            'id' => 'security.sitecheck',
            'group' => 'Безопасность',
            'label' => '«Проверка системы» запускалась',
            'value' => $sitecheck . ' записей',
            'ok' => $sitecheck > 0,
            'severity' => 'info',
            'finding' => [
                'title' => '«Проверка системы» не запускалась',
                'object' => 'Модуль main → Проверка системы',
                'evidence' => 'sitecheck_results = 0',
                'recommendation' => 'Запустить штатную проверку: она находит расхождения версий и прав.',
                'recheck' => 'Настройки → Инструменты → Проверка системы',
            ],
        ];
    } else {
        $checks[] = [
            'id' => 'security.sitecheck',
            'group' => 'Безопасность',
            'label' => '«Проверка системы»: данные получены',
            'value' => 'нет данных: таблицы b_security_sitecheck нет',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
        ];
    }

    $policyLevel = (string)($runtime['security']['admin_policy_level'] ?? '');
    $groupsWithPolicy = (int)($runtimeCounts['groups_with_policy'] ?? 0);
    $adminPolicy = is_array($runtime['security']['admin_group_policy'] ?? null)
        ? $runtime['security']['admin_group_policy']
        : null;
    // Политика «любой» группы (например, покупателей) — не норма.
    // Проверяем группу администраторов (ID 1) и общий уровень.
    $adminPolicyOk = $adminPolicy !== null || $policyLevel === 'high';
    $checks[] = [
        'id' => 'security.admin_policy',
        'group' => 'Безопасность',
        'label' => 'Политика группы администраторов задана',
        'value' => $adminPolicy !== null
            ? ('задана, параметров: ' . count($adminPolicy))
            : ($groupsWithPolicy > 0
                ? ('задана у ' . $groupsWithPolicy . ' групп, но не у администраторов')
                : ('уровень: ' . ($policyLevel === '' ? '—' : $policyLevel))),
        'ok' => $adminPolicyOk,
        'severity' => 'warning',
        'finding' => [
            'title' => 'Политика безопасности админов не задана',
            'object' => 'b_group.ID = 1 → SECURITY_POLICY',
            'evidence' => 'admin_group_policy = null, уровень: ' . ($policyLevel === '' ? '—' : $policyLevel),
            'recommendation' => 'Назначить группе администраторов политику (пароли, срок жизни, блокировка) — иначе требования не действуют.',
            'recheck' => 'Настройки → Пользователи → Группы → Политика безопасности',
        ],
    ];

    if (array_key_exists('users_with_2fa', $runtimeCounts) && $runtimeCounts['users_with_2fa'] !== null) {
        $checks[] = [
            'id' => 'security.users_2fa',
            'group' => 'Безопасность',
            'label' => 'Второй фактор настроен у пользователей',
            'value' => (int)$runtimeCounts['users_with_2fa'] . ' пользователей',
            'ok' => (int)$runtimeCounts['users_with_2fa'] > 0,
            'severity' => 'info',
        ];
    }

    return $checks;
}
