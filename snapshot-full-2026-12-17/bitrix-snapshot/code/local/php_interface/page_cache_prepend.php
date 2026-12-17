<?php
/**
 * Точка входа HTML-кеша — подключается как auto_prepend_file (php/php.ini).
 *
 * Файл грузится ДО ядра Bitrix: для анонимного GET-запроса отдаёт готовый HTML
 * из bitrix/cache/nlb_pages и завершает запрос. Запись кеша делается позже,
 * на событии main/OnEndBufferContent (см. include/nlb_page_cache.php).
 */

require_once __DIR__ . '/include/nlb_page_cache.php';

nlb_page_cache_serve();
