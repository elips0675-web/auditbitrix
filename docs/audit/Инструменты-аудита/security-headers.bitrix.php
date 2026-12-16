<?php
/**
 * Заголовки безопасности для 1С-Битрикс.
 *
 * Куда: /bitrix/php_interface/init.php (или /local/php_interface/init.php).
 * Как включить: раскомментируйте define ниже. Пока константа не задана,
 * файл ничего не делает — это предохранитель от случайного копирования.
 *
 * Порядок: сначала базовые заголовки, потом HSTS поэтапно, потом CSP
 * в Report-Only. Не включайте всё сразу на проде.
 */

// ===== ВКЛЮЧЕНИЕ =====
// define('INFO_AUDIT_HEADERS', true);
// define('INFO_AUDIT_HSTS_MAX_AGE', 300);          // этап 1
// define('INFO_AUDIT_HSTS_MAX_AGE', 15552000);    // этап 2, через неделю
// define('INFO_AUDIT_HSTS_MAX_AGE', 31536000);    // этап 3, когда готовы
// define('INFO_AUDIT_CSP_REPORT_ONLY', true);     // сначала только отчёты
// define('INFO_AUDIT_CSP_REPORT_URI', '/local/csp-report.php');

if (!defined('INFO_AUDIT_HEADERS') || INFO_AUDIT_HEADERS !== true) {
    return;
}

/**
 * Безопасные cookie сессии — до старта сессии.
 * Lax — рабочий дефолт; Strict может ломать возврат с платёжных страниц.
 */
@ini_set('session.cookie_httponly', '1');
@ini_set('session.cookie_secure', '1');
@ini_set('session.cookie_samesite', 'Lax');
@ini_set('session.use_strict_mode', '1');

AddEventHandler('main', 'OnProlog', function () {
    // Если заголовки уже отправлены — не ломаем ответ.
    if (headers_sent()) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    // --- HSTS: только по HTTPS и только если задан max-age ---
    if ($isHttps) {
        $maxAge = defined('INFO_AUDIT_HSTS_MAX_AGE') ? (int)INFO_AUDIT_HSTS_MAX_AGE : 0;
        if ($maxAge > 0) {
            header('Strict-Transport-Security: max-age=' . $maxAge);
        }
    }

    // --- Базовые заголовки ---
    header('X-Content-Type-Options: nosniff');
    // SAMEORIGIN, а не DENY: админка и некоторые компоненты используют iframe.
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');

    // --- Скрыть CMS (PHP-вариант; nginx-вариант надёжнее) ---
    header_remove('X-Powered-CMS');
    header_remove('X-Powered-By');

    // --- CSP: сначала Report-Only ---
    // Замените домены виджетов на свои. Для Битрикса часто нужны
    // 'unsafe-inline'/'unsafe-eval'; цель — постепенно убрать их из script-src.
    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://code.jivosite.com https://code-eu1.jivosite.com; "
        . "style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https://code.jivosite.com; "
        . "font-src 'self'; "
        . "connect-src 'self' https://code.jivosite.com https://code-eu1.jivosite.com wss://node-sb1-az2-23.jivosite.com; "
        . "frame-src 'self' https://code.jivosite.com; "
        . "object-src 'none'; "
        . "base-uri 'self'; "
        . "form-action 'self';";

    $reportUri = defined('INFO_AUDIT_CSP_REPORT_URI') ? INFO_AUDIT_CSP_REPORT_URI : '';
    if ($reportUri !== '') {
        $csp .= ' report-uri ' . $reportUri . ';';
    }

    $reportOnly = !defined('INFO_AUDIT_CSP_REPORT_ONLY') || INFO_AUDIT_CSP_REPORT_ONLY === true;
    if ($reportOnly) {
        header('Content-Security-Policy-Report-Only: ' . $csp);
    } else {
        header('Content-Security-Policy: ' . $csp);
    }
});

/**
 * Приёмник отчётов CSP: /local/csp-report.php
 *
 * Отдельный файл. Не логируйте куки и заголовки целиком — только нарушение.
 * Ограничьте размер тела и ротацию лога.
 *
 * <?php
 * $raw = file_get_contents('php://input', false, null, 0, 16384);
 * $data = json_decode($raw, true);
 * if (is_array($data) && isset($data['csp-report'])) {
 *     $line = json_encode([
 *         'time'        => date('c'),
 *         'document'    => $data['csp-report']['document-uri'] ?? '',
 *         'directive'   => $data['csp-report']['violated-directive'] ?? '',
 *         'blocked'     => $data['csp-report']['blocked-uri'] ?? '',
 *     ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
 *     file_put_contents('/var/log/csp-report.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
 * }
 * http_response_code(204);
 */
