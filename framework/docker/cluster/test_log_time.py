"""UTC log timestamps and their scenario consumers, without a cluster or external I/O."""

import os
from pathlib import Path
from tempfile import TemporaryDirectory
import time
from types import SimpleNamespace
import unittest
from datetime import datetime, timezone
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
