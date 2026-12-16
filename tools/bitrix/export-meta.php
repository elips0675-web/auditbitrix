<?php
/**
 * Сбор метаданных живого сайта на 1С-Битрикс для ИИ-разбора.
 *
 * Запуск из CLI или как библиотека: elv-audit.php вызывает
 * elv_bitrix_export_meta() внутри веб-процесса, когда proc_open недоступен.
 * Отдельный вход — только при прямом запуске файла (проверка SCRIPT_FILENAME
 * внизу). Никаких изменений в базе и файлах сайта скрипт не делает.
 *
 * Пример:
 *   php export-meta.php --docroot=/var/www/html --out=/tmp/bitrix_metadata.json
 */

/**
 * Поднимает ядро Битрикса один раз на процесс (нужно и метаданным, и runtime-слою).
 *
 * @param string $docroot абсолютный путь к корню сайта (где лежит bitrix/)
 */
function elv_bitrix_boot_kernel(string $docroot): void
{
    static $booted = false;
    if ($booted) {
        return;
    }

    $docroot = rtrim(str_replace('\\', '/', $docroot), '/');
    if (!is_dir($docroot . '/bitrix')) {
        throw new RuntimeException('Не найден каталог bitrix/ в ' . $docroot . '. Укажите --docroot=.');
    }

    $_SERVER['DOCUMENT_ROOT'] = $docroot;
    if (!defined('NO_KEEP_STATISTIC')) {
        define('NO_KEEP_STATISTIC', true);
    }
    if (!defined('NOT_CHECK_PERMISSIONS')) {
        define('NOT_CHECK_PERMISSIONS', true);
    }
    if (!defined('BX_CRONTAB')) {
        define('BX_CRONTAB', true);
    }

    // prolog_before может печатать предупреждения — они не должны попасть в JSON.
    ob_start();
    try {
        require $docroot . '/bitrix/modules/main/include/prolog_before.php';
    } finally {
        ob_end_clean();
    }
    if (!class_exists('CMain', false)) {
        // Частая причина на CLI: ядро Битрикса открывается коротким тегом <?,
        // а в php.ini short_open_tag=Off — файл печатается как текст.
        $hint = ini_get('short_open_tag') ? '' : ' Похоже, нужен запуск с -d short_open_tag=1.';
        throw new RuntimeException('Ядро Битрикса не загрузилось: класс CMain не определён.' . $hint);
    }
    $booted = true;
}

/**
 * Возвращает метаданные установки.
 *
 * @param string $docroot абсолютный путь к корню сайта (где лежит bitrix/)
 * @return array
 */
function elv_bitrix_export_meta(string $docroot): array
{
    $docroot = rtrim(str_replace('\\', '/', $docroot), '/');
    elv_bitrix_boot_kernel($docroot);

    $result = [
        'collected_at' => gmdate('c'),
        'docroot' => $docroot,
        'bitrix_version' => defined('SM_VERSION') ? SM_VERSION : null,
        'php_version' => PHP_VERSION,
        'modules' => [],
        'iblock_types' => [],
        'iblocks' => [],
        'highload_blocks' => [],
        'sites' => [],
        'templates' => [],
    ];

    // 1. Установленные модули и их версии из install/version.php.
    $rsModules = CModule::GetList();
    while ($module = $rsModules->Fetch()) {
        $id = (string)$module['ID'];
        $version = elv_bitrix_export_module_version($docroot, $id);
        // У модуля main нет install/version.php: версия ядра — это SM_VERSION.
        if ($id === 'main' && !$version && defined('SM_VERSION')) {
            $version = SM_VERSION;
        }
        $result['modules'][] = [
            'ID' => $id,
            'VERSION' => $version,
        ];
    }
    usort($result['modules'], static fn($a, $b) => strcmp($a['ID'], $b['ID']));

    // 2. Типы инфоблоков.
    if (\Bitrix\Main\Loader::includeModule('iblock')) {
        $rsTypes = CIBlockType::GetList(['SORT' => 'ASC']);
        while ($type = $rsTypes->Fetch()) {
            $result['iblock_types'][] = [
                'ID' => $type['ID'],
                'SECTIONS' => $type['SECTIONS'] ?? null,
                'IN_RSS' => $type['IN_RSS'] ?? null,
                'SORT' => $type['SORT'] ?? null,
            ];
        }
    }

    // 3. Инфоблоки и свойства.
    if (\Bitrix\Main\Loader::includeModule('iblock')) {
        $rsIblocks = CIBlock::GetList(
            ['ID' => 'ASC'],
            ['CHECK_PERMISSIONS' => 'N']
        );
        while ($iblock = $rsIblocks->Fetch()) {
            $iblockId = (int)$iblock['ID'];
            $properties = [];
            $rsProps = CIBlockProperty::GetList(
                ['SORT' => 'ASC', 'ID' => 'ASC'],
                ['IBLOCK_ID' => $iblockId]
            );
            while ($prop = $rsProps->Fetch()) {
                $properties[] = [
                    'ID' => (int)$prop['ID'],
                    'CODE' => $prop['CODE'],
                    'NAME' => $prop['NAME'],
                    'PROPERTY_TYPE' => $prop['PROPERTY_TYPE'],
                    'USER_TYPE' => $prop['USER_TYPE'],
                    'MULTIPLE' => $prop['MULTIPLE'],
                    'IS_REQUIRED' => $prop['IS_REQUIRED'],
                    'LINK_IBLOCK_ID' => (int)$prop['LINK_IBLOCK_ID'],
                    'LIST_TYPE' => $prop['LIST_TYPE'],
                    'SORT' => (int)$prop['SORT'],
                    'ACTIVE' => $prop['ACTIVE'],
                    'SEARCHABLE' => $prop['SEARCHABLE'],
                    'FILTRABLE' => $prop['FILTRABLE'],
                    'WITH_DESCRIPTION' => $prop['WITH_DESCRIPTION'],
                ];
            }

            $sectionLinks = [];
            if (class_exists('CIBlockSectionPropertyLink')) {
                foreach (CIBlockSectionPropertyLink::GetArray($iblockId) as $propertyId => $link) {
                    $sectionLinks[] = [
                        'PROPERTY_ID' => (int)$propertyId,
                        'SMART_FILTER' => $link['SMART_FILTER'] ?? null,
                        'DISPLAY_TYPE' => $link['DISPLAY_TYPE'] ?? null,
                        'DISPLAY_EXPANDED' => $link['DISPLAY_EXPANDED'] ?? null,
                        'FILTER_HINT' => $link['FILTER_HINT'] ?? null,
                    ];
                }
            }

            $result['iblocks'][] = [
                'ID' => $iblockId,
                'IBLOCK_TYPE_ID' => $iblock['IBLOCK_TYPE_ID'],
                'CODE' => $iblock['CODE'],
                'NAME' => $iblock['NAME'],
                'ACTIVE' => $iblock['ACTIVE'] ?? null,
                'VERSION' => $iblock['VERSION'] ?? null,
                'SORT' => (int)($iblock['SORT'] ?? 0),
                'LIST_PAGE_URL' => $iblock['LIST_PAGE_URL'],
                'DETAIL_PAGE_URL' => $iblock['DETAIL_PAGE_URL'],
                'SECTION_PAGE_URL' => $iblock['SECTION_PAGE_URL'] ?? null,
                'INDEX_ELEMENT' => $iblock['INDEX_ELEMENT'] ?? null,
                'INDEX_SECTION' => $iblock['INDEX_SECTION'] ?? null,
                'PROPERTIES' => $properties,
                'SECTION_PROPERTY' => $sectionLinks,
            ];
        }
    }

    // 4. Highload-блоки и их поля.
    if (\Bitrix\Main\Loader::includeModule('highloadblock')) {
        $rsHl = \Bitrix\Highloadblock\HighloadBlockTable::getList([
            'order' => ['ID' => 'ASC'],
        ]);
        while ($hl = $rsHl->fetch()) {
            $fields = [];
            try {
                $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hl);
                foreach ($entity->getFields() as $field) {
                    $item = [
                        'NAME' => $field->getName(),
                        'CLASS' => get_class($field),
                    ];
                    if (method_exists($field, 'getDataType')) {
                        $item['DATA_TYPE'] = $field->getDataType();
                    }
                    if (method_exists($field, 'isRequired')) {
                        $item['REQUIRED'] = $field->isRequired();
                    }
                    if (method_exists($field, 'isPrimary')) {
                        $item['PRIMARY'] = $field->isPrimary();
                    }
                    if (method_exists($field, 'getColumnName')) {
                        $item['COLUMN_NAME'] = $field->getColumnName();
                    }
                    $fields[] = $item;
                }
            } catch (Throwable $e) {
                $fields[] = ['ERROR' => $e->getMessage()];
            }

            $result['highload_blocks'][] = [
                'ID' => (int)$hl['ID'],
                'NAME' => $hl['NAME'],
                'TABLE_NAME' => $hl['TABLE_NAME'],
                'FIELDS' => $fields,
            ];
        }
    }

    // 5. Сайты.
    if (class_exists('Bitrix\Main\SiteTable')) {
        $rsSites = \Bitrix\Main\SiteTable::getList([
            'order' => ['SORT' => 'ASC', 'LID' => 'ASC'],
            'select' => ['LID', 'SORT', 'DEF', 'ACTIVE', 'NAME', 'DIR', 'LANGUAGE_ID', 'DOC_ROOT', 'SERVER_NAME'],
        ]);
        while ($site = $rsSites->fetch()) {
            $result['sites'][] = $site;
        }
    }

    // 6. Шаблоны сайта: локальные и в bitrix/templates, с пометкой источника.
    $result['templates'] = elv_bitrix_export_templates($docroot);

    return $result;
}

/**
 * Версия модуля из install/version.php. Ядро хранит её только в файле.
 */
function elv_bitrix_export_module_version(string $docroot, string $moduleId): ?string
{
    if (!preg_match('/^[A-Za-z0-9_.]+$/', $moduleId)) {
        return null;
    }
    $candidates = [
        $docroot . '/local/modules/' . $moduleId . '/install/version.php',
        $docroot . '/bitrix/modules/' . $moduleId . '/install/version.php',
    ];
    foreach ($candidates as $file) {
        if (!is_file($file)) {
            continue;
        }
        $arModuleVersion = [];
        ob_start();
        try {
            include $file;
        } catch (Throwable $e) {
            // Битый version.php не должен ронять всю выгрузку.
        } finally {
            ob_end_clean();
        }
        if (is_array($arModuleVersion) && !empty($arModuleVersion['VERSION'])) {
            return (string)$arModuleVersion['VERSION'];
        }
        return null;
    }
    return null;
}

/**
 * Список шаблонов сайта. Системные (.default, landing24, bitrix24,
 * mail_*) помечаются, но не вырезаются: ИИ должен видеть, что стоит.
 */
function elv_bitrix_export_templates(string $docroot): array
{
    $folders = [
        'local' => '/local/templates',
        'bitrix' => '/bitrix/templates',
    ];
    $system = ['.default', 'landing24', 'bitrix24'];
    $templates = [];
    $seen = [];

    foreach ($folders as $source => $folder) {
        $path = $docroot . $folder;
        if (!is_dir($path)) {
            continue;
        }
        $handle = opendir($path);
        if (!$handle) {
            continue;
        }
        while (($file = readdir($handle)) !== false) {
            if ($file === '.' || $file === '..' || !is_dir($path . '/' . $file)) {
                continue;
            }
            if (isset($seen[$file])) {
                continue;
            }
            $seen[$file] = true;

            $arTemplate = [];
            $descriptionFile = $path . '/' . $file . '/description.php';
            if (is_file($descriptionFile)) {
                ob_start();
                try {
                    include $descriptionFile;
                } catch (Throwable $e) {
                    // Описание шаблона может зависеть от ядра — это не ошибка выгрузки.
                } finally {
                    ob_end_clean();
                }
            }

            $templates[] = [
                'ID' => $file,
                'NAME' => is_array($arTemplate) ? ($arTemplate['NAME'] ?? $file) : $file,
                'DESCRIPTION' => is_array($arTemplate) ? ($arTemplate['DESCRIPTION'] ?? '') : '',
                'PATH' => $folder . '/' . $file,
                'SOURCE' => $source,
                'SYSTEM' => (in_array($file, $system, true) || str_starts_with($file, 'mail_')) ? 'Y' : 'N',
            ];
        }
        closedir($handle);
    }

    usort($templates, static fn($a, $b) => strcmp($a['ID'], $b['ID']));
    return $templates;
}

/**
 * Разбор аргументов командной строки.
 */
function elv_bitrix_export_args(array $argv): array
{
    $args = ['docroot' => null, 'out' => null];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, "php export-meta.php --docroot=/path/to/site [--out=/tmp/meta.json]\n");
            exit(0);
        }
        if (str_starts_with($arg, '--docroot=')) {
            $args['docroot'] = substr($arg, strlen('--docroot='));
        } elseif (str_starts_with($arg, '--out=')) {
            $args['out'] = substr($arg, strlen('--out='));
        } else {
            fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . "\n");
            exit(2);
        }
    }
    return $args;
}

// Точка входа: выполняется только при прямом запуске, не при include.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    $args = elv_bitrix_export_args($argv ?? []);
    $docroot = $args['docroot'] ?: ($_SERVER['DOCUMENT_ROOT'] ?? getcwd());
    try {
        $meta = elv_bitrix_export_meta($docroot);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ошибка сбора метаданных: ' . $e->getMessage() . "\n");
        exit(1);
    }

    $json = json_encode(
        $meta,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        fwrite(STDERR, 'Не удалось закодировать JSON: ' . json_last_error_msg() . "\n");
        exit(1);
    }
    $json .= "\n";

    if ($args['out']) {
        $out = $args['out'];
        $dir = dirname($out);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            fwrite(STDERR, 'Не удалось создать каталог: ' . $dir . "\n");
            exit(1);
        }
        if (file_put_contents($out, $json) === false) {
            fwrite(STDERR, 'Не удалось записать: ' . $out . "\n");
            exit(1);
        }
        fwrite(STDOUT, $out . "\n");
    } else {
        fwrite(STDOUT, $json);
    }
    exit(0);
}
