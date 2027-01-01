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

Each master keeps its latest saved voter record, current term and vote in its
own file. `CLUSTER_MASTER_SET` supplies the names for first assembly. The
[consensus coordinator](daemon-lifecycle.md#consensus-coordinator-hil-339)
counts live pairs from the saved record for elections and work. A new leader
has a majority confirm its record in its own term, and only a leader confirmed
in this way changes the voter set. An operator gives a vote by
`cluster:vote:grant` and removes one by `cluster:vote:revoke`; see
[System commands](../cli/commands.md#system-commands).

The words used here and in
[Live cluster maintenance](daemon-lifecycle.md#live-cluster-maintenance): the
**initial voter list** is the list of masters in the configuration, today
`CLUSTER_MASTER_SET`; the **voter set** is the list of those whose votes count;
the **majority threshold** is more than half of the voter set; and **accepted**
is defined in [R3](#r3-when-a-change-is-accepted).

The frame:

- One leader directs the cluster, and it works only while it sees a majority.
  This is today's rule, and it stays.
- The voter set changes by exactly one vote at a time.
- Admitting a node grants it no vote.

**Why one vote at a time is not enough by itself.** The majorities of two
voter sets that differ by one vote always share a master. Two different changes
made from the same set can still miss each other. From `{A,B,C,D}` the change
"+E" can be saved by `{A,B,E}` and the change "+F" by `{C,D,F}`. Each is a
majority of its own set of five, and the two share nobody. Rules R2 and R4
exist to keep two such changes from both standing.

## The Record And The File

A voter set is stored as one record with four fields.

| Part | Meaning |
|---|---|
| `term` | The term of the leader that wrote the record, or 0 in the record of the first assembly |
| `number` | The number of this voter set, one higher after each change |
| `voters` | The full list of voters, never a difference from the previous list |
| `changeId` | The change identifier, null for the first voter set |

The record has this shape both on disk and when exchanged over the
[peer transport](transport.md#four-delivery-classes).

**A voter is a master together with its file.** `voters` names each voter as the
pair `(nodeId, fileId)`: the name of the master and the number of its file, with
at most one pair for one name. The examples
write such a pair as `C#40`. Where the number does not matter, a letter alone
stands for a master with the file it has always had.

A master whose own pair is not in a record's `voters` has no vote under that
record, even when the record holds another pair with its name. It can still
save records. This also applies after an operator removes a vote.

**Order.** Compare records by author `term` first and then by `number`.
The record with the greater version is newer.

**Beside the record.** The same file also holds the master's local state.

- the master's own `fileId`;
- its current term, which is never below the `term` of the record and can be
  above it, because an election comes before the first record of its term;
- the vote it gave in that term, as the pair of the candidate, or the fact that
  it gave none.

Masters exchange the record and keep their local file identities and votes.
A higher term observed from a neighbor raises the term floor: one in its
handshake, in its heartbeat, in a newer voter record, in a vote request the
master grants, in the leadership claim of its membership, or in its answer to a
poll, a vote request or a record request. With a saved positive current term or
a positive author term to adopt, the master saves the higher term before using
it. During first assembly the floor stays in memory until the first vote or the
first saved record with an author term above 0. See [Empty Disk And First
Assembly](#empty-disk-and-first-assembly).

**The file number.** `fileId` is unique and never used again. A master creates
it once, when it starts without a file, and saves it with its first record.
The number survives each rewrite and each restart that finds the file intact.
Masters exchange it in the handshake. The
[process start number](transport.md#the-node-session) changes on restart, and
the filesystem's inode number can change on each rename.

**The file.**

- Each master keeps `voter-set.state.json` beside `DAEMON_LOG_FILE`, using
  `voter-set.state.json.tmp` to prepare a replacement.
- Neither shared store can hold this state.
  [Runtime state](../runtime/rt-context.md#rtcontext-vs-dbcontext) is lost on
  restart, and MySQL is kept out of coordination between masters. A runtime
  collection also has [one owner](truth-source.md#core-rule) that writes it for
  all, while every master has a vote of its own.
- The master process writes the file synchronously under its
  [named exception](../antipatterns/heavy-work-in-master.md#exceptions).
- **"Saved" means on disk.** Write and flush the temporary file, fsync and
  close it, rename it over the final name, then fsync and close the directory.
  The master can report its new saved state, give the vote or act in the
  new term once publication succeeds. The store uses `FsPath::publishDurably()`
  and keeps a single record.

**A failed save stops the node.** A failure to publish a record, a term or a
vote immediately closes participation. The coordinator withdraws its vote,
quorum and leadership eligibility, discards collected replies, and prevents
further voting, saved-state publication and orders under its old authority.
It then requests ordinary cleanup with an error exit. The exit decision
precedes diagnostics, so it survives a failure to write the log. The other
masters still require a majority of their saved set.

A stop with an error does not keep the process down either. In Docker the
[container watchdog](daemon-lifecycle.md#container-watchdog-and-crash-recovery-hil-450)
starts the daemon again whenever it dies. The new process then has one of the
three outcomes below.

**Three outcomes of a start.** The master looks at its file before any server
binds:

| The file | What the master does |
|---|---|
| Is there and intact | Restores all of it: its own `fileId`, the current term, the vote and the last saved record, even when that record has not been accepted yet. The operator does nothing |
| Is there, but cannot be read, is damaged or makes no sense | Refuses to start. It never treats such a file as a missing one |
| Is really not there | Starts as a passive master; see [Empty Disk And First Assembly](#empty-disk-and-first-assembly) |

After reading an intact file, the master publishes the restored state with
the same `fileId` using the same durable write. A prior process may have
stopped after the rename and before directory synchronization succeeded.
Rewriting confirms the recovered state before participation.

## Rules

### R1. A master lives by its last saved record

A master applies a record as soon as it saves it. Elections and work both
require a majority of that record's full `voters`. A pair whose file is lost
stays in the list and keeps the threshold where it was.

Only exact live pairs from that record's `voters` count toward the visible
majority. To add a grant to the election tally, the candidate checks the
reply's source against those pairs and counts each voter once. A closing
writer immediately loses its contribution to the tally. The candidate
checks the current campaign's grants again after publication can close a
session. When reconciliation saves a new term and record together, both
the leadership and quorum observers read the new count and threshold.
R5 binds each reply to the attempt and the record it was asked with, and R2
and R3 say which "saved" answers count.

### R2. Who may create a change, and when

Only the leader creates a change, and only when all of these hold:

- the leader's record carries the leader's own current term;
- a majority of that record's `voters`, counted as in R3, has answered "saved"
  to the leader in this term;
- no other change is in flight.

The new record keeps the same `term`, takes `number + 1` and the identifier of
this change, and its `voters` differ from the previous list by exactly one pair,
added or removed.

### R3. When a change is accepted

A change is accepted when the leader that wrote the record has collected "saved"
for exactly this record from a majority of the **new** voter set, while its term
has not changed. Its own successful save counts when its pair is in that set,
and so does each direct answer to its own broadcast.

Do not count an answer for another record, an answer from another term, or the
answer of a master that has moved to a later term.

**A file that `voters` does not name is counted nowhere.** Its master saves
records like every other one, but its "saved" does not count toward R2 or R3,
and under R7 it is not a voter that is online, even when `voters` holds an
earlier pair with the same name. The earlier file may have given a vote for a
successor that the new file knows nothing about, and a "saved" from the new one
could then confirm a change for the former leader. Leaving it out does not lower
the threshold.

### R4. A new leader confirms its record first

Every election winner saves its record under the term it has won, keeping
`number`, `voters`, `changeId` and its vote. It publishes that record through
the membership topic before asserting leadership, and then broadcasts it as in
R6. It takes no change until R2 holds.

The record of the first assembly leaves author term 0 in this way. Masters on
open sessions can save the published record by catch-up, including those still
waiting for the initial barrier.

This settles a change the former leader left unfinished. If the winner had
saved that record, the change is carried through. If it had not, the change is
canceled: the winner's rewritten record is newer and overwrites the unfinished
one.

### R5. Votes

- Save the new term and the vote before answering with the vote.
- A candidate's vote for itself is a vote too: save it before sending the vote
  requests.
- Give one vote per term. Keep it through lost quorum, role changes and
  restarts. A candidate that loses its majority discards the replies it
  collected and retains its saved vote.
- A master can poll and campaign only when ready, with a live quorum and its own
  exact pair in the saved record. A new file has a new pair.
- Grant a vote only when the candidate's record is not older than the voter's
  own and names both exact pairs, the candidate's and the voter's.
- A master whose record has fallen behind can still grant its vote to a
  candidate with a newer one, even when its own record does not name it: the
  candidate's record decides.
- A candidate needs a majority of the one record it started the attempt with.

**A poll comes before a campaign.** A master whose election timer has run out
first asks the voters of its record whether they would vote for it in the next
term. They answer by the rules for a vote. The poll raises no term, saves
nothing and resets no timer of a voter; the master that asks waits another
randomized timeout before it asks again. It campaigns only after a majority of
that record, itself included, has agreed.

**A live leader is not voted out.** A master refuses a poll and a vote request,
keeping its term, while it leads with a live majority or has heard its leader
within the shortest election timeout. The successor named by a leaving leader
skips the poll and is not refused for that reason.

A leadership claim with a higher term in a neighbor's membership raises the
term, as a handshake does.

**A newer record ends the attempt.** When a candidate saves a strictly newer
record during its campaign, it gives up and drops the collected replies,
including when its current term stays the same. In the same term it keeps its
saved vote. The next campaign starts in a higher term. A duplicate record alone
leaves the campaign in place. It makes no difference whether catch-up or a
leader's request brought the newer record, and it ends a poll too.

**A late answer is not counted.** A reply repeats what the candidate asked for,
the term and the version of the record the attempt started with, and it counts
only for the attempt that has all of these, as in scenario (o). The candidate's
pair needs no field of its own: the reply goes back over the connection that
brought the request, and a process keeps one file for its whole life.

A candidate also gives up on a higher term, an accepted leader heartbeat, a
lost majority or when no higher term remains. The same facts end a poll.

### R6. Delivery and catch-up

**Delivery.** The leader sends the record to the masters of both the old and
the new voter set, as a request that is owed
[an outcome](transport.md#the-outcome-a-sender-is-owed): `peer_voter_record`.
The master saves the record if it is newer than its own and it knows no later
term, and answers `peer_voter_record_status` with what it has on disk. Until the
majority required by R3, or by R4 for the leader's own confirmation, has saved
the record, the leader sends it again to each master that has not answered
"saved". It sends on a heartbeat and, for one record, keeps at most one such
request to a master open. A request for an earlier record, or the one that asks a
candidate for its state under R7, can be open beside it.
A master that already has exactly this record on disk, brought by catch-up,
answers "saved" in the same term without writing it a second time. That answer
to the author is what counts, not the catch-up before it.
`VoterRecordConfirmation` holds the count: one for each record a leader writes,
in the memory of its process.

**Catch-up.** A master advertises its saved positive record, including one
that has yet to be accepted, in the handshake and in its membership topic.
This applies to a master without a vote as well. Reconciliation reads both
observations from usable direct sessions and saves the newest record by author
`term` and then `number`. Older records and identical repeats leave the
record alone. Different contents at the same eligible version block local
participation and leave the saved record in place. The master keeps its own
`fileId` and raises its current term independently of the record number.
A vote survives a catch-up save in the same term. A higher term starts
without a vote.

After a catch-up save the receiver publishes its own saved state in the
membership topic. A record with author term 0 travels only as pair evidence
for first assembly. Each master writes its own initial record after comparing
the names and file numbers.

Each master that saves a change passes it on in this way, over its standing
links and including masters without a vote. A candidate with an older record
gets the newer one by the same path: a master that refuses it has published its
record in the membership topic when it saved it, and the session delivers it.
The refusal itself carries no record. R6 Delivery covers acknowledgements and
retries. Catch-up never counts toward R2 or R3.

### R7. When a change is refused

Refuse the command, leaving the voter set as it was, in each of these cases:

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

**What a candidate has to prove.** Before the leader writes the new record, it
sends its current one to the candidate by the request of R6 and judges the
answer.

- The candidate is ready when it has saved exactly that record, in the leader's
  term and in the file it is linked with. It is not ready without a live link to
  the leader, without an answer, or with the file of another voter.
- "Every master" means each voter of the leader's record, also one that is
  offline now, and every live master the leader is linked to, with a vote or
  without.

So while any voter is offline, no vote can be granted to anybody. Remove the
vote of the missing master first.

**A repeated command is not refused for its own change.** When the leader's
record already carries the identifier of the command, only the first two cases
apply. In every other case the leader reports on that change by R8 instead of
refusing it, even when the master that got the vote is offline by now.

A pair is never replaced in one step: remove the old one first, then grant a
vote to the new one.

**A vote for a name the record already has is refused for one of three
reasons.** The leader compares the pair in its record with the live file of that
master, the one it is linked with now.

- `already_voter`: the live file is the one in the pair, or the name is the
  leader's own. The master has its vote.
- `voter_unavailable`: the leader sees no live file of that master. It has no
  working link, came back in another role, or reports a conflict of its voter
  record.
- `voter_file_replaced`: the live file is a different one. The vote belongs to
  the former file and has to be removed first.

The refusals `voter_file_replaced`, `candidate_not_linked` and `no_majority`
name the command that removes a vote, `cluster:vote:revoke`.

**The command names a master, and the leader finds the pair.** When removing a
vote, the leader takes the pair from its own record, so the vote can be removed
even when its file is lost. When granting one, it takes the pair that the ready
node has now, over the link to that node.

The operator sees which refusal it was, when granting a vote and when removing
one. `acting_leader` and `last_vote` also say what has to be done first. Two of
the refusals leave nothing to do, and the terminal command reports them as a
success with the accepted voter set. `already_voter` answers a grant. `not_voter`
answers a removal: the record holds no pair with that name, and the command
prints `has no vote, nothing was removed`. It does not tell a misspelled name
from a master whose vote is already gone, so compare the name with the voters
in the line.

### R8. Recognizing a repeated command

A command that grants or removes a vote names the master and carries the number
of the voter set it starts from and its own change identifier. The record keeps
the `changeId` of the change that created it. A repeat is recognized by this
identifier alone: the leader does not compare the name of the master or the kind
of the change.

Only the last record is kept, and a change is canceled by a new leader that
never had it, so no leader can tell a repeat of a canceled command from a first
delivery. Answer both by the same table: a leader that has met R2 in its term
compares the identifier first and the number second. For a command with the
identifier X:

| What the leader finds | Answer |
|---|---|
| Its record carries X, or the candidate of X is still being asked for its state | Report on that change, as in flight or accepted, and start nothing |
| Its record does not carry X, and the number in the command is the current one | The change was canceled or never started; which of the two cannot be told and does not matter. Carry it out under the same X, unless another case of R7 refuses it |
| Its record does not carry X, and the number is a different one | Refuse under R7, and name the current voter set and its number |

A change is applied at most once, because after any accepted change the number
is a different one.

Read the outcome from the current leader, once it has a majority and has met R2.
Reading it without sending the command gives the same three answers, and here
"canceled or never started" is an answer of its own. There is a fourth answer.
While the record of another change is written and not accepted yet, no voter set
can be named as the current one, and the reading is refused as
`change_in_flight`. While the candidate of another change is only being asked,
the accepted record still stands, and the reading is answered by it. Reading
never starts or repeats a change; only sending the command again does.

**Reading without a number.** A command that has not chosen its number yet reads
with its identifier alone. Nothing is compared with the current number then, and
the answer names the voter set whose number the command takes.

**A leadership that ends first.** A leader that loses its leadership before it
has written the record of the change refuses the command as `not_leader`. Once
the record is written the answer is `unknown`, because the next leader completes
or cancels the change by R4. Neither answer names a voter set.

**In the code.** `VoterSetControl` carries out these rules. A master has it as
`ClusterContext::voterSetControl()`, which is null on a worker node. Its
`grant()`, `revoke()` and `read()` are the only way in. `ClusterLeaderCommands`
calls each of them for its [vote command of the command
port](command-server.md#vote-at-the-command-port).

`cluster:vote:grant` and `cluster:vote:revoke` follow one course, which
`AbstractClusterVoteCommand` holds. The command makes an identifier, reads
without a number, and sends its request once, with the number it has read. When
the answer is lost or leaves the end open, it reads the change by the same
identifier and number. After an unknown outcome, `vote not granted` and
`vote not removed` it prints both as `--change=<number>-<identifier>`, and a run
with that option sends the same command again. A refusal that ends the run prints
no such line: neither the refusal of a new command, nor that of a repeat once the
readings confirm that its change was not started. A removal prints none either
when its answer was lost, its change was not started and the accepted voter set
does not hold the name: that is `has no vote, nothing was removed`.

The leader writes three INFO lines about a change:

- `Voter set: change '<changeId>' started: set <number> gives a vote to node '<nodeId>' (quorum <n>)`,
  or `takes the vote from node` for a removal;
- `Voter set: change '<changeId>' accepted: set <number> (quorum <n>)`;
- `Voter set: change '<changeId>' interrupted: set <number> (quorum <n>) is left to the next leader`.

## Empty Disk And First Assembly

**A master without a file is passive.** It does not vote, does not become a
candidate and does not answer "saved".

**First assembly.** An initial voter list becomes the first voter set in five
steps.

1. Wait for direct observations from every other master on the initial voter
   list. A new assembly requires empty stores. An interrupted assembly can
   continue with matching untouched records number 1, saved at current term
   0 without a vote.
2. Each empty master mints its own file number before the handshake. A master
   with an intact file keeps the number it recovered.
3. Compare the configured names and live pairs with the initial pairs already
   advertised. A discrepancy in names or pairs blocks participation with a
   diagnostic naming the masters involved. Missing direct observations leave
   the master waiting.
4. Each empty master writes the same record with author term 0, number 1,
   the initial pairs and null `changeId`, alongside its own file number,
   current term 0 and no vote. A higher `knownTerm`, including one remembered
   by a slave, stays in memory until a first vote or a positive author record
   is saved. The first campaign starts above that observed floor.
5. The first campaign requires evidence that every initial master saved the
   matching record. A master still waiting for that evidence answers a poll
   once its own first record is saved, unless it has seen a failed save or a
   conflict. Only a ready master answers a vote request. The first saved
   positive current term publishes active voting on open sessions before their
   election traffic. The initial pairs still serve as evidence until the first
   winner publishes its positive author record. A master that learns elections
   have already begun can participate with its own saved record, subject to the
   live-pair and quorum checks. An empty master in that case waits for a record
   with positive author term. A master that restores a positive current term
   can resume ordinary consensus with its own saved record even when the
   record's author term is still 0.

After first assembly the saved pairs decide who votes.

**A master with an empty disk in an assembled cluster.** It creates a new file
number, takes the record from its neighbors and saves it with that number; from
then on it hands records on like every other master. No earlier record gives a vote to the new
file: with `{A#71,B#12,C#40}` in the record, the master `C#93` is not counted as
`C#40`. It is in the same position as a master
that has just been admitted.

The operator returns the vote with two ordinary commands, both naming `C`. The
first, `cluster:vote:revoke`, removes the vote of `C#40`. The second,
`cluster:vote:grant`, is given once that change is accepted, and grants a vote to
`C#93`. Neither command names a file number, because the leader finds the pair
(R7). If the former vote has been removed already, only the grant is left to do.

**Slaves.** A slave has no local voter file or vote. Its diagnostic view has
the positive record and threshold of its current directly linked leader while
that source is usable. When the source is lost, the view has no voter record
or threshold.

**Known limits.**

- An isolated group with all the machines of the original initial voter list,
  each with an erased disk, cannot be told from a first installation, and it
  assembles as a separate cluster. Nothing on
  this page makes it safe to join two clusters that were assembled separately.
- When a majority of the voters is lost for good, nothing lowers the threshold
  and nothing assembles the cluster anew by itself.

**Test stands.** A fresh scenario or browser run clears the voter files before
startup and assembles from empty stores. So does the cleanup of a stand's
temporary master. Other restarts within a run use the saved files. See
[Cluster Harness](../testing/cluster-harness.md).

## Steps

A record takes effect on a node once that node saves it. A change takes
effect for the cluster when R3 holds.

| Step | Who decides | Threshold for elections and work | Takes effect | Recovery |
|---|---|---|---|---|
| First assembly | All masters of the initial voter list together, once all are online and their lists and file numbers match | No election before every master has saved record number 1, then a majority of the list | On a node at its "saved"; for the cluster when the last master of the list has saved | Assembly waits for a missing master and goes on when it returns with record number 1 untouched, or without a file while nobody has saved record number 1 yet. If others have saved it, a master that comes back without a file has a new number, which does not match its pair there, and the assembly stops with an error. A fresh assembly requires every participating master to start with an empty store |
| Election | The masters that the candidate's record names by their exact pairs, each judging by that record under R5. They consent to a poll first and grant votes after it | A majority of the candidate's saved pairs, for the poll and for the votes | When the candidate collects that majority of votes in the current term and still has a live quorum. The winner saves and publishes its record in that term before asserting leadership | A master keeps its vote across a restart. Saving a newer record ends a poll and a campaign |
| Confirming the leader (R4) | The leader that has just won | A majority of the `voters` in its record, unchanged by the rewrite | When that majority has answered "saved" in its term | If this leader is lost too, the next winner starts R4 from its own record |
| Granting a vote, 3 → 4 | The leader, asked by a command, under R2 and R7 | 2 → 3 | On a node at its "saved"; for the cluster when 3 of the new 4 have saved | If the leader is lost, R4 completes or cancels the change; a repeat of the command with the same identifier (R8) reports on it, or carries it out if it was canceled |
| Removing a vote, 4 → 3 | The leader, asked by a command, under R2 and R7 | 3 → 2 | On a node at its "saved"; for the cluster when 2 of the new 3 have saved | If the leader is lost, R4 completes or cancels the change; a repeat of the command with the same identifier (R8) reports on it, or carries it out if it was canceled |
| Restart of a master | The master itself, from its intact file | A majority of the `voters` in the last saved record | The master durably republishes its restored state before bind | A newer positive record can arrive by catch-up from a direct peer. A damaged file or failed save refuses startup |
| A save that fails | The master itself | Unchanged, and the other nodes go on only while they see a majority | At once: no vote, no "saved" and no orders, then the whole node stops with an error | The next start has one of the [three outcomes](#the-record-and-the-file) |
| Master with an empty disk | The master itself, by creating a new file number and taking a neighbor's record | Unchanged: the former pair stays in the list, and the new file does not count toward the threshold | When it has saved the neighbor's record | It has no vote until the operator returns it, as in the next row |
| Returning that vote, 3 → 2 → 3 | The leader, asked by two commands that name the same master one after the other, each under R2 and R7 | 2 → 2 → 2, and between the commands it takes both remaining voters | For the cluster when both of the 2 have saved the removal, and then when 2 of the new 3 have saved the grant | As for removing and for granting a vote above |
| Upgrade to this version | As in the first assembly, since no master has a file yet | As in the first assembly | As in the first assembly | As in the first assembly, waiting for the last master of the list (not in the code yet — HIL-2808) |

An upgrade does not mix versions in one cluster: nodes of different peer
protocol versions do not pass the handshake today (`PeerHandshakeDTO`).

## Scenarios

**(a) 3 → 4 → 3.** `A` leads `{A,B,C}`, and `D` is an admitted master without a
vote.

| Moment | Voter set | Majority threshold |
|---|---|---|
| Start, R2 holds | `{A,B,C}` | 2 |
| `A` has saved "+D" and broadcasts it | `{A,B,C,D}` on `A`, `{A,B,C}` on the rest until each saves | 3 on `A`, 2 on the rest until each saves |
| Three of the four have saved, `A` included | `{A,B,C,D}`, accepted | 3 |
| `A` has saved "−D" and broadcasts it | `{A,B,C}` on `A`, `{A,B,C,D}` on the rest until each saves | 2 on `A`, 3 on the rest until each saves |
| Two of `{A,B,C}` have saved, `A` included | `{A,B,C}`, accepted | 2 |

A cluster stand runs the thresholds 2 → 3 → 2 and these scenarios on live
processes (not in the code yet — HIL-2804). The cleanup of the stand's temporary
fourth master assembles the voter set anew from the original list: the same
masters under record number 1, with new file numbers.

**(b) The former leader is in a minority.** It steps down when it loses the
live majority of its saved set. When it reconnects, a higher term in the
handshake raises its term floor. The new leader's rewritten record replaces
an unfinished change.

**(c) The author is lost before acceptance.** There are two outcomes, the ones
in R4: the winner had the record and completes the change, or it did not and
the change is canceled.

**(d) The author is lost after acceptance.** Every possible winner holds the
accepted record or a newer one, because R3 put it on a majority of the new
voter set and R5 refuses a vote to an older one. The next leader tells the
outcome by `changeId` once it has met R2.

**(e) The command is repeated, or an answer is late.** By R8 the leader reports
on the change its record carries, carries out one that was canceled, and refuses
when the number has moved on. A late answer that belongs to an earlier change is
discarded.

**(f) Cold start of the whole cluster.** Each master reads and republishes its
intact file before binding. Catch-up brings the newest positive record to
masters with usable direct sessions to its holders. The leader elected after
the start confirms its record by R4, like any other leader.

**(g) An old list comes back.** A returning master uses its saved record and
catches up from direct neighbors. A name in the initial list confers no vote
when its exact pair is absent from the saved record. This check also applies
after an operator removes a vote.

**(h) The price of the window.** `A` leads `{A,B,C}` and grants a vote to `D`.
`A` and `B` have saved the new record, then `A` and `D` are lost. `B` now needs
3 of 4 and sees 2. `C` has usually received the
record from `B` by then, so it needs 3 and sees 2 as well. If it has not, it
still needs 2 of 3, but `B` refuses it a vote, since the record of `C` is older,
and the membership topic of `B` brings it the new one. The two remaining masters
elect no leader until `A` or `D` returns.

**(i) A majority has lost its files.** There is no leader: the new files have no
vote, and the threshold does not fall. The
operator's last resort is to stop **every** master, erase the file on **each**
of them, the ones without a vote included, and assemble the cluster anew from
the initial voter list. This is a separate
rebuild, not the ordinary return of one master. A file left on any of them keeps
the first assembly from starting or brings the old record back by catch-up.

**(j) A save fails.** `A` wins the first election in `{A,B,C}` and publishes
its positive record under R4. On `C` the write reaches the rename and then
fails to sync the directory. `C` loses participation and exits with an error.
`A` and `B` can work while they have a live majority of two, and the "saved" of
`B` is enough to confirm the record of `A`. On restart `C` may read the new
record or the preceding record. It saves the recovered state before taking
part. A failed rewrite refuses startup.

**(k) The file is damaged.** `C` finds its file at the start and cannot make
sense of it, so it refuses to start. Its pair stays in the voter set used to
calculate the threshold. If the disk is repaired and the file is intact
again, `C` goes on as after any restart. If the file is lost for good,
`C` comes back with a new pair as in (m).

**(l) A restart with the file intact.** `C#40` stops and starts again. It is
still `C#40`, its pair is still in `voters`, and it remembers its term and its
vote, so it takes part in elections again and nobody has to do anything.

**(m) A file is lost, and records arrive one after another.** `A` leads
`{A#71,B#12,C#40}` in term 1 and has met R2. It removes the vote of `C` and
loses its links before anyone else has saved the record. `B` wins term 2 with
its own vote and the vote of `C#40`, and then the file of `C` is lost. The
master comes back as `C#93` and is linked to `A` first and to `B` after that.

| Record that reaches it | Its `voters` | What `C#93` may do |
|---|---|---|
| From `A`: `term` 1, `number` 2 | `{A#71,B#12}` | Save it; no vote, since its name is not there |
| From `B`: `term` 2, `number` 1 | `{A#71,B#12,C#40}` | Save it, since it is newer; still no vote, since the pair there is another file |

`C#40` has given its vote in term 2, and `C#93` cannot give a second one there,
in whatever order the records arrive.

**(n) The vote comes back.** When the file of `C` was lost in (m), `B` saw only
itself of the three pairs and stepped down. Now `A` and `B` are linked again,
and `A` takes the record of `B`, which is newer. The two elect a leader in a
later term, and it confirms its record by R4.

| Moment | Voter set | Majority threshold |
|---|---|---|
| `C` is back as `C#93` | `{A#71,B#12,C#40}` | 2, and only `A` and `B` can make it up |
| The vote of `C` has been removed, and `A` and `B` have saved | `{A#71,B#12}`, accepted | 2, so both are needed |
| A vote has been granted to `C`, and two of the three have saved | `{A#71,B#12,C#93}`, accepted | 2 |

**(o) The voter set changes under a candidate.** `A` and `B` stand for election
in the same term of `{A,B,C}`, and `D` is an admitted master without a vote. `C`
votes for `A`, so `A` leads with 2 of 3. `A` confirms its record with `C`,
removes the vote of `C`, and grants one to `D` once `A` and `B` have saved the
removal. The voter set on the way to `B` is now `{A,B,D}`.

`B` still holds its own vote for itself in this term. If it were still a
candidate, `D`, which has not voted in this term, could vote for it. The votes
of `B` and `D` would then be 2 of `{A,B,D}`, and the term would have a second
leader, although `B` never won `{A,B,C}`. R5 prevents this: `B` gives up the
attempt at the first record of `A` that it saves, and no vote for it counts
toward any later voter set.

## Why Two Leaders Cannot Direct Work

**Within one term there is one leader.** These rules hold it together:

- a vote is saved before it is given and stands until its term is over, so a
  pair gives one vote per term even across a restart;
- a lost file takes its pair with it: the new file has another number and cannot
  give the vote of the old one a second time;
- a candidate needs a majority of the one record it started with, and a newer
  record ends the attempt, so nobody is elected by a voter set that a leader of
  the same term has made;
- a candidate with an older record than the voter's gets no vote;
- a confirmed leader has at most one change that is not accepted yet, by R2 and
  R4, so one term never holds two different changes made from the same voter set.

Two candidates of one term can still hold different records. When their voter
sets are equal or one vote apart, any two majorities of them share a pair, and
that pair has one vote to give. When they are further apart, the later set was
made only after a majority had saved a record in between, by R2. Every majority
of the candidate that is behind then includes a pair that holds this record or
a newer one, and that pair refuses the vote. A pair that had voted in this term
before saving that record does not count toward its majority, by R3. This is an
outline; the full argument is the paper's, see [Basis](#basis).

**Across terms today's rule applies unchanged.** A host takes orders only from
the recognized leader in its `authorityTerm`; see
[Addressed Placement And Stop](transport.md#addressed-placement-and-stop). The
protection stands on that check at the host, not on the former leader noticing
its loss in time. A former leader that no longer sees a majority of the voter
set steps down. A host that loses its leader stops the work placed on it by the
[Timer Ladder](transport.md#timer-ladder), unless authority is re-established
in time.

**When only some of the links are cut**, two rules of R5 apply. A master that
has lost its link to a working leader gets no majority for its poll while the
other voters hear that leader, so it raises nobody's term. If another master
does win, the former leader can go on seeing a majority without a link to its
successor. It learns of the successor from a neighbor they share: each master
publishes its current term in its leadership claim, and a claim of a higher
term makes the former leader step down. Until that claim arrives both lead,
each in its own term, and the check at the host decides whose orders count.

A change of the voter set does not weaken today's rule. A former leader counts
by its own record, and that record is equal to, or one vote away from, the voter
set that elected its immediate successor.

**The cluster can go on.** Take the newest positive record held by a live
master. With stable delivery and usable links to its holders, catch-up brings
the record to the other masters. An election needs a live majority of its
exact pairs. A holder that is cut off cannot supply its record. The full
progress argument across voter set changes also relies on R4 confirmation
and R5 voting by the candidate's record.

## Basis

The protocol follows MongoRaftReconfig: William Schultz, Siyuan Zhou, Ian
Dardik, Stavros Tripakis, "Design and Analysis of a Logless Dynamic
Reconfiguration Protocol", OPODIS 2021,
[arXiv:2102.11960](https://arxiv.org/abs/2102.11960). The right column points at
the rules above.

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
messages, what an operator does, or whether the cluster makes progress. It has
no poll and no refusal for the sake of a live leader: both only withhold votes.

## Owner Decisions And Cost

Decided by the project owner on 2026-12-22:

1. **The master writes the file itself**. This
   is a named exception from
   [Heavy Work In The Master](../antipatterns/heavy-work-in-master.md#exceptions).
2. **The vote and the term are on disk**. The
   earlier decision to keep the term in memory only is withdrawn for both.
3. **A node lives by a record from its own "saved".** A change is accepted by
   a majority of the new voter set.
4. **The first assembly waits for every master of the list.** A master that
   lost its disk starts with a new pair and no vote. Restoring its vote
   requires an operator to remove the former one and to grant a new one.
5. **The upgrade to this version is a first assembly**
   (not in the code yet — HIL-2808).

Decided by the project owner on 2026-12-23:

6. **A failed save stops the whole node**.
7. **A start has three different outcomes**: an intact file restores everything,
   a damaged one refuses the start, and only a file that is really missing makes
   the master passive.
8. **A vote belongs to a master together with the number of its file.** The
   number is in the voter set and in the exchange between masters.
9. **After a lost file the vote returns by two ordinary commands** that name the
   master, one to remove the vote and one to grant it.
10. **A newer record ends a candidate's attempt**, whichever way the record
    came. R5 also says how a late answer is told apart.

After a restart with the file intact the operator has nothing to do.

The accepted cost:

- **A pause of the master on every write.** Measured on one disk of the test box
  over 200 writes: median 12 ms, maximum 37 ms. Another disk can be slower. One
  write was a file under a kilobyte with an fsync of the file, a rename and an
  fsync of the directory.
- **The window of a change.** Losing two masters inside it can leave the rest
  without a leader, as in scenario (h).
- **Waiting for the last master.** The first assembly waits for it. The
  upgrade has the same requirement (not in the code yet — HIL-2808).
- **A file number for every voter.** Each record carries it, and masters
  exchange the numbers before a first assembly too.
- **Two votes out of three after one lost file.** The third returns only after
  the two commands of the operator, and until then the cluster needs both of the
  others.
- **A node with a broken disk leaves as a whole.** The work it hosts stops with
  it, although its process and its network are fine.

Rejected:

- writing the file through a worker process;
- switching to a new record only after it is accepted;
- a first assembly by a majority of empty masters;
- a "no-vote" mark on the name of a master that lost its disk. Every variant
  that was checked allowed a second vote in one term: setting the mark by the
  first record received, waiting for reports from a majority, and clearing it on
  the word of a leader.

## Not Decided Here

- **Election timeouts** did not change: their bounds and the leader's one-way
  heartbeat stay as described in
  [Consensus coordinator](daemon-lifecycle.md#consensus-coordinator-hil-339).
  What R5 adds to them is the poll before a campaign and the refusal while a
  leader is heard.
- **General disk diagnostics and changes to logging** are outside this page.
