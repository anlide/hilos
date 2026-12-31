"""Scenario 5 validates the inspect records before and after the election."""

import io
import unittest
from contextlib import ExitStack, redirect_stdout
from unittest.mock import patch

import scenarios


MASTERS = ["m1", "m2", "m3"]
WORKERS = ["s1", "s2"]
NODES = MASTERS + WORKERS


def inspect_views(leader, *, old_leader_online=True, file_id="1" * 32):
    views = {}
    for node in NODES:
        if node == "m1" and not old_leader_online:
            continue
        is_master = node in MASTERS
        views[node] = {
            "leaderId": leader,
            "consensusRole": "leader" if node == leader else "follower",
            "lifecycleState": "MasterLeader" if node == leader else "Ready",
            "term": 1 if leader == "m1" else 2,
            "hasVote": is_master,
            "hasQuorum": is_master,
            "voterSet": {
                "number": 1,
                "term": 0 if node in WORKERS else (1 if leader == "m1" else 2),
                "changeId": None,
                "voters": [
                    {"nodeId": "m1", "fileId": file_id},
                    {"nodeId": "m2", "fileId": "2" * 32},
                    {"nodeId": "m3", "fileId": "3" * 32},
                ],
            },
            "quorumSize": 2,
            "nodes": [{"nodeId": peer, "online": peer != "m1" or old_leader_online} for peer in NODES],
        }
    views[leader]["placements"] = [
        {"agentId": f"{scenarios.WORKER_AGENT_TYPE}:{i}", "nodeId": "s1", "state": "started"}
        for i in range(scenarios.WORKER_FLEET_SIZE)
    ]
    return views


class LeaderReelectionScenarioTest(unittest.TestCase):
    def setUp(self):
        context = ExitStack()
        self.addCleanup(context.close)
        context.enter_context(redirect_stdout(io.StringIO()))
        context.enter_context(patch.object(scenarios, "MASTERS", MASTERS))
        context.enter_context(patch.object(scenarios, "SLAVES", WORKERS))
        context.enter_context(patch.object(scenarios, "ALL_NODES", NODES))
        context.enter_context(patch.object(scenarios, "SLAVE_WORK_GRACE_SEC", 4))
        context.enter_context(patch.object(scenarios, "node_log_size", return_value=0))
        context.enter_context(patch.object(scenarios, "assert_reelection_logged"))
        context.enter_context(patch.object(scenarios, "assert_table_names_running_nodes"))
        context.enter_context(patch.object(scenarios.time, "time", return_value=1000))
        self.sleep = context.enter_context(patch.object(scenarios.time, "sleep"))
        self.inspect = context.enter_context(patch.object(scenarios, "inspect_all"))
        self.ctl = context.enter_context(patch.object(scenarios, "ctl"))
        context.enter_context(patch.object(scenarios, "newest_row_updates", return_value={
            str(i): 2000 for i in range(scenarios.WORKER_FLEET_SIZE)
        }))

    def run_with_views(self, before, returned, *, returning=None):
        election = inspect_views("m2", old_leader_online=False)
        pending = [] if returning is None else [returning]
        self.inspect.side_effect = [before, election, {"s1": election["s1"]}, election, *pending, returned]
        return scenarios.scenario_5_leader_kill_reelection()

    def test_equal_snapshots_with_an_empty_file_id_are_refused(self):
        with self.assertRaisesRegex(AssertionError, r"m1.*voters\[0\]\.fileId"):
            self.run_with_views(inspect_views("m1", file_id=""), inspect_views("m2", file_id=""))
        self.ctl.assert_not_called()
        self.sleep.assert_not_called()

    def test_complete_records_pass_even_with_different_terms(self):
        result = self.run_with_views(inspect_views("m1"), inspect_views("m2"))
        self.assertIn("re-elected m2 after m1 died", result)
        self.assertEqual([("kill", "m1"), ("start", "m1")], [call.args for call in self.ctl.call_args_list])
        self.assertEqual(5, self.inspect.call_count)
        self.sleep.assert_not_called()

    def test_return_waits_for_an_online_worker_to_receive_the_record(self):
        pending = inspect_views("m2")
        pending["s2"].update(voterSet=None, quorumSize=None)
        self.run_with_views(inspect_views("m1"), inspect_views("m2"), returning=pending)
        self.assertEqual(6, self.inspect.call_count)
        self.sleep.assert_called_once_with(scenarios.POLL_INTERVAL)

    def test_return_refuses_a_malformed_ready_record_on_a_worker(self):
        for field, value in (("number", True), ("number", 1.0), ("term", -1), ("term", False),
                             ("quorumSize", True), ("quorumSize", 2.0), ("quorumSize", None)):
            with self.subTest(field=field, value=value):
                returned = inspect_views("m2")
                worker = returned["s2"]
                target = worker if field == "quorumSize" else worker["voterSet"]
                target[field] = value
                with self.assertRaisesRegex(AssertionError, rf"s2.*{field} must be"):
                    self.run_with_views(inspect_views("m1"), returned)
        self.sleep.assert_not_called()

    def test_return_refuses_missing_change_id(self):
        returned = inspect_views("m2")
        del returned["s2"]["voterSet"]["changeId"]
        with self.assertRaisesRegex(AssertionError, r"s2 voterSet fields: missing \['changeId'\]"):
            self.run_with_views(inspect_views("m1"), returned)
        self.sleep.assert_not_called()

    def test_return_refuses_repeated_file_id_and_out_of_order_names(self):
        returned = inspect_views("m2")
        voters = returned["s2"]["voterSet"]["voters"]
        voters[1]["fileId"] = voters[0]["fileId"]
        with self.assertRaisesRegex(AssertionError, r"s2 voterSet\.voters\[1\]\.fileId is repeated"):
            self.run_with_views(inspect_views("m1"), returned)

        returned = inspect_views("m2")
        returned["s2"]["voterSet"]["voters"].reverse()
        with self.assertRaisesRegex(AssertionError, r"s2 voterSet\.voters\[1\]\.nodeId must be unique and ascending"):
            self.run_with_views(inspect_views("m1"), returned)
        self.sleep.assert_not_called()
