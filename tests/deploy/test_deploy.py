import importlib.util
import io
import json
from pathlib import Path
import stat
import tempfile
import unittest
import zipfile

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('deploy_server', ROOT / 'scripts/deploy/server.py')
server = importlib.util.module_from_spec(spec)
spec.loader.exec_module(server)

class CommandTests(unittest.TestCase):
    def test_only_deployment_commands(self):
        sha, digest = 'a' * 40, 'b' * 64
        self.assertEqual(server.parse_command(f'deploy {sha} {digest}'), ['deploy', sha, digest])
        self.assertEqual(server.parse_command('status'), ['status'])
        for command in ('', 'sh', 'scp -t /tmp/x', f'deploy {sha};id {digest}', f'deploy {sha} {digest} extra'):
            with self.subTest(command=command), self.assertRaises(ValueError):
                server.parse_command(command)

class ArchiveTests(unittest.TestCase):
    def archive(self, files):
        buffer = io.BytesIO()
        with zipfile.ZipFile(buffer, 'w') as bundle:
            for name, value in files:
                bundle.writestr(name, value)
        buffer.seek(0)
        return buffer

    def valid_files(self):
        return [
            ('asgaros-forum/asgaros-forum.php', 'Update URI: https://github.com/MIT-Tab/apda-forum'),
            ('asgaros-forum/includes/forum-database.php', 'private $db_version = 65;'),
            ('asgaros-forum/includes/forum-reactions.php', '<?php'),
        ]

    def test_valid_release(self):
        with tempfile.TemporaryDirectory() as folder:
            self.assertEqual(server.extract_plugin(self.archive(self.valid_files()), Path(folder)), 65)
        schema66 = [
            ('asgaros-forum/asgaros-forum.php', 'Update URI: https://github.com/MIT-Tab/apda-forum'),
            ('asgaros-forum/includes/forum-database.php', 'private $db_version = 66;'),
            ('asgaros-forum/includes/forum-reactions.php', '<?php'),
        ]
        with tempfile.TemporaryDirectory() as folder:
            self.assertEqual(server.extract_plugin(self.archive(schema66), Path(folder)), 66)

    def test_unsafe_paths_and_non_runtime_files(self):
        for name in ('../wp-config.php', '/etc/passwd', 'asgaros-forum/../wp-config.php',
                     'asgaros-forum/wp-config.php', 'asgaros-forum/.github/workflows/x.yml', 'asgaros-forum/includes\\escape.php'):
            with self.subTest(name=name), tempfile.TemporaryDirectory() as folder, self.assertRaises(ValueError):
                server.extract_plugin(self.archive([(name, 'bad')]), Path(folder))

    def test_reject_symlink(self):
        entry = zipfile.ZipInfo('asgaros-forum/includes/link.php')
        entry.external_attr = (stat.S_IFLNK | 0o777) << 16
        with tempfile.TemporaryDirectory() as folder, self.assertRaises(ValueError):
            server.extract_plugin(self.archive([(entry, '/etc/passwd')]), Path(folder))

    def test_reject_incomplete_runtime(self):
        with tempfile.TemporaryDirectory() as folder, self.assertRaises(ValueError):
            server.extract_plugin(self.archive(self.valid_files()[:1]), Path(folder))

class PreservationTests(unittest.TestCase):
    def state(self):
        return {'tables': {'wp_forum_posts': {'rows': 54944, 'sha256': 'unchanged'}},
                'options': {'settings': 'unchanged'}, 'schema': 65,
                'reaction_key': ['post_id', 'user_id', 'reaction'], 'prefix': 'wp_', 'multisite': False}

    def test_migration_can_change_schema_but_not_history(self):
        before, after = self.state(), self.state()
        before['schema'] = 64
        before['reaction_key'] = ['post_id', 'user_id']
        server.compare_history(before, after, 65)
        before65, after66 = self.state(), self.state()
        after66['schema'] = 66
        server.compare_history(before65, after66, 66)
        after['tables']['wp_forum_posts']['rows'] -= 1
        with self.assertRaises(RuntimeError): server.compare_history(before, after, 65)

    def test_snapshot_accepts_approved_schemas_and_passes_expected_schema(self):
        deploy = server.Deployment.__new__(server.Deployment)
        deploy.config = {'approved_schema': 66}
        seen_envs = []
        for candidate_schema in (64, 65, 66):
            state = self.state()
            state['schema'] = candidate_schema
            def fake_wp(site, *args, stdout=None, action=None, expected_schema=None):
                seen_envs.append((action, expected_schema))
                stdout.write(('APDA_STATE:' + json.dumps(state) + '\n').encode())
            deploy.wp = fake_wp
            result = deploy.snapshot(Path('/live/wordpress'), 'migrate' if candidate_schema == 66 else 'snapshot')
            self.assertEqual(result['schema'], candidate_schema)
        self.assertIn(('migrate', 66), seen_envs)
        self.assertIn(('snapshot', None), seen_envs)
        bad = self.state()
        bad['schema'] = 67
        deploy.wp = lambda site, *args, stdout=None, action=None, expected_schema=None: stdout.write(('APDA_STATE:' + json.dumps(bad) + '\n').encode())
        with self.assertRaises(RuntimeError):
            deploy.snapshot(Path('/live/wordpress'))

    def test_expected_schema_and_prefix(self):
        for field, value in [('schema', 64), ('prefix', 'other_'), ('multisite', True), ('reaction_key', ['post_id', 'user_id'])]:
            after = self.state()
            after[field] = value
            with self.subTest(field=field), self.assertRaises(RuntimeError):
                server.compare_history(self.state(), after, 65)

class RollbackTests(unittest.TestCase):
    def fixture(self, folder, failure=None):
        from unittest.mock import Mock
        state = Path(folder)
        site = state / 'site'
        plugin = site / 'wp-content/plugins/asgaros-forum'
        plugin.mkdir(parents=True)
        (plugin / 'version.txt').write_text('old')
        candidate = state / 'candidate'
        candidate.mkdir()
        (candidate / 'version.txt').write_text('new')
        before = PreservationTests().state()
        before['schema'] = 64
        before['reaction_key'] = ['post_id', 'user_id']
        after = PreservationTests().state()
        deployment = server.Deployment.__new__(server.Deployment)
        deployment.site, deployment.state, deployment.plugin = site, state, plugin
        deployment.config = {}
        deployment.commit = 'a' * 40
        deployment.release = state / 'backups/release'
        deployment.release.mkdir(parents=True)
        deployment.maintenance = state / 'maintenance'
        deployment.service = Mock()
        deployment.own_stage = Mock()
        deployment.health = Mock()
        deployment.prune_backups = Mock()
        deployment.run = Mock()
        deployment.wp = Mock()
        deployment.dump = lambda path: path.write_text('private database backup')
        def snapshot(path, action='snapshot'):
            if action == 'migrate':
                if failure: raise RuntimeError('simulated migration failure')
                return after
            return after if (deployment.plugin / 'version.txt').read_text() == 'new' else before
        deployment.snapshot = snapshot
        return deployment, candidate

    def test_failed_migration_restores_files_and_database_before_reopening(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as folder, patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = self.fixture(folder, failure='migration')
            with self.assertRaisesRegex(RuntimeError, 'simulated'):
                deploy.deploy(candidate, 65)
            self.assertEqual((deploy.plugin / 'version.txt').read_text(), 'old')
            self.assertFalse(deploy.maintenance.exists())
            self.assertTrue(any(call.args[1:4] == ('db', 'import', '-') for call in deploy.wp.call_args_list))
            self.assertIn((('start', 'apache2'),), [tuple([call.args]) for call in deploy.service.call_args_list])

    def test_recovered_failure_can_retry_the_same_commit(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as folder, patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = self.fixture(folder, failure='migration')
            for attempt in range(2):
                deploy.release = Path(folder) / 'backups' / str(attempt)
                deploy.release.mkdir()
                with self.assertRaisesRegex(RuntimeError, 'simulated migration'):
                    deploy.deploy(candidate, 65)
                self.assertFalse(deploy.plugin.with_name('.asgaros-forum-previous-'+deploy.commit[:12]).exists())
                self.assertFalse(deploy.plugin.with_name('.asgaros-forum-'+deploy.commit[:12]).exists())

    def test_post_commit_metadata_failure_never_restores_an_old_database(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        replace = Path.replace
        def fail_metadata(path, target):
            if path.name == 'current.json.new': raise OSError('simulated metadata failure')
            return replace(path, target)
        with tempfile.TemporaryDirectory() as folder, patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = self.fixture(folder)
            with patch.object(Path, 'replace', fail_metadata), self.assertRaisesRegex(OSError, 'metadata failure'):
                deploy.deploy(candidate, 65)
            self.assertEqual((deploy.plugin / 'version.txt').read_text(), 'new')
            self.assertFalse(deploy.maintenance.exists())
            self.assertFalse(any(call.args[1:4] == ('db', 'import', '-') for call in deploy.wp.call_args_list))

    def test_failed_database_recovery_keeps_maintenance_enabled(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as folder, patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = self.fixture(folder, failure='migration')
            deploy.wp.side_effect = RuntimeError('simulated recovery failure')
            with self.assertRaisesRegex(RuntimeError, 'recovery failure'):
                deploy.deploy(candidate, 65)
            self.assertTrue(deploy.maintenance.exists())
            self.assertNotIn(('start', 'apache2'), [call.args for call in deploy.service.call_args_list])

    def test_success_keeps_new_files_and_reopens_only_after_verification(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as folder, patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = self.fixture(folder)
            record = deploy.deploy(candidate, 65)
            self.assertEqual(record['schema'], 65)
            self.assertEqual((deploy.plugin / 'version.txt').read_text(), 'new')
            self.assertFalse(deploy.maintenance.exists())
            self.assertTrue((deploy.release / 'database.sql').exists())

class UploadTests(unittest.TestCase):
    def test_upload_changes_are_detected_without_following_symlinks(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder) / 'uploads'
            root.mkdir()
            file = root / 'historic.pdf'
            file.write_bytes(b'original attachment')
            original = server.uploads_hash(root)
            file.write_bytes(b'changed attachment')
            self.assertNotEqual(original, server.uploads_hash(root))
            file.write_bytes(b'original attachment')
            self.assertEqual(original, server.uploads_hash(root))
            (root / 'link').symlink_to('/not/a/real/secret')
            self.assertIsInstance(server.uploads_hash(root), str)

    def test_missing_uploads(self):
        with tempfile.TemporaryDirectory() as folder:
            self.assertIsNone(server.uploads_hash(Path(folder) / 'missing'))

class ProcessIsolationTests(unittest.TestCase):
    def test_rehearsal_php_uses_a_separate_user_and_network_namespace(self):
        from unittest.mock import Mock
        deploy = server.Deployment.__new__(server.Deployment)
        deploy.stage_wp = Path('/private/staging')
        deploy.run = Mock()
        deploy.wp(deploy.stage_wp, 'eval', 'echo 1;')
        command = deploy.run.call_args.args[0]
        self.assertEqual(command[:5], ['unshare', '--net', 'runuser', '-u', 'apda-forum-stage'])
        self.assertIn('sendmail_path=/bin/true', command)
        self.assertIn('--skip-plugins', command)

    def test_production_php_never_runs_as_root(self):
        from unittest.mock import Mock
        deploy = server.Deployment.__new__(server.Deployment)
        deploy.stage_wp = Path('/private/staging')
        deploy.run = Mock()
        deploy.wp(Path('/live/wordpress'), 'eval', 'echo 1;')
        command = deploy.run.call_args.args[0]
        self.assertEqual(command[:3], ['runuser', '-u', 'www-data'])

class VersionTests(unittest.TestCase):
    def test_fork_suffix_does_not_bypass_newer_upstream_guard(self):
        self.assertEqual(server.upstream_version('3.5.0-apda.1'), (3, 5, 0))
        self.assertGreater(server.upstream_version('3.5.1'), server.upstream_version('3.5.0-apda.1'))
        with self.assertRaises(RuntimeError): server.upstream_version('unknown')

class BackupEncodingTests(unittest.TestCase):
    def test_backup_explicitly_preserves_four_byte_unicode(self):
        from unittest.mock import Mock
        with tempfile.TemporaryDirectory() as folder:
            deploy = server.Deployment.__new__(server.Deployment)
            deploy.site = Path('/live/wordpress')
            def fake_wp(site, *args, stdout=None):
                self.assertIn('--default-character-set=utf8mb4', args)
                self.assertIn('--lock-tables=true', args)
                stdout.write(('😀 historic text\n' * 100).encode())
            deploy.wp = fake_wp
            path = Path(folder) / 'database.sql'
            deploy.dump(path)
            self.assertIn('😀', path.read_text())

    def test_import_explicitly_preserves_four_byte_unicode(self):
        from unittest.mock import Mock
        deploy = server.Deployment.__new__(server.Deployment)
        deploy.stage_wp = Path('/private/staging')
        deploy.run = Mock()
        deploy.wp(Path('/live/wordpress'), 'db', 'import', '-')
        self.assertIn('--default-character-set=utf8mb4', deploy.run.call_args.args[0])


class FastBootAssetTests(unittest.TestCase):
    def test_option_b_server_tuning_artifacts_exist_and_have_valid_shell_syntax(self):
        import subprocess
        fast_boot = ROOT / 'scripts/deploy/forum-fast-boot.php'
        apache_conf = ROOT / 'scripts/deploy/apda-forum-apache.conf'
        tune_script = ROOT / 'scripts/deploy/tune-server'
        self.assertTrue(fast_boot.is_file())
        self.assertTrue(apache_conf.is_file())
        self.assertTrue(tune_script.is_file())
        self.assertIn('option_active_plugins', fast_boot.read_text())
        self.assertIn('immutable', apache_conf.read_text())
        res = subprocess.run(['bash', '-n', str(tune_script)], capture_output=True, text=True, check=False)
        self.assertEqual(res.returncode, 0, res.stderr)

    def test_staging_rsync_excludes_object_cache_dropin(self):
        server_src = (ROOT / 'scripts/deploy/server.py').read_text()
        self.assertIn('--exclude=wp-content/object-cache.php', server_src)

    def test_fast_partial_edge_script_exists_and_checks_maintenance(self):
        edge = ROOT / 'scripts/deploy/apda-fast-partial.php'
        self.assertTrue(edge.is_file())
        src = edge.read_text()
        self.assertIn('apda_fast_partial_try_serve', src)
        self.assertIn('maintenance', src)
        self.assertIn('wordpress_logged_in_', src)

    def test_site_edge_sso_brand_and_font_artifacts_exist_without_hardcoded_secrets(self):
        deploy_dir = ROOT / 'scripts/deploy'
        expected_files = (
            'apda-site-perf.php',
            'apda-fast-site.php',
            'apda-site-pjax.js',
            'apda-admin-perf.php',
            'apda-sso.php',
            'apda-brand.php',
            'apda-nav/apda-nav.css',
            'apda-nav/apda-nav.js',
            'apda-fonts/bvp-400.woff2',
            'apda-fonts/bvp-500.woff2',
            'apda-fonts/bvp-600.woff2',
            'apda-fonts/bvp-700.woff2',
        )
        for rel in expected_files:
            self.assertTrue((deploy_dir / rel).is_file(), f'missing {rel}')

        sso_src = (deploy_dir / 'apda-sso.php').read_text()
        self.assertIn('APDA_SSO_SECRET', sso_src)
        self.assertIn('PHP_INT_MAX', sso_src)
        self.assertIn('apda_sso', sso_src)

        brand_src = (deploy_dir / 'apda-brand.php').read_text()
        self.assertIn('apda-unified-nav', brand_src)
        self.assertIn('apda-nav/apda-nav.css', brand_src)
        self.assertIn('apda-nav/apda-nav.js', brand_src)
        self.assertIn('upgrade_recent_results_embed', brand_src)
        self.assertIn('recent-results/?embed=1', brand_src)
        self.assertIn('restore_bylaws_heading_anchors', brand_src)
        self.assertIn('redirect_legacy_schedule', brand_src)
        self.assertIn('canonicalize_schedule_url', brand_src)
        self.assertIn('html_entity_decode', brand_src)
        self.assertIn('rsssl_no_wp_login_errors', brand_src)
        self.assertIn('WPMastertoolkit_Hide_Login_Errors', brand_src)
        self.assertIn('https://results.apda.online/core/schedules/', brand_src)
        self.assertIn('bvp-600.woff2', brand_src)
        self.assertIn('apda_theme', brand_src)
        self.assertIn('data-apda-admin-menu="desktop"', brand_src)
        self.assertIn('data-apda-admin-menu="mobile"', brand_src)

        pjax_src = (deploy_dir / 'apda-site-pjax.js').read_text()
        self.assertIn('extractAdminMenus', pjax_src)
        self.assertIn('syncAdminMenus', pjax_src)
        self.assertIn("'/schedule'", pjax_src)

        site_perf_src = (deploy_dir / 'apda-site-perf.php').read_text()
        self.assertIn('whl_page', site_perf_src)
        self.assertNotIn('advanced-nocaptcha-recaptcha', site_perf_src)

        tune_src = (deploy_dir / 'tune-server').read_text()
        for name in ('apda-site-perf.php', 'apda-admin-perf.php', 'apda-sso.php', 'apda-brand.php', 'apda-fast-site.php', 'apda-site-pjax.js', 'apda-nav.css', 'apda-nav.js'):
            self.assertIn(name, tune_src)

    def test_rust_service_deploy_scripts_exist_and_parse(self):
        import subprocess
        rust_deploy = ROOT / 'deploy'
        for name in (
            'forum-rust.service',
            'prepare-rust-release.sh',
            'activate-rust-release.sh',
            'apda-forum-rust-proxy.conf',
        ):
            self.assertTrue((rust_deploy / name).is_file(), f'missing deploy/{name}')
        for sh in ('prepare-rust-release.sh', 'activate-rust-release.sh'):
            res = subprocess.run(['bash', '-n', str(rust_deploy / sh)], capture_output=True, text=True, check=False)
            self.assertEqual(res.returncode, 0, res.stderr)
        unit = (rust_deploy / 'forum-rust.service').read_text()
        self.assertIn('NoNewPrivileges=yes', unit)
        self.assertIn('ProtectSystem=strict', unit)
        self.assertIn('127.0.0.1:9093', unit)


class RustMaintenanceWindowTests(unittest.TestCase):
    """DP-01: Rust answers /forum behind Apache and never sees the PHP maintenance guard."""

    def run_deploy(self, failure=None, recovery_failure=False):
        from unittest.mock import patch
        from types import SimpleNamespace
        folder = tempfile.mkdtemp()
        self.addCleanup(__import__('shutil').rmtree, folder)
        with patch.object(server.subprocess, 'run', return_value=SimpleNamespace(returncode=0)):
            deploy, candidate = RollbackTests().fixture(folder, failure=failure)
            if recovery_failure:
                deploy.wp.side_effect = RuntimeError('simulated recovery failure')
            events = []
            deploy.service.side_effect = lambda operation, name: events.append((operation, name, deploy.maintenance.exists()))
            if failure:
                with self.assertRaises(RuntimeError):
                    deploy.deploy(candidate, 65)
            else:
                deploy.deploy(candidate, 65)
        return deploy, events

    def test_rust_is_stopped_before_the_snapshot_and_started_after_maintenance(self):
        deploy, events = self.run_deploy()
        names = [(operation, name) for operation, name, _ in events]
        self.assertLess(names.index(('stop', server.RUST_SERVICE)), names.index(('stop', 'apache2')))
        start = events[names.index(('start', server.RUST_SERVICE))]
        self.assertFalse(start[2], 'Rust must restart only after the maintenance marker is gone')
        self.assertLess(names.index(('start', 'apache2')), names.index(('start', server.RUST_SERVICE)))
        self.assertEqual(names.count(('start', server.RUST_SERVICE)), 1)
        self.assertFalse((deploy.release / 'recovered.json').exists())

    def test_rust_restarts_after_a_recovered_failure(self):
        deploy, events = self.run_deploy(failure='migration')
        start = [event for event in events if event[:2] == ('start', server.RUST_SERVICE)]
        self.assertEqual(len(start), 1)
        self.assertFalse(start[0][2])
        self.assertTrue((deploy.release / 'recovered.json').exists())

    def test_rust_stays_down_when_recovery_fails(self):
        deploy, events = self.run_deploy(failure='migration', recovery_failure=True)
        self.assertNotIn('start', [operation for operation, name, _ in events if name == server.RUST_SERVICE])
        self.assertTrue(deploy.maintenance.exists())
        self.assertFalse((deploy.release / 'recovered.json').exists())


class HealthCheckTests(unittest.TestCase):
    """DP-02: the post-swap check must reach the PHP plugin, not the Rust /forum."""

    def check(self, body, config=None):
        deploy = server.Deployment.__new__(server.Deployment)
        deploy.config = config or {'host': 'apda.online', 'url': 'https://apda.online/forum/'}
        seen = []
        def fake_run(args, stdout=None, timeout=None):
            seen.append(args)
            stdout.write(body)
        deploy.run = fake_run
        deploy.health()
        return seen[0]

    def test_checks_the_wordpress_home_page_without_following_redirects(self):
        home = b'<link rel="stylesheet" href="https://apda.online/wp-content/plugins/asgaros-forum/skin/apda-home.css">'
        command = self.check(home)
        self.assertEqual(command[-1], 'https://apda.online/')
        self.assertNotIn('--location', command)
        self.assertIn('--fail', command)
        self.assertIn('apda.online:443:127.0.0.1', command)

    def test_rust_pages_and_login_forms_do_not_pass(self):
        rust_page = (b'<link rel="stylesheet" href="/forum/assets/forum.css?v=9">'
                     b'<link href="/wp-content/plugins/asgaros-forum/skin/apda-web/apda-web.css"><main id="af-wrapper">')
        for body in (rust_page, b'<form><input id="wp-submit"></form>', b''):
            with self.subTest(body=body[:30]), self.assertRaises(RuntimeError):
                self.check(body)

    def test_health_url_cannot_point_at_the_rust_forum(self):
        with self.assertRaises(RuntimeError):
            self.check(b'/wp-content/plugins/asgaros-forum/', {'host': 'apda.online', 'health_url': 'https://apda.online/forum/'})


class RetentionTests(unittest.TestCase):
    """DP-04: retention rule in docs/Automatic-Deployment.md."""

    def make(self, root, name, *files):
        folder = root / 'backups' / name
        folder.mkdir(parents=True)
        for file in files:
            (folder / file).mkdir() if file == 'previous-plugin' else (folder / file).write_text('x')
        return folder

    def test_prunes_by_kind_and_keeps_recovery_data(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            committed = [self.make(root, f'2026010{i}T000000Z-c{i}', 'database.sql', 'committed.json') for i in range(1, 7)]
            recovered = [self.make(root, f'2026020{i}T000000Z-r{i}', 'database.sql', 'previous-plugin', 'recovered.json') for i in range(1, 4)]
            rehearsals = [self.make(root, f'2026030{i}T000000Z-h{i}', 'private.log', 'staging-source.sql') for i in range(1, 8)]
            failed_recovery = self.make(root, '20260401T000000Z-f1', 'database.sql', 'previous-plugin', 'rollback-state.json')
            current = self.make(root, '20260501T000000Z-now', 'private.log', 'staging-source.sql')
            deploy = server.Deployment.__new__(server.Deployment)
            deploy.state, deploy.release = root, current
            deploy.prune_backups()
            remaining = {path.name for path in (root / 'backups').iterdir()}
            self.assertEqual({c.name for c in committed if c.name in remaining}, {committed[0].name, *[c.name for c in committed[-3:]]})
            self.assertEqual({r.name for r in recovered if r.name in remaining}, {recovered[-1].name})
            kept_rehearsals = [h for h in rehearsals if h.name in remaining]
            self.assertEqual(kept_rehearsals, rehearsals[-5:])
            for kept in kept_rehearsals:
                self.assertFalse((kept / 'staging-source.sql').exists(), 'no production dump stays in rehearsal logs')
                self.assertTrue((kept / 'private.log').exists())
            self.assertIn(failed_recovery.name, remaining, 'failed recovery data is never pruned')
            self.assertTrue((current / 'staging-source.sql').exists(), 'the running deployment is left alone')

    def test_rehearsal_drops_its_dump_and_staging_database(self):
        from unittest.mock import Mock
        with tempfile.TemporaryDirectory() as folder:
            deploy = server.Deployment.__new__(server.Deployment)
            deploy.release = Path(folder)
            deploy.site = Path(folder) / 'site'
            deploy.stage_wp = Path(folder) / 'stage/wordpress'
            deploy.socket = Path(folder) / 'stage/mysql.sock'
            deploy.config = {'prefix': 'wp_'}
            state = PreservationTests().state()
            state['version'] = '3.0.0'
            deploy.snapshot = Mock(return_value=state)
            deploy.dump = lambda path: path.write_text('private database backup')
            deploy.stage_start = Mock(side_effect=RuntimeError('simulated staging failure'))
            deploy.stage_stop = Mock()
            deploy.run = Mock()
            candidate = Path(folder) / 'candidate'
            candidate.mkdir()
            (candidate / 'asgaros-forum.php').write_text('Version: 3.0.0')
            with self.assertRaises(RuntimeError):
                deploy.rehearse(candidate, 65)
            self.assertFalse((Path(folder) / 'staging-source.sql').exists())


class MaintenancePathTests(unittest.TestCase):
    """DP-05: one maintenance marker path for the deployer and the PHP guards."""

    def test_config_cannot_move_the_state_directory(self):
        self.assertEqual(server.validate_config({'state': str(server.STATE_DIR)}), server.STATE_DIR)
        self.assertEqual(server.validate_config({}), server.STATE_DIR)
        with self.assertRaises(RuntimeError):
            server.validate_config({'state': '/srv/elsewhere'})
        example = json.loads((ROOT / 'scripts/deploy/config.example.json').read_text())
        self.assertEqual(server.validate_config(example), server.STATE_DIR)

    def test_php_guards_read_the_deployer_paths(self):
        import re
        for name in ('production-guard.php', 'apda-fast-site.php', 'apda-fast-partial.php'):
            source = (ROOT / 'scripts/deploy' / name).read_text()
            with self.subTest(name=name):
                self.assertIn("'"+str(server.MAINTENANCE_MARKER)+"'", source)
                for path in re.findall(r"/var/lib/[\w./-]+", source):
                    self.assertTrue(path == str(server.STATE_DIR) or path.startswith(str(server.STATE_DIR)+'/'), path)
        guard = (ROOT / 'scripts/deploy/production-guard.php').read_text()
        self.assertIn("'"+str(server.ASSET_VERSION_FILE)+"'", guard)
        install = (ROOT / 'scripts/deploy/install-server').read_text()
        self.assertIn(str(server.STATE_DIR), install)


class RustActivationTests(unittest.TestCase):
    """DP-03: activate-rust-release.sh waits for /forum/healthz and installs the release's unit."""
    REVISION = 'a' * 40

    def sandbox(self, healthy, release_unit=True):
        import os
        import subprocess
        folder = Path(tempfile.mkdtemp())
        self.addCleanup(__import__('shutil').rmtree, folder)
        release = folder / 'forum-rust/releases' / self.REVISION
        for path in ('bin', 'etc/systemd/system', 'forum-rust/prepared', 'forum-rust/releases/previous'):
            (folder / path).mkdir(parents=True)
        release.mkdir(parents=True)
        (folder / 'forum-rust/prepared/revision').write_text(self.REVISION)
        (release / 'revision').write_text(self.REVISION)
        if release_unit:
            (release / 'forum-rust.service').write_text('new unit\n')
        (folder / 'etc/systemd/system/forum-rust.service').write_text('old unit\n')
        (folder / 'forum-rust/current').symlink_to('releases/previous')
        stubs = {
            'systemctl': '#!/bin/bash\nprintf "%s\\n" "$*" >> events\nif [[ $1 = is-active ]]; then exit 0; fi\n',
            # The new release crash-loops (healthz never answers); the previous one is fine.
            'curl': '#!/bin/bash\nprintf "curl %s\\n" "$(readlink forum-rust/current)" >> events\n'
                    'if [[ $FIXTURE_HEALTHY = 1 || $(readlink forum-rust/current) = releases/previous ]]; then printf \'{"status":"ok"}\'; else exit 7; fi\n',
            'sleep': '#!/bin/bash\nexit 0\n',
        }
        for name, text in stubs.items():
            (folder / 'bin' / name).write_text(text)
            (folder / 'bin' / name).chmod(0o700)
        script = (ROOT / 'deploy/activate-rust-release.sh').read_text()
        script = script.replace('/var/lib/forum-rust', './forum-rust').replace('/etc/systemd/system/', './etc/systemd/system/')
        (folder / 'activate.sh').write_text(script)
        env = dict(os.environ, PATH=str(folder / 'bin')+':/usr/bin:/bin', FIXTURE_HEALTHY='1' if healthy else '0', FORUM_RUST_HEALTH_ATTEMPTS='3')
        result = subprocess.run(['bash', 'activate.sh', self.REVISION], cwd=folder, env=env, capture_output=True, text=True)
        return folder, result

    def test_healthy_release_is_activated_with_its_own_unit(self):
        folder, result = self.sandbox(healthy=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(str((folder / 'forum-rust/current').readlink()), 'releases/'+self.REVISION)
        self.assertEqual((folder / 'etc/systemd/system/forum-rust.service').read_text(), 'new unit\n')
        self.assertIn('daemon-reload', (folder / 'events').read_text())
        self.assertEqual(list((folder / 'forum-rust').glob('.unit.*')), [])

    def test_release_that_never_becomes_healthy_is_rolled_back(self):
        folder, result = self.sandbox(healthy=False)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(str((folder / 'forum-rust/current').readlink()), 'releases/previous')
        self.assertEqual((folder / 'etc/systemd/system/forum-rust.service').read_text(), 'old unit\n')
        events = (folder / 'events').read_text()
        self.assertEqual(events.count('curl releases/'+self.REVISION), 3, 'every health attempt is used before rolling back')
        self.assertIn('curl releases/previous', events)
        self.assertEqual(list((folder / 'forum-rust').glob('.unit.*')), [])

    def test_unit_is_never_read_from_a_checkout(self):
        folder, result = self.sandbox(healthy=True, release_unit=False)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual((folder / 'etc/systemd/system/forum-rust.service').read_text(), 'old unit\n')
        self.assertNotIn('/opt/apda-forum-rust', (ROOT / 'deploy/activate-rust-release.sh').read_text())
