"""UTC log timestamps and their scenario consumers, without a cluster or external I/O."""

from contextlib import ExitStack, redirect_stdout
from io import StringIO
import json
import os
from pathlib import Path
from tempfile import TemporaryDirectory
import time
from types import SimpleNamespace
import unittest
from datetime import datetime, timedelta, timezone
from unittest.mock import Mock, patch

import browser
import control
import delivery
import scenarios


class LogTimeTest(unittest.TestCase):
    """Disk stamps have exactly three millisecond digits and an explicit UTC Z."""

    def test_canonical_stamp_preserves_the_utc_instant_and_milliseconds(self):
        moment = scenarios.log_time("2026-01-01T00:00:00.123Z")
        self.assertEqual(datetime(2026, 1, 1, 0, 0, 0, 123000, tzinfo=timezone.utc), moment)
        self.assertIs(timezone.utc, moment.tzinfo)
        self.assertEqual(1767225600.123, moment.timestamp())

    def test_host_timezone_does_not_change_the_instant(self):
        for zone in ("UTC0", "EST5EDT", "JST-9"):
            with self.subTest(zone=zone):
                try:
                    with patch.dict(os.environ, {"TZ": zone}):
                        time.tzset()
                        moment = scenarios.log_time("2026-01-01T00:00:00.123Z")
                        self.assertEqual(1767225600.123, moment.timestamp())
                        self.assertIs(timezone.utc, moment.tzinfo)
                finally:
                    time.tzset()

    def test_noncanonical_stamps_are_rejected(self):
        for stamp in ("2026-01-01 00:00:00.123", "2026-01-01T00:00:00.123",
                      "2026-01-01T00:00:00.123+00:00", "2026-01-01T01:00:00.123+01:00",
                      "2026-01-01T00:00:00Z", "2026-01-01T00:00:00.1Z",
                      "2026-01-01T00:00:00.12Z", "2026-01-01T00:00:00.1234Z",
                      "2026-01-01T00:00:00.123456Z", "2026-1-01T00:00:00.123Z",
                      "2026-01-01T00:00:00.123z", "2026-01-01T00:00:00.123Z\n"):
            with self.subTest(stamp=stamp), self.assertRaises(ValueError):
                scenarios.log_time(stamp)

    def test_impossible_calendar_date_is_rejected(self):
        with self.assertRaises(ValueError):
            scenarios.log_time("2026-02-30T00:00:00.123Z")

    def test_probe_link_cut_requires_hold_to_finish_before_done_within_one_millisecond(self):
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        cut = scenarios.log_time("2026-01-01T00:00:00.100Z")
        hold = scenarios.PROBE_PING_FINISHED_HOLD.search(
            "[2026-01-01T00:00:03.123Z] Probe ping check hold finished [epochUs=1767225603123400]")
        done = scenarios.PROBE_PING_ENDED.search(
            "[2026-01-01T00:00:03.123Z] Probe ping check ended: done [epochUs=1767225603123500]")
        hold_at = scenarios.probe_event_time(hold["epoch_us"])
        done_at = scenarios.probe_event_time(done["epoch_us"])
        scenarios.assert_probe_link_cut_order("check", taken, cut, hold_at, done_at)
        with self.assertRaisesRegex(AssertionError, "link cut order for check"):
            scenarios.assert_probe_link_cut_order("check", taken, cut, done_at, hold_at)

    def test_probe_worker_death_order_accepts_disjoint_and_touching_intervals(self):
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        request_start = scenarios.probe_event_time(1767225600123400)
        loss = scenarios.log_time("2026-01-01T00:00:00.124Z")
        for request_end_us, outcome_us in ((1767225600123500, 1767225600126000),
                                           (1767225600124000, 1767225600125000)):
            with self.subTest(request_end_us=request_end_us, outcome_us=outcome_us):
                scenarios.assert_probe_worker_death_order(
                    "check", taken, request_start, scenarios.probe_event_time(request_end_us),
                    loss, scenarios.probe_event_time(outcome_us))

    def test_probe_worker_loss_millisecond_must_end_before_the_outcome(self):
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        request_start = scenarios.probe_event_time(1767225600123400)
        request_end = scenarios.probe_event_time(1767225600123500)
        loss = scenarios.log_time("2026-01-01T00:00:00.124Z")
        with self.assertRaisesRegex(AssertionError, "unknown preceded daemon loss"):
            scenarios.assert_probe_worker_death_order(
                "check", taken, request_start, request_end, loss, scenarios.probe_event_time(1767225600123999))
        for outcome_us in (1767225600124000, 1767225600124999):
            with self.subTest(outcome_us=outcome_us):
                with self.assertRaisesRegex(AssertionError, "order not proven: unknown falls within"):
                    scenarios.assert_probe_worker_death_order(
                        "check", taken, request_start, request_end, loss, scenarios.probe_event_time(outcome_us))

    def test_probe_worker_loss_rejects_a_millisecond_ending_before_the_request(self):
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        request_start = scenarios.probe_event_time(1767225600123400)
        request_end = scenarios.probe_event_time(1767225600123500)
        loss = scenarios.log_time("2026-01-01T00:00:00.122Z")
        with self.assertRaisesRegex(AssertionError, "daemon loss preceded SIGKILL"):
            scenarios.assert_probe_worker_death_order(
                "check", taken, request_start, request_end, loss, scenarios.probe_event_time(1767225600125000))

    def test_probe_worker_death_rejects_independent_loss_and_outcome_during_send_interval(self):
        # Descheduling before the syscall can leave both events inside the send bounds.
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        request_start = scenarios.probe_event_time(1767225600123400)
        loss = scenarios.log_time("2026-01-01T00:00:00.124Z")
        unknown = scenarios.probe_event_time(1767225600125027)
        request_end = scenarios.probe_event_time(1767225600126000)
        with self.assertRaisesRegex(AssertionError, "order not proven: SIGKILL and daemon loss intervals overlap"):
            scenarios.assert_probe_worker_death_order("check", taken, request_start, request_end, loss, unknown)

    def test_probe_worker_death_cannot_prove_order_with_late_post_send_reading(self):
        taken = scenarios.log_time("2026-01-01T00:00:00.000Z")
        request_start = scenarios.probe_event_time(1767225600123400)
        loss = scenarios.log_time("2026-01-01T00:00:00.124Z")
        request_end = scenarios.probe_event_time(1767225600124001)
        unknown = scenarios.probe_event_time(1767225600125027)
        with self.assertRaisesRegex(AssertionError, "order not proven: SIGKILL and daemon loss intervals overlap"):
            scenarios.assert_probe_worker_death_order("check", taken, request_start, request_end, loss, unknown)

    def test_agent_start_prefix_preserves_each_matching_moment(self):
        text = ("[2026-10-24T16:10:11.123Z] [INFO] Agent 'hilos_i18n_library' started on worker #2\n"
                "[2026-10-24T16:10:11.456Z] Agent 'hilos_probe_fleet:0' started on worker #3\n"
                "[2026-10-24T16:10:12.123Z] Agent 'hilos_i18n_library' started on worker #4\n")
        self.assertEqual([datetime(2026, 10, 24, 16, 10, 11, 123000, tzinfo=timezone.utc),
                          datetime(2026, 10, 24, 16, 10, 12, 123000, tzinfo=timezone.utc)],
                         scenarios.started_on_worker_at(text, "hilos_i18n_library"))

    def test_agent_stop_prefix_takes_only_its_own_stops_in_order(self):
        text = ("[2026-10-24T16:10:11.123Z] [INFO] Agent 'hilos_probe_fleet:0' stopped on worker #2\n"
                "[2026-10-24T16:10:11.234Z] Agent 'hilos_probe_fleet:0' started on worker #3\n"
                "[2026-10-24T16:10:11.456Z] Agent 'hilos_probe_fleet:1' stopped on worker #3\n"
                "[2026-10-24T16:10:12.123Z] Agent 'hilos_probe_fleet:0' stopped on worker #3\n")
        self.assertEqual([datetime(2026, 10, 24, 16, 10, 11, 123000, tzinfo=timezone.utc),
                          datetime(2026, 10, 24, 16, 10, 12, 123000, tzinfo=timezone.utc)],
                         scenarios.stopped_on_worker_at(text, "hilos_probe_fleet:0"))

    def test_placement_prefix_preserves_moments_and_destinations(self):
        text = ("[2026-10-24T16:10:11.123Z] [INFO] Placing agent 'hilos_probe_fleet:0' on node 's1'\n"
                "[2026-10-24T16:10:11.456Z] Placing agent 'hilos_probe_fleet:1' on node 's2'\n"
                "[2026-10-24T16:10:12.123Z] Placing agent 'hilos_probe_fleet:0' on node 'm2'\n")
        self.assertEqual([(datetime(2026, 10, 24, 16, 10, 11, 123000, tzinfo=timezone.utc), "s1"),
                          (datetime(2026, 10, 24, 16, 10, 12, 123000, tzinfo=timezone.utc), "m2")],
                         scenarios.placed_on_node_at(text, "hilos_probe_fleet:0"))

    def test_consensus_and_fence_moments_compare_with_placement_and_start(self):
        text = ("[2026-10-24T16:10:11.120Z] Consensus: won term 7 with 2 votes of the 3 masters\n"
                "[2026-10-24T16:10:11.121Z] Consensus: lost leadership held in term 7: quorum lost\n"
                "[2026-10-24T16:10:11.122Z] WARNING: Self-fence: quorum lost, stopping 1 placed agent(s)\n"
                "[2026-10-24T16:10:11.123Z] WARNING: Self-fence: placing leader 'm1' stopped leading, "
                "stopping 1 placed agent(s)\n"
                "[2026-10-24T16:10:11.124Z] Placing agent 'hilos_probe_fleet:0' on node 'm2'\n"
                "[2026-10-24T16:10:11.125Z] Agent 'hilos_probe_fleet:0' started on worker #2\n")
        won, lost, quorum, released = [scenarios.log_time(pattern.search(text).group(1)) for pattern in (
            scenarios.CONSENSUS_WON_TERM, scenarios.LEADERSHIP_LOST_ON_QUORUM,
            scenarios.QUORUM_FENCE_FIRED, scenarios.RELEASE_FENCE_FIRED)]
        placed, node = scenarios.placed_on_node_at(text, "hilos_probe_fleet:0")[0]
        started = scenarios.started_on_worker_at(text, "hilos_probe_fleet:0")[0]
        self.assertEqual("m2", node)
        self.assertTrue(won < lost < quorum < released < placed < started)
        self.assertEqual(0.002, (released - lost).total_seconds())
        self.assertEqual(0.003, (started - quorum).total_seconds())
        self.assertEqual(0.002, (started - released).total_seconds())


class RotationLifeTest(unittest.TestCase):
    """Holder replay spans rotation, but never revives an older daemon or worker."""

    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.node = SimpleNamespace(log_file=self.root / "daemon.log")

    def write(self, name, text):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")
        return path

    @staticmethod
    def lines(*events):
        return "".join(f"[2026-11-07T02:59:38.461Z] [INFO] {event}\n" for event in events)

    def workers(self):
        return delivery.active_workers(control.node_log(self.node, incarnation=True))

    def test_archive_start_and_current_tail_find_the_real_holder(self):
        self.write("archive/2026-11-07-03-00-04Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'hilos_logs' started on worker #8"))
        current = self.write("daemon.log", self.lines("Late ordinary event"))
        self.assertEqual({}, delivery.active_workers(control.node_log(self.node)))
        self.assertEqual({"hilos_logs": 8}, self.workers())
        self.assertEqual(current.read_text(), control.node_log(self.node, 0))
        stand = SimpleNamespace(members={"m2": self.node})
        controller = delivery.DeliveryController(stand, self.root, "rotation", "m1", 1)
        captured = object()
        with patch.object(controller, "stable_views"), \
                patch.object(control, "worker_process", return_value=captured) as worker, \
                patch.object(controller, "process_state", return_value={"state": "S"}):
            self.assertIs(captured, controller.locate("hilos_logs"))
        worker.assert_called_once_with(stand, "m2", 8)

    def test_recover_polls_again_after_three_opens_lose_the_journal(self):
        previous = control.WorkerProcess("m2", "container", 2, 20, 100)
        replacement = control.WorkerProcess("m2", "container", 7, 70, 200)
        other = self.write("m1/daemon.log", self.lines("Daemon started with epoll"))
        members = {"m1": SimpleNamespace(log_file=other), "m2": self.node}
        stand = SimpleNamespace(members=members, masters=list(members), node=members.__getitem__)
        views = {node: {"leaderId": "m1", "term": 1} for node in members}
        controller = delivery.DeliveryController(stand, self.root, "rotation", "m1", 1)
        controller.killed = True
        controller.process = previous
        path = self.write("daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'hilos_logs' started on worker #2"))
        controller.mark = control.node_log_mark(self.node)
        with path.open("a") as stream:
            stream.write(self.lines("Worker #2 died hosting 1 agent(s): hilos_logs",
                                    "Agent 'hilos_logs' started on worker #7"))
        actual_open = Path.open
        attempts = []

        def open_after_rotation(file, *args, **kwargs):
            if file == path:
                attempts.append(file)
                if len(attempts) <= 3:
                    raise FileNotFoundError(file)
            return actual_open(file, *args, **kwargs)

        request = dict(runId="rotation", sequence=1, action="recover", agentId=delivery.FAULT_AGENT,
                       socketNode="m1")
        with patch.object(scenarios, "STAND", stand), patch.object(scenarios, "inspect_all", return_value=views), \
                patch.object(scenarios, "wait_converge", return_value=views), \
                patch.object(controller, "process_state", return_value={"state": "S"}), \
                patch.object(control, "worker_process", return_value=replacement) as worker, \
                patch.object(scenarios.time, "sleep", side_effect=[None]) as poll, \
                patch.object(Path, "open", open_after_rotation):
            reply = controller.dispatch(request)
        self.assertTrue(reply["ok"])
        self.assertTrue(controller.restored)
        self.assertEqual(replacement._asdict(), reply["worker"])
        self.assertEqual([path] * 4, attempts)
        poll.assert_called_once_with(scenarios.POLL_INTERVAL)
        worker.assert_called_once_with(stand, "m2", 7)

    def test_recover_times_out_when_the_current_journal_stays_incomplete(self):
        self.write("daemon.log", self.lines("Daemon started with epoll") + "interrupted")
        stand = SimpleNamespace(members={"m2": self.node})
        controller = delivery.DeliveryController(stand, self.root, "rotation", "m1", 1)
        with patch.object(controller, "stable_views"), patch.object(scenarios, "inspect_all", return_value={}), \
                patch.object(scenarios.time, "time", side_effect=[0, 0, scenarios.CONVERGE_TIMEOUT]), \
                patch.object(scenarios.time, "sleep"), self.assertRaises(scenarios.ScenarioTimeout):
            controller.recovered()

    def test_stop_restart_and_reused_worker_index_forget_old_holders(self):
        self.write("archive/2026-11-07-02-00-00Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'old' started on worker #1"))
        self.write("archive/2026-11-07-03-00-04Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'hilos_logs' started on worker #8"))
        cases = [
            (("Daemon stopped",), {}),
            (("Daemon stopped after a failure",), {}),
            (("Daemon started with epoll", "Agent 'new' started on worker #2"), {"new": 2}),
            (("Worker #8 died hosting hilos_logs",), {}),
            (("Worker #8 started [type=default]", "Agent 'new' started on worker #8"), {"new": 8}),
            (("Agent 'hilos_logs' stopped on worker #8",), {}),
        ]
        for events, expected in cases:
            with self.subTest(events=events):
                self.write("daemon.log", self.lines(*events))
                self.assertEqual(expected, self.workers())

    def test_batch_order_not_line_timestamps_and_latest_start_in_one_file(self):
        self.write("archive/2026-11-07-03-00-04Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'new' started on worker #2"))
        self.write("archive/2026-11-07-02-00-00Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'old' started on worker #1"))
        self.write("daemon.log", self.lines("Late event"))
        self.assertEqual({"new": 2}, self.workers())
        self.write("daemon.log", self.lines("Daemon started with epoll", "Agent 'first' started on worker #1",
                                            "Daemon started with epoll", "Agent 'last' started on worker #3"))
        self.assertEqual({"last": 3}, self.workers())

    def test_pending_staging_batch_and_completed_copy_are_read_once(self):
        batch = "2026-11-07-03-00-04Z/daemon.log"
        text = self.lines("Daemon started with epoll", "Agent 'hilos_logs' started on worker #8")
        staged = self.write("staging/" + batch, text)
        self.write("daemon.log", self.lines("Agent 'hilos_logs' stopped on worker #8"))
        self.assertEqual({}, self.workers())
        self.write("archive/" + batch, text)
        self.assertEqual(1, control.node_log(self.node, incarnation=True).count("Daemon started with epoll"))
        staged.unlink()
        self.assertEqual({}, self.workers())

    def test_missing_start_and_other_node_history_do_not_create_a_holder(self):
        self.write("other/archive/2026-11-07-03-00-04Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'foreign' started on worker #1"))
        self.write("archive/.incoming-2026-11-07-03-00-04Z/daemon.log", self.lines(
            "Daemon started with epoll", "Agent 'unfinished' started on worker #2"))
        self.write("daemon.log", self.lines("Agent 'hilos_logs' started on worker #8"))
        with self.assertRaises(control.JournalChanging):
            self.workers()

    def test_carrier_renames_batch_between_directory_listings(self):
        name = "2026-11-07-03-00-04Z"
        source = self.write(f"staging/{name}/daemon.log", self.lines("Daemon started with epoll",
                                                                    "Agent 'stock' started on worker #2"))
        archive = self.root / "archive"
        archive.mkdir()
        self.write("daemon.log", self.lines("Later event"))
        listing = Path.glob
        def move_before_listing(root, pattern):
            if root == archive and source.parent.exists():
                source.parent.rename(archive / name)
            return listing(root, pattern)
        with patch.object(Path, "glob", move_before_listing):
            self.assertEqual({"stock": 2}, self.workers())
        self.assertTrue((archive / name).is_dir())

    def test_cursor_follows_rotated_bytes_and_refuses_a_lost_segment(self):
        boot = self.lines("Daemon started with epoll")
        record = self.lines("Agent 'stock_library' started on worker #2")
        path = self.write("daemon.log", boot + record)
        mark = control.node_log_segments(self.node).parts
        batch = self.root / "staging" / "2026-11-07-03-00-04Z"
        batch.mkdir(parents=True)
        path.rename(batch / path.name)
        # The only start has a late clock reading but lies before the cursor.
        self.assertIsNone(browser._live_start(self.node, mark, "stock_library"))
        self.write("daemon.log", self.lines("Worker #2 started [type=agent]") + record)
        self.assertIsNotNone(browser._live_start(self.node, mark, "stock_library"))
        self.write("daemon.log", record.rstrip())
        with self.assertRaises(control.JournalChanging):
            browser._live_start(self.node, mark, "stock_library")
        self.write("daemon.log", boot + record)
        # The new life cannot substitute for the marked prefix, even on the same inode.
        (batch / path.name).write_text(boot + record.replace("#2", "#3"))
        with self.assertRaises(control.JournalChanging):
            browser._live_start(self.node, mark, "stock_library")
        (batch / path.name).unlink()
        with self.assertRaises(control.JournalChanging):
            browser._live_start(self.node, mark, "stock_library")

    def test_byte_offsets_and_inode_marks_keep_the_single_file_contract(self):
        self.write("archive/2026-11-07-03-00-04Z/daemon.log", self.lines("Daemon started with epoll"))
        current = self.write("daemon.log", "first é\n")
        mark = control.node_log_mark(self.node)
        self.assertEqual(len("first é\n".encode()), control.node_log_size(self.node))
        with current.open("a", encoding="utf-8") as stream:
            stream.write("tail\n")
        self.assertEqual("tail\n", control.node_log(self.node, mark.size))
        self.assertEqual("tail\n", control.node_log_since(self.node, mark))
        current.rename(self.root / "staging-old.log")
        self.write("daemon.log", "replacement\n")
        self.assertEqual("replacement\n", control.node_log_since(self.node, mark))
        current.unlink()
        self.assertEqual("", control.node_log_since(self.node, mark))
        with self.assertRaises(ValueError):
            control.node_log(self.node, 1, incarnation=True)


class FreezeReleaseEvidenceTest(unittest.TestCase):
    MASTERS = ("m1", "m2", "m3")
    SLAVES = ("s1", "s2")
    NODES = MASTERS + SLAVES
    LEADER = "m2"
    INITIATOR = "s2"
    ISOLATED = "s1"
    ORDINARY = "ordinary:1"
    LOCAL = "local"
    CONNECTED = "connected"
    PLACED = "placed:7"
    EPOCH = datetime(2026, 1, 1, tzinfo=timezone.utc)

    def setUp(self):
        contexts = ExitStack()
        self.addCleanup(contexts.close)
        self.output = contexts.enter_context(redirect_stdout(StringIO()))
        self.clock = 0
        self.operation = None
        self.open_nodes = set(self.NODES)
        self.linked = True
        self.route_actions = []
        self.opens = 0
        self.early_mend = False
        self.release_stalls = False
        self.restart_when = None
        self.launches = dict.fromkeys(self.NODES, 1)
        self.inodes = {node: index for index, node in enumerate(self.NODES, 1)}
        self.journals = {node: self.line("Daemon started with epoll") for node in self.NODES}
        self.agent_journals = {}
        self.work = {}
        self.stopped = {node: set() for node in self.NODES}
        self.early_resume = False
        self.local_start_offset = .005
        self.late_change = None
        self.cut_result = self.mend_result = self.enter_result = self.open_result = None
        self.normal_open_result = None
        self.partial_enter = None
        self.routes_blocked = False
        self.routes_unreadable = False
        self.mend_applies = True
        self.foreign = None
        self.no_inspect = None
        self.resume_missing = None
        self.move_ordinary = False
        self.route_checks = 0
        self.gate_reads = []
        self.inspect_island_routes = control.check_island_routes
        self.wait_for_worker_reports = scenarios.wait_worker_agent_reports
        contexts.enter_context(patch.object(scenarios, "time", SimpleNamespace(
            time=lambda: self.clock, monotonic=lambda: self.clock, sleep=self.advance)))
        contexts.enter_context(patch.multiple(
            scenarios, ALL_NODES=self.NODES, SLAVES=self.SLAVES, CONVERGE_TIMEOUT=2, FAILOVER_TIMEOUT=2,
            STAND=SimpleNamespace(node=lambda node: node), _scenario62_clock=self.clock_sample,
            inspect_all=self.mesh, protected_mode=self.snapshot, node_log_mark=self.log_mark,
            node_log_since=self.log_since, container_id=lambda node: node,
            agent_log=lambda node, agent: self.agent_journals.get((node, agent), ""),
            _daemon_hang_processes=self.processes,
            started_slave_placement=Mock(return_value={"nodeId": self.INITIATOR}),
            fleet_started=Mock(return_value=True), wait_worker_agent_reports=self.worker_reports))
        contexts.enter_context(patch.multiple(control, client=self.command, execute=self.routes,
                                              check_island_routes=self.check_routes,
                                              node_log=lambda node, **_: self.journals[node]))

    def advance(self, seconds):
        self.clock += seconds

    def clock_sample(self):
        return self.clock, self.EPOCH + timedelta(seconds=self.clock), self.clock

    def line(self, message):
        return f"[{self.clock_sample()[1].isoformat(timespec='milliseconds')[:-6]}Z] {message}\n"

    def log_mark(self, node):
        return control.LogMark(self.inodes[node], len(self.journals[node]))

    def log_since(self, node, mark):
        return self.journals[node][mark.size if mark.inode == self.inodes[node] else 0:]

    def agent_started(self, node, agent):
        key = (node, agent)
        kind = agent.split(":")[0]
        self.agent_journals[key] = self.agent_journals.get(key, "") + self.line(f"Agent started '{kind}'")

    def add_work(self):
        self.work[self.ORDINARY] = self.ISOLATED
        for node, agent in ((self.ISOLATED, self.ORDINARY), (self.ISOLATED, self.LOCAL),
                            (self.INITIATOR, self.CONNECTED)):
            self.start_worker(node, agent)

    def start_worker(self, node, agent):
        self.agent_started(node, agent)
        self.journals[node] += self.line(f"Agent '{agent}' started on worker #1")

    def resume(self, node):
        for agent in sorted(self.stopped[node]):
            host = self.work.get(agent) or node
            if agent != self.resume_missing:
                if (host, agent) != (self.ISOLATED, self.LOCAL) or self.local_start_offset >= 0:
                    self.agent_started(host, agent)
                self.advance(.005)
                self.journals[host] += self.line(f"Agent '{agent}' started on worker #1")
        self.stopped[node].clear()
        self.open_nodes.add(node)

    def mesh(self, nodes):
        peers = {self.LEADER: self.ISOLATED, self.ISOLATED: self.LEADER}
        views = {node: {"peerSessions": [{"nodeId": peers[node], "linked": self.linked,
                                         "sessionId": "new" if "mend" in self.route_actions else "original"}]
                        if node in peers else []}
                 for node in nodes}
        if self.LEADER not in views:
            return views
        views[self.LEADER].update(
            consensusRole="leader", lifecycleState="MasterLeader", term=5, hasQuorum=True,
            placements=[dict(agentId=agent, nodeId=host, state="started" if host else "unplaced")
                        for agent, host in self.work.items()],
            nodes=[{"nodeId": node, "online": True} for node in nodes])
        return views

    def snapshot(self, node):
        self.gate_reads.append(node)
        if self.operation and node == self.no_inspect:
            return None
        if node in self.open_nodes:
            return dict(rtMounted=True, phase="inactive", agentStartGateClosed=False, stoppedAgents=[])
        return dict(rtMounted=True, phase="active", agentStartGateClosed=True, stoppedAgents=sorted(self.stopped[node]),
                    operation="other" if node == self.foreign else self.operation,
                    initiatorNodeId=self.INITIATOR, initiatorAgentType="hilos_backup",
                    initiatorAgentIndex=None, startedAt=self.NODES.index(node) + 1)

    def processes(self, container):
        return {"masters": [{"pid": 7, "startTicks": str(self.launches[container]), "state": "S"}]}

    def worker_reports(self, expected, marks, event):
        self.wait_for_worker_reports(expected, marks, event)
        if event == "stopped" and self.late_change == "before cut":
            self.open_nodes.add(self.ISOLATED)
        if event == "started" and self.restart_when == "worker reports":
            # The evidence came from a new process even though it reused the same log.
            self.launches[self.ISOLATED] += 1
            self.journals[self.ISOLATED] += self.line("Daemon started with epoll")
        if event == "started" and self.late_change == "gate":
            self.open_nodes.discard(self.ISOLATED)
        if event == "started" and self.late_change == "link":
            self.linked = False
        if event == "started" and self.late_change == "placement":
            self.work[self.ORDINARY] = self.INITIATOR
        if event == "started" and self.late_change == "fleet":
            scenarios.fleet_started.return_value = False

    def check_routes(self, _stand, node):
        self.assertEqual(self.ISOLATED, node)
        self.route_checks += 1
        if self.routes_unreadable:
            return control.Outcome(1, "", "Docker could not read routes on m3")
        if self.routes_blocked:
            return control.Outcome(1, "", "cluster: blackhole routes remain to 172.20.0.2\n"
                                   "cluster: could not verify routes on m3\n")
        return control.Outcome(0, "", "")

    def routes(self, _stand, action, node):
        self.assertEqual(self.ISOLATED, node)
        self.route_actions.append(action)
        self.linked = action == "mend" and self.mend_applies
        self.routes_blocked = not self.linked
        if self.restart_when == action:
            self.launches[node] += 1
            self.journals[node] += self.line("Daemon started with epoll")
            if action == "mend":
                self.inodes[node] += 100
        if self.linked:
            self.advance(.025)
            self.journals[node] += self.line(f"Peer joined: {self.LEADER} role=master")
            self.advance(max(self.local_start_offset, 0))
        if self.linked and self.opens == 1 and not self.release_stalls:
            for peer in self.NODES:
                self.resume(peer)
        outcome = self.mend_result if action == "mend" else self.cut_result
        if isinstance(outcome, BaseException):
            raise outcome
        return outcome or control.Outcome(0, action, "")

    def command(self, _stand, node, action, *args):
        self.assertEqual(self.INITIATOR, node)
        if action == "test:backup:freeze-enter":
            self.operation, = args
            closing = self.NODES if self.partial_enter is None else self.partial_enter
            for peer in closing:
                self.open_nodes.discard(peer)
                for agent, worker in delivery.active_workers(self.journals[peer]).items():
                    self.stopped[peer].add(agent)
                    self.journals[peer] += self.line(f"Agent '{agent}' stopped on worker #{worker}")
            self.advance(.005)
            return self.enter_result or control.Outcome(0, "(phase: active)", "")
        self.assertEqual("test:backup:freeze-open", action)
        self.opens += 1
        if not self.linked:
            self.open_nodes.add(self.LEADER)
            if not self.release_stalls:
                if self.move_ordinary:
                    self.work[self.ORDINARY] = self.INITIATOR
                    self.agent_started(self.INITIATOR, self.ORDINARY)
                    self.journals[self.INITIATOR] += self.line(f"Agent '{self.ORDINARY}' started on worker #1")
                    self.stopped[self.ISOLATED].discard(self.ORDINARY)
                self.resume(self.INITIATOR)
            if self.early_resume:
                self.journals[self.ISOLATED] += self.line(f"Agent '{self.LOCAL}' started on worker #1")
            if self.local_start_offset < 0:
                self.agent_started(self.ISOLATED, self.LOCAL)
            if self.early_mend:
                # The link is already back, but the slave has not applied the release yet.
                self.linked = True
            if self.normal_open_result is not None:
                return self.normal_open_result
        else:
            for peer in self.NODES:
                self.resume(peer)
            if self.open_result is not None:
                return self.open_result
        return control.Outcome(0, "(phase: inactive)", "")

    def test_selecting_a_still_frozen_slave_after_early_mend_is_final(self):
        self.early_mend = True
        with self.assertRaisesRegex(AssertionError, "links restored before the local release gap was recorded"):
            scenarios.run_scenario("62 evidence", scenarios.recover_missed_freeze_release)
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertEqual(set(self.NODES), self.open_nodes)
        self.assertNotIn("before mend:", self.output.getvalue())

    def test_opening_only_during_emergency_cleanup_is_final(self):
        self.release_stalls = True
        with self.assertRaisesRegex(AssertionError, "all five opened after the one normal release") as failed:
            scenarios.run_scenario("62 evidence", scenarios.recover_missed_freeze_release)
        self.assertIs(type(failed.exception), scenarios.Scenario62StepFailure)
        self.assertIsInstance(failed.exception.__cause__, scenarios.ScenarioTimeout)
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(2, self.opens)
        self.assertEqual(set(self.NODES), self.open_nodes)
        log = self.output.getvalue()
        self.assertLess(log.index("proof failed before emergency cleanup"), log.index("emergency open requested"))
        self.assertIn("emergency cleanup complete", log)

    def test_replacement_daemon_cannot_supply_release_evidence(self):
        for restart_when in ("cut", "mend", "worker reports"):
            with self.subTest(restart_when=restart_when):
                self.restart_when = restart_when
                self.opens = 0
                self.route_actions.clear()
                log_start = self.output.tell()
                with self.assertRaisesRegex(AssertionError, r"s1 changed (?:its )?daemon"):
                    scenarios.run_scenario("62 evidence", scenarios.recover_missed_freeze_release)
                self.assertEqual(["cut", "mend"], self.route_actions)
                self.assertEqual(1, self.opens)
                self.assertIn("emergency cleanup complete", self.output.getvalue()[log_start:])

    def test_isolated_worker_must_follow_rejoin_but_connected_worker_can_start_before_mend(self):
        self.add_work()
        self.move_ordinary = True
        scenarios.recover_missed_freeze_release()
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertIn("all five confirmed their worker resumptions", self.output.getvalue())

    def test_isolated_start_before_rejoin_does_not_count_even_if_it_resumes_again(self):
        self.add_work()
        self.early_resume = True
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "s1 resumed work before peer restoration"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(1, self.opens)
        self.assertIn("emergency cleanup complete", self.output.getvalue())
        self.assertNotIn("step complete", self.output.getvalue())

    def test_isolated_start_order_is_required_even_with_a_post_rejoin_ack(self):
        for offset, expected in ((-.005, "resumed work before peer restoration"), (0, "resume order unproven")):
            with self.subTest(offset=offset):
                self.local_start_offset = offset
                self.open_nodes = set(self.NODES)
                self.journals = {node: self.line("Daemon started with epoll") for node in self.NODES}
                self.agent_journals.clear()
                self.route_actions.clear()
                self.opens = 0
                self.add_work()
                self.move_ordinary = True
                with self.assertRaisesRegex(scenarios.Scenario62StepFailure, expected):
                    scenarios.recover_missed_freeze_release()
                self.assertEqual(1, self.opens)
                self.assertIn("emergency cleanup complete", self.output.getvalue())
                self.assertNotIn("step complete", self.output.getvalue())

    def check_early_start_on_isolated(self, agent, acknowledgment):
        self.add_work()
        self.move_ordinary = True

        def open_with_early_start(*args):
            reply = self.command(*args)
            if args[2] == "test:backup:freeze-open":
                self.agent_started(self.ISOLATED, agent)
            return reply

        def mend_with_late_ack(*args):
            reply = self.routes(*args)
            if args[1] == "mend" and acknowledgment:
                self.journals[self.ISOLATED] += self.line(f"Agent '{agent}' started on worker #2")
            return reply

        with (patch.object(control, "client", side_effect=open_with_early_start),
              patch.object(control, "execute", side_effect=mend_with_late_ack),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure,
                                     f"resumed work before peer restoration: {agent}")):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(["cut", "mend"], self.route_actions)

    def test_isolated_early_start_after_move_to_connected_even_with_late_ack(self):
        self.check_early_start_on_isolated(self.ORDINARY, acknowledgment=True)

    def test_isolated_early_start_for_connected_work_without_ack(self):
        self.check_early_start_on_isolated(self.CONNECTED, acknowledgment=False)

    def test_isolated_late_ack_needs_a_start_even_after_move_to_connected(self):
        self.add_work()
        self.move_ordinary = True

        def mend_with_late_ack(*args):
            reply = self.routes(*args)
            if args[1] == "mend":
                self.journals[self.ISOLATED] += self.line(f"Agent '{self.ORDINARY}' started on worker #2")
            return reply

        with (patch.object(control, "execute", side_effect=mend_with_late_ack),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure, f"resume order unproven for {self.ORDINARY}")):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(1, self.opens)
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def run_move_after_restart_before_freeze(self, *, repeat_after_stop=False):
        self.add_work()
        self.move_ordinary = True

        def read_agent(node, agent):
            if (node, agent) == (self.ISOLATED, self.ORDINARY) and self.operation is None:
                self.advance(.005)
                self.journals[node] += self.line(f"Agent '{agent}' stopped on worker #1")
                self.advance(.005)
                self.start_worker(node, agent)
                self.advance(.005)
            return self.agent_journals.get((node, agent), "")

        def worker_reports(expected, marks, event):
            self.worker_reports(expected, marks, event)
            if event == "stopped" and repeat_after_stop:
                self.start_worker(self.ISOLATED, self.ORDINARY)
                self.advance(.005)
                self.journals[self.ISOLATED] += self.line(f"Agent '{self.ORDINARY}' stopped on worker #1")

        with (patch.object(scenarios, "agent_log", side_effect=read_agent),
              patch.object(scenarios, "wait_worker_agent_reports", side_effect=worker_reports)):
            scenarios.recover_missed_freeze_release()

    def test_isolated_restart_before_freeze_can_move_to_connected(self):
        self.run_move_after_restart_before_freeze()
        self.assertEqual(self.INITIATOR, self.work[self.ORDINARY])
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertEqual(set(self.NODES), self.open_nodes)
        self.assertIn("step complete", self.output.getvalue())

    def test_isolated_later_stop_cannot_hide_work_after_freeze_stop(self):
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, f"order unproven for {self.ORDINARY}"):
            self.run_move_after_restart_before_freeze(repeat_after_stop=True)
        self.assertEqual(1, self.opens)
        self.assertNotIn("step complete", self.output.getvalue())

    def run_move_after_start_before_stop(self, *, stop_gap, repeat_after_stop=False):
        self.work[self.ORDINARY] = None
        self.move_ordinary = True

        def command(stand, node, action, *args):
            if action == "test:backup:freeze-enter":
                self.advance(.005)
                self.work[self.ORDINARY] = self.ISOLATED
                self.start_worker(self.ISOLATED, self.ORDINARY)
                self.advance(stop_gap)
            return self.command(stand, node, action, *args)

        def worker_reports(expected, marks, event):
            self.worker_reports(expected, marks, event)
            if event == "stopped" and repeat_after_stop:
                # This acknowledgment is already in the log when the last stop poll returns.
                self.start_worker(self.ISOLATED, self.ORDINARY)

        with (patch.object(control, "client", side_effect=command),
              patch.object(scenarios, "wait_worker_agent_reports", side_effect=worker_reports)):
            scenarios.recover_missed_freeze_release()

    def test_isolated_start_between_initial_inspect_and_stop_can_move_to_connected(self):
        self.run_move_after_start_before_stop(stop_gap=.005)
        self.assertEqual(self.INITIATOR, self.work[self.ORDINARY])
        self.assertEqual(1, self.opens)
        self.assertIn("step complete", self.output.getvalue())

    def test_isolated_start_in_the_stop_millisecond_leaves_order_unknown(self):
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, f"resume order unproven for {self.ORDINARY}"):
            self.run_move_after_start_before_stop(stop_gap=0)

    def test_isolated_repeat_after_stop_before_the_stop_poll_returns_is_early(self):
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure,
                                    f"resumed work before peer restoration: .*{self.ORDINARY}"):
            self.run_move_after_start_before_stop(stop_gap=.005, repeat_after_stop=True)
        self.assertEqual(self.INITIATOR, self.work[self.ORDINARY])
        self.assertEqual(1, self.opens)

    def check_placement_after_stop(self, initial_registry):
        source = "m3"
        self.start_worker(source, self.PLACED)
        self.agent_started(self.ISOLATED, self.PLACED)  # Historical work on the next host.
        self.work.update(initial_registry)
        self.work["never-started"] = None

        def command(stand, node, action, *args):
            if action == "test:backup:freeze-enter":
                self.work[self.PLACED] = source
            else:
                self.work[self.PLACED] = self.ISOLATED
            return self.command(stand, node, action, *args)

        with patch.object(control, "client", side_effect=command):
            scenarios.recover_missed_freeze_release()
        self.assertIn(f"{self.PLACED!r}:", self.output.getvalue())
        self.assertIn("all five confirmed their worker resumptions", self.output.getvalue())

    def test_connected_work_enters_registry_and_resumes_on_isolated(self):
        self.check_placement_after_stop({})

    def test_unplaced_at_first_inspect_can_resume_on_isolated(self):
        self.check_placement_after_stop({self.PLACED: None})

    def test_placement_changes_between_first_inspect_and_stop(self):
        self.check_placement_after_stop({self.PLACED: self.INITIATOR})

    def test_unplaced_work_cannot_resume_as_node_local(self):
        self.work[self.PLACED] = None
        self.start_worker(self.INITIATOR, self.PLACED)
        with self.assertRaises(scenarios.StandUnusable) as failed:
            scenarios.recover_missed_freeze_release()
        self.assertIn("stopped placements recovered", str(failed.exception.original))
        self.assertNotIn("step complete", self.output.getvalue())

    def test_same_local_address_resumes_on_each_node_that_stopped_it(self):
        self.start_worker("m3", self.LOCAL)
        self.start_worker(self.ISOLATED, self.LOCAL)
        scenarios.recover_missed_freeze_release()
        self.assertIn("all five confirmed their worker resumptions", self.output.getvalue())

    def test_connected_stop_without_an_initial_isolated_journal_mark_leaves_order_unknown(self):
        def command(stand, node, action, *args):
            if action == "test:backup:freeze-enter":
                self.start_worker(self.INITIATOR, self.CONNECTED)
            return self.command(stand, node, action, *args)

        with (patch.object(control, "client", side_effect=command),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure,
                                     "cannot link the agent journal to before enter")):
            scenarios.recover_missed_freeze_release()
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def check_local_resume_lost_after_ack(self, event):
        self.start_worker(self.ISOLATED, self.LOCAL)

        def worker_reports(expected, marks, action):
            self.worker_reports(expected, marks, action)
            if action == "started":
                self.journals[self.ISOLATED] += self.line(event)

        with (patch.object(scenarios, "wait_worker_agent_reports", side_effect=worker_reports),
              self.assertRaisesRegex(scenarios.StandUnusable, "no resumed worker acknowledgment") as failed):
            scenarios.recover_missed_freeze_release()
        self.assertIn("no live worker acknowledgment", str(failed.exception.original))
        self.assertNotIn("step complete", self.output.getvalue())

    def test_node_local_worker_dies_after_ack(self):
        self.check_local_resume_lost_after_ack("Worker #1 died hosting local")

    def test_node_local_worker_index_reused_after_ack(self):
        self.check_local_resume_lost_after_ack("Worker #1 started [type=regular] (PID: 300)")

    def test_node_local_agent_stops_after_ack(self):
        self.check_local_resume_lost_after_ack(f"Agent '{self.LOCAL}' stopped on worker #1")

    def test_no_cut_after_the_round_changes_during_stop_evidence(self):
        self.add_work()
        self.late_change = "before cut"
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "s1 did not retain its original freeze"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual([], self.route_actions)

    def test_lost_mend_and_open_replies_allow_observed_recovery_and_stay_visible(self):
        self.add_work()
        self.cut_result = control.Outcome(1, "", "partial cut")
        self.mend_result = KeyboardInterrupt()
        self.open_result = control.Outcome(1, "", "open reply lost")
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "partial cut"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertEqual(1, self.route_checks)
        log = self.output.getvalue()
        self.assertIn("emergency mend of s1: KeyboardInterrupt", log)
        self.assertIn("open reply lost", log)
        self.assertIn("emergency cleanup complete", log)

    def test_partial_mend_cannot_open_from_one_working_pair(self):
        self.cut_result = control.Outcome(1, "", "partial cut")
        self.mend_result = control.Outcome(1, "", "partial mend")
        self.mend_applies = False
        real_routes = self.routes

        def partial_routes(*args):
            reply = real_routes(*args)
            if args[1] == "mend":
                self.linked = True
            return reply

        with (patch.object(control, "execute", side_effect=partial_routes),
              self.assertRaisesRegex(scenarios.StandUnusable, "blackhole routes remain .*verify routes on m3") as failed):
            scenarios.recover_missed_freeze_release()
        self.assertIn("partial cut", str(failed.exception.original))
        self.assertIn("partial mend", str(failed.exception))
        self.assertEqual(0, self.opens)
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertTrue(set(self.NODES) <= set(self.gate_reads))

    def test_partial_normal_mend_recovers_a_proven_residual_route(self):
        def partial_mend(stand, action, node):
            if action == "mend" and self.route_actions == ["cut"]:
                self.route_actions.append("mend")
                # The peer pair already works, but another node still has a route to s1.
                self.linked = True
                return control.Outcome(1, "", "partial normal mend")
            return self.routes(stand, action, node)

        self.add_work()
        with (patch.object(control, "execute", side_effect=partial_mend),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure, "partial normal mend")):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(["cut", "mend", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertGreaterEqual(self.route_checks, 2)
        self.assertFalse(self.routes_blocked)
        self.assertIn("blackhole routes remain", self.output.getvalue())
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def check_mixed_route_reads(self, blocked, unreadable, remains_unreadable, *, launch_error=False):
        members = {node: SimpleNamespace(id=node, container=node, ip=f"172.20.0.{index}")
                   for index, node in enumerate(self.NODES, 1)}
        stand = SimpleNamespace(members=members, member=members.__getitem__, node=lambda node: node)
        checked = []

        def partial_mend(stand, action, node):
            if action == "mend" and self.route_actions == ["cut"]:
                self.route_actions.append("mend")
                self.linked = True
                return control.Outcome(1, "", "partial normal mend")
            return self.routes(stand, action, node)

        def read_namespace(node, verb, ips):
            self.assertEqual("show", verb)
            self.assertEqual([members[peer].ip for peer in self.NODES if peer != self.ISOLATED]
                             if node.id == self.ISOLATED else [members[self.ISOLATED].ip], ips)
            checked.append((self.route_actions.count("mend"), node.id))
            if node.id == unreadable and (self.routes_blocked or remains_unreadable):
                if launch_error:
                    raise OSError("namespace process unavailable")
                return control.Outcome(2, "", f"could not read routes on {unreadable}")
            if node.id == blocked and self.routes_blocked:
                return control.Outcome(1, "", f"cluster: blackhole routes remain to {ips[0]}\n")
            return control.Outcome(0, "", "")

        failure = scenarios.StandUnusable if remains_unreadable else scenarios.Scenario62StepFailure
        with (patch.object(scenarios, "STAND", stand),
              patch.object(control, "execute", side_effect=partial_mend),
              patch.object(control, "check_island_routes", side_effect=self.inspect_island_routes),
              patch.object(control, "_blackhole", side_effect=read_namespace),
              self.assertRaises(failure) as failed):
            scenarios.recover_missed_freeze_release()
        self.assertIn("partial normal mend", str(getattr(failed.exception, "original", failed.exception)))
        self.assertEqual(["cut", "mend", "mend"], self.route_actions)
        for attempt in (1, 2):
            self.assertEqual(set(self.NODES), {node for mends, node in checked if mends == attempt})
        log = self.output.getvalue()
        if launch_error:
            self.assertIn("namespace process unavailable", log)
            self.assertIn(f"could not verify routes on {unreadable}", log)
        else:
            self.assertIn(f"could not read routes on {unreadable}", log)
        self.assertIn("blackhole routes remain", log)
        self.assertEqual(not remains_unreadable, "emergency cleanup complete" in log)

    def test_route_read_error_does_not_hide_later_residual_route(self):
        self.check_mixed_route_reads("m3", "m1", remains_unreadable=False)

    def test_residual_route_does_not_hide_later_read_error(self):
        self.check_mixed_route_reads("m1", "m3", remains_unreadable=True)

    def test_route_launch_exception_does_not_hide_later_residual_route(self):
        self.check_mixed_route_reads("m3", "m1", remains_unreadable=False, launch_error=True)

    def test_residual_route_does_not_hide_persistent_launch_exception(self):
        self.check_mixed_route_reads("m1", "m3", remains_unreadable=True, launch_error=True)

    def test_lost_normal_mend_reply_does_not_resend_when_routes_are_clear(self):
        self.add_work()
        self.mend_result = control.Outcome(1, "", "normal mend reply lost")
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "normal mend reply lost"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.route_checks)
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def test_unreadable_routes_after_normal_mend_do_not_prove_a_residual_route(self):
        self.add_work()
        self.mend_result = control.Outcome(1, "", "normal mend reply lost")
        self.routes_unreadable = True
        with self.assertRaisesRegex(scenarios.StandUnusable, "Docker could not read routes on m3") as failed:
            scenarios.recover_missed_freeze_release()
        self.assertIn("normal mend reply lost", str(failed.exception.original))
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)

    def test_partial_enter_requires_ordinary_worker_recovery(self):
        self.add_work()
        self.partial_enter = (self.ISOLATED, self.INITIATOR)
        self.enter_result = control.Outcome(1, "", "enter reply lost")
        self.resume_missing = self.ORDINARY
        with self.assertRaisesRegex(scenarios.StandUnusable, "no resumed worker acknowledgment") as failed:
            scenarios.recover_missed_freeze_release()
        self.assertIn("enter reply lost", str(failed.exception.original))
        self.assertEqual([], self.route_actions)
        self.assertEqual(1, self.opens)

    def test_an_inactive_sample_cannot_settle_an_unknown_enter(self):
        self.partial_enter = ()
        self.enter_result = control.Outcome(1, "", "enter reply lost")
        with self.assertRaisesRegex(scenarios.StandUnusable, "inactive snapshot cannot settle"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(0, self.opens)

    def test_lost_normal_open_is_not_sent_again_on_a_closed_round(self):
        self.release_stalls = True
        self.normal_open_result = control.Outcome(1, "", "normal open reply lost")
        with self.assertRaises(scenarios.StandUnusable) as failed:
            scenarios.recover_missed_freeze_release()
        self.assertIn("normal open reply lost", str(failed.exception.original))
        self.assertIn("without proven prerequisites for emergency open", str(failed.exception))
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)

    def test_missing_initiator_inspect_still_checks_the_other_gates_and_work(self):
        self.partial_enter = (self.INITIATOR,)
        self.enter_result = control.Outcome(1, "", "enter reply lost")
        self.no_inspect = self.INITIATOR
        with self.assertRaisesRegex(scenarios.StandUnusable, "no local protected-mode snapshot"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(0, self.opens)
        for node in self.NODES:
            self.assertGreater(self.gate_reads.count(node), 1)

    def check_late_own_round(self, phase):
        self.add_work()
        self.partial_enter = (self.INITIATOR, self.ISOLATED)
        self.enter_result = control.Outcome(1, "", "enter reply lost")

        def read(node):
            if node == self.INITIATOR and self.operation and self.no_inspect is None:
                self.no_inspect = "first read failed"
                self.gate_reads.append(node)
                return None
            row = self.snapshot(node)
            if node == self.INITIATOR and row["phase"] == "active":
                row["phase"] = phase
            return row

        with (patch.object(scenarios, "protected_mode", side_effect=read),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure, "enter reply lost")):
            scenarios.recover_missed_freeze_release()
        self.assertEqual([], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertEqual(set(self.NODES), self.open_nodes)
        self.assertIn(f"{self.INITIATOR} cleanup inspect: AssertionError: no local protected-mode snapshot",
                      self.output.getvalue())
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def test_late_own_round_allows_one_emergency_open(self):
        self.check_late_own_round("active")

    def test_late_own_activating_round_allows_one_emergency_open(self):
        self.check_late_own_round("activating")

    def test_activating_blocks_normal_cut(self):
        def read(node):
            row = self.snapshot(node)
            if node == self.INITIATOR and row["phase"] == "active":
                row["phase"] = "activating"
            return row

        with (patch.object(scenarios, "protected_mode", side_effect=read),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure, "every node active")):
            scenarios.recover_missed_freeze_release()
        self.assertEqual([], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def test_no_emergency_open_if_own_round_is_already_deactivating(self):
        self.partial_enter = (self.INITIATOR,)
        self.enter_result = control.Outcome(1, "", "enter reply lost")

        def read(node):
            row = self.snapshot(node)
            if node == self.INITIATOR and row["phase"] == "active":
                row["phase"] = "deactivating"
            return row

        with (patch.object(scenarios, "protected_mode", side_effect=read),
              self.assertRaisesRegex(scenarios.StandUnusable, "local gates not all open") as failed):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(0, self.opens)
        self.assertIn("enter reply lost", str(failed.exception.original))

    def run_partial_enter_with_replacement(self, local_restored):
        self.add_work()
        node = "m3"
        self.journals[node] += self.line(f"Agent '{self.LOCAL}' started on worker #1")
        self.partial_enter = (self.INITIATOR,)
        self.enter_result = control.Outcome(1, "", "enter reply lost")

        def replace_daemon(stand, initiator, action, *args):
            reply = self.command(stand, initiator, action, *args)
            if action == "test:backup:freeze-enter":
                self.launches[node] += 1
                self.inodes[node] += 1
                self.journals[node] = self.line("Daemon started with epoll")
                if local_restored:
                    self.journals[node] += self.line(f"Agent '{self.LOCAL}' started on worker #2")
                # A placed agent may restart on another confirmed host.
                self.work[self.ORDINARY] = self.INITIATOR
                self.journals[self.INITIATOR] += self.line(f"Agent '{self.ORDINARY}' started on worker #1")
            return reply

        with patch.object(control, "client", side_effect=replace_daemon):
            scenarios.recover_missed_freeze_release()

    def test_replacement_daemon_must_restore_local_work_without_a_stop_record(self):
        with self.assertRaisesRegex(scenarios.StandUnusable,
                                    "m3 has no live worker acknowledgment for initial local agent local") as failed:
            self.run_partial_enter_with_replacement(local_restored=False)
        self.assertIn("enter reply lost", str(failed.exception.original))
        self.assertEqual(1, self.opens)

    def test_replacement_daemon_can_restore_local_work_on_a_new_worker(self):
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "enter reply lost"):
            self.run_partial_enter_with_replacement(local_restored=True)
        self.assertEqual(1, self.opens)
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def test_definitive_enter_refusal_preserves_a_healthy_stand(self):
        self.partial_enter = ()
        self.enter_result = control.Outcome(1, "", "Refused: Backup subsystem busy")
        self.work["never-started"] = None
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "Backup subsystem busy"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(0, self.opens)
        self.assertIn("emergency cleanup complete", self.output.getvalue())

    def test_cleanup_keeps_started_placement_lost_before_initial_worker_replay(self):
        self.start_worker(self.ISOLATED, self.PLACED)
        self.work.update({self.PLACED: self.ISOLATED, "never-started": None})
        self.partial_enter = ()
        self.enter_result = control.Outcome(1, "", "Refused: Backup subsystem busy")

        def read_initial_journal(node, **_):
            if node == self.ISOLATED and self.work[self.PLACED] is not None:
                self.journals[node] += self.line(f"Worker #1 died hosting {self.PLACED}")
                self.work[self.PLACED] = None
            return self.journals[node]

        with (patch.object(control, "node_log", side_effect=read_initial_journal),
              self.assertRaisesRegex(scenarios.StandUnusable,
                                     rf"initial placements still missing: \['{self.PLACED}'\]\n") as failed):
            scenarios.recover_missed_freeze_release()
        self.assertIn("Backup subsystem busy", str(failed.exception.original))
        self.assertEqual(0, self.opens)

    def test_cleanup_cannot_open_a_foreign_round(self):
        self.partial_enter = (self.INITIATOR,)
        self.enter_result = control.Outcome(1, "", "enter reply lost")
        self.foreign = self.INITIATOR
        with self.assertRaisesRegex(scenarios.StandUnusable, "different freeze round"):
            scenarios.recover_missed_freeze_release()
        self.assertEqual(0, self.opens)

    def test_final_proof_rechecks_live_state_after_worker_reports(self):
        for changed, diagnosis in (("gate", "local gates changed"), ("link", "fleet or peer session changed"),
                                   ("placement", "placement changed"), ("fleet", "fleet or peer session changed")):
            with self.subTest(changed=changed):
                self.late_change = changed
                self.route_actions.clear()
                self.opens = 0
                self.linked = True
                self.open_nodes = set(self.NODES)
                self.work.clear()
                self.journals = {node: self.line("Daemon started with epoll") for node in self.NODES}
                scenarios.fleet_started.return_value = True
                self.add_work()
                with self.assertRaises((scenarios.Scenario62StepFailure, scenarios.StandUnusable)) as failed:
                    scenarios.recover_missed_freeze_release()
                original = getattr(failed.exception, "original", failed.exception)
                self.assertIn(diagnosis, str(original))
                self.assertEqual(["cut", "mend"], self.route_actions)

    def check_final_proof_during_agent_log(self, change, diagnosis):
        self.add_work()
        read_final = False

        def read_agent(node, agent):
            nonlocal read_final
            if not read_final and "mend" in self.route_actions:
                read_final = True
                change()
            return self.agent_journals.get((node, agent), "")

        with (patch.object(scenarios, "agent_log", side_effect=read_agent),
              self.assertRaises((scenarios.Scenario62StepFailure, scenarios.StandUnusable)) as failed):
            scenarios.recover_missed_freeze_release()
        original = getattr(failed.exception, "original", failed.exception)
        self.assertIn(diagnosis, str(original))
        self.assertEqual(["cut", "mend"], self.route_actions)
        self.assertEqual(1, self.opens)
        self.assertNotIn("step complete", self.output.getvalue())

    def test_final_proof_detects_link_lost_during_agent_log_read(self):
        self.check_final_proof_during_agent_log(lambda: setattr(self, "linked", False),
                                               "fleet or peer session changed")

    def test_final_proof_detects_placement_changed_during_agent_log_read(self):
        self.check_final_proof_during_agent_log(lambda: self.work.update({self.ORDINARY: self.INITIATOR}),
                                               "placement changed")

    def test_final_proof_detects_worker_death_during_agent_log_read(self):
        def worker_dies():
            self.journals[self.ISOLATED] += self.line("Worker #1 died hosting local")

        self.check_final_proof_during_agent_log(worker_dies, "no live worker acknowledgment")

    def test_timeouts_before_entering_freeze_are_final(self):
        for poll in ("wait_until", "wait_protected_mode"):
            timeout = scenarios.ScenarioTimeout(poll)
            with (self.subTest(poll=poll),
                  patch.object(scenarios, poll, side_effect=timeout) as wait,
                  patch.object(scenarios, "SCENARIO_RETRIES", 1),
                  patch.object(scenarios, "wait_converge") as retry,
                  self.assertRaises(AssertionError) as failed):
                scenarios.run_scenario("62 evidence", scenarios.recover_missed_freeze_release)
            self.assertIs(failed.exception.__cause__, timeout)
            wait.assert_called_once()
            retry.assert_not_called()
        self.assertIsNone(self.operation)


class ElectionCleanupEvidenceTest(unittest.TestCase):
    MASTERS = ("m1", "m2", "m3")
    SLAVES = ("s1", "s2")
    NODES = MASTERS + SLAVES
    A = f"{scenarios.WORKER_AGENT_TYPE}:1"
    PREPARATION = f"{scenarios.WORKER_AGENT_TYPE}:2"
    B = f"{scenarios.ADDRESSEE_AGENT_TYPE}:62"
    MARK = control.LogMark(1, 0)
    EPOCH = datetime(2026, 1, 1, tzinfo=timezone.utc)

    def setUp(self):
        contexts = ExitStack()
        self.addCleanup(contexts.close)
        self.output = contexts.enter_context(redirect_stdout(StringIO()))
        self.log = Path(contexts.enter_context(TemporaryDirectory())) / "daemon.log"
        self.log.with_name("worker-regular-1.log").touch()
        self.held = {}
        self.fixtures = {}
        self.leader = "m1"
        self.placement_host = "s1"
        self.attach_refused = True
        self.detach_stuck = False
        self.return_failed = False
        self.offline_old = False
        self.cancel_lost = False
        self.late_journal = False
        self.late_health_failure = None
        self.read_gates = []
        self.actions = []
        self.prepare_timeout = None
        self.prepare_refused = False
        self.missing_address = None
        self.restarts = []
        self.placement_requests = []
        self.released_by = None
        self.b_timing = "after release"
        self.b_start = self.b_ack = None
        self.clock = 0.0
        contexts.enter_context(patch.object(scenarios, "time", SimpleNamespace(
            time=lambda: self.clock, monotonic=lambda: self.clock, sleep=self.advance)))
        contexts.enter_context(patch.multiple(
            scenarios, STAND=SimpleNamespace(node=lambda node: node),
            ALL_NODES=self.NODES, MASTERS=self.MASTERS, SLAVES=self.SLAVES, SCENARIO_RETRIES=1,
            FAILOVER_TIMEOUT=1, _scenario62_clock=self.clock_sample,
            WORKER_FLEET_SIZE=2, inspect_all=self.views, wait_until=self.wait, assert_reelection_logged=Mock(),
            node_log_mark=self.log_mark, node_log_size=Mock(return_value=0),
            node_log_path=Mock(return_value=self.log), node_log_since=self.events, agent_log=self.agent_log,
        ))
        contexts.enter_context(patch.object(delivery, "active_workers",
                                            side_effect=[{}, {}, {}, {self.A: 1, self.PREPARATION: 1}, {}]))
        contexts.enter_context(patch.multiple(control, client=self.command, execute=self.routes, node_log=Mock()))

    def advance(self, seconds):
        self.clock += seconds

    def clock_sample(self):
        return self.clock, self.EPOCH + timedelta(seconds=self.clock), self.clock

    def line(self, seconds, message):
        stamp = self.EPOCH + timedelta(seconds=seconds)
        return f"[{stamp.isoformat(timespec='milliseconds')[:-6]}Z] {message}"

    def agent_log(self, _node, _agent):
        kind = self.B.split(":")[0]
        return self.line(self.b_start, f"Agent started '{kind}'") if self.b_start is not None else ""

    def log_mark(self, node):
        if self.late_journal and node == "m3" and ("start", "m1") in self.actions:
            return control.LogMark(2, 0)
        return self.MARK

    def views(self, nodes=None):
        worker_caps = [scenarios.CAPABILITY_WORKER, f"{scenarios.RESOURCE_RAM}=10",
                       f"{scenarios.RESOURCE_SLOTS}=64"]
        roster = [dict(nodeId=node, online=True, capabilities=(
            worker_caps if node == "s1" else [*worker_caps, "scenario62"] if node == "s2" else []))
            for node in self.NODES]
        placements = [dict(agentId=agent, nodeId=self.placement_host, state="started")
                      for agent in (self.A, self.PREPARATION) if agent != self.missing_address]
        kind, index = self.A.split(":")
        records = [dict(agentType=kind, agentIndex=index, nodeId="s1", state="started",
                        workerStarted=True, placementId="a")]
        if self.released_by is not None:
            kind, index = self.B.split(":")
            records.append(dict(agentType=kind, agentIndex=index, nodeId="s2", state="started", workerStarted=True))
            placements.append(dict(agentId=self.B, nodeId="s2", state="started"))
        term = 1 if self.leader == "m1" else 2
        return {node: None if node == "m1" and self.offline_old else
                dict(localNodeId=node, nodes=roster, term=term, hasQuorum=True,
                           consensusRole="leader" if node == self.leader else "follower",
                           lifecycleState="MasterLeader" if node == self.leader else "other",
                           placements=placements,
                           placementSnapshot=dict(records=records, leaderNodeId=self.leader, term=term),
                           peerSessions=[dict(nodeId=peer, sessionId="session", linkLosses=0, linked=True,
                                              sent=0, acknowledged=int(node in self.fixtures and peer in self.fixtures))
                                         for peer in self.NODES if peer != node],
                           clientIndex={peer: 1 for peer in self.fixtures if peer != node})
                for node in (self.NODES if nodes is None else nodes)}

    def events(self, node, _mark):
        if node == "s1":
            return f"Agent '{self.PREPARATION}' stopped on worker #1"
        if node == "s2" and len(self.fixtures) == 2 and self.b_timing == "crosses deadline" and self.b_ack is None:
            self.advance(1.02)
            self.b_start = self.b_ack = self.clock
        if node == "s2" and self.b_ack is not None:
            self.clock = max(self.clock, self.b_ack + .001)
            return self.line(self.b_ack, f"Agent '{self.B}' started on worker #1")
        return ""

    def wait(self, predicate, _timeout, description, nodes=None):
        if self.prepare_timeout is not None and "after ordinary restart" in description:
            raise self.prepare_timeout
        current = self.views(nodes)
        if not predicate(current):
            raise scenarios.ScenarioTimeout(description)
        return current

    def command(self, _stand, node, action, *args):
        self.actions.append((action, node))
        if action == "agent:restart":
            address, slave = args
            self.restarts.append((node, address, slave))
            if self.prepare_refused:
                self.missing_address = address
                return control.Outcome(1, "", f"Agent {address} did not start again")
        if action == "test:cluster:agent:place":
            self.placement_requests.append(":".join(args))
        if action == "test:cluster:hosted:gate":
            operation, source, token = args
            if operation == "arm":
                self.held[node] = token
            if operation == "release":
                self.assertEqual(self.leader, node)
                self.assertEqual([self.A, self.B], self.placement_requests)
                self.released_by = node
                self.advance(.025)
                if self.b_ack is None:
                    self.b_start = self.clock + .010
                    self.b_ack = self.clock + .012
            if operation == "cancel":
                self.held.pop(node)
                if self.cancel_lost:
                    return control.Outcome(1, "", f"{node} cancel reply lost")
            if operation == "status" and ("start", "m1") in self.actions:
                self.read_gates.append(node)
                if self.late_health_failure == "master" and node == "m3":
                    self.offline_old = True
            phase = ("armed" if operation == "arm" else "held") if node in self.held else "idle"
            if phase == "held" and node == self.released_by:
                phase = "released"
            reply = dict(phase=phase, fresh=phase in ("idle", "released"), token=self.held.get(node),
                         nodeId=source, sessionId="session", remoteStart="launch")
            if self.late_health_failure == "gate" and self.read_gates and node == "m2":
                reply["sessionId"] = "expired"
            return control.Outcome(0, json.dumps(reply), "")
        if action == "test:cluster:client:attach":
            self.fixtures[node], = args
            if self.attach_refused:
                return control.Outcome(1, "", "attach reply lost")
            if len(self.fixtures) == 2:
                self.log.with_name("worker-regular-1.log").write_text(f"Worker {self.A} finished request\n")
                if self.b_timing == "held":
                    self.b_start = self.b_ack = self.clock
        if action == "test:cluster:client:detach":
            if self.detach_stuck:
                # The local reply alone does not establish that the peer dropped the entry.
                return control.Outcome(0, "", "")
            self.assertEqual((self.fixtures.pop(node),), args)
        return control.Outcome(0, "", "")

    def routes(self, _stand, action, node):
        self.assertEqual("m1", node)
        self.actions.append((action, node))
        if action == "kill":
            self.leader = "m2"
            self.offline_old = True
        elif self.return_failed:
            return control.Outcome(1, "", "return failed")
        else:
            self.offline_old = False
        return control.Outcome(0, "", "")

    def test_preparatory_restart_timeout_is_final(self):
        self.placement_host = "s2"
        self.prepare_timeout = scenarios.ScenarioTimeout("preparation did not converge")
        with self.assertRaises(AssertionError) as failed:
            scenarios.run_scenario("62 evidence", scenarios.elect_with_stale_hosted_copy)
        self.assertIs(failed.exception.__cause__, self.prepare_timeout)
        self.assertNotIn("RETRY", self.output.getvalue())

    def test_refused_preparatory_restart_with_missing_worker_makes_the_stand_unusable(self):
        self.placement_host = "s2"
        self.prepare_refused = True
        with self.assertRaises(scenarios.StandUnusable) as failed:
            scenarios.run_scenario("62 evidence", scenarios.elect_with_stale_hosted_copy)
        self.assertIn(f"could not return {self.A} to s1", str(failed.exception.original))
        self.assertIn(f"Agent {self.A} did not start again", str(failed.exception.original))
        self.assertIn("a full fleet after election cleanup", str(failed.exception))
        self.assertEqual([("m1", self.A, "--node=s2")], self.restarts)
        self.assertEqual({}, self.held)
        self.assertNotIn("RETRY", self.output.getvalue())

    def test_failed_cleanup_after_partial_attach_makes_the_stand_unusable(self):
        self.detach_stuck = True
        self.return_failed = True
        with self.assertRaises(scenarios.StandUnusable) as failed:
            scenarios.run_scenario("62 evidence", scenarios.elect_with_stale_hosted_copy)
        self.assertIn("could not announce a connection", str(failed.exception.original))
        self.assertIn("could not return m1", str(failed.exception))
        self.assertIn("connection fixtures removed", str(failed.exception))
        self.assertEqual({}, self.held)

    def test_successful_cleanup_preserves_a_failed_partial_attach(self):
        with self.assertRaisesRegex(AssertionError, "could not announce a connection"):
            scenarios.run_scenario("62 evidence", scenarios.elect_with_stale_hosted_copy)
        self.assertEqual({}, self.fixtures)
        self.assertEqual({}, self.held)
        self.assertIn("cleanup complete", self.output.getvalue())

    def test_failed_cleanup_preserves_proven_wait_for_b(self):
        self.attach_refused = False
        self.return_failed = True
        with self.assertRaises(scenarios.StandUnusable) as failed:
            scenarios.run_scenario("62 evidence", scenarios.elect_with_stale_hosted_copy)
        self.assertIn(f"{self.B}: worker start after confirmed release; m2 held s1's hosted copy",
                      str(failed.exception.original))
        self.assertIn("could not return m1", str(failed.exception))
        self.assertEqual("m2", self.released_by)
        self.assertEqual([self.A, self.B], self.placement_requests)
        self.assertEqual({}, self.fixtures)
        self.assertEqual({}, self.held)
        self.assertNotIn("RETRY", self.output.getvalue())

    def test_only_a_confirmation_read_inside_the_held_window_can_pass(self):
        self.attach_refused = False
        self.b_timing = "crosses deadline"
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "late worker start before release"):
            scenarios.elect_with_stale_hosted_copy()
        self.assertEqual([self.A, self.B], self.placement_requests)
        self.assertEqual("m2", self.released_by)

    def test_held_confirmation_does_not_depend_on_utc_comparison(self):
        self.attach_refused = False
        self.b_timing = "held"
        with patch.object(scenarios, "_scenario62_clock_offset",
                          side_effect=AssertionError("wall clock must not order the positive proof")):
            scenarios.elect_with_stale_hosted_copy()
        self.assertIn("cleanup complete", self.output.getvalue())

    def test_late_journal_failure_does_not_erase_a_proven_refusal(self):
        self.attach_refused = False
        self.late_journal = True
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "worker start after confirmed release"):
            scenarios.elect_with_stale_hosted_copy()
        log = self.output.getvalue()
        self.assertIn("late worker_events", log)
        self.assertIn("m3 changed its journal", log)
        self.assertIn("cleanup complete", log)

    def test_late_journal_failure_is_final_after_timely_b(self):
        self.attach_refused = False
        self.b_timing = "held"
        self.late_journal = True
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "m3 changed its journal"):
            scenarios.elect_with_stale_hosted_copy()

    def test_journal_replacement_after_the_first_repair_sample_preserves_the_b_refusal(self):
        self.attach_refused = False
        repair_reads = 0

        def replace_after_repair(node):
            nonlocal repair_reads
            if node == "m3" and self.released_by and ("start", "m1") not in self.actions:
                repair_reads += 1
                if repair_reads > 1:
                    return control.LogMark(2, 0)
            return self.log_mark(node)

        with (patch.object(scenarios, "node_log_mark", side_effect=replace_after_repair),
              self.assertRaisesRegex(scenarios.Scenario62StepFailure, "worker start after confirmed release")):
            scenarios.elect_with_stale_hosted_copy()
        self.assertEqual(2, repair_reads)
        log = self.output.getvalue()
        self.assertIn("B worker=[('s2'", log)
        self.assertIn("m3 changed its journal", log)
        self.assertIn("cleanup complete", log)

    def check_late_health_failure(self, fault, detail):
        self.attach_refused = False
        self.late_journal = True
        self.late_health_failure = fault
        with self.assertRaisesRegex(scenarios.StandUnusable, detail) as failed:
            scenarios.elect_with_stale_hosted_copy()
        self.assertIn("worker start after confirmed release", str(failed.exception.original))
        self.assertIn("late worker_events", str(failed.exception))
        self.assertEqual(["m2", "m3"], self.read_gates)

    def test_final_health_covers_the_returned_master(self):
        self.check_late_health_failure("master", "all five online")

    def test_final_health_covers_each_live_gate_binding(self):
        self.check_late_health_failure("gate", "fresh unheld copy on the live pair")

    def test_lost_cancel_replies_stay_secondary_when_the_final_state_is_healthy(self):
        self.cancel_lost = True
        with self.assertRaisesRegex(scenarios.Scenario62StepFailure, "could not announce a connection"):
            scenarios.elect_with_stale_hosted_copy()
        for node in ("m2", "m3"):
            self.assertIn(f"{node} cancel reply lost", self.output.getvalue())
        self.assertIn("cleanup complete", self.output.getvalue())


class Scenario62OutcomeTest(unittest.TestCase):
    EPOCH = datetime(2026, 1, 1, tzinfo=timezone.utc)

    def test_delayed_log_reads_distinguish_release_order_and_acknowledgment(self):
        def instant(seconds):
            return self.EPOCH + timedelta(seconds=seconds)

        def sample(seconds, drift=0):
            return seconds, instant(seconds + drift), seconds

        for ack, start, drift, expected in (
            (5.020, 5.010, 0, "late worker start before release"),
            (5.020, 4.980, 0, "late worker acknowledgment before release"),
            (5.200, 5.150, 0, "worker start after confirmed release"),
            (5.200, 5.020, 0, "worker acknowledged after release; start/release order unproven"),
            (5.200, 5.110, 0, "worker acknowledged after release; start/release order unproven"),
            (5.049, 5.040, 0, "acknowledgment and release bounds overlap"),
            (5.100, 5.070, 0, "acknowledgment and release bounds overlap"),
            (5.200, 5.150, 1, "UTC and monotonic samples disagree"),
        ):
            with self.subTest(ack=ack, start=start, drift=drift):
                verdict = scenarios._scenario62_b_order(
                    instant(ack), instant(start), 5, sample(0), sample(5.010), sample(5.050), sample(5.110),
                    sample(5.300, drift), False)
                self.assertIn(expected, verdict)

    def test_matrix_retains_the_current_step_and_any_cleanup_failure_after_a_retry(self):
        for fatal in (False, True):
            primary = scenarios.Scenario62StepFailure("B waited until confirmed release")
            failure = scenarios.Scenario62StandUnusable("old leader did not return", primary) if fatal else primary
            phase = Mock(side_effect=[scenarios.ScenarioTimeout("old step timed out"), failure])
            next_phase = Mock(return_value="next scenario completed")
            registry = [scenarios.Scenario("62 evidence", phase, None),
                        scenarios.Scenario("63 next", next_phase, None)]
            stand = SimpleNamespace(project="test", masters=[], slaves=[], members={})
            with (self.subTest(fatal=fatal), patch.multiple(scenarios, SCENARIOS=registry, SCENARIO_RETRIES=1,
                      bind=Mock(), wait_converge=Mock()),
                  redirect_stdout(StringIO()) as output):
                self.assertEqual(1, scenarios.run_matrix(stand, [62, 63]))
            log = output.getvalue()
            self.assertIn("Previous attempt timeout: old step timed out", log)
            self.assertIn("FAIL: B waited until confirmed release", log)
            self.assertEqual(2, phase.call_count)
            if fatal:
                self.assertIn("FATAL: stand unusable: old leader did not return", log)
                next_phase.assert_not_called()
            else:
                next_phase.assert_called_once()


class ProbeIslandEvidenceTest(unittest.TestCase):
    RELEASED = dict(phase="released", token="check", nodeId="s1", sendId=9, sessionId=None)
    OPENED = dict(RELEASED, requestId=12)
    SETTLED = dict(OPENED, phase="settled", accepted=True, outcome="not_delivered", reason=None)
    OUTCOME_LINE = ("[2026-01-01T00:00:00.123Z] Probe ping check ended: not_delivered "
                    "[epochUs=1767225600123400]\n")

    def outcomes(self, lines=OUTCOME_LINE):
        return list(scenarios.PROBE_PING_ENDED.finditer(lines))

    def test_island_rejects_an_early_result_whose_ipc_reached_the_sender_after_release(self):
        read_status = Mock(side_effect=[self.OPENED, dict(self.SETTLED, accepted=False)])
        read_outcomes = Mock(side_effect=[self.outcomes(), self.outcomes()])
        report = Mock()
        with patch.object(scenarios.time, "sleep"), self.assertRaisesRegex(
                AssertionError, "peer callback did not finish A check"):
            scenarios.assert_probe_island_outcome(self.RELEASED, read_status, read_outcomes, report)
        self.assertIn("A outcome:", report.call_args_list[1].args[0])

    def test_island_accepts_a_sender_observation_already_logged_when_release_replies(self):
        observed = self.outcomes()
        reply_at = scenarios.probe_event_time(1767225600123700)
        self.assertLess(scenarios.probe_event_time(observed[0]["epoch_us"]), reply_at)
        report = Mock()
        scenarios.assert_probe_island_outcome(
            self.RELEASED, Mock(return_value=self.SETTLED), Mock(return_value=observed), report)
        self.assertIn("requestId=12 sessionId=null", report.call_args_list[0].args[0])
        self.assertIn("settled A check", report.call_args_list[1].args[0])
        self.assertIn("A outcome:", report.call_args_list[2].args[0])

    def test_island_accepts_status_before_the_sender_log_within_the_same_budget(self):
        read_status = Mock(return_value=self.SETTLED)
        read_outcomes = Mock(side_effect=[[], self.outcomes()])
        with patch.object(scenarios.time, "sleep"):
            scenarios.assert_probe_island_outcome(self.RELEASED, read_status, read_outcomes, Mock())
        read_status.assert_called_once()

    def test_island_rejects_repeated_or_mismatched_sender_outcomes(self):
        for log, message in ((self.OUTCOME_LINE * 2, "more than one outcome"),
                             (self.OUTCOME_LINE.replace("not_delivered", "unknown"), "disagrees")):
            with self.subTest(message=message), self.assertRaisesRegex(AssertionError, message):
                scenarios.assert_probe_island_outcome(
                    self.RELEASED, Mock(return_value=self.SETTLED), lambda: self.outcomes(log), Mock())

    def test_island_rejects_a_request_id_change_between_opening_and_settlement(self):
        read_status = Mock(side_effect=[self.OPENED, dict(self.SETTLED, requestId=13)])
        with patch.object(scenarios.time, "sleep"), self.assertRaisesRegex(AssertionError, "changed requestId=12"):
            scenarios.assert_probe_island_outcome(self.RELEASED, read_status, self.outcomes, Mock())

    def test_incomplete_island_evidence_and_failed_cleanup_never_retry_or_mask_the_cause(self):
        for status, observations, missing in (
                (self.SETTLED, [], r"settled=True, sender outcome=False"),
                (self.OPENED, self.outcomes(), r"settled=False, sender outcome=True")):
            with self.subTest(missing=missing):
                clock = SimpleNamespace(now=0.0)
                gate = Mock(return_value={"phase": "canceled"})
                report = Mock()

                def read_status(remaining):
                    self.assertEqual(scenarios.FAILOVER_TIMEOUT, remaining)
                    clock.now += remaining
                    return status

                def island():
                    with scenarios.recover_probe_island(gate, self.RELEASED["token"], report):
                        scenarios.assert_probe_island_outcome(
                            self.RELEASED, read_status, lambda: observations, report)

                with (patch.object(scenarios.time, "monotonic", lambda: clock.now),
                      patch.object(control, "execute", return_value=control.Outcome(0, "mended", "")),
                      patch.object(scenarios, "wait_converge",
                                   side_effect=scenarios.ScenarioTimeout("mend did not converge")) as converge,
                      self.assertRaisesRegex(AssertionError, missing) as failed):
                    scenarios.run_scenario("62 evidence", island)
                self.assertIs(type(failed.exception), AssertionError)
                gate.assert_called_once_with("cancel")
                converge.assert_called_once_with()
                report.assert_any_call("island cleanup failed: mend did not converge")

    def test_interrupted_cancel_preserves_incomplete_island_evidence(self):
        missing = scenarios.ScenarioTimeout("sender outcome missing")
        gate = Mock(side_effect=KeyboardInterrupt)
        report = Mock()

        def island():
            with scenarios.recover_probe_island(gate, self.RELEASED["token"], report):
                raise missing

        with (patch.object(scenarios, "SLAVES", ["s1", "s2"]),
              patch.object(control, "execute", return_value=control.Outcome(7, "", "route remains")) as mend,
              patch.object(scenarios, "wait_converge") as retry,
              self.assertRaises((AssertionError, KeyboardInterrupt)) as failed):
            scenarios.run_scenario("62 evidence", island)
        self.assertIs(type(failed.exception), AssertionError)
        self.assertIs(failed.exception.__cause__, missing)
        gate.assert_called_once_with("cancel")
        mend.assert_called_once_with(scenarios.STAND, "mend", "s1", "s2")
        retry.assert_not_called()
        diagnosis = report.call_args.args[0]
        self.assertIn("cancel A check interrupted", diagnosis)
        self.assertIn("(exit 7): route remains", diagnosis)

    def test_interrupted_cancel_propagates_after_restoring_the_island(self):
        interrupt = KeyboardInterrupt()
        gate = Mock(side_effect=interrupt)
        report = Mock()

        with (patch.object(scenarios, "SLAVES", ["s1", "s2"]),
              patch.object(control, "execute", return_value=control.Outcome(0, "mended", "")) as mend,
              patch.object(scenarios, "wait_converge") as converge,
              patch.object(scenarios, "wait_until") as wait_until,
              self.assertRaises(KeyboardInterrupt) as raised):
            with scenarios.recover_probe_island(gate, self.RELEASED["token"], report):
                scenarios.assert_probe_island_outcome(
                    self.RELEASED, Mock(return_value=self.SETTLED), self.outcomes, Mock())
        self.assertIs(raised.exception, interrupt)
        gate.assert_called_once_with("cancel")
        mend.assert_called_once_with(scenarios.STAND, "mend", "s1", "s2")
        converge.assert_called_once_with()
        wait_until.assert_called_once_with(
            scenarios.fleet_started, scenarios.CONVERGE_TIMEOUT, "the entire fleet runs after the island rejoins")
        report.assert_any_call("full fleet restored")

    def test_cleanup_timeout_after_complete_island_evidence_is_final(self):
        gate = Mock(return_value={"phase": "canceled"})

        def island():
            with scenarios.recover_probe_island(gate, self.RELEASED["token"], Mock()):
                scenarios.assert_probe_island_outcome(
                    self.RELEASED, Mock(return_value=self.SETTLED), self.outcomes, Mock())

        with (patch.object(control, "execute", return_value=control.Outcome(0, "mended", "")),
              patch.object(scenarios, "wait_converge") as converge,
              patch.object(scenarios, "wait_until", side_effect=scenarios.ScenarioTimeout("fleet did not recover")),
              self.assertRaisesRegex(AssertionError, "fleet did not recover") as failed):
            scenarios.run_scenario("62 evidence", island)
        self.assertIs(type(failed.exception), AssertionError)
        gate.assert_called_once_with("cancel")
        converge.assert_called_once_with()


if __name__ == "__main__":
    unittest.main()
