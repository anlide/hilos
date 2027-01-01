"""
control.py - the host-side controller of a cluster stand (HIL-185), for any stand the harness
reads (stand.py). Preview-style: a thin orchestrator over `docker compose` plus the six fault
switches the scenarios need - `docker kill -9` (node-down / failover),
`docker network disconnect` (partition / split-brain), a SIGKILL of the daemon or one worker
inside a live container (crash recovery / partial failure), a SIGSTOP of one worker (a hung
orphan, scenario 9), and a blackhole route between an island of nodes and the rest of the stand
(a partition that keeps the island linked within itself, scenario 36, HIL-1287) - and one lever
on the stand's database, `db-sql` (a node reading another database marker, HIL-1206; each
member of a clustered database asked, HIL-1230). It also recreates a node with an empty copy of
the stand's cluster directory of its own: the directory guard refuses it (HIL-1242/HIL-1243).
Assertions live in the scenario matrix (scenarios.py), which reads each node's
`test:cluster:inspect` reply and compares it against the expected invariants. It can also
recreate a node with environment values of its own (scenario 32, HIL-1274; several at once for
scenario 46, HIL-1566), and hold a raw browser socket through the entry that answers the master's
pings, keeps silent or floods it, as it is told (scenario 46, HIL-1566).

A command that the scenarios drive answers with an Outcome - its exit code, what it would print,
and what it would complain - and prints nothing itself: the matrix reads the answer, and
cluster.py prints it for a person. The commands only a person runs (up, down, status, logs)
print as they go.

Ordinary up prepares shared outputs with logged nodes stopped, then builds and recreates the
default services. Up, down and restart preserve saved protected mode, placement and voter state.
Only down with volumes wipes the database. Fresh test startup resets saved placement and voter
state with nodes stopped. Browser startup does this as part of log cleanup, preserving every
freeze store and .gitkeep. Tests open recognized freezes through existing owner commands before
fleet readiness. A stand that declares a temporary master returns to its own nodes through
`temporary-master down`: every node stopped, saved placement and voter state reset, then an
ordinary up, with the database and volumes kept.
"""

import csv
import json
import os
import pathlib
import posixpath
import re
import shlex
import subprocess
import sys
import tempfile
import time
from collections import namedtuple
from concurrent.futures import ThreadPoolExecutor

from stand import TEST_LOG_TARGET, StandRefused, resolved_config

Outcome = namedtuple("Outcome", "code out err")

# Run application writers as the owner of the node or CLI application bind.
WRITER_EXEC = ["sh", "/hilos/framework/docker/test-writer-exec.sh", "/app", "--"]
CLI_ENTRY = [*WRITER_EXEC, "php", "backend/Bootstrap/cli.php"]
# The helper that steps into a node's network namespace to lay or lift a blackhole route - busybox
# `ip` does it, and the node images carry no ip tool (HIL-1287).
NETNS_IMAGE = "alpine:3.24.2"
# What a node saves beside its logs about its placement mode and its voter set, unfinished writes
# included: the files reset_test_cluster_state() removes.
CLUSTER_STATE_FILES = ("placement-mode.state.json", "placement-mode.state.json.tmp",
                       "voter-set.state.json", "voter-set.state.json.tmp")


def _run(args, merge_stderr=False, input_text=None, timeout=None):
    """Run a command for its outcome, capturing both streams (or one merged stream)."""
    proc = subprocess.run(args, input=input_text, text=True, stdout=subprocess.PIPE,
                          stderr=subprocess.STDOUT if merge_stderr else subprocess.PIPE,
                          timeout=timeout)
    return Outcome(proc.returncode, proc.stdout or "", proc.stderr or "")


def _said(outcome, line):
    """The outcome of a switch that succeeded quietly, with the line saying what it did."""
    if outcome.code != 0:
        return outcome._replace(out="")
    return Outcome(0, line + "\n", outcome.err)


def compose(stand, *args, capture=True, timeout=None):
    """`docker compose` on the stand's file: an Outcome when captured, the exit code otherwise."""
    command = ["docker", "compose", "-f", str(stand.compose), *args]
    if capture:
        return _run(command, timeout=timeout)
    return subprocess.run(command, timeout=timeout).returncode


def _cli_profiles(stand):
    return [flag for profile in stand.cli_profiles for flag in ("--profile", profile)]


# ------------------------------------------------------------------ stand lifecycle

def _node_profile(node):
    """The flags that let compose find a node's service under its profile; none for an ordinary node."""
    return ["--profile", node.profile] if node.profile is not None else []


def _profiled_nodes(stand):
    """The declared nodes that do not come up with the stand: the stranger and the temporary master."""
    return [node for node in (stand.stranger, stand.temporary_master) if node is not None]


def _logged_nodes(stand):
    """Every node of the stand that writes logs: the members, then the nodes under a profile."""
    return [*stand.members.values(),
            *(node for node in _profiled_nodes(stand) if node.id not in stand.members)]


def _test_log_root(stand):
    """The host log root belonging to this demo's cluster stand."""
    return stand.demo_dir.resolve() / "data/logs-cluster"


def _require_cli_log_bind(stand):
    """Check the selected CLI's resolved mounts before preparing fresh test outputs."""
    if stand.cli_inherits_mounts:
        raise StandRefused(f"{stand.compose}: CLI service {stand.cli_service} uses volumes_from, "
                           "which fresh test cleanup does not support")
    root = _test_log_root(stand)
    mount = stand.cli_log_mount
    if mount is None:
        actual = f"missing mount at {TEST_LOG_TARGET}"
    else:
        source = mount.get("source")
        kind = mount.get("type")
        read_only = mount.get("read_only", False)
        if kind == "bind" and not read_only and source and pathlib.Path(source) == root:
            target_root = pathlib.PurePosixPath(TEST_LOG_TARGET)
            for target in stand.cli_other_mount_targets:
                path = pathlib.PurePosixPath(posixpath.normpath("/" + target.lstrip("/")))
                if path.is_relative_to(target_root):
                    raise StandRefused(f"{stand.compose}: CLI service {stand.cli_service} needs a writable bind "
                                       f"{root} -> {TEST_LOG_TARGET}, but has another mount at {target}")
            return
        access = "read-only" if read_only else "read-write"
        actual = f"{access} {kind} mount {source or '(no source)'} -> {TEST_LOG_TARGET}"
    raise StandRefused(f"{stand.compose}: CLI service {stand.cli_service} needs a writable bind "
                       f"{root} -> {TEST_LOG_TARGET}, found {actual}")


def _test_log_directories(stand):
    """Map node log sources to the explicit CLI log-root bind before any cleanup.

    Only strict descendants of the demo's data/logs-cluster root are reachable.
    Refuse traversal and symlink ancestors instead of normalizing an unsafe source.
    """
    root = _test_log_root(stand)
    paths = []
    for node in _logged_nodes(stand):
        source = node.log_dir.absolute()
        if ".." in source.parts or any(path.is_symlink() for path in (*reversed(source.parents), source)):
            raise StandRefused(f"{stand.project}: node {node.id} has an unsafe log source: {node.log_dir}")
        try:
            inside = source.relative_to(root)
        except ValueError:
            raise StandRefused(f"{stand.project}: node {node.id} logs to {node.log_dir}, outside "
                               f"{root}, which the cli log-root bind cannot reach") from None
        if not inside.parts:
            raise StandRefused(f"{stand.project}: node {node.id} logs to the shared log root")
        paths.append(f"{TEST_LOG_TARGET}/{inside.as_posix()}")
    return paths


def _running_logged_nodes(stand):
    """Read every profile so a running stranger or temporary master cannot escape the stopped barrier."""
    running = compose(stand, "--profile", "*", "ps", "--status", "running", "--services")
    return running, set(running.out.splitlines()) & {node.service for node in _logged_nodes(stand)}


def _prepare_test_outputs(stand):
    """Heal the CLI's declared roots and the common log tree before any node writer starts."""
    _test_log_directories(stand)
    running, live = _running_logged_nodes(stand)
    if running.code != 0:
        return running.code
    if live:
        raise StandRefused(f"test output preparation needs stopped nodes: {', '.join(sorted(live))}")
    script = f'''export HILOS_TEST_WRITE_DIRS="$HILOS_TEST_WRITE_DIRS {TEST_LOG_TARGET}"
exec sh /hilos/framework/docker/test-writer-entrypoint.sh true
'''
    return compose(stand, *_cli_profiles(stand), "run", "--build", "--rm", "--no-deps",
                   "--entrypoint", "sh", stand.cli_service, "-eu", "-c", script, capture=False)


def _clean_test_logs(stand, cleanup):
    """Run the selected preflight and cleanup in one CLI invocation as the test writer."""
    directories = _test_log_directories(stand)
    _require_cli_log_bind(stand)
    code = _prepare_test_outputs(stand)
    if code != 0:
        return code
    check_entries = r'''for path do
    parent=${path%/*}
    if [ -w "$parent" ] && [ -x "$parent" ]; then
        # A sticky directory also requires ownership of the parent or of the entry itself.
        if [ ! -k "$parent" ] || [ -O "$parent" ] || [ "$(stat -c %u -- "$path")" = "$(id -u)" ]; then
            continue
        fi
    fi
    if [ ! -L "$path" ] && [ -d "$path" ]; then
        # The second browser pass only removes directories left empty by cleanup.
        kept=$(find "$path" -mindepth 1 \( -name .gitkeep -o -name 'protected-mode.state.json*' \) -print -quit)
        [ -z "$kept" ] || continue
    fi
    printf 'test log entry cannot be removed: %s (parent: %s)\n' "$path" "$parent" >&2
    exit 1
done
'''
    script = '''set -efu
for directory do
    rest=${directory#/}
    path=
    while [ -n "$rest" ]; do
        path=$path/${rest%%/*}
        if [ -L "$path" ]; then
            echo "test log path crosses a symlink: $path" >&2
            exit 1
        fi
        if [ -e "$path" ] && [ ! -d "$path" ]; then
            echo "test log path is not a directory: $path" >&2
            exit 1
        fi
        if [ -d "$path" ] && [ ! -x "$path" ]; then
            echo "test log directory cannot be traversed: $path" >&2
            exit 1
        fi
        case "$rest" in
            */*) rest=${rest#*/} ;;
            *) rest= ;;
        esac
    done
done
''' + f"state_files={shlex.quote(' '.join(CLUSTER_STATE_FILES))}\n" + '''for directory do
    for name in $state_files; do
        path=$directory/$name
        if [ ! -L "$path" ] && [ -d "$path" ]; then
            echo "test state path is a directory: $path" >&2
            exit 1
        fi
    done
done
''' + f"check_entries={shlex.quote(check_entries)}\n" + cleanup
    return compose(stand, *_cli_profiles(stand), "run", "--build", "--rm", "--no-deps",
                   stand.cli_service, "sh", "-c", script, "cluster-test-log-reset",
                   *directories, capture=False)


def reset_test_cluster_state(stand):
    """Reset placement and voter state in each stopped node's log root, for a fresh scenario run
    or for the stand's return from its temporary master."""
    return _clean_test_logs(stand, '''for directory do
    for name in $state_files; do
        path=$directory/$name
        if [ -L "$path" ] || [ -e "$path" ]; then
            sh -eu -c "$check_entries" cluster-test-log-access "$path"
        fi
    done
done
for directory do
    for name in $state_files; do
        rm -f -- "$directory/$name"
    done
done
''')


def clear_test_logs(stand):
    """Clear old browser logs, placement and voter state, keeping .gitkeep and every freeze store."""
    return _clean_test_logs(stand, '''mkdir -p "$@"
find "$@" -depth -mindepth 1 ! -name .gitkeep ! -name 'protected-mode.state.json*' \\
    -exec sh -eu -c "$check_entries" cluster-test-log-access {} +
find "$@" -depth -mindepth 1 ! -type d ! -name .gitkeep ! -name 'protected-mode.state.json*' -delete
find "$@" -depth -mindepth 1 -type d ! -name .gitkeep ! -name 'protected-mode.state.json*' -empty -delete
''')


def up(stand, prog):
    """Build and recreate the default Compose services, retaining database and freeze stores."""
    _test_log_directories(stand)
    running, live = _running_logged_nodes(stand)
    if running.code != 0:
        return running.code
    if live:
        code = compose(stand, "--profile", "*", "stop", *sorted(live), capture=False)
        if code != 0:
            return code
    print("cluster: preparing shared outputs with nodes stopped...", flush=True)
    code = _prepare_test_outputs(stand)
    if code != 0:
        return code
    print(f"cluster: starting {len(stand.members)} nodes and the cli container...", flush=True)
    code = compose(stand, "up", "-d", "--build", "--force-recreate", capture=False)
    if code != 0:
        return code
    for node in _profiled_nodes(stand):
        if node.service in live:
            code = compose(stand, "up", "-d", "--build", "--no-deps", node.service, capture=False)
            if code != 0:
                return code
    print("cluster: up. Give the mesh a few seconds to elect a leader, then:")
    print(f"  {prog} status      # see roster + leader per node")
    print(f"  {prog} scenarios   # run the assertion matrix")
    return 0


def down(stand, volumes=False):
    """Stop the stand; `volumes` also wipes its database after every server stops.

    Compose removes named volumes. Host-memory directories need a container of the database's
    own image: its files belong to the database user, which the host cannot remove directly.
    """
    code = compose(stand, "--profile", "*", "down", *(["-v"] if volumes else []), capture=False)
    if code != 0 or not volumes:
        return code
    for server in stand.database_servers:
        if server.data_dir is None or not os.path.isdir(server.data_dir):
            continue
        outcome = _run(["docker", "run", "--rm", "-v", f"{server.data_dir}:/data",
                        "--entrypoint", "find", server.image, "/data", "-mindepth", "1", "-delete"])
        if outcome.code != 0:
            error = next((line for line in reversed(outcome.err.splitlines()) if line.strip()), str(outcome.code))
            print(f"cluster: could not wipe {server.data_dir}: {error}", file=sys.stderr)
            return 1
        print(f"cluster: wiped {server.data_dir}", flush=True)
    return 0


def start_database(stand):
    """Mount only the retained database for SQL cleanup while application writers are down."""
    assert stand.database is not None and len(stand.database_servers) == 1, "expected one database for account cleanup"
    return compose(stand, "up", "-d", "--no-deps", "--wait", stand.database.service, capture=False)


def up_e2e(stand):
    """Raise the browser profile services after the cluster members and entry are running."""
    return compose(stand, "--profile", "e2e", "up", "-d", "--build", *stand.e2e.services, capture=False)


def run_e2e_runner(stand, env, *argv, no_deps=False):
    """Run one Playwright-side command with the cluster browser environment."""
    flags = [part for key, value in env.items() for part in ("-e", f"{key}={value}")]
    dependencies = ["--no-deps"] if no_deps else []
    return compose(stand, "--profile", "e2e", "run", "--rm", *dependencies, *flags,
                   stand.e2e.runner_service, *argv, capture=False)


def restart(stand, prog):
    code = down(stand)
    return code if code != 0 else up(stand, prog)


def temporary_master(stand, action, prog):
    """The temporary master of the stand (HIL-2794): up on its own, without touching the running
    nodes; down returns the whole stand to the nodes it declares, whether that master is alive,
    killed or was never raised. Answers with the exit code of the step that failed, or 0."""
    node = stand.temporary_master
    if node is None:
        raise StandRefused(f"{stand.project} has no temporary master (x-hilos-cluster.temporary-master)")
    if action == "up":
        return compose(stand, *_node_profile(node), "up", "-d", "--build", "--no-deps", node.service,
                       capture=False)
    if action == "down":
        # The surviving nodes may have saved a voter set that names it, so removing its container
        # alone would leave them a set they were not declared with.
        code = down(stand)
        if code == 0:
            code = reset_test_cluster_state(stand)
        return code if code != 0 else up(stand, prog)
    raise StandRefused("usage: cluster temporary-master {up|down}")


def as_it_stands(stand):
    """The stand a person's command addresses now: with its temporary master among the members
    while that container exists, running or killed. `cut` isolates by the list of members, and a
    node missing from the list would stay a bridge between the sides."""
    if stand.temporary_master is None:
        return stand
    present = compose(stand, "--profile", "*", "ps", "-a", "--services")
    if present.code != 0:
        said = present.err.strip().splitlines()
        raise StandRefused(f"{stand.project}: cannot list its containers: {said[-1] if said else present.code}")
    return stand.with_temporary_master() if stand.temporary_master.service in present.out.splitlines() else stand


# ------------------------------------------------------------------ reading the nodes

def inspect(stand, node_id, *, timeout=None):
    """A node's test:cluster:inspect reply, asked through the cli container."""
    # The cli container faces every node, so it carries no HILOS_DAEMON_HOST of its own and the
    # node's address is named here, per call.
    return client(stand, node_id, "test:cluster:inspect", timeout=timeout)


def inspect_local(stand, node_id, *, timeout=None):
    """Inspect a node from INSIDE its own container over localhost. Needed when the node is
    network-partitioned (unreachable from the shared cli container and from MySQL):
    test:cluster:inspect is DB-free, so it still answers over the local command socket."""
    node = stand.member(node_id)
    return _run(["docker", "exec", "-e", "APP_ENV=test", node.container,
                 *CLI_ENTRY, "test:cluster:inspect"], timeout=timeout)


def client(stand, node_id, *args, timeout=None):
    """Run a CLI command against a node, optionally bounded by a subprocess timeout.

    A scenario opens no browser, so one is attached through test client commands rather than
    by a socket, and addressed/fan-out signals are raised the same way (HIL-668). Test startup
    also uses this channel for protected-mode inspection and the existing owner's open command.
    """
    node = stand.member(node_id)
    return _run(["docker", "exec", "-e", f"HILOS_DAEMON_HOST={node.ip}", stand.cli_container,
                 *CLI_ENTRY, *args], timeout=timeout)


def ensure_open_for_tests(stand, timeout):
    """Open a saved, recognized freeze through its owner before waiting for the test fleet.

    Inspect every master, including while agents are stopped. Only unreachable command channels
    are polled during startup; refusals and malformed replies stop the run. The shared deadline
    bounds subprocesses too. A successful drive still owes an inactive snapshot on every master.
    """
    deadline = time.monotonic() + timeout
    snapshots = {}

    def refuse(node_id, reason):
        snapshot = snapshots.get(node_id, {})
        raise StandRefused(f"test startup: node={node_id} phase={snapshot.get('phase', 'unknown')!r} "
                           f"operation={snapshot.get('operation', 'unknown')!r}: {reason}")

    def call(node_id, command, context):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            refuse(context, f"timeout waiting for {command} on {node_id}")
        try:
            return client(stand, node_id, command, timeout=remaining)
        except subprocess.TimeoutExpired:
            refuse(context, f"timeout running {command} on {node_id}")

    def pause(node_id):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            refuse(node_id, "timeout waiting for all masters to become inactive")
        time.sleep(min(1.0, remaining))  # scenarios.POLL_INTERVAL

    def snapshot(node_id, *, wait_channel=False, context=None):
        context = node_id if context is None else context
        while True:
            outcome = call(node_id, "protected-mode:inspect", context)
            if outcome.code == 0:
                break
            # CommandChannelClientTrait distinguishes an absent channel from a refusal or a
            # daemon that heard the request but never answered. Retry only the absent channel.
            if wait_channel and outcome.err.strip().startswith("Cannot reach the daemon command channel at "):
                pause(context)
                continue
            refuse(context, f"protected-mode:inspect on {node_id} failed: {outcome.err or outcome.out}")
        try:
            data = json.loads(outcome.out)
        except json.JSONDecodeError:
            refuse(context, f"malformed protected-mode:inspect JSON on {node_id}")
        if not isinstance(data, dict):
            refuse(context, f"malformed protected-mode:inspect snapshot on {node_id}")
        snapshots[node_id] = data
        fields = ("rtMounted", "phase", "operation", "initiatorAgentType",
                  "initiatorAgentIndex", "initiatorNodeId")
        if any(field not in data for field in fields) or data.get("rtMounted") is not True:
            refuse(context, f"missing protected-mode snapshot fields or runtime on {node_id}")
        if data["phase"] not in ("inactive", "activating", "active", "verifying", "deactivating"):
            refuse(context, f"invalid protected-mode phase on {node_id}")
        if data["phase"] == "inactive":
            if any(data[field] is not None for field in fields[2:]):
                refuse(context, f"inactive snapshot retains an operation or initiator on {node_id}")
        else:
            opener(node_id)
        return data

    def opener(node_id):
        data = snapshots[node_id]
        operation = data["operation"]
        owner = data["initiatorAgentType"]
        initiator = data["initiatorNodeId"]
        # Both existing carriers are singletons. A different index, even of a recognized type,
        # does not identify the instance that owns these commands.
        if (not isinstance(operation, str) or not operation
                or data["initiatorAgentIndex"] is not None
                or not isinstance(initiator, str) or initiator not in stand.members):
            refuse(node_id, "unknown operation or initiator identity/node")
        if owner == "hilos_index":
            # ProtectedModeTestDriverTrait accepts any nonempty operation except manual
            # maintenance. Identity, rather than an operation-name prefix, identifies its freeze.
            command = ("maintenance:disable" if operation == "manual_maintenance"
                       else "test:protected-mode:open")
        elif owner == "hilos_backup" and operation == "restore":
            command = "protected-mode:open"
        elif owner == "hilos_backup" and operation == "cluster-settle":
            # Scenario 25 uses the backup test driver without starting a restore. Keep its
            # saved freeze on that test-only ladder, separate from the production opener.
            command = "test:backup:freeze-open"
        else:
            refuse(node_id, f"unknown protected-mode owner/operation: {owner!r}")
        return initiator, command

    for node_id in stand.masters:
        snapshot(node_id, wait_channel=True)
    frozen = [node_id for node_id in stand.masters if snapshots[node_id]["phase"] != "inactive"]
    if not frozen:
        return 0
    source = frozen[0]
    identity_fields = ("operation", "initiatorAgentType", "initiatorAgentIndex", "initiatorNodeId")
    identity = tuple(snapshots[source][field] for field in identity_fields)
    for node_id in frozen:
        if tuple(snapshots[node_id][field] for field in identity_fields) != identity:
            refuse(node_id, "masters disagree about the operation or initiator")
    initiator, command = opener(source)
    # A freeze may originate on a slave. Reach its command channel too, without waiting for
    # fleet placement (which a full freeze deliberately prevents).
    current = snapshot(initiator, wait_channel=True, context=source)
    if initiator in stand.masters and (current["phase"] == "inactive"
            or tuple(current[field] for field in identity_fields) != identity):
        refuse(initiator, "initiator snapshot changed before the open command")
    print(f"cluster: opening saved protected mode via {command} on {initiator}", flush=True)
    outcome = call(initiator, command, source)
    if outcome.code != 0:
        refuse(source, f"{command} on {initiator} failed: {outcome.err or outcome.out}")
    while True:
        for node_id in stand.masters:
            snapshot(node_id)
        pending = [node_id for node_id in stand.masters if snapshots[node_id]["phase"] != "inactive"]
        if not pending:
            return 0
        pause(pending[0])


def _upgrade_curl(url, cookie=None, seconds=3, host=None):
    """The browser upgrade request shared by the one-shot and held-socket commands.

    `host` is the name the request asks for when the URL carries an address instead of it: a
    browser opens the entry by its name, the one the stand's HILOS_ORIGINS lists (HIL-2817).
    """
    args = ["curl", "--http1.1", "-k", "-sS", "-D", "-", "-o", "/dev/null", "--max-time", str(seconds),
            "-H", "Connection: Upgrade", "-H", "Upgrade: websocket",
            "-H", "Sec-WebSocket-Version: 13", "-H", "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ=="]
    if host is not None:
        args.extend(["-H", f"Host: {host}"])
    if cookie is not None:
        args.extend(["-H", f"Cookie: hilos_stand_master={cookie}"])
    return [*args, url]


def _upgrade_status(raw):
    """The HTTP status and stand upstream address from curl's response headers."""
    statuses = re.findall(r"^HTTP/1\.[01] (\d{3})", raw, re.M)
    upstream = re.findall(r"^X-Hilos-Stand-Master:\s*([^\r\n]+)", raw, re.I | re.M)
    return (int(statuses[-1]) if statuses else None,
            upstream[-1].strip() if upstream else None)


def entry_upgrade(stand, master=None):
    """Upgrade through the shared TLS entry, reporting status and responding master."""
    if stand.entry is None:
        raise StandRefused(f"{stand.project} has no browser entry (x-hilos-cluster.entry)")
    outcome = _run(["docker", "exec", stand.cli_container,
                    *_upgrade_curl(f"https://{stand.entry.ip}/ws", master, host=stand.entry.container)])
    status, upstream = _upgrade_status(outcome.out)
    if status is None:
        return Outcome(outcome.code or 1, "", outcome.err or "entry upgrade gave no HTTP response")
    node = next((node_id for node_id in stand.masters
                 if upstream and upstream.startswith(stand.member(node_id).ip + ":")), "-")
    return Outcome(0, f"{status} {node}\n", "")


def entry_json(stand, path):
    """Read public JSON over the shared TLS entry from the stand's CLI container."""
    if stand.entry is None:
        raise StandRefused(f"{stand.project} has no browser entry (x-hilos-cluster.entry)")
    answer = _run(["docker", "exec", stand.cli_container, "curl", "--http1.1", "-k", "-f", "-sS",
                   "--max-time", "5", f"https://{stand.entry.ip}{path}"])
    if answer.code != 0:
        return Outcome(answer.code, "", answer.err or f"entry JSON request failed: {path}")
    try:
        json.loads(answer.out)
    except json.JSONDecodeError:
        return Outcome(1, "", f"entry gave malformed JSON at {path}: {answer.out!r}")
    return answer


# Read the 101 and its first, unmasked WebSocket text frame inside the stand's CLI container.
# PHP is already in that image; this uses the same TLS entry and cookie as a browser without
# adding a one-off script to the mounted repository (HIL-1305). It dials the entry's address and
# asks for the entry's name, as `_upgrade_curl` does.
ENTRY_WELCOME_PHP = r'''
$entry = $argv[1];
$host = $argv[2];
$master = $argv[3];
$cookieName = $argv[4];
$token = $argv[5];
$pass = $argv[6];
$context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
$socket = stream_socket_client("tls://{$entry}:443", $number, $error, 5, STREAM_CLIENT_CONNECT, $context);
if ($socket === false) { fwrite(STDERR, "entry welcome: {$error}\n"); exit(1); }
stream_set_timeout($socket, 5);
$path = '/ws' . ($pass === '' ? '' : '?hilosPass=' . rawurlencode($pass));
$cookies = 'hilos_stand_master=' . $master . ($token === '' ? '' : '; ' . $cookieName . '=' . $token);
$request = "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
    . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nCookie: {$cookies}\r\n\r\n";
fwrite($socket, $request);
$raw = '';
while (($boundary = strpos($raw, "\r\n\r\n")) === false) {
    $piece = fread($socket, 4096);
    if ($piece === false || $piece === '') { fwrite(STDERR, "entry welcome: no 101 response\n"); exit(1); }
    $raw .= $piece;
}
$headers = substr($raw, 0, $boundary);
$buffer = substr($raw, $boundary + 4);
if (!preg_match('/^HTTP\/1\.[01] 101/m', $headers)) {
    fwrite(STDERR, "entry welcome: upgrade refused: " . strtok($headers, "\r\n") . "\n"); exit(1);
}
$read = static function (int $length) use ($socket, &$buffer): string {
    while (strlen($buffer) < $length) {
        $piece = fread($socket, $length - strlen($buffer));
        if ($piece === false || $piece === '') { fwrite(STDERR, "entry welcome: incomplete frame\n"); exit(1); }
        $buffer .= $piece;
    }
    $part = substr($buffer, 0, $length);
    $buffer = substr($buffer, $length);
    return $part;
};
$first = ord($read(1));
$second = ord($read(1));
if (($first & 15) !== 1 || ($second & 128) !== 0) {
    fwrite(STDERR, "entry welcome: first frame is not unmasked text\n"); exit(1);
}
$length = $second & 127;
if ($length === 126) { $length = unpack('n', $read(2))[1]; }
if ($length === 127) {
    $words = unpack('N2', $read(8));
    $length = $words[1] * 4294967296 + $words[2];
}
$frame = json_decode($read($length), true);
if (!is_array($frame) || ($frame['type'] ?? null) !== 'handshake'
    || !is_array($frame['data'] ?? null) || !is_array($frame['data']['protectedMode'] ?? null)) {
    fwrite(STDERR, "entry welcome: malformed handshake frame\n"); exit(1);
}
$cookieName = $frame['data']['sessionCookieName'] ?? null;
if (!is_string($cookieName) || $cookieName === '') {
    fwrite(STDERR, "entry welcome: no session cookie name\n"); exit(1);
}
if ($token === '') {
    $pattern = '/^Set-Cookie:\s*' . preg_quote($cookieName, '/') . '=([^;\r\n]+)/im';
    if (!preg_match($pattern, $headers, $match)) {
        fwrite(STDERR, "entry welcome: no session cookie\n"); exit(1);
    }
    $token = $match[1];
}
preg_match('/^X-Hilos-Stand-Master:\s*([^\r\n]+)/im', $headers, $upstream);
echo json_encode(['active' => $frame['data']['protectedMode']['active'] ?? null,
    'cookieName' => $cookieName, 'token' => $token, 'upstream' => $upstream[1] ?? '']);
'''

_session_cookie_names = {}


def entry_welcome(stand, master, token=None, pass_code=None):
    """Read the real 101 welcome through the entry and report this master's verdict (HIL-1305)."""
    if stand.entry is None:
        raise StandRefused(f"{stand.project} has no browser entry (x-hilos-cluster.entry)")
    if master not in stand.masters:
        raise StandRefused("usage: cluster entry-welcome <master> [<session-token>] [<pass>]")
    cookie_name = _session_cookie_names.get(stand.project, "")
    if token is not None and not cookie_name:
        probe = entry_welcome(stand, master)
        if probe.code != 0:
            return probe
        cookie_name = _session_cookie_names[stand.project]
    answer = _run(["docker", "exec", stand.cli_container, "php", "-r", ENTRY_WELCOME_PHP,
                   stand.entry.ip, stand.entry.container, master, cookie_name, token or "", pass_code or ""])
    if answer.code != 0:
        return Outcome(answer.code, "", answer.err or "entry welcome failed")
    try:
        data = json.loads(answer.out)
    except json.JSONDecodeError:
        return Outcome(1, "", f"entry welcome gave malformed JSON: {answer.out!r}")
    responder = next((node_id for node_id in stand.masters
                      if data.get("upstream", "").startswith(stand.member(node_id).ip + ":")), None)
    if responder != master or not isinstance(data.get("active"), bool) or not data.get("token"):
        return Outcome(1, "", f"entry welcome from {master} gave an invalid verdict: {data!r}")
    _session_cookie_names[stand.project] = data["cookieName"]
    return Outcome(0, f"{master} {'stub' if data['active'] else 'inside'} {data['token']}\n", "")


def direct_upgrade(stand, node_id):
    """Try a node's WebSocket port directly, reporting its status or refusal."""
    node = stand.member(node_id)
    outcome = _run(["docker", "exec", stand.cli_container,
                    *_upgrade_curl(f"http://{node.ip}:8092/ws")])
    status, _ = _upgrade_status(outcome.out)
    if status is None and outcome.code == 7:
        return Outcome(0, "refused\n", "")
    if status is None:
        return Outcome(outcome.code or 1, "", outcome.err or "direct upgrade gave no HTTP response")
    return Outcome(0, f"{status}\n", "")


def entry_hold(stand, master, action):
    """Keep one upgraded socket on a named master until the scenario closes it."""
    if stand.entry is None:
        raise StandRefused(f"{stand.project} has no browser entry (x-hilos-cluster.entry)")
    if master not in stand.masters or action not in ("up", "down"):
        raise StandRefused("usage: cluster entry-hold <master> {up|down}")
    pid_file = "/tmp/hilos-entry-hold.pid"
    if action == "down":
        script = (f'if [ -f {pid_file} ]; then read hold < {pid_file}; '
                  f'kill "$hold" 2>/dev/null || true; rm -f {pid_file}; fi')
        return _run(["docker", "exec", stand.cli_container, "sh", "-c", script])
    curl = _upgrade_curl(f"https://{stand.entry.ip}/ws", master, seconds=600, host=stand.entry.container)
    script = (shlex.join(curl) + f" > /tmp/hilos-entry-hold.out 2>&1 & "
              f'hold=$!; echo "$hold" > {pid_file}; wait "$hold"')
    return _run(["docker", "exec", "-d", stand.cli_container, "sh", "-c", script])


# One raw browser socket held through the entry inside the stand's CLI container, told by its mode
# file how to treat the master's RFC pings (HIL-1566): `answer` sends a masked pong for each, as a
# browser does on its own, and one unasked pong the moment it is told to; `silent` reads on and
# sends nothing; `flood` stops reading and sends masked pings of the largest control payload, so
# that the master's pongs pile up in its outbound bytes. A whole frame of any kind is what tells the
# master the browser is there, so `silent` is the one mode the master sees as silence. What the
# socket saw and did is published in its state file, written whole by a rename; nothing is printed.
# It dials the entry's address and asks for the entry's name, as `_upgrade_curl` does.
LIVENESS_HOLD_PHP = r'''
$entry = $argv[1];
$host = $argv[2];
$master = $argv[3];
$base = $argv[4];
$modeFile = $base . '.mode';
$stateFile = $base . '.state';
$floodLimit = 256 * 1024 * 1024;
$status = ['state' => 'connecting', 'master' => $master, 'upstream' => '', 'sessionToken' => null,
    'mode' => null, 'pingsSeen' => 0, 'pongsSent' => 0, 'lastSentAt' => null, 'floodBytes' => 0,
    'closedBy' => null, 'closedAt' => null];
$publish = static function (array $change) use (&$status, $stateFile): void {
    $status = array_replace($status, $change);
    file_put_contents($stateFile . '.next', json_encode($status));
    rename($stateFile . '.next', $stateFile);
};
// A write to a socket the master dropped warns as it fails; the failure is read from its result.
set_error_handler(static fn (): bool => true);
file_put_contents($base . '.pid', (string)getmypid());
$context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
$socket = stream_socket_client("tls://{$entry}:443", $number, $error, 5, STREAM_CLIENT_CONNECT, $context);
if ($socket === false) { $publish(['state' => 'failed', 'closedBy' => "connect: {$error}"]); exit(1); }
stream_set_timeout($socket, 5);
$key = base64_encode(random_bytes(16));
fwrite($socket, "GET /ws HTTP/1.1\r\nHost: {$host}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
    . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {$key}\r\nCookie: hilos_stand_master={$master}\r\n\r\n");
$buffer = '';
while (($boundary = strpos($buffer, "\r\n\r\n")) === false) {
    $piece = fread($socket, 4096);
    if ($piece === false || $piece === '') { $publish(['state' => 'failed', 'closedBy' => 'no 101 response']); exit(1); }
    $buffer .= $piece;
}
$headers = substr($buffer, 0, $boundary);
$buffer = substr($buffer, $boundary + 4);
if (!preg_match('/^HTTP\/1\.[01] 101/', $headers)) {
    $publish(['state' => 'failed', 'closedBy' => 'upgrade refused: ' . strtok($headers, "\r\n")]); exit(1);
}
preg_match('/^X-Hilos-Stand-Master:\s*([^\r\n]+)/im', $headers, $upstream);
// The socket presents no session cookie, so the master mints a session and sets its cookie on the
// 101; that token is the browser test:connection:liveness names (HIL-1860). The rotation cookie
// shares the name's prefix and is never the one taken.
$sessionCookie = '/^Set-Cookie:\s*hilos_session_token_[A-Za-z0-9_]*(?<!_rotate)=([^;\r\n]+)/im';
if (!preg_match($sessionCookie, $headers, $session)) {
    $publish(['state' => 'failed', 'closedBy' => 'no session cookie in the 101']); exit(1);
}
stream_set_blocking($socket, false);
$frame = static function (int $opcode, string $payload): string {
    $mask = random_bytes(4);
    $length = strlen($payload);
    return chr(0x80 | $opcode) . chr(0x80 | $length) . $mask
        . ($payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length));
};
$close = static function (string $why) use ($publish): never {
    $publish(['state' => 'closed', 'closedBy' => $why, 'closedAt' => microtime(true)]);
    exit(0);
};
$flood = str_repeat($frame(0x9, str_repeat('p', 125)), 512);
$mode = null;
$outbound = '';
$publish(['state' => 'open', 'upstream' => trim($upstream[1] ?? ''), 'sessionToken' => $session[1]]);
while (true) {
    $busy = false;
    $wanted = trim((string)file_get_contents($modeFile));
    if ($wanted !== $mode && in_array($wanted, ['answer', 'silent', 'flood'], true)) {
        $mode = $wanted;
        $change = ['mode' => $mode];
        if ($mode === 'answer') {
            $outbound .= $frame(0xA, '');
            $change['pongsSent'] = $status['pongsSent'] + 1;
        }
        $publish($change);
    }
    if ($mode === 'flood') {
        if ($outbound === '' && $status['floodBytes'] < $floodLimit) {
            $outbound = $flood;
        }
    } else {
        $piece = fread($socket, 65536);
        if ($piece === false || ($piece === '' && feof($socket))) { $close('eof'); }
        $busy = $piece !== '';
        $buffer .= $piece;
        while (strlen($buffer) >= 2) {
            $length = ord($buffer[1]) & 127;
            $offset = 2;
            if ($length === 126) {
                if (strlen($buffer) < 4) { break; }
                $length = unpack('n', substr($buffer, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                if (strlen($buffer) < 10) { break; }
                $words = unpack('N2', substr($buffer, 2, 8));
                $length = $words[1] * 4294967296 + $words[2];
                $offset = 10;
            }
            if (strlen($buffer) < $offset + $length) { break; }
            $opcode = ord($buffer[0]) & 15;
            $payload = substr($buffer, $offset, $length);
            $buffer = substr($buffer, $offset + $length);
            if ($opcode === 0x8) { $close('close frame'); }
            if ($opcode === 0x9) {
                $change = ['pingsSeen' => $status['pingsSeen'] + 1];
                if ($mode === 'answer') {
                    $outbound .= $frame(0xA, $payload);
                    $change['pongsSent'] = $status['pongsSent'] + 1;
                }
                $publish($change);
            }
        }
    }
    if ($outbound !== '') {
        $written = fwrite($socket, $outbound);
        if ($written === false) { $close('write failed'); }
        if ($written > 0) {
            $busy = true;
            $outbound = substr($outbound, $written);
            if ($mode === 'flood') {
                $flooded = $status['floodBytes'] + $written;
                if (intdiv($flooded, 1048576) !== intdiv($status['floodBytes'], 1048576)) {
                    $publish(['floodBytes' => $flooded, 'lastSentAt' => microtime(true)]);
                } else {
                    $status['floodBytes'] = $flooded;
                }
            } elseif ($outbound === '') {
                $publish(['lastSentAt' => microtime(true)]);
            }
        }
    }
    if (!$busy) {
        usleep(20000);
    }
}
'''
LIVENESS_HOLD_MODES = ("answer", "silent", "flood")
LIVENESS_HOLD_USAGE = "usage: cluster liveness-hold <name> {up <master>|answer|silent|flood|state|down}"


def liveness_hold(stand, name, action, master=None):
    """Hold one raw browser socket by name through the entry, tell it how to treat the master's
    pings, read what it saw, or close it (scenario 46, HIL-1566).

    `up` opens it on a named master in the `answer` mode, `state` prints its state file, and a
    mode takes effect on the socket's next turn, within a few tens of milliseconds. The state names
    the session token the master set on the socket's 101 as `sessionToken`: the browser a scenario
    names to test:connection:liveness on that master (HIL-1860).
    """
    if stand.entry is None:
        raise StandRefused(f"{stand.project} has no browser entry (x-hilos-cluster.entry)")
    if not re.fullmatch(r"[a-z0-9-]+", name):
        raise StandRefused(LIVENESS_HOLD_USAGE)
    base = f"/tmp/hilos-liveness-{name}"
    down = (f'if [ -f {base}.pid ]; then read hold < {base}.pid; kill "$hold" 2>/dev/null || true; fi; '
            f"rm -f {base}.pid {base}.mode {base}.state {base}.state.next")
    if action == "up" and master in stand.masters:
        prepared = _run(["docker", "exec", stand.cli_container, "sh", "-c", f"{down}; printf answer > {base}.mode"])
        if prepared.code != 0:
            return prepared
        return _said(_run(["docker", "exec", "-d", stand.cli_container, "php", "-r", LIVENESS_HOLD_PHP,
                           stand.entry.ip, stand.entry.container, master, base]),
                     f"cluster: holding liveness socket {name} on {master}")
    if master is not None:
        raise StandRefused(LIVENESS_HOLD_USAGE)
    if action in LIVENESS_HOLD_MODES:
        return _said(_run(["docker", "exec", stand.cli_container, "sh", "-c", f"printf {action} > {base}.mode"]),
                     f"cluster: liveness socket {name} told to {action}")
    if action == "state":
        return _run(["docker", "exec", stand.cli_container, "cat", f"{base}.state"])
    if action == "down":
        return _said(_run(["docker", "exec", stand.cli_container, "sh", "-c", down]),
                     f"cluster: closed liveness socket {name}")
    raise StandRefused(LIVENESS_HOLD_USAGE)


def _json_reply(raw):
    """The JSON object a CLI reply carries after whatever it printed first, or None."""
    brace = raw.find("{")
    if brace < 0:
        return None
    try:
        obj, _ = json.JSONDecoder().raw_decode(raw[brace:])
        return obj
    except json.JSONDecodeError:
        return None


def _placements(reply):
    return ["%s@%s:%s" % (p["agentId"], p["nodeId"], p["state"]) for p in reply.get("placements", [])]


def status(stand):
    """docker ps for the stand, then a one-line inspect per member."""
    print("== containers ==", flush=True)
    subprocess.run(["docker", "ps", "--filter", f"label=com.docker.compose.project={stand.project}",
                    "--format", "table {{.Names}}\t{{.Status}}"])
    print()
    print("== per-node cluster view ==")
    for node_id in stand.members:
        outcome = inspect(stand, node_id)
        if "{" not in outcome.out:
            print("  %-4s (unreachable)" % node_id)
            continue
        reply = _json_reply(outcome.out)
        if reply is None:
            print("  %-4s (bad reply)" % node_id)
            continue
        if not reply.get("enabled"):
            print("  %-4s cluster disabled" % node_id)
            continue
        print("  %-4s phase=%-26s leader=%-4s term=%s quorum=%s placements=%s" % (
            node_id, reply.get("lifecycleState"), str(reply.get("leaderId")), reply.get("term"),
            reply.get("hasQuorum"), ",".join(_placements(reply)) or "-"))
    return 0


# ------------------------------------------------------------------ fault switches

def kill(stand, node_id, *, container_id=None, timeout=None):
    node = stand.member(node_id)
    return _said(_run(["docker", "kill", container_id or node.container], timeout=timeout),
                 f"cluster: killed {node.container}")


def start(stand, node_id, *, timeout=None):
    """Restart the EXISTING container instead of recreating it: a node has to come back on its
    own hardware, leftovers and all. A daemon that crashed internally orphans workers that keep
    holding its ports, and the watchdog now sweeps them before the next daemon binds
    (Hilos\\Core\\Daemon\\OrphanReaper) — so `--force-recreate` here would hide exactly what
    scenario 9 guards."""
    node = stand.member(node_id)
    return _said(compose(stand, *_node_profile(node), "up", "-d", node.service, timeout=timeout),
                 f"cluster: started {node.container}")


def recreate(stand, node_id):
    """Replace a node with a pristine container. For the one case that genuinely needs a fresh
    socket stack — healing a partition, where reconnecting the interface would leave half-open
    sockets on both sides — and never for an ordinary restart."""
    node = stand.member(node_id)
    return _said(compose(stand, *_node_profile(node), "up", "-d", "--force-recreate", node.service),
                 f"cluster: recreated {node.container}")


def container_id(stand, node_id):
    node = stand.member(node_id)
    return _run(["docker", "inspect", "-f", "{{.Id}}", node.container])


def container_state(stand, node_id, *, include_finished=False, timeout=None):
    fields = "{{.Id}} {{.State.Running}} {{.State.StartedAt}}"
    if include_finished:
        fields += " {{.State.FinishedAt}}"
    return _run(["docker", "inspect", "-f", fields, stand.member(node_id).container], timeout=timeout)


def container_log(stand, node_id):
    """The container log as it stands, not followed: scenario 21 reads which node applied the
    schema on startup, a line only the watchdog's stdout carries (HIL-1228)."""
    node = stand.member(node_id)
    return _run(["docker", "logs", node.container], merge_stderr=True)


# Kill the daemon INSIDE a running container, leaving the watchdog (PID 1) and the
# daemon's workers alive: the workers are re-parented onto the watchdog and keep the
# daemon's listening sockets, which is the state a real internal crash produces.
# The lookup runs in PHP because the image carries no procps (no pgrep/pkill) and PHP
# is the one interpreter guaranteed to be there; `display_errors=stderr` keeps a warning
# about a process that exited mid-scan out of the pid on stdout.
# It skips its own pid first, exactly as OrphanReaper::findChildren() does: this script
# is passed with `-r`, so its source — needle included — is its own command line, and
# /proc listed lexicographically puts a two-digit pid ahead of the daemon's one-digit
# one. Without the skip the helper SIGKILLs itself and never reaches the daemon.
CRASH_DAEMON_PHP = r'''
$self = getmypid();
$pid = null;
foreach (glob("/proc/[0-9]*/cmdline") ?: [] as $file) {
    $candidate = (int)basename(dirname($file));
    if ($candidate === $self) {
        continue;
    }
    $cmdline = file_get_contents($file);
    if ($cmdline === false || !str_contains($cmdline, "Bootstrap/daemon.php")) {
        continue;
    }
    $pid = $candidate;
    break;
}
if ($pid === null) {
    fwrite(STDERR, "no daemon process found" . PHP_EOL);
    exit(1);
}
posix_kill($pid, SIGKILL);
echo $pid, PHP_EOL;
'''

# Match a bootstrap argument, as the worker helpers do, and never stop PID 1.
FREEZE_DAEMON_PHP = r'''
$self = getmypid();
foreach (glob("/proc/[0-9]*/cmdline") ?: [] as $file) {
    $pid = (int)basename(dirname($file));
    if ($pid <= 1 || $pid === $self) {
        continue;
    }
    $cmdline = file_get_contents($file);
    if ($cmdline === false) {
        continue;
    }
    $arguments = explode("\0", $cmdline);
    foreach ($arguments as $argument) {
        if (!str_ends_with($argument, "/Bootstrap/daemon.php")) {
            continue;
        }
        if (!posix_kill($pid, SIGSTOP)) {
            fwrite(STDERR, "could not freeze daemon\n");
            exit(1);
        }
        echo $pid, PHP_EOL;
        exit(0);
    }
}
fwrite(STDERR, "no daemon process found\n");
exit(1);
'''

KILL_WORKER_PHP = r'''
$self = getmypid();
$workerIndex = getenv("HILOS_KILL_WORKER");
$workerArgument = "--worker-id=" . $workerIndex;
$pid = null;
foreach (glob("/proc/[0-9]*/cmdline") ?: [] as $file) {
    $candidate = (int)basename(dirname($file));
    if ($candidate === $self) {
        continue;
    }
    $cmdline = file_get_contents($file);
    if ($cmdline === false) {
        continue;
    }
    $arguments = explode("\0", $cmdline);
    $isWorker = false;
    $hasIndex = false;
    foreach ($arguments as $argument) {
        $isWorker = $isWorker || str_ends_with($argument, "Bootstrap/worker.php");
        $hasIndex = $hasIndex || $argument === $workerArgument;
    }
    if (!$isWorker || !$hasIndex) {
        continue;
    }
    $pid = $candidate;
    break;
}
if ($pid === null) {
    fwrite(STDERR, "no worker #" . $workerIndex . " found" . PHP_EOL);
    exit(1);
}
posix_kill($pid, SIGKILL);
echo $pid, PHP_EOL;
'''

# A stopped process neither leaves on its own nor obeys SIGTERM (the signal stays
# pending) and keeps the daemon's inherited listening sockets — the hung orphan
# OrphanReaper exists for (scenario 9, HIL-1310). The first worker met is taken:
# worker indexes start at 1 and shift after a respawn, and the scenario does not
# name one.
FREEZE_WORKER_PHP = r'''
$self = getmypid();
$pid = null;
foreach (glob("/proc/[0-9]*/cmdline") ?: [] as $file) {
    $candidate = (int)basename(dirname($file));
    if ($candidate === $self) {
        continue;
    }
    $cmdline = file_get_contents($file);
    if ($cmdline === false) {
        continue;
    }
    $arguments = explode("\0", $cmdline);
    $isWorker = false;
    foreach ($arguments as $argument) {
        $isWorker = $isWorker || str_ends_with($argument, "Bootstrap/worker.php");
    }
    if (!$isWorker) {
        continue;
    }
    $pid = $candidate;
    break;
}
if ($pid === null) {
    fwrite(STDERR, "no worker found" . PHP_EOL);
    exit(1);
}
posix_kill($pid, SIGSTOP);
echo $pid, PHP_EOL;
'''


def crash_daemon(stand, node_id):
    node = stand.member(node_id)
    outcome = _run(["docker", "exec", node.container,
                    "php", "-d", "display_errors=stderr", "-r", CRASH_DAEMON_PHP])
    if outcome.code != 0:
        return outcome._replace(out="", err=outcome.err + f"cluster: no daemon process to kill inside {node.container}\n")
    return Outcome(0, f"cluster: SIGKILLed daemon pid {outcome.out.strip()} inside {node.container}\n", outcome.err)


def restart_daemon(stand, node_id):
    """Request an in-place daemon restart from the verified watchdog."""
    return _signal_watchdog(stand, node_id, "SIGWINCH")


def freeze_daemon(stand, node_id):
    node = stand.member(node_id)
    outcome = _run(["docker", "exec", node.container,
                    "php", "-d", "display_errors=stderr", "-r", FREEZE_DAEMON_PHP])
    if outcome.code != 0:
        return outcome._replace(out="", err=outcome.err + f"cluster: no daemon to freeze inside {node.container}\n")
    return Outcome(0, f"cluster: SIGSTOPped daemon pid {outcome.out.strip()} inside {node.container}\n", outcome.err)


def _signal_watchdog(stand, node_id, signal_name):
    """Check the live PID 1 bootstrap, then signal that container's watchdog only."""
    node = stand.member(node_id)
    current = _run(["docker", "inspect", "-f", "{{.Id}} {{.State.Running}}", node.container])
    if current.code != 0:
        return current._replace(out="")
    identity = current.out.split()
    if len(identity) != 2 or identity[1] != "true":
        return Outcome(1, "", f"cluster: node container {node.container} is not running\n")
    container = identity[0]
    # Pin the same container incarnation for the identity read and the signal.
    current = _run(["docker", "exec", container, "cat", "/proc/1/cmdline"])
    if current.code != 0:
        return current._replace(out="")
    arguments = current.out.rstrip("\0").split("\0")
    if (len(arguments) != 2 or pathlib.PurePosixPath(arguments[0]).name != "php"
            or not arguments[1].endswith("/Bootstrap/docker.php")):
        return Outcome(1, "", f"cluster: PID 1 inside {node.container} is not the stand's watchdog\n")
    return _said(_run(["docker", "kill", "--signal", signal_name, container]),
                 f"cluster: sent {signal_name} to watchdog pid 1 inside {node.container}")


def watchdog_expire_heartbeat(stand, node_id):
    return _signal_watchdog(stand, node_id, "SIGUSR1")


def watchdog_expire_stop(stand, node_id):
    return _signal_watchdog(stand, node_id, "SIGUSR2")


def kill_worker(stand, node_id, index=None):
    node = stand.member(node_id)
    if index is None or not index.isdigit():
        raise StandRefused("usage: cluster kill-worker <node> <worker-index>")
    outcome = _run(["docker", "exec", "-e", f"HILOS_KILL_WORKER={index}", node.container,
                    "php", "-d", "display_errors=stderr", "-r", KILL_WORKER_PHP])
    if outcome.code != 0:
        return outcome._replace(out="", err=outcome.err + f"cluster: no worker #{index} inside {node.container}\n")
    return Outcome(0, f"cluster: SIGKILLed worker #{index} pid {outcome.out.strip()} inside {node.container}\n",
                   outcome.err)


def freeze_worker(stand, node_id):
    node = stand.member(node_id)
    outcome = _run(["docker", "exec", node.container,
                    "php", "-d", "display_errors=stderr", "-r", FREEZE_WORKER_PHP])
    if outcome.code != 0:
        return outcome._replace(out="", err=outcome.err + f"cluster: no worker to freeze inside {node.container}\n")
    return Outcome(0, f"cluster: SIGSTOPped worker pid {outcome.out.strip()} inside {node.container}\n", outcome.err)


# These identities belong to the host harness, never to the daemon. A worker index
# alone is reusable; container id + pid + /proc start ticks identify one process.
WorkerProcess = namedtuple("WorkerProcess", "node container index pid start_ticks")

WORKER_PROCESS_PHP = r'''
$index = getenv("HILOS_TEST_WORKER_INDEX");
$pid = getenv("HILOS_TEST_WORKER_PID");
$signal = getenv("HILOS_TEST_WORKER_SIGNAL");
$files = $pid === false ? (glob("/proc/[0-9]*/cmdline") ?: []) : ["/proc/" . $pid . "/cmdline"];
foreach ($files as $file) {
    if (!is_file($file)) {
        continue;
    }
    $arguments = explode("\0", file_get_contents($file));
    $worker = false;
    foreach ($arguments as $argument) {
        $worker = $worker || str_ends_with($argument, "Bootstrap/worker.php");
    }
    if (!$worker || !in_array("--worker-id=" . $index, $arguments, true)) {
        continue;
    }
    $candidate = (int)basename(dirname($file));
    $stat = file_get_contents("/proc/" . $candidate . "/stat");
    $fields = explode(" ", substr($stat, strrpos($stat, ")") + 2));
    $birth = $fields[19];
    if ($pid !== false && $birth !== getenv("HILOS_TEST_WORKER_BIRTH")) {
        continue;
    }
    if ($signal !== false && !posix_kill($candidate, (int)$signal)) {
        fwrite(STDERR, "could not signal captured worker\n");
        exit(1);
    }
    echo json_encode(["pid" => $candidate, "startTicks" => $birth, "state" => $fields[0]]), "\n";
    exit(0);
}
echo "null\n";
'''


def worker_process(stand, node_id, index):
    """Match a current placement's logged worker to a live process, not a stale log alone."""
    node = stand.member(node_id)
    container = container_id(stand, node_id).out.strip()
    outcome = _run(["docker", "exec", "-e", f"HILOS_TEST_WORKER_INDEX={index}", node.container,
                    "php", "-d", "display_errors=stderr", "-r", WORKER_PROCESS_PHP])
    assert outcome.code == 0, f"cannot inspect worker #{index} on {node_id}: {outcome}"
    row = json.loads(outcome.out)
    assert container and row, f"no live worker #{index} on {node_id}: {outcome}"
    return WorkerProcess(node_id, container, index, row["pid"], row["startTicks"])


def signal_worker_process(stand, process, signal=None):
    """Signal only the captured incarnation; a dead/replaced process answers `null`.

    Callers capture BEFORE STOP and arrange CONT in finally. Checking the container
    prevents a pid/start-tick coincidence after container recreation from matching.
    """
    node = stand.member(process.node)
    current = _run(["docker", "inspect", "-f", "{{.Id}} {{.State.Running}}", node.container])
    if current.out.strip() != f"{process.container} true":
        # A stopped container has no live processes, even when its id is retained.
        return Outcome(0, "null\n", "")
    flags = ["-e", f"HILOS_TEST_WORKER_INDEX={process.index}",
             "-e", f"HILOS_TEST_WORKER_PID={process.pid}",
             "-e", f"HILOS_TEST_WORKER_BIRTH={process.start_ticks}"]
    if signal is not None:
        flags.extend(["-e", f"HILOS_TEST_WORKER_SIGNAL={signal}"])
    return _run(["docker", "exec", *flags, node.container,
                 "php", "-d", "display_errors=stderr", "-r", WORKER_PROCESS_PHP])


KILL_CAPTURED_WORKER_PY = r'''
import json
import os
import pathlib
import select
import signal
import sys
import time

index, pid, expected_birth = map(int, sys.argv[1:])
try:
    with os.fdopen(os.pidfd_open(pid), "rb") as process:
        proc = pathlib.Path(f"/proc/{pid}")
        fields = (proc / "stat").read_text().rsplit(")", 1)[1].split()
        arguments = (proc / "cmdline").read_bytes().split(b"\0")
        exit_event = select.poll()
        exit_event.register(process, select.POLLIN)
        if (int(fields[19]) != expected_birth or f"--worker-id={index}".encode() not in arguments
                or not any(arg.endswith(b"Bootstrap/worker.php") for arg in arguments) or exit_event.poll(0)):
            sys.exit("captured worker no longer matches a live process")

        before_send_ns = time.time_ns()
        signal.pidfd_send_signal(process.fileno(), signal.SIGKILL)
        after_send_ns = time.time_ns()
        if not exit_event.poll(5000):
            sys.exit("captured worker did not exit after SIGKILL")
        # Include the entire microsecond containing the post-send reading.
        print(json.dumps({"pid": pid, "startTicks": expected_birth,
                          "requestNotBeforeUs": before_send_ns // 1_000,
                          "requestBeforeUs": after_send_ns // 1_000 + 1}))
except (FileNotFoundError, ProcessLookupError):
    sys.exit("captured worker disappeared before SIGKILL")
'''


def kill_captured_worker(process):
    """Use a pidfd inside the captured container's namespace to signal and observe that worker's exit."""
    image = os.environ["HILOS_CLUSTER_HARNESS_IMAGE"]
    return _run(["docker", "run", "--rm", "--network", "none", "--pid", f"container:{process.container}",
                 image, "python3", "-c", KILL_CAPTURED_WORKER_PY,
                 str(process.index), str(process.pid), str(process.start_ticks)])


def partition(stand, node_id):
    node = stand.member(node_id)
    return _said(_run(["docker", "network", "disconnect", stand.network, node.container]),
                 f"cluster: partitioned {node.container}")


def heal(stand, node_id):
    node = stand.member(node_id)
    return _said(_run(["docker", "network", "connect", "--ip", node.ip, stand.network, node.container]),
                 f"cluster: reconnected {node.container}")


def _blackhole(node, verb, ips):
    """Lay, lift or inspect blackhole routes in one node's network namespace.

    Both deletion and a read-only check report routes still in the table."""
    if verb == "add":
        script = " && ".join(f"ip route add blackhole {ip}/32" for ip in ips)
    elif verb == "del":
        script = "; ".join(f"ip route del blackhole {ip}/32 2>/dev/null" for ip in ips) + "; ip -4 route show"
    else:
        script = "ip -4 route show"
    outcome = _run(["docker", "run", "--rm", "--network", f"container:{node.container}", "--cap-add", "NET_ADMIN",
                    NETNS_IMAGE, "sh", "-c", script])
    if verb == "add" or outcome.code != 0:
        return outcome

    remaining = set()
    for line in outcome.out.splitlines():
        fields = line.split(maxsplit=2)
        if len(fields) >= 2 and fields[0] == "blackhole":
            remaining.add(fields[1].removesuffix("/32"))
    blocked = [ip for ip in ips if ip in remaining]
    if blocked:
        return Outcome(1, "", outcome.err + f"cluster: blackhole routes remain to {', '.join(blocked)}\n")
    return outcome._replace(out="")


def _island(stand, node_ids, command):
    """The nodes named as an island and the members of the stand left outside it.

    Refused when the island names no node or leaves none outside it."""
    island = [stand.member(node_id) for node_id in node_ids]
    rest = [node for node_id, node in stand.members.items() if node_id not in node_ids]
    if not island or not rest:
        raise StandRefused(f"usage: cluster {command} <node>... — the island must leave some node outside it")
    return island, rest


def _route_island(island, rest, verb, failed):
    """Lay, lift or inspect the blackhole routes on both sides of an island: in each node of the island to
    every node of the rest, and in each node of the rest back to the island. The nodes are visited
    at once, one docker run each: one after another the runs took their sum, 17-23 s for five nodes
    on a quiet box and up to 59 s on a loaded one, while scenario 62 holds a signal across the cut
    for 30 s. Every node is visited even after one refuses, so that lifting leaves no route behind;
    the first refusal in the order of the sides answers for mutations. Read-only inspection
    keeps every failed observation so a read error cannot hide a confirmed residual route."""
    sides = [*((node, rest) for node in island), *((node, island) for node in rest)]

    def route_side(side):
        node, others = side
        try:
            return _blackhole(node, verb, [other.ip for other in others])
        except OSError as error:
            if verb != "show":
                raise
            return Outcome(1, "", repr(error))

    with ThreadPoolExecutor(max_workers=len(sides)) as pool:
        outcomes = list(pool.map(route_side, sides))
    failures = []
    for (node, _others), outcome in zip(sides, outcomes):
        if outcome.code == 0:
            continue
        location = f"cluster: could not {failed} {node.container}\n"
        if verb != "show":
            return outcome._replace(out="", err=outcome.err + location)
        details = outcome.err.rstrip("\r\n")
        failures.append(outcome._replace(out="", err=f"{details}\n{location}" if details else location))
    if failures:
        return failures[0]._replace(err="".join(outcome.err for outcome in failures))
    return None


def cut(stand, *node_ids):
    """Cut an island of nodes off the rest of the stand together.

    An island that keeps its links within itself, to the database and to the cli container - the
    partition `partition` cannot make, since it takes a node off the network whole (HIL-1287). So
    a node of the island is asked through the cli container as usual."""
    island, rest = _island(stand, node_ids, "cut")
    refused = _route_island(island, rest, "add", "cut")
    if refused is not None:
        return refused
    return Outcome(0, f"cluster: cut {', '.join(node.id for node in island)} "
                      f"off {', '.join(node.id for node in rest)}\n", "")


def mend(stand, *node_ids):
    """Lift a cut from both sides; a node recreated meanwhile has no route left to lift."""
    island, rest = _island(stand, node_ids, "mend")
    refused = _route_island(island, rest, "del", "mend")
    if refused is not None:
        return refused
    return Outcome(0, f"cluster: mended {', '.join(node.id for node in island)} "
                      f"with {', '.join(node.id for node in rest)}\n", "")


def check_island_routes(stand, *node_ids):
    """Confirm both sides of a cut have no isolation routes, without sending another mend."""
    island, rest = _island(stand, node_ids, "mend")
    return _route_island(island, rest, "show", "verify routes on") or Outcome(0, "", "")


def _database_island(stand, services, command):
    """Database data members and voters on both sides, validated before touching any route."""
    servers = {server.service: server for server in (*stand.database_members, *stand.database_voters)}
    for service in services:
        if service not in servers:
            raise StandRefused(f"unknown database server '{service}' (expected one of: {' '.join(servers)})")
    island = [servers[service] for service in services]
    rest = [server for service, server in servers.items() if service not in services]
    if not island or not rest:
        raise StandRefused(f"usage: cluster {command} <server>... — the island must leave some database server outside it")
    for server in servers.values():
        if not server.ip:
            raise StandRefused(f"database server {server.service} has no static IP address")
    return island, rest


def db_cut(stand, *services):
    """Cut database servers off their peers, keeping every client and proxy link."""
    island, rest = _database_island(stand, services, "db-cut")
    refused = _route_island(island, rest, "add", "cut")
    if refused is not None:
        return refused
    return Outcome(0, f"cluster: cut database servers {', '.join(server.service for server in island)} "
                      f"off {', '.join(server.service for server in rest)}\n", "")


def db_mend(stand, *services):
    """Lift database routes from both sides, including servers whose routes are already gone."""
    island, rest = _database_island(stand, services, "db-mend")
    refused = _route_island(island, rest, "del", "mend")
    if refused is not None:
        return refused
    return Outcome(0, f"cluster: mended database servers {', '.join(server.service for server in island)} "
                      f"with {', '.join(server.service for server in rest)}\n", "")


def logs(stand, node_id):
    """Follow a node's container logs."""
    node = stand.member(node_id)
    return compose(stand, *_node_profile(node), "logs", "-f", node.service, capture=False)


def stranger(stand, action=None):
    """The stranger of the stand (scenario 17, HIL-1034): up on its own, without touching the
    running cluster; down removes the container outright, so the next matrix starts without it.
    Not a member: kill/start/recreate have nothing to do with it."""
    if stand.stranger is None:
        raise StandRefused(f"{stand.project} has no stranger (x-hilos-cluster.stranger)")
    node = stand.stranger
    if action == "up":
        return compose(stand, "--profile", node.profile, "up", "-d", "--build", "--no-deps", node.service)
    if action == "down":
        return compose(stand, "--profile", node.profile, "rm", "-sf", node.service)
    raise StandRefused("usage: cluster stranger {up|down}")


def _recreate_with_override(stand, node, override):
    """Replace a node using a resolved JSON base and a compose override passed on stdin.

    Flatten includes before removing the container so imported services can be overridden.
    Compose may otherwise keep an existing mount when its type changes (own-directory).
    """
    config = resolved_config(stand.compose)
    base = tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", prefix="hilos-cluster-",
                                       suffix=".json", dir="/tmp", delete=False)
    try:
        with base:
            json.dump(config, base)
        removed = compose(stand, "rm", "-sf", node.service)
        if removed.code != 0:
            return removed
        return _run(["docker", "compose", "-f", base.name, "-f", "-", "up", "-d",
                     "--force-recreate", node.service], input_text=json.dumps(override))
    finally:
        pathlib.Path(base.name).unlink()


def own_directory(stand, node_id, action=None):
    """Recreate one member on its own empty cluster directory, or restore the shared one."""
    if stand.cluster_directory is None:
        raise StandRefused(f"{stand.project} names no cluster directory (x-hilos-cluster.cluster-directory)")
    node = stand.member(node_id)
    name = stand.cluster_directory.name
    # Compose keeps the existing named mount when `up --force-recreate` changes its type.
    # Remove the old container first so the next one takes the override's actual mount.
    if action == "on":
        # Compose merges volumes by target: long-form tmpfs replaces the shared volume there.
        override = {"services": {node.service: {"volumes": [
            {"type": "tmpfs", "target": stand.cluster_directory.path}]}}}
        return _said(_recreate_with_override(stand, node, override),
                     f"cluster: recreated {node.container} with a {name} directory of its own")
    if action == "off":
        removed = compose(stand, "rm", "-sf", node.service)
        if removed.code != 0:
            return removed
        return _said(compose(stand, "up", "-d", "--force-recreate", node.service),
                     f"cluster: recreated {node.container} on the stand's {name} directory")
    raise StandRefused("usage: cluster own-directory <node> {on|off}")


def own_env(stand, node_id, *assignments):
    """Recreate one member with environment values of its own, or return to the stand's.

    Several values go in one recreate, for a scenario whose values only hold together - the
    liveness spans of scenario 46, which the handshake refuses out of order (HIL-1566)."""
    node = stand.member(node_id)
    if assignments == ("off",):
        return _said(compose(stand, "up", "-d", "--force-recreate", node.service),
                     f"cluster: recreated {node.container} on the stand's environment")
    pairs = [assignment.split("=", 1) for assignment in assignments if "=" in assignment]
    if assignments and len(pairs) == len(assignments) and all(name for name, _ in pairs):
        override = {"services": {node.service: {"environment": dict(pairs)}}}
        return _said(_recreate_with_override(stand, node, override),
                     f"cluster: recreated {node.container} with {' '.join(assignments)} of its own")
    raise StandRefused("usage: cluster own-env <node> {NAME=value...|off}")


def cluster_directory_exec(stand, node_id, *argv):
    """Run a command in one node's cluster directory for scenario assertions and cleanup."""
    if stand.cluster_directory is None:
        raise StandRefused(f"{stand.project} names no cluster directory (x-hilos-cluster.cluster-directory)")
    node = stand.member(node_id)
    return _run(["docker", "exec", "-w", stand.cluster_directory.path, node.container,
                 *WRITER_EXEC, *argv])


def _database_member(stand, member):
    """A member named by service, with one refusal shared by SQL and lifecycle switches."""
    if any(voter.service == member for voter in stand.database_voters):
        raise StandRefused(f"{member} is a database voter: it holds no data and answers no SQL")
    database = next((m for m in stand.database_members if m.service == member), None)
    if database is None:
        raise StandRefused(f"unknown database member '{member}' (expected one of: "
                           f"{' '.join(m.service for m in stand.database_members)})")
    return database


def db_kill(stand, member):
    """SIGKILL one database member, leaving its container and data for db-start."""
    database = _database_member(stand, member)
    return _said(_run(["docker", "kill", database.container]),
                 f"cluster: killed database member {database.container}")


def db_start(stand, member):
    """Start the existing member container again, as the stand's compose declares it."""
    database = _database_member(stand, member)
    return _said(compose(stand, "up", "-d", database.service),
                 f"cluster: started database member {database.container}")


def _database_voter(stand, voter):
    """A data-free voter named by service, never a SQL member."""
    database = next((v for v in stand.database_voters if v.service == voter), None)
    if database is None:
        raise StandRefused(f"unknown database voter '{voter}' (expected one of: "
                           f"{' '.join(v.service for v in stand.database_voters)})")
    return database


def db_voter_kill(stand, voter):
    """SIGKILL one database voter, leaving its container for db-voter-start."""
    database = _database_voter(stand, voter)
    return _said(_run(["docker", "kill", database.container]),
                 f"cluster: killed database voter {database.container}")


def db_voter_start(stand, voter):
    """Start the voter's service as the stand's compose declares it."""
    database = _database_voter(stand, voter)
    return _said(compose(stand, "up", "-d", database.service),
                 f"cluster: started database voter {database.container}")


def db_voter_log(stand, voter):
    """The database voter's container log so far, without following it."""
    return _run(["docker", "logs", _database_voter(stand, voter).container], merge_stderr=True)


def node_started_at(stand, node):
    """Docker's start timestamp, which changes even when the container id does not."""
    return _run(["docker", "inspect", "-f", "{{.State.StartedAt}}", stand.member(node).container])


def db_proxy(stand):
    """Report the proxy's named backend servers and their states from HAProxy's CSV page."""
    if stand.database_proxy is None:
        raise StandRefused(f"{stand.project} labels no service as its database proxy (hilos.database.proxy)")
    outcome = _run(["docker", "exec", stand.database_proxy, "wget", "-qO-",
                    "http://127.0.0.1:8404/stats;csv"])
    if outcome.code != 0:
        return outcome
    rows = list(csv.reader(outcome.out.splitlines()))
    if not rows:
        return Outcome(1, "", "proxy returned no server states")
    header = [name.lstrip("# ") for name in rows[0]]
    try:
        server_index = header.index("svname")
        status_index = header.index("status")
    except ValueError:
        return Outcome(1, "", "proxy returned no server status columns")
    states = [(row[server_index], row[status_index]) for row in rows[1:]
              if len(row) > max(server_index, status_index)
              and row[server_index] not in ("FRONTEND", "BACKEND")]
    return Outcome(0, "".join(f"{name}\t{status}\n" for name, status in states), "")


def db_sql(stand, statement=None, member=None):
    """Run one SQL statement in the stand's database as its application user, for what it prints:
    tab-separated rows without a header (scenario 22 reads and replaces the database marker,
    HIL-1206). The database is a fact of the stand rather than of a node, so the lever lives
    here, beside the other switches, and not in a command of the framework.

    `member` names the service of one member of a clustered database, and the statement runs
    there rather than in the member labelled as the database: scenario 26 asks every member of a
    clustered database (HIL-1230)."""
    if stand.database is None:
        raise StandRefused(f"{stand.project} labels no service as its database (hilos.role: database)")
    if not statement:
        raise StandRefused("usage: cluster db-sql <statement> [<member>]")
    database = stand.database
    if member is not None and member != database.service:
        database = _database_member(stand, member)
    return _run(["docker", "exec", database.container, "mariadb", f"-u{database.user}",
                 f"-p{database.password}", "-N", "-B", database.name, "-e", statement])


def db_log(stand, member=None):
    """The container log of one database member so far, without following it.

    Scenario 31 names why a replica stopped from a line only its server log carries; the
    stand is taken down after the scenario (HIL-1229).
    """
    if member is None:
        raise StandRefused("usage: cluster db-log <member>")
    return _run(["docker", "logs", _database_member(stand, member).container], merge_stderr=True)


# The node commands, as cluster.py and the scenarios name them: each answers with an Outcome.
NODE_COMMANDS = {
    "inspect": inspect,
    "inspect-local": inspect_local,
    "client": client,
    "kill": kill,
    "start": start,
    "recreate": recreate,
    "crash-daemon": crash_daemon,
    "restart-daemon": restart_daemon,
    "freeze-daemon": freeze_daemon,
    "watchdog-expire-heartbeat": watchdog_expire_heartbeat,
    "watchdog-expire-stop": watchdog_expire_stop,
    "kill-worker": kill_worker,
    "freeze-worker": freeze_worker,
    "container-id": container_id,
    "container-log": container_log,
    "partition": partition,
    "heal": heal,
    "cut": cut,
    "mend": mend,
    "entry-upgrade": entry_upgrade,
    "entry-welcome": entry_welcome,
    "direct-upgrade": direct_upgrade,
    "entry-hold": entry_hold,
}


def execute(stand, command, *args, **options):
    """Run one of the commands that answer with an Outcome, by the name cluster.py gives it."""
    if command == "stranger":
        return stranger(stand, *args[:1])
    if command == "own-directory":
        if not args:
            raise StandRefused("usage: cluster own-directory <node> {on|off}")
        return own_directory(stand, *args[:2])
    if command == "own-env":
        if not args:
            raise StandRefused("usage: cluster own-env <node> {NAME=value...|off}")
        return own_env(stand, *args)
    if command == "db-sql":
        return db_sql(stand, *args[:2])
    if command == "db-log":
        return db_log(stand, *args[:1])
    if command in ("db-kill", "db-start"):
        if len(args) != 1:
            raise StandRefused(f"usage: cluster {command} <member>")
        return (db_kill if command == "db-kill" else db_start)(stand, args[0])
    if command in ("db-voter-kill", "db-voter-start", "db-voter-log"):
        if len(args) != 1:
            raise StandRefused(f"usage: cluster {command} <voter>")
        return {"db-voter-kill": db_voter_kill, "db-voter-start": db_voter_start,
                "db-voter-log": db_voter_log}[command](stand, args[0])
    if command in ("db-cut", "db-mend"):
        return (db_cut if command == "db-cut" else db_mend)(stand, *args)
    if command == "db-proxy":
        if args:
            raise StandRefused("usage: cluster db-proxy")
        return db_proxy(stand)
    if command == "entry-upgrade":
        if len(args) > 1:
            raise StandRefused("usage: cluster entry-upgrade [<master>]")
        return entry_upgrade(stand, *args)
    if command == "entry-welcome":
        if not 1 <= len(args) <= 3:
            raise StandRefused("usage: cluster entry-welcome <master> [<session-token>] [<pass>]")
        return entry_welcome(stand, *args)
    if command == "direct-upgrade":
        if len(args) != 1:
            raise StandRefused("usage: cluster direct-upgrade <node>")
        return direct_upgrade(stand, *args)
    if command in ("restart-daemon", "freeze-daemon", "watchdog-expire-heartbeat", "watchdog-expire-stop"):
        if len(args) != 1:
            raise StandRefused(f"usage: cluster {command} <node>")
        return NODE_COMMANDS[command](stand, *args)
    if command == "entry-hold":
        if len(args) != 2:
            raise StandRefused("usage: cluster entry-hold <master> {up|down}")
        return entry_hold(stand, *args)
    if command == "liveness-hold":
        if not 2 <= len(args) <= 3:
            raise StandRefused(LIVENESS_HOLD_USAGE)
        return liveness_hold(stand, *args)
    if command in ("cut", "mend"):
        return NODE_COMMANDS[command](stand, *args)
    if not args:
        raise StandRefused(f"unknown node '' (expected one of: {' '.join(stand.members)})")
    return NODE_COMMANDS[command](stand, *args, **options)


# ------------------------------------------------------------------ node logs

def node_log_path(node):
    """Where a node's daemon log lands on the host: the directory the stand bind-mounts out of
    the container's /var/log/hilos (one volume per node), and the daemon writes daemon.log there
    because DAEMON_LOG_FILE in .env.example says so."""
    return node.log_file


def node_log(node, offset=0, *, incarnation=False):
    """The daemon log a node wrote from a byte offset on: its text, or '' when there is no
    file. Read from the host - the files inside the mount are root-owned but world-readable,
    so no sudo and no docker exec are needed. An offset names a byte of ONE file, so it holds
    only while the node does not start between measuring and reading; a node that does is
    read by node_log_mark() instead. With incarnation=True, replay rotation batches before
    the current file back to the latest daemon start; offsets retain their single-file meaning."""
    if incarnation:
        if offset != 0:
            raise ValueError("an incarnation replay cannot use a single-file offset")
        return node_log_segments(node).life.decode("utf-8", errors="replace")
    try:
        with open(node_log_path(node), "rb") as f:
            f.seek(offset)
            return f.read().decode("utf-8", errors="replace")
    except FileNotFoundError:
        return ""


def agent_log(node, agent_id):
    """Read an agent's current main log from the host, or return '' before it exists."""
    # AgentLogStream::streamName replaces each non-matching byte in the UTF-8 id.
    safe_id = re.sub(rb"[^a-zA-Z0-9_-]", b"_", agent_id.encode("utf-8")).decode("ascii")
    path = node_log_path(node).with_name(f"agent-{safe_id}.log")
    try:
        return path.read_bytes().decode("utf-8", errors="replace")
    except FileNotFoundError:
        return ""


class JournalChanging(ValueError):
    """The node's daemon journal could not be confirmed at one rotation boundary."""


JournalSegment = namedtuple("JournalSegment", "batch identity content")
JournalSnapshot = namedtuple("JournalSnapshot", "parts life_start life")
DAEMON_BOOT = re.compile(rb"^\[[^\]\r\n]+\] (?:\[INFO\] )?Daemon started with epoll\n", re.MULTILINE)


def _journal_snapshot(parts):
    """Keep the raw cursor evidence and replay only complete segments back to the last boot."""
    position = sum(len(part.content) for part in parts)
    for index in range(len(parts) - 1, -1, -1):
        content = parts[index].content
        position -= len(content)
        if content and not content.endswith(b"\n"):
            raise JournalChanging("incomplete current daemon journal")
        starts = list(DAEMON_BOOT.finditer(content))
        if starts:
            start = starts[-1].start()
            life = content[start:] + b"".join(part.content for part in parts[index + 1:])
            return JournalSnapshot(parts, position + start, life)
    raise JournalChanging("no complete daemon start in journal")


def _journal_paths(path):
    """Follow the carrier in its publication order. A batch has one logical name."""
    paths = {}
    for root in (path.parent / "staging", path.parent / "archive"):
        for batch in root.glob("*"):
            if (batch.name.startswith(".incoming-") and
                    (path.parent / "staging" / batch.name.removeprefix(".incoming-")).is_dir()):
                raise JournalChanging(f"log batch in transit: {batch}")
            if re.fullmatch(r"\d{4}(?:-\d{2}){5}Z", batch.name):
                candidate = batch / path.name
                if candidate.is_file():
                    paths[batch.name] = candidate
    ordered = sorted(paths.items())
    if path.is_file():
        ordered.append((None, path))
    return ordered


def node_log_segments(node):
    """Snapshot segments in append order; confirm names, open-file identities and the current life.

    The active file may grow during a read. A rename, copy or short current line
    needs another observation. Re-list staging before archive on each attempt.
    """
    path = node_log_path(node)
    for _ in range(3):
        try:
            parts = []
            for batch, candidate in _journal_paths(path):
                with candidate.open("rb") as stream:
                    stat = os.fstat(stream.fileno())
                    content = stream.read(stat.st_size)
                if len(content) != stat.st_size:
                    raise JournalChanging(f"incomplete daemon journal: {candidate}")
                parts.append(JournalSegment(batch, (stat.st_dev, stat.st_ino), content))
            latest = _journal_paths(path)
            if [name for name, _ in latest] != [part.batch for part in parts]:
                continue
            for part, (_, candidate) in zip(parts, latest):
                stat = candidate.stat()
                if ((stat.st_dev, stat.st_ino) != part.identity or stat.st_size < len(part.content)
                        or part.batch is not None and stat.st_size != len(part.content)):
                    break
            else:
                return _journal_snapshot(parts)
        except (FileNotFoundError, JournalChanging):
            continue
    raise JournalChanging(f"cannot confirm daemon journal segments: {path}")


def node_log_boundary(parts, mark):
    """Locate the marked byte prefix even when the active file has become a batch."""
    if len(parts) < len(mark):
        raise JournalChanging("lost pre-fault daemon journal segment")
    size = 0
    for old, current in zip(mark, parts):
        if old.batch is not None:
            matches = old.batch == current.batch and old.content == current.content
        else:
            # Rotation renames this inode into staging; a cross-device carry
            # publishes a copy of that same prefix in the next named batch.
            matches = (current.identity == old.identity or
                       current.batch is not None and current.identity[0] != old.identity[0])
            matches = matches and current.content.startswith(old.content)
        if not matches:
            raise JournalChanging("cannot locate pre-fault daemon journal boundary")
        size += len(old.content)
    return size


def node_log_size(node):
    """Byte length of a node's daemon log, or 0 when there is no file yet - an offset into that
    one file, good while the node does not start before it is read; otherwise node_log_mark()."""
    try:
        return node_log_path(node).stat().st_size
    except FileNotFoundError:
        return 0


LogMark = namedtuple("LogMark", "inode size")


def node_log_mark(node):
    """Which file a node's daemon log is right now and how long it is: the mark to read a node
    that STARTS between measuring and reading. An offset cannot do that - starting a container
    starts its watcher, and the watcher moves every *.log of the node to staging/<time>/
    before the daemon writes its first line (DockerManager::rotateLogs()), so the daemon opens
    a fresh file and an offset of the old one reads the new one past whatever it wrote first.
    LogMark(None, 0) when there is no file yet."""
    try:
        st = node_log_path(node).stat()
    except FileNotFoundError:
        return LogMark(None, 0)
    return LogMark(st.st_ino, st.st_size)


def node_log_since(node, mark):
    """What a node's daemon log gained after its mark: the tail past the marked size while the
    file is still the marked one, the whole file once it is another. Before the start rotates
    the log that tail is empty, so a line a previous run left is never read as this run's.
    The inode is compared off the OPEN descriptor, not a second stat of the path, so a
    rotation between the two cannot compare one file and read the other. What it cannot see:
    lines the node added to the OLD file between the mark and its restart stay in staging -
    no scenario needs them. '' when there is no file."""
    try:
        with open(node_log_path(node), "rb") as f:
            same_file = os.fstat(f.fileno()).st_ino == mark.inode
            f.seek(mark.size if same_file else 0)
            return f.read().decode("utf-8", errors="replace")
    except FileNotFoundError:
        return ""
