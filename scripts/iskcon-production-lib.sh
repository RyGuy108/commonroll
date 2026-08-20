#!/usr/bin/env bash

production_env_value() {
    local env_file=$1
    local requested_key=$2
    local line key value
    while IFS= read -r line || [[ -n "$line" ]]; do
        line=${line%$'\r'}
        [[ -z "$line" || "$line" == \#* ]] && continue
        key=${line%%=*}
        if [[ "$key" == "$requested_key" && "$line" == *=* ]]; then
            value=${line#*=}
            if [[ ${#value} -ge 2 ]]; then
                if [[ "${value:0:1}" == '"' && "${value: -1}" == '"' ]] \
                    || [[ "${value:0:1}" == "'" && "${value: -1}" == "'" ]]; then
                    value=${value:1:${#value}-2}
                fi
            fi
            printf '%s' "$value"
            return 0
        fi
    done < "$env_file"
    return 1
}

production_safe_absolute_directory() {
    local path=${1%/}
    [[ "$path" == /* ]] || return 1
    case "$path" in
        ''|'/'|'/etc'|'/home'|'/srv'|'/tmp'|'/var'|'/var/tmp') return 1 ;;
    esac
}

production_require_command() {
    command -v "$1" >/dev/null 2>&1 || {
        printf 'Required command is unavailable: %s\n' "$1" >&2
        return 1
    }
}

production_repo_root() {
    local script_directory
    script_directory=$(cd "$(dirname "${BASH_SOURCE[1]}")" && pwd -P)
    cd "$script_directory/.." && pwd -P
}
