"""Application writers keep their addressed carrier; log cleanup stays in its own bind."""

import itertools
import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import call, patch

import control
from stand import Stand, StandRefused, stand_from_config


FRESH_STATE_FILES = {"placement-mode.state.json", "placement-mode.state.json.tmp",
                     "voter-set.state.json", "voter-set.state.json.tmp"}


class ControlOwnershipTest(unittest.TestCase):
    def test_application_commands_preserve_container_environment_cwd_argv_and_outcome(self):
        node = SimpleNamespace(container="example-m2-s2", ip="10.46.0.12")
        stand = SimpleNamespace(members={"m2": node}, cli_container="example-cli-s2",
                                cluster_directory=SimpleNamespace(path="/app/data/cluster"))
        stand.member = lambda node_id: Stand.member(stand, node_id)
        prefix = ["sh", "/hilos/framework/docker/test-writer-exec.sh", "/app", "--"]
        cases = [
            (lambda: control.inspect(stand, "m2"),
             ["docker", "exec", "-e", "HILOS_DAEMON_HOST=10.46.0.12", "example-cli-s2",
              *prefix, "php", "backend/Bootstrap/cli.php", "test:cluster:inspect"], None),
            (lambda: control.inspect_local(stand, "m2"),
             ["docker", "exec", "-e", "APP_ENV=test", "example-m2-s2",
              *prefix, "php", "backend/Bootstrap/cli.php", "test:cluster:inspect"], None),
            (lambda: control.client(stand, "m2", "test:backup:preflight", "two words", timeout=7.5),
             ["docker", "exec", "-e", "HILOS_DAEMON_HOST=10.46.0.12", "example-cli-s2",
              *prefix, "php", "backend/Bootstrap/cli.php", "test:backup:preflight", "two words"], 7.5),
            (lambda: control.cluster_directory_exec(stand, "m2", "sh", "-c", 'printf "%s" "$BACKUP_DIR"'),
             ["docker", "exec", "-w", "/app/data/cluster", "example-m2-s2",
              *prefix, "sh", "-c", 'printf "%s" "$BACKUP_DIR"'], None),
        ]
        for execute, argv, timeout in cases:
            for code in (0, 37):
                with self.subTest(argv=argv, code=code):
                    reply = SimpleNamespace(returncode=code, stdout="command output\n", stderr="command error\n")
                    with patch.object(control.subprocess, "run", return_value=reply) as run:
                        self.assertEqual(control.Outcome(code, "command output\n", "command error\n"), execute())
                    run.assert_called_once_with(argv, input=None, text=True, stdout=subprocess.PIPE,
                                                stderr=subprocess.PIPE, timeout=timeout)

    def test_log_cleanup_maps_members_stranger_and_temporary_master_to_the_explicit_log_root(self):
        with tempfile.TemporaryDirectory() as directory:
            demo = Path(directory) / "demo"
            root = demo / "data/logs-cluster"
            mount = {"type": "bind", "source": str(root), "target": "/hilos-test-logs"}
            stand = SimpleNamespace(project="example", demo_dir=demo, cli_profiles=(), cli_service="example-cli",
                                    cli_log_mount=mount, cli_other_mount_targets=(), cli_inherits_mounts=False,
                                    members={"m1": SimpleNamespace(id="m1", service="example-m1", log_dir=root / "m1"),
                                             "s1": SimpleNamespace(id="s1", service="example-s1", log_dir=root / "workers/s1")},
                                    stranger=SimpleNamespace(id="x1", service="example-x1", log_dir=root / "x1"),
                                    temporary_master=SimpleNamespace(id="m4", service="example-m4",
                                                                     log_dir=root / "m4"))
            sources = [node.log_dir for node in control._logged_nodes(stand)]
            paths = ["/hilos-test-logs/m1", "/hilos-test-logs/workers/s1", "/hilos-test-logs/x1",
                     "/hilos-test-logs/m4"]
            self.assertEqual(paths, control._test_log_directories(stand))
            with patch.object(control, "compose", side_effect=[control.Outcome(0, "example-cli\n", ""),
                                                               0, 29]) as compose:
                self.assertEqual(29, control.clear_test_logs(stand))
            self.assertEqual(call(stand, "--profile", "*", "ps", "--status", "running", "--services"),
                             compose.call_args_list[0])
            preparation = compose.call_args_list[1]
            self.assertEqual((stand, "run", "--build", "--rm", "--no-deps", "--entrypoint", "sh",
                              "example-cli", "-eu", "-c"), preparation.args[:10])
            self.assertIn('HILOS_TEST_WRITE_DIRS="$HILOS_TEST_WRITE_DIRS /hilos-test-logs"', preparation.args[10])
            self.assertIn("exec sh /hilos/framework/docker/test-writer-entrypoint.sh true", preparation.args[10])
            self.assertNotIn("find", preparation.args[10])
            self.assertEqual({"capture": False}, preparation.kwargs)
            cleanup = compose.call_args_list[2]
            self.assertEqual((stand, "run", "--build", "--rm", "--no-deps", "example-cli", "sh", "-c"),
                             cleanup.args[:8])
            self.assertEqual(("cluster-test-log-reset", *paths), cleanup.args[9:])
            self.assertEqual({"capture": False}, cleanup.kwargs)
            self.assertIn("! -name .gitkeep ! -name 'protected-mode.state.json*'", cleanup.args[8])
            self.assertEqual(sources, [node.log_dir for node in control._logged_nodes(stand)])
            for replies in ([control.Outcome(17, "", "cannot list services")],
                            [control.Outcome(0, "", ""), 23]):
                with self.subTest(replies=replies):
                    with patch.object(control, "compose", side_effect=replies) as compose:
                        self.assertEqual(replies[-1].code if len(replies) == 1 else 23,
                                         control.clear_test_logs(stand))
                    self.assertEqual(len(replies), compose.call_count)

    def cleanup_stand(self, directory, *, cli_spec=None):
        demo = Path(directory) / "demo"
        root = demo / "data/logs-cluster"
        member = root / "m1"
        stranger = root / "optional/x1"
        cli = {"profiles": ["tools"], "volumes": [{"type": "bind", "source": str(root), "target": "/hilos-test-logs"}]}
        cli.update(cli_spec or {})
        services = {"example-cli": cli}
        for node, source, profiles, ip in (("m1", member, [], "192.0.2.10"),
                                          ("x1", stranger, ["stranger"], "192.0.2.11"),
                                          ("m4", root / "optional/m4", ["temporary-master"], "192.0.2.12")):
            service = f"example-{node}"
            services[service] = {
                "container_name": service,
                "environment": {"CLUSTER_ENABLED": "true", "CLUSTER_NODE_ID": node,
                                "CLUSTER_NODE_NAME": node, "CLUSTER_NODE_ROLE": "master"},
                "networks": {"nodes": {"ipv4_address": ip}},
                "profiles": profiles,
                "volumes": [{"type": "bind", "source": str(source), "target": "/var/log/hilos"}],
            }
        config = {"name": "example", "services": services, "networks": {"nodes": {"name": "example-nodes"}},
                  "configs": {"settings": {"file": str(demo / "settings")}},
                  "secrets": {"key": {"file": str(demo / "key")}},
                  "x-hilos-cluster": {"cli": "example-cli", "stranger": "x1", "temporary-master": "m4",
                                      "scenarios": [1]}}
        parsed = stand_from_config("example.yml", demo / "docker/docker-compose.cluster.yml", config)
        return parsed, member, stranger

    def test_bad_cli_log_mount_is_refused_before_preparation_or_removal(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory) / "demo/data/logs-cluster"
            other = root.with_name("other-test-logs")
            for path in (root, other):
                path.mkdir(parents=True)
            bind = {"type": "bind", "source": str(root), "target": "/hilos-test-logs"}
            cases = [
                ({"volumes": []}, "missing"),
                ({"volumes": [dict(bind, source=str(other))]}, str(other)),
                ({"volumes": [dict(bind, read_only=True)]}, "read-only"),
                ({"volumes": [dict(bind, type="volume", source="other-logs")]}, "other-logs"),
                ({"volumes": [bind, dict(bind, source=str(other), target="/hilos-test-logs/m1")]}, "/hilos-test-logs/m1"),
                ({"tmpfs": ["/hilos-test-logs/scratch:size=1m"]}, "/hilos-test-logs/scratch"),
                ({"configs": [{"source": "settings", "target": "hilos-test-logs/settings"}]}, "/hilos-test-logs/settings"),
                ({"secrets": [{"source": "key", "target": "/hilos-test-logs/key"}]}, "/hilos-test-logs/key"),
            ]
            for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
                for cli_spec, actual in cases:
                    with self.subTest(cleanup=cleanup.__name__, cli_spec=cli_spec):
                        stand, _, _ = self.cleanup_stand(directory, cli_spec=cli_spec)
                        with patch.object(control, "_prepare_test_outputs", return_value=0) as prepare, \
                                patch.object(control, "compose") as compose:
                            with self.assertRaises(StandRefused) as refused:
                                cleanup(stand)
                        prepare.assert_not_called()
                        compose.assert_not_called()
                        self.assertIn("example-cli", str(refused.exception))
                        self.assertIn(f"{root} -> /hilos-test-logs", str(refused.exception))
                        self.assertIn(actual, str(refused.exception))

    def test_inherited_cli_mounts_are_refused_before_preparation_or_removal(self):
        with tempfile.TemporaryDirectory() as directory:
            stand, _, _ = self.cleanup_stand(directory, cli_spec={"volumes_from": ["example-m1"]})
            for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
                with self.subTest(cleanup=cleanup.__name__):
                    with patch.object(control, "_prepare_test_outputs") as prepare, \
                            patch.object(control, "compose") as compose:
                        with self.assertRaisesRegex(StandRefused, "CLI service example-cli uses volumes_from, "
                                                    "which fresh test cleanup does not support"):
                            cleanup(stand)
                    prepare.assert_not_called()
                    compose.assert_not_called()

    def execute_cleanup(self, cleanup, stand, mount):
        """Exercise the cleanup command against the temporary bind while substituting Compose.

        A live stand and the stand gateway do not provide this local shell fixture.
        No node process or remote service participates in the cleanup.
        """
        result = None

        def compose(addressed, *args, capture=True):
            nonlocal result
            self.assertIs(stand, addressed)
            if args[:2] == ("--profile", "*"):
                return control.Outcome(0, "", "")
            if "--entrypoint" in args:
                return 0
            self.assertEqual(("--profile", "tools", "run", "--build", "--rm", "--no-deps", "example-cli"), args[:7])
            self.assertFalse(capture)
            paths = [mount / Path(path).relative_to("/hilos-test-logs") for path in args[11:]]
            result = subprocess.run([*args[7:11], *paths], capture_output=True, text=True)
            return result.returncode

        with patch.object(control, "compose", side_effect=compose) as run:
            code = cleanup(stand)
        self.assertEqual(3, run.call_count)
        self.assertEqual(result.returncode, code)
        return result

    def test_scenario_and_browser_cleanup_delete_their_own_files_on_every_logged_node(self):
        kept = {".gitkeep", "protected-mode.state.json", "protected-mode.state.json.tmp",
                "archive/.gitkeep", "archive/protected-mode.state.json.saved"}
        logs = {"daemon.log", "placement-mode.state.json.saved", "voter-set.state.json.saved",
                "archive/old.log", "empty"} | {f"archive/{name}" for name in FRESH_STATE_FILES}
        for cleanup, remaining in ((control.reset_test_cluster_state, kept | logs | {"archive-link"}),
                                   (control.clear_test_logs, kept)):
            with self.subTest(cleanup=cleanup.__name__), tempfile.TemporaryDirectory() as directory:
                root = Path(directory) / "demo/data/logs-cluster"
                mounts = [{"type": "bind", "source": str(root), "target": "/hilos-test-logs"},
                          {"type": "bind", "source": str(root.with_name("other-test-logs")),
                           "target": "/hilos-test-logs-extra"}]
                stand, member, stranger = self.cleanup_stand(directory, cli_spec={
                    "volumes": mounts, "secrets": [{"source": "key", "target": "hilos-test-logs/key"}],
                })
                previous = Path(directory) / "previous"
                previous.mkdir()
                (previous / "daemon.log").write_text("previous log")
                sources = (member, stranger, stand.temporary_master.log_dir)
                for source in sources:
                    for name in FRESH_STATE_FILES | kept | (logs - {"empty"}):
                        path = source / name
                        path.parent.mkdir(parents=True, exist_ok=True)
                        path.write_text(name)
                    (source / "empty").mkdir()
                    (source / "archive-link").symlink_to(previous, target_is_directory=True)

                result = self.execute_cleanup(cleanup, stand, member.parent)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual("previous log", (previous / "daemon.log").read_text())
                for source in sources:
                    found = {str(path.relative_to(source)) for path in source.rglob("*")}
                    self.assertEqual(remaining | {"archive"}, found)
                    for name in remaining - {"empty", "archive-link"}:
                        self.assertEqual(name, (source / name).read_text())

    def test_container_checks_the_later_node_and_its_parents_before_deleting_member_files(self):
        for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
            for misplaced in ("optional/x1", "optional"):
                with self.subTest(cleanup=cleanup.__name__, misplaced=misplaced), tempfile.TemporaryDirectory() as directory:
                    stand, _, _ = self.cleanup_stand(directory)
                    # The mounted view has a stale file where a later log directory is expected.
                    mount = Path(directory) / "mount"
                    (mount / "m1").mkdir(parents=True)
                    state = mount / "m1/placement-mode.state.json"
                    state.write_text("member state")
                    wrong_type = mount / misplaced
                    wrong_type.parent.mkdir(parents=True, exist_ok=True)
                    wrong_type.write_text("stale output")

                    result = self.execute_cleanup(cleanup, stand, mount)
                    self.assertNotEqual(0, result.returncode)
                    self.assertIn(f"test log path is not a directory: {wrong_type}", result.stderr)
                    self.assertEqual("member state", state.read_text())
                    self.assertEqual("stale output", wrong_type.read_text())

    def test_directory_at_later_state_file_preserves_every_nodes_files(self):
        for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
            for name in sorted(FRESH_STATE_FILES):
                with self.subTest(cleanup=cleanup.__name__, name=name), tempfile.TemporaryDirectory() as directory:
                    stand, member, stranger = self.cleanup_stand(directory)
                    member.mkdir(parents=True)
                    stranger.mkdir(parents=True)
                    misplaced = stranger / name
                    misplaced.mkdir()
                    files = [source / filename for source in (member, stranger)
                             for filename in sorted(FRESH_STATE_FILES | {"daemon.log"})
                             if source / filename != misplaced]
                    for path in files:
                        path.write_text(f"{path.parent.name} {path.name}")

                    result = self.execute_cleanup(cleanup, stand, member.parent)
                    for path in files:
                        self.assertTrue(path.is_file(), f"{path} was removed before checking {misplaced}")
                        self.assertEqual(f"{path.parent.name} {path.name}", path.read_text())
                    self.assertTrue(misplaced.is_dir())
                    self.assertNotEqual(0, result.returncode)
                    self.assertIn(f"path is a directory: {misplaced}", result.stderr)

    def test_unwritable_later_directory_preserves_every_nodes_files(self):
        self.assertNotEqual(0, os.geteuid(), "cluster unit tests must run as the test writer")
        cases = [
            (control.reset_test_cluster_state, ".", "voter-set.state.json"),
            (control.clear_test_logs, "archive", "old.log"),
            (control.clear_test_logs, "archive", "rotated/old.log"),
        ]
        for cleanup, parent, filename in cases:
            with self.subTest(cleanup=cleanup.__name__, filename=filename), tempfile.TemporaryDirectory() as directory:
                stand, member, stranger = self.cleanup_stand(directory)
                blocked = stranger / parent
                late = blocked / filename
                late.parent.mkdir(parents=True)
                early = member / "placement-mode.state.json.tmp"
                kept = [member / ".gitkeep", member / "daemon.log",
                        stranger / "protected-mode.state.json.saved"]
                member.mkdir()
                for path in [early, late, *kept]:
                    path.write_text(path.name)
                    path.chmod(0o444)

                blocked.chmod(0o555)
                try:
                    self.assertFalse(os.access(blocked, os.W_OK))
                    result = self.execute_cleanup(cleanup, stand, member.parent)
                    for path in [early, late, *kept]:
                        self.assertTrue(path.is_file(), f"{path} was removed before checking {blocked}")
                        self.assertEqual(path.name, path.read_text())
                    self.assertNotEqual(0, result.returncode)
                    self.assertIn(str(blocked), result.stderr)
                finally:
                    blocked.chmod(0o755)

                result = self.execute_cleanup(cleanup, stand, member.parent)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertFalse(early.exists())
                self.assertFalse(late.exists())
                for path in kept:
                    if cleanup is control.clear_test_logs and path.name == "daemon.log":
                        self.assertFalse(path.exists())
                    else:
                        self.assertEqual(path.name, path.read_text())

    def test_read_only_directories_with_preserved_files_are_allowed(self):
        for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
            with self.subTest(cleanup=cleanup.__name__), tempfile.TemporaryDirectory() as directory:
                stand, member, stranger = self.cleanup_stand(directory)
                member.mkdir(parents=True)
                state = member / "voter-set.state.json"
                state.write_text("member state")
                archive = stranger / "archive"
                kept = archive / "retained/.gitkeep"
                kept.parent.mkdir(parents=True)
                (stranger / "empty").mkdir(mode=0o555)
                kept.touch()
                blocked = archive if cleanup is control.clear_test_logs else stranger
                blocked.chmod(0o555)
                try:
                    result = self.execute_cleanup(cleanup, stand, member.parent)
                    self.assertEqual(0, result.returncode, result.stderr)
                    self.assertFalse(state.exists())
                    self.assertTrue(kept.is_file())
                    self.assertEqual(cleanup is control.reset_test_cluster_state, (stranger / "empty").exists())
                finally:
                    blocked.chmod(0o755)

    def test_state_cleanup_allows_missing_files_and_unlinks_a_directory_symlink(self):
        for cleanup in (control.reset_test_cluster_state, control.clear_test_logs):
            with self.subTest(cleanup=cleanup.__name__), tempfile.TemporaryDirectory() as directory:
                stand, member, stranger = self.cleanup_stand(directory)
                member.mkdir(parents=True)
                target = Path(directory) / "previous"
                target.mkdir()
                old_log = target / "daemon.log"
                old_log.write_text("previous log")
                links = [member / name for name in sorted(FRESH_STATE_FILES) if name.endswith(".tmp")]
                for link in links:
                    link.symlink_to(target, target_is_directory=True)

                result = self.execute_cleanup(cleanup, stand, member.parent)
                self.assertEqual(0, result.returncode, result.stderr)
                for link in links:
                    self.assertFalse(link.is_symlink())
                self.assertEqual("previous log", old_log.read_text())
                self.assertEqual(cleanup is control.clear_test_logs, stranger.is_dir())

    def test_both_cleanups_refuse_a_running_node_under_a_profile_before_deleting_member_files(self):
        for cleanup, running in itertools.product((control.reset_test_cluster_state, control.clear_test_logs),
                                                  ("example-x1", "example-m4")):
            with self.subTest(cleanup=cleanup.__name__, running=running), tempfile.TemporaryDirectory() as directory:
                stand, member, stranger = self.cleanup_stand(directory)
                for source in (member, stranger):
                    source.mkdir(parents=True)
                    (source / "placement-mode.state.json").write_text(source.name)
                with patch.object(control, "compose", return_value=control.Outcome(0, running + "\n", "")) as compose:
                    with self.assertRaisesRegex(StandRefused, f"needs stopped nodes: {running}"):
                        cleanup(stand)
                compose.assert_called_once_with(stand, "--profile", "*", "ps", "--status", "running", "--services")
                for source in (member, stranger):
                    self.assertEqual(source.name, (source / "placement-mode.state.json").read_text())

    def test_external_traversing_or_symlink_log_sources_are_refused_before_cleanup(self):
        with tempfile.TemporaryDirectory() as directory:
            demo = Path(directory) / "demo"
            root = demo / "data/logs-cluster"
            root.mkdir(parents=True)
            (root / "linked").symlink_to(root / "m1", target_is_directory=True)
            (root / "external").symlink_to(Path(directory) / "outside", target_is_directory=True)
            sources = [Path(directory) / "outside", demo / "data/other", demo, root,
                       root / "m1/../m2", root / "linked", root / "linked/child",
                       root / "external/child"]
            stand = SimpleNamespace(project="example", demo_dir=demo, stranger=None, temporary_master=None,
                                    members={"m1": SimpleNamespace(id="m1", service="example-m1", log_dir=root / "m1")})
            for role, source in itertools.product(("stranger", "temporary_master"), sources):
                with self.subTest(role=role, source=source):
                    stand.stranger = stand.temporary_master = None
                    setattr(stand, role, SimpleNamespace(id="n9", service="example-n9", log_dir=source))
                    with patch.object(control, "compose") as compose, patch.object(control, "_run") as run:
                        with self.assertRaises(StandRefused):
                            control.clear_test_logs(stand)
                    compose.assert_not_called()
                    run.assert_not_called()
            stand.stranger = stand.temporary_master = None
            moved = demo / "data/real-logs"
            root.rename(moved)
            root.symlink_to(moved, target_is_directory=True)
            with patch.object(control, "compose") as compose:
                with self.assertRaisesRegex(StandRefused, "unsafe log source"):
                    control.clear_test_logs(stand)
            compose.assert_not_called()


if __name__ == "__main__":
    unittest.main()
