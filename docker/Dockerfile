ARG PHP_IMAGE
FROM ${PHP_IMAGE}

ARG PHALCON_VERSION
# renovate: datasource=github-tags depName=jbboehr/php-psr extractVersion=^v(?<version>.+)$
ARG PSR_VERSION=1.2.0
# renovate: datasource=github-releases depName=composer/composer
ARG COMPOSER_VERSION=2.11.3
ARG PHPUNIT_VERSION
# renovate: datasource=packagist depName=phalcon/volt
ARG VOLT_VERSION=1.0.1
# renovate: datasource=github-releases depName=php/pie
ARG PIE_VERSION=1.6.1

COPY install.sh /tmp/install.sh
RUN /tmp/install.sh

COPY run-tests.sh /usr/local/bin/run-tests
USER tester
WORKDIR /app
CMD ["run-tests"]
