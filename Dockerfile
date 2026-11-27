FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends poppler-utils \
 && rm -rf /var/lib/apt/lists/* \
 && printf "upload_max_filesize=10M\npost_max_size=12M\n" > /usr/local/etc/php/conf.d/uploads.ini \
 && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
 && a2enconf servername

COPY src/ /var/www/html/
# Les fichiers copiés depuis Windows (scp) arrivent parfois en 700 : on les rend lisibles par Apache
RUN chmod -R a+rX /var/www/html
