#!/bin/bash

apt-get update
apt-get install --reinstall -y ca-certificates

apt-get install -y --no-install-recommends libonig5 libonig-dev libzip-dev libpq-dev git wget zip libtool unzip
docker-php-ext-install mbstring
docker-php-ext-install zip
docker-php-ext-install pcntl
docker-php-ext-install pdo
docker-php-ext-install pdo_mysql
docker-php-ext-configure pgsql -with-pgsql=/usr/local/pgsql
docker-php-ext-install pdo_pgsql

apt-get install -y --no-install-recommends libssl-dev zlib1g-dev libmemcached-dev
curl -sSLO https://github.com/php/pie/releases/latest/download/pie.phar
php pie.phar install --force xdebug/xdebug
php pie.phar install --force pecl/pcov
php pie.phar install --force igbinary/igbinary:3.2.17RC1
php pie.phar install --force php-memcached/php-memcached
php pie.phar install --force phpredis/phpredis
php pie.phar install --force apcu/apcu
echo "apc.enable_cli=1" >> /usr/local/etc/php/php.ini

# build cmake; the apt-get version is too old for couchbase
wget https://github.com/Kitware/CMake/releases/download/v3.29.3/cmake-3.29.3.tar.gz -P /tmp
tar -xf /tmp/cmake-3.29.3.tar.gz -C /tmp
cd /tmp/cmake-3.29.3
./configure
make
make install
cd /var/www # back to work dir

if [[ `php-config --vernum` -ge 86000 ]]; then
  # PHP>=8.6 image no longer ships with pecl
  # install pear/pecl; the php image blocks debian's php-pear package
  wget https://pear.php.net/install-pear-nozlib.phar -O /tmp/install-pear-nozlib.phar
  php -d memory_limit=-1 /tmp/install-pear-nozlib.phar -d /usr/local/lib/php -b /usr/local/bin
  pecl channel-update pecl.php.net
fi

pecl install -f couchbase-4.5.0
docker-php-ext-enable couchbase

mkdir /tmp/cache # flysystem cache dir

# install dependencies
make install || true
