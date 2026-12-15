<?php
/**
 * NLB Bootstrap — HTML-кеш анонимных GET-страниц.
 *
 * Зачем: старт ядра Bitrix на стенде занимает 1,2–1,6 с (ядро + bind-mount www),
 * поэтому даже готовый HTML отдавался за ~2 с, а LCP не опускался ниже 2,9 с.
 * Кеш проверяется ДО загрузки ядра (auto_prepend_file в php/php.ini), поэтому
 * попадание стоит одно чтение файла и не запускает ни Bitrix, ни MySQL.
 *
 * Что кешируется:
 *   - только GET без query string (?sent=1, ?past=1 и прочие идут обычным путём);
 *   - только анонимные посетители; авторизованный получает страницу из ядра;
 *   - только «человеческие» адреса: /, /news/, /services/<код>/;
 *   - не /auth/, /personal/, /api/, /admin/, /bitrix/, /search/, /feedback/,
 *     /subscribe/, /local/, /upload/ и не файлы с расширением.
 *
 * Файл кеша: bitrix/cache/nlb_pages/<sha1(path)>.html, TTL — 10 минут.
 * При записи sessid заменяется маркером __NLB_SESSID__, при выдаче маркер
 * заменяется sessid текущего посетителя: он нужен скрытому полю формы
 * (check_bitrix_sessid) и Web Push.
 *
 * Инвалидация: TTL и удаление каталога на событиях инфоблоков
 * (см. nlb_page_cache_register_events(), вызывается из init.php).
 */

if (!function_exists('nlb_page_cache_ttl')) {
    function nlb_page_cache_ttl(): int
    {
        return 600;
    }

    function nlb_page_cache_dir(): string
    {
        $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');

        return $root . '/bitrix/cache/nlb_pages';
    }

    function nlb_page_cache_file(string $path): string
    {
        return nlb_page_cache_dir() . '/' . sha1($path) . '.html';
    }

    function nlb_page_cache_save_path(): string
    {
        $path = (string)ini_get('session.save_path');
        if (strpos($path, ';') !== false) {
            $path = (string)substr($path, (int)strrpos($path, ';') + 1);
        }

        return $path !== '' ? rtrim($path, '/\\') : rtrim(sys_get_temp_dir(), '/\\');
    }

    /**
     * Путь страницы, если её вообще можно кешировать, иначе null.
     */
    function nlb_page_cache_request_path(): ?string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return null;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return null;
        }

        if ($_GET !== [] || $_POST !== []) {
            return null;
        }

        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if ($path === '' || $path[0] !== '/') {
            return null;
        }

        if (preg_match('~^/(auth|personal|api|admin|bitrix|search|feedback|subscribe|local|upload)(/|$)~i', $path)) {
            return null;
        }

        $last = basename($path);
        if ($last !== '' && strpos($last, '.') !== false) {
            return null;
        }

        return $path;
    }

    /**
     * Анонимный ли посетитель — без запуска ядра.
     *
     * Bitrix держит авторизацию в сессии (SESS_AUTH с ключом ID) и, если
     * включено «запомнить меня», в cookie BITRIX_SM_LOGIN/BITRIX_SM_UIDH.
     * Гостевая сессия тоже содержит SESS_AUTH, но только с POLICY, поэтому
     * проверяется именно вложенный ID.
     */
    function nlb_page_cache_is_guest(): bool
    {
        foreach (['BITRIX_SM_LOGIN', 'BITRIX_SM_UIDH', 'BITRIX_SM_UIDL'] as $cookie) {
            if (!empty($_COOKIE[$cookie])) {
                return false;
            }
        }

        $sid = (string)($_COOKIE[session_name()] ?? '');
        if ($sid === '' || !preg_match('~^[A-Za-z0-9,-]{16,128}$~', $sid)) {
            return true;
        }

        $file = nlb_page_cache_save_path() . '/sess_' . $sid;
        if (!is_file($file)) {
            return true;
        }

        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return false;
        }

        return !preg_match('~SESS_AUTH\|a:\d+:\{s:2:"ID";~', $raw);
    }

    /**
     * sessid текущего посетителя без ядра — тем же способом, что bitrix_sessid():
     * md5(server_uniq_id . session_id), но сохранённый в сессии, чтобы значение
     * совпало с тем, что позже посчитает ядро.
     */
    function nlb_page_cache_sessid(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !@session_start()) {
            return '';
        }

        $sessid = (string)($_SESSION['fixed_session_id'] ?? '');
        if (!preg_match('~^[a-f0-9]{32}$~', $sessid)) {
            $sessid = md5(bin2hex(random_bytes(16)) . session_id());
            $_SESSION['fixed_session_id'] = $sessid;
        }

        session_write_close();

        return $sessid;
    }

    function nlb_page_cache_headers(int $length): void
    {
        if (headers_sent()) {
            return;
        }

        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
        header('Cross-Origin-Resource-Policy: same-origin');

        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            header('Strict-Transport-Security: max-age=31536000');
        }

        header('Content-Type: text/html; charset=UTF-8');
        // Bitrix (модуль security) ставит этот же CSP на обычных страницах;
        // в кешированном ответе дублируем, чтобы набор заголовков совпадал.
        header("Content-Security-Policy: frame-ancestors 'self';");
        header('Cache-Control: public, max-age=60');
        header('Content-Length: ' . $length);
    }

    /**
     * Отдать страницу из кеша, если файл есть и он свежий.
     * Вызывается до загрузки ядра; при промахе ничего не делает.
     */
    function nlb_page_cache_serve(): void
    {
        $path = nlb_page_cache_request_path();
        if ($path === null || !nlb_page_cache_is_guest()) {
            return;
        }

        $file = nlb_page_cache_file($path);
        $mtime = @filemtime($file);
        if ($mtime === false || (time() - $mtime) >= nlb_page_cache_ttl()) {
            return;
        }

        $html = @file_get_contents($file);
        if (!is_string($html) || $html === '' || strpos($html, '</html>') === false) {
            return;
        }

        // session.cache_limiter = nocache добавил бы no-store и Pragma: no-cache,
        // а кешированную страницу браузер должен получать без лишнего запроса.
        session_cache_limiter('');
        $sessid = nlb_page_cache_sessid();
        if ($sessid === '') {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $html = str_replace('__NLB_SESSID__', $sessid, $html);
        nlb_page_cache_headers(strlen($html));

        echo $html;
        exit;
    }

    /**
     * Положить готовый документ в кеш.
     *
     * Подключается к событию main/OnEndBufferContent: это единственное место,
     * где Bitrix отдаёт уже собранный HTML. Свой ob_start() в auto_prepend не
     * работает: ядро собирает страницу в собственный буфер и отдаёт его мимо
     * внешнего (Application::end() очищает остатки через ob_get_clean()).
     *
     * @param string $content HTML документа (передаётся по ссылке).
     */
    function nlb_page_cache_on_end_buffer(&$content): void
    {
        static $done = false;

        if ($done || !is_string($content) || $content === '' || strpos($content, '</html>') === false) {
            return;
        }

        $path = nlb_page_cache_request_path();
        if ($path === null || !nlb_page_cache_is_guest()) {
            return;
        }

        if (function_exists('http_response_code') && (int)http_response_code() !== 200) {
            return;
        }

        $sessid = (string)($_SESSION['fixed_session_id'] ?? '');
        if (!preg_match('~^[a-f0-9]{32}$~', $sessid)) {
            return;
        }

        $file = nlb_page_cache_file($path);
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, str_replace($sessid, '__NLB_SESSID__', $content), LOCK_EX) === false) {
            return;
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return;
        }

        $done = true;

        if (random_int(1, 50) === 1) {
            nlb_page_cache_prune();
        }
    }

    function nlb_page_cache_prune(): void
    {
        $dir = nlb_page_cache_dir();
        if (!is_dir($dir)) {
            return;
        }

        $expire = time() - nlb_page_cache_ttl();
        foreach ((array)glob($dir . '/*.html') as $file) {
            $mtime = @filemtime((string)$file);
            if ($mtime !== false && $mtime < $expire) {
                @unlink((string)$file);
            }
        }
    }

    function nlb_page_cache_clear(): void
    {
        $dir = nlb_page_cache_dir();
        if (!is_dir($dir)) {
            return;
        }

        foreach ((array)glob($dir . '/*.html') as $file) {
            @unlink((string)$file);
        }
    }

    function nlb_page_cache_on_iblock_change(): void
    {
        nlb_page_cache_clear();
    }

    /**
     * Правка контента должна быть видна сразу, а не через 10 минут.
     * Регистрируется из init.php, когда ядро уже загружено.
     */
    function nlb_page_cache_register_events(): void
    {
        if (!function_exists('AddEventHandler')) {
            return;
        }

        AddEventHandler('main', 'OnEndBufferContent', 'nlb_page_cache_on_end_buffer');

        foreach ([
            'OnAfterIBlockElementAdd',
            'OnAfterIBlockElementUpdate',
            'OnAfterIBlockElementDelete',
            'OnAfterIBlockSectionAdd',
            'OnAfterIBlockSectionUpdate',
            'OnAfterIBlockSectionDelete',
        ] as $event) {
            AddEventHandler('iblock', $event, 'nlb_page_cache_on_iblock_change');
        }
    }
}
