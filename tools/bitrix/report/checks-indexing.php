<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Индексация»: robots.txt и карта сайта.
 *
 *   elv_report_checks_indexing(array $ctx): array
 *
 * Контекст даёт `runtime` (разделы robots, sitemap); провайдер ничего не
 * читает с диска.
 */

function elv_report_checks_indexing(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['robots'] ?? null)) {
        $robots = $runtime['robots'];
        $present = !empty($robots['present']);
        $checks[] = [
            'id' => 'robots.present',
            'group' => 'Индексация',
            'label' => 'robots.txt найден',
            'value' => $present ? 'да, ' . (int)($robots['bytes'] ?? 0) . ' байт' : 'нет',
            'ok' => $present,
            'severity' => 'warning',
            'finding' => [
                'title' => 'robots.txt не найден',
                'object' => 'Корень сайта',
                'evidence' => 'robots.present = false',
                'recommendation' => 'Создать robots.txt: закрыть админку и служебные разделы, указать Sitemap.',
                'recheck' => 'Открыть /robots.txt',
            ],
        ];
        if ($present) {
            $blocksAll = !empty($robots['blocks_all']);
            $checks[] = [
                'id' => 'robots.blocks_all',
                'group' => 'Индексация',
                'label' => 'Сайт не закрыт от поиска целиком',
                'value' => $blocksAll ? 'закрыт' : 'открыт',
                'ok' => !$blocksAll,
                'severity' => 'critical',
                'finding' => [
                    'title' => 'robots.txt закрывает сайт целиком',
                    'object' => 'robots.txt',
                    'evidence' => 'Disallow: / для всех или основного user-agent',
                    'recommendation' => 'Убрать общий Disallow: /, оставить только служебные разделы.',
                    'recheck' => 'Открыть /robots.txt и «Проверка страницы» в Яндекс.Вебмастере',
                ],
            ];
            $closesAdmin = !empty($robots['closes_admin']);
            $checks[] = [
                'id' => 'robots.closes_admin',
                'group' => 'Индексация',
                'label' => 'Админка закрыта в robots.txt',
                'value' => $closesAdmin ? 'да' : 'нет',
                'ok' => $closesAdmin,
                'severity' => 'warning',
                'finding' => [
                    'title' => 'Админка не закрыта в robots.txt',
                    'object' => 'robots.txt',
                    'evidence' => 'нет Disallow для /bitrix/',
                    'recommendation' => 'Добавить Disallow: /bitrix/ и Disallow: /upload/ (кроме нужных файлов).',
                    'recheck' => 'Открыть /robots.txt',
                ],
            ];
            $sitemapDirective = is_array($robots['sitemap'] ?? null) ? $robots['sitemap'] : [];
            $sitemapFiles = (int)($runtime['sitemap']['files_total'] ?? 0);
            $seoSitemap = (int)($runtime['sitemap']['seo']['sitemap'] ?? 0);
            $mapExists = $sitemapFiles > 0 || $seoSitemap > 0;
            if ($mapExists) {
                $mapFinding = null;
            } elseif ($sitemapDirective !== []) {
                $mapFinding = [
                    'title' => 'robots.txt ссылается на карту, которой нет',
                    'object' => (string)($sitemapDirective[0] ?? 'Sitemap'),
                    'evidence' => 'Sitemap: ' . implode(', ', array_map('strval', $sitemapDirective)) . '; sitemap*.xml = 0; b_seo_sitemap = 0',
                    'recommendation' => 'Сгенерировать карту или убрать Sitemap из robots.txt, чтобы не отдавать 404 поисковику.',
                    'recheck' => 'Открыть адрес из Sitemap',
                ];
            } else {
                $mapFinding = [
                    'title' => 'Карты сайта нет',
                    'object' => 'robots.txt / модуль seo',
                    'evidence' => 'sitemap*.xml = 0; b_seo_sitemap = 0; Sitemap в robots.txt нет',
                    'recommendation' => 'Включить генерацию карты в модуле seo или положить sitemap.xml и указать его в robots.txt.',
                    'recheck' => 'Открыть /sitemap.xml',
                ];
            }
            $checks[] = [
                'id' => 'sitemap.present',
                'group' => 'Индексация',
                'label' => 'Карта сайта есть',
                'value' => $mapExists ? ('файлов: ' . $sitemapFiles . ', записей seo: ' . $seoSitemap) : ('нет, Sitemap в robots.txt: ' . count($sitemapDirective)),
                'ok' => $mapExists,
                'severity' => 'warning',
                'finding' => $mapFinding,
            ];
        }
    } else {
        $checks[] = [
            'id' => 'robots.data',
            'group' => 'Индексация',
            'label' => 'robots.txt разобран',
            'value' => 'нет данных',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
        ];
    }

    return $checks;
}
