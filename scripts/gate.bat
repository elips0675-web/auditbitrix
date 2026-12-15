@echo off
setlocal EnableExtensions
chcp 65001 >nul

rem ============================================================================
rem  Гейт проекта: состав документации, php -l, дымовой тест, отчёт,
rem  сверка зеркала инструментов.
rem
rem  Запуск: scripts\gate.bat [--no-mirror] [--no-report]
rem  Код выхода: 0 — всё прошло, 1 — есть провал, 2 — нет PHP.
rem ============================================================================

set "PHP="
where php >nul 2>nul
if not errorlevel 1 set "PHP=php"

if not defined PHP if exist "C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe" (
    set "PHP=C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"
)

if not defined PHP (
    echo PHP не найден: добавьте php в PATH или укажите путь в scripts\gate.bat.
    exit /b 2
)

"%PHP%" "%~dp0gate.php" %*
set "CODE=%ERRORLEVEL%"
exit /b %CODE%
