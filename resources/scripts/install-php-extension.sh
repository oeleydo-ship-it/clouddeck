#!/usr/bin/env bash
set -Eeuo pipefail
EXTENSION={{EXTENSION}}

retry_on_apt_lock() {
    local attempt=0
    local max_attempts=60
    local err
    err="$(mktemp)"
    while true; do
        if "$@" 2>"$err"; then
            cat "$err" >&2
            rm -f "$err"
            return 0
        fi
        if [ "$attempt" -lt "$max_attempts" ] && grep -qE "Could not get lock|Unable to acquire the dpkg frontend lock|Resource temporarily unavailable" "$err"; then
            echo "apt/dpkg is locked by another process, retrying in 5s (attempt $((attempt + 1))/${max_attempts})..." >&2
            attempt=$((attempt + 1))
            sleep 5
            continue
        fi
        cat "$err" >&2
        rm -f "$err"
        return 1
    done
}

# Installed for every PHP-FPM version actually present on this server, not a hardcoded list,
# so a site on any managed version picks it up without a mismatch.
versions=$(dpkg-query -W -f='${Package}\n' 'php*-fpm' 2>/dev/null | grep -oP '(?<=^php)\d+\.\d+(?=-fpm$)' | sort -u)
if [ -z "$versions" ]; then
    echo "No PHP-FPM versions are installed on this server" >&2
    exit 64
fi

installed_for=""
not_loaded=""
for version in $versions; do
    if retry_on_apt_lock apt-get install -y "php${version}-${EXTENSION}"; then
        installed_for="${installed_for} ${version}"
        # Running FPM workers only see a new extension after a reload. A failed reload used
        # to be ignored, so a site kept running without the extension that was "installed".
        if systemctl is-enabled --quiet "php${version}-fpm" 2>/dev/null || systemctl is-active --quiet "php${version}-fpm"; then
            if ! systemctl reload-or-restart "php${version}-fpm"; then
                echo "PHP ${version}-FPM could not be reloaded:" >&2
                journalctl -u "php${version}-fpm" --no-pager -n 15 2>&1 | tail -n 15 >&2 || true
            fi
        fi
        if ! "php-fpm${version}" -m 2>/dev/null | grep -qix "${EXTENSION}"; then
            not_loaded="${not_loaded} ${version}"
        fi
    fi
done

if [ -z "$installed_for" ]; then
    echo "Unable to install php-${EXTENSION} for any installed PHP version" >&2
    exit 65
fi

if [ -n "$not_loaded" ]; then
    echo "php-${EXTENSION} is installed but PHP-FPM does not load it for version(s):${not_loaded}" >&2
    exit 66
fi

echo "Installed and loaded php-${EXTENSION} for PHP version(s):${installed_for}"
