# Monopolistic Agent

A **monopolistic agent** runs in a dedicated worker process — one instance for the entire cluster.
It is never per-instance: a monopolistic agent started with an index is refused, because the node
raises one worker per monopolistic agent that finds none free and must not raise one per entity
(HIL-998, [../architecture/worker-lifecycle.md](../architecture/worker-lifecycle.md)).

## When to use

- Agent owns **shared mutable state** that must be consistent across workers
- Agent performs **declared long operations** (`longOperation()`) and needs its own worker so other agents can keep serving.
- Agent is the **truth source** for DB or RT collections
- Only one logical instance should ever exist (e.g. `ChatAgent`, `ChatContextAnalyzerAgent`)

## How to set up

The agent's daemon proxy declares it: `requiresMonopolisticProcess()` returns `true`. The node
seats the agent in a monopolistic worker of its own and raises one when none is free
([../architecture/worker-lifecycle.md](../architecture/worker-lifecycle.md)); nothing is sized by
hand for it.

```php
final class MyAgentDaemon extends AbstractAgentDaemon
{
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
```

## Truth source pattern

A monopolistic agent is usually the **owner** of a DB or RT collection — the one
writer whose copy the collection is, with every other agent reading it or asking
the owner for a change by signal. For DB, each application-owned row has one
changing writer after creation: its row owner or an owner of a non-overlapping
set. A creator's `Add` alone is compatible; splitting `Update` and `Remove`
between writers is not. Non-overlapping owners need no full-table owner beside
them. RT keeps its one-full-owner rule and declared co-owner/receipt rules.
A collection the database writes by triggers has no application writer and no
agent claims it. How ownership is declared, and why a claim is also the
owner's reader interest, is [truth-source.md](../architecture/truth-source.md);
the trigger-written case is its
[A Collection Written Outside The Application](../architecture/truth-source.md#a-collection-written-outside-the-application).

## Regular agent

Regular agents run in regular workers, multiple instances can exist.
They handle per-connection or per-page logic.
They must not write to collections owned by a monopolistic truth source.

## Timing in a Dedicated Worker

A tick or signal handler must finish in under 0.1 seconds unless its long work
runs inside `$this->longOperation($what, $seconds, $work)`. Any agent may use
it. Name the step in `$what` and give that step a duration in seconds, including
its margin. The framework applies no multiplier. The declaration marks the
whole worker busy. In a regular worker every other agent waits for the step to
return, so give long work to a monopolistic agent. While the declaration is
open, the host refuses a [planned move](../architecture/daemon-lifecycle.md#what-the-cluster-can-prove-today)
of any agent on that worker.

The first fresh frame the master receives from the worker clears the
declaration. It cannot be extended. If a declared step finishes without writing
or buffering any outgoing bytes to the master and no pending write turns remain
at the end of a connected, non-exiting worker loop iteration, `WorkerManager`
emits and writes `worker_pong` itself so the declaration clears right away.
After 60 seconds of silence without a
declaration or 60 seconds past its deadline, the master sends SIGTERM. If the
worker is still running 5 seconds later, the master sends SIGKILL. Replacement
follows the ordinary [worker loss path](../architecture/worker-lifecycle.md#pulse-and-a-silent-worker).

A closed connection clears the declaration too. A worker that is still running
then gets SIGTERM at once and SIGKILL 5 seconds later, as
[the same section](../architecture/worker-lifecycle.md#pulse-and-a-silent-worker)
describes. The time left in the declaration does not protect the step: the
master has already taken the agent off that worker.

`sleep()` is forbidden even inside a declared operation. Polling a running
[external binary](../antipatterns/child-process-for-long-work.md#two-allowed-shapes-for-an-external-binary)
waits for that process to exit or reach its timeout. A worker's permission to
wait *between* ticks is separate and requires the audit in the [onTick rule](ontick-rule.md).
