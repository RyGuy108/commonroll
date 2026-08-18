#!/usr/bin/env bash

set -euo pipefail

missing=0

check_command() {
    local command_name="$1"
    local install_hint="$2"

    if command -v "$command_name" >/dev/null 2>&1; then
        printf 'OK      %s\n' "$command_name"
    else
        printf 'MISSING %s — %s\n' "$command_name" "$install_hint"
        missing=1
    fi
}

printf 'ISKCON Round Rock Phase 1 environment check\n\n'

check_command git 'install the Apple command-line tools'
check_command docker 'install and start a supported Docker provider'
check_command ddev 'install DDEV after the Docker provider is available'

if command -v docker >/dev/null 2>&1; then
    if docker info >/dev/null 2>&1; then
        printf 'OK      Docker engine is running\n'
    else
        printf 'MISSING Docker is installed but its engine is not running — run colima start\n'
        missing=1
    fi
fi

if [[ "$missing" -ne 0 ]]; then
    printf '\nThe environment is not ready. Resolve the missing items above, then rerun this check.\n'
    exit 1
fi

printf '\nEnvironment ready. Start Phase 1 with:\n'
printf '  ddev start\n'
printf '  ddev setup-churchcrm\n'
printf '  ddev launch\n'
