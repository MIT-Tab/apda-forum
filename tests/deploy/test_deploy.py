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


class UninstallPackagingTests(unittest.TestCase):
    """FO-09: releases never carry the data-wiping uninstall routine."""

    def test_deployer_rejects_an_archive_with_uninstall_php(self):
        files = ArchiveTests().valid_files() + [('asgaros-forum/uninstall.php', '<?php // drops tables')]
        with tempfile.TemporaryDirectory() as folder, self.assertRaises(ValueError):
            server.extract_plugin(ArchiveTests().archive(files), Path(folder))

    def test_release_zip_omits_uninstall_php(self):
        import subprocess
        import sys
        with tempfile.TemporaryDirectory() as folder:
            archive = Path(folder) / 'release.zip'
            subprocess.run([sys.executable, str(ROOT / 'scripts/package-plugin.py'), str(archive)], check=True, capture_output=True)
            with zipfile.ZipFile(archive) as bundle:
                names = set(bundle.namelist())
            self.assertIn('asgaros-forum/asgaros-forum.php', names)
            self.assertNotIn('asgaros-forum/uninstall.php', names)
            with tempfile.TemporaryDirectory() as target:
                server.extract_plugin(archive, Path(target))

    def test_repository_copy_needs_an_explicit_opt_in(self):
        source = (ROOT / 'uninstall.php').read_text()
        guard = source.index("APDA_FORUM_ALLOW_UNINSTALL !== true")
        self.assertLess(guard, source.index('deleteData();'))
