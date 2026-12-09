#!/usr/bin/env bash
# Fboard 数据库备份 / 恢复 / 校验脚本
#
# 子命令:
#   backup                        导出 ${DB_DATABASE} 为 $BACKUP_DIR/fboard-backup-<时间戳>.sql.gz 并生成同名 .sha256
#   restore <备份文件> <目标库名>  先校验 SHA256, 再 gunzip 导入 (须 FBOARD_ALLOW_DESTRUCTIVE=1 且目标库名与 DB_DATABASE 相同)
#   verify <备份文件>             仅 gzip -t + sha256sum -c, 不连数据库
#
# 连接参数从环境变量读取 (缺省值同 rust/.env.example):
#   DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=fboard DB_USERNAME=fboard DB_PASSWORD=change-me
# 可选变量:
#   BACKUP_DIR=./backups BACKUP_RETENTION_DAYS=7 BACKUP_DRY_RUN=1(只打印将来执行的命令, 不真跑)
#
# 两种用法:
#   外部库 (直连): 在宿主机运行本脚本, 通过 DB_HOST/DB_PORT 连 MySQL/MariaDB (正文即此方式); 密码不走命令行 -p, 经 MYSQL_PWD 传递.
#   compose 内库: 把 DB_HOST 设为 compose 服务名后在容器内运行本脚本同样适用; 也可 docker compose exec -T <db服务> mysqldump ... | gzip > 备份文件 在容器内直接导出.

set -euo pipefail
umask 077

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="${DB_DATABASE:-fboard}"
DB_USERNAME="${DB_USERNAME:-fboard}"
DB_PASSWORD="${DB_PASSWORD:-change-me}"
BACKUP_DIR="${BACKUP_DIR:-./backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-7}"
BACKUP_DRY_RUN="${BACKUP_DRY_RUN:-0}"
FBOARD_ALLOW_DESTRUCTIVE="${FBOARD_ALLOW_DESTRUCTIVE:-0}"

usage() {
    cat >&2 <<'EOF'
用法:
  backup.sh backup
  backup.sh restore <备份文件.sql.gz> <目标库名>
  backup.sh verify <备份文件.sql.gz>
环境变量: DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD (缺省同 rust/.env.example)
          BACKUP_DIR=./backups BACKUP_RETENTION_DAYS=7 BACKUP_DRY_RUN=0/1
          恢复另须 FBOARD_ALLOW_DESTRUCTIVE=1
EOF
}

pick_bin() {
    local cand
    for cand in "$@"; do
        if command -v "$cand" >/dev/null 2>&1; then
            printf '%s\n' "$cand"
            return 0
        fi
    done
    return 1
}

# gzip -t + sha256sum -c (不连数据库); 任一失败返回非零
verify_backup() {
    local file="$1" sha_file dir base entry
    if [[ ! -f "$file" ]]; then
        echo "错误: 备份文件不存在: $file" >&2
        return 1
    fi
    sha_file="${file}.sha256"
    if [[ ! -f "$sha_file" ]]; then
        echo "错误: 校验文件不存在: $sha_file" >&2
        return 1
    fi
    gzip -t -- "$file"
    dir="$(dirname -- "$file")"
    base="$(basename -- "$file")"
    entry="$(awk 'NR==1 {print $2}' "$sha_file")"
    entry="${entry#\*}" # sha256sum 二进制模式标记 *
    case "$entry" in
        */*) # 条目带路径: 按记录路径从当前目录校验 (绝对路径同样适用)
            sha256sum -c -- "$sha_file"
            ;;
        *) # 条目仅文件名 (本脚本生成格式): 切到备份目录校验
            (cd -- "$dir" && sha256sum -c -- "${base}.sha256")
            ;;
    esac
}

do_backup() {
    if ! [[ "$BACKUP_RETENTION_DAYS" =~ ^[0-9]+$ ]]; then
        echo "错误: BACKUP_RETENTION_DAYS 必须为非负整数 (当前: $BACKUP_RETENTION_DAYS)" >&2
        exit 1
    fi
    local ts out sha_file dump_bin retain_min
    ts="$(date +%Y%m%d%H%M%S)"
    out="${BACKUP_DIR}/fboard-backup-${ts}.sql.gz"
    sha_file="${out}.sha256"
    retain_min=$((BACKUP_RETENTION_DAYS * 1440))

    if [[ "$BACKUP_DRY_RUN" == "1" ]]; then
        dump_bin="$(pick_bin mysqldump mariadb-dump || printf 'mysqldump')"
        printf '[dry-run] mkdir -p %q\n' "$BACKUP_DIR"
        printf "[dry-run] MYSQL_PWD='***' %q --single-transaction --routines --triggers -h %q -P %q -u %q %q | gzip > %q\n" \
            "$dump_bin" "$DB_HOST" "$DB_PORT" "$DB_USERNAME" "$DB_DATABASE" "$out"
        printf '[dry-run] (cd %q && sha256sum %q > %q)\n' "$BACKUP_DIR" "$(basename -- "$out")" "$(basename -- "$out").sha256"
        printf '[dry-run] find %q -maxdepth 1 -type f \\( -name %q -o -name %q \\) ! -name %q ! -name %q -mmin +%s -delete\n' \
            "$BACKUP_DIR" 'fboard-backup-*.sql.gz' 'fboard-backup-*.sql.gz.sha256' "$(basename -- "$out")" "$(basename -- "$out").sha256" "$retain_min"
        return 0
    fi

    if ! dump_bin="$(pick_bin mysqldump mariadb-dump)"; then
        echo "错误: 未找到 mysqldump 或 mariadb-dump, 请先安装 MySQL/MariaDB 客户端后重试" >&2
        exit 1
    fi

    mkdir -p -- "$BACKUP_DIR"
    if ! MYSQL_PWD="$DB_PASSWORD" "$dump_bin" --single-transaction --routines --triggers \
            -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" "$DB_DATABASE" | gzip > "$out"; then
        echo "错误: 数据库导出失败, 已删除不完整备份: $out" >&2
        rm -f -- "$out"
        exit 1
    fi
    (cd -- "$BACKUP_DIR" && sha256sum -- "$(basename -- "$out")" > "$(basename -- "$out").sha256")

    # 清理超过保留天数的旧备份 (sql.gz 与其 .sha256); 排除本次刚生成的文件:
    # BACKUP_RETENTION_DAYS=0 时 -mmin +0 亦匹配新建文件, 不排除会误删本次备份
    find "$BACKUP_DIR" -maxdepth 1 -type f \
        \( -name 'fboard-backup-*.sql.gz' -o -name 'fboard-backup-*.sql.gz.sha256' \) \
        ! -name "$(basename -- "$out")" ! -name "$(basename -- "$out").sha256" \
        -mmin +"$retain_min" -delete

    echo "备份完成: $out"
    echo "校验文件: $sha_file"
}

do_restore() {
    local file="$1" confirm_db="$2" mysql_bin
    if [[ "$FBOARD_ALLOW_DESTRUCTIVE" != "1" ]]; then
        echo "错误: restore 须设置 FBOARD_ALLOW_DESTRUCTIVE=1 后重试" >&2
        exit 1
    fi
    if [[ "$confirm_db" != "$DB_DATABASE" ]]; then
        echo "错误: 确认库名 '$confirm_db' 与 DB_DATABASE '$DB_DATABASE' 不一致, 已取消恢复" >&2
        exit 1
    fi

    # 先校验, 失败 (set -e / 返回状态) 即终止, 不导入
    verify_backup "$file"

    if [[ "$BACKUP_DRY_RUN" == "1" ]]; then
        mysql_bin="$(pick_bin mysql mariadb || printf 'mysql')"
        printf "[dry-run] gunzip -c %q | MYSQL_PWD='***' %q -h %q -P %q -u %q %q\n" \
            "$file" "$mysql_bin" "$DB_HOST" "$DB_PORT" "$DB_USERNAME" "$DB_DATABASE"
        return 0
    fi

    if ! mysql_bin="$(pick_bin mysql mariadb)"; then
        echo "错误: 未找到 mysql 或 mariadb 客户端, 请先安装 MySQL/MariaDB 客户端后重试" >&2
        exit 1
    fi

    echo "正在恢复 $file 到数据库 $DB_DATABASE ..."
    if ! gunzip -c -- "$file" | MYSQL_PWD="$DB_PASSWORD" "$mysql_bin" \
            -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" "$DB_DATABASE"; then
        echo "错误: 数据库恢复导入失败" >&2
        exit 1
    fi
    echo "恢复完成: $DB_DATABASE"
}

case "${1:-}" in
    backup)
        [[ $# -eq 1 ]] || { usage; exit 2; }
        do_backup
        ;;
    verify)
        [[ $# -eq 2 ]] || { usage; exit 2; }
        verify_backup "$2"
        ;;
    restore)
        [[ $# -eq 3 ]] || { usage; exit 2; }
        do_restore "$2" "$3"
        ;;
    *)
        usage
        exit 2
        ;;
esac
