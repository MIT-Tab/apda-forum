//! Sandboxed tests for `deploy/activate-rust-release.sh` (mirroring `black-rod/rust/tests/deployment.rs`).
#![cfg(unix)]

use std::{
    fs,
    os::unix::fs::{PermissionsExt, symlink},
    path::PathBuf,
    process::{Command, Output},
};

const REVISION: &str = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";

struct Activation {
    sandbox: tempfile::TempDir,
}

impl Activation {
    fn new() -> Self {
        let act = Self {
            sandbox: tempfile::tempdir().unwrap(),
        };
        let release = format!("forum-rust/releases/{REVISION}");
        for dir in [
            "bin",
            "checkout/deploy",
            "etc/systemd/system",
            "forum-rust/prepared",
            &release,
        ] {
            fs::create_dir_all(act.path(dir)).unwrap();
        }
        act.write("forum-rust/prepared/revision", REVISION);
        act.write(&format!("{release}/revision"), REVISION);
        act.write("checkout/deploy/forum-rust.service", "service unit\n");
        symlink("releases/previous", act.path("forum-rust/current")).unwrap();

        act.executable(
            "bin/systemctl",
            r#"#!/bin/bash
set -euo pipefail
printf '%s\n' "$1" >> events
if [[ $1 = restart ]]; then readlink forum-rust/current >> events; fi
if [[ $1 = is-active ]]; then exit "$FIXTURE_HEALTH_EXIT"; fi
"#,
        );

        let script = include_str!("../../deploy/activate-rust-release.sh")
            .replace("/var/lib/forum-rust", "./forum-rust")
            .replace("/opt/apda-forum-rust", "./checkout")
            .replace("/etc/systemd/system/", "./etc/systemd/system/");
        act.write("activate.sh", &script);
        act
    }

    fn path(&self, rel: &str) -> PathBuf {
        self.sandbox.path().join(rel)
    }

    fn write(&self, rel: &str, text: &str) {
        fs::write(self.path(rel), text).unwrap();
    }

    fn executable(&self, rel: &str, text: &str) {
        self.write(rel, text);
        fs::set_permissions(self.path(rel), fs::Permissions::from_mode(0o700)).unwrap();
    }

    fn run(&self, health_exit: &str) -> Output {
        Command::new("bash")
            .current_dir(self.sandbox.path())
            .args(["activate.sh", REVISION])
            .env(
                "PATH",
                format!("{}:/usr/bin:/bin", self.path("bin").display()),
            )
            .env("FIXTURE_HEALTH_EXIT", health_exit)
            .output()
            .unwrap()
    }
}

#[test]
fn activate_switches_symlink_and_rolls_back_on_failed_health_check() {
    let ok = Activation::new();
    let out = ok.run("0");
    assert!(
        out.status.success(),
        "{}",
        String::from_utf8_lossy(&out.stderr)
    );
    assert_eq!(
        fs::read_link(ok.path("forum-rust/current")).unwrap(),
        PathBuf::from(format!("releases/{REVISION}"))
    );

    let fail = Activation::new();
    let out = fail.run("1");
    assert!(!out.status.success());
    assert_eq!(
        fs::read_link(fail.path("forum-rust/current")).unwrap(),
        PathBuf::from("releases/previous")
    );
}
