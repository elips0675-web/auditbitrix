<#
.SYNOPSIS
  Внешний аудит сайта: HTTPS/TLS, заголовки безопасности, сжатие, кэш,
  служебные пути, robots/sitemap/llms.txt, smoke-проверка страниц.

.DESCRIPTION
  Read-only проверка «снаружи», без доступа к серверу и без эксплойтов.
  Пишет Markdown- и JSON-отчёт в -OutDir и печатает сводку в консоль.

  Что НЕ проверяет: SQLi/XSS/CSRF, авторизацию, бизнес-логику, исходный код,
  конфиги сервера, содержимое БД. Для этого нужны ZAP/Nikto/nuclei и ручной
  тест — см. Чек-лист-аудита.md.

.PARAMETER BaseUrl
  Адрес сайта, например https://example.com или example.com.

.PARAMETER Paths
  Страницы для smoke-проверки. Можно путь (/about) или полный URL.

.PARAMETER PathsFile
  Текстовый файл со списком страниц: по одной в строке, # — комментарий.

.PARAMETER OutDir
  Куда писать отчёты. По умолчанию .\audit-reports.

.PARAMETER TimeoutSec
  Таймаут одного запроса, секунды. По умолчанию 20.

.PARAMETER SitemapMaxUrls
  Сколько URL из sitemap.xml проверять запросом. По умолчанию 30.

.PARAMETER AllowInvalidCert
  Не проверять сертификат (только для стендов с self-signed).

.PARAMETER FailOnWarn
  Считать предупреждения ошибкой (exit 1).

.PARAMETER NoDns
  Пропустить DNS-проверки.

.EXAMPLE
  .\audit-site.ps1 https://example.com

.EXAMPLE
  .\audit-site.ps1 example.com -Paths '/', '/about', '/contacts' -FailOnWarn

.EXAMPLE
  .\audit-site.ps1 https://staging.example.com -AllowInvalidCert -PathsFile .\smoke-urls.example.txt

.NOTES
  Требуется Windows PowerShell 5.1+ или PowerShell 7+.
  Скрипт только читает ответы сервера. Никаких изменений не вносит.
#>

#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true, Position = 0)]
    [string]$BaseUrl,

    [string[]]$Paths = @('/'),

    [string]$PathsFile,

    [string]$OutDir = (Join-Path (Get-Location) 'audit-reports'),

    [int]$TimeoutSec = 20,

    [int]$SitemapMaxUrls = 30,

    [switch]$AllowInvalidCert,

    [switch]$FailOnWarn,

    [switch]$NoDns
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

# --- TLS для самого скрипта (5.1 по умолчанию может брать старый протокол) ---
try {
    $protocols = [Net.SecurityProtocolType]::Tls12
    if ([Enum]::GetNames([Net.SecurityProtocolType]) -contains 'Tls13') {
        $protocols = $protocols -bor [Net.SecurityProtocolType]'Tls13'
    }
    [Net.ServicePointManager]::SecurityProtocol = $protocols
} catch {
    # Если платформа не знает Tls13 — остаёмся на Tls12.
}

# --- Нормализация адреса ---
if ($BaseUrl -notmatch '^https?://') { $BaseUrl = 'https://' + $BaseUrl }
$BaseUrl = $BaseUrl.TrimEnd('/')
$baseUri = [Uri]$BaseUrl
$hostName = $baseUri.Host
$scheme = $baseUri.Scheme

$script:results = New-Object System.Collections.ArrayList

function Add-Check {
    param(
        [string]$Area,
        [string]$Name,
        [string]$Status,
        [string]$Detail
    )
    [void]$script:results.Add([pscustomobject]@{
        Area   = $Area
        Name   = $Name
        Status = $Status.ToUpperInvariant()
        Detail = $Detail
    })
}

function Get-HeaderValue {
    param($Headers, [string]$Name)
    if ($null -eq $Headers) { return '' }
    foreach ($key in $Headers.Keys) {
        if ($key -ieq $Name) { return [string]$Headers[$key] }
    }
    return ''
}

function Invoke-AuditRequest {
    param(
        [string]$Url,
        [string]$AcceptEncoding = 'identity',
        [hashtable]$ExtraHeaders = @{}
    )

    $result = [ordered]@{
        Url         = $Url
        Status      = 0
        Headers     = @{}
        Content     = ''
        ContentType = ''
        Length      = 0
        Error       = ''
        ElapsedMs   = 0
        Location    = ''
    }

    $sw = [Diagnostics.Stopwatch]::StartNew()
    $resp = $null
    $stream = $null
    $reader = $null

    try {
        $req = [Net.HttpWebRequest]::Create($Url)
        $req.Method = 'GET'
        $req.AllowAutoRedirect = $false
        $req.AutomaticDecompression = [Net.DecompressionMethods]::None
        $req.Timeout = $TimeoutSec * 1000
        $req.ReadWriteTimeout = $TimeoutSec * 1000
        $req.UserAgent = 'Info-Audit/1.0 (read-only)'
        $req.Headers.Add('Accept-Encoding', $AcceptEncoding)

        foreach ($key in $ExtraHeaders.Keys) {
            $req.Headers[$key] = [string]$ExtraHeaders[$key]
        }

        if ($AllowInvalidCert) {
            $req.ServerCertificateValidationCallback = [Net.Security.RemoteCertificateValidationCallback] {
                param($s, $c, $ch, $e) return $true
            }
        }

        try {
            $resp = $req.GetResponse()
        } catch [Net.WebException] {
            if ($null -ne $_.Exception.Response) {
                $resp = $_.Exception.Response
            } else {
                $result.Error = $_.Exception.Message
                $resp = $null
            }
        }

        if ($null -ne $resp) {
            $result.Status = [int]$resp.StatusCode
            $result.ContentType = [string]$resp.ContentType
            $result.Location = [string]$resp.Headers['Location']

            foreach ($key in $resp.Headers.AllKeys) {
                if ($key -ieq 'Set-Cookie') {
                    $values = $resp.Headers.GetValues('Set-Cookie')
                    $result.Headers[$key] = ($values -join ';; ')
                } else {
                    $result.Headers[$key] = [string]$resp.Headers[$key]
                }
            }

            $encoding = Get-HeaderValue $result.Headers 'Content-Encoding'
            $isText = $result.ContentType -match '(?i)(text/|xml|json|javascript)'

            if ($isText -and ($encoding -eq '' -or $encoding -ieq 'identity')) {
                $stream = $resp.GetResponseStream()
                $reader = New-Object IO.StreamReader($stream, [Text.Encoding]::UTF8)
                $result.Content = $reader.ReadToEnd()
                $result.Length = $result.Content.Length
            }
        }
    } catch {
        $result.Error = $_.Exception.Message
    } finally {
        if ($null -ne $reader) { $reader.Dispose() }
        if ($null -ne $stream) { $stream.Dispose() }
        if ($null -ne $resp) { $resp.Dispose() }
        $sw.Stop()
        $result.ElapsedMs = $sw.ElapsedMilliseconds
    }

    return [pscustomobject]$result
}

function Test-TlsCertificate {
    param([string]$HostName)

    $out = [ordered]@{
        Ok       = $false
        Protocol = ''
        Subject  = ''
        Issuer   = ''
        NotAfter = $null
        DaysLeft = 0
        Error    = ''
    }

    $tcp = $null
    $ssl = $null

    try {
        $tcp = New-Object Net.Sockets.TcpClient
        $tcp.Connect($HostName, 443)
        $callback = [Net.Security.RemoteCertificateValidationCallback] { param($s, $c, $ch, $e) return $true }
        $ssl = New-Object Net.Security.SslStream($tcp.GetStream(), $false, $callback)
        $ssl.AuthenticateAsClient($HostName)

        $out.Ok = $true
        $out.Protocol = $ssl.SslProtocol.ToString()

        if ($null -ne $ssl.RemoteCertificate) {
            $cert = New-Object Security.Cryptography.X509Certificates.X509Certificate2($ssl.RemoteCertificate)
            $out.Subject = $cert.Subject
            $out.Issuer = $cert.Issuer
            $out.NotAfter = $cert.NotAfter
            $out.DaysLeft = [int]($cert.NotAfter - (Get-Date)).TotalDays
        }
    } catch {
        $out.Error = $_.Exception.Message
    } finally {
        if ($null -ne $ssl) { $ssl.Dispose() }
        if ($null -ne $tcp) { $tcp.Close() }
    }

    return [pscustomobject]$out
}

function Get-ContentHash {
    param([string]$Text)
    if (-not $Text) { return '' }
    $md5 = [Security.Cryptography.MD5]::Create()
    try {
        return [BitConverter]::ToString($md5.ComputeHash([Text.Encoding]::UTF8.GetBytes($Text)))
    } finally {
        $md5.Dispose()
    }
}

function Resolve-TxtRecords {
    param([string]$Name)
    try {
        $records = Resolve-DnsName -Name $Name -Type TXT -ErrorAction Stop |
            Where-Object { $_.Strings } |
            ForEach-Object { ($_.Strings -join '') }
        return @($records)
    } catch {
        return @()
    }
}

# ============================ 1. DNS ============================
if (-not $NoDns) {
    try {
        $a = Resolve-DnsName -Name $hostName -Type A -ErrorAction Stop | Where-Object { $_.IPAddress }
        if ($a) {
            Add-Check 'DNS' 'A-запись' 'PASS' (($a.IPAddress) -join ', ')
        } else {
            Add-Check 'DNS' 'A-запись' 'FAIL' 'A-запись не найдена'
        }
    } catch {
        Add-Check 'DNS' 'A-запись' 'WARN' $_.Exception.Message
    }

    try {
        $mx = Resolve-DnsName -Name $hostName -Type MX -ErrorAction Stop | Where-Object { $_.NameExchange }
        $mxHosts = @($mx | ForEach-Object { $_.NameExchange } | Where-Object { $_ -and $_ -ne '.' })
        if ($mxHosts.Count -gt 0) {
            Add-Check 'DNS' 'MX' 'PASS' ($mxHosts -join ', ')
        } elseif ($mx) {
            Add-Check 'DNS' 'MX' 'INFO' 'null MX — домен не принимает почту (это допустимо)'
        } else {
            Add-Check 'DNS' 'MX' 'INFO' 'MX не настроен (почта на домене не принимается)'
        }
    } catch {
        Add-Check 'DNS' 'MX' 'INFO' 'MX не найден'
    }

    try {
        $caa = Resolve-DnsName -Name $hostName -Type CAA -ErrorAction Stop
        if ($caa) {
            Add-Check 'DNS' 'CAA' 'PASS' 'CAA настроен: только разрешённые CA могут выпускать сертификат'
        } else {
            Add-Check 'DNS' 'CAA' 'WARN' 'CAA не настроен — любой CA может выпустить сертификат'
        }
    } catch {
        Add-Check 'DNS' 'CAA' 'WARN' 'CAA не найден'
    }

    $txt = Resolve-TxtRecords $hostName
    $spf = @($txt | Where-Object { $_ -match '(?i)^v=spf1' })
    if ($spf.Count -gt 0) {
        Add-Check 'DNS' 'SPF' 'PASS' ($spf -join ' | ')
    } else {
        Add-Check 'DNS' 'SPF' 'WARN' 'SPF-записи нет — с домена можно отправлять поддельные письма'
    }

    $dmarc = Resolve-TxtRecords ('_dmarc.' + $hostName)
    $dmarcPolicy = @($dmarc | Where-Object { $_ -match '(?i)^v=DMARC1' })
    if ($dmarcPolicy.Count -gt 0) {
        $status = if ($dmarcPolicy[0] -match '(?i)p=(none|quarantine|reject)') { 'PASS' } else { 'WARN' }
        Add-Check 'DNS' 'DMARC' $status ($dmarcPolicy -join ' | ')
    } else {
        Add-Check 'DNS' 'DMARC' 'WARN' 'DMARC-записи нет'
    }

    Add-Check 'DNS' 'DNSSEC' 'INFO' 'Проверьте на dnssec-analyzer.verisignlabs.com — автоматически не определяется'
}

# ============================ 2. HTTPS и TLS ============================
$tls = Test-TlsCertificate $hostName
if ($tls.Ok) {
    if ($tls.Protocol -match '(?i)Tls1[23]') {
        Add-Check 'TLS' 'Протокол' 'PASS' $tls.Protocol
    } else {
        Add-Check 'TLS' 'Протокол' 'FAIL' ('Устаревший протокол: ' + $tls.Protocol)
    }

    if ($tls.DaysLeft -lt 7) {
        Add-Check 'TLS' 'Сертификат' 'FAIL' ('Истекает через ' + $tls.DaysLeft + ' дн.: ' + $tls.NotAfter)
    } elseif ($tls.DaysLeft -lt 30) {
        Add-Check 'TLS' 'Сертификат' 'WARN' ('Истекает через ' + $tls.DaysLeft + ' дн.: ' + $tls.NotAfter)
    } else {
        Add-Check 'TLS' 'Сертификат' 'PASS' ('Действителен ' + $tls.DaysLeft + ' дн., до ' + $tls.NotAfter)
    }

    Add-Check 'TLS' 'Издатель' 'INFO' ($tls.Issuer -replace '(?i)CN=', 'CN=')
} else {
    Add-Check 'TLS' 'Соединение' 'FAIL' $tls.Error
}

# ============================ 3. Основная страница ============================
$main = Invoke-AuditRequest -Url ($BaseUrl + '/')
$mainHash = Get-ContentHash $main.Content
if ($main.Status -ge 200 -and $main.Status -lt 400) {
    Add-Check 'Доступность' 'Главная' 'PASS' ('HTTP ' + $main.Status + ', ' + $main.ElapsedMs + ' мс, ' + $main.Length + ' символов')
} elseif ($main.Status -gt 0) {
    Add-Check 'Доступность' 'Главная' 'FAIL' ('HTTP ' + $main.Status)
} else {
    Add-Check 'Доступность' 'Главная' 'FAIL' $main.Error
}

# HTTP → HTTPS
if ($scheme -eq 'https') {
    $httpUrl = 'http://' + $hostName + '/'
    $httpResp = Invoke-AuditRequest -Url $httpUrl
    if ($httpResp.Status -in 301, 302, 307, 308 -and $httpResp.Location -match '(?i)^https://') {
        Add-Check 'Доступность' 'HTTP → HTTPS' 'PASS' ('Редирект на ' + $httpResp.Location)
    } elseif ($httpResp.Status -eq 0) {
        Add-Check 'Доступность' 'HTTP → HTTPS' 'INFO' 'Порт 80 недоступен (это нормально, если так задумано)'
    } else {
        Add-Check 'Доступность' 'HTTP → HTTPS' 'WARN' ('HTTP ' + $httpResp.Status + ' без редиректа на HTTPS')
    }
}

# ============================ 4. Заголовки безопасности ============================
$hsts = Get-HeaderValue $main.Headers 'Strict-Transport-Security'
if ($hsts) {
    $maxAge = 0
    if ($hsts -match '(?i)max-age\s*=\s*(\d+)') { $maxAge = [int]$Matches[1] }
    if ($maxAge -ge 15552000) {
        Add-Check 'Заголовки' 'HSTS' 'PASS' $hsts
    } elseif ($maxAge -gt 0) {
        Add-Check 'Заголовки' 'HSTS' 'WARN' ('max-age мал (' + $maxAge + ' с): ' + $hsts)
    } else {
        Add-Check 'Заголовки' 'HSTS' 'WARN' ('Нет max-age: ' + $hsts)
    }
} else {
    Add-Check 'Заголовки' 'HSTS' 'WARN' 'Strict-Transport-Security отсутствует'
}

$csp = Get-HeaderValue $main.Headers 'Content-Security-Policy'
$cspRo = Get-HeaderValue $main.Headers 'Content-Security-Policy-Report-Only'
if ($csp) {
    Add-Check 'Заголовки' 'CSP' 'PASS' $csp
} elseif ($cspRo) {
    Add-Check 'Заголовки' 'CSP' 'WARN' ('Только Report-Only: ' + $cspRo)
} else {
    Add-Check 'Заголовки' 'CSP' 'WARN' 'Content-Security-Policy отсутствует'
}

$headerChecks = @(
    @{ Header = 'X-Content-Type-Options'; Expect = 'nosniff'; Level = 'WARN' },
    @{ Header = 'X-Frame-Options'; Expect = 'DENY|SAMEORIGIN'; Level = 'WARN' },
    @{ Header = 'Referrer-Policy'; Expect = ''; Level = 'WARN' },
    @{ Header = 'Permissions-Policy'; Expect = ''; Level = 'WARN' },
    @{ Header = 'Cross-Origin-Opener-Policy'; Expect = ''; Level = 'INFO' },
    @{ Header = 'Cross-Origin-Resource-Policy'; Expect = ''; Level = 'INFO' }
)

foreach ($c in $headerChecks) {
    $value = Get-HeaderValue $main.Headers $c.Header
    if ($value) {
        if ($c.Expect -and $value -notmatch ('(?i)' + $c.Expect)) {
            Add-Check 'Заголовки' $c.Header $c.Level ('Есть, но неожиданное значение: ' + $value)
        } else {
            Add-Check 'Заголовки' $c.Header 'PASS' $value
        }
    } else {
        Add-Check 'Заголовки' $c.Header $c.Level 'Отсутствует'
    }
}

# Утечки технологий
foreach ($leak in @('X-Powered-By', 'X-Powered-CMS', 'X-AspNet-Version', 'Server')) {
    $value = Get-HeaderValue $main.Headers $leak
    if ($value) {
        Add-Check 'Заголовки' ('Утечка: ' + $leak) 'WARN' $value
    }
}

$acao = Get-HeaderValue $main.Headers 'Access-Control-Allow-Origin'
if ($acao -eq '*') {
    Add-Check 'Заголовки' 'CORS' 'WARN' 'Access-Control-Allow-Origin: * — проверьте, что это нужно'
}

# Cookie
$setCookie = Get-HeaderValue $main.Headers 'Set-Cookie'
if ($setCookie) {
    $cookieCount = 0
    foreach ($cookie in ($setCookie -split ';; ')) {
        if (-not $cookie.Trim()) { continue }
        $cookieCount++
        $name = ($cookie -split '=')[0].Trim()
        if ($scheme -eq 'https' -and $cookie -notmatch '(?i);\s*Secure') {
            Add-Check 'Cookie' $name 'FAIL' 'Нет флага Secure при HTTPS'
        } else {
            Add-Check 'Cookie' $name 'PASS' 'Secure'
        }
        if ($cookie -notmatch '(?i);\s*HttpOnly') {
            Add-Check 'Cookie' ($name + ' / HttpOnly') 'WARN' 'Нет HttpOnly'
        }
        if ($cookie -notmatch '(?i);\s*SameSite') {
            Add-Check 'Cookie' ($name + ' / SameSite') 'WARN' 'Нет SameSite'
        }
    }
    if ($cookieCount -eq 0) {
        Add-Check 'Cookie' 'Set-Cookie' 'INFO' 'Cookie на главной не выставляются'
    }
} else {
    Add-Check 'Cookie' 'Set-Cookie' 'INFO' 'Cookie на главной не выставляются'
}

# ============================ 5. Сжатие и кэш ============================
$compressed = Invoke-AuditRequest -Url ($BaseUrl + '/') -AcceptEncoding 'br, gzip'
$contentEncoding = Get-HeaderValue $compressed.Headers 'Content-Encoding'
if ($contentEncoding -match '(?i)br') {
    Add-Check 'Сжатие' 'HTML' 'PASS' ('Brotli: ' + $contentEncoding)
} elseif ($contentEncoding -match '(?i)gzip') {
    Add-Check 'Сжатие' 'HTML' 'WARN' 'Только gzip, Brotli не включён'
} elseif ($contentEncoding) {
    Add-Check 'Сжатие' 'HTML' 'WARN' ('Сжатие: ' + $contentEncoding)
} else {
    Add-Check 'Сжатие' 'HTML' 'FAIL' 'HTML отдаётся без сжатия'
}

$cacheControl = Get-HeaderValue $main.Headers 'Cache-Control'
if ($cacheControl) {
    if ($cacheControl -match '(?i)no-store') {
        Add-Check 'Кэш' 'HTML' 'FAIL' ('HTML с no-store — ломает bfcache: ' + $cacheControl)
    } elseif ($cacheControl -match '(?i)no-cache') {
        Add-Check 'Кэш' 'HTML' 'WARN' ('HTML с no-cache: ' + $cacheControl)
    } else {
        Add-Check 'Кэш' 'HTML' 'PASS' $cacheControl
    }
} else {
    Add-Check 'Кэш' 'HTML' 'WARN' 'Cache-Control отсутствует'
}

# Первый статический ресурс из HTML
$staticMatch = [regex]::Match($main.Content, '(?i)(?:src|href)\s*=\s*["'']([^"'']+\.(?:css|js|woff2?|png|jpe?g|webp|svg))')
if ($staticMatch.Success) {
    $staticUrl = $staticMatch.Groups[1].Value
    try {
        $staticUri = New-Object Uri($baseUri, $staticUrl)
        $staticResp = Invoke-AuditRequest -Url $staticUri.AbsoluteUri
        $staticCache = Get-HeaderValue $staticResp.Headers 'Cache-Control'
        if ($staticCache) {
            $maxAgeStatic = 0
            if ($staticCache -match '(?i)max-age\s*=\s*(\d+)') { $maxAgeStatic = [int]$Matches[1] }
            if ($maxAgeStatic -ge 31536000) {
                Add-Check 'Кэш' 'Статика' 'PASS' ($staticUri.AbsolutePath + ': ' + $staticCache)
            } elseif ($maxAgeStatic -ge 2592000) {
                Add-Check 'Кэш' 'Статика' 'WARN' ('max-age ' + $maxAgeStatic + ' с, можно год + immutable: ' + $staticUri.AbsolutePath)
            } else {
                Add-Check 'Кэш' 'Статика' 'WARN' ('Короткий кэш: ' + $staticCache + ' — ' + $staticUri.AbsolutePath)
            }
        } else {
            Add-Check 'Кэш' 'Статика' 'WARN' ('Нет Cache-Control: ' + $staticUri.AbsolutePath)
        }

        $mime = Get-HeaderValue $staticResp.Headers 'Content-Type'
        if ($mime -match '(?i)force-download|octet-stream' -and $staticUri.AbsolutePath -match '(?i)\.(woff2?|css|js)$') {
            Add-Check 'Сжатие' 'MIME статики' 'WARN' ('Неверный Content-Type: ' + $mime + ' — ' + $staticUri.AbsolutePath)
        }
    } catch {
        Add-Check 'Кэш' 'Статика' 'INFO' ('Не удалось проверить ресурс: ' + $staticUrl)
    }
} else {
    Add-Check 'Кэш' 'Статика' 'INFO' 'В HTML не найден CSS/JS/шрифт для проверки кэша'
}

# ============================ 6. Служебные файлы ============================
$robots = Invoke-AuditRequest -Url ($BaseUrl + '/robots.txt')
if ($robots.Status -eq 200) {
    $hasSitemap = $robots.Content -match '(?im)^\s*Sitemap\s*:'
    if ($hasSitemap) {
        Add-Check 'Служебные файлы' 'robots.txt' 'PASS' 'Есть директива Sitemap'
    } else {
        Add-Check 'Служебные файлы' 'robots.txt' 'WARN' 'Нет директивы Sitemap:'
    }
    if ($robots.Content -match '(?im)^\s*Disallow\s*:\s*/bitrix/') {
        Add-Check 'Служебные файлы' 'robots.txt /bitrix/' 'PASS' 'Служебные пути закрыты от индексации'
    }
} else {
    Add-Check 'Служебные файлы' 'robots.txt' 'WARN' ('HTTP ' + $robots.Status)
}

function Format-AuditSample {
    param([object[]]$Items, [int]$Max = 4)
    $arr = @($Items)
    if ($arr.Count -le $Max) { return ($arr -join '; ') }
    return (($arr | Select-Object -First $Max) -join '; ') + '; … всего ' + $arr.Count
}

# --- robots.txt: правила Disallow для сверки с картой ---
$robotsDisallow = @()
if ($robots.Status -eq 200) {
    foreach ($line in ($robots.Content -split "`r?`n")) {
        if ($line -match '^\s*Disallow\s*:\s*(\S+)') {
            $rule = $Matches[1].Trim()
            if ($rule -and $rule -ne '/') { $robotsDisallow += $rule }
        }
    }
}

$sitemap = Invoke-AuditRequest -Url ($BaseUrl + '/sitemap.xml')
if ($sitemap.Status -eq 200) {
    $locUrls = New-Object System.Collections.ArrayList
    foreach ($m in [regex]::Matches($sitemap.Content, '<loc>\s*([^<]+?)\s*</loc>')) {
        $u = [System.Net.WebUtility]::HtmlDecode($m.Groups[1].Value.Trim())
        if ($u) { [void]$locUrls.Add($u) }
    }

    $isSitemapIndex = $sitemap.Content -match '<sitemapindex'
    if ($isSitemapIndex) {
        Add-Check 'Служебные файлы' 'sitemap.xml' 'PASS' ('Карт в индексе: ' + $locUrls.Count)
        $childMaps = @($locUrls | Select-Object -First 10)
        $childOk = 0
        $childFail = @()
        foreach ($child in $childMaps) {
            if ($child -notmatch '^https?://') {
                $childFail += ($child + ' → не абсолютный URL')
                continue
            }
            $cs = Invoke-AuditRequest -Url $child
            if ($cs.Status -eq 200) {
                $childOk++
                foreach ($m in [regex]::Matches($cs.Content, '<loc>\s*([^<]+?)\s*</loc>')) {
                    $u = [System.Net.WebUtility]::HtmlDecode($m.Groups[1].Value.Trim())
                    if ($u) { [void]$locUrls.Add($u) }
                }
            } else {
                $childFail += ($child + ' → HTTP ' + $cs.Status)
            }
        }
        if ($childOk) {
            Add-Check 'Служебные файлы' 'sitemap.xml вложенные' 'INFO' ('Прочитано карт: ' + $childOk)
        }
        if ($childFail.Count) {
            Add-Check 'Служебные файлы' 'sitemap.xml вложенные' 'WARN' (Format-AuditSample $childFail)
        }
        # Первые $locUrls — сами карты; для проверок оставляем только страницы.
        $locUrls = @($locUrls | Where-Object { $childMaps -notcontains $_ })
    } else {
        Add-Check 'Служебные файлы' 'sitemap.xml' 'PASS' ('URL в карте: ' + $locUrls.Count)
    }

    if ($locUrls.Count -eq 0) {
        Add-Check 'Служебные файлы' 'sitemap.xml пусто' 'FAIL' 'В карте нет ни одного URL страницы'
    } else {
        $requireHttps = ($scheme -eq 'https')
        $httpUrls = @()
        $foreignUrls = @()
        $paramUrls = @()
        $serviceUrls = @()
        $disallowHits = @()
        $slashDup = @()
        $exactDup = @()
        $byKey = @{}
        $seenUrl = @{}

        foreach ($u in $locUrls) {
            if ($seenUrl.ContainsKey($u)) { $exactDup += $u } else { $seenUrl[$u] = $true }
            $uriObj = $null
            try { $uriObj = [Uri]$u } catch { $uriObj = $null }
            if ($null -eq $uriObj -or -not $uriObj.IsAbsoluteUri) {
                $foreignUrls += ($u + ' → не абсолютный URL')
                continue
            }
            if ($uriObj.Scheme -ne 'https') { $httpUrls += $u }
            if ($uriObj.Host -ne $hostName -and $uriObj.Host -ne ('www.' + $hostName) -and ('www.' + $uriObj.Host) -ne $hostName) {
                $foreignUrls += ($u + ' → ' + $uriObj.Host)
            }
            if ($uriObj.Query) { $paramUrls += $u }
            if ($uriObj.AbsolutePath -match '^/(admin|bitrix|wp-admin|wp-login|server-status|phpmyadmin|storage|vendor)(/|$)') {
                $serviceUrls += $u
            }
            foreach ($rule in $robotsDisallow) {
                if ($uriObj.AbsolutePath.StartsWith($rule)) {
                    $disallowHits += ($u + ' ← Disallow ' + $rule)
                    break
                }
            }
            $key = $u.TrimEnd('/')
            if ($byKey.ContainsKey($key)) {
                if ($byKey[$key] -ne $u) { $slashDup += ($byKey[$key] + ' / ' + $u) }
            } else {
                $byKey[$key] = $u
            }
        }

        if ($httpUrls.Count) {
            $status = if ($requireHttps) { 'WARN' } else { 'INFO' }
            Add-Check 'Служебные файлы' 'sitemap: http' $status (Format-AuditSample $httpUrls)
        }
        if ($foreignUrls.Count) {
            Add-Check 'Служебные файлы' 'sitemap: чужой домен' 'WARN' (Format-AuditSample $foreignUrls)
        }
        if ($slashDup.Count) {
            Add-Check 'Служебные файлы' 'sitemap: дубли со слэшем' 'WARN' (Format-AuditSample $slashDup)
        }
        if ($exactDup.Count) {
            Add-Check 'Служебные файлы' 'sitemap: повторы URL' 'WARN' (Format-AuditSample $exactDup)
        }
        if ($paramUrls.Count) {
            Add-Check 'Служебные файлы' 'sitemap: параметры' 'WARN' (Format-AuditSample $paramUrls)
        }
        if ($serviceUrls.Count) {
            Add-Check 'Служебные файлы' 'sitemap: служебные пути' 'FAIL' (Format-AuditSample $serviceUrls)
        }
        if ($disallowHits.Count) {
            Add-Check 'Служебные файлы' 'sitemap ∩ robots Disallow' 'FAIL' (Format-AuditSample $disallowHits)
        }

        $sample = @($locUrls | Select-Object -Unique -First $SitemapMaxUrls)
        $statusBad = @()
        $statusWarn = @()
        foreach ($u in $sample) {
            $r = Invoke-AuditRequest -Url $u
            if ($r.Status -eq 0) {
                $statusBad += ($u + ' → ' + $r.Error)
            } elseif ($r.Status -ge 500) {
                $statusBad += ($u + ' → HTTP ' + $r.Status)
            } elseif ($r.Status -ge 300 -and $r.Status -lt 400) {
                $statusWarn += ($u + ' → HTTP ' + $r.Status + ' (в карте нужен конечный адрес)')
            } elseif ($r.Status -ge 400) {
                $statusWarn += ($u + ' → HTTP ' + $r.Status)
            }
        }
        $checked = 'Проверено уникальных URL: ' + $sample.Count + ' из ' + $locUrls.Count + '. '
        if ($statusBad.Count) {
            Add-Check 'Служебные файлы' 'sitemap: статусы URL' 'FAIL' ($checked + (Format-AuditSample $statusBad))
        }
        if ($statusWarn.Count) {
            Add-Check 'Служебные файлы' 'sitemap: статусы URL' 'WARN' ($checked + (Format-AuditSample $statusWarn))
        }
        if (-not $statusBad.Count -and -not $statusWarn.Count) {
            Add-Check 'Служебные файлы' 'sitemap: статусы URL' 'PASS' ($checked + 'все отвечают 2xx')
        }
    }
} else {
    Add-Check 'Служебные файлы' 'sitemap.xml' 'WARN' ('HTTP ' + $sitemap.Status)
}

$llms = Invoke-AuditRequest -Url ($BaseUrl + '/llms.txt')
if ($llms.Status -eq 200) {
    $hasLink = $llms.Content -match '\]\(https?://'
    $status = if ($hasLink -and $llms.Content.Length -gt 50) { 'PASS' } else { 'WARN' }
    Add-Check 'Служебные файлы' 'llms.txt' $status ('HTTP 200, ' + $llms.Content.Length + ' символов')
} else {
    Add-Check 'Служебные файлы' 'llms.txt' 'INFO' ('HTTP ' + $llms.Status + ' — файл не обязателен, но полезен для Agentic Browsing')
}

# Открытые служебные пути
$exposed = @(
    '/.env',
    '/.git/config',
    '/adminer.php',
    '/bitrix/.settings.php',
    '/bitrix/php_interface/',
    '/bitrix/backup/',
    '/bitrix/admin/',
    '/upload/',
    '/server-status',
    '/storage/logs/laravel.log',
    '/wp-config.php.bak',
    '/backup.zip',
    '/phpinfo.php'
)

foreach ($path in $exposed) {
    $r = Invoke-AuditRequest -Url ($BaseUrl + $path)
    if ($r.Status -eq 200) {
        $bodyHash = Get-ContentHash $r.Content
        if ($mainHash -and $bodyHash -eq $mainHash) {
            Add-Check 'Доступ' $path 'WARN' 'HTTP 200, но тело совпадает с главной — вероятен SPA-fallback, а не утечка'
        } else {
            Add-Check 'Доступ' $path 'FAIL' 'HTTP 200 — файл или каталог доступен извне'
        }
    } elseif ($r.Status -in 401, 403, 404) {
        Add-Check 'Доступ' $path 'PASS' ('HTTP ' + $r.Status)
    } elseif ($r.Status -ge 300 -and $r.Status -lt 400) {
        $loc = [string]$r.Location
        if ($loc.Length -gt 120) { $loc = $loc.Substring(0, 120) + '…' }
        Add-Check 'Доступ' $path 'WARN' ('HTTP ' + $r.Status + ' → ' + $loc)
    } elseif ($r.Status -eq 0) {
        Add-Check 'Доступ' $path 'INFO' $r.Error
    } else {
        Add-Check 'Доступ' $path 'INFO' ('HTTP ' + $r.Status)
    }
}

# ============================ 7. Smoke-проверка страниц ============================
$allPaths = New-Object System.Collections.ArrayList
foreach ($p in $Paths) { if ($p) { [void]$allPaths.Add($p) } }

if ($PathsFile -and (Test-Path -LiteralPath $PathsFile)) {
    Get-Content -LiteralPath $PathsFile -Encoding UTF8 | ForEach-Object {
        $line = $_.Trim()
        if ($line -and -not $line.StartsWith('#')) { [void]$allPaths.Add($line) }
    }
}

$seen = @{}
foreach ($p in $allPaths) {
    $url = if ($p -match '^https?://') { $p } else { $BaseUrl + '/' + $p.TrimStart('/') }
    if ($seen.ContainsKey($url)) { continue }
    $seen[$url] = $true

    $r = Invoke-AuditRequest -Url $url
    if ($r.Status -ge 200 -and $r.Status -lt 400) {
        Add-Check 'Smoke' $url 'PASS' ('HTTP ' + $r.Status + ', ' + $r.ElapsedMs + ' мс')
    } elseif ($r.Status -ge 500) {
        Add-Check 'Smoke' $url 'FAIL' ('HTTP ' + $r.Status)
    } elseif ($r.Status -ge 400) {
        Add-Check 'Smoke' $url 'WARN' ('HTTP ' + $r.Status)
    } else {
        Add-Check 'Smoke' $url 'FAIL' $r.Error
    }
}

# ============================ 8. Отчёт ============================
if (-not (Test-Path -LiteralPath $OutDir)) {
    New-Item -ItemType Directory -Path $OutDir -Force | Out-Null
}

$stamp = Get-Date -Format 'yyyy-MM-dd_HH-mm'
$safeHost = $hostName -replace '[^\w\.-]', '_'
$mdPath = Join-Path $OutDir ('audit-' + $safeHost + '-' + $stamp + '.md')
$jsonPath = Join-Path $OutDir ('audit-' + $safeHost + '-' + $stamp + '.json')

$counts = @{}
foreach ($status in @('PASS', 'WARN', 'FAIL', 'INFO')) {
    $counts[$status] = @($script:results | Where-Object { $_.Status -eq $status }).Count
}

function Format-MdCell {
    param([string]$Text)
    if ($null -eq $Text) { return '' }
    return ($Text -replace '\|', '\|' -replace '\r?\n', '<br>')
}

$sb = New-Object Text.StringBuilder
[void]$sb.AppendLine('# Аудит ' + $hostName + ' — ' + (Get-Date -Format 'yyyy-MM-dd HH:mm'))
[void]$sb.AppendLine('')
[void]$sb.AppendLine('> Инструмент: `audit-site.ps1` (read-only). Проверяет только внешние ответы.')
[void]$sb.AppendLine('> Не заменяет пентест, проверку авторизации и анализ исходного кода.')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('## Сводка')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('| PASS | WARN | FAIL | INFO |')
[void]$sb.AppendLine('|---:|---:|---:|---:|')
[void]$sb.AppendLine('| ' + $counts['PASS'] + ' | ' + $counts['WARN'] + ' | ' + $counts['FAIL'] + ' | ' + $counts['INFO'] + ' |')
[void]$sb.AppendLine('')

$areas = $script:results | Select-Object -ExpandProperty Area -Unique
foreach ($area in $areas) {
    [void]$sb.AppendLine('## ' + $area)
    [void]$sb.AppendLine('')
    [void]$sb.AppendLine('| Проверка | Статус | Детали |')
    [void]$sb.AppendLine('|---|---|---|')
    foreach ($c in ($script:results | Where-Object { $_.Area -eq $area })) {
        [void]$sb.AppendLine('| ' + (Format-MdCell $c.Name) + ' | ' + $c.Status + ' | ' + (Format-MdCell $c.Detail) + ' |')
    }
    [void]$sb.AppendLine('')
}

[void]$sb.AppendLine('## Как читать отчёт')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('- **FAIL** — критично: открытый служебный путь, истёкший сертификат, 5xx, отсутствие сжатия.')
[void]$sb.AppendLine('- **WARN** — риск или неполная настройка: нет HSTS/CSP, короткий кэш, gzip вместо Brotli.')
[void]$sb.AppendLine('- **INFO** — к сведению: MX, DNSSEC, llms.txt, отсутствие cookie на главной.')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('Следующий шаг — `..\Чек-лист-аудита.md`: ручные проверки, сканеры и пороги.')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('## Параметры запуска')
[void]$sb.AppendLine('')
[void]$sb.AppendLine('```text')
[void]$sb.AppendLine('BaseUrl: ' + $BaseUrl)
[void]$sb.AppendLine('Paths:   ' + ($Paths -join ', '))
[void]$sb.AppendLine('Дата:    ' + (Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz'))
[void]$sb.AppendLine('```')

$md = $sb.ToString()
[IO.File]::WriteAllText($mdPath, $md, (New-Object Text.UTF8Encoding($false)))
[IO.File]::WriteAllText($jsonPath, ($script:results | ConvertTo-Json -Depth 5), (New-Object Text.UTF8Encoding($false)))

# --- Консоль ---
Write-Host ''
Write-Host ('Аудит ' + $BaseUrl) -ForegroundColor Cyan
Write-Host ('PASS ' + $counts['PASS'] + '   WARN ' + $counts['WARN'] + '   FAIL ' + $counts['FAIL'] + '   INFO ' + $counts['INFO'])
Write-Host ''

foreach ($c in $script:results) {
    $color = switch ($c.Status) {
        'PASS' { 'Green' }
        'WARN' { 'Yellow' }
        'FAIL' { 'Red' }
        default { 'DarkGray' }
    }
    Write-Host ('[{0,-4}] {1,-28} {2}' -f $c.Status, $c.Name, $c.Detail) -ForegroundColor $color
}

Write-Host ''
Write-Host ('Отчёт: ' + $mdPath) -ForegroundColor Cyan
Write-Host ('JSON:  ' + $jsonPath) -ForegroundColor Cyan

if ($counts['FAIL'] -gt 0) { exit 1 }
if ($FailOnWarn -and $counts['WARN'] -gt 0) { exit 1 }
exit 0
