"""The temporary master's block and its return, against a stand kept in memory, without docker."""

import contextlib
import copy
import io
import tempfile
import unittest
from dataclasses import replace
from pathlib import Path
from unittest.mock import patch

import control
import scenarios
import temporary_master
from test_stand_temporary_master import parsed_stand, temporary_master_config

DECLARED = ["m1", "m2", "m3", "s1", "s2"]
MARKER = "0123456789abcdef" * 2


def stand_of_five(logs):
    """Three masters and two slaves, with the stranger and the temporary master beside them."""
    config = temporary_master_config()
    services = config["services"]
    for index, (node, pattern) in enumerate((("m2", "m1"), ("m3", "m1"), ("s2", "s1"))):
        spec = copy.deepcopy(services[f"example-{pattern}"])
        spec["container_name"] = f"example-{node}-c"
        spec["environment"].update(CLUSTER_NODE_ID=node, CLUSTER_NODE_NAME=node)
        spec["networks"]["nodes"]["ipv4_address"] = f"192.0.2.{20 + index}"
        services[f"example-{node}"] = spec
    stand = parsed_stand(config)
    return replace(stand, temporary_master=replace(stand.temporary_master, log_dir=logs))


class TemporaryMasterTest(unittest.TestCase):
    """What the block waits for, what it refuses and how it returns the stand."""

    def setUp(self):
        logs = tempfile.TemporaryDirectory()
        self.addCleanup(logs.cleanup)
        self.logs = Path(logs.name)
        self.stand = stand_of_five(self.logs)
        # bind() writes the module's globals, so the test puts back what it found there.
        bound = {name: getattr(scenarios, name) for name in (
            "STAND", "MASTERS", "SLAVES", "ALL_NODES", "STRANGER", "STRANGER_IP", "SLAVE_RAM",
            "SLAVE_WORK_GRACE_SEC", "BALLAST_ASKED")}
        self.addCleanup(lambda: [setattr(scenarios, name, value) for name, value in bound.items()])
        scenarios.bind(self.stand)

        self.raised = False
        self.start_of = {node: f"start-{node}" for node in [*DECLARED, "m4"]}
        self.voters = ["m1", "m2", "m3"]
        self.voting = set(self.voters)
        self.codes = {"up": 0, "down": 0}
        self.actions = []
        # Changes of the stand, one before each poll of the next wait.
        self.changes = []
        self.polls = 0
        for target, name, effect in ((scenarios, "inspect_all", self.views),
                                     (scenarios, "wait_until", self.wait_until),
                                     (scenarios, "db_sql", lambda _sql: MARKER),
                                     (scenarios, "fleet_started", lambda _views: True),
                                     (scenarios, "fleet_rows_where_read", lambda _views: True),
                                     (control, "temporary_master", self.command),
                                     (control, "as_it_stands", self.as_it_stands)):
            self.enterContext(patch.object(target, name, side_effect=effect))

    # ------------------------------------------------------------ the stand in memory

    def command(self, stand, action, _prog):
        self.assertIs(self.stand, stand, "the declared stand is raised and returned, not its copy")
        self.actions.append(action)
        if self.codes[action] == 0:
            self.raised = action == "up"
            for name in control.CLUSTER_STATE_FILES:
                (self.logs / name).unlink(missing_ok=True)
            if self.raised:
                (self.logs / "voter-set.state.json").write_text("{}")
        return self.codes[action]

    def as_it_stands(self, stand):
        return stand.with_temporary_master() if self.raised else stand

    def views(self):
        nodes = [*DECLARED, *(["m4"] if self.raised else [])]
        record = {"number": 1, "changeId": None, "term": 1,
                  "voters": [{"nodeId": node, "fileId": f"{index:032x}"} for index, node in enumerate(self.voters, 1)]}
        roster = [{"nodeId": node, "role": "slave" if node in ("s1", "s2") else "master", "online": True,
                   "start": self.start_of[node], "placementMode": {"mode": "open", "revision": 0, "confirmed": True}}
                  for node in nodes]
        return {node: {"consensusRole": "leader" if node == "m1" else "follower",
                       "lifecycleState": "MasterLeader" if node == "m1" else "MasterFollowerOrCandidate",
                       "leaderId": "m1", "hasVote": node in self.voting, "voterSet": copy.deepcopy(record),
                       "quorumSize": len(self.voters) // 2 + 1, "nodes": copy.deepcopy(roster), "placements": []}
                for node in nodes}

    def wait_until(self, predicate, _timeout, desc):
        for change in [lambda: None, *self.changes]:
            change()
            self.polls += 1
            views = self.views()
            if predicate(views):
                self.changes = []
                return views
        raise scenarios.ScenarioTimeout(f"never seen: {desc}")

    def assert_returned(self):
        self.assertEqual(["up", "down"], self.actions)
        self.assertIs(self.stand, scenarios.STAND)
        self.assertEqual(DECLARED, scenarios.ALL_NODES)
        self.assertEqual(["m1", "m2", "m3"], scenarios.MASTERS)

    # ---------------------------------------------------------------------- the block

    def test_the_block_counts_the_master_and_the_stand_is_returned_after_it(self):
        with temporary_master.fourth_master(scenarios) as node:
            self.assertEqual("m4", node)
            self.assertEqual(["m1", "m2", "m3", "m4"], scenarios.MASTERS)
            self.assertEqual(["m1", "m2", "m3", "m4", "s1", "s2"], scenarios.ALL_NODES)
            self.assertEqual(["up"], self.actions)
        self.assert_returned()

    def test_a_failure_of_the_block_is_raised_as_it_was_after_the_return(self):
        for failure in (AssertionError("broken"), scenarios.ScenarioTimeout("late"), KeyboardInterrupt()):
            with self.subTest(failure=type(failure).__name__):
                self.actions.clear()
                with self.assertRaises(type(failure)) as caught:
                    with temporary_master.fourth_master(scenarios):
                        raise failure
                self.assertIs(failure, caught.exception)
                self.assert_returned()

    def test_a_master_that_never_gets_ready_is_cleaned_up_without_entering_the_block(self):
        self.start_of["s2"] = "start-s2"
        unready = {"starts": lambda: self.start_of.update(s2=None),
                   "up": lambda: self.codes.update(up=17)}
        for name, (change, error, said) in {
                "a start the leader does not know": (unready["starts"], scenarios.ScenarioTimeout,
                                                     "still missing: the start of s2"),
                "a refused start": (unready["up"], AssertionError, r"could not raise m4 \(exit 17\)")}.items():
            with self.subTest(name):
                self.actions.clear()
                before = temporary_master.picture(scenarios)
                change()
                with patch.object(temporary_master, "picture", return_value=before), \
                        self.assertRaisesRegex(error, said):
                    with temporary_master.fourth_master(scenarios):
                        self.fail("the block was entered")
                self.assert_returned()
                self.start_of["s2"], self.codes["up"] = "start-s2", 0

    def test_a_failed_return_keeps_the_first_error_and_stops_the_matrix(self):
        self.codes["down"] = 23

        def broken():
            with temporary_master.fourth_master(scenarios):
                raise AssertionError("the block broke first")

        said = io.StringIO()
        matrix = [scenarios.Scenario("1 broken", broken, scenarios.Need()),
                  scenarios.Scenario("2 never run", lambda: self.fail("the matrix went on"), scenarios.Need())]
        with patch.object(scenarios, "SCENARIOS", matrix), contextlib.redirect_stdout(said):
            self.assertEqual(1, scenarios.run_matrix(self.stand, [1, 2]))
        self.assert_returned()
        self.assertIn("  FAIL: the block broke first\n  FATAL: stand unusable: m4 was not cleaned up: "
                      "temporary-master down answered 23\n", said.getvalue())
        self.assertIn("0/1 scenarios passed", said.getvalue())

        self.codes["down"] = 0
        with patch.object(scenarios, "fleet_started", return_value=False), \
                self.assertRaisesRegex(scenarios.StandUnusable, "still missing: the ordinary fleet") as unusable:
            with temporary_master.fourth_master(scenarios):
                pass
        self.assertIsNone(unusable.exception.original)

    # --------------------------------------------------------------------- the checks

    def joined(self):
        """The picture of the declared stand, and the stand with its temporary master raised."""
        before = temporary_master.picture(scenarios)
        self.command(self.stand, "up", "")
        scenarios.bind(self.stand.with_temporary_master())
        return before

    def test_an_unknown_start_is_waited_for_and_another_one_is_refused(self):
        before = self.joined()
        self.start_of["m2"] = None
        self.assertEqual(["the start of m2"], temporary_master._not_joined(scenarios, before, self.views()))
        self.changes = [lambda: self.start_of.update(m2="start-m2")]
        self.polls = 0
        temporary_master._wait(scenarios, lambda v: temporary_master._not_joined(scenarios, before, v), "joined")
        self.assertEqual(2, self.polls)
        self.start_of["m2"] = "another"
        with self.assertRaisesRegex(AssertionError, r"\['m2'\] restarted beside m4"):
            temporary_master._not_joined(scenarios, before, self.views())

    def test_the_way_in_refuses_a_vote_and_another_record_and_waits_for_the_rest(self):
        before = self.joined()
        self.assertEqual([], temporary_master._not_joined(scenarios, before, self.views()))
        self.voting.add("m4")
        with self.assertRaisesRegex(AssertionError, "m4 has a vote or leads outside the voter set"):
            temporary_master._not_joined(scenarios, before, self.views())
        self.voting.remove("m4")
        self.voters = ["m1", "m2", "m3", "m4"]
        with self.assertRaisesRegex(AssertionError, "m1 reports voter record .*'m4'.*, it was "):
            temporary_master._not_joined(scenarios, before, self.views())
        self.voters = ["m1", "m2", "m3"]

        views = self.views()
        next(row for row in views["m1"]["nodes"] if row["nodeId"] == "m4")["placementMode"]["confirmed"] = False
        views["m4"]["voterSet"] = None
        missing = temporary_master._not_joined(scenarios, before, views)
        self.assertEqual(2, len(missing), missing)
        self.assertRegex(missing[0], "m4 online as a master that confirmed the open mode, m1 says .*'confirmed': False")
        self.assertEqual("the voter record of m1 on m4", missing[1])
        (self.logs / "voter-set.state.json").unlink()
        self.assertEqual(["voter-set.state.json of m4 on the disk"],
                         temporary_master._not_joined(scenarios, before, self.views()))

    def test_the_return_is_not_over_while_anything_of_the_temporary_master_is_left(self):
        before = temporary_master.picture(scenarios)

        def missing(views=None):
            return temporary_master._not_as_declared(scenarios, before, views or self.views())

        self.assertEqual([], missing())
        views = self.views()
        views["s1"]["nodes"].append({"nodeId": "m4", "online": False})
        self.assertRegex("; ".join(missing(views)), r"^s1 sees the nodes \{.*'m4': False\}, not \[[^;]*$")
        self.voters = ["m1", "m2", "m3", "m4"]
        self.assertEqual([f"{node} names the voters {self.voters}, not {self.voters[:3]}" for node in DECLARED],
                         missing())
        self.voters = ["m1", "m2", "m3"]
        self.voting.remove("m3")
        self.assertEqual(["m3 says hasVote=False"], missing())
        self.voting.add("m3")

        for name in control.CLUSTER_STATE_FILES:
            with self.subTest(left=name):
                (self.logs / name).touch()
                self.assertEqual([f"['{name}'] of m4 gone"], missing())
                (self.logs / name).unlink()
        with patch.object(control, "as_it_stands", return_value=self.stand.with_temporary_master()):
            self.assertEqual(["the container of m4 gone"], missing())
        with patch.object(scenarios, "db_sql", return_value="f" * 32):
            self.assertEqual([f"the database marked {MARKER}, it answers '{'f' * 32}'"], missing())

    def test_a_stand_that_names_no_temporary_master_is_refused_the_scenario(self):
        scenario = next(scenario for scenario in scenarios.SCENARIOS if scenario.number == 64)
        self.assertIsNone(scenarios.unmet_need(self.stand, scenario))
        self.assertEqual("it needs a temporary master, the stand names none",
                         scenarios.unmet_need(replace(self.stand, temporary_master=None), scenario))


if __name__ == "__main__":
    unittest.main()
