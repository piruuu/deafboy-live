FROM debian:trixie-slim

RUN --mount=type=bind,source=.,target=/src \
    apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends apache2 libapache2-mod-php8.4 php8.4-cli php8.4-sqlite3 php8.4-curl php8.4-xml ca-certificates qrencode \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod headers \
    && install -d -o www-data -g www-data -m 0750 /var/lib/deafboy \
    && install -d /opt/deafboy /var/www/html/cancioneskaraoke \
    && rm /var/www/html/index.html \
    && cp /src/docker/apache.conf /etc/apache2/conf-enabled/deafboy.conf \
    && cp /src/.htaccess /src/*.php /src/*.html /src/*.js /src/*.css /src/favicon.svg /var/www/html/ \
    && cp -R /src/app /src/karaoke /var/www/html/ \
    && cp -R /src/tools /opt/deafboy/ \
    && chmod -R a+rX /var/www/html /opt/deafboy/tools \
    && ln -s /var/www/html/app /opt/deafboy/app

EXPOSE 80
CMD ["apache2ctl", "-D", "FOREGROUND"]
