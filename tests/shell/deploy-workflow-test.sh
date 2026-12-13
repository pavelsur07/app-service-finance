#!/usr/bin/env bash

# Инварианты скрипта деплоя в .github/workflows/deploy.yml; production не вызывается.
#
# 1. В SSH heredoc удалённый bash читает команды из stdin. Любой
#    `docker compose run|exec` без своего перенаправления stdin выедает остаток
#    скрипта: с 17.10.2026 `run -T ozon-fetcher -migrate` обрывал деплой перед [5/5].
# 2. async_sync обновляется до PHP-FPM, остальные Messenger workers —
#    явным шагом [4/5], до общего «добора» [5/5].
# 3. У scheduler нет SENTRY_DSN: supercronic читает его сам и шлёт в GlitchTip
#    каждый упавший крон одной общей карточкой поверх ошибки самой команды.
#    PHP-командам DSN приходит как CRON_SENTRY_DSN (config/packages/sentry.yaml).

set -euo pipefail

repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
workflow=${DEPLOY_WORKFLOW:-$repo_root/.github/workflows/deploy.yml}
compose=${DEPLOY_COMPOSE:-$repo_root/docker-compose.prod.yml}
failures=0

fail() {
    printf 'FAIL: %s\n' "$*" >&2
    failures=$((failures + 1))
}

# Логические команды внутри ssh-heredoc: продолжения строк через «\» склеены.
heredoc_commands() {
    awk '
        /(ssh .*|cat )<< *'\''EOF'\''/ { inside = 1; next }
        inside && /^[[:space:]]*EOF[[:space:]]*$/ { inside = 0; next }
        inside {
            line = $0
            sub(/^[[:space:]]+/, "", line)
            if (buffer != "") { line = buffer " " line }
            if (line ~ /\\$/) { sub(/\\$/, "", line); buffer = line; next }
            buffer = ""
            printf "%d\t%s\n", NR, line
        }
    ' "$workflow"
}

# Своё перенаправление stdin: «< /dev/null» или «< файл», но не heredoc «<<».
stdin_redirect='(^|[^<])<[[:space:]]*[^<[:space:]]'
checked=0
while IFS=$'\t' read -r line_no command; do
    [[ $command =~ ^# ]] && continue
    [[ $command =~ docker\ compose.*[[:space:]](run|exec)[[:space:]] ]] || continue
    checked=$((checked + 1))
    if ! [[ $command =~ $stdin_redirect ]]; then
        fail "deploy.yml:$line_no: docker compose run/exec в ssh-heredoc без перенаправления stdin: $command"
    fi
done < <(heredoc_commands)

if [[ $checked -eq 0 ]]; then
    fail "не найдено ни одного docker compose run/exec в ssh-heredoc — разбор deploy.yml сломан"
fi

step4_up=$(awk '/\[4\/5\]/ { found = 1; next } found && /docker compose .* up / { print; exit }' "$workflow")
if [[ -z $step4_up ]]; then
    fail "не найдена команда up шага [4/5]"
fi

# Consumer-first is intentional: file import producers must not outrun handlers.
sync_line=$(heredoc_commands | awk -F '\t' '$2 ~ /docker compose .* up .*--wait site-messenger-worker-sync$/  && !found { print $1; found = 1 }')
fpm_line=$(heredoc_commands | awk -F '\t' '$2 ~ /docker compose .* up .*--wait site-php-fpm$/  && !found { print $1; found = 1 }')
if [[ -z $sync_line || -z $fpm_line || $sync_line -ge $fpm_line ]]; then
    fail "async_sync должен явно обновляться с --wait до PHP-FPM"
fi

workers=$(grep -oE '^    site-messenger-worker-[a-z0-9-]+:' "$compose" | tr -d ' :' || true)
if [[ -z $workers ]]; then
    fail "в $compose не найдено ни одного site-messenger-worker-*"
fi
for worker in $workers; do
    [[ $worker == site-messenger-worker-sync ]] && continue
    if ! [[ " $step4_up " =~ [[:space:]]$worker[[:space:]] ]]; then
        fail "воркер $worker не обновляется шагом [4/5]: $step4_up"
    fi
done

fpm_block=$(awk '/^    site-php-fpm:$/ { inside = 1; next } inside && /^    [a-z0-9_-]+:/ { exit } inside { print }' "$compose")
if ! grep -Fqx '            PARTNER_ACCESS_ENABLED: ${PARTNER_ACCESS_ENABLED:-1}' <<<"$fpm_block"; then
    fail "PHP-FPM должен включать кабинет партнёра с возможностью отключения"
fi

for key in HEALTH_CHECK_TOKEN TELEGRAM_WEBHOOK_URL TELEGRAM_WEBHOOK_SECRET; do
    if ! grep -Eq "^[[:space:]]+$key:" <<<"$fpm_block" || [[ $(grep -Ec "^[[:space:]]+$key:" "$compose") != 1 ]]; then
        fail "$key должен передаваться только PHP-FPM"
    fi
done

# Окружение scheduler: строки от «    scheduler:» до следующего сервиса того же отступа.
scheduler_block=$(awk '/^    scheduler:[[:space:]]*$/ { inside = 1; next } inside && /^    [a-z0-9_-]+:[[:space:]]*$/ { exit } inside { print }' "$compose")
if [[ -z $scheduler_block ]]; then
    fail "в $compose не найден сервис scheduler"
else
    if grep -qE '^[[:space:]]+SENTRY_DSN:' <<<"$scheduler_block"; then
        fail "scheduler получает SENTRY_DSN: supercronic начнёт слать в GlitchTip общую карточку упавших кронов"
    fi
    if grep -qE '^[[:space:]]+<<:[[:space:]]*\*php-env' <<<"$scheduler_block"; then
        fail "scheduler наследует x-php-env, а с ним SENTRY_DSN"
    fi
    if ! grep -qE '^[[:space:]]+CRON_SENTRY_DSN:[[:space:]]*\$\{SENTRY_DSN\}' <<<"$scheduler_block"; then
        fail "у scheduler нет CRON_SENTRY_DSN: \${SENTRY_DSN}: cron-команды перестанут писать в GlitchTip"
    fi
fi

if [[ $failures -gt 0 ]]; then
    printf '%d failure(s)\n' "$failures" >&2
    exit 1
fi

printf 'OK: %d команд run/exec в ssh-heredoc, async_sync до FPM; все остальные воркеры в [4/5]: %s; scheduler без SENTRY_DSN\n' "$checked" "$(echo $workers)"
