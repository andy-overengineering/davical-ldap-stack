# DAViCal on FrankenPHP (Caddy + PHP)
FROM dunglas/frankenphp:1-php8.4-trixie

ARG DAVICAL_VERSION=r1.1.13
ARG AWL_VERSION=r0.65

# PHP extensions for DAViCal/AWL
RUN install-php-extensions pgsql pdo_pgsql gettext calendar intl ldap curl

# Runtime tools: psql (role passwords), Perl modules for update-davical-database
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      postgresql-client libdbi-perl libdbd-pg-perl libyaml-perl \
      curl ca-certificates make gettext \
 && rm -rf /var/lib/apt/lists/*

# DAViCal + AWL from the official GitLab releases
RUN set -eux; \
    curl -fsSL "https://gitlab.com/davical-project/awl/-/archive/${AWL_VERSION}/awl-${AWL_VERSION}.tar.gz" \
      | tar -xz -C /usr/share; \
    mv /usr/share/awl-${AWL_VERSION} /usr/share/awl; \
    curl -fsSL "https://gitlab.com/davical-project/davical/-/archive/${DAVICAL_VERSION}/davical-${DAVICAL_VERSION}.tar.gz" \
      | tar -xz -C /usr/share; \
    mv /usr/share/davical-${DAVICAL_VERSION} /usr/share/davical; \
    cd /usr/share/davical && make nodocs; \
    mkdir -p /etc/davical

COPY Caddyfile /etc/frankenphp/Caddyfile
COPY config.php /etc/davical/config.php
COPY php-production.ini $PHP_INI_DIR/conf.d/zz-davical.ini
COPY entrypoint.sh /usr/local/bin/davical-entrypoint
COPY ldap-sync.php /usr/local/share/davical-ldap-sync.php
COPY ldap-sync-loop.sh /usr/local/bin/davical-ldap-sync-loop
RUN chmod +x /usr/local/bin/davical-entrypoint /usr/local/bin/davical-ldap-sync-loop

ENTRYPOINT ["davical-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
