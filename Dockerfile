FROM php:8.3-cli-alpine AS php
RUN apk add --no-cache libzip-dev && docker-php-ext-install mysqli zip

FROM nginx:alpine-slim AS web
RUN sed -i -e '/default_type/a\' -e '    charset utf-8;' /etc/nginx/nginx.conf
