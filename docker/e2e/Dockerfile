# Local members_api for end-to-end tests (see docker-compose.e2e.yml). Not for production.
FROM php:8.2-apache

RUN docker-php-ext-install mysqli \
    && a2enmod rewrite headers

# The repository is mounted at /var/www/html/api/debug, the clubs next to it
# (Manifest::$path_to_clubs = <repo>/../), like on the production host.
RUN printf '%s\n' \
    '<Directory /var/www/html>' \
    '    AllowOverride All' \
    '    Require all granted' \
    '</Directory>' \
    'PassEnv MEMBERS_API_CLUBS MEMBERS_API_CLUBS_PATH' \
    > /etc/apache2/conf-available/members-api.conf \
    && a2enconf members-api \
    && echo 'display_errors = Off' > /usr/local/etc/php/conf.d/members-api.ini \
    && echo 'log_errors = On' >> /usr/local/etc/php/conf.d/members-api.ini

WORKDIR /var/www/html/api/debug
