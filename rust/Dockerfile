# syntax=docker/dockerfile:1
# 从仓库根目录构建：
#   docker build -f rust/Dockerfile --build-arg GIT_SHA=<commit> --build-arg VERSION=<tag> -t fboard-rs .
#
# 版本注入：GIT_SHA 写入 ENV FBOARD_GIT_SHA（/version 读取）；GIT_SHA 与 VERSION
# 同时写入 OCI 标签 revision / version（source 标签见 runtime 阶段 LABEL）。
#
# 首次部署建表（二选一）：
#   1. compose 一次性命令先行迁移再启动 serve：
#        docker compose -f rust/docker-compose.example.yml run --rm fboard migrate
#   2. 设置 FBOARD_AUTO_MIGRATE=1：serve 启动时先自动执行迁移（迁移可重复执行，
#      空库可直接建表并启动），省去首次建表命令；不设置（默认关）时 serve 不建表，
#      必须先执行上面的 migrate 命令。
#
# 管理后台 SPA 可选：先构建 Fboard admin 生成 public/assets/admin 再构建本镜像。

FROM docker.io/library/rust:1-bookworm AS builder
ARG GIT_SHA=unknown
ENV FBOARD_GIT_SHA=$GIT_SHA
WORKDIR /app

COPY rust/Cargo.toml rust/Cargo.lock ./rust/
COPY rust/src ./rust/src
COPY rust/migrations ./rust/migrations
COPY resources ./resources

# BuildKit 缓存挂载只加速构建、不落入镜像层：target 挂载在 RUN 结束后即卸载，
# 故须在同一步内把二进制 cp 到挂载目录之外的 /app/fboard 供 runtime COPY。
RUN --mount=type=cache,target=/usr/local/cargo/registry,id=fboard-cargo-registry \
    --mount=type=cache,target=/app/rust/target,id=fboard-rust-target,sharing=locked \
    cargo build --release --locked --manifest-path rust/Cargo.toml \
    && cp rust/target/release/fboard /app/fboard

FROM docker.io/library/debian:bookworm-slim

ARG GIT_SHA=unknown
ARG VERSION=dev

LABEL org.opencontainers.image.version=$VERSION \
      org.opencontainers.image.revision=$GIT_SHA \
      org.opencontainers.image.source="https://github.com/Fearless743/Fboard-rs"

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --create-home --home-dir /app fboard

WORKDIR /app
COPY --from=builder /app/fboard /usr/local/bin/fboard
COPY resources ./resources
COPY public ./public

RUN mkdir -p /app/plugins /app/storage /app/public/assets \
    && chown -R fboard:fboard /app

ENV FBOARD_GIT_SHA=$GIT_SHA
ENV FBOARD_LISTEN=0.0.0.0:7001 \
    FBOARD_ADMIN_DIST=/app/public/assets/admin \
    FBOARD_PLUGIN_DIRS=/app/plugins \
    FBOARD_UPLOAD_DIR=/app/storage

USER fboard
EXPOSE 7001
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1:7001/healthz >/dev/null || exit 1

ENTRYPOINT ["fboard"]
CMD ["serve"]
