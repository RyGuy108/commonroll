#!/usr/bin/env bash
set -euo pipefail

script_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
source "$script_directory/iskcon-production-lib.sh"

if [[ $# -ne 2 ]]; then
    printf 'Usage: %s /absolute/state/directory /absolute/backup/directory\n' "$0" >&2
    exit 2
fi

state_directory=${1%/}
backup_directory=${2%/}
production_safe_absolute_directory "$state_directory" || {
    printf 'Refusing unsafe state directory: %s\n' "$state_directory" >&2
    exit 1
}
production_safe_absolute_directory "$backup_directory" || {
    printf 'Refusing unsafe backup directory: %s\n' "$backup_directory" >&2
    exit 1
}
if [[ "$state_directory" == "$backup_directory" ]]; then
    printf 'State and backup directories must be different.\n' >&2
    exit 1
fi

umask 077
install -d -m 0700 \
    "$state_directory/crm/person-images" \
    "$state_directory/crm/family-images" \
    "$state_directory/crm/logs" \
    "$state_directory/crm/attachments" \
    "$state_directory/crm/community-plugins" \
    "$state_directory/intake" \
    "$state_directory/campaigns" \
    "$state_directory/communications" \
    "$state_directory/operations" \
    "$backup_directory"

printf 'Private production state and backup directories are ready.\n'
