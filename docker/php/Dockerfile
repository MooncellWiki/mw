# syntax=docker/dockerfile:1.7
# 基础镜像按 digest 固定：Docker Hub 会给同一个 8.3.38-fpm 标签重新推送带 Debian 更新的版本，
# 不固定的话同一份 Dockerfile 每次构建出来都不一样。升级（包括只为拿 Debian 安全更新）时改这里：
#   docker buildx imagetools inspect php:8.3.38-fpm --format '{{.Manifest.Digest}}'
FROM php:8.3.38-fpm@sha256:93fdae7b5c595073761b0118d9562d5126674e392e04f49d8e63cf514a6f5e00
ENV TZ=Asia/Shanghai

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# 升级时一起改 checksum：curl -fsSL <url> | sha256sum
ADD --checksum=sha256:3f49c71fa66c79b8b2b96bc0ce92885dafd7946f3b5a46f545b390d6f1617e2c \
    https://github.com/mlocati/docker-php-extension-installer/releases/download/2.12.0/install-php-extensions /usr/local/bin/

# PECL 扩展和 Composer 写死版本，不写的话每次构建装的是 PECL 上当时最新的版本。
# 其余扩展随 PHP 源码，版本跟着上面的 FROM 走。
RUN chmod +x /usr/local/bin/install-php-extensions && \
    install-php-extensions \
    apcu-5.1.28 \
    bcmath \
    calendar \
    gd \
    gettext \
    intl \
    mysqli \
    memcached-3.4.0 \
    pcntl \
    pdo_mysql \
    redis-6.3.0 \
    shmop \
    soap \
    sockets \
    sysvsem \
    xmlrpc-1.0.0RC3 \
    xsl \
    zip \
    opcache \
    excimer-1.2.6 \
    @composer-2.10.3

# LuaSandbox 4.1.4 起从 PECL 迁至 PIE（PECL 止步 4.1.3，不再带 package.xml），改从固定版本源码包编译并显式绑定 Lua 5.1。
# 4.2.1 包含 CVE-2026-151324 / T446397（Lua 错误处理 use-after-free）修复。
# 升级时一起改 checksum：curl -fsSL <url> | sha256sum
ADD --checksum=sha256:28e3a054707b900259c98f5f7420175032a45bce6a2a2aeab91350e3d5d0acfe \
    https://codeload.github.com/wikimedia/mediawiki-php-luasandbox/tar.gz/refs/tags/4.2.1 /tmp/luasandbox.tar.gz

RUN apt-get update && \
    apt-get install -y --no-install-recommends liblua5.1-0 liblua5.1-0-dev && \
    mkdir -p /tmp/luasandbox-src && \
    tar -xzf /tmp/luasandbox.tar.gz -C /tmp/luasandbox-src --strip-components=1 && \
    cd /tmp/luasandbox-src && \
    phpize && \
    ./configure --with-luasandbox=lua5.1 && \
    make -j"$(nproc)" && \
    make install && \
    docker-php-ext-enable luasandbox && \
    cd / && \
    rm -rf /tmp/luasandbox.tar.gz /tmp/luasandbox-src && \
    apt-get purge -y --auto-remove liblua5.1-0-dev && \
    rm -rf /var/lib/apt/lists/*

# install-php-extensions 结束时会删掉 apt 的索引，所以这里要重新 update。
# ghostscript 和 fonts-droid-fallback（CJK 字体）原来是作为推荐依赖带进来的，PdfHandler 默认用 gs 渲染 PDF，
# 关掉推荐依赖以后要显式装。
RUN apt-get update && apt-get install -y --no-install-recommends \
        python3 telnet libvips-tools ghostscript fonts-droid-fallback && \
    rm -rf /var/lib/apt/lists/*

# 线上 pod 里的 caddy 容器也用这个镜像（docker-config 的 web.yaml），不再单独构建 caddy 镜像。
# 和 PHP 一样按 digest 固定，升级时改这里：
#   docker buildx imagetools inspect caddy:2.11.7 --format '{{.Manifest.Digest}}'
# 镜像的 STOPSIGNAL 仍是 php:fpm 的 SIGQUIT，caddy 收到它会立即退出；web.yaml 里把它换成了 SIGTERM。
COPY --from=caddy:2.11.7@sha256:685ae3d7c34d9b5f8caeddc5d14051db7bbd88ff1f5a2fa0c16bd8ca328fb7af /usr/bin/caddy /usr/local/bin/caddy
# 换 caddy 或基础镜像后二进制跑不起来的话，构建在这里就失败。
RUN caddy version

# 三站通用的设置。线上 docker-config 把各站自己的 php.ini、php-fpm.conf 挂到 conf.d/php.ini、php-fpm.d/zzz-docker.conf，
# 按文件名排在这两个文件后面加载，同名设置以各站为准。
COPY ./config/php.ini /usr/local/etc/php/conf.d/50-mooncell.ini
COPY ./config/php-fpm.conf /usr/local/etc/php-fpm.d/zz-mooncell.conf
