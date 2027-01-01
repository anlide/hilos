"""One command raises the temporary master alone, and one returns the stand to its declared nodes."""

import unittest
from unittest.mock import Mock, call, patch

import control
from stand import StandRefused
from test_stand_temporary_master import parsed_stand, temporary_master_config

LISTED = ("--profile", "*", "ps", "-a", "--services")


class ControlTemporaryMasterTest(unittest.TestCase):
    def setUp(self):
        self.stand = parsed_stand(temporary_master_config())
        config = temporary_master_config()
        del config["x-hilos-cluster"]["temporary-master"]
        self.plain = parsed_stand(config)

    def return_stages(self, **codes):
        """Replace the three steps of the return with stages that record their order."""
        stages = Mock()
        for name in ("down", "reset_test_cluster_state", "up"):
            stage = getattr(stages, name)
            stage.return_value = codes.get(name, 0)
            self.enterContext(patch.object(control, name, stage))
        return stages

    def test_up_raises_one_service_and_touches_no_other(self):
        for code in (0, 18):
            with self.subTest(code=code), patch.object(control, "compose", return_value=code) as compose:
                self.assertEqual(code, control.temporary_master(self.stand, "up", "cluster"))
                compose.assert_called_once_with(self.stand, "--profile", "temporary-master", "up", "-d", "--build",
                                                "--no-deps", "example-m4", capture=False)

    def test_down_stops_the_stand_without_volumes_then_resets_state_then_starts_it(self):
        stages = self.return_stages()
        self.assertEqual(0, control.temporary_master(self.stand, "down", "cluster"))
        self.assertEqual([call.down(self.stand), call.reset_test_cluster_state(self.stand),
                          call.up(self.stand, "cluster")], stages.mock_calls)

    def test_a_failed_step_of_the_return_answers_with_its_code_and_stops_the_rest(self):
        order = ["down", "reset_test_cluster_state", "up"]
        for index, name in enumerate(order):
            with self.subTest(step=name):
                stages = self.return_stages(**{name: 21 + index})
                self.assertEqual(21 + index, control.temporary_master(self.stand, "down", "cluster"))
                self.assertEqual(order[:index + 1], [made[0] for made in stages.mock_calls])

    def test_a_stand_without_a_temporary_master_or_an_unknown_action_is_refused_before_docker(self):
        with patch.object(control, "compose") as compose:
            for action in ("up", "down", None):
                with self.subTest(action=action), self.assertRaises(StandRefused) as refused:
                    control.temporary_master(self.plain, action, "cluster")
                self.assertEqual("example has no temporary master (x-hilos-cluster.temporary-master)",
                                 str(refused.exception))
            for action in ("restart", None):
                with self.subTest(action=action), self.assertRaises(StandRefused) as refused:
                    control.temporary_master(self.stand, action, "cluster")
                self.assertEqual("usage: cluster temporary-master {up|down}", str(refused.exception))
        compose.assert_not_called()

    def test_an_existing_container_counts_as_a_node_even_when_it_is_killed(self):
        # `ps -a` names a killed container exactly as it names a running one.
        reply = control.Outcome(0, "example-cli\nexample-m1\nexample-m4\nexample-s1\n", "")
        with patch.object(control, "compose", return_value=reply) as compose:
            found = control.as_it_stands(self.stand)
        compose.assert_called_once_with(self.stand, *LISTED)
        self.assertEqual(["m1", "m4", "s1"], list(found.members))
        self.assertEqual(["m1", "m4"], found.masters)

    def test_a_missing_container_leaves_the_stand_as_declared_and_a_docker_refusal_is_said(self):
        with patch.object(control, "compose", return_value=control.Outcome(0, "example-m1\nexample-s1\n", "")):
            self.assertIs(self.stand, control.as_it_stands(self.stand))
        for err, said in (("a warning\ncannot reach the daemon\n", "cannot reach the daemon"), ("", "19")):
            with self.subTest(err=err), patch.object(control, "compose", return_value=control.Outcome(19, "", err)):
                with self.assertRaises(StandRefused) as refused:
                    control.as_it_stands(self.stand)
                self.assertEqual(f"example: cannot list its containers: {said}", str(refused.exception))

    def test_a_stand_without_a_temporary_master_does_not_ask_docker(self):
        with patch.object(control, "compose") as compose:
            self.assertIs(self.plain, control.as_it_stands(self.plain))
        compose.assert_not_called()

    def test_start_recreate_and_logs_name_the_profile_of_a_node_that_has_one(self):
        joined = self.stand.with_temporary_master()
        done = control.Outcome(0, "", "")
        for node, profile in (("m4", ["--profile", "temporary-master"]), ("m1", [])):
            service = f"example-{node}"
            with self.subTest(node=node), patch.object(control, "compose", side_effect=[done, done, 0]) as compose:
                self.assertEqual(f"cluster: started {service}-c\n", control.start(joined, node, timeout=7).out)
                self.assertEqual(f"cluster: recreated {service}-c\n", control.recreate(joined, node).out)
                self.assertEqual(0, control.logs(joined, node))
                self.assertEqual([call(joined, *profile, "up", "-d", service, timeout=7),
                                  call(joined, *profile, "up", "-d", "--force-recreate", service),
                                  call(joined, *profile, "logs", "-f", service, capture=False)],
                                 compose.call_args_list)


if __name__ == "__main__":
    unittest.main()
