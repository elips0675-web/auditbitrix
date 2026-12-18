<?php

declare(strict_types=1);

/**
 * check-external.php — внешний контур сайта на 1С-Битрикс.
 *
 * Снимок файлов и БД не видит того, что отдаёт сервер снаружи: сертификат,
 * защитные заголовки, коды служебных путей и время до первого байта. Этот
 * скрипт собирает только эти факты (GET-запросы, ничего не пишет в сайт) и
 * кладёт их в data/external.json рядом со снимком. Отчёт (make-report.php)
 * превращает факты в находки того же формата, что и остальные проверки.
 *
 * Запуск отдельно:
 *   php check-external.php --url=https://example.com/ [--out=/tmp/external.json]
 *       [--findings=/tmp/external-findings.json] [--timeout=10] [--samples=3]
 *
 * Из make-snapshot.php вызывается как elv_external_collect($url) при
 * включённом --url= / --external-url=.
 *
 * Только чтение: скрипт не отправляет формы, не логинится и не подставляет
 * параметры; тела ответов обрезаются (по умолчанию 2 КБ) и никуда не
 * сохраняются — в JSON попадают коды, заголовки и эвристические вердикты.
 */

const ELV_EXTERNAL_FORMAT = 'elv-bitrix-external/1';
const ELV_EXTERNAL_UA = 'ElvBitrixAudit/1 (read-only external check)';

/**
 * Служебные пути, которых не должно быть в веб-доступном каталоге.
 *
 * type:
 *   vcs    — служебный каталог системы контроля версий: 200 = утечка исходников;
 *   secret — файл с секретами: 200 с непустым телом = утечка;
 *   php    — PHP-файл ядра/проекта: 200 — файл выполняется (warning), текст
 *            исходника в ответе — critical;
 *   dir    — служебный каталог: листинг (200 со «Index of») — warning.
 *
 * @var array<int,array{path:string,type:string}>
 */
const ELV_EXTERNAL_PATHS = [
    ['path' => '/.git/HEAD', 'type' => 'vcs'],
    ['path' => '/.git/config', 'type' => 'vcs'],
    ['path' => '/.svn/entries', 'type' => 'vcs'],
    ['path' => '/.hg/requires', 'type' => 'vcs'],
    ['path' => '/.env', 'type' => 'secret'],
    ['path' => '/bitrix/.settings.php', 'type' => 'php'],
    ['path' => '/bitrix/php_interface/dbconn.php', 'type' => 'php'],
    ['path' => '/local/php_interface/init.php', 'type' => 'php'],
    ['path' => '/bitrix/backup/', 'type' => 'dir'],
    ['path' => '/bitrix/tools/', 'type' => 'dir'],
    ['path' => '/1c/', 'type' => 'dir'],
    ['path' => '/upload/', 'type' => 'dir'],
];

/**
 * Разбор URL: схема, хост, порт, корневой путь.
 *
 * @return array{url:string,scheme:string,host:string,port:int,root:string}|null
 */
function elv_external_parse_url(string $url): ?array
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    $path = (string)($parts['path'] ?? '/');
    if ($path === '') {
        $path = '/';
    }

    return [
        'url' => $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $port : '') . $path,
        'scheme' => $scheme,
        'host' => (string)$parts['host'],
        'port' => $port,
        'root' => $path,
    ];
}

/**
 * Канонический адрес сайта для белого списка внешней проверки.
 * Принимает только корень http(s)://host[:port]/ без логина, query и якоря:
 * так строка из формы не может увести проверку на чужой хост или путь.
 */
function elv_external_canonical_url(string $url): ?string
{
    $raw = trim($url);
    if ($raw === '' || preg_match('/[\s\x00-\x1f\x7f]/', $raw) === 1) {
        return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw) !== 1) {
        return null;
    }
    $parts = parse_url($raw);
    if (!is_array($parts)) {
        return null;
    }
    if (!empty($parts['user']) || !empty($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host === '' || trim($host, '[]') === '') {
        return null;
    }
    $bareHost = trim($host, '[]');
    if (filter_var($bareHost, FILTER_VALIDATE_IP) === false
        && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1) {
        return null;
    }
    if (!str_starts_with($host, '[') && str_contains($host, ':')) {
        return null;
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    $defaultPort = $scheme === 'https' ? 443 : 80;
    $portPart = ($port !== null && $port !== $defaultPort) ? ':' . $port : '';
    $path = (string)($parts['path'] ?? '/');
    if ($path === '') {
        $path = '/';
    }
    if ($path !== '/') {
        return null;
    }

    return $scheme . '://' . $host . $portPart . '/';
}

/** Адрес входит в белый список (сравнение канонических корней). */
function elv_external_url_allowed(string $url, array $whitelist): bool
{
    $canonical = elv_external_canonical_url($url);
    if ($canonical === null) {
        return false;
    }
    foreach ($whitelist as $allowed) {
        if (!is_string($allowed)) {
            continue;
        }
        if (elv_external_canonical_url($allowed) === $canonical) {
            return true;
        }
    }
    return false;
}

/**
 * Читает готовый data/external.json и проверяет формат перед тем, как отдать
 * его отчёту. Битый JSON или чужая структура отклоняются, а не превращаются
 * в ложные «норма/нет данных».
 *
 * @return array{ok:bool,error:string,facts:?array}
 */
function elv_external_read_file(string $path): array
{
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return ['ok' => false, 'error' => 'файл не найден или недоступен для чтения', 'facts' => null];
    }
    if ((int)@filesize($path) > 2 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'файл слишком большой (больше 2 МБ)', 'facts' => null];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return ['ok' => false, 'error' => 'файл пуст', 'facts' => null];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'некорректный JSON: ' . json_last_error_msg(), 'facts' => null];
    }
    $format = $data['format'] ?? '';
    if (!is_string($format) || $format !== ELV_EXTERNAL_FORMAT) {
        $shown = is_string($format) && $format !== '' ? $format : 'пустой';
        return ['ok' => false, 'error' => 'неизвестный формат external: ' . $shown, 'facts' => null];
    }
    $parsed = elv_external_parse_url((string)($data['url'] ?? ''));
    if ($parsed === null) {
        return ['ok' => false, 'error' => 'некорректный url в external.json', 'facts' => null];
    }
    if ((string)($data['scheme'] ?? '') !== $parsed['scheme']) {
        return ['ok' => false, 'error' => 'схема external.json не совпадает с url', 'facts' => null];
    }
    foreach (['tls', 'redirect', 'headers', 'paths', 'ttfb', 'static', 'seo', 'sitemap'] as $section) {
        if (!isset($data[$section]) || !is_array($data[$section])) {
            return ['ok' => false, 'error' => 'в external.json нет раздела ' . $section, 'facts' => null];
        }
    }

    return ['ok' => true, 'error' => '', 'facts' => $data];
}

/**
 * Один GET-запрос: код, заголовки, первые байты тела и TTFB.
 *
 * Редиректы не выполняются: нужен код служебного пути, а не конечной страницы.
 * Тело читается не больше $options['max_bytes'] (по умолчанию 2 КБ).
 *
 * @param array{timeout?:int,max_bytes?:int,no_body?:bool,insecure?:bool} $options
 * @return array{url:string,status:int,headers:array<string,string>,body:string,bytes:int,ttfb_ms:?int,error:?string,truncated:bool}
 */
function elv_external_http(string $url, array $options = []): array
{
    $timeout = max(1, (int)($options['timeout'] ?? 10));
    $maxBytes = max(0, (int)($options['max_bytes'] ?? 2048));
    $insecure = !empty($options['insecure']);
    $result = [
        'url' => $url,
        'status' => 0,
        'headers' => [],
        'body' => '',
        'bytes' => 0,
        'ttfb_ms' => null,
        'error' => null,
        'truncated' => false,
    ];

    if (function_exists('curl_init')) {
        $body = '';
        $headers = [];
        $truncated = false;
        $ch = curl_init();
        if ($ch === false) {
            $result['error'] = 'curl_init() не создал дескриптор';

            return $result;
        }
        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => !$insecure,
            CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
            CURLOPT_USERAGENT => ELV_EXTERNAL_UA,
            CURLOPT_HTTPHEADER => [
                'Accept: */*',
                'Accept-Encoding: ' . (string)($options['accept_encoding'] ?? 'identity'),
            ],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $trimmed = rtrim($line, "\r\n");
                if ($trimmed === '') {
                    return strlen($line);
                }
                if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d{3})#i', $trimmed, $m) === 1) {
                    $headers = [];
                    $headers[':status'] = $m[1];
                    return strlen($line);
                }
                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    if ($name !== '') {
                        $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$truncated, $maxBytes): int {
                $have = strlen($body);
                if ($have >= $maxBytes) {
                    $truncated = true;
                    return 0;
                }
                $take = min(strlen($chunk), $maxBytes - $have);
                $body .= substr($chunk, 0, $take);
                if ($take < strlen($chunk)) {
                    $truncated = true;
                    return 0;
                }

                return strlen($chunk);
            },
        ];
        if ($maxBytes === 0) {
            $curlOptions[CURLOPT_NOBODY] = true;
        }
        curl_setopt_array($ch, $curlOptions);
        $rawStatus = 0;
        $execResult = curl_exec($ch);
        $rawStatus = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ttfbTotal = curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
        $ttfbPre = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME);
        $error = curl_errno($ch) !== 0 ? curl_error($ch) : null;
        $errorNo = curl_errno($ch);
        curl_close($ch);

        // Обрыв на лимите тела — не ошибка: код и заголовки уже получены.
        if ($error !== null && $truncated && in_array($errorNo, [23], true)) {
            $error = null;
        }
        $status = isset($headers[':status']) ? (int)$headers[':status'] : $rawStatus;
        unset($headers[':status']);
        $result['status'] = $status;
        $result['headers'] = $headers;
        $result['body'] = $body;
        $result['bytes'] = strlen($body);
        $result['truncated'] = $truncated;
        $result['error'] = $error;
        if ($status > 0 && is_numeric($ttfbTotal)) {
            $wait = max(0.0, (float)$ttfbTotal - (is_numeric($ttfbPre) ? (float)$ttfbPre : 0.0));
            $result['ttfb_ms'] = (int)round($wait * 1000);
            if (is_numeric($ttfbPre)) {
                $result['connect_ms'] = (int)round(((float)$ttfbPre) * 1000);
            }
        }
        if ($execResult === false && $error === null && $status === 0) {
            $result['error'] = 'запрос не выполнен';
        }

        return $result;
    }

    // Запасной путь без cURL: потоки PHP. TTFB — время до открытия потока,
    // включая подключение (разделить ожидание сервера и DNS/TCP/TLS здесь нельзя).
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'protocol_version' => 1.1,
            'header' => "User-Agent: " . ELV_EXTERNAL_UA . "\r\n"
                . "Accept: */*\r\n"
                . 'Accept-Encoding: ' . (string)($options['accept_encoding'] ?? 'identity') . "\r\n"
                . "Connection: close\r\n",
        ],
        'ssl' => [
            'verify_peer' => !$insecure,
            'verify_peer_name' => !$insecure,
        ],
    ]);
    $started = microtime(true);
    $fp = @fopen($url, 'rb', false, $context);
    $opened = microtime(true);
    if ($fp === false) {
        $last = error_get_last();
        $result['error'] = is_array($last) ? (string)$last['message'] : 'fopen() не открыл URL';

        return $result;
    }
    $result['ttfb_ms'] = (int)round(($opened - $started) * 1000);
    $rawHeaders = $http_response_header ?? [];
    $status = 0;
    $headers = [];
    foreach ($rawHeaders as $line) {
        if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d{3})#i', (string)$line, $m) === 1) {
            $status = (int)$m[1];
            $headers = [];
            continue;
        }
        $pos = strpos((string)$line, ':');
        if ($pos !== false) {
            $name = strtolower(trim(substr((string)$line, 0, $pos)));
            $value = trim(substr((string)$line, $pos + 1));
            if ($name !== '') {
                $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
            }
        }
    }
    $body = '';
    if ($maxBytes > 0) {
        $body = (string)fread($fp, $maxBytes + 1);
        if (strlen($body) > $maxBytes) {
            $body = substr($body, 0, $maxBytes);
            $result['truncated'] = true;
        }
    }
    fclose($fp);
    $result['status'] = $status;
    $result['headers'] = $headers;
    $result['body'] = $body;
    $result['bytes'] = strlen($body);

    return $result;
}

/**
 * Сертификат и параметры TLS-соединения.
 *
 * Сначала проверяется обычным образом (verify_peer=true): так видно, доверяет
 * ли цепочка браузеру. Если проверка не прошла, соединение повторяется без
 * проверки — чтобы прочитать срок действия и издателя, а не только «ошибка».
 *
 * @return array{attempted:bool,ok:bool,protocol:?string,cipher:?string,subject:?string,issuer:?string,valid_from:?string,valid_to:?string,days_left:?int,verified:bool,error:?string}
 */
function elv_external_tls(string $host, int $port = 443, int $timeout = 8): array
{
    $result = [
        'attempted' => true,
        'ok' => false,
        'protocol' => null,
        'cipher' => null,
        'subject' => null,
        'issuer' => null,
        'valid_from' => null,
        'valid_to' => null,
        'days_left' => null,
        'verified' => false,
        'error' => null,
    ];
    if (!function_exists('stream_socket_client') || !function_exists('openssl_x509_parse')) {
        $result['error'] = 'нет stream_socket_client() или openssl: TLS не проверен';

        return $result;
    }
    $address = 'ssl://' . $host . ':' . $port;
    $makeContext = static function (bool $verify) use ($host): mixed {
        return stream_context_create([
            'ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => !$verify,
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
    };
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(
        $address,
        $errno,
        $errstr,
        $timeout,
        STREAM_CLIENT_CONNECT,
        $makeContext(true)
    );
    $verified = $fp !== false;
    if ($fp === false) {
        $firstError = $errstr !== '' ? $errstr : 'соединение не установлено';
        $fp = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $makeContext(false)
        );
        if ($fp === false) {
            $result['error'] = $firstError;

            return $result;
        }
        $result['error'] = 'сертификат не прошёл проверку: ' . $firstError;
    }
    $meta = stream_get_meta_data($fp);
    if (isset($meta['crypto']) && is_array($meta['crypto'])) {
        $result['protocol'] = isset($meta['crypto']['protocol']) ? (string)$meta['crypto']['protocol'] : null;
        $result['cipher'] = isset($meta['crypto']['cipher_name']) ? (string)$meta['crypto']['cipher_name'] : null;
    }
    $params = stream_context_get_params($fp);
    $cert = $params['options']['ssl']['peer_certificate'] ?? null;
    fclose($fp);
    $result['verified'] = $verified;
    if (($result['protocol'] ?? null) === null) {
        $result['protocol'] = 'версия не определена';
    }
    // PHP 8: peer_certificate приходит объектом OpenSSLCertificate, в PHP 7 —
    // ресурсом, строкой (PEM) бывает при ручной передаче.
    $isCert = (class_exists('OpenSSLCertificate') && $cert instanceof \OpenSSLCertificate)
        || is_resource($cert)
        || (is_string($cert) && $cert !== '');
    if (!$isCert) {
        $result['error'] = ($result['error'] ?? '') === ''
            ? 'сертификат не получен из контекста потока'
            : $result['error'] . '; сертификат не получен из контекста потока';

        return $result;
    }
    $parsed = @openssl_x509_parse($cert);
    if (!is_array($parsed)) {
        $result['error'] = 'openssl_x509_parse не разобрал сертификат';

        return $result;
    }
    $result['ok'] = true;
    $result['subject'] = is_array($parsed['subject'] ?? null)
        ? (string)($parsed['subject']['CN'] ?? ($parsed['name'] ?? ''))
        : null;
    $result['issuer'] = is_array($parsed['issuer'] ?? null)
        ? (string)($parsed['issuer']['CN'] ?? ($parsed['issuer']['O'] ?? ''))
        : null;
    $from = isset($parsed['validFrom_time_t']) ? (int)$parsed['validFrom_time_t'] : 0;
    $to = isset($parsed['validTo_time_t']) ? (int)$parsed['validTo_time_t'] : 0;
    if ($from > 0) {
        $result['valid_from'] = gmdate('Y-m-d', $from);
    }
    if ($to > 0) {
        $result['valid_to'] = gmdate('Y-m-d', $to);
        $result['days_left'] = (int)floor(($to - time()) / 86400);
    }

    return $result;
}

/**
 * Вердикт по одному служебному пути.
 *
 * Софт-404 (сервер отдаёт 200 на любой путь) распознаётся по совпадению тела с
 * ответом на заведомо несуществующий путь: иначе проверка даёт ложные находки.
 *
 * @param array{path:string,type:string} $probe
 * @param array{status:int,body:string,bytes:int,headers:array<string,string>} $response
 * @param array{status:int,body:string} $baseline
 * @return string exposed|executes|listing|blocked|redirect|soft_404|open|neutral|unreachable|unknown
 */
function elv_external_path_verdict(array $probe, array $response, array $baseline): string
{
    $status = (int)$response['status'];
    if ($status === 0) {
        return 'unreachable';
    }
    $body = (string)$response['body'];
    $type = (string)$probe['type'];
    $baselineStatus = (int)$baseline['status'];
    $baselineBody = (string)$baseline['body'];

    if ($status === 200 && $baselineStatus === 200 && $body === $baselineBody) {
        return 'soft_404';
    }
    if ($status === 200 && $baselineStatus !== 200 && $baselineBody !== '' && $body === $baselineBody) {
        return 'soft_404';
    }
    if (in_array($status, [401, 403, 404, 410, 406, 429], true)) {
        return 'blocked';
    }
    if ($status >= 300 && $status < 400) {
        return 'redirect';
    }
    if ($status !== 200) {
        return 'unknown';
    }
    $text = strtolower(substr($body, 0, 1024));
    $isHtml = str_contains($text, '<!doctype html') || str_contains($text, '<html');
    if ($type === 'vcs') {
        // Только точные признаки по имени файла: слово «directory» на обычной
        // HTML-странице — не утечка репозитория.
        if ($isHtml) {
            return 'unknown';
        }
        $path = (string)($probe['path'] ?? '');
        $raw = substr($body, 0, 1024);
        if (str_ends_with($path, '/.git/HEAD')) {
            $ok = preg_match('~^(ref:\s*refs/|[0-9a-f]{40}\s*$)~m', $raw) === 1;
        } elseif (str_ends_with($path, '/.git/config')) {
            $ok = str_contains($raw, '[core]') || str_contains($raw, 'repositoryformatversion');
        } elseif (str_ends_with($path, '/.svn/entries')) {
            $ok = preg_match('~^\d+\s*\n\s*(dir|file)\b~', $raw) === 1 || str_contains($raw, '<wc-entries');
        } elseif (str_ends_with($path, '/.hg/requires')) {
            $ok = preg_match('~^(revlogv1|store|fncache|dotencode|generaldelta)\s*$~m', $raw) === 1;
        } else {
            $ok = false;
        }

        return $ok ? 'exposed' : 'unknown';
    }
    if ($type === 'secret') {
        if (trim($body) === '' || $isHtml) {
            return 'unknown';
        }

        // Признак утечки .env — строки вида KEY=VALUE, а не просто непустой ответ.
        return preg_match('~^[A-Z0-9_]+\s*=~m', $body) === 1 ? 'exposed' : 'unknown';
    }
    if ($type === 'php') {
        // Утечка исходника — только если ответ не HTML и начинается с PHP-тега.
        if (!$isHtml && preg_match('~^\s*<\?(php|=)?\s~i', $body) === 1) {
            return 'exposed';
        }
        // Пустой ответ — файл выполнился и ничего не вывел: это не утечка и не
        // повод для находки, только пометка в деталях ответа.
        if (trim($body) === '') {
            return 'neutral';
        }

        return 'executes';
    }
    if ($type === 'dir') {
        if (str_contains($text, 'index of') || str_contains($text, 'parent directory')) {
            return 'listing';
        }

        return 'open';
    }

    return 'unknown';
}

/**
 * Сбор внешнего слоя по URL.
 *
 * @param array{timeout?:int,samples?:int,insecure?:bool} $options
 * @return array<string,mixed>
 */
function elv_external_collect(string $url, array $options = []): array
{
    $parsed = elv_external_parse_url($url);
    if ($parsed === null) {
        throw new InvalidArgumentException('URL должен начинаться с http:// или https://: ' . $url);
    }
    $timeout = max(1, (int)($options['timeout'] ?? 10));
    $samples = max(1, min(5, (int)($options['samples'] ?? 3)));
    $insecure = !empty($options['insecure']);
    $base = $parsed['url'];

    $facts = [
        'format' => ELV_EXTERNAL_FORMAT,
        'collected_at' => gmdate('c'),
        'url' => $base,
        'scheme' => $parsed['scheme'],
        'host' => $parsed['host'],
        'port' => $parsed['port'],
        'insecure' => $insecure,
        'tls' => ['attempted' => false, 'ok' => false, 'error' => null, 'protocol' => null],
        'redirect' => ['attempted' => false, 'http_status' => 0, 'location' => null, 'https_ok' => false, 'error' => null],
        'headers' => ['attempted' => false, 'status' => 0, 'values' => [], 'missing' => [], 'error' => null],
        'paths' => ['checked' => 0, 'items' => [], 'exposed' => [], 'baseline' => null, 'inconclusive' => false, 'unreachable' => false],
        'ttfb' => ['samples' => [], 'median_ms' => null, 'p90_ms' => null],
        'static' => ['attempted' => false],
        'seo' => ['attempted' => false],
        'sitemap' => ['attempted' => false],
        'errors' => [],
    ];

    // 1. Сертификат: только для HTTPS, иначе проверка неприменима.
    if ($parsed['scheme'] === 'https') {
        $facts['tls'] = elv_external_tls($parsed['host'], $parsed['port'], min(8, $timeout));
        if (($facts['tls']['error'] ?? null) !== null) {
            $facts['errors'][] = 'tls: ' . (string)$facts['tls']['error'];
        }
    }

    // 2. Перенаправление HTTP → HTTPS: запрос на 80-й порт того же хоста.
    if ($parsed['scheme'] === 'https') {
        $httpUrl = 'http://' . $parsed['host']
            . ($parsed['port'] !== 443 ? ':' . $parsed['port'] : '') . '/';
        $redirectResponse = elv_external_http($httpUrl, ['timeout' => $timeout, 'max_bytes' => 512, 'insecure' => $insecure]);
        $location = (string)($redirectResponse['headers']['location'] ?? '');
        $facts['redirect'] = [
            'attempted' => true,
            'http_status' => (int)$redirectResponse['status'],
            'location' => $location !== '' ? $location : null,
            'https_ok' => str_starts_with(strtolower($location), 'https://'),
            'error' => $redirectResponse['error'] ?? null,
        ];
        if (($redirectResponse['error'] ?? null) !== null) {
            $facts['errors'][] = 'redirect: ' . (string)$redirectResponse['error'];
        }
    }

    // 3. Заголовки и TTFB: несколько запросов к корню, чтобы медиана не зависела
    //    от одного холодного старта.
    $samplesMs = [];
    $connectMs = [];
    $first = null;
    for ($i = 0; $i < $samples; $i++) {
        $response = elv_external_http($base, ['timeout' => $timeout, 'max_bytes' => 262144, 'insecure' => $insecure]);
        if ($first === null) {
            $first = $response;
        }
        if (($response['error'] ?? null) !== null) {
            $facts['errors'][] = 'root: ' . (string)$response['error'];
        }
        if (is_int($response['ttfb_ms'] ?? null)) {
            $samplesMs[] = (int)$response['ttfb_ms'];
        }
        if (is_int($response['connect_ms'] ?? null)) {
            $connectMs[] = (int)$response['connect_ms'];
        }
    }
    if ($first !== null) {
        $headers = is_array($first['headers']) ? $first['headers'] : [];
        $facts['headers'] = [
            'attempted' => true,
            'status' => (int)$first['status'],
            'values' => $headers,
            'missing' => elv_external_missing_headers($headers, $parsed['scheme']),
            'error' => $first['error'] ?? null,
        ];
    }
    if ($samplesMs !== []) {
        sort($samplesMs);
        $middle = (int)floor((count($samplesMs) - 1) / 2);
        $median = count($samplesMs) % 2 === 1
            ? $samplesMs[$middle]
            : (int)round(($samplesMs[$middle] + $samplesMs[$middle + 1]) / 2);
        $index90 = (int)ceil(0.9 * (count($samplesMs) - 1));
        $connectMedian = null;
        if ($connectMs !== []) {
            sort($connectMs);
            $cm = (int)floor((count($connectMs) - 1) / 2);
            $connectMedian = count($connectMs) % 2 === 1
                ? $connectMs[$cm]
                : (int)round(($connectMs[$cm] + $connectMs[$cm + 1]) / 2);
        }
        $facts['ttfb'] = [
            'samples' => $samplesMs,
            'median_ms' => $median,
            'p90_ms' => $samplesMs[$index90] ?? $median,
            'connect_median_ms' => $connectMedian,
        ];
    }

    // 4. Служебные пути. Сначала базовый ответ на несуществующий адрес:
    //    если сайт отвечает на всё 200, коды путей недостоверны.
    $defaultPort = $parsed['scheme'] === 'https' ? 443 : 80;
    $origin = $parsed['scheme'] . '://' . $parsed['host']
        . ($parsed['port'] === $defaultPort ? '' : ':' . $parsed['port']);
    $probePath = '/elv-audit-probe-' . bin2hex(random_bytes(6)) . '/';
    $baseline = elv_external_http($origin . $probePath, ['timeout' => $timeout, 'max_bytes' => 1024, 'insecure' => $insecure]);
    $facts['paths']['baseline'] = [
        'path' => $probePath,
        'status' => (int)$baseline['status'],
        'bytes' => (int)$baseline['bytes'],
        'error' => $baseline['error'] ?? null,
    ];
    $facts['paths']['unreachable'] = (int)$baseline['status'] === 0;
    $facts['paths']['inconclusive'] = (int)$baseline['status'] === 200;

    if (!$facts['paths']['inconclusive'] && !$facts['paths']['unreachable']) {
        foreach (ELV_EXTERNAL_PATHS as $probe) {
            $response = elv_external_http($origin . $probe['path'], ['timeout' => $timeout, 'max_bytes' => 2048, 'insecure' => $insecure]);
            $verdict = elv_external_path_verdict($probe, $response, $baseline);
            $item = [
                'path' => $probe['path'],
                'type' => $probe['type'],
                'status' => (int)$response['status'],
                'bytes' => (int)$response['bytes'],
                'verdict' => $verdict,
            ];
                $facts['paths']['items'][] = $item;
            if (in_array($verdict, ['exposed', 'executes', 'listing'], true)) {
                $facts['paths']['exposed'][] = $item;
            }
            if (($response['error'] ?? null) !== null) {
                $facts['errors'][] = 'path ' . $probe['path'] . ': ' . (string)$response['error'];
            }
            usleep(50000);
        }
    }
    $facts['paths']['checked'] = count($facts['paths']['items']);
    $facts['paths']['waf_suspected'] = elv_external_paths_waf_suspected(
        $facts['paths']['items'],
        $facts['paths']['exposed']
    );

    // 5. SEO главной, статика и sitemap по HTTP.
    $homeBody = $first !== null ? (string)($first['body'] ?? '') : '';
    if ($first !== null && (int)($first['status'] ?? 0) > 0) {
        $seo = elv_external_parse_html_facts($homeBody, (string)$parsed['host']);
        $seo['attempted'] = true;
        $facts['seo'] = $seo;
        $asset = elv_external_find_asset($homeBody, $origin, (string)$parsed['host']);
        if ($asset !== null) {
            $assetResponse = elv_external_http($asset['url'], [
                'timeout' => $timeout,
                'max_bytes' => 1024,
                'accept_encoding' => 'gzip, deflate, br',
                'insecure' => $insecure,
            ]);
            $assetHeaders = is_array($assetResponse['headers'] ?? null) ? $assetResponse['headers'] : [];
            $facts['static'] = array_merge([
                'attempted' => true,
                'url' => (string)$asset['url'],
                'type' => (string)$asset['type'],
                'status' => (int)($assetResponse['status'] ?? 0),
                'content_type' => (string)($assetHeaders['content-type'] ?? ''),
                'error' => $assetResponse['error'] ?? null,
            ], elv_external_cache_info($assetHeaders));
            if (($assetResponse['error'] ?? null) !== null) {
                $facts['errors'][] = 'static: ' . (string)$assetResponse['error'];
            }
        } else {
            $facts['static'] = [
                'attempted' => false,
                'reason' => 'на главной не найден локальный CSS/JS/изображение',
            ];
        }
    } else {
        $facts['seo'] = ['attempted' => false];
    }

    $sitemapUrl = $origin . '/sitemap.xml';
    $sitemapResponse = elv_external_http($sitemapUrl, ['timeout' => $timeout, 'max_bytes' => 262144, 'insecure' => $insecure]);
    $sitemapBody = (string)($sitemapResponse['body'] ?? '');
    $facts['sitemap'] = [
        'attempted' => true,
        'url' => $sitemapUrl,
        'status' => (int)($sitemapResponse['status'] ?? 0),
        'content_type' => (string)($sitemapResponse['headers']['content-type'] ?? ''),
        'is_index' => str_contains(strtolower($sitemapBody), '<sitemapindex'),
        'urls' => (int)preg_match_all('/<loc\b/i', $sitemapBody),
        'error' => $sitemapResponse['error'] ?? null,
    ];
    if (($sitemapResponse['error'] ?? null) !== null) {
        $facts['errors'][] = 'sitemap: ' . (string)$sitemapResponse['error'];
    }

    return $facts;
}

/**
 * Атрибут HTML-тега (двойные/одинарные кавычки или без кавычек).
 */
function elv_external_html_attr(string $tag, string $name): ?string
{
    $pattern = '/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';
    if (preg_match($pattern, $tag, $m) !== 1) {
        return null;
    }
    foreach ([1, 2, 3] as $index) {
        if (isset($m[$index]) && $m[$index] !== '') {
            return html_entity_decode((string)$m[$index], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    return '';
}

/**
 * Факты SEO главной страницы без сохранения HTML: title, description,
 * canonical, h1, изображения без alt.
 *
 * @return array<string,mixed>
 */
function elv_external_parse_html_facts(string $html, string $host): array
{
    $title = '';
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) === 1) {
        $title = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
    $description = '';
    if (preg_match_all('/<meta\b[^>]*>/i', $html, $metas) > 0) {
        foreach ($metas[0] as $tag) {
            $name = strtolower(trim((string)elv_external_html_attr($tag, 'name')));
            if ($name === 'description') {
                $description = trim((string)elv_external_html_attr($tag, 'content'));
                break;
            }
        }
    }
    $canonical = null;
    if (preg_match_all('/<link\b[^>]*>/i', $html, $links) > 0) {
        foreach ($links[0] as $tag) {
            $rel = strtolower(trim((string)elv_external_html_attr($tag, 'rel')));
            if (in_array('canonical', preg_split('/\s+/', $rel) ?: [], true)) {
                $href = trim((string)elv_external_html_attr($tag, 'href'));
                if ($href !== '') {
                    $canonical = $href;
                    break;
                }
            }
        }
    }
    $canonicalHost = null;
    $canonicalHostMatch = null;
    if ($canonical !== null) {
        if (str_starts_with($canonical, '/') || str_starts_with($canonical, './')) {
            $canonicalHost = strtolower($host);
            $canonicalHostMatch = true;
        } else {
            $parsedCanonical = parse_url($canonical);
            if (is_array($parsedCanonical) && !empty($parsedCanonical['host'])) {
                $canonicalHost = strtolower((string)$parsedCanonical['host']);
                $canonicalHostMatch = $canonicalHost === strtolower($host);
            }
        }
    }
    $h1Count = (int)preg_match_all('/<h1\b[^>]*>/i', $html);
    $images = (int)preg_match_all('/<img\b[^>]*>/i', $html, $imagesTags);
    $withoutAlt = 0;
    foreach ($imagesTags[0] ?? [] as $tag) {
        if (elv_external_html_attr($tag, 'alt') === null) {
            $withoutAlt++;
        }
    }

    return [
        'title' => mb_substr($title, 0, 200),
        'title_length' => mb_strlen($title),
        'has_description' => $description !== '',
        'description_length' => mb_strlen($description),
        'has_canonical' => $canonical !== null,
        'canonical' => $canonical !== null ? mb_substr($canonical, 0, 300) : null,
        'canonical_host' => $canonicalHost,
        'canonical_host_match' => $canonicalHostMatch,
        'h1_count' => $h1Count,
        'images' => $images,
        'images_without_alt' => $withoutAlt,
    ];
}

/**
 * Первый локальный статический ресурс на главной: CSS, затем JS, затем img.
 *
 * @return array{url:string,type:string}|null
 */
function elv_external_find_asset(string $html, string $origin, string $host): ?array
{
    $resolve = static function (string $href) use ($origin, $host): ?string {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, 'data:') || str_starts_with($href, '#')
            || str_starts_with($href, 'javascript:')
        ) {
            return null;
        }
        if (str_starts_with($href, '//')) {
            $href = (str_starts_with($origin, 'https://') ? 'https:' : 'http:') . $href;
        } elseif (!preg_match('#^https?://#i', $href)) {
            $href = str_starts_with($href, '/') ? $origin . $href : $origin . '/' . $href;
        }
        $parts = parse_url($href);
        if (!is_array($parts) || empty($parts['host'])
            || strtolower((string)$parts['host']) !== strtolower($host)
        ) {
            return null;
        }
        $result = strtolower((string)($parts['scheme'] ?? 'http')) . '://' . (string)$parts['host'];
        if (isset($parts['port'])) {
            $result .= ':' . (int)$parts['port'];
        }
        $result .= (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $result .= '?' . (string)$parts['query'];
        }
        return $result;
    };

    if (preg_match_all('/<link\b[^>]*>/i', $html, $links) > 0) {
        foreach ($links[0] as $tag) {
            $rel = strtolower((string)elv_external_html_attr($tag, 'rel'));
            $href = (string)elv_external_html_attr($tag, 'href');
            if (str_contains($rel, 'stylesheet') && $href !== '') {
                $url = $resolve($href);
                if ($url !== null) {
                    return ['url' => $url, 'type' => 'css'];
                }
            }
        }
    }
    if (preg_match_all('/<script\b[^>]*>/i', $html, $scripts) > 0) {
        foreach ($scripts[0] as $tag) {
            $src = (string)elv_external_html_attr($tag, 'src');
            if ($src !== '') {
                $url = $resolve($src);
                if ($url !== null) {
                    return ['url' => $url, 'type' => 'js'];
                }
            }
        }
    }
    if (preg_match_all('/<img\b[^>]*>/i', $html, $images) > 0) {
        foreach ($images[0] as $tag) {
            $src = (string)elv_external_html_attr($tag, 'src');
            if ($src !== '') {
                $url = $resolve($src);
                if ($url !== null) {
                    return ['url' => $url, 'type' => 'img'];
                }
            }
        }
    }

    return null;
}

/**
 * Сжатие и кэширование статического ресурса по заголовкам ответа.
 *
 * @param array<string,string> $headers
 * @return array{compressed:bool,content_encoding:string,cache_control:string,expires:string,cache_ttl:?int,cacheable:bool}
 */
function elv_external_cache_info(array $headers): array
{
    $encoding = strtolower(trim((string)($headers['content-encoding'] ?? '')));
    $compressed = $encoding !== '' && $encoding !== 'identity';
    $cacheControl = (string)($headers['cache-control'] ?? '');
    $lower = strtolower($cacheControl);
    $ttl = null;
    if (preg_match('/max-age\s*=\s*(\d+)/', $lower, $m) === 1) {
        $ttl = (int)$m[1];
    }
    $noStore = str_contains($lower, 'no-store') || str_contains($lower, 'no-cache');
    $expiresOk = false;
    $expires = (string)($headers['expires'] ?? '');
    if ($expires !== '') {
        $time = strtotime($expires);
        $expiresOk = $time !== false && $time > time() + 3600;
    }
    $cacheable = !$noStore && (($ttl !== null && $ttl >= 3600) || $expiresOk);

    return [
        'compressed' => $compressed,
        'content_encoding' => $encoding,
        'cache_control' => mb_substr($cacheControl, 0, 200),
        'expires' => mb_substr($expires, 0, 100),
        'cache_ttl' => $ttl,
        'cacheable' => $cacheable,
    ];
}

/**
 * Каких защитных заголовков нет. HSTS проверяется только для HTTPS: по HTTP
 * этот заголовок браузер игнорирует.
 *
 * @param array<string,string> $headers
 * @return array<int,string>
 */
function elv_external_missing_headers(array $headers, string $scheme): array
{
    $missing = [];
    $has = static function (string $name) use ($headers): bool {
        return isset($headers[$name]) && trim((string)$headers[$name]) !== '';
    };
    if ($scheme === 'https' && !$has('strict-transport-security')) {
        $missing[] = 'Strict-Transport-Security';
    }
    if (!$has('x-content-type-options')
        || !str_contains(strtolower((string)$headers['x-content-type-options']), 'nosniff')
    ) {
        $missing[] = 'X-Content-Type-Options';
    }
    $frameProtected = $has('x-frame-options')
        || (isset($headers['content-security-policy'])
            && str_contains(strtolower((string)$headers['content-security-policy']), 'frame-ancestors'));
    if (!$frameProtected) {
        $missing[] = 'X-Frame-Options или CSP frame-ancestors';
    }
    if (!$has('content-security-policy')) {
        $missing[] = 'Content-Security-Policy';
    }
    if (!$has('referrer-policy')) {
        $missing[] = 'Referrer-Policy';
    }

    return $missing;
}

/**
 * Массовые 403/429/406/503 на служебных путях при отсутствии открытых путей:
 * так обычно отвечает WAF/CDN на автоматические запросы, а не сам сайт.
 * Иначе такие ответы давали бы ложный critical/warning «путь открыт».
 *
 * @param array<int,array<string,mixed>> $items
 * @param array<int,array<string,mixed>> $exposed
 */
function elv_external_paths_waf_suspected(array $items, array $exposed): bool
{
    if ($exposed !== [] || count($items) < 3) {
        return false;
    }
    $blocked = 0;
    foreach ($items as $item) {
        if (in_array((int)($item['status'] ?? 0), [403, 429, 406, 503], true)) {
            $blocked++;
        }
    }

    return $blocked >= 3 && $blocked * 2 >= count($items);
}

/**
 * Факты внешнего слоя → проверки отчёта.
 *
 * Возвращает массив в формате ElvReportBuilder::check(): id, group, label,
 * value, ok, severity, finding, status, reason. Решение о статусе — здесь,
 * чтобы скрипт и отчёт не расходились.
 *
 * @param array<string,mixed>|null $facts
 * @return array<int,array<string,mixed>>
 */
function elv_external_checks(?array $facts): array
{
    $group = 'Внешний контур';
    $checks = [];

    $add = static function (
        array &$checks,
        string $id,
        string $label,
        mixed $value,
        bool $ok,
        string $severity = 'info',
        ?array $finding = null,
        string $status = '',
        string $reason = ''
    ) use ($group): void {
        $checks[] = [
            'id' => $id,
            'group' => $group,
            'label' => $label,
            'value' => is_bool($value) ? ($value ? 'да' : 'нет') : (string)$value,
            'ok' => $ok,
            'severity' => $severity,
            'finding' => $finding,
            'status' => $status,
            'reason' => $reason,
        ];
    };

    if ($facts === null) {
        foreach ([
            ['http.tls', 'TLS сертификат действителен'],
            ['http.redirect', 'HTTP перенаправляется на HTTPS'],
            ['http.headers', 'Защитные заголовки на месте'],
            ['http.paths', 'Служебные пути закрыты'],
            ['http.ttfb', 'Сервер отвечает быстро'],
            ['http.static', 'Статика отдаётся сжатой и кешируемой'],
            ['http.seo', 'SEO-теги и разметка главной в порядке'],
            ['http.sitemap', 'Sitemap доступен по HTTP'],
        ] as [$id, $label]) {
            $add(
                $checks,
                $id,
                $label,
                'нет данных: раздел external отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран без внешней проверки: запустите check-external.php --url=…'
            );
        }

        return $checks;
    }

    $format = (string)($facts['format'] ?? '');
    if ($format !== ELV_EXTERNAL_FORMAT) {
        $add(
            $checks,
            'http.tls',
            'TLS сертификат действителен',
            'нет данных: неизвестный формат external',
            false,
            'info',
            null,
            'no_data',
            'ожидался ' . ELV_EXTERNAL_FORMAT . ', получен ' . ($format !== '' ? $format : 'пустой')
        );

        return $checks;
    }

    $scheme = (string)($facts['scheme'] ?? 'http');
    $url = (string)($facts['url'] ?? '');

    // --- TLS ---
    $tls = is_array($facts['tls'] ?? null) ? $facts['tls'] : [];
    if ($scheme !== 'https') {
        $add(
            $checks,
            'http.tls',
            'TLS сертификат действителен',
            'неприменимо: сайт отвечает по HTTP (' . $url . ')',
            false,
            'info',
            null,
            'not_applicable',
            'сайт работает по HTTP: TLS не используется'
        );
    } elseif (empty($tls['attempted'])) {
        $add(
            $checks,
            'http.tls',
            'TLS сертификат действителен',
            'нет данных: TLS не проверялся',
            false,
            'info',
            null,
            'no_data',
            'соединение по TLS не установлено'
        );
    } elseif (empty($tls['ok']) || ($tls['days_left'] ?? null) === null) {
        $add(
            $checks,
            'http.tls',
            'TLS сертификат действителен',
            'нет данных: ' . (string)($tls['error'] ?? 'сертификат не прочитан'),
            false,
            'info',
            null,
            'no_data',
            'сертификат не прочитан: ' . (string)($tls['error'] ?? 'нет данных')
        );
    } else {
        $days = (int)$tls['days_left'];
        $verified = !empty($tls['verified']);
        $ok = $days > 14 && $verified;
        $value = (string)($tls['protocol'] ?? 'TLS')
            . (($tls['cipher'] ?? null) !== null ? ', ' . (string)$tls['cipher'] : '')
            . ', осталось ' . $days . ' дн.'
            . (isset($tls['valid_to']) ? ' (до ' . (string)$tls['valid_to'] . ')' : '')
            . (isset($tls['issuer']) && $tls['issuer'] !== null ? ', издатель: ' . (string)$tls['issuer'] : '');
        if (!$verified) {
            $value .= '; цепочка не проверена';
        }
        $finding = null;
        if ($days <= 14) {
            $finding = [
                'title' => $days < 0 ? 'Сертификат TLS просрочен' : 'Сертификат TLS истекает',
                'object' => (string)($facts['host'] ?? ''),
                'evidence' => 'осталось ' . $days . ' дн., срок до ' . (string)($tls['valid_to'] ?? '?'),
                'recommendation' => 'Продлить сертификат и настроить автообновление: просроченный сертификат закрывает сайт для посетителей.',
                'recheck' => 'openssl s_client -connect ' . (string)($facts['host'] ?? 'example.com') . ':443 | openssl x509 -noout -dates',
            ];
        } elseif (!$verified) {
            $finding = [
                'title' => 'Сертификат TLS не проходит проверку',
                'object' => (string)($facts['host'] ?? ''),
                'evidence' => 'цепочка не проверена: ' . (string)($tls['error'] ?? 'неизвестная ошибка'),
                'recommendation' => 'Установить полную цепочку сертификатов (промежуточный сертификат) и проверить домен в сертификате.',
                'recheck' => 'https://www.ssllabs.com/ssltest/analyze.html?d=' . (string)($facts['host'] ?? ''),
            ];
        }
        $add($checks, 'http.tls', 'TLS сертификат действителен', $value, $ok, 'warning', $finding);
    }

    // --- Перенаправление HTTP → HTTPS ---
    $redirect = is_array($facts['redirect'] ?? null) ? $facts['redirect'] : [];
    if ($scheme !== 'https') {
        $add(
            $checks,
            'http.redirect',
            'HTTP перенаправляется на HTTPS',
            'неприменимо: сайт работает по HTTP',
            false,
            'info',
            null,
            'not_applicable',
            'https-адреса у сайта нет'
        );
    } elseif (empty($redirect['attempted'])) {
        $add(
            $checks,
            'http.redirect',
            'HTTP перенаправляется на HTTPS',
            'нет данных: HTTP-запрос не выполнен',
            false,
            'info',
            null,
            'no_data',
            'проверка перенаправления не запускалась'
        );
    } elseif ((int)($redirect['http_status'] ?? 0) === 0) {
        $redirectError = (string)($redirect['error'] ?? '');
        $add(
            $checks,
            'http.redirect',
            'HTTP перенаправляется на HTTPS',
            'нет данных: HTTP-запрос не выполнен'
                . ($redirectError !== '' ? ' (' . $redirectError . ')' : ''),
            false,
            'info',
            null,
            'no_data',
            'сайт недоступен по HTTP на этом хосте/порту: запрос вернул код 0'
                . ($redirectError !== '' ? ' — ' . $redirectError : '')
        );
    } else {
        $httpStatus = (int)($redirect['http_status'] ?? 0);
        $location = (string)($redirect['location'] ?? '');
        $httpsOk = !empty($redirect['https_ok']);
        $ok = $httpStatus >= 300 && $httpStatus < 400 && $httpsOk;
        $value = 'код ' . $httpStatus . ($location !== '' ? ' → ' . $location : '');
        $finding = $ok ? null : [
            'title' => 'HTTP не перенаправляется на HTTPS',
            'object' => 'http://' . (string)($facts['host'] ?? '') . '/',
            'evidence' => 'код ' . $httpStatus . ($location !== '' ? ', Location: ' . $location : ', без Location'),
            'recommendation' => 'Настроить постоянный редирект 301 с HTTP на HTTPS: иначе пароли и cookie уходят открытым текстом.',
            'recheck' => 'curl -sI http://' . (string)($facts['host'] ?? 'example.com') . '/',
        ];
        $add($checks, 'http.redirect', 'HTTP перенаправляется на HTTPS', $value, $ok, 'warning', $finding);
    }

    // --- Защитные заголовки ---
    $headers = is_array($facts['headers'] ?? null) ? $facts['headers'] : [];
    if (empty($headers['attempted'])) {
        $add(
            $checks,
            'http.headers',
            'Защитные заголовки на месте',
            'нет данных: главная страница не ответила',
            false,
            'info',
            null,
            'no_data',
            'запрос к корню сайта не выполнен'
        );
    } elseif ((int)($headers['status'] ?? 0) <= 0) {
        $headersError = (string)($headers['error'] ?? '');
        $add(
            $checks,
            'http.headers',
            'Защитные заголовки на месте',
            'нет данных: сайт недоступен'
                . ($headersError !== '' ? ' (' . $headersError . ')' : ''),
            false,
            'info',
            null,
            'no_data',
            'главная страница не ответила: код 0'
                . ($headersError !== '' ? ' — ' . $headersError : '')
        );
    } else {
        $missing = is_array($headers['missing'] ?? null) ? $headers['missing'] : [];
        $strong = array_values(array_filter(
            $missing,
            static fn($name): bool => !in_array((string)$name, ['Referrer-Policy', 'Content-Security-Policy'], true)
        ));
        $ok = $strong === [];
        $value = $missing === []
            ? 'все на месте'
            : 'нет: ' . implode(', ', array_map('strval', $missing));
        $severity = $strong === [] ? 'info' : 'warning';
        $finding = $ok ? null : [
            'title' => 'Нет защитных заголовков ответа',
            'object' => (string)($facts['url'] ?? ''),
            'evidence' => 'нет: ' . implode(', ', array_map('strval', $missing)),
            'recommendation' => 'Добавить заголовки в конфигурацию веб-сервера: X-Content-Type-Options: nosniff, Content-Security-Policy, X-Frame-Options, Referrer-Policy (и HSTS для HTTPS).',
            'recheck' => 'curl -sI ' . (string)($facts['url'] ?? 'https://example.com/'),
        ];
        $add($checks, 'http.headers', 'Защитные заголовки на месте', $value, $ok, $severity, $finding);
    }

    // --- Служебные пути ---
    $paths = is_array($facts['paths'] ?? null) ? $facts['paths'] : [];
    if (empty($paths['items']) && empty($paths['inconclusive'])) {
        $add(
            $checks,
            'http.paths',
            'Служебные пути закрыты',
            'нет данных: служебные пути не проверялись',
            false,
            'info',
            null,
            'no_data',
            'запросы к служебным путям не выполнялись'
        );
    } elseif (!empty($paths['inconclusive'])) {
        $baseline = is_array($paths['baseline'] ?? null) ? $paths['baseline'] : [];
        $add(
            $checks,
            'http.paths',
            'Служебные пути закрыты',
            'нет данных: сервер отвечает 200 на несуществующий путь',
            false,
            'info',
            null,
            'no_data',
            'коды служебных путей недостоверны: '
                . (string)($baseline['path'] ?? '/') . ' → ' . (int)($baseline['status'] ?? 0)
        );
    } elseif (!empty($paths['unreachable'])) {
        $baseline = is_array($paths['baseline'] ?? null) ? $paths['baseline'] : [];
        $baselineError = (string)($baseline['error'] ?? '');
        $add(
            $checks,
            'http.paths',
            'Служебные пути закрыты',
            'нет данных: сайт недоступен'
                . ($baselineError !== '' ? ' (' . $baselineError . ')' : ''),
            false,
            'info',
            null,
            'no_data',
            'служебные пути не проверялись: базовый запрос вернул код 0'
                . ($baselineError !== '' ? ' — ' . $baselineError : '')
        );
    } else {
        $items = is_array($paths['items'] ?? null) ? $paths['items'] : [];
        $exposed = is_array($paths['exposed'] ?? null) ? $paths['exposed'] : [];
        $zeroStatuses = count(array_filter(
            $items,
            static fn($item): bool => (int)($item['status'] ?? 0) === 0
        ));
        if ($items !== [] && $zeroStatuses * 2 > count($items)) {
            $add(
                $checks,
                'http.paths',
                'Служебные пути закрыты',
                'нет данных: большинство путей вернули код 0 (сайт недоступен или запросы блокируются)',
                false,
                'info',
                null,
                'no_data',
                'код 0 у ' . $zeroStatuses . ' из ' . count($items) . ' служебных путей'
            );
        } else {
        $critical = [];
        $warning = [];
        foreach ($exposed as $item) {
            $verdict = (string)($item['verdict'] ?? '');
            $label = (string)($item['path'] ?? '') . ' (' . $verdict . ')';
            if ($verdict === 'exposed') {
                $critical[] = $label;
            } else {
                $warning[] = $label;
            }
        }
        $wafSuspected = elv_external_paths_waf_suspected($items, $exposed);
        if ($wafSuspected) {
            $statusCounts = [];
            foreach ($items as $item) {
                $code = (string)(int)($item['status'] ?? 0);
                $statusCounts[$code] = ($statusCounts[$code] ?? 0) + 1;
            }
            $evidenceParts = [];
            foreach ($statusCounts as $code => $count) {
                $evidenceParts[] = 'код ' . $code . ': ' . $count;
            }
            $ok = false;
            $severity = 'warning';
            $value = 'проверено ' . count($items) . ', большинство ответов с запретом — возможна блокировка WAF/CDN';
            $finding = [
                'title' => 'Возможна блокировка WAF/CDN',
                'object' => (string)($facts['url'] ?? ''),
                'evidence' => 'ответы на служебные пути: ' . implode(', ', $evidenceParts),
                'recommendation' => 'Проверить ответ вручную из браузера или с другого IP: WAF/CDN может отдавать 403 на автоматические запросы. Оценивать доступность служебных путей по ответу 200 с содержимым, а не по массовому запрету.',
                'recheck' => 'curl -sI ' . (string)($facts['url'] ?? '') . '.git/HEAD',
            ];
            $add($checks, 'http.paths', 'Служебные пути закрыты', $value, $ok, $severity, $finding);
        } else {
            $ok = $exposed === [];
            $value = $ok
                ? 'проверено ' . count($items) . ', открытых нет'
                : 'проверено ' . count($items) . ', открыто: ' . implode(', ', array_slice(array_merge($critical, $warning), 0, 5));
            $severity = $critical !== [] ? 'critical' : 'warning';
            $finding = $ok ? null : [
                'title' => $critical !== []
                    ? 'Служебные файлы доступны по HTTP'
                    : 'Служебные пути отвечают без запрета',
                'object' => (string)($facts['url'] ?? ''),
                'evidence' => implode('; ', array_slice(array_merge($critical, $warning), 0, 8)),
                'recommendation' => 'Закрыть путь в конфигурации веб-сервера (deny/return 404), удалить служебные каталоги из веб-корня и проверить, что .env и дампы не лежат рядом с сайтом.',
                'recheck' => 'curl -sI ' . (string)($facts['url'] ?? '') . '.git/HEAD',
            ];
            $add($checks, 'http.paths', 'Служебные пути закрыты', $value, $ok, $severity, $finding);
        }
        }
    }

    // --- TTFB ---
    $ttfb = is_array($facts['ttfb'] ?? null) ? $facts['ttfb'] : [];
    $median = $ttfb['median_ms'] ?? null;
    if ($median === null) {
        $add(
            $checks,
            'http.ttfb',
            'Сервер отвечает быстро',
            'нет данных: время ответа не замерено',
            false,
            'info',
            null,
            'no_data',
            'ни один запрос к главной не выполнился'
        );
    } else {
        $medianMs = (int)$median;
        $limit = 800;
        $criticalLimit = 5000;
        $ok = $medianMs <= $limit;
        $severity = $medianMs > $criticalLimit ? 'critical' : 'warning';
        $value = 'медиана ожидания ' . $medianMs . ' мс из ' . count((array)$ttfb['samples']) . ' запросов'
            . (($ttfb['connect_median_ms'] ?? null) !== null
                ? ' (подключение ' . (int)$ttfb['connect_median_ms'] . ' мс отдельно)'
                : '');
        $finding = $ok ? null : [
            'title' => 'Сервер отвечает медленно',
            'object' => (string)($facts['url'] ?? ''),
            'evidence' => 'TTFB (без времени подключения) ' . $medianMs . ' мс, p90 '
                . (int)($ttfb['p90_ms'] ?? $medianMs) . ' мс'
                . (($ttfb['connect_median_ms'] ?? null) !== null
                    ? ', подключение (DNS+TCP+TLS) ' . (int)$ttfb['connect_median_ms'] . ' мс'
                    : ''),
            'recommendation' => 'Проверить кеш, OPcache и тяжёлые компоненты: TTFB выше 800 мс виден посетителю и снижает позиции. Замер зависит от расстояния до точки проверки; время подключения смотрите отдельно.',
            'recheck' => 'curl -o /dev/null -s -w "%{time_starttransfer}\\n" ' . (string)($facts['url'] ?? ''),
        ];
        $add($checks, 'http.ttfb', 'Сервер отвечает быстро', $value, $ok, $severity, $finding);
    }

    // --- Сжатие и кэш статики ---
    $static = is_array($facts['static'] ?? null) ? $facts['static'] : [];
    if (empty($static['attempted'])) {
        $reason = (string)($static['reason'] ?? 'проверка статики не выполнялась');
        $add(
            $checks,
            'http.static',
            'Статика отдаётся сжатой и кешируемой',
            'нет данных: ' . $reason,
            false,
            'info',
            null,
            'no_data',
            $reason
        );
    } elseif ((int)($static['status'] ?? 0) !== 200) {
        $reason = 'статический ресурс не ответил кодом 200: код ' . (int)($static['status'] ?? 0)
            . (($static['error'] ?? null) !== null ? ', ' . (string)$static['error'] : '');
        $add(
            $checks,
            'http.static',
            'Статика отдаётся сжатой и кешируемой',
            'нет данных: ' . $reason,
            false,
            'info',
            null,
            'no_data',
            $reason
        );
    } else {
        $compressed = !empty($static['compressed']);
        $cacheable = !empty($static['cacheable']);
        $type = (string)($static['type'] ?? 'ресурс');
        $url = (string)($static['url'] ?? '');
        $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
        $encoding = (string)($static['content_encoding'] ?? '');
        $ttl = $static['cache_ttl'] ?? null;
        $ok = $compressed && $cacheable;
        $value = $type . ' ' . $path
            . ': ' . ($compressed ? 'сжатие ' . ($encoding !== '' ? $encoding : 'да') : 'без сжатия')
            . ', ' . ($cacheable
                ? 'кэш' . ($ttl !== null ? ' max-age=' . (int)$ttl : ' по Expires')
                : 'без длительного кэша');
        $finding = $ok ? null : [
            'title' => 'Статика отдаётся без сжатия или кеширования',
            'object' => $url,
            'evidence' => 'статика ' . $path . ': Content-Encoding '
                . ($encoding !== '' ? $encoding : 'нет')
                . ', Cache-Control ' . ((string)($static['cache_control'] ?? '') !== '' ? (string)$static['cache_control'] : 'нет')
                . ', Expires ' . ((string)($static['expires'] ?? '') !== '' ? (string)$static['expires'] : 'нет'),
            'recommendation' => 'Включить gzip/brotli для CSS, JS и изображений и длительный Cache-Control (например, max-age=31536000) для версионированной статики: это ускоряет загрузку и снижает нагрузку.',
            'recheck' => "curl -sI -H 'Accept-Encoding: gzip, br' " . $url,
        ];
        $add($checks, 'http.static', 'Статика отдаётся сжатой и кешируемой', $value, $ok, 'warning', $finding);
    }

    // --- SEO-теги главной ---
    $seo = is_array($facts['seo'] ?? null) ? $facts['seo'] : [];
    if (empty($seo['attempted'])) {
        $reason = 'главная страница не получена: SEO-теги не проверены';
        $add(
            $checks,
            'http.seo',
            'SEO-теги и разметка главной в порядке',
            'нет данных: ' . $reason,
            false,
            'info',
            null,
            'no_data',
            $reason
        );
    } else {
        $issues = [];
        if (trim((string)($seo['title'] ?? '')) === '') {
            $issues[] = 'нет <title>';
        }
        if (empty($seo['has_description'])) {
            $issues[] = 'нет meta description';
        }
        if ((int)($seo['h1_count'] ?? 0) !== 1) {
            $issues[] = 'h1: ' . (int)($seo['h1_count'] ?? 0);
        }
        if (empty($seo['has_canonical'])) {
            $issues[] = 'нет canonical';
        } elseif (($seo['canonical_host_match'] ?? null) === false) {
            $issues[] = 'canonical ведёт на ' . (string)($seo['canonical'] ?? 'другой хост');
        }
        if ((int)($seo['images_without_alt'] ?? 0) > 0) {
            $issues[] = 'изображений без alt: ' . (int)$seo['images_without_alt'];
        }
        $ok = $issues === [];
        $value = $ok
            ? 'title, description, canonical, один h1, alt у изображений'
            : implode(', ', $issues);
        $finding = $ok ? null : [
            'title' => 'SEO-разметка главной неполная',
            'object' => (string)($facts['url'] ?? ''),
            'evidence' => 'issues: ' . implode('; ', $issues)
                . '; title="' . mb_substr((string)($seo['title'] ?? ''), 0, 120) . '"',
            'recommendation' => 'Заполнить title и description, указать canonical на основной хост, оставить один h1 и alt у значимых изображений: это база индексации и сниппета в поиске.',
            'recheck' => 'Просмотр исходного кода главной или Lighthouse SEO',
        ];
        $add($checks, 'http.seo', 'SEO-теги и разметка главной в порядке', $value, $ok, 'warning', $finding);
    }

    // --- Sitemap по HTTP ---
    $sitemap = is_array($facts['sitemap'] ?? null) ? $facts['sitemap'] : [];
    if (empty($sitemap['attempted'])) {
        $reason = 'запрос /sitemap.xml не выполнялся';
        $add(
            $checks,
            'http.sitemap',
            'Sitemap доступен по HTTP',
            'нет данных: ' . $reason,
            false,
            'info',
            null,
            'no_data',
            $reason
        );
    } elseif ((int)($sitemap['status'] ?? 0) === 0) {
        $reason = 'sitemap не ответил: ' . (string)($sitemap['error'] ?? 'нет соединения');
        $add(
            $checks,
            'http.sitemap',
            'Sitemap доступен по HTTP',
            'нет данных: ' . $reason,
            false,
            'info',
            null,
            'no_data',
            $reason
        );
    } else {
        $sitemapStatus = (int)($sitemap['status'] ?? 0);
        $sitemapUrls = (int)($sitemap['urls'] ?? 0);
        $isIndex = !empty($sitemap['is_index']);
        $ok = $sitemapStatus === 200 && ($sitemapUrls > 0 || $isIndex);
        $value = 'код ' . $sitemapStatus
            . ($sitemapStatus === 200
                ? ($isIndex ? ', индекс sitemap' : ', URL: ' . $sitemapUrls)
                : '');
        $finding = $ok ? null : [
            'title' => 'Sitemap недоступен по HTTP',
            'object' => (string)($sitemap['url'] ?? '/sitemap.xml'),
            'evidence' => 'код ' . $sitemapStatus . ', URL в карте: ' . $sitemapUrls
                . ', Content-Type: ' . ((string)($sitemap['content_type'] ?? '') !== '' ? (string)$sitemap['content_type'] : 'нет'),
            'recommendation' => 'Отдавать /sitemap.xml по HTTP с кодом 200 и XML-содержимым (или индексом sitemap), указать его в robots.txt и отправить в вебмастера.',
            'recheck' => 'curl -sI ' . (string)($sitemap['url'] ?? 'https://example.com/sitemap.xml'),
        ];
        $add($checks, 'http.sitemap', 'Sitemap доступен по HTTP', $value, $ok, 'warning', $finding);
    }

    return $checks;
}

/**
 * Проверки внешнего слоя → карточки находок того же формата, что в отчёте.
 *
 * Используется отдельным запуском (--findings=): без отчёта видно, что именно
 * скрипт нашёл. Зависимость на make-report.php подключается только здесь.
 *
 * @param array<string,mixed> $facts
 * @return array{checks:array<int,array<string,mixed>>,findings:array<int,array<string,mixed>>}
 */
function elv_external_findings(array $facts): array
{
    if (!class_exists('ElvReportBuilder')) {
        require_once __DIR__ . '/make-report.php';
    }
    $builder = new ElvReportBuilder();
    foreach (elv_external_checks($facts) as $check) {
        $builder->check(
            (string)$check['id'],
            (string)$check['group'],
            (string)$check['label'],
            $check['value'],
            (bool)$check['ok'],
            (string)$check['severity'],
            is_array($check['finding'] ?? null) ? $check['finding'] : null,
            (string)($check['status'] ?? ''),
            (string)($check['reason'] ?? '')
        );
    }

    return ['checks' => $builder->checks, 'findings' => $builder->findings];
}

/** Справка по аргументам. */
function elv_external_usage(): void
{
    fwrite(STDOUT, <<<TXT
Внешний контур сайта на 1С-Битрикс: TLS, заголовки, служебные пути, TTFB.

  php check-external.php --url=https://example.com/ [--out=/tmp/external.json]
                        [--findings=/tmp/external-findings.json]
                        [--timeout=10] [--samples=3] [--insecure]

  --url=        адрес сайта (http:// или https://), обязателен
  --out=        файл с фактами (elv-bitrix-external/1); без него — stdout
  --findings=   файл с проверками и находками в формате отчёта
  --timeout=    таймаут одного запроса в секундах (по умолчанию 10)
  --samples=    сколько раз замерять TTFB, 1–5 (по умолчанию 3)
  --insecure    не проверять TLS-сертификат (только для стендов с самоподписанным
                сертификатом; в facts.json ставится insecure=true)

Только чтение: GET-запросы без авторизации, тела ответов не сохраняются.
Файл data/external.json рядом со снимком make-report.php подхватывает сам.

TXT);
}

/**
 * CLI-вход standalone-скрипта.
 *
 * @param list<string> $argv
 */
function elv_external_cli(array $argv): int
{
    $url = null;
    $out = null;
    $findingsOut = null;
    $timeout = 10;
    $samples = 3;
    $insecure = false;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_external_usage();
            return 0;
        }
        if ($arg === '--insecure') {
            $insecure = true;
            continue;
        }
        if (str_starts_with($arg, '--url=')) {
            $url = substr($arg, strlen('--url='));
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $out = substr($arg, strlen('--out='));
            continue;
        }
        if (str_starts_with($arg, '--findings=')) {
            $findingsOut = substr($arg, strlen('--findings='));
            continue;
        }
        if (str_starts_with($arg, '--timeout=')) {
            $timeout = (int)substr($arg, strlen('--timeout='));
            continue;
        }
        if (str_starts_with($arg, '--samples=')) {
            $samples = (int)substr($arg, strlen('--samples='));
            continue;
        }
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . " (см. --help)\n");
        return 2;
    }
    if ($url === null || $url === '') {
        fwrite(STDERR, "Не указан --url=https://example.com/ (см. --help)\n");
        return 2;
    }
    try {
        $facts = elv_external_collect($url, ['timeout' => $timeout, 'samples' => $samples, 'insecure' => $insecure]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
        return 1;
    }
    $json = json_encode(
        $facts,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        fwrite(STDERR, 'Ошибка: не удалось закодировать JSON: ' . json_last_error_msg() . "\n");
        return 1;
    }
    $json .= "\n";
    if ($out !== null) {
        $dir = dirname($out);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            fwrite(STDERR, 'Ошибка: не удалось создать каталог ' . $dir . "\n");
            return 1;
        }
        if (file_put_contents($out, $json) === false) {
            fwrite(STDERR, 'Ошибка: не удалось записать ' . $out . "\n");
            return 1;
        }
        fwrite(STDOUT, 'Факты: ' . $out . "\n");
    } else {
        fwrite(STDOUT, $json);
    }

    if ($findingsOut !== null) {
        try {
            $result = elv_external_findings($facts);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
            return 1;
        }
        $payload = [
            'format' => 'elv-bitrix-external-findings/1',
            'generated_at' => gmdate('c'),
            'url' => $facts['url'] ?? $url,
            'checks' => $result['checks'],
            'findings' => $result['findings'],
        ];
        $encoded = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($encoded === false || file_put_contents($findingsOut, $encoded . "\n") === false) {
            fwrite(STDERR, 'Ошибка: не удалось записать ' . $findingsOut . "\n");
            return 1;
        }
        fwrite(STDOUT, 'Находки: ' . $findingsOut . ' (проверок ' . count($result['checks'])
            . ', находок ' . count($result['findings']) . ")\n");
    }

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_external_cli($argv ?? []));
}
