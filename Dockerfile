# ─────────────────────────────────────────────────────────────────────────────
# Baseline Chat — Production Dockerfile
# PHP 8.2-FPM (Alpine) + Nginx — no Apache MPM conflicts
# ─────────────────────────────────────────────────────────────────────────────

FROM php:8.2-fpm-alpine

# ── System dependencies ───────────────────────────────────────────────────────
RUN apk add --no-cache \
    nginx git curl libpng-dev oniguruma-dev libxml2-dev \
    libzip-dev zip unzip nodejs npm su-exec mariadb-client

# ── PHP extensions ────────────────────────────────────────────────────────────
RUN docker-php-ext-install pdo pdo_mysql mbstring zip exif pcntl bcmath gd opcache
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/mysql-client.cnf /etc/my.cnf.d/zz-app.cnf

# ── Composer ─────────────────────────────────────────────────────────────────
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# ── Working directory ─────────────────────────────────────────────────────────
WORKDIR /var/www/html

# ── Copy source ───────────────────────────────────────────────────────────────
COPY . .

# ── PHP dependencies (no dev) ─────────────────────────────────────────────────
RUN composer install --no-dev --optimize-autoloader --no-interaction


# ── Frontend assets ───────────────────────────────────────────────────────────
ARG VITE_REVERB_APP_KEY=dospuzb7cemqgsvkdiev
ARG VITE_REVERB_HOST=baselinechat-production.up.railway.app
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https

ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY
ENV VITE_REVERB_HOST=$VITE_REVERB_HOST
ENV VITE_REVERB_PORT=$VITE_REVERB_PORT
ENV VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME

# ── Frontend assets ───────────────────────────────────────────────────────────
RUN npm install && npm run build

# ── Nginx config ──────────────────────────────────────────────────────────────
RUN mkdir -p /run/nginx
COPY docker/nginx.conf /etc/nginx/http.d/default.conf
# One worker for each core of the big shared machine would only cost memory
RUN sed -i 's/^worker_processes .*/worker_processes 2;/' /etc/nginx/nginx.conf && nginx -t

# ── Permissions ───────────────────────────────────────────────────────────────
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html/storage \
    && chmod -R 755 /var/www/html/bootstrap/cache

# ── Port ──────────────────────────────────────────────────────────────────────
EXPOSE 80

# ── Start: migrate → cache → reverb, queue, backup → php-fpm → nginx ───────
CMD ["sh", "docker/start.sh"]
