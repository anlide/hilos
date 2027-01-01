"""The temporary master is declared beside the stand and counted among its nodes only on request."""

import unittest
from pathlib import Path

from stand import StandRefused, stand_from_config


def temporary_master_config():
    """A stand of two members, a stranger and a temporary master, as `docker compose config` says it."""
    services = {"example-cli": {}}
    for index, (node, role, profiles) in enumerate((("m1", "master", []), ("s1", "slave", []),
                                                    ("x1", "master", ["stranger"]),
                                                    ("m4", "master", ["temporary-master"]))):
        service = f"example-{node}"
        services[service] = {
            "container_name": f"{service}-c",
            "environment": {"CLUSTER_ENABLED": "true", "CLUSTER_NODE_ID": node,
                            "CLUSTER_NODE_NAME": node, "CLUSTER_NODE_ROLE": role},
            "networks": {"nodes": {"ipv4_address": f"192.0.2.{10 + index}"}},
            "profiles": profiles,
            "volumes": [{"type": "bind", "source": f"/example/demo/data/logs-cluster/{node}",
                         "target": "/var/log/hilos"}],
        }
    return {"name": "example", "services": services, "networks": {"nodes": {"name": "example-nodes"}},
            "x-hilos-cluster": {"cli": "example-cli", "stranger": "x1", "temporary-master": "m4",
                                "scenarios": [1]}}


def parsed_stand(config):
    return stand_from_config("example.yml", Path("/example/demo/docker/docker-compose.cluster.yml"), config)


class StandTemporaryMasterTest(unittest.TestCase):
    def test_declared_temporary_master_is_read_but_is_not_a_member(self):
        stand = parsed_stand(temporary_master_config())
        self.assertEqual(("m4", "example-m4", "temporary-master"),
                         (stand.temporary_master.id, stand.temporary_master.service, stand.temporary_master.profile))
        self.assertEqual(["m1", "s1"], list(stand.members))
        self.assertEqual(["m1"], stand.masters)
        config = temporary_master_config()
        del config["x-hilos-cluster"]["temporary-master"]
        self.assertIsNone(parsed_stand(config).temporary_master)

    def test_with_temporary_master_counts_it_in_a_copy_and_leaves_the_stand_as_it_was(self):
        stand = parsed_stand(temporary_master_config())
        joined = stand.with_temporary_master()
        self.assertEqual(["m1", "m4", "s1"], list(joined.members))
        self.assertEqual(["m1", "m4"], joined.masters)
        self.assertEqual(["s1"], joined.slaves)
        self.assertIs(stand.temporary_master, joined.member("m4"))
        self.assertEqual(joined, joined.with_temporary_master())
        self.assertEqual(["m1", "s1"], list(stand.members))
        self.assertEqual(["m1"], stand.masters)

    def test_a_node_that_cannot_be_the_temporary_master_is_refused_by_the_key_that_names_it(self):
        cases = [("m9", "master", "which is not a node under a profile"),
                 ("m1", "master", "which is not a node under a profile"),
                 ("m4", "slave", "which is not a master"),
                 ("x1", "master", "which is the stranger of the stand")]
        for node, role, reason in cases:
            with self.subTest(node=node, role=role):
                config = temporary_master_config()
                config["x-hilos-cluster"]["temporary-master"] = node
                config["services"]["example-m4"]["environment"]["CLUSTER_NODE_ROLE"] = role
                with self.assertRaises(StandRefused) as refused:
                    parsed_stand(config)
                self.assertEqual(f"example.yml: x-hilos-cluster.temporary-master names {node}, {reason}",
                                 str(refused.exception))

    def test_node_finds_the_temporary_master_while_member_does_not(self):
        stand = parsed_stand(temporary_master_config())
        self.assertIs(stand.temporary_master, stand.node("m4"))
        self.assertIs(stand.stranger, stand.node("x1"))
        self.assertIs(stand.members["m1"], stand.node("m1"))
        with self.assertRaisesRegex(StandRefused, "unknown node 'm4'"):
            stand.member("m4")


if __name__ == "__main__":
    unittest.main()
