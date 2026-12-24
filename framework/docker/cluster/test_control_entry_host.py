"""The entry clients dial the entry's address and ask for the name the stand's origins list."""

import json
import shlex
import unittest
from types import SimpleNamespace
from unittest.mock import patch

import control


class EntryHostTest(unittest.TestCase):
    def setUp(self):
        self.stand = SimpleNamespace(
            project="example", cli_container="example-cli", masters=("m1",),
            entry=SimpleNamespace(ip="192.0.2.10", container="example-entry"),
            member=lambda node_id: SimpleNamespace(ip="192.0.2.21"))
        cookie_names = patch.dict(control._session_cookie_names, clear=True)
        cookie_names.start()
        self.addCleanup(cookie_names.stop)

    def assert_names_the_entry(self, curl):
        self.assertEqual("https://192.0.2.10/ws", curl[-1])
        self.assertEqual(["Host: example-entry"], self.host_headers(curl))

    @staticmethod
    def host_headers(curl):
        return [value for flag, value in zip(curl, curl[1:]) if flag == "-H" and value.startswith("Host:")]

    def test_entry_upgrade_asks_for_the_entry_name_at_its_address(self):
        answer = control.Outcome(0, "HTTP/1.1 101 Switching Protocols\r\nX-Hilos-Stand-Master: 192.0.2.21:8092\r\n", "")
        with patch.object(control, "_run", return_value=answer) as run:
            self.assertEqual(control.Outcome(0, "101 m1\n", ""), control.entry_upgrade(self.stand, "m1"))
        argv = run.call_args.args[0]
        self.assertEqual(["docker", "exec", "example-cli", "curl"], argv[:4])
        self.assert_names_the_entry(argv)

    def test_entry_hold_asks_for_the_entry_name_at_its_address(self):
        with patch.object(control, "_run", return_value=control.Outcome(0, "", "")) as run:
            control.entry_hold(self.stand, "m1", "up")
        argv = run.call_args.args[0]
        self.assertEqual(["docker", "exec", "-d", "example-cli", "sh", "-c"], argv[:6])
        self.assert_names_the_entry(shlex.split(argv[6].split(" > ")[0]))

    def test_entry_welcome_hands_its_client_the_address_and_the_name(self):
        welcome = json.dumps({"active": False, "cookieName": "session", "token": "token",
                              "upstream": "192.0.2.21:8092"})
        with patch.object(control, "_run", return_value=control.Outcome(0, welcome, "")) as run:
            self.assertEqual(control.Outcome(0, "m1 inside token\n", ""), control.entry_welcome(self.stand, "m1"))
        run.assert_called_once_with([
            "docker", "exec", "example-cli", "php", "-r", control.ENTRY_WELCOME_PHP,
            "192.0.2.10", "example-entry", "m1", "", "", "",
        ])
        self.assert_client_reads(control.ENTRY_WELCOME_PHP)

    def test_liveness_hold_hands_its_client_the_address_and_the_name(self):
        with patch.object(control, "_run", return_value=control.Outcome(0, "", "")) as run:
            control.liveness_hold(self.stand, "browser", "up", "m1")
        self.assertEqual([
            "docker", "exec", "-d", "example-cli", "php", "-r", control.LIVENESS_HOLD_PHP,
            "192.0.2.10", "example-entry", "m1", "/tmp/hilos-liveness-browser",
        ], run.call_args.args[0])
        self.assert_client_reads(control.LIVENESS_HOLD_PHP)

    def assert_client_reads(self, client):
        """The client dials its first argument and puts the second one in Host."""
        for line in ("$entry = $argv[1];", "$host = $argv[2];", "$master = $argv[3];",
                     '"tls://{$entry}:443"', r"\r\nHost: {$host}\r\n"):
            self.assertIn(line, client)

    def test_direct_upgrade_names_no_host(self):
        with patch.object(control, "_run", return_value=control.Outcome(7, "", "refused")) as run:
            self.assertEqual(control.Outcome(0, "refused\n", ""), control.direct_upgrade(self.stand, "m1"))
        argv = run.call_args.args[0]
        self.assertEqual("http://192.0.2.21:8092/ws", argv[-1])
        self.assertEqual([], self.host_headers(argv))


if __name__ == "__main__":
    unittest.main()
