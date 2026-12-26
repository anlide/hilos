"""The cluster workload against a leader's table kept in memory, without a cluster or external I/O."""

import json
import unittest
from contextlib import ExitStack
from unittest.mock import patch

import scenarios
import workload

LEADER = "m1"
# What the nodes of the shop's stand declare: a master that takes no placed work and two slaves.
CAPABILITIES = {"m1": [], "s1": ["worker", "ram=10", "slots=64"], "s2": ["worker", "ram=4", "slots=64"]}
FULL = "no capable and online node fits the agent"


def record(agent_type, index, node, state="started"):
    """One placement row as the leader's reply writes it."""
    return {"agentType": agent_type, "agentIndex": index, "nodeId": node, "state": state,
            "agentId": agent_type if index is None else f"{agent_type}:{index}"}


def ballast(index, node, state="started"):
    return record(scenarios.BALLAST_AGENT_TYPE, index, node, state)


def pinned(index, node, state="started"):
    return record(scenarios.PINNED_AGENT_TYPE, index, node, state)


class WorkloadTest(unittest.TestCase):
    """What the workload counts, asks for and cancels."""

    def setUp(self):
        self.rows = []
        self.commands = []
        # The nodes the leader gives the next pinned probes, in the order they are asked for; None leaves
        # the choice to the share of slots taken, as the policy makes it.
        self.pinned_nodes = None
        contexts = ExitStack()
        self.addCleanup(contexts.close)
        contexts.enter_context(patch.object(scenarios, "ALL_NODES", list(CAPABILITIES)))
        contexts.enter_context(patch.object(scenarios, "inspect_all", side_effect=self.views))
        contexts.enter_context(patch.object(scenarios, "client", side_effect=self.client))
        contexts.enter_context(patch.object(scenarios, "wait_until", side_effect=self.wait_until))

    def views(self):
        refusals = [{"agentId": row["agentId"], "agentType": row["agentType"], "agentIndex": row["agentIndex"],
                     "reason": FULL, "refusals": self.refusals()}
                    for row in self.rows if row["state"] == "unplaced"]
        views = {node: {"consensusRole": "follower", "lifecycleState": "Slave"} for node in CAPABILITIES}
        views[LEADER] = {"consensusRole": "leader", "lifecycleState": "MasterLeader",
                         "nodes": [{"nodeId": node, "online": True, "capabilities": tags}
                                   for node, tags in CAPABILITIES.items()],
                         "placements": [dict(row) for row in self.rows], "placementRefusals": refusals}
        return views

    @staticmethod
    def refusals():
        # The inspect CLI prints an empty shortfalls map as a list.
        return [{"nodeId": "m1", "reasonCode": "no_declared_capacity", "missingCapabilities": [], "shortfalls": []},
                {"nodeId": "s1", "reasonCode": "insufficient_capacity", "missingCapabilities": [],
                 "shortfalls": {"ram": {"cost": 2, "free": 0}}}]

    def client(self, node, command, agent_type, index):
        self.assertEqual(LEADER, node, "only the leader is asked")
        action = command.removeprefix("test:cluster:agent:")
        self.commands.append((action, f"{agent_type}:{index}"))
        if action == "cancel":
            self.rows = [row for row in self.rows if row["agentId"] != f"{agent_type}:{index}"]
        elif agent_type == scenarios.PINNED_AGENT_TYPE:
            host = self.pinned_nodes.pop(0) if self.pinned_nodes is not None else self.least_taken()
            self.rows.append(pinned(index, host, "started" if host else "unplaced"))
        else:
            host = next((node for node, ram in (("s1", 10), ("s2", 4)) if ram - 2 * self.ballasts(node) >= 2), None)
            self.rows.append(ballast(index, host, "started" if host else "unplaced"))
        return True

    def least_taken(self):
        """The node with a free slot whose share of slots taken stays the smallest with one more."""
        taken = [(self.live(node), slots, node) for node, slots in (("s1", 64), ("s2", 64))]
        open_nodes = [((live + 1) / slots, live, node) for live, slots, node in taken if slots - live >= 1]
        return min(open_nodes)[2] if open_nodes else None

    def live(self, node):
        return sum(1 for row in self.rows if row["nodeId"] == node and row["state"] in scenarios.LIVE_PLACEMENT_STATES)

    def ballasts(self, node):
        return sum(1 for row in self.rows if row["nodeId"] == node and row["agentType"] == scenarios.BALLAST_AGENT_TYPE)

    def wait_until(self, predicate, _timeout, desc):
        views = self.views()
        if predicate(views):
            return views
        raise scenarios.ScenarioTimeout(f"the table never shows: {desc}")

    def asked(self, action, agent_type):
        return [agent_id for did, agent_id in self.commands
                if did == action and agent_id.startswith(agent_type + ":")]

    # ------------------------------------------------------------------ picture

    def test_picture_counts_everybodys_ballast_against_the_declared_ram(self):
        self.rows = [ballast("3", "s1"), ballast("workload-ram-0", "s1", "placing"), pinned("workload-pin-0", "s1"),
                     record(scenarios.WORKER_AGENT_TYPE, "0", "s1"), record("hilos_backup", None, "s2"),
                     ballast("workload-ram-1", None, "unplaced")]
        seen = workload.picture(scenarios)
        self.assertEqual(LEADER, seen["leader"])
        self.assertEqual({
            "s1": {"slots": 64, "ram": 10, "live": 4, "ballast": 2, "fleet": 1, "free_slots": 60, "free_ram": 6},
            "s2": {"slots": 64, "ram": 4, "live": 1, "ballast": 0, "fleet": 0, "free_slots": 63, "free_ram": 4},
        }, seen["nodes"])
        self.assertEqual({
            "ram": {"hilos_probe_ballast:workload-ram-0": {"nodeId": "s1", "state": "placing"},
                    "hilos_probe_ballast:workload-ram-1": {"nodeId": None, "state": "unplaced"}},
            "pin": {"hilos_probe_pinned:workload-pin-0": {"nodeId": "s1", "state": "started"}},
        }, seen["own"])
        self.assertEqual(["hilos_probe_ballast:workload-ram-1"], list(seen["waiting"]))
        self.assertEqual([{}, {"ram": {"cost": 2, "free": 0}}],
                         [refusal["shortfalls"] for refusal in seen["waiting"]["hilos_probe_ballast:workload-ram-1"]])
        self.assertEqual(seen, json.loads(json.dumps(seen)))

    def test_a_record_is_own_by_its_type_and_its_whole_index(self):
        self.rows = [ballast("workload-ram-3", "s1"), pinned("workload-pin-12", "s1"),
                     ballast("3", "s1"), ballast("catalog-admin-3", "s1"), ballast("waiting-0f3a", "s1"),
                     ballast("workload-x-ram-3", "s1"), ballast("workload-ram-3-late", "s1"),
                     ballast("workload-pin-3", "s1"), pinned("workload-ram-3", "s1"),
                     record(scenarios.WORKER_AGENT_TYPE, "workload-ram-3", "s1"), record("hilos_backup", None, "s1")]
        self.assertEqual({"ram": ["hilos_probe_ballast:workload-ram-3"], "pin": ["hilos_probe_pinned:workload-pin-12"]},
                         {kind: list(rows) for kind, rows in workload.picture(scenarios)["own"].items()})
        self.assertEqual(["hilos_probe_ballast:workload-x-ram-3"],
                         list(workload.picture(scenarios, "workload-x")["own"]["ram"]))

    def test_fits_asks_ram_of_the_ballast_alone(self):
        seen = {"nodes": {"roomy": {"free_slots": 1, "free_ram": 2}, "short of ram": {"free_slots": 1, "free_ram": 1},
                          "out of slots": {"free_slots": 0, "free_ram": 10}}}
        self.assertEqual({"roomy": [True, True, True], "short of ram": [True, True, False],
                          "out of slots": [False, False, False]},
                         {node: [workload.fits(seen, node, kind) for kind in ("slot", "pin", "ram")]
                          for node in seen["nodes"]})

    # ----------------------------------------------------------- ask and cancel

    def test_cleanup_cancels_its_own_alone_and_the_waiting_one_first(self):
        strangers = [ballast("3", "s1"), ballast("other-ram-0", None, "unplaced"), pinned("other-pin-0", "s2"),
                     record(scenarios.WORKER_AGENT_TYPE, "0", "s1"), record("hilos_backup", None, "s2")]
        self.rows = [ballast("workload-ram-0", "s1"), ballast("workload-ram-7", None, "unplaced"),
                     pinned("workload-pin-0", "s2", "placing"), *strangers]
        workload.cleanup(scenarios)
        self.assertEqual([("cancel", "hilos_probe_ballast:workload-ram-7"),
                          ("cancel", "hilos_probe_ballast:workload-ram-0"),
                          ("cancel", "hilos_probe_pinned:workload-pin-0")], self.commands)
        self.assertEqual(strangers, self.rows)

    def test_cleanup_does_not_take_a_lost_leader_for_an_empty_table(self):
        self.rows = [ballast("workload-ram-0", "s1")]
        leaderless = {node: {"consensusRole": "follower", "lifecycleState": "Slave"} for node in CAPABILITIES}
        with patch.object(scenarios, "inspect_all", side_effect=[self.views()]), \
                patch.object(self, "views", return_value=leaderless), \
                self.assertRaisesRegex(scenarios.ScenarioTimeout, "no placement and no refusal of workload left"):
            workload.cleanup(scenarios)

    def test_want_takes_the_lowest_number_no_record_holds(self):
        self.rows = [ballast("workload-ram-0", "s1"), ballast("workload-ram-2", None, "unplaced"),
                     pinned("workload-pin-1", "s1"), ballast("other-ram-1", "s2")]
        self.assertEqual("hilos_probe_ballast:workload-ram-1", workload.want(scenarios, "ram"))
        self.assertEqual("hilos_probe_pinned:workload-pin-0", workload.want(scenarios, "pin"))
        self.assertEqual("hilos_probe_ballast:other-ram-0", workload.want(scenarios, "ram", "other"))
        self.assertEqual(["place"] * 3, [action for action, _ in self.commands])

    def test_release_takes_the_lowest_number_started_on_the_node(self):
        self.rows = [ballast("workload-ram-0", "s1"), ballast("workload-ram-1", "s2", "placing"),
                     ballast("workload-ram-10", "s2"), ballast("workload-ram-9", "s2"), ballast("3", "s2")]
        self.assertEqual("hilos_probe_ballast:workload-ram-9", workload.release(scenarios, "s2"))
        self.assertEqual([("cancel", "hilos_probe_ballast:workload-ram-9")], self.commands)

    def test_release_refuses_a_node_without_a_ballast_of_its_own(self):
        self.rows = [ballast("workload-ram-0", "s1"), ballast("3", "s2"), pinned("workload-pin-0", "s2")]
        with self.assertRaisesRegex(AssertionError, "s2 runs no ballast of workload to release"):
            workload.release(scenarios, "s2")
        self.assertEqual([], self.commands)

    # ------------------------------------------------------------------ prepare

    def test_prepare_clears_what_was_left_and_asks_for_the_places_free(self):
        self.rows = [ballast("workload-ram-5", "s2"), ballast("workload-ram-6", None, "unplaced"), ballast("3", "s1")]
        laid = workload.prepare(scenarios)
        self.assertEqual([("cancel", "hilos_probe_ballast:workload-ram-6"),
                          ("cancel", "hilos_probe_ballast:workload-ram-5")], self.commands[:2])
        # The foreign ballast is one ahead of s2: one probe to level them, and one more to each.
        self.assertEqual([f"hilos_probe_pinned:workload-pin-{number}" for number in range(3)],
                         self.asked("place", scenarios.PINNED_AGENT_TYPE))
        # Ten of ram less the foreign ballast's two, and four: four places and two.
        self.assertEqual([f"hilos_probe_ballast:workload-ram-{number}" for number in range(6)],
                         self.asked("place", scenarios.BALLAST_AGENT_TYPE))
        self.assertEqual({"s1": 0, "s2": 0}, {node: row["free_ram"] for node, row in laid["nodes"].items()})
        self.assertEqual({}, laid["waiting"])
        self.assertIn(ballast("3", "s1"), self.rows)

    def test_prepare_levels_the_nodes_when_all_the_work_stands_on_one(self):
        self.rows = [record(scenarios.WORKER_AGENT_TYPE, str(index), "s2") for index in range(32)]
        laid = workload.prepare(scenarios)
        self.assertEqual([f"hilos_probe_pinned:workload-pin-{number}" for number in range(34)],
                         self.asked("place", scenarios.PINNED_AGENT_TYPE))
        # Thirty-two level s1 with s2, and the next two go one to each.
        self.assertEqual(["s1"] * 33 + ["s2"], [row["nodeId"] for row in laid["own"]["pin"].values()])
        self.assertEqual([f"hilos_probe_ballast:workload-ram-{number}" for number in range(7)],
                         self.asked("place", scenarios.BALLAST_AGENT_TYPE))
        self.assertEqual({"s1": 5, "s2": 2}, {node: row["ballast"] for node, row in laid["nodes"].items()})
        self.assertEqual({}, laid["waiting"])

    def test_prepare_caps_pinned_asks_at_the_free_slots(self):
        self.rows = [record(scenarios.WORKER_AGENT_TYPE, str(index), "s2") for index in range(64)]
        with self.assertRaisesRegex(AssertionError, r"64 pinned probes of workload left \['s2'\] without one: \{"):
            workload.prepare(scenarios)
        self.assertEqual([f"hilos_probe_pinned:workload-pin-{number}" for number in range(64)],
                         self.asked("place", scenarios.PINNED_AGENT_TYPE))
        self.assertEqual([], [row for row in self.rows if row["state"] == "unplaced"])
        self.assertEqual([], self.asked("place", scenarios.BALLAST_AGENT_TYPE))

    def test_prepare_takes_no_slots_off_the_free_ones_for_a_node_over_its_stock(self):
        self.rows = [record(scenarios.WORKER_AGENT_TYPE, str(index), "s2") for index in range(66)]
        with self.assertRaisesRegex(AssertionError, r"64 pinned probes of workload left \['s2'\] without one: \{"):
            workload.prepare(scenarios)
        self.assertEqual(64, len(self.asked("place", scenarios.PINNED_AGENT_TYPE)))

    def test_prepare_asks_for_nothing_where_no_node_declares_a_stock(self):
        with patch.dict(CAPABILITIES, {"s1": ["worker"], "s2": ["worker"]}):
            laid = workload.prepare(scenarios)
        self.assertEqual({}, laid["nodes"])
        self.assertEqual([], self.commands)

    def test_prepare_gives_up_on_a_node_the_policy_never_picks(self):
        self.pinned_nodes = ["s1", "s1"]
        with self.assertRaisesRegex(AssertionError, r"2 pinned probes of workload left \['s2'\] without one: \{"):
            workload.prepare(scenarios)
        self.assertEqual(2, len(self.asked("place", scenarios.PINNED_AGENT_TYPE)))
        self.assertEqual([], self.asked("place", scenarios.BALLAST_AGENT_TYPE))

    # ----------------------------------------------------------------- scenario

    def test_a_failure_of_the_scenario_carries_the_picture_and_stays_a_timeout(self):
        timeout = scenarios.ScenarioTimeout("timed out waiting for the workload")
        with patch.object(scenarios, "wait_converge"), \
                patch.object(scenarios, "fleet_started", return_value=True), \
                patch.object(workload, "prepare", side_effect=timeout), \
                self.assertRaises(scenarios.ScenarioTimeout) as caught:
            workload.scenario_63_workload_leaves_the_stand_as_found(scenarios)
        self.assertIs(timeout, caught.exception)
        self.assertRegex(str(caught.exception), r'^timed out waiting for the workload\n.*"leader": "m1"')


if __name__ == "__main__":
    unittest.main()
