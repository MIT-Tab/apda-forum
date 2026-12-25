#!/usr/bin/env bash
set -euo pipefail

revision=${1:?Expected the prepared release revision}
[[ $revision =~ ^[0-9a-f]{40}$ ]]
base=/var/lib/forum-rust
unit=/etc/systemd/system/forum-rust.service
prepared="$base/releases/$revision"
test "$(cat "$base/prepared/revision")" = "$revision"
test "$(cat "$prepared/revision")" = "$revision"

# The service starts as soon as systemd execs it, but only binds its port after loading
# the configuration and reaching MySQL. Wait for /forum/healthz instead of is-active.
health_url=${FORUM_RUST_HEALTH_URL:-http://127.0.0.1:9093/forum/healthz}
attempts=${FORUM_RUST_HEALTH_ATTEMPTS:-30}
healthy() {
    local i body
    for ((i = 0; i < attempts; i++)); do
        if systemctl is-active --quiet forum-rust.service \
            && body=$(curl --fail --silent --max-time 2 "$health_url" 2>/dev/null) \
            && [[ $body == *'"status":"ok"'* ]]; then
            return 0
        fi
        sleep 1
    done
    return 1
}

# Install the unit shipped in the verified release (never a mutable checkout). Keep the
# current unit so a rollback restores both the binary and its unit.
saved_unit=
if [[ -f $prepared/forum-rust.service ]]; then
    saved_unit=$(mktemp "$base/.unit.XXXXXXXX")
    if [[ -f $unit ]]; then
        cp -- "$unit" "$saved_unit"
    fi
    install -m 0644 "$prepared/forum-rust.service" "$unit"
    systemctl daemon-reload
fi

previous=$(readlink "$base/current" || true)
switch_to() {
    local target=$1
    local update
    update=$(mktemp -d "$base/.activate.XXXXXXXX")
    ln -s "$target" "$update/current"
    mv -Tf -- "$update/current" "$base/current"
    rmdir "$update"
}

switch_to "releases/$revision"
if ! systemctl restart forum-rust.service || ! healthy; then
    if [[ -n $saved_unit ]]; then
        if [[ -s $saved_unit ]]; then
            install -m 0644 "$saved_unit" "$unit"
        fi
        systemctl daemon-reload
    fi
    if [[ -n $previous ]]; then
        switch_to "$previous"
        systemctl restart forum-rust.service || true
        if ! healthy; then
            echo 'The previous APDA Forum Rust release is not healthy either' >&2
        fi
    fi
    if [[ -n $saved_unit ]]; then rm -f -- "$saved_unit"; fi
    echo "APDA Forum Rust release $revision failed its health check; rolled back" >&2
    exit 1
fi
if [[ -n $saved_unit ]]; then rm -f -- "$saved_unit"; fi
printf 'Activated APDA Forum Rust release %s\n' "$revision"
