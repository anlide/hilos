# Changing The Voter Set

Read this before changing which masters vote, storing or reading a master's
voter set, term or vote, or deciding what a master does after a restart or
with an empty disk.

## Scope And Status

The protocol on this page was decided by the project owner on 2026-12-22 and
completed on 2026-12-23 (HIL-2774). What was chosen, what it costs and what was
rejected is in [Owner Decisions And Cost](#owner-decisions-and-cost). Each
[implementation marker](../rule-authoring.md#a-rule-written-ahead-of-its-code)
names the leaf that lands the behavior before it. In a table, a marker at the
end of a row covers the whole row, and a marker inside a cell covers that cell.

Today a master reads its voter set from `CLUSTER_MASTER_SET` once at start and
keeps its term and its vote in memory only; see
[Consensus coordinator](daemon-lifecycle.md#consensus-coordinator-hil-339).
HIL-2783 replaces both.

The words used here and in
[Live cluster maintenance](daemon-lifecycle.md#live-cluster-maintenance): the
**initial voter list** is the list of masters in the configuration, today
`CLUSTER_MASTER_SET`; the **voter set** is the list of those whose votes count;
the **majority threshold** is more than half of the voter set; and **accepted**
is defined in [R3](#r3-when-a-change-is-accepted).

The frame:

- One leader directs the cluster, and it works only while it sees a majority.
  This is today's rule, and it stays.
- The voter set changes by exactly one vote at a time
  (not in the code yet — HIL-2784).
- Admitting a node grants it no vote (not in the code yet — HIL-2782).

**Why one vote at a time is not enough by itself.** The majorities of two
voter sets that differ by one vote always share a master. Two different changes
made from the same set can still miss each other. From `{A,B,C,D}` the change
"+E" can be saved by `{A,B,E}` and the change "+F" by `{C,D,F}`. Each is a
majority of its own set of five, and the two share nobody. Rules R2 and R4
exist to keep two such changes from both standing
(not in the code yet — HIL-2784).

## The Record And The File

A voter set is stored as one record of four parts
(not in the code yet — HIL-2783):

| Part | Meaning |
|---|---|
| `term` | The term of the leader that wrote the record, or 0 in the record of the first assembly |
| `number` | The number of this voter set, one higher after each change |
| `voters` | The full list of voters, never a difference from the previous list |
| `changeId` | The identifier of the change that created this voter set; the record of the first assembly has none |

These names, and `nodeId` and `fileId` below, are names inside this document.
The file's name and the names on the wire belong to the leaves; see
[Not Decided Here](#not-decided-here).

**A voter is a master together with its file.** `voters` names each voter as the
pair `(nodeId, fileId)`: the name of the master and the number of its file, with
at most one pair for one name (not in the code yet — HIL-2783). The examples
write such a pair as `C#40`. Where the number does not matter, a letter alone
stands for a master with the file it has always had.

A master whose own pair is not in a record's `voters` has no vote under that
record, even when the record holds another pair with its name
(not in the code yet — HIL-2783). This is one state, whatever led to it: the
master was admitted and never granted a vote, its vote was removed, or it came
back with a new file. Such a master saves records like every other one
(not in the code yet — HIL-2782).

**Order.** Compare two records by `term` first and by `number` second; the
higher one is newer (not in the code yet — HIL-2783).

**Beside the record.** The same file holds three more things
(not in the code yet — HIL-2783):

- the master's own `fileId`;
- its current term, which is never below the `term` of the record and can be
  above it, because an election comes before the first record of its term;
- the vote it gave in that term, as the pair of the candidate, or the fact that
  it gave none.

Masters hand each other the record, and these three stay with their master: it
never takes a `fileId` or a vote for itself from a neighbor
(not in the code yet — HIL-2783). A higher term named by a neighbor raises the
current term and brings no vote with it, as today. In a first assembly such a
term reaches the file only with the first vote or with the first record of a
`term` above 0; see
[Empty Disk And First Assembly](#empty-disk-and-first-assembly)
(not in the code yet — HIL-2783).

**The file number.** `fileId` is unique and never used again. A master creates
it once, when it starts without a file, and saves it with its first record
(not in the code yet — HIL-2783). The number stays the same through every
rewrite of the file and every restart that finds the file intact
(not in the code yet — HIL-2783). Masters tell each other their numbers in the
handshake (not in the code yet — HIL-2783). Do not use either of two values that
look similar: the [start number](transport.md#the-node-session) changes with
every start of the process, and the filesystem's own number of a file can
change with every rename.

**The file.**

- Keep one file per master, beside `DAEMON_LOG_FILE`
  (not in the code yet — HIL-2783). The freeze file already lives there; see
  [The Freeze Survives A Restart And A Leader Change](protected-mode.md#the-freeze-survives-a-restart-and-a-leader-change).
- Neither shared store can hold this state.
  [Runtime state](../runtime/rt-context.md#rtcontext-vs-dbcontext) is lost on
  restart, and MySQL is kept out of coordination between masters. A runtime
  collection also has [one owner](truth-source.md#core-rule) that writes it for
  all, while every master has a vote of its own.
- The master process writes it itself, synchronously
  (not in the code yet — HIL-2783).
- **"Saved" means on disk.** Four steps have to succeed: write the new file,
  fsync it, rename it over the old one, fsync the directory
  (not in the code yet — HIL-2783). Only then answer "saved", give a vote or act
  in a new term (not in the code yet — HIL-2783). `FsPath::publish()` does not
  give this today: it ignores a failed fsync and does not sync the directory.
- Keep only the last record, with no history of earlier ones
  (not in the code yet — HIL-2783).

**A failed save stops the node.** It does not matter whether the master was
saving a record, a new term or a vote, its vote for itself included. When any of
the four steps fails, the master at once takes no further part in elections,
directs no more work and gives up leadership, and the whole node stops with an
error (not in the code yet — HIL-2783). It gives no vote, does not answer
"saved" and does not go on from the older state
(not in the code yet — HIL-2783). The stop does not depend on a log line,
because the log is on the same disk (not in the code yet — HIL-2783). The other
nodes go on only while they see a majority, and nothing lowers the threshold for
them (not in the code yet — HIL-2783).

An ordinary stop is not enough for this. Today a node that leaves with an error,
as in `DaemonManager::requestEntropyStop()`, asks for the ordinary shutdown, and
until that is over its coordinator still answers vote requests. The ban on
votes, answers and orders therefore has to hold from the failure itself, before
the shutdown begins (not in the code yet — HIL-2783).

A stop with an error does not keep the process down either. In Docker the
[container watchdog](daemon-lifecycle.md#container-watchdog-and-crash-recovery-hil-450)
starts the daemon again whenever it dies. The new process then has one of the
three outcomes below (not in the code yet — HIL-2783).

**Three outcomes of a start.** The master looks at its file before any server
binds (not in the code yet — HIL-2783):

| The file | What the master does |
|---|---|
| Is there and intact | Restores all of it: its own `fileId`, the current term, the vote and the last saved record, even when that record has not been accepted yet. The operator does nothing (not in the code yet — HIL-2783) |
| Is there, but cannot be read, is damaged or makes no sense | Refuses to start. It never treats such a file as a missing one (not in the code yet — HIL-2783) |
| Is really not there | Starts as a passive master; see [Empty Disk And First Assembly](#empty-disk-and-first-assembly) (not in the code yet — HIL-2783) |

After reading an intact file, the master first saves what it has read once more,
by the same four steps and with the same `fileId`; if that fails, it refuses to
start (not in the code yet — HIL-2783). The process before it may have stopped
on an error after the rename, and then the file shows a state that is not
certain to be on the disk. A vote or a "saved" given from it could still be
lost.

## Rules

### R1. A master lives by its last saved record

A master applies a record from the moment it has saved it, without waiting for
the change to be accepted (not in the code yet — HIL-2783). The threshold for
elections and the threshold for work are the same: more than half of that
record's full `voters` (not in the code yet — HIL-2783). A pair whose file is
lost stays in the list and keeps the threshold where it was
(not in the code yet — HIL-2783).

Only exact pairs from that record's `voters` count, and each of them once. This
holds for the visible majority (not in the code yet — HIL-2783). It holds for
votes and for "saved" answers as well (not in the code yet — HIL-2784).

### R2. Who may create a change, and when

Only the leader creates a change, and only when all of these hold
(not in the code yet — HIL-2784):

- the leader's record carries the leader's own current term;
- a majority of that record's `voters`, counted as in R3, has answered "saved"
  to the leader in this term;
- no other change is in flight.

The new record keeps the same `term`, takes `number + 1` and the identifier of
this change, and its `voters` differ from the previous list by exactly one pair,
added or removed (not in the code yet — HIL-2784).

### R3. When a change is accepted

A change is accepted when the leader that wrote the record has collected "saved"
for exactly this record from a majority of the **new** voter set, while its term
has not changed (not in the code yet — HIL-2784). Its own successful save counts
when its pair is in that set, and so does each direct answer to its own
broadcast (not in the code yet — HIL-2784).

Do not count an answer for another record, an answer from another term, or the
answer of a master that has moved to a later term
(not in the code yet — HIL-2784).

**A file that `voters` does not name is counted nowhere.** Its master saves
records like every other one, but its "saved" does not count toward R2 or R3,
and under R7 it is not a voter that is online, even when `voters` holds an
earlier pair with the same name (not in the code yet — HIL-2784). The earlier
file may have given a vote for a successor that the new file knows nothing
about, and a "saved" from the new one could then confirm a change for the former
leader. Leaving it out does not lower the threshold
(not in the code yet — HIL-2784).

### R4. A new leader confirms its record first

After winning an election the leader first saves its record with its own term,
keeping `number`, `voters` and `changeId`, and then broadcasts it
(not in the code yet — HIL-2784). It takes no change until R2 holds
(not in the code yet — HIL-2784).

This settles a change the former leader left unfinished. If the winner had
saved that record, the change is carried through
(not in the code yet — HIL-2784). If it had not, the change is canceled: the
winner's rewritten record is newer and overwrites the unfinished one
(not in the code yet — HIL-2784).

### R5. Votes

- Save the new term and the vote before answering with the vote
  (not in the code yet — HIL-2783).
- A candidate's vote for itself is a vote too: save it before sending the vote
  requests (not in the code yet — HIL-2783).
- Give one vote per term and keep it until the term is over: losing the
  majority, a change of role or a restart does not clear it
  (not in the code yet — HIL-2783). Today a candidate that loses its majority
  clears its own vote within the same term
  (`ClusterCoordinator::tickCandidate()`).
- A master becomes a candidate only when its own record names its own pair: a
  new file that knows nothing of the earlier terms could otherwise lead one of
  them a second time and write a different record with the same `term` and
  `number` (not in the code yet — HIL-2783).
- Grant a vote only when the candidate's record is not older than the voter's
  own and names both exact pairs, the candidate's and the voter's
  (not in the code yet — HIL-2784).
- A master whose record has fallen behind can still grant its vote to a
  candidate with a newer one, even when its own record does not name it: the
  candidate's record decides (not in the code yet — HIL-2784).
- A candidate needs a majority of the one record it started the attempt with
  (not in the code yet — HIL-2784).

**A newer record ends the attempt.** A candidate that receives a strictly newer
record, by any path, gives up its attempt at once, even when the term has not
grown (not in the code yet — HIL-2784). It drops the votes it has collected and
every answer to this attempt that comes later (not in the code yet — HIL-2784).
An answer belongs to one attempt only: to its term, to the candidate's pair and
to the record the attempt started with (not in the code yet — HIL-2784).

Giving up does not clear the vote, does not lower the term and does not allow
another election in the same term (not in the code yet — HIL-2784). Receiving
the same record again does not end the attempt (not in the code yet — HIL-2784).
Scenario (o) shows what this prevents. Today a candidate gives up within its own
term when a leader's heartbeat reaches it (`ClusterCoordinator::onHeartbeat()`),
when it loses its majority (`ClusterCoordinator::tickCandidate()`), or when
there is no higher term left to stand in
(`ClusterCoordinator::startElection()`).

### R6. Delivery and catch-up

**Delivery.** The leader sends the record to the masters of both the old and
the new voter set, as a request that is owed
[an outcome](transport.md#the-outcome-a-sender-is-owed)
(not in the code yet — HIL-2784). Until the majority required by R3, or by R4
for the leader's own confirmation, has saved the record, the leader sends it
again to each master that has not answered "saved"
(not in the code yet — HIL-2784). A master that already has exactly this record
on disk, brought by catch-up, answers "saved" in the same term without writing
it a second time (not in the code yet — HIL-2784). That answer to the author is
what counts, not the catch-up before it (not in the code yet — HIL-2784). When
and how to send again is for HIL-2784 to decide.

**Catch-up.** Any master with a newer record, with a vote or without one, hands
it in the handshake to a neighbor that has an older record or none
(not in the code yet — HIL-2783). It also hands it over when it refuses a vote
request from a candidate with an older record (not in the code yet — HIL-2784).

A master that has saved a newer record also hands it at once, over the standing
links, to every master it is linked to (not in the code yet — HIL-2784). A
master that the record does not name hands it over too: it cannot become a
candidate itself, and it may be the only one that has the record
(not in the code yet — HIL-2784). Each receiver that saves the record hands it
on in the same way, and the spread ends by itself, because a master saves only a
newer record (not in the code yet — HIL-2784).

The receiver saves only a newer record and raises its own term at least to the
term of that record (not in the code yet — HIL-2783). Catch-up never counts
toward R2 or R3 (not in the code yet — HIL-2784).

A record with `term` 0 is not handed over: in a first assembly each master
writes it itself, after comparing the names and the file numbers with all the
others (not in the code yet — HIL-2783).

### R7. When a change is refused

Refuse the command, leaving the voter set as it was, in each of these cases
(not in the code yet — HIL-2784):

- this master is not the leader;
- the leader has not met R2 in its term yet;
- another change is in flight;
- the voter set number in the command is not the current one;
- the change removes the vote of the acting leader, which needs a confirmed
  successor first (see "Admission and votes" in
  [Live cluster maintenance](daemon-lifecycle.md#r4-operations));
- the change removes the last vote;
- the change grants a vote to a name that already has a pair in `voters`, or
  removes the vote of a name that has none;
- after the change fewer exact pairs of the new voter set would be online than
  its majority threshold needs;
- the candidate for a vote is not ready, or is not linked to every master; a
  master that has not saved a record in its own file yet is not ready.

**A repeated command is not refused for its own change.** When the leader's
record already carries the identifier of the command, only the first two cases
apply (not in the code yet — HIL-2784). In every other case the leader reports
on that change by R8 instead of refusing it, even when the master that got the
vote is offline by now (not in the code yet — HIL-2784).

A pair is never replaced in one step: remove the old one first, then grant a
vote to the new one (not in the code yet — HIL-2784).

**The command names a master, and the leader finds the pair.** When removing a
vote, the leader takes the pair from its own record, so the vote can be removed
even when its file is lost (not in the code yet — HIL-2784). When granting one,
it takes the pair that the ready node has now, over the link to that node
(not in the code yet — HIL-2784).

The operator sees which refusal it was when granting a vote
(not in the code yet — HIL-2792). The same holds when removing one
(not in the code yet — HIL-2793).

### R8. Recognizing a repeated command

The command that grants a vote names the master and carries the number of the
voter set it starts from and its own change identifier
(not in the code yet — HIL-2792). The command that removes a vote carries the
same three (not in the code yet — HIL-2793). The record keeps the `changeId` of
the change that created it (not in the code yet — HIL-2784).

Only the last record is kept, and a change is canceled by a new leader that
never had it, so no leader can tell a repeat of a canceled command from a first
delivery (not in the code yet — HIL-2784). Answer both by the same table: a
leader that has met R2 in its term compares the identifier first and the number
second (not in the code yet — HIL-2784). For a command with the identifier X:

| What the leader finds | Answer |
|---|---|
| Its record carries X | Report on that change, as in flight or accepted, and start nothing (not in the code yet — HIL-2784) |
| Its record does not carry X, and the number in the command is the current one | The change was canceled or never started; which of the two cannot be told and does not matter. Carry it out under the same X, unless another case of R7 refuses it (not in the code yet — HIL-2784) |
| Its record does not carry X, and the number is a different one | Refuse under R7, and name the current voter set and its number (not in the code yet — HIL-2784) |

A change is applied at most once, because after any accepted change the number
is a different one (not in the code yet — HIL-2784).

Read the outcome from the current leader, once it has a majority and has met R2
(not in the code yet — HIL-2784). Reading it without sending the command gives
the same three answers, and this is where the operator sees "canceled or never
started" (not in the code yet — HIL-2784). Reading never starts or repeats a
change; only sending the command again does (not in the code yet — HIL-2784).

## Empty Disk And First Assembly

**A master without a file is passive.** It does not vote, does not become a
candidate and does not answer "saved" (not in the code yet — HIL-2783).

**First assembly.** An initial voter list becomes the first voter set in five
steps.

1. Wait until every master on the initial voter list is online and each of them
   either has no file or goes on with an interrupted assembly, holding record
   number 1 untouched (not in the code yet — HIL-2783). Untouched means that the
   file holds no vote and no term above 0 (not in the code yet — HIL-2783).
   Otherwise the first election has begun and the voter set exists already: a
   master without a file then goes the way described below for an assembled
   cluster (not in the code yet — HIL-2783).
2. Each master settles its own file number before telling it to the others: a
   master without a file creates one, and a master with record number 1 keeps
   the one it has saved (not in the code yet — HIL-2783).
3. Compare names and file numbers in the handshake. Every master must have the
   same initial voter list, and a record number 1 that is already saved must
   name exactly the pairs that are present (not in the code yet — HIL-2783). If
   anything differs, do not assemble, do not hold an election, and report an
   error (not in the code yet — HIL-2783). Do not silently replace an untouched
   record that names other pairs (not in the code yet — HIL-2783).
4. Each master saves its own number together with the same record: `term` 0,
   `number` 1 and all the initial pairs as `voters`
   (not in the code yet — HIL-2783). A higher term that a neighbor names during
   the assembly, for example a slave that outlived the masters, stays in memory
   and reaches the file only with the first vote or with the first record of a
   `term` above 0 (not in the code yet — HIL-2783).
5. Hold the first election only after every master on the list has saved record
   number 1 (not in the code yet — HIL-2783).

After the first assembly the initial voter list in the configuration no longer
decides who votes (not in the code yet — HIL-2783).

**A master with an empty disk in an assembled cluster.** It creates a new file
number, takes the record from its neighbors and saves it with that number; from
then on it hands records on like every other master
(not in the code yet — HIL-2783). No earlier record gives a vote to the new
file: with `{A#71,B#12,C#40}` in the record, the master `C#93` is not counted as
`C#40` (not in the code yet — HIL-2783). It is in the same position as a master
that has just been admitted (not in the code yet — HIL-2782).

The operator returns the vote with two ordinary commands, both naming `C`. The
first removes the vote of `C#40` (not in the code yet — HIL-2793). The second is
given once that change is accepted, and grants a vote to `C#93`
(not in the code yet — HIL-2792). Neither command names a file number, because
the leader finds the pair (R7). If the former vote has been removed already,
only the grant is left to do (not in the code yet — HIL-2792).

**Slaves.** A slave stores no voter set and does not vote; it receives from the
masters a summary with the voter set and its majority threshold
(not in the code yet — HIL-2783).

**Known limits.**

- An isolated group with all the machines of the original initial voter list,
  each with an erased disk, cannot be told from a first installation, and it
  assembles as a separate cluster (not in the code yet — HIL-2783). Nothing on
  this page makes it safe to join two clusters that were assembled separately.
- When a majority of the voters is lost for good, nothing lowers the threshold
  and nothing assembles the cluster anew by itself
  (not in the code yet — HIL-2783).

**Test stands.** A cluster stand that is brought up anew starts with a first
assembly, because its harness erases the file (not in the code yet — HIL-2783).

## Steps

A record takes effect on a node at that node's "saved"
(not in the code yet — HIL-2783). A change takes effect for the cluster when R3
holds (not in the code yet — HIL-2784).

| Step | Who decides | Threshold for elections and work | Takes effect | Recovery |
|---|---|---|---|---|
| First assembly | All masters of the initial voter list together, once all are online and their lists and file numbers match | No election before every master has saved record number 1, then a majority of the list | On a node at its "saved"; for the cluster when the last master of the list has saved | Assembly waits for a missing master and goes on when it returns with record number 1 untouched, or without a file while nobody has saved record number 1 yet. If others have saved it, a master that comes back without a file has a new number, which does not match its pair there, and the assembly stops with an error. The way out is to stop every master, erase the file on each of them and assemble anew; no work has been done yet, so nothing is lost (not in the code yet — HIL-2783) |
| Election | The voters, by granting votes only to a candidate whose record is not older (not in the code yet — HIL-2784) | A majority of the `voters` in the candidate's own record (not in the code yet — HIL-2783) | When the candidate has collected that majority from exact pairs its record names (not in the code yet — HIL-2784) | A vote survives a restart, so a restarted master cannot vote twice in one term (not in the code yet — HIL-2783). A candidate that receives a newer record gives up, and its next election is in a later term (not in the code yet — HIL-2784) |
| Confirming the leader (R4) | The leader that has just won | A majority of the `voters` in its record, unchanged by the rewrite | When that majority has answered "saved" in its term | If this leader is lost too, the next winner starts R4 from its own record (not in the code yet — HIL-2784) |
| Granting a vote, 3 → 4 | The operator asks, the leader decides under R2 and R7 | 2 → 3 | On a node at its "saved"; for the cluster when 3 of the new 4 have saved | If the leader is lost, R4 completes or cancels the change; a repeat of the command with the same identifier (R8) reports on it, or carries it out if it was canceled (not in the code yet — HIL-2784) |
| Removing a vote, 4 → 3 | The operator asks, the leader decides under R2 and R7 | 3 → 2 | On a node at its "saved"; for the cluster when 2 of the new 3 have saved | If the leader is lost, R4 completes or cancels the change; a repeat of the command with the same identifier (R8) reports on it, or carries it out if it was canceled (not in the code yet — HIL-2784) |
| Restart of a master | The master itself, from its intact file | A majority of the `voters` in the last saved record, accepted or not | Before any server binds, once the state it has read is saved once more | The operator does nothing, and a record missed while it was down arrives by catch-up in the handshake. If the file is damaged or cannot be saved, the master refuses to start (not in the code yet — HIL-2783) |
| A save that fails | The master itself | Unchanged, and the other nodes go on only while they see a majority | At once: no vote, no "saved" and no orders, then the whole node stops with an error | The next start has one of the [three outcomes](#the-record-and-the-file) (not in the code yet — HIL-2783) |
| Master with an empty disk | The master itself, by creating a new file number and taking a neighbor's record (not in the code yet — HIL-2783) | Unchanged: the former pair stays in the list, and the new file does not count toward the threshold (not in the code yet — HIL-2783) | When it has saved the neighbor's record (not in the code yet — HIL-2783) | It has no vote until the operator returns it, as in the next row (not in the code yet — HIL-2792) |
| Returning that vote, 3 → 2 → 3 | The operator names the master in two commands, one after the other, and the leader decides each of them under R2 and R7 | 2 → 2 → 2, and between the commands it takes both remaining voters | For the cluster when both of the 2 have saved the removal, and then when 2 of the new 3 have saved the grant | As for removing and for granting a vote above (not in the code yet — HIL-2784) |
| Upgrade to this version | As in the first assembly, since no master has a file yet | As in the first assembly | As in the first assembly | As in the first assembly, waiting for the last master of the list (not in the code yet — HIL-2808) |

An upgrade does not mix versions in one cluster: nodes of different peer
protocol versions do not pass the handshake today (`PeerHandshakeDTO`).

## Scenarios

**(a) 3 → 4 → 3.** `A` leads `{A,B,C}`, and `D` is an admitted master without a
vote.

| Moment | Voter set | Majority threshold |
|---|---|---|
| Start, R2 holds | `{A,B,C}` | 2 (not in the code yet — HIL-2783) |
| `A` has saved "+D" and broadcasts it | `{A,B,C,D}` on `A`, `{A,B,C}` on the rest until each saves | 3 on `A`, 2 on the rest until each saves (not in the code yet — HIL-2784) |
| Three of the four have saved, `A` included | `{A,B,C,D}`, accepted | 3 (not in the code yet — HIL-2784) |
| `A` has saved "−D" and broadcasts it | `{A,B,C}` on `A`, `{A,B,C,D}` on the rest until each saves | 2 on `A`, 3 on the rest until each saves (not in the code yet — HIL-2784) |
| Two of `{A,B,C}` have saved, `A` included | `{A,B,C}`, accepted | 2 (not in the code yet — HIL-2784) |

A cluster stand runs the thresholds 2 → 3 → 2 and these scenarios on live
processes (not in the code yet — HIL-2804). After the stand's temporary fourth
master is cleaned up, its voter set is the original one again
(not in the code yet — HIL-2794).

**(b) The former leader is in a minority.** It sees no majority of its own
record's `voters` and stops (not in the code yet — HIL-2783). The record it
created and never got accepted is overwritten by the new leader's record
(not in the code yet — HIL-2784). When it returns, the later term a neighbor
names in the handshake deposes it; the handshake already carries that term
today.

**(c) The author is lost before acceptance.** There are two outcomes, the ones
in R4: the winner had the record and completes the change, or it did not and
the change is canceled (not in the code yet — HIL-2784).

**(d) The author is lost after acceptance.** Every possible winner holds the
accepted record or a newer one, because R3 put it on a majority of the new
voter set and R5 refuses a vote to an older one
(not in the code yet — HIL-2784). The operator reads the outcome by `changeId`
(not in the code yet — HIL-2784).

**(e) The command is repeated, or an answer is late.** By R8 the leader reports
on the change its record carries, carries out one that was canceled, and refuses
when the number has moved on (not in the code yet — HIL-2784). A late answer
that belongs to an earlier change is discarded (not in the code yet — HIL-2784).

**(f) Cold start of the whole cluster.** Each master reads its file and saves it
once more (not in the code yet — HIL-2783). Catch-up in the handshake brings the
masters to the newest record among them (not in the code yet — HIL-2783). The
election winner continues with R4 (not in the code yet — HIL-2784).

**(g) An old list comes back.** A machine that returns with its former
configuration gets the record from its neighbors and does not regain a removed
vote (not in the code yet — HIL-2783).

**(h) The price of the window.** `A` leads `{A,B,C}` and grants a vote to `D`.
`A` and `B` have saved the new record, then `A` and `D` are lost. `B` now needs
3 of 4 and sees 2 (not in the code yet — HIL-2783). `C` has usually received the
record from `B` by then, so it needs 3 and sees 2 as well
(not in the code yet — HIL-2784). If it has not, it still needs 2 of 3, but `B`
refuses it a vote, since the record of `C` is older, and hands it the new one
(not in the code yet — HIL-2784). The two remaining masters elect no leader
until `A` or `D` returns (not in the code yet — HIL-2784).

**(i) A majority has lost its files.** There is no leader: the new files have no
vote, and the threshold does not fall (not in the code yet — HIL-2783). The
operator's last resort is to stop **every** master, erase the file on **each**
of them, the ones without a vote included, and assemble the cluster anew from
the initial voter list (not in the code yet — HIL-2783). This is a separate
rebuild, not the ordinary return of one master. A file left on any of them keeps
the first assembly from starting or brings the old record back by catch-up
(not in the code yet — HIL-2783).

**(j) A save fails.** `A` has won an election in `{A,B,C}` and broadcasts its
record under R4. On `C` the file is written and renamed, but the fsync of the
directory fails. `C` does not answer, gives no more votes and stops with an
error (not in the code yet — HIL-2783). `A` gets no "saved" from it and needs
`B`; the two go on with 2 of 3 (not in the code yet — HIL-2784). When the
process is started again, it may read the new record or the one before it.
Either way it saves what it has read and only then takes part; if the disk fails
again, it refuses to start (not in the code yet — HIL-2783).

**(k) The file is damaged.** `C` finds its file at the start and cannot make
sense of it, so it refuses to start, and its pair keeps counting in the
threshold (not in the code yet — HIL-2783). If the operator repairs the disk and
the file is intact again, `C` goes on as after any restart
(not in the code yet — HIL-2783). If the file is lost for good, the operator
erases it, and `C` comes back as in (m) (not in the code yet — HIL-2783).

**(l) A restart with the file intact.** `C#40` stops and starts again. It is
still `C#40`, its pair is still in `voters`, and it remembers its term and its
vote, so it takes part in elections again and nobody has to do anything
(not in the code yet — HIL-2783).

**(m) A file is lost, and records arrive one after another.** `A` leads
`{A#71,B#12,C#40}` in term 1, removes the vote of `C` and loses its links before
anyone else has saved the record. `B` wins term 2 with its own vote and the vote
of `C#40`, and then the file of `C` is lost. The master comes back as `C#93` and
is linked to `A` first and to `B` after that.

| Record that reaches it | Its `voters` | What `C#93` may do |
|---|---|---|
| From `A`: `term` 1, `number` 2 | `{A#71,B#12}` | Save it; no vote, since its name is not there (not in the code yet — HIL-2783) |
| From `B`: `term` 2, `number` 1 | `{A#71,B#12,C#40}` | Save it, since it is newer; still no vote, since the pair there is another file (not in the code yet — HIL-2783) |

`C#40` has given its vote in term 2, and `C#93` cannot give a second one there,
in whatever order the records arrive (not in the code yet — HIL-2783).

**(n) The vote comes back.** When the file of `C` was lost in (m), `B` saw only
itself of the three pairs and stepped down (not in the code yet — HIL-2783). Now
`A` and `B` are linked again, and `A` takes the record of `B`, which is newer
(not in the code yet — HIL-2783). The two elect a leader in a later term, and it
confirms its record by R4 (not in the code yet — HIL-2784).

| Moment | Voter set | Majority threshold |
|---|---|---|
| `C` is back as `C#93` | `{A#71,B#12,C#40}` | 2, and only `A` and `B` can make it up (not in the code yet — HIL-2783) |
| The operator has removed the vote of `C`, and `A` and `B` have saved | `{A#71,B#12}`, accepted | 2, so both are needed (not in the code yet — HIL-2784) |
| The operator has granted a vote to `C`, and two of the three have saved | `{A#71,B#12,C#93}`, accepted | 2 (not in the code yet — HIL-2784) |

**(o) The voter set changes under a candidate.** `A` and `B` stand for election
in the same term of `{A,B,C}`, and `D` is an admitted master without a vote. `C`
votes for `A`, so `A` leads with 2 of 3. `A` confirms its record with `C`,
removes the vote of `C`, and grants one to `D` once `A` and `B` have saved the
removal. The voter set on the way to `B` is now `{A,B,D}`.

`B` still holds its own vote for itself in this term. If it were still a
candidate, `D`, which has not voted in this term, could vote for it. The votes
of `B` and `D` would then be 2 of `{A,B,D}`, and the term would have a second
leader, although `B` never won `{A,B,C}`. R5 prevents this at the first of the
two records: `B` gives up the attempt, and no vote for it counts toward any
later voter set (not in the code yet — HIL-2784).

## Why Two Leaders Cannot Direct Work

**Within one term there is one leader.** These rules hold it together:

- a vote is saved before it is given and stands until its term is over, so a
  pair gives one vote per term even across a restart
  (not in the code yet — HIL-2783);
- a lost file takes its pair with it: the new file has another number and cannot
  give the vote of the old one a second time (not in the code yet — HIL-2783);
- a candidate needs a majority of the one record it started with, and a newer
  record ends the attempt, so nobody is elected by a voter set that a leader of
  the same term has made (not in the code yet — HIL-2784);
- a candidate with an older record than the voter's gets no vote
  (not in the code yet — HIL-2784);
- a confirmed leader has at most one change that is not accepted yet, by R2 and
  R4, so one term never holds two different changes made from the same voter set
  (not in the code yet — HIL-2784).

Two candidates of one term can still hold different records. When their voter
sets are equal or one vote apart, any two majorities of them share a pair, and
that pair has one vote to give (not in the code yet — HIL-2784). When they are
further apart, the later set was made only after a majority had saved a record
in between, by R2. Every majority of the candidate that is behind then includes
a pair that holds this record or a newer one, and that pair refuses the vote
(not in the code yet — HIL-2784). A pair that had voted in this term before
saving that record does not count toward its majority, by R3
(not in the code yet — HIL-2784). This is an outline; the full argument is the
paper's, see [Basis](#basis).

**Across terms today's rule applies unchanged.** A host takes orders only from
the recognized leader in its `authorityTerm`; see
[Addressed Placement And Stop](transport.md#addressed-placement-and-stop). The
protection stands on that check at the host, not on the former leader noticing
its loss in time. A former leader that no longer sees a majority of the voter
set steps down. A host that loses its leader stops the work placed on it by the
[Timer Ladder](transport.md#timer-ladder), unless authority is re-established
in time.

This has a limit. When only some of the links are cut, a former leader can go on
seeing a majority without a link to its successor, and nothing on this page
says that it notices the successor at once. That case, a partial cut between
leaders of different terms, is a separate check in HIL-2784.

A change of the voter set does not weaken today's rule. A former leader counts
by its own record, and that record is equal to, or one vote away from, the voter
set that elected its immediate successor (not in the code yet — HIL-2784).

**The cluster can go on.** Take the newest record held by any live master. The
condition has three parts: delivery is stable; a majority of the exact pairs in
that record's `voters` is alive and linked to one another; and these masters are
linked to one that holds the record. Catch-up then brings the record to them, an
election can succeed, and the winner carries out R4
(not in the code yet — HIL-2784). Without a link to such a master there is no
such promise: a live holder that is cut off can hand the record to nobody
(not in the code yet — HIL-2784).

## Basis

The protocol follows MongoRaftReconfig: William Schultz, Siyuan Zhou, Ian
Dardik, Stavros Tripakis, "Design and Analysis of a Logless Dynamic
Reconfiguration Protocol", OPODIS 2021,
[arXiv:2102.11960](https://arxiv.org/abs/2102.11960). The right column points at
the rules above, and their markers apply.

| In the paper | On this page |
|---|---|
| Configuration: members, version, term | The record: `voters`, `number`, `term`; a member is a pair, a master with its file |
| Configurations ordered by term, then version | The same order of records |
| Config Quorum Check and Term Quorum Check | R2 |
| Overlap of the old and the new quorums | One vote at a time |
| A configuration spreads from any node | R6 |
| A vote only for a configuration that is not older | R5 |
| The winner rewrites the configuration's term | R4 |
| The condition on the operation log | Nothing to check: the cluster has no such log |

The authors checked their protocol with a manual proof, a TLA+ specification
and TLC model checking on finite instances. Those checks cover the paper's
protocol, not this adaptation of it.

**What this adaptation assumes on top of the paper:**

- a disk keeps what a successful fsync has reported;
- a `fileId` stands for one file with one history: nobody puts back an older
  copy of the file, and nobody copies it to another machine;
- a lost file is a member that never answers again, and the new file is a new
  member, which is what the pair in `voters` says;
- the first assembly gives every initial master the same record before the first
  election.

The lineage is the single-server membership change of Diego Ongaro's
dissertation (chapter 4) with the correction posted to the raft-dev list on
2015-07-10. `hashicorp/raft` also applies a new configuration "as soon as it is
appended to the log", without waiting for the commit, which is the counterpart
of R1.

**The proof rests on a member that does not forget its term, its vote and its
record.** This is the reason for the vote on disk, for the stop after a failed
save and for the new number of a new file. Do not relax any of the three.

**A small model of these rules was searched state by state within small bounds.**
It is a finite search, not a proof. In every state it checks three things: one
term is won once, two different voter sets never share a `term` and a `number`,
and a winner's record is not older than a record that a majority had saved in an
earlier term. It has two forms: one exactly as this page says, and a wider one
that includes the first and also allows two pairs for one name and a vote for a
candidate whose record does not name the voter.

With R1 to R6 as written here, and one lost file at any moment, nothing was
violated. The columns name the masters, how many of them vote at the start, the
terms and the voter set numbers, and every row holds for the first form:

| Masters | Voters at the start | Terms | Numbers | Searched |
|---|---|---|---|---|
| 3 | 2 or 3 | 3 | 3 | All states, and with two lost files as well |
| 4 | 3 | 3 | 3 | All states |
| 4 | 4 | 3 | 2 | All states |
| 4 | 4 | 2 | 3 | All states |
| 4 | 4, with a confirmed leader | 3 | 3 | All states |
| 5 | 5 | 2 | 2 | All states |
| 5 | 5, with a confirmed leader | 3 | 2 | Not all: every state within 15 steps of the start in the first form, 13 in the wider one |

When a candidate that receives a newer record is allowed to go on, the same model
finds two leaders in one term, with 4 masters, 3 voters and no lost file. That is
scenario (o).

The model does not cover the first assembly, a failed save, real delivery of
messages, what an operator does, or whether the cluster makes progress.

## Owner Decisions And Cost

Decided by the project owner on 2026-12-22:

1. **The master writes the file itself** (not in the code yet — HIL-2783). This
   is a named exception from
   [Heavy Work In The Master](../antipatterns/heavy-work-in-master.md#exceptions).
2. **The vote and the term are on disk** (not in the code yet — HIL-2783). The
   earlier decision to keep the term in memory only is withdrawn for both.
3. **A node lives by a record from its own "saved"**
   (not in the code yet — HIL-2783). A change is accepted by a majority of the
   new voter set (not in the code yet — HIL-2784).
4. **The first assembly waits for every master of the list**
   (not in the code yet — HIL-2783). A master that lost its disk has no vote
   until the operator gives it back (not in the code yet — HIL-2792).
5. **The upgrade to this version is a first assembly**
   (not in the code yet — HIL-2808).

Decided by the project owner on 2026-12-23:

6. **A failed save stops the whole node** (not in the code yet — HIL-2783).
7. **A start has three different outcomes**: an intact file restores everything,
   a damaged one refuses the start, and only a file that is really missing makes
   the master passive (not in the code yet — HIL-2783).
8. **A vote belongs to a master together with the number of its file.** The
   number is in the voter set and in the exchange between masters
   (not in the code yet — HIL-2783).
9. **After a lost file the vote returns by two ordinary commands** that name the
   master, one to remove the vote and one to grant it
   (not in the code yet — HIL-2792).
10. **A newer record ends a candidate's attempt**
    (not in the code yet — HIL-2784).

After a restart with the file intact the operator has nothing to do
(not in the code yet — HIL-2783).

The accepted cost:

- **A pause of the master on every write.** Measured on one disk of the test box
  over 200 writes: median 12 ms, maximum 37 ms. Another disk can be slower. One
  write was a file under a kilobyte with an fsync of the file, a rename and an
  fsync of the directory.
- **The window of a change.** Losing two masters inside it can leave the rest
  without a leader, as in scenario (h) (not in the code yet — HIL-2784).
- **Waiting for the last master.** The first start does not finish without it
  (not in the code yet — HIL-2783). Neither does the upgrade
  (not in the code yet — HIL-2808).
- **A file number for every voter.** Each record carries it, and masters
  exchange the numbers before a first assembly too
  (not in the code yet — HIL-2783).
- **Two votes out of three after one lost file.** The third returns only after
  the two commands of the operator, and until then the cluster needs both of the
  others (not in the code yet — HIL-2792).
- **A node with a broken disk leaves as a whole.** The work it hosts stops with
  it, although its process and its network are fine
  (not in the code yet — HIL-2783).

Rejected:

- writing the file through a worker process;
- switching to a new record only after it is accepted;
- a first assembly by a majority of empty masters;
- a "no-vote" mark on the name of a master that lost its disk. Every variant
  that was checked allowed a second vote in one term: setting the mark by the
  first record received, waiting for reports from a majority, and clearing it on
  the word of a leader.

## Not Decided Here

- **Election timing** did not change: the timeouts and the leader's one-way
  heartbeat stay as described in
  [Consensus coordinator](daemon-lifecycle.md#consensus-coordinator-hil-339).
- **The file's name** belongs to HIL-2783, and so does the way a node stops
  itself after a failed save.
- **The names of frames and of fields on the wire** belong to HIL-2783 and
  HIL-2784.
- **The syntax of the operator's commands** belongs to HIL-2792 and HIL-2793.
- **General disk diagnostics and changes to logging** are outside this page.
