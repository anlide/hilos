#!/usr/bin/env python3
"""
cluster.py - the multi-node daemon-cluster e2e harness (HIL-185), shared by every demo that
has a cluster stand: the controller of the stand and its scenario matrix in one program. The
stand is not remembered here - it is read from the compose file named on the command line,
afresh on every command (stand.py says what is read and from where).

Usage: framework/docker/cluster/run <compose-file> <command> [args]
  (the compose file relative to the current directory; a demo calls
  ../../framework/docker/cluster/run from its composer scripts)

  up                   build and recreate default services in one Compose up, retaining DB
                       and protected-mode stores; nodes roll the schema out under a DB claim.
  down [--volumes]     stop and remove the stack (add --volumes to wipe the DB)
  restart              down without volumes, then up; retain DB and protected mode
  status               docker ps for the stack + a one-line inspect per node
  inspect <node>       print a node's test:cluster:inspect JSON
  inspect-local <node> the same, asked from inside the node's own container
  client <node> <cmd> [args]  run a test:cluster:client:* command on a node
  entry-upgrade [<master>]  upgrade through the stand entry (scenario 33, HIL-1304)
  entry-welcome <master> [<token>] [<pass>]  welcome verdict through the stand entry (scenario 34, HIL-1305)
  direct-upgrade <node>    upgrade directly on a node (scenario 33, HIL-1304)
  entry-hold <master> up|down  keep or close a socket through the entry (scenario 33, HIL-1304)
  liveness-hold <name> up <master>|answer|silent|flood|state|down
                       hold a raw socket through the entry that answers the master's pings,
                       keeps silent or floods it with pings, and print what it saw
                       (scenario 46, HIL-1566)
  kill <node>          docker kill -9 a node container (simulate node-down)
  start <node>         (re)start a node container, reusing it as it is
  recreate <node>      replace a node with a pristine container
  crash-daemon <node>  SIGKILL the daemon inside a live node container
  restart-daemon <node>  ask the verified watchdog PID 1 to restart its current child in place
  freeze-daemon <node> SIGSTOP only the master daemon inside a live node container
  watchdog-expire-heartbeat <node>  SIGUSR1 the verified watchdog PID 1 to expire heartbeat
  watchdog-expire-stop <node>  SIGUSR2 the verified watchdog PID 1 to expire hang stop grace
  kill-worker <node> <i>  SIGKILL worker #i inside a live node container, its daemon kept
  freeze-worker <node>  SIGSTOP one worker inside a live node container (a hung orphan, scenario 9)
  container-id <node>  print a node's docker container id
  container-log <node> print a node's container log so far (docker logs, no follow)
  partition <node>     disconnect a node from the cluster network
  heal <node>          reconnect a node to the cluster network (static IP)
  cut <node>...        cut nodes off the rest of the stand together, their links kept (HIL-1287)
  mend <node>...       lift a cut
  logs <node>          follow a node's container logs
  stranger up|down     start / remove the stand's stranger, a node certified by an authority
                       the cluster does not trust (HIL-1034, scenario 17)
  temporary-master up|down
                       up: build and start the stand's temporary master alone, leaving the
                       running nodes as they are; down: return the stand to its declared nodes -
                       stop all, reset saved placement and voter state, up - with the database
                       and volumes kept, whether that master is alive, killed or absent. While
                       its container exists, status, logs and the node commands count it as a
                       node, except the entry-* ones: the entry does not serve it (HIL-2794)
  own-directory <node> on|off
                       recreate a node with an empty copy of the stand's cluster directory
                       of its own / back on the stand's (scenario 29, HIL-1243)
  own-env <node> NAME=value...|off  recreate a node with environment values of its own
                       / back on the stand's (scenario 32, HIL-1274; several, scenario 46)
  db-sql <statement> [<member>]
                       run one SQL statement in the stand's database, or on one member of a
                       clustered one (scenario 26, HIL-1230), and print its rows (scenario 22
                       reads and replaces the database marker, HIL-1206)
  db-log <member>      print one database member's container log so far; scenario 31 uses it
                       to name why a replica stopped (HIL-1229)
  db-kill <member>     SIGKILL one member of a clustered database (scenario 27, HIL-1231)
  db-start <member>    start that member's existing container again
  db-voter-kill <voter>  SIGKILL one database voter, retaining its container
  db-voter-start <voter>  start that database voter's service again
  db-voter-log <voter>  print one database voter's container log so far, without following
  db-cut <server>...   cut data members or voters off the other database servers
  db-mend <server>...  lift a database cut from both sides
  db-proxy             print the state of every server behind the stand's database proxy
  scenarios [n ...]    run the scenario matrix on a fresh stand: the stand's scenarios, or
                       the ones named, which must be the stand's; open saved freezes via CLI
  e2e [--daemon | --require-after-loss] [Playwright args]  run the browser suite on a fresh stand:
                       selected main phases, then quarantine after-loss/live, daemon last;
                       --require-after-loss requires live, a slave stop and verified after-loss;
                       --daemon selects daemon only; pointed live does not add daemon;
                       clear old logs, preserve freeze stores and open through their owners
  unit                 run harness unit tests without loading or starting a stand

Exit code: 0 done (a green matrix), 1 failed (a red matrix), 2 the stand or the call refused.
"""

import sys

if sys.version_info < (3, 10):
    print("cluster: Python 3.10+ required for a direct call; use "
          "framework/docker/cluster/run <compose-file> <command> [args]", file=sys.stderr)
    sys.exit(2)

# The harness runs from the repository: keep the interpreter's bytecode cache out of the tree.
sys.dont_write_bytecode = True

import os  # noqa: E402
import pathlib  # noqa: E402
import shlex  # noqa: E402
import subprocess  # noqa: E402
import control  # noqa: E402 - after the bytecode switch, which has to precede the import
import browser  # noqa: E402
import scenarios  # noqa: E402
from stand import StandRefused, load_stand  # noqa: E402

REFUSED = 2

# Internal entry for the demos' existing Composer authoring alias.
TIME_ZONE_COMMAND = "_e2e-time-zone"
COMMANDS = ("up", "down", "restart", "status", "inspect", "inspect-local", "client",
            "entry-upgrade", "entry-welcome", "direct-upgrade", "entry-hold", "liveness-hold",
            "kill", "start", "recreate", "crash-daemon", "restart-daemon", "kill-worker", "freeze-worker",
            "freeze-daemon", "watchdog-expire-heartbeat", "watchdog-expire-stop",
            "container-id", "container-log",
            "partition", "heal", "cut", "mend", "logs",
            "stranger", "temporary-master", "own-directory", "own-env", "db-sql", "db-log", "db-kill", "db-start",
            "db-voter-kill", "db-voter-start", "db-voter-log", "db-cut", "db-mend",
            "db-proxy", "scenarios", "e2e", "unit")
# The commands that address the stand as it stands now, its raised temporary master included.
# The entry does not serve that master, and every other command takes the stand as declared.
AS_IT_STANDS = ("status", "logs", *(name for name in control.NODE_COMMANDS if not name.startswith("entry-")))


def check_registry(stand, shown):
    """Every scenario the stand names is one the harness has; `shown` names the compose file."""
    known = {scenario.number for scenario in scenarios.SCENARIOS}
    for number in stand.scenarios:
        if number not in known:
            raise StandRefused(f"{shown}: x-hilos-cluster.scenarios names {number}, "
                               "which the harness does not have")


def run_scenarios(stand, args, prog):
    """The matrix on a FRESH stand, after the named scenarios are checked against its shape."""
    for arg in args:
        if not arg.isdigit() or int(arg) not in stand.scenarios:
            raise StandRefused(f"scenario {arg} is not one of this stand's: "
                               f"{', '.join(str(n) for n in stand.scenarios)}")
    numbers = [int(arg) for arg in args] or stand.scenarios
    for scenario in scenarios.SCENARIOS:
        if scenario.number in numbers:
            lack = scenarios.unmet_need(stand, scenario)
            if lack is not None:
                raise StandRefused(f"{stand.project} cannot carry scenario {scenario.name}: {lack}")

    # A FRESH stack, not merely a running one. The matrix used to leave the fleet dead behind it -
    # scenario 9 recreates a data-plane container faster than the failover grace, and its agents
    # never came back while the leader went on reporting them `started` (P-152) - so a second run
    # over the same stack read that lie and failed the RT scenarios, the only ones that need agents
    # actually running rather than a topology that converged. Since HIL-719 the fleet survives a
    # recreate, and scenario 16 asserts it does. The stack is still replaced every time, because
    # reusing it was never right on its own terms: nothing survives this matrix anyway, since it
    # kills, partitions and recreates every node it touches. The image build behind `up` is a cache
    # hit, so the price is one container recreate.
    #
    # `--volumes` on top of that since HIL-712: the schema of a stand is created by the
    # mariadb image from MYSQL_DATABASE, and an image only does that on the FIRST
    # boot of its data directory. A data directory left over from a run with a different schema
    # name would therefore never get one, and the nodes would not find the database
    # they are configured for. Wiping it also keeps the settings row scenario 11
    # writes from surviving into the next matrix, and it is what gives scenario 21 its
    # empty database: the nodes starting together roll the schema out once (HIL-1228).
    code = control.down(stand, volumes=True)
    if code == 0:
        code = control.reset_test_cluster_state(stand)
    if code == 0:
        code = control.up(stand, prog)
    if code != 0:
        print(f"cluster: the stand did not come up (exit {code}); no scenario ran", file=sys.stderr)
        return 1
    control.ensure_open_for_tests(stand, scenarios.CONVERGE_TIMEOUT)
    return scenarios.run_matrix(stand, numbers)


def run_e2e(stand, args, prog):
    """Boot once, then let the browser plan finish main before its quarantine tail."""
    if stand.e2e is None:
        raise StandRefused(f"{stand.compose}: no e2e block in x-hilos-cluster")
    browser.daemon_phase_selected(stand, args)
    if "--list" in args:
        if "--daemon" in args and "daemon" in browser.FLAKY_SKIP:
            return browser.run(stand, args)
        return browser.list_tests(stand, args)
    bundle = stand.demo_dir / "frontend" / "dist"
    if not any((bundle / name).is_file() for name in ("index.html", "index.csr.html")):
        raise StandRefused(f"e2e: no index.html or index.csr.html at {bundle} - build it: composer run test:e2e-build")
    code = control.down(stand, volumes=True)
    if code == 0:
        code = control.clear_test_logs(stand)
    if code == 0:
        code = control.up(stand, prog)
    if code == 0:
        control.ensure_open_for_tests(stand, scenarios.CONVERGE_TIMEOUT)
    if code == 0:
        code = control.up_e2e(stand)
    if code != 0:
        print(f"cluster e2e: the stand did not come up (exit {code}); no browser ran", file=sys.stderr)
        return 1
    return browser.run(stand, args)


def dispatch(stand, command, args, prog):
    if command == "up":
        return control.up(stand, prog)
    if command == "down":
        if args not in ([], ["--volumes"]):
            raise StandRefused("usage: cluster down [--volumes]")
        return control.down(stand, volumes=bool(args))
    if command == "restart":
        return control.restart(stand, prog)
    if command == "temporary-master":
        return control.temporary_master(stand, args[0] if len(args) == 1 else None, prog)
    if command == "status":
        return control.status(stand)
    if command == "logs":
        return control.logs(stand, args[0] if args else "")
    if command == "scenarios":
        return run_scenarios(stand, args, prog)
    if command == "e2e":
        return run_e2e(stand, args, prog)
    outcome = control.execute(stand, command, *args)
    sys.stdout.write(outcome.out)
    sys.stderr.write(outcome.err)
    return 0 if outcome.code == 0 else 1


def configure_test_localhost(compose):
    """Use the same Compose interpolation source as the test stand's published HTTPS port."""
    port = os.environ.get("NGINX_TEST_HTTPS_PORT")
    if port is None:
        result = subprocess.run(
            ["docker", "compose", "-f", str(pathlib.Path(compose).resolve()), "config", "--environment"],
            capture_output=True, text=True,
        )
        if result.returncode:
            raise StandRefused(f"{compose}: cannot resolve the Compose interpolation environment")
        for line in result.stdout.splitlines():
            name, _, value = line.partition("=")
            if name == "NGINX_TEST_HTTPS_PORT":
                os.environ[name] = value
                port = value
                break
    if port == "0":
        os.environ["_HILOS_TEST_LOCALHOST_ORIGIN"] = ""


def run_e2e_time_zone(compose, args):
    """Pipe the project's time-zone metadata to the browser-based authoring tool."""
    if len(args) < 3:
        raise StandRefused("time-zone authoring requires a PHP service, a Node service and a project facade")
    php_service, node_service, facade, *options = args
    run = ["docker", "compose", "-f", compose, "--profile", "e2e", "run",
           "--quiet-build", "--rm", "--no-deps", "-T", "--entrypoint"]
    scripts = "/hilos/framework/frontend/scripts"
    # Finish the first run before the second can try to create the same network.
    metadata = subprocess.run(
        [*run, "php", php_service, f"{scripts}/e2e-time-zone-env.php", facade],
        stdout=subprocess.PIPE,
    )
    generator = subprocess.run(
        [*run, "node", node_service, f"{scripts}/e2e-time-zone.mjs", *options],
        input=metadata.stdout,
    )
    return generator.returncode or metadata.returncode


def main(argv):
    # Line by line, so a runner streaming this into its log sees each line when it is said, in
    # order with what the docker commands print between them.
    sys.stdout.reconfigure(line_buffering=True)
    prog = str(pathlib.Path(argv[0]).with_name("run"))
    # Scenario-driven restarts also use argv[0] for their follow-up commands.
    argv[0] = prog
    if len(argv) < 3 or argv[2] not in (*COMMANDS, TIME_ZONE_COMMAND):
        print(f"cluster: usage: {prog} <compose-file> {{{'|'.join(COMMANDS)}}} [args]", file=sys.stderr)
        return REFUSED
    compose, command, args = argv[1], argv[2], argv[3:]
    try:
        if command == "unit":
            if args:
                raise StandRefused("usage: cluster unit")
            import unittest
            suite = unittest.defaultTestLoader.discover(str(pathlib.Path(__file__).parent), pattern="test_*.py")
            return 0 if unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful() else 1
        configure_test_localhost(compose)
        if command == TIME_ZONE_COMMAND:
            return run_e2e_time_zone(compose, args)
        stand = load_stand(compose)
        check_registry(stand, compose)
        if command in AS_IT_STANDS:
            stand = control.as_it_stands(stand)
        return dispatch(stand, command, args, shlex.join([prog, compose]))
    except StandRefused as refusal:
        print(f"cluster: {refusal}", file=sys.stderr)
        return REFUSED


if __name__ == "__main__":
    sys.exit(main(sys.argv))
