"""The restart command sends one local request to the verified watchdog."""

import unittest
from types import SimpleNamespace
from unittest.mock import call, patch

import control
from stand import Stand


class RestartDaemonTest(unittest.TestCase):
    def test_sends_one_restart_request_to_the_verified_container(self):
        stand = SimpleNamespace(members={"m2": SimpleNamespace(container="example-m2-s2")})
        stand.member = lambda node_id: Stand.member(stand, node_id)

        with patch.object(control, "_run", side_effect=[
            control.Outcome(0, "captured-container true\n", ""),
            control.Outcome(0, "php\0backend/Bootstrap/docker.php\0", ""),
            control.Outcome(0, "captured-container\n", ""),
        ]) as run:
            outcome = control.execute(stand, "restart-daemon", "m2")

        self.assertEqual(control.Outcome(0, "cluster: sent SIGWINCH to watchdog pid 1 inside example-m2-s2\n", ""),
                         outcome)
        self.assertEqual([
            call(["docker", "inspect", "-f", "{{.Id}} {{.State.Running}}", "example-m2-s2"]),
            call(["docker", "exec", "captured-container", "cat", "/proc/1/cmdline"]),
            call(["docker", "kill", "--signal", "SIGWINCH", "captured-container"]),
        ], run.call_args_list)
