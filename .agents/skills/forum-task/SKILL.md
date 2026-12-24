---
name: forum-task
description: Implement APDA Forum features, fixes, and maintenance with isolated worktrees, WordPress Playground, regression tests, screenshots, PRs, and quiet CI notifications.
---

# APDA Forum task workflow

Adapted from MIT-Tab/mit-tab's mittab-task and MIT-Tab/black-rod's black-rod-task.
Use this repository copy. Codex discovers `.agents/skills`; Claude uses the relative
symlink in `.claude/skills`. Follow user scope; push and open PRs when authorized.

Resolve `S="$(git rev-parse --show-toplevel)/.agents/skills/forum-task/scripts"`.
Run `"$S/start-task" <kebab-case-slug>`: it fetches origin/master, creates a sibling
worktree on codex/<slug>, and runs npm ci. Keep the starting checkout untouched.
Continue in an existing dedicated task worktree instead of nesting worktrees.
Requires Bash, Git, Node 22+, Python 3, and authenticated gh for PR/CI operations.
No system PHP, Docker, external database, or production credentials are needed.

## Checks and development

Run `npm run lint`, `npm test`, and `npm run test:workflow` before handoff.
Tests boot private WordPress/PHP/SQLite in Playground and run tests/integration.php.
Add focused regressions for behavioral changes. For MySQL-specific schema changes,
also verify against MySQL/MariaDB; Playground's SQLite adapter is not sufficient.

For visible changes run `npm run dev`. It creates a disposable local WordPress
site on 127.0.0.1:9400, mounts this checkout as asgaros-forum, activates the plugin,
and seeds a sample discussion. Login admin / password (local only).
Override the port with FORUM_PORT. Ctrl-C stops it. Each boot has private state;
no .env, production DB, or real APDA posts are loaded. First run needs network.
Capture desktop and mobile with `"$S/shot" URL .pr-screenshots/desktop.png`
and `"$S/shot" --mobile URL .pr-screenshots/mobile.png`. Review both images.
Skip screenshots for changes with no visible UI. Do not introduce public test endpoints.

## PR

Commit the implementation and push with `git push -u origin HEAD`. Describe the
change, validation and limitations in a body file and set `body` to its path.
For visible changes, include the tested commit SHA and attach reviewed fixture
screenshots directly. Omit the attachment flags for non-UI work.
Keep review images out of Git. Reserve `docs/img/` for published documentation.

```bash
gh pr create -R MIT-Tab/apda-forum --base master --head "$(git branch --show-current)" \
  --title "..." --body-file "$body" \
  --attach .pr-screenshots/desktop.png --attach .pr-screenshots/mobile.png
```

For an existing PR, use `gh pr edit NUMBER -R MIT-Tab/apda-forum --attach FILE` for
missing images. Verify the saved PR body, including after an upload error, as
a partial upload can still create the PR. Retry only missing files. For a large
review, put representative views in the body and use `gh pr comment --attach`
for other requested images (50 files per command). If the CLI lacks `--attach`,
use the GitHub web uploader or report the missing evidence.

## CI: detach once and end the turn

After opening or updating the PR, run `python3 "$S/ci-watch" --detach` once and give the user the
handoff with the PR link. Do not manually poll CI or start a second watcher for
the same PR.

The watcher checks GitHub every 60 seconds and reports the first completed failing
check it sees, even while other checks are running. It sends the check names and
links before fetching log tails. Two matching successful snapshots of the current
PR head end the watch quietly. The default timeout is three hours.

With `CODEX_THREAD_ID` and `codex queue`, the watcher alerts the current chat
on failure or if it stops before reaching a result. You can also supply the
current chat explicitly with `--thread`. Without notification support, detach
without a thread and tell the user where the result file will be saved. Use
foreground mode for an explicit terminal check.

When a failure alert arrives, tell the user which check failed right away.
Use the check link or the watcher log to investigate. After a fix, push and
start one new watcher.

Keep verbose output in logs and report failure tails. Do not repeat passing checks
without a relevant change. Never uninstall the plugin to test a fork switch:
uninstall.php deletes forum tables, metadata, and uploaded attachments.
