#!/usr/bin/env bash
set -euo pipefail

script_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
source "$script_directory/iskcon-production-lib.sh"

if [[ $# -ne 2 ]]; then
    printf 'Usage: %s /absolute/path/.env.production /absolute/path/backup.tar.gz.age\n' "$0" >&2
    exit 2
fi

env_file=$1
archive=$2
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
backup_directory=$(production_env_value "$env_file" BACKUP_DIR || true)
secret_directory=$(production_env_value "$env_file" SECRET_DIR || true)
production_safe_absolute_directory "$backup_directory" || {
    printf 'BACKUP_DIR is unsafe or missing.\n' >&2
    exit 1
}
production_safe_absolute_directory "$secret_directory" || {
    printf 'SECRET_DIR is unsafe or missing.\n' >&2
    exit 1
}
[[ -f "$archive" ]] || {
    printf 'The selected encrypted backup does not exist.\n' >&2
    exit 1
}
archive_directory=$(cd "$(dirname "$archive")" && pwd -P)
archive_path="$archive_directory/$(basename "$archive")"
backup_path=$(cd "$backup_directory" && pwd -P)
[[ "$archive_path" == "$backup_path"/* ]] || {
    printf 'The restore rehearsal only accepts archives inside BACKUP_DIR.\n' >&2
    exit 1
}
identity="$secret_directory/backup_age_identity"
[[ -f "$identity" && -r "$identity" ]] || {
    printf 'The backup age identity is unavailable.\n' >&2
    exit 1
}

umask 077
temporary_directory=$(mktemp -d "$backup_directory/.restore-work.XXXXXX")
restore_started=false
cleanup() {
    rm -rf -- "$temporary_directory"
    if [[ "$restore_started" == true ]]; then
        docker compose --env-file "$env_file" -f "$compose_file" --profile restore rm -sf restore-database >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

age --decrypt --identity "$identity" --output "$temporary_directory/bundle.tar.gz" "$archive_path"
while IFS= read -r entry; do
    case "$entry" in
        /*|../*|*/../*|*/..) printf 'Unsafe path in encrypted backup bundle.\n' >&2; exit 1 ;;
    esac
done < <(tar -tzf "$temporary_directory/bundle.tar.gz")
tar -C "$temporary_directory" -xzf "$temporary_directory/bundle.tar.gz"
(
    cd "$temporary_directory"
    sha256sum --check SHA256SUMS
)

while IFS= read -r entry; do
    case "$entry" in
        /*|../*|*/../*|*/..) printf 'Unsafe path in private state archive.\n' >&2; exit 1 ;;
    esac
done < <(tar -tzf "$temporary_directory/private-state.tar.gz")

docker compose --env-file "$env_file" -f "$compose_file" --profile restore up -d restore-database >/dev/null
restore_started=true
ready=false
for _ in $(seq 1 30); do
    if docker compose --env-file "$env_file" -f "$compose_file" --profile restore exec -T restore-database sh -c \
        'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" mariadb-admin --user=root ping --silent' >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 2
done
[[ "$ready" == true ]] || {
    printf 'The isolated restore database did not become ready.\n' >&2
    exit 1
}

docker compose --env-file "$env_file" -f "$compose_file" --profile restore exec -T restore-database sh -c \
    'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" exec mariadb --user=root restore_verify' \
    < "$temporary_directory/churchcrm.sql"
required_table_count=$(docker compose --env-file "$env_file" -f "$compose_file" --profile restore exec -T restore-database sh -c \
    'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" mariadb --batch --skip-column-names --user=root restore_verify -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '\''restore_verify'\'' AND table_name IN ('\''person_per'\'', '\''user_usr'\'', '\''config_cfg'\'');"')
[[ "$required_table_count" == 3 ]] || {
    printf 'The restored database did not contain the expected tables.\n' >&2
    exit 1
}

printf 'Restore rehearsal passed in the isolated restore database; production data was not overwritten.\n'
