# ===== Stage 1: 构建封面解码所需的精简 FFmpeg 动态库 =====
# 只保留 H264/H265 解码 + MJPEG 编码，避免拖入系统 ffmpeg 的几十个无关依赖
FROM php:8.4-cli AS ffmpeg-builder

RUN apt-get update && apt-get install -y --no-install-recommends \
        build-essential nasm yasm pkg-config curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /build
# tag 归档顶层目录名含 n 前缀（FFmpeg-n6.1.1），不写死目录名：用 strip-components 直接展开到目标目录
RUN curl -fsSL -o ffmpeg-6.1.1.tar.gz \
        https://github.com/FFmpeg/FFmpeg/archive/refs/tags/n6.1.1.tar.gz \
    && mkdir -p /build/ffmpeg-6.1.1 \
    && tar xzf ffmpeg-6.1.1.tar.gz --strip-components=1 -C /build/ffmpeg-6.1.1

WORKDIR /build/ffmpeg-6.1.1
# --disable-everything 已禁用所有外部库与组件，无需再逐项 --disable-jack/alsa/sdl2 等
# （部分选项名在 6.1.1 不存在，如 --disable-jack）。只保留必要 enable + 两个稳定 disable。
RUN ./configure --enable-shared --disable-static \
      --disable-everything \
      --enable-decoder=h264,hevc \
      --enable-encoder=mjpeg \
      --enable-parser=h264,hevc,mjpeg \
      --enable-protocol=file \
      --disable-programs \
      --disable-doc \
    && make -j"$(nproc)" \
    && mkdir -p /out \
    && cp libavcodec/libavcodec.so.60* /out/ \
    && cp libavutil/libavutil.so.58* /out/

# ===== Stage 2: 运行时镜像 =====
FROM php:8.4-cli

# PHP 扩展：pcntl/posix/shmop 多进程与共享内存必需，ffi 供封面解码，pdo_sqlite 供注册表持久化
RUN apt-get update && apt-get install -y --no-install-recommends \
        libevent-dev libssl-dev libonig-dev libsqlite3-dev libffi-dev \
        git unzip curl ca-certificates procps net-tools iproute2 \
    && docker-php-ext-install -j"$(nproc)" pcntl posix shmop sockets pdo_sqlite ffi \
    && yes '' | pecl install event \
    && (docker-php-ext-enable event || true) \
    && rm -f /usr/local/etc/php/conf.d/*event*.ini \
    && printf 'extension=event.so\n' > /usr/local/etc/php/conf.d/zz-event.ini \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
# 用官方安装脚本获取 composer（走 HTTPS，不额外拉取 composer 镜像，规避 Docker Hub 认证超时）
RUN curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /usr/local/bin/composer \
    && chmod +x /usr/local/bin/composer
COPY composer.json ./
# composer.lock 被 .gitignore 排除，clone 后可能不存在；存在则复用，不存在则让 composer 解析
COPY composer.lock* ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

COPY . .
# 把精简库放到 CoverDecoder::isAvailable() 检查的路径
COPY --from=ffmpeg-builder /out/ /app/vendor/ffmpeg/lib/

ENV LD_LIBRARY_PATH=/app/vendor/ffmpeg/lib \
    MP_RECORD_PATH=/app/record \
    MP_REGISTRY_DB=/app/record/registry.db \
    MP_STDOUT_FILE=/app/runtime/server.log \
    MP_PID_FILE=/app/runtime/workerman.pid

RUN mkdir -p /app/record /app/runtime /app/public/covers

EXPOSE 1935 18081 1936 18080 18090 18099 18082

# 前台运行，容器才能保持存活
CMD ["php", "start.php", "start"]
