#!/usr/bin/env bash
set -euo pipefail

script_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
source "$script_directory/iskcon-production-lib.sh"

if [[ $# -ne 1 ]]; then
    printf 'Usage: %s /absolute/path/.env.production\n' "$0" >&2
    exit 2
fi

env_file=$1
[[ -f "$env_file" && -r "$env_file" ]] || {
    printf 'The production environment file is not readable.\n' >&2
    exit 1
}
production_require_command age
production_require_command docker
production_require_command sha256sum
production_require_command tar

repo_root=$(production_repo_root)
compose_file="$repo_root/deploy/production/compose.yaml"
state_directory=$(production_env_value "$env_file" STATE_DIR || true)
backup_directory=$(production_env_value "$env_file" BACKUP_DIR || true)
age_recipient=$(production_env_value "$env_file" BACKUP_AGE_RECIPIENT || true)
retention_days=$(production_env_value "$env_file" BACKUP_RETENTION_DAYS || true)
production_safe_absolute_directory "$state_directory" || {
    printf 'STATE_DIR is unsafe or missing.\n' >&2
    exit 1
}
production_safe_absolute_directory "$backup_directory" || {
    printf 'BACKUP_DIR is unsafe or missing.\n' >&2
    exit 1
}
[[ "$age_recipient" =~ ^age1[0-9a-z]{20,}$ ]] || {
    printf 'BACKUP_AGE_RECIPIENT is invalid.\n' >&2
    exit 1
}
[[ "$retention_days" =~ ^[0-9]+$ ]] || retention_days=35
[[ -d "$state_directory" && -d "$backup_directory" ]] || {
    printf 'Prepare the production state and backup directories first.\n' >&2
    exit 1
}

umask 077
lock_directory="$backup_directory/.backup.lock"
if ! mkdir "$lock_directory" 2>/dev/null; then
    printf 'Another production backup appears to be running.\n' >&2
    exit 1
fi
temporary_directory=$(mktemp -d "$backup_directory/.backup-work.XXXXXX")
paused=false
cleanup() {
    if [[ "$paused" == true ]]; then
        docker compose --env-file "$env_file" -f "$compose_file" unpause crm intake campaigns operations >/dev/null 2>&1 || true
    fi
    rm -rf -- "$temporary_directory"
    rmdir "$lock_directory" 2>/dev/null || true
}
trap cleanup EXIT

docker compose --env-file "$env_file" -f "$compose_file" pause crm intake campaigns operations >/dev/null
paused=true
docker compose --env-file "$env_file" -f "$compose_file" exec -T database sh -c \
    'MYSQL_PWD="$(cat /run/secrets/churchcrm_db_password)" exec mariadb-dump --user="$MARIADB_USER" --single-transaction --quick --routines --events --triggers --hex-blob "$MARIADB_DATABASE"' \
    > "$temporary_directory/churchcrm.sql"
tar -C "$state_directory" -czf "$temporary_directory/private-state.tar.gz" \
    crm/person-images \
    crm/family-images \
    crm/attachments \
    crm/community-plugins \
    intake \
    campaigns \
    communications \
    operations
docker compose --env-file "$env_file" -f "$compose_file" unpause crm intake campaigns operations >/dev/null
paused=false

(
    cd "$temporary_directory"
    sha256sum churchcrm.sql private-state.tar.gz > SHA256SUMS
)
timestamp=$(date -u +%Y%m%dT%H%M%SZ)
revision=$(git -C "$repo_root" rev-parse --verify HEAD 2>/dev/null || printf 'unknown')
{
    printf 'schema=1\n'
    printf 'created_at=%s\n' "$timestamp"
    printf 'source_revision=%s\n' "$revision"
} > "$temporary_directory/manifest.txt"
tar -C "$temporary_directory" -czf "$temporary_directory/bundle.tar.gz" \
    manifest.txt SHA256SUMS churchcrm.sql private-state.tar.gz

final_path="$backup_directory/iskcon-round-rock-crm-$timestamp.tar.gz.age"
age --encrypt --recipient "$age_recipient" \
    --output "$final_path.part" "$temporary_directory/bundle.tar.gz"
mv "$final_path.part" "$final_path"
chmod 0600 "$final_path"

old_count=$(find "$backup_directory" -maxdepth 1 -type f -name 'iskcon-round-rock-crm-*.tar.gz.age' -mtime "+$retention_days" | wc -l | tr -d ' ')
printf 'Encrypted backup created: %s\n' "$final_path"
if [[ "$old_count" != 0 ]]; then
    printf '%s backup(s) exceed the %s-day retention policy; review them before deleting anything.\n' "$old_count" "$retention_days"
fi
