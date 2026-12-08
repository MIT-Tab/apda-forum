#!/usr/bin/env bash
set -euo pipefail

revision=${1:?Expected the prepared release revision}
[[ $revision =~ ^[0-9a-f]{40}$ ]]
base=/var/lib/forum-rust
checkout=/opt/apda-forum-rust
prepared="$base/releases/$revision"
test "$(cat "$base/prepared/revision")" = "$revision"
test "$(cat "$prepared/revision")" = "$revision"

if [[ -f "$checkout/deploy/forum-rust.service" ]]; then
    install -m 0644 "$checkout/deploy/forum-rust.service" /etc/systemd/system/forum-rust.service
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
if ! systemctl restart forum-rust.service || ! systemctl is-active --quiet forum-rust.service; then
    if [[ -n $previous ]]; then
        switch_to "$previous"
        systemctl restart forum-rust.service
    fi
    exit 1
fi
printf 'Activated APDA Forum Rust release %s\n' "$revision"
