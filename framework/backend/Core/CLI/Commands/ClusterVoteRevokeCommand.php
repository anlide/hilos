<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;

/** Asks the current leader to remove the vote of one master and tells how that change of the voter set ended. */
class ClusterVoteRevokeCommand extends AbstractClusterVoteCommand
{
    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CLUSTER_VOTE_REVOKE;
    }

    /** @return string Help-list description */
    public function getDescription(): string
    {
        return 'Remove the vote of one master of the cluster';
    }

    /** @return string Operator help with the conditions of a removal, its outcomes, its limits and the repeat */
    public function getHelp(): string
    {
        $recheckSeconds = (int)self::RECHECK_TOTAL_SECONDS;
        $grant = CliCommands::CLUSTER_VOTE_GRANT;

        return <<<HELP
Command: {$this->getName()} <nodeId> [--change=<number>-<identifier>]

Description:
  Ask the current cluster leader, through any cluster node, to remove the vote of
  one master. The voter set then shrinks by this master, and its majority is
  counted anew. The node stays in the cluster without a vote: this command moves
  no work off it and does not remove it.

Arguments:
  <nodeId>  Exact node identifier, with its original case
  --change  Repeat the change of an earlier run. Copy the value from its output:
            the voter set number the change starts from and its identifier.

Usage:
  php cli.php {$this->getName()} m4
  Node m4: vote removed. Voter set 3: m1, m2, m3 (majority 2)

Exit codes:
  0  the vote is removed, the voter set has no such name, or the change named by
     --change is accepted (stdout)
  1  refused, not removed or unknown, the voter set could not be read or has
     changed since, or the named change left this node its vote (stderr)
  2  missing, blank or extra node id, an unknown option or an invalid --change
  3  missing or invalid daemon command channel configuration

No such name:
  "has no vote, nothing was removed" means that the voter set does not hold this
  name. An unknown name, a misspelled one or one in another case gets the same
  answer and exit code 0. Check the voters in the line.

Conditions:
  Of the voters that remain, the leader sees a majority, itself included. The
  master that loses its vote can be down. Without a majority of the voters there
  is no leader, and no vote can be removed.

Vote of the leader:
  A leader does not remove its own vote. While the other voters have a majority
  without it, restart its daemon so that another master takes the lead, then
  repeat the command. Without that majority a restart stops the work of the
  cluster. If a voter is gone, bring it back or remove its vote first. If no more
  than two voters are left, first give a vote to another master with
  {$grant}.

Outcome:
  The command reads the current voter set and asks for the removal once. If the
  answer does not arrive or leaves the end open, it reads the outcome once a
  second for up to {$recheckSeconds} seconds. Reading starts nothing.

Retry:
  After a refusal, correct the reported problem and give the command again. After
  an unknown outcome, run the printed line with --change: it reports on the same
  change or finishes it. Ctrl-C does not cancel a change that has started.
  Repeating the command by name touches no other vote, but it removes the vote
  this master has now, even one given again since. --change does not: after
  another accepted change it only says that the voter set has changed.
HELP;
    }

    /** @return bool Always false: this command removes a vote */
    protected function targetVote(): bool
    {
        return false;
    }

    /** @return string What was not asked for because the voter set could not be read */
    protected function unrequestedText(): string
    {
        return 'no removal was requested';
    }

    /** @return string Outcome of an accepted removal */
    protected function doneText(): string
    {
        return 'vote removed';
    }

    /** @return string Outcome of a removal that was not started */
    protected function undoneText(): string
    {
        return 'vote not removed';
    }

    /** @return string Outcome for a master the voter set does not hold */
    protected function needlessText(): string
    {
        return 'has no vote, nothing was removed';
    }

    /** @return string Outcome of a removal that could not be read */
    protected function unknownText(): string
    {
        return 'vote removal outcome unknown';
    }

    /** @return string How the voter set of an accepted change still holds the named master */
    protected function mismatchText(): string
    {
        return 'this node is still in';
    }
}
