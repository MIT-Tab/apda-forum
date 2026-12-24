import importlib.machinery
import importlib.util
from pathlib import Path
import subprocess
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[4]
loader = importlib.machinery.SourceFileLoader(
    "ci_watch", str(ROOT / ".agents/skills/forum-task/scripts/ci-watch"))
spec = importlib.util.spec_from_loader(loader.name, loader)
watch = importlib.util.module_from_spec(spec)
loader.exec_module(watch)


class WorkflowTests(unittest.TestCase):
    def test_pr_screenshots_stay_local(self):
        subprocess.run(
            ['git', 'check-ignore', '-q', '--no-index', '.pr-screenshots/desktop.png'],
            cwd=ROOT, check=True,
        )
        # The retired workflow saved captures in per-branch folders under docs/img.
        paths = subprocess.check_output(
            ['git', 'ls-files', '--', '.pr-screenshots/', 'docs/pr-images/', 'docs/img/*/*.png'],
            cwd=ROOT, text=True,
        )
        for path in paths.splitlines():
            with self.subTest(path=path):
                self.assertTrue(path.startswith('docs/img/'), 'Attach review images to the PR')
                linked = subprocess.run(
                    ['git', 'grep', '--cached', '-qF', '-e', path[len('docs/'):],
                     '--', '*.md', '*.rst', '*.html'],
                    cwd=ROOT,
                )
                self.assertEqual(linked.returncode, 0, 'Link this image in docs or attach it to the PR')

    def test_shell_helpers_parse(self):
        for name in ('start-task', 'shot'):
            subprocess.run(['bash', '-n', str(ROOT / '.agents/skills/forum-task/scripts' / name)], check=True)

    def test_claude_skill_resolves(self):
        self.assertEqual((ROOT / '.claude/skills/forum-task').resolve(), ROOT / '.agents/skills/forum-task')

    def test_ci_states(self):
        self.assertFalse(watch.done({'__typename': 'CheckRun', 'status': 'IN_PROGRESS'}))
        self.assertTrue(watch.done({'__typename': 'CheckRun', 'status': 'COMPLETED'}))
        self.assertTrue(watch.ok({'__typename': 'CheckRun', 'conclusion': 'SUCCESS'}))
        self.assertFalse(watch.ok({'__typename': 'CheckRun', 'conclusion': 'FAILURE'}))

    def test_first_failure_returns_with_checks_still_running(self):
        pending = {"__typename": "CheckRun", "name": "Tests", "status": "IN_PROGRESS"}
        failures = [
            {"__typename": "CheckRun", "name": "Lint", "status": "COMPLETED",
             "conclusion": "FAILURE"},
            {"__typename": "StatusContext", "context": "Lint", "state": "FAILURE"},
        ]
        for failure in failures:
            with self.subTest(failure=failure):
                snapshot = {"headRefOid": "abc", "statusCheckRollup": [pending, failure]}
                with patch.object(watch, "gh_json", side_effect=[snapshot]), \
                        patch.object(watch.time, "sleep") as sleep:
                    sha, checks = watch.wait_for_checks(1, 60, 600)
                sleep.assert_not_called()
                passed, summary = watch.report(1, sha, checks, include_logs=False)
                self.assertFalse(passed)
                self.assertIn("Lint: FAILURE", summary)
                self.assertNotIn("Tests:", summary)

    def test_background_pass_writes_result_without_notifying(self):
        check = {"__typename": "CheckRun", "status": "COMPLETED", "conclusion": "SUCCESS"}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(watch, "STATE", Path(directory)), \
                patch.object(watch, "wait_for_checks", return_value=("abc", [check])), \
                patch.object(watch, "wake") as wake:
            args = SimpleNamespace(pr=1, interval=60, timeout=600, thread="current-chat")
            watch.background(args)
            wake.assert_not_called()
            self.assertIn("CI PASSED", (Path(directory) / "ci-watch-1.result").read_text())

    def test_background_notifies_before_fetching_logs(self):
        check = {"__typename": "CheckRun", "name": "Lint", "status": "COMPLETED",
                 "conclusion": "FAILURE"}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(watch, "STATE", Path(directory)), \
                patch.object(watch, "wait_for_checks", return_value=("abc", [check])), \
                patch.object(watch, "wake") as wake, \
                patch.object(watch, "actions_log_tail") as fetch_logs:
            def fetch_tail(*_args):
                wake.assert_called_once()
                return "failure details"

            fetch_logs.side_effect = fetch_tail
            args = SimpleNamespace(pr=1, interval=60, timeout=600, thread="current-chat")
            watch.background(args)
            fetch_logs.assert_called_once()
            thread, message, _ = wake.call_args.args
            self.assertEqual(thread, "current-chat")
            self.assertIn("Lint: FAILURE", message)
            self.assertIn("failure details", (Path(directory) / "ci-watch-1.log").read_text())
