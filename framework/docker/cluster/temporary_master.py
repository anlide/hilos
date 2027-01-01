"""A temporary master beside a running cluster stand, for the length of a block (HIL-2794).

A scenario about changing the voter set needs one more master than its stand declares: a node that
joins the running mesh without a vote and leaves no trace after the scenario. fourth_master() gives
it for the length of a `with` block and returns the stand to the nodes it declares on every way out.

Inside the block the temporary master is one of MASTERS and ALL_NODES, so the helpers of the
scenarios module read the stand as it is. control.restart() has no place there: it takes the
temporary master down with the stand and starts the declared nodes alone.

The cleanup restarts the whole stand with its saved voter set cleared, so the voter file ids and the
starts of the nodes are new after it. What it returns is the shape: the declared nodes, a first
voter record of the declared masters and the database the stand had.

Every function that talks to the stand takes the scenarios module as its first argument, like the
workload of workload.py.
"""

import sys
import time
from contextlib import contextmanager

import control

VOTER_STATE_FILE = "voter-set.state.json"


def _wait(s, missing, desc):
    """Wait until missing(views) names nothing and return those views; a timeout says what it named last."""
    last = []

    def nothing(views):
        last[:] = missing(views)
        return not last

    try:
        return s.wait_until(nothing, s.CONVERGE_TIMEOUT, desc)
    except s.ScenarioTimeout as timeout:
        # The same object: the runner retries a timeout and tells it by the type.
        timeout.args = (f"{timeout}\nstill missing: {'; '.join(last)}",)
        raise


def _prog(s):
    """The command line a person would type for this stand, for what the controller prints."""
    return f"{sys.argv[0]} {s.STAND.compose}"


def _roster(views, node):
    """The nodes one node knows, by id."""
    return {row["nodeId"]: row for row in views[node].get("nodes", [])}


def _voters(s, views):
    """What every node reports as the first voter record: its number, its pairs and its quorum."""
    return {node: s.voter_snapshot(node, views[node]) for node in s.ALL_NODES}


def _names(record):
    _, pairs, _ = record
    return [node for node, _ in pairs]


def _unsettled(s, views):
    """What keeps the views from being read: a mesh still converging, a voter record not published yet."""
    if not s.converged(s.ALL_NODES)(views):
        return [f"one leader with {s.ALL_NODES} online and no placement on its way"]
    if not s.voter_views_ready(views):
        return ["the voter record of every node"]
    return []


# -------------------------------------------------------------------- picture

def picture(s):
    """The stand before its temporary master: the start of every node as the leader knows it, the one
    voter record they all report and the marker of the database."""
    def missing(views):
        unsettled = _unsettled(s, views)
        if unsettled:
            return unsettled
        roster = _roster(views, s.leaders(views)[0])
        return [f"the start of {node}" for node in s.ALL_NODES if roster[node].get("start") is None]

    views = _wait(s, missing, "the stand settled before its temporary master")
    leader = s.leaders(views)[0]
    roster, voters = _roster(views, leader), _voters(s, views)
    for node, record in voters.items():
        assert record == voters[leader], f"{node} reports voter record {record!r}, {leader} {voters[leader]!r}"
    assert _names(voters[leader]) == sorted(s.MASTERS), \
        f"the voters are to be the declared masters {sorted(s.MASTERS)}, not {_names(voters[leader])}"
    marker = s.db_sql(s.DATABASE_MARKER_SQL)
    assert s.DATABASE_MARKER.fullmatch(marker), f"the database answered no marker: {marker!r}"
    return {"starts": {node: roster[node]["start"] for node in s.ALL_NODES},
            "voters": voters[leader], "marker": marker}


# ------------------------------------------------------------------- the block

def _not_joined(s, before, views):
    """What the temporary master still lacks to be worked with, asked while it is counted among the nodes.

    A node that restarted, a vote or the leadership of the temporary master and another voter record
    are refused at once: no wait undoes them.
    """
    named = s.leaders(views)
    if len(named) != 1:
        return [f"one leader, not {named}"]
    node, leader = s.STAND.temporary_master.id, named[0]
    roster, view = _roster(views, leader), views.get(node) or {}

    # A null start is one the leader does not know yet; only another one tells of a restart.
    starts = {declared: (roster.get(declared) or {}).get("start") for declared in before["starts"]}
    restarted = {declared: start for declared, start in starts.items()
                 if start is not None and start != before["starts"][declared]}
    assert not restarted, f"{sorted(restarted)} restarted beside {node}: {before['starts']} became {starts}"
    assert leader != node and not view.get("hasVote"), f"{node} has a vote or leads outside the voter set"

    missing = [f"the start of {declared}" for declared, start in starts.items() if start is None]
    row = roster.get(node) or {}
    mode = row.get("placementMode") or {}
    stated = {"online": row.get("online"), "role": row.get("role"),
              "mode": mode.get("mode"), "confirmed": mode.get("confirmed")}
    if stated != {"online": True, "role": "master", "mode": "open", "confirmed": True}:
        missing.append(f"{node} online as a master that confirmed the open mode, {leader} says {stated}")
    if not s.voter_views_ready(views):
        return [*missing, "the voter record of every node"]
    if view.get("voterSet") != views[leader].get("voterSet"):
        return [*missing, f"the voter record of {leader} on {node}"]
    for reporter, record in _voters(s, views).items():
        assert record == before["voters"], f"{reporter} reports voter record {record!r}, it was {before['voters']!r}"
    if not (s.STAND.temporary_master.log_dir / VOTER_STATE_FILE).exists():
        missing.append(f"{VOTER_STATE_FILE} of {node} on the disk")
    return missing


@contextmanager
def fourth_master(s):
    """Raise the stand's temporary master for the block and give its id; take it back on every way out.

    The block starts once the leader knows the node online with its placement mode confirmed, and the
    node holds the voter record of the others without a vote of its own. A failure of the block is
    raised as it was after a cleanup that worked; a cleanup that did not raises StandUnusable, which
    keeps the block's failure and stops the matrix.
    """
    declared = s.STAND
    joined = declared.with_temporary_master()
    before = picture(s)
    node, failure = declared.temporary_master.id, None
    try:
        code = control.temporary_master(declared, "up", _prog(s))
        assert code == 0, f"could not raise {node} (exit {code})"
        s.bind(joined)
        _wait(s, lambda views: _not_joined(s, before, views), f"{node} joined without a vote")
        yield node
    except BaseException as error:
        failure = error
        raise
    finally:
        s.bind(declared)
        cleanup(s, before, failure)


# ------------------------------------------------------------------- the return

def _not_as_declared(s, before, views):
    """What still tells the stand from the one it was before its temporary master."""
    unsettled = _unsettled(s, views)
    if unsettled:
        return unsettled
    missing = []
    for node in s.ALL_NODES:
        seen = {known: row.get("online") for known, row in _roster(views, node).items()}
        if seen != dict.fromkeys(s.ALL_NODES, True):
            missing.append(f"{node} sees the nodes {seen}, not {s.ALL_NODES} online")
        if views[node].get("hasVote") is not (node in s.MASTERS):
            missing.append(f"{node} says hasVote={views[node].get('hasVote')}")
    for node, record in _voters(s, views).items():
        if _names(record) != sorted(s.MASTERS):
            missing.append(f"{node} names the voters {_names(record)}, not {sorted(s.MASTERS)}")
    if not s.fleet_started(views) or not s.fleet_rows_where_read(views):
        missing.append("the ordinary fleet started, with its rows where they are read")
    if missing:
        return missing

    # Outside the nodes' replies, so asked only once those replies are right.
    temporary = s.STAND.temporary_master
    if temporary.id in control.as_it_stands(s.STAND).members:
        missing.append(f"the container of {temporary.id} gone")
    left = [name for name in control.CLUSTER_STATE_FILES if (temporary.log_dir / name).exists()]
    if left:
        missing.append(f"{left} of {temporary.id} gone")
    marker = s.db_sql(s.DATABASE_MARKER_SQL)
    if marker != before["marker"]:
        missing.append(f"the database marked {before['marker']}, it answers {marker!r}")
    return missing


def cleanup(s, before, failure=None):
    """Return the stand to its declared nodes and wait until it is as the picture found it.

    Whatever goes wrong here leaves a stand no other scenario can trust, so it is raised as
    StandUnusable with the failure the block had already met.
    """
    try:
        code = control.temporary_master(s.STAND, "down", _prog(s))
        assert code == 0, f"temporary-master down answered {code}"
        _wait(s, lambda views: _not_as_declared(s, before, views), "the stand back to its declared nodes")
    except Exception as error:
        raise s.StandUnusable(f"{s.STAND.temporary_master.id} was not cleaned up: {error}", failure) from error


# -------------------------------------------------------------------- scenario

def scenario_64_temporary_fourth_master(s):
    """A temporary master joins without a vote, and its cleanup returns the stand (HIL-2794).

    What each step proves:

    - before it, every node reports the first voter record, of the declared masters alone;
    - with it, no declared node has restarted, every node, the new one included, reports that same
      record with the same quorum, and the new master keeps it on its disk without a vote or the lead;
    - after the cleanup of the live master every node sees the declared nodes alone and all online,
      the voters are the declared masters, each with its vote, the fleet works, nothing of the
      temporary master is left and the database is the same one.

    The leader and the term are not compared: a re-election of the stand's own may change them.
    """
    started = time.monotonic()
    before = picture(s)
    number, pairs, quorum = before["voters"]
    print(f"    {s.ALL_NODES} report voter record #{number} of {[node for node, _ in pairs]}, quorum {quorum}")

    with fourth_master(s) as node:
        _wait(s, lambda views: _not_joined(s, before, views), f"{node} beside the nodes found before it")
        print(f"    {node} joined in {time.monotonic() - started:.1f}s: no vote, the same record on "
              f"{s.ALL_NODES}, none of {sorted(before['starts'])} restarted")

    _wait(s, lambda views: _not_as_declared(s, before, views), "the stand as it was found")
    return (f"{node} joined without a vote beside {s.ALL_NODES} and left: voters {_names(before['voters'])}, "
            f"quorum {quorum}, the same database, in {time.monotonic() - started:.1f}s")
