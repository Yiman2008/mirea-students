FROM node:24-bookworm-slim AS node
FROM php:8.4-apache-bookworm

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'

WORKDIR /app
ENV PLAYWRIGHT_BROWSERS_PATH=/opt/playwright \
    MIREA_CONFIG_PATH=/app/data/config.json \
    MIREA_PHP_BIN=/usr/local/bin/php \
    HOME=/app/data
COPY package.json ./
RUN apt-get update \
    && apt-get install -y --no-install-recommends libstdc++6 xauth x11vnc novnc websockify \
    && npm install --no-audit --no-fund \
    && npx playwright install --with-deps chromium \
    && rm -rf /var/lib/apt/lists/* /root/.npm
COPY app.php dashboard.php assignment-assistant.php calendar.php competition.php teacher.php teacher-data.php hackathons.php setup-competition.php import.mjs refresh.php config.example.json ./
COPY public/ ./public/
COPY deploy/connect-source.sh deploy/entrypoint.sh deploy/student-browser.mjs ./deploy/
COPY deploy/navigator.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/student.conf /etc/apache2/sites-available/navigator-student.conf
RUN printf 'Listen 127.0.0.1:8082\nServerName localhost\n' > /etc/apache2/ports.conf \
    && a2enmod proxy proxy_http proxy_wstunnel \
    && chmod a+rx /app/deploy/*.sh \
    && install -d -o www-data -g www-data -m 0700 /app/data

ENTRYPOINT ["/app/deploy/entrypoint.sh"]
CMD ["apache2-foreground"]
