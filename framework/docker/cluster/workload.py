"""A workload laid over a cluster stand's nodes and taken back, leaving the rest as it was (HIL-2795).

A scenario about where work goes needs nodes whose room is known: memory filled to the last place,
slots still free, and on every node one piece of work that a planned move may not take. This module
lays that out through the test commands `test:cluster:agent:place` and `test:cluster:agent:cancel`,
and takes back exactly what it laid out, with no restart of the stand.

It has work of two kinds:
  ram  the ballast probe, which takes BALLAST_RAM_COST of ram and a slot;
  pin  the pinned probe, which takes a slot alone and stays on its node through a planned move.
Work that takes a slot and may be moved is the stand's own fleet, used as it stands. No fleet
member of this module's own joins it: a stopped member leaves its status row behind, and
fleet_started() counts the fleet exactly.

What is the workload's own is told by the name of a record alone: its type is one of the two and its
whole index is `<workload name>-<kind>-<number>`. Everything else on the stand is somebody else's and is
never canceled here, another ballast included.

Every function that talks to the stand takes the scenarios module as its first argument, like the
scenarios of merge.py and erasure.py.
"""

import itertools
import json
import re
import time
from contextlib import contextmanager

# The workload's name when the caller gives it none, the first part of every index it asks for.
NAME = "workload"
# The kinds of work it asks for: the middle part of an index, and what want() and fits() take.
RAM = "ram"
PIN = "pin"
# A kind fits() alone takes: any work that costs a slot and nothing else.
SLOT = "slot"


# --------------------------------------------------------------- what is whose

def _agent_type(s, kind):
    return {RAM: s.BALLAST_AGENT_TYPE, PIN: s.PINNED_AGENT_TYPE}[kind]


def _number(s, row, kind, name):
    """The number of one record of this workload's kind, or None when the record is not its own."""
    if row.get("agentType") != _agent_type(s, kind):
        return None
    own = re.fullmatch(rf"{re.escape(name)}-{kind}-([0-9]+)", row.get("agentIndex") or "")
    return int(own.group(1)) if own else None


def _own(s, rows, name):
    """The workload's own among placement rows or placement refusals: both name the agent alike."""
    return [row for row in rows if any(_number(s, row, kind, name) is not None for kind in (RAM, PIN))]


def _leader(s, views):
    """The one leader, whose table everything here is read from."""
    named = s.leaders(views)
    assert len(named) == 1, f"the workload needs one leader to read and to ask, got {named}: {s.summarize(views)}"
    return named[0]


def _refusals(s, views):
    """Every last refusal the leader keeps."""
    return views[_leader(s, views)].get("placementRefusals") or []


# -------------------------------------------------------------------- picture

def _stock(s, views, node):
    """What one node declares by resource: `ram=10` among its capabilities is 10 of ram."""
    pairs = (tag.partition("=") for tag in s.declared_capabilities(views, node))
    return {resource: int(amount) for resource, _, amount in pairs if amount.isdigit()}


def _picture(s, views, name):
    """picture() of views already read."""
    leader = _leader(s, views)
    rows = s.leader_placements(views)
    nodes = {}
    for node in s.ALL_NODES:
        stock = _stock(s, views, node)
        if not stock:
            continue
        hosted = [row.get("agentType") for row in rows
                  if row.get("nodeId") == node and row.get("state") in s.LIVE_PLACEMENT_STATES]
        slots, ram = stock.get(s.RESOURCE_SLOTS, 0), stock.get(s.RESOURCE_RAM, 0)
        live, ballast = s.live_on(views, node), hosted.count(s.BALLAST_AGENT_TYPE)
        nodes[node] = {"slots": slots, "ram": ram, "live": live, "ballast": ballast,
                       "fleet": hosted.count(s.WORKER_AGENT_TYPE),
                       "free_slots": slots - live, "free_ram": ram - s.BALLAST_RAM_COST * ballast}
    own = {kind: {row["agentId"]: {"nodeId": row.get("nodeId"), "state": row.get("state")}
                  for row in rows if _number(s, row, kind, name) is not None}
           for kind in (RAM, PIN)}
    waiting = {row["agentId"]: (s.placement_refusal(views, row["agentId"]) or {}).get("refusals", [])
               for row in _own(s, rows, name) if row.get("state") == "unplaced"}
    return {"leader": leader, "nodes": nodes, "own": own, "waiting": waiting}


def picture(s, name=NAME):
    """The stand as its leader counts it, in plain values fit for JSON.

    `nodes` lists every node that declares a stock: what it declares, how many live placements it
    holds, how many of them are ballasts and fleet members - anybody's - and what is left free. `own`
    lists the workload's own records by kind, a waiting one with a null nodeId; `waiting` says for
    each of those why every node refused it.
    """
    return _picture(s, s.inspect_all(), name)


def fits(picture, node, kind):
    """Whether one more piece of work of a kind has room on a node of the picture."""
    # Imported here: the scenarios module imports this one, and a picture carries no costs.
    from scenarios import BALLAST_RAM_COST

    row = picture["nodes"][node]
    assert kind in (SLOT, PIN, RAM), f"{kind} is not a kind of work: {(SLOT, PIN, RAM)}"
    return row["free_slots"] >= 1 and (kind != RAM or row["free_ram"] >= BALLAST_RAM_COST)


# --------------------------------------------------------------- ask and cancel

def _ask(s, leader, kind, number, name):
    """Ask the leader once for one piece of work by its number."""
    agent_type, index = _agent_type(s, kind), f"{name}-{kind}-{number}"
    assert s.client(leader, "test:cluster:agent:place", agent_type, index), \
        f"could not ask {leader} to place {agent_type}:{index}"
    return f"{agent_type}:{index}"


def _cancel(s, leader, row):
    """Cancel one placement on the leader, the only node that answers for it."""
    assert s.client(leader, "test:cluster:agent:cancel", row["agentType"], row["agentIndex"]), \
        f"could not cancel {row['agentId']} on {leader}"


def _wait_started(s, agent_ids):
    """Wait until the leader calls every named agent started, and return the views that say so."""
    return s.wait_until(lambda v: all(s.placement_row(v, agent_id).get("state") == "started" for agent_id in agent_ids),
                        s.CONVERGE_TIMEOUT, f"{', '.join(agent_ids) or 'nothing'} started")


def want(s, kind, name=NAME):
    """Ask once for one more piece of work of a kind, under the lowest number no record holds.

    The state it ends in is the caller's to wait for: it may start, or wait for room. A number whose
    placement was canceled is free again, and the leader shows no record of the new ask until
    the old instance has confirmed its stop - so wait for the record before asking for the next.
    """
    views = s.inspect_all()
    taken = {_number(s, row, kind, name) for row in s.leader_placements(views)}
    number = next(number for number in itertools.count() if number not in taken)
    return _ask(s, _leader(s, views), kind, number, name)


def release(s, node, name=NAME):
    """Take the workload's lowest-numbered started ballast off a node, and ask for nothing instead."""
    views = s.inspect_all()
    held = {_number(s, row, RAM, name): row for row in s.leader_placements(views)
            if _number(s, row, RAM, name) is not None and row.get("nodeId") == node and row.get("state") == "started"}
    assert held, (f"{node} runs no ballast of {name} to release: "
                  f"{json.dumps(_picture(s, views, name))}")
    row = held[min(held)]
    leader = _leader(s, views)
    _cancel(s, leader, row)
    s.wait_until(lambda v: s.leaders(v) == [leader] and not s.placement_row(v, row["agentId"]),
                 s.CONVERGE_TIMEOUT, f"{row['agentId']} gone from the placements")
    return row["agentId"]


def cleanup(s, name=NAME):
    """Cancel every record of the workload, a waiting one included, and leave everybody else's alone."""
    views = s.inspect_all()
    leader = _leader(s, views)
    # The waiting ones first: the room a canceled ballast leaves would start one of them on the way out.
    for row in sorted(_own(s, s.leader_placements(views), name), key=lambda row: row["state"] != "unplaced"):
        _cancel(s, leader, row)

    def gone(v):
        # Named first: without a leader there is no table to read, and an empty one would pass.
        return s.leaders(v) == [leader] and not _own(s, s.leader_placements(v) + _refusals(s, v), name)

    s.wait_until(gone, s.CONVERGE_TIMEOUT, f"no placement and no refusal of {name} left on {leader}")


def prepare(s, name=NAME):
    """Lay the workload out from nothing: a pinned probe on every node, then ballast in all free ram.

    The policy picks the node of each pinned probe: the one with the smaller share of its slots taken.
    So the probes are counted from the load of the nodes in the leader's picture - as many as level every
    node with the busiest, and one more for each, but no more than there are slots free. The ballast is
    asked for by the count of places free, so somebody else's ballast stays where it is and none of this
    workload's is left waiting. Each kind is asked for in one go. Returns the picture of the result.
    """
    cleanup(s, name)
    laid = picture(s, name)

    # Asked for in one go: the leader holds a slot for every probe it is starting, so each ask counts
    # the ones before it.
    nodes = laid["nodes"]
    top = max((row["live"] for row in nodes.values()), default=0)
    need = sum(top - row["live"] for row in nodes.values()) + len(nodes)
    free_slots = sum(max(row["free_slots"], 0) for row in nodes.values())
    pins = min(need, free_slots)
    views = _wait_started(s, [_ask(s, laid["leader"], PIN, number, name) for number in range(pins)])
    laid = _picture(s, views, name)
    pinned = {row["nodeId"] for row in laid["own"][PIN].values() if row["state"] == "started"}
    bare = [node for node in laid["nodes"] if node not in pinned]
    assert not bare, f"{pins} pinned probes of {name} left {bare} without one: {json.dumps(laid)}"

    # The cleanup left no number taken, and the count is known, so they are asked for in one go.
    places = sum(row["free_ram"] // s.BALLAST_RAM_COST for row in laid["nodes"].values())
    views = _wait_started(s, [_ask(s, laid["leader"], RAM, number, name) for number in range(places)])
    laid = _picture(s, views, name)
    assert all(row["free_ram"] < s.BALLAST_RAM_COST for row in laid["nodes"].values()), \
        f"{places} ballasts of {name} left room for another: {json.dumps(laid)}"
    return laid


# ------------------------------------------------------------------- scenario

def _ballast_by_node(laid):
    """How many of the workload's own ballasts each node runs."""
    hosts = [row["nodeId"] for row in laid["own"][RAM].values() if row["state"] == "started"]
    return {node: hosts.count(node) for node in laid["nodes"]}


def _found(s, name):
    """What the workload has to leave as it was: the ballast and the free ram of every node, and where
    everybody else's work stands.

    Everybody else is the singletons and the ordinary fleet. Other indexed agents are left out: a
    person's agent goes when it falls idle and comes back when it is needed, on its own.
    """
    views = s.inspect_all()
    fleet = {f"{s.WORKER_AGENT_TYPE}:{index}" for index in range(s.WORKER_FLEET_SIZE)}
    return {
        "ram": {node: {"ballast": row["ballast"], "free_ram": row["free_ram"]}
                for node, row in _picture(s, views, name)["nodes"].items()},
        "others": {row["agentId"]: [row.get("nodeId"), row.get("state")] for row in s.leader_placements(views)
                   if row.get("agentIndex") is None or row["agentId"] in fleet},
        "own": [row["agentId"] for row in _own(s, s.leader_placements(views) + _refusals(s, views), name)],
    }


def _assert_as_found(s, base, name, when):
    now = _found(s, name)
    assert not now["own"], f"{when} the leader still names {now['own']}"
    for what in ("ram", "others"):
        moved = {key: {"before": base[what].get(key), "after": now[what].get(key)}
                 for key in sorted(base[what].keys() | now[what].keys())
                 if base[what].get(key) != now[what].get(key)}
        assert not moved, f"{when} the stand is not as it was found: {json.dumps(moved)}"


@contextmanager
def _told_with_the_picture(s, name):
    """Add the leader's picture to a failure on its way out.

    The failure stays the object it was: the runner retries a timeout and not a broken invariant, and
    tells them apart by the type.
    """
    try:
        yield
    except AssertionError as failure:
        try:
            seen = json.dumps(picture(s, name))
        except AssertionError as unread:
            seen = f"unread: {unread}"
        failure.args = (f"{failure}\nthe leader's picture: {seen}",)
        raise


def scenario_63_workload_leaves_the_stand_as_found(s):
    """The workload is laid out, refilled and taken back twice, and the stand is as it was (HIL-2795).

    What each step proves:

    - prepare fills the ram of both slaves and leaves them slots, with a pinned probe on each;
    - then work that costs a slot still starts, and work that costs ram waits, refused by both
      slaves for ram alone;
    - releasing one ballast starts the waiting one in its place with no second ask, and moves nothing
      else of the workload;
    - cleanup leaves the ballast, the free ram, the fleet and every singleton where they were found,
      with no restart of the stand;
    - prepare gives the same layout again both after a cleanup and over what an early exit left.

    The base is read after a cleanup of its own: a retry runs on the stand the timed-out attempt left.
    What triggered the start of the waiting work, the release or the periodic retry that may come
    first, is printed and not asserted. The 5/2 split, the whole refusal and the queue are 18's, 37's
    and 43's to prove.
    """
    started = time.monotonic()
    name = NAME
    s.wait_converge(s.ALL_NODES)
    s.wait_until(s.fleet_started, s.CONVERGE_TIMEOUT, "the ordinary fleet started before the workload")
    with _told_with_the_picture(s, name):
        cleanup(s, name)
        base = _found(s, name)

        print("    laying the workload out: a pinned probe on every slave, then ballast in all their ram")
        laid = prepare(s, name)
        leader, nodes = laid["leader"], laid["nodes"]
        assert sorted(nodes) == sorted(s.SLAVES), f"the slaves {s.SLAVES} are to declare the room, not {sorted(nodes)}"
        assert len({row["slots"] for row in nodes.values()}) == 1, f"the slaves declare unequal slots: {nodes}"
        pinned_on = {row["nodeId"] for row in laid["own"][PIN].values() if row["state"] == "started"}
        for slave, row in nodes.items():
            assert row["free_slots"] >= 1 and row["free_ram"] < s.BALLAST_RAM_COST, \
                f"{slave} is to have a slot left and no ram: {row}"
            assert slave in pinned_on, f"{slave} runs no pinned probe of {name}"
        ballast = _ballast_by_node(laid)
        print(f"    {leader} holds ballast {ballast} and {len(laid['own'][PIN])} pinned")

        pinned = want(s, PIN, name)
        _wait_started(s, [pinned])
        waiting = want(s, RAM, name)
        views = s.wait_until(lambda v: s.placement_row(v, waiting).get("state") == "unplaced",
                             s.CONVERGE_TIMEOUT, f"{waiting} waiting for ram")
        rows = [row for row in s.leader_placements(views) if row["agentId"] == waiting]
        assert len(rows) == 1 and rows[0].get("nodeId") is None, \
            f"{waiting} is to have one record and no node while the ram is full: {rows}"
        full = _picture(s, views, name)
        refused = {refusal["nodeId"]: refusal for refusal in full["waiting"][waiting]}
        for slave in s.SLAVES:
            refusal = refused.get(slave) or {}
            assert (refusal.get("reasonCode") == s.REFUSAL_INSUFFICIENT_CAPACITY
                    and list(refusal["shortfalls"]) == [s.RESOURCE_RAM]), \
                f"{slave} is to refuse {waiting} for ram alone: {refusal}"
            assert fits(full, slave, SLOT) and not fits(full, slave, RAM), \
                f"{slave} is to have room for a slot and none for a ballast: {full['nodes'][slave]}"
        print(f"    {pinned} started with the ram full; {waiting} waits, refused for ram by {s.SLAVES}")

        freed = min(nodes, key=lambda node: (nodes[node]["ram"], node))
        mark = s.node_log_mark(leader)
        released = release(s, freed, name)
        resumed = f"Placement resumed: '{waiting}' on '{freed}'"
        views = s.wait_until(lambda v: s.placement_row(v, waiting).get("state") == "started"
                             and resumed in s.node_log_since(leader, mark),
                             s.CONVERGE_TIMEOUT, f"{waiting} started on {freed} in the place of {released}")
        after = _picture(s, views, name)
        journal = s.node_log_since(leader, mark)
        assert after["own"][RAM][waiting] == {"nodeId": freed, "state": "started"}, \
            f"{waiting} is to run on {freed}, where the room was made: {after['own'][RAM][waiting]}"
        assert journal.count(resumed) == 1, f"{leader} is to log one entry, not {journal.count(resumed)}: {resumed}"
        assert s.placement_refusal(views, waiting) is None, f"{waiting} kept its refusal after starting"
        for kind in (RAM, PIN):
            kept = {agent_id: row for agent_id, row in full["own"][kind].items() if agent_id not in (released, waiting)}
            now = {agent_id: row for agent_id, row in after["own"][kind].items() if agent_id != waiting}
            assert now == kept, f"releasing {released} moved the workload's other work: {kept} became {now}"
        triggers = re.findall(rf"Placement retry: '{re.escape(waiting)}' trigger=(\w+)", journal)
        print(f"    {released} released on {freed}; {waiting} took its place, retries: {', '.join(triggers) or 'none'}")

        cleanup(s, name)
        _assert_as_found(s, base, name, "after the first cleanup")

        print("    laying it out again, over a clean stand and then over what an early exit leaves")
        for left in ("a cleanup", "an early exit"):
            again = prepare(s, name)
            assert _ballast_by_node(again) == ballast, \
                f"after {left} the ballast lies as {_ballast_by_node(again)}, not {ballast}"
            assert not again["waiting"], f"after {left} the workload still waits: {again['waiting']}"
            if left == "a cleanup":
                # Seen waiting before the exit: a record the leader does not show yet is none to clean.
                abandoned = want(s, RAM, name)
                s.wait_until(lambda v: s.placement_row(v, abandoned).get("state") == "unplaced",
                             s.CONVERGE_TIMEOUT, f"{abandoned} waiting when the workload is abandoned")
        cleanup(s, name)
        _assert_as_found(s, base, name, "after the last cleanup")

    return (f"ballast {ballast} filled the ram and left slots; {waiting} waited for ram and took the place of "
            f"{released} on {freed} with no second ask; laid out three times alike, and the stand is as it was "
            f"found, in {time.monotonic() - started:.1f}s")
