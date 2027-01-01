# Servidor online de Juegos con Amigos (Render, Koyeb, cualquier hosting con Docker)
FROM php:8.3-cli
WORKDIR /app
COPY . /app
# Las salas se guardan como archivos JSON: la carpeta tiene que poder escribirse
RUN mkdir -p trivia/data impostores/salas musica/salas musica/cache && chmod -R 777 trivia/data impostores/salas musica/salas musica/cache
# Varios procesos a la vez para que el polling de muchos celulares no haga cola
ENV PHP_CLI_SERVER_WORKERS=8
# Render pasa el puerto en la variable PORT (por defecto 10000)
ENV PORT=10000
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT} router.php"]
