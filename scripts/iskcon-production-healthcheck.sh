#!/usr/bin/env bash
set -euo pipefail

script_directory=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
source "$script_directory/iskcon-production-lib.sh"

if [[ $# -lt 1 || $# -gt 2 ]]; then
    printf 'Usage: %s /absolute/path/.env.production [--local]\n' "$0" >&2
    exit 2
fi

env_file=$1
mode=${2:-live}
[[ "$mode" == live || "$mode" == --local ]] || {
    printf 'The optional mode must be --local.\n' >&2
    exit 2
}
production_require_command curl

if [[ "$mode" == --local ]]; then
    crm_url="http://127.0.0.1:$(production_env_value "$env_file" CRM_HTTP_PORT || printf '8080')/healthz.php"
    intake_url="http://127.0.0.1:$(production_env_value "$env_file" INTAKE_HTTP_PORT || printf '8081')/api/v1/health"
    campaign_url="http://127.0.0.1:$(production_env_value "$env_file" CAMPAIGN_HTTP_PORT || printf '8082')/health"
    operations_url="http://127.0.0.1:$(production_env_value "$env_file" OPERATIONS_HTTP_PORT || printf '8083')/health"
else
    crm_url="https://$(production_env_value "$env_file" CRM_DOMAIN)/healthz.php"
    intake_url="https://$(production_env_value "$env_file" INTAKE_DOMAIN)/api/v1/health"
    campaign_url="https://$(production_env_value "$env_file" CAMPAIGN_DOMAIN)/health"
    operations_url="https://$(production_env_value "$env_file" OPERATIONS_DOMAIN)/health"
fi

check_endpoint() {
    local label=$1
    local url=$2
    local response
    response=$(curl --fail --silent --show-error --max-time 10 "$url") || {
        printf '%s health check failed.\n' "$label" >&2
        return 1
    }
    [[ "$response" == *'"status":"ok"'* ]] || {
        printf '%s returned an unhealthy response.\n' "$label" >&2
        return 1
    }
    printf '%s health check passed.\n' "$label"
}

check_endpoint ChurchCRM "$crm_url"
check_endpoint 'Public intake' "$intake_url"
check_endpoint 'Campaign approval' "$campaign_url"
check_endpoint 'Temple Operations' "$operations_url"
