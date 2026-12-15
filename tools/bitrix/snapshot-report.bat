@echo off
setlocal EnableExtensions
chcp 65001 >nul

rem ============================================================================
rem  Снимок 1С-Битрикс + HTML-отчёт одной кнопкой.
rem
rem  Запуск:
rem    1) перетащить папку сайта (где лежит bitrix\) на этот файл;
rem    2) или запустить двойным щелчком — путь спросят один раз и запомнят;
rem    3) или указать путь: snapshot-report.bat "D:\site".
rem
rem  Результат: tools\bitrix\snapshots\<дата_время>\
rem    report.html                  отчёт для человека
rem    findings.json                те же проверки для машины
rem    bitrix-snapshot.tar.gz       полный снимок
rem    bitrix-snapshot\            распакованная копия снимка
rem
rem  Дополнительные аргументы make-snapshot.php — через переменную:
rem    set SNAPSHOT_ARGS=--skip-db
rem  Не открывать отчёт: set NO_OPEN=1
rem  Не ждать нажатия клавиши: set NO_PAUSE=1
rem ============================================================================

set "HERE=%~dp0"
if defined BITRIX_SNAPSHOT_DIR (
    set "SNAP_DIR=%BITRIX_SNAPSHOT_DIR%"
) else (
    set "SNAP_DIR=%HERE%snapshots"
)
set "CFG=%LOCALAPPDATA%\ElvBitrix\snapshot-docroot.txt"

rem --- 1. Корень сайта: аргумент, переменная, сохранённый путь, текущий каталог.
set "DOCROOT=%~1"
if not defined DOCROOT if defined BITRIX_DOCROOT set "DOCROOT=%BITRIX_DOCROOT%"
if not defined DOCROOT if exist "%CFG%" set /p "DOCROOT="<"%CFG%"
if not defined DOCROOT if exist "%CD%\bitrix\" set "DOCROOT=%CD%"
if not defined DOCROOT (
    echo.
    echo Папка сайта не указана.
    echo Перетащите папку сайта на этот файл или введите путь вручную.
    echo.
    set /p "DOCROOT=Корень сайта, где лежит bitrix: "
)
if not defined DOCROOT goto :no_docroot
set "DOCROOT=%DOCROOT:"=%"
if "%DOCROOT:~-1%"=="\" if not "%DOCROOT:~1,2%"==":\" set "DOCROOT=%DOCROOT:~0,-1%"
if not exist "%DOCROOT%\bitrix\" goto :bad_docroot

if not defined BITRIX_SNAPSHOT_NO_SAVE (
    if not exist "%LOCALAPPDATA%\ElvBitrix" mkdir "%LOCALAPPDATA%\ElvBitrix" >nul 2>&1
    >"%CFG%" echo %DOCROOT% 2>nul
)

rem --- 2. PHP: PATH, рядом с инструментами, Laragon, XAMPP, стандартные каталоги.
set "PHP_EXE="
for /f "delims=" %%P in ('where php.exe 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%P"
if not defined PHP_EXE if exist "%HERE%php\php.exe" set "PHP_EXE=%HERE%php\php.exe"
if not defined PHP_EXE for /d %%D in ("C:\laragon\bin\php\php-8.*") do if not defined PHP_EXE if exist "%%~fD\php.exe" set "PHP_EXE=%%~fD\php.exe"
if not defined PHP_EXE if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
if not defined PHP_EXE if exist "C:\php\php.exe" set "PHP_EXE=C:\php\php.exe"
if not defined PHP_EXE if exist "%ProgramFiles%\PHP\php.exe" set "PHP_EXE=%ProgramFiles%\PHP\php.exe"
if not defined PHP_EXE if exist "%ProgramFiles(x86)%\PHP\php.exe" set "PHP_EXE=%ProgramFiles(x86)%\PHP\php.exe"
if not defined PHP_EXE goto :no_php

"%PHP_EXE%" -r "exit(PHP_VERSION_ID >= 80000 ? 0 : 1);" >nul 2>&1
if errorlevel 1 goto :bad_php

"%PHP_EXE%" -r "exit((extension_loaded('mysqli') && extension_loaded('mbstring') && extension_loaded('json')) ? 0 : 1);" >nul 2>&1
if errorlevel 1 echo Внимание: в PHP CLI нет mysqli/mbstring/json — снимок БД может не собраться.

rem --- 3. Папка запуска: <tools>\snapshots\<дата_время>.
set "STAMP="
for /f "usebackq delims=" %%I in (`powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HH-mm-ss"`) do set "STAMP=%%I"
if not defined STAMP set "STAMP=%RANDOM%"
set "RUN=%SNAP_DIR%\%STAMP%"
mkdir "%RUN%" >nul 2>&1
if not exist "%RUN%" goto :no_out

echo.
echo Сайт:   %DOCROOT%
echo PHP:    %PHP_EXE%
echo Папка:  %RUN%
echo.

rem --- 4. Снимок. make-snapshot.php сам вызывает make-report.php.
"%PHP_EXE%" "%HERE%make-snapshot.php" --docroot="%DOCROOT%" --out="%RUN%\bitrix-snapshot.tar.gz" %SNAPSHOT_ARGS%
if errorlevel 1 goto :snapshot_failed

rem --- 5. Распаковка: отчёт и снимок рядом, без ручного tar.
where tar >nul 2>&1
if errorlevel 1 (
    "%PHP_EXE%" -r "$p=new PharData($argv[1]); $p->extractTo($argv[2]);" "%RUN%\bitrix-snapshot.tar.gz" "%RUN%"
) else (
    tar -xzf "%RUN%\bitrix-snapshot.tar.gz" -C "%RUN%"
)
if errorlevel 1 goto :extract_failed

rem --- 6. Если отчёт отключён (--no-report в SNAPSHOT_ARGS), собрать отдельно.
if not exist "%RUN%\bitrix-snapshot\report.html" (
    echo Отчёт не найден в снимке — собираю отдельно...
    "%PHP_EXE%" "%HERE%make-report.php" --snapshot="%RUN%\bitrix-snapshot"
    if errorlevel 1 goto :report_failed
)

if not exist "%RUN%\bitrix-snapshot\report.html" goto :no_report
copy /Y "%RUN%\bitrix-snapshot\report.html" "%RUN%\report.html" >nul
if exist "%RUN%\bitrix-snapshot\data\findings.json" copy /Y "%RUN%\bitrix-snapshot\data\findings.json" "%RUN%\findings.json" >nul

echo.
echo Готово.
echo Отчёт:  %RUN%\report.html
if exist "%RUN%\findings.json" echo JSON:   %RUN%\findings.json
echo Снимок: %RUN%\bitrix-snapshot.tar.gz
echo Папка:  %RUN%
if /I not "%NO_OPEN%"=="1" start "" "%RUN%\report.html"
if /I not "%NO_PAUSE%"=="1" pause
exit /b 0

:no_docroot
echo.
echo Ошибка: не указан корень сайта.
goto :fail

:bad_docroot
echo.
echo Ошибка: в "%DOCROOT%" нет папки bitrix\.
echo Укажите каталог, в котором лежит bitrix\ (обычно это корень сайта).
goto :fail

:no_php
echo.
echo Ошибка: не найден php.exe.
echo Установите PHP 8.0+ или добавьте его каталог в PATH.
goto :fail

:bad_php
echo.
echo Ошибка: нужен PHP 8.0 или новее.
"%PHP_EXE%" -v
goto :fail

:no_out
echo.
echo Ошибка: не удалось создать папку для снимка: %RUN%
echo Проверьте права на запись или задайте BITRIX_SNAPSHOT_DIR.
goto :fail

:snapshot_failed
echo.
echo Ошибка: снимок не собран. Код выхода: %ERRORLEVEL%
echo Частые причины: нет доступа к БД, неверный --docroot, секреты в коде (--no-secret-check).
goto :fail

:extract_failed
echo.
echo Ошибка: не удалось распаковать архив снимка.
echo Архив остался здесь: %RUN%\bitrix-snapshot.tar.gz
goto :fail

:report_failed
echo.
echo Ошибка: отчёт не собран.
goto :fail

:no_report
echo.
echo Ошибка: в снимке нет report.html.
goto :fail

:fail
if /I not "%NO_PAUSE%"=="1" pause
exit /b 1
