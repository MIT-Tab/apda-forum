#!/usr/bin/env bash
set -euo pipefail
umask 077

revision=${1:-}
checksum=${2:-}
if [[ ! $revision =~ ^[0-9a-f]{40}$ || ! $checksum =~ ^[0-9a-f]{64}$ || $# != 2 ]]; then
    echo 'Usage: forum-prepare-rust REVISION SHA256 < release.tar.gz' >&2
    exit 2
fi

base=/var/lib/forum-rust
install -d -m 0750 -o root -g www-data "$base" "$base/releases"
exec 9>"$base/prepare.lock"
flock 9
incoming=$(mktemp -d "$base/releases/.incoming.XXXXXXXX")
trap 'rm -rf -- "$incoming"' EXIT
cat >"$incoming/release.tar.gz"
printf '%s  %s\n' "$checksum" "$incoming/release.tar.gz" | sha256sum --check --status

target="$base/releases/$revision"
if [[ ! -d "$target" ]]; then
    mkdir "$incoming/payload"
    LC_ALL=C tar -tzf "$incoming/release.tar.gz" --absolute-names --quoting-style=escape > "$incoming/names"
    LC_ALL=C tar -tvzf "$incoming/release.tar.gz" --absolute-names --quoting-style=escape > "$incoming/types"
    while IFS= read -r member; do
        if [[ ! $member =~ ^[A-Za-z0-9_./+@-]+$ || /$member/ =~ /\.{1,2}/ || $member == /* || $member == *//* ]]; then
            echo 'Invalid path in Forum release' >&2
            exit 1
        fi
        case "$member" in
            apda-forum|revision|forum-rust.service) ;;
            *) echo 'Unexpected path in Forum release' >&2; exit 1 ;;
        esac
    done < "$incoming/names"
    if LC_ALL=C grep -q '^[^-d]' "$incoming/types"; then
        echo 'Unexpected member type in Forum release' >&2
        exit 1
    fi
    tar -xzf "$incoming/release.tar.gz" -C "$incoming/payload" --no-same-owner --no-same-permissions
    payload="$incoming/payload"
    test "$(cat "$payload/revision")" = "$revision"
    test -x "$payload/apda-forum"
    # Optional: the release's own systemd unit (deploy/forum-rust.service), which
    # activate-rust-release.sh installs instead of reading a mutable checkout.
    if [[ -e $payload/forum-rust.service ]]; then
        test -f "$payload/forum-rust.service"
        grep -qx 'ExecStart=/var/lib/forum-rust/current/apda-forum serve' "$payload/forum-rust.service"
    fi
    FORUM_RUST_RELEASE_ROOT="$payload" "$payload/apda-forum" verify-release
    chgrp -R www-data "$payload"
    chmod -R g+rX,o-rwx "$payload"
    mv -- "$payload" "$target"
else
    test "$(cat "$target/revision")" = "$revision"
fi

ln -s "releases/$revision" "$incoming/prepared"
mv -Tf -- "$incoming/prepared" "$base/prepared"
printf 'Prepared APDA Forum Rust release %s\n' "$revision"
