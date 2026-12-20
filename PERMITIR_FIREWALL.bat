@echo off
net session >nul 2>&1 || (echo Click derecho ^> Ejecutar como administrador & pause & exit /b)
netsh advfirewall firewall add rule name="Juegos con Amigos 8080" dir=in action=allow protocol=TCP localport=8080 profile=private,domain
echo Listo. Ya pueden entrar desde los celulares.
pause
