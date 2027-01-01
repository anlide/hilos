<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;

/** Asks the current leader to give one master a vote and tells how that change of the voter set ended. */
class ClusterVoteGrantCommand extends AbstractClusterVoteCommand
{
    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CLUSTER_VOTE_GRANT;
    }

    /** @return string Help-list description */
    public function getDescription(): string
    {
        return 'Give a vote to one master of the cluster';
    }

    /** @return string Operator help with the conditions of a grant, its outcomes and the repeat */
    public function getHelp(): string
    {
        $recheckSeconds = (int)self::RECHECK_TOTAL_SECONDS;
        $revoke = CliCommands::CLUSTER_VOTE_REVOKE;

        return <<<HELP
Command: {$this->getName()} <nodeId> [--change=<number>-<identifier>]

Description:
  Ask the current cluster leader, through any cluster node, to give one running
  master a vote. The voter set then grows by this master, and its majority is
  counted anew.

Arguments:
  <nodeId>  Exact node identifier, with its original case
  --change  Repeat the change of an earlier run. Copy the value from its output:
            the voter set number the change starts from and its identifier.

Usage:
  php cli.php {$this->getName()} m4
  Node m4: vote granted. Voter set 2: m1, m2, m3, m4 (majority 3)

Exit codes:
  0  the vote is granted, the master already has it, or the change named by
     --change is accepted (stdout)
  1  refused, not granted or unknown, the voter set could not be read or has
     changed since, or the named change gave the vote to another node (stderr)
  2  missing, blank or extra node id, an unknown option or an invalid --change
  3  missing or invalid daemon command channel configuration

Conditions:
  The node runs as a master, has saved the current voter set and is linked to
  every voter and to every running master. While a voter is down, no master can
  get a vote. First remove the vote of a gone voter with {$revoke}.

Outcome:
  The command reads the current voter set and asks for the vote once. If the
  answer does not arrive or leaves the end open, it reads the outcome once a
  second for up to {$recheckSeconds} seconds. Reading starts nothing.

Retry:
  After a refusal, correct the reported problem and give the command again. After
  an unknown outcome, run the printed line with --change: it reports on the same
  change or finishes it. Ctrl-C does not cancel a change that has started.
  Repeating the command by name is safe too: a node cannot get a second vote.
HELP;
    }

    /** @return bool Always true: this command gives a vote */
    protected function targetVote(): bool
    {
        return true;
    }

    /** @return string What was not asked for because the voter set could not be read */
    protected function unrequestedText(): string
    {
        return 'no vote was requested';
    }

    /** @return string Outcome of an accepted grant */
    protected function doneText(): string
    {
        return 'vote granted';
    }

    /** @return string Outcome of a grant that was not started */
    protected function undoneText(): string
    {
        return 'vote not granted';
    }

    /** @return string Outcome for a master that has its vote */
    protected function needlessText(): string
    {
        return 'already has a vote';
    }

    /** @return string Outcome of a grant that could not be read */
    protected function unknownText(): string
    {
        return 'vote outcome unknown';
    }

    /** @return string How the voter set of an accepted change lacks the named master */
    protected function mismatchText(): string
    {
        return 'this node is not in';
    }
}
