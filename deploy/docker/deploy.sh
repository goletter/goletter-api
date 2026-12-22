#!/usr/bin/env bash
# -------------------------------------------------------------------
# 零闪断热更新：先 app_b → 等 healthy → nginx reload → 再 app_a → nginx reload
# 用法:
#   bash deploy/docker/deploy.sh
#   bash deploy/docker/deploy.sh --build
# -------------------------------------------------------------------
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# docker → deploy → 仓库根
ROOT_DIR="$(cd "${SCRIPT_DIR}/../.." && pwd)"
COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.yml"
RUNTIME_DIR="${ROOT_DIR}/runtime"
ENV_FILE="${ROOT_DIR}/.env"
DC=(docker compose --env-file "${ENV_FILE}" -f "${COMPOSE_FILE}" --project-directory "${SCRIPT_DIR}")

cd "${SCRIPT_DIR}"

NEED_BUILD=false
UP_ARGS=(--force-recreate)

usage() {
    cat <<'EOF'
用法:
  bash deploy/docker/deploy.sh           热更新（代码 volume 挂载，不重建镜像）
  bash deploy/docker/deploy.sh --build   重建镜像后热更新
EOF
}

log() { printf '%s\n' "$*"; }
die() { printf '错误: %s\n' "$*" >&2; exit 1; }

if [[ "${1:-}" == '-h' || "${1:-}" == '--help' ]]; then
    usage
    exit 0
fi

if [[ "${1:-}" == '--build' ]]; then
    NEED_BUILD=true
    UP_ARGS+=(--renew-anon-volumes)
elif [[ -n "${1:-}" ]]; then
    usage >&2
    die "未知参数: $1"
fi

env_file_get() {
    local key=$1
    local line
    line="$(grep -E "^${key}=" "${ENV_FILE}" | tail -n 1 || true)"
    line="${line#*=}"
    line="${line%$'\r'}"
    if [[ "${line}" =~ ^\".*\"$ ]]; then
        line="${line:1:${#line}-2}"
    elif [[ "${line}" =~ ^\'.*\'$ ]]; then
        line="${line:1:${#line}-2}"
    fi
    printf '%s' "${line}"
}

rewrite_loopback_host() {
    case "$1" in
        ''|localhost|127.0.0.1|::1) printf '%s' 'host.docker.internal' ;;
        *) printf '%s' "$1" ;;
    esac
}

command -v docker >/dev/null 2>&1 || die '未找到 docker'
docker compose version >/dev/null 2>&1 || die '当前 docker 不支持 compose 插件'
[[ -f "${COMPOSE_FILE}" ]] || die "找不到 ${COMPOSE_FILE}"
[[ -f "${SCRIPT_DIR}/nginx.conf" ]] || die "找不到 ${SCRIPT_DIR}/nginx.conf"
[[ -f "${ROOT_DIR}/Dockerfile" ]] || die "仓库根缺少 Dockerfile（ROOT_DIR=${ROOT_DIR}）"
[[ -f "${ENV_FILE}" ]] || die "仓库根缺少 .env（ROOT_DIR=${ROOT_DIR}）"

# 容器访问宿主机 MySQL / Redis / RabbitMQ 时，回环地址要改成 host.docker.internal
export DB_HOST="$(rewrite_loopback_host "$(env_file_get DB_HOST)")"
export REDIS_HOST="$(rewrite_loopback_host "$(env_file_get REDIS_HOST)")"
export AMQP_HOST="$(rewrite_loopback_host "$(env_file_get AMQP_HOST)")"

"${DC[@]}" config -q >/dev/null || die 'docker compose 配置解析失败'

image_stale() {
    local image_created lock_mtime image_mtime
    if ! docker image inspect goletter-app:latest >/dev/null 2>&1; then
        return 0
    fi
    image_created="$(docker image inspect -f '{{.Created}}' goletter-app:latest)"
    image_mtime="$(python3 -c 'import re,sys,datetime; s=re.sub(r"\.(\d{6})\d+", r".\1", sys.argv[1].replace("Z","+00:00")); print(int(datetime.datetime.fromisoformat(s).timestamp()))' "${image_created}")"
    lock_mtime="$(stat -f %m "${ROOT_DIR}/composer.lock" 2>/dev/null || stat -c %Y "${ROOT_DIR}/composer.lock")"
    [[ "${lock_mtime}" -gt "${image_mtime}" ]]
}

if image_stale; then
    if [[ "${NEED_BUILD}" == true ]]; then
        log '镜像缺失或早于 composer.lock，将重新构建'
    else
        die '镜像缺失或早于 composer.lock（容器 vendor 来自镜像）。请执行: bash deploy/docker/deploy.sh --build'
    fi
fi

service_running() {
    local service_name=$1
    local container_id
    container_id="$("${DC[@]}" ps -q --status running "${service_name}" 2>/dev/null || true)"
    [[ -n "${container_id}" ]]
}

wait_for_healthy() {
    local service_name=$1
    local container_id status
    log "等待 ${service_name} 健康检查通过..."

    for _ in $(seq 1 60); do
        container_id="$("${DC[@]}" ps -q "${service_name}" 2>/dev/null || true)"
        if [[ -z "${container_id}" ]]; then
            sleep 2
            continue
        fi

        status="$(docker inspect --format='{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "${container_id}" 2>/dev/null || echo failed)"

        case "${status}" in
            healthy)
                log "${service_name} 已就绪 (healthy)"
                return 0
                ;;
            unhealthy)
                "${DC[@]}" logs --tail=80 "${service_name}" >&2 || true
                die "${service_name} 健康检查失败 (unhealthy)"
                ;;
        esac
        sleep 2
    done

    "${DC[@]}" logs --tail=80 "${service_name}" >&2 || true
    die "${service_name} 启动超时"
}

reload_nginx() {
    local nginx_id
    nginx_id="$("${DC[@]}" ps -q nginx 2>/dev/null || true)"
    if [[ -z "${nginx_id}" ]]; then
        log 'Nginx 尚未运行，跳过 reload'
        return 0
    fi

    "${DC[@]}" exec -T nginx nginx -t
    "${DC[@]}" exec -T nginx nginx -s reload
}

ensure_nginx() {
    "${DC[@]}" up -d nginx
    reload_nginx
}

log '========================================================='
log '开始热更新'
log "ROOT_DIR=${ROOT_DIR}"
log "DB_HOST=${DB_HOST} REDIS_HOST=${REDIS_HOST} AMQP_HOST=${AMQP_HOST}"
log '========================================================='

if [[ "${NEED_BUILD}" == true ]]; then
    log '[1/5] 构建镜像...'
    "${DC[@]}" build app_a

    if [[ -d "${RUNTIME_DIR}" ]]; then
        log '[1.1] 清理宿主机 runtime 缓存...'
        # 只清容器代理缓存目录，保留按节点拆分的 logs
        find "${RUNTIME_DIR}" -mindepth 1 -maxdepth 1 \
            ! -name 'app_a' ! -name 'app_b' \
            -exec rm -rf {} +
    fi
else
    log '[1/5] 跳过构建（代码 volume 挂载）'
fi

# 镜像已在 [1/5] 单独 build（或本步不构建）。关闭 Compose Bake，
# 避免 up 时再跑空构建并刷 WARN "No services to build"。
export COMPOSE_BAKE=false

mkdir -p "${RUNTIME_DIR}/app_a/logs" "${RUNTIME_DIR}/app_b/logs" "${ROOT_DIR}/public"

if service_running app_a && service_running app_b; then
    log '[2/5] 重启备份节点 app_b...'
    "${DC[@]}" up -d --no-deps "${UP_ARGS[@]}" app_b
    wait_for_healthy app_b

    # 先让 Nginx 解析到新的 app_b，再重启 app_a，避免两个后端 IP 同时失效
    log '[2.1] 确保 Nginx 并热重载...'
    ensure_nginx

    log '[3/5] 重启主节点 app_a...'
    "${DC[@]}" up -d --no-deps "${UP_ARGS[@]}" app_a
    wait_for_healthy app_a
else
    log '[2/5] 首次或未完整启动，拉起 app_a / app_b...'
    "${DC[@]}" up -d --no-deps "${UP_ARGS[@]}" app_b app_a
    wait_for_healthy app_b
    wait_for_healthy app_a
    log '[3/5] 节点已就绪'
fi

log '[4/5] 确保 Nginx 并热重载...'
ensure_nginx

if [[ "${NEED_BUILD}" == true ]]; then
    log '[5/5] 回收悬空镜像...'
    docker image prune -f >/dev/null
else
    log '[5/5] 跳过镜像回收'
fi

log '========================================================='
log '热更新完成'
log '========================================================='
