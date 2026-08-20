#!/usr/bin/env bash
set -euo pipefail

script_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
source "$script_directory/iskcon-production-lib.sh"

if [[ $# -ne 1 ]]; then
    printf 'Usage: %s /absolute/secret/directory\n' "$0" >&2
    exit 2
fi

secret_directory=${1%/}
production_safe_absolute_directory "$secret_directory" || {
    printf 'Refusing unsafe secret directory: %s\n' "$secret_directory" >&2
    exit 1
}
production_require_command age-keygen
production_require_command openssl

umask 077
install -d -m 0700 "$secret_directory"
secret_names=(churchcrm_db_password mysql_root_password intake_hash_key review_sso_key campaign_sso_key operations_sso_key)
for name in "${secret_names[@]}" backup_age_identity; do
    if [[ -e "$secret_directory/$name" ]]; then
        printf 'Refusing to overwrite existing secret: %s\n' "$secret_directory/$name" >&2
        exit 1
    fi
done

for name in "${secret_names[@]}"; do
    openssl rand -hex 32 > "$secret_directory/$name"
    chmod 0600 "$secret_directory/$name"
done
age-keygen -o "$secret_directory/backup_age_identity" >/dev/null
chmod 0600 "$secret_directory/backup_age_identity"

recipient=$(age-keygen -y "$secret_directory/backup_age_identity")
printf 'Production secret files created. Put this public recipient in BACKUP_AGE_RECIPIENT:\n%s\n' "$recipient"
