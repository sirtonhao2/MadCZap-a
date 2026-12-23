@echo off
setlocal
if not defined PHP_BIN if exist "%~dp0resources\php\php.exe" (
    set "PHP_API_HOME=%~dp0resources\php"
    set "PHPRC=%~dp0resources\php"
    set "PHP_BIN=%~dp0resources\php\php.exe"
)
if not defined PHP_BIN set "PHP_BIN=php"
"%PHP_BIN%" "%~dp0inciar.php" %*
exit /b %ERRORLEVEL%
