@echo off
chcp 65001 >nul
cd /d "%~dp0"
title Juegos con Amigos - servidor
set "PORT=8080"
echo.
echo  ===== JUEGOS CON AMIGOS =====
echo.

rem --- Buscar la carpeta TriviaAmigos del Escritorio (solo se usa la primera vez) ---
set "TRIV="
if exist "%USERPROFILE%\Desktop\TriviaAmigos" set "TRIV=%USERPROFILE%\Desktop\TriviaAmigos"
if not defined TRIV if exist "%USERPROFILE%\OneDrive\Desktop\TriviaAmigos" set "TRIV=%USERPROFILE%\OneDrive\Desktop\TriviaAmigos"

if not exist "php\php.exe" if defined TRIV if exist "%TRIV%\php\php.exe" call :copiarphp
if not exist "trivia\index.html" if defined TRIV call :importar

if not exist "php\php.exe" (
  echo Descargando PHP, solo la primera vez. Puede tardar un minuto...
  powershell -NoProfile -ExecutionPolicy Bypass -Command "[Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12; Invoke-WebRequest 'https://windows.php.net/downloads/releases/latest/php-8.3-nts-Win32-vs16-x64-latest.zip' -OutFile 'php.zip'; Expand-Archive 'php.zip' -DestinationPath 'php' -Force; Remove-Item 'php.zip'"
)
if not exist "php\php.exe" (
  echo.
  echo No se encontro PHP. Copia la carpeta "php" de TriviaAmigos aca, al lado de este archivo.
  echo.
  pause
  exit /b 1
)
if not exist "trivia\index.html" echo  [!] No encontre la trivia. Copia el contenido de TriviaAmigos a la carpeta "trivia" de aca.

set "IP="
echo  Direcciones de red de esta PC ^(la primera suele ser la correcta^):
for /f "usebackq tokens=1,2 delims=|" %%a in (`powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0ip.ps1"`) do (
  echo      %%a   [%%b]
  if not defined IP set "IP=%%a"
)
echo.
rem La trivia arma el enlace de la sala con esta direccion + /trivia/
set "TRIVIA_URL="
set "OPEN=http://localhost:%PORT%"
if defined IP (
  set "TRIVIA_URL=http://%IP%:%PORT%"
  set "OPEN=http://%IP%:%PORT%"
)

set "FW=0"
netsh advfirewall firewall show rule name="Juegos con Amigos 8080" >nul 2>&1 && set "FW=1"
netsh advfirewall firewall show rule name="Trivia entre Amigos 8080" >nul 2>&1 && set "FW=1"
if "%FW%"=="0" (
  echo  [!] FALTA PERMITIR EL FIREWALL: sin esto los celulares NO pueden entrar.
  echo      Cerra esta ventana, hace clic derecho en PERMITIR_FIREWALL.bat,
  echo      ejecutalo como administrador y volve a abrir INICIAR_JUEGOS.bat.
  echo.
)
echo  Servidor listo. Deja esta ventana ABIERTA mientras juegan.
echo.
if defined IP (
  echo  ENTRA VOS Y TUS AMIGOS CON:   http://%IP%:%PORT%
  echo  ^(los celulares tienen que estar en el MISMO WiFi que esta PC^)
  echo  Ahi eligen: Trivia, Impostores de Futbol o Adivina la Cancion.
) else (
  echo  No se encontro la IP de red. Conectate al WiFi y volve a abrir este archivo.
  echo  En esta PC abri: http://localhost:%PORT%
)
echo.
echo  Para cerrar el servidor, cerra esta ventana.
echo.
start "" "%OPEN%"
rem openssl: el juego de musica busca las canciones en internet (Deezer) por https
"php\php.exe" -d extension_dir="%~dp0php\ext" -d extension=openssl -S 0.0.0.0:%PORT% router.php
pause
exit /b

:copiarphp
echo Copiando PHP desde TriviaAmigos...
xcopy "%TRIV%\php" "php\" /E /I /Q /Y >nul
exit /b

:importar
if not exist "%TRIV%\index.html" exit /b
echo Copiando la trivia desde TriviaAmigos...
robocopy "%TRIV%" "trivia" /E /XD php data Proyecto-Trivia-Amigos /XF *.bat *.ps1 *.txt >nul
exit /b
