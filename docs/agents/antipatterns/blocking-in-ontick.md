# Anti-pattern: Blocking Operations in onTick / Signal Handlers

Any blocking call in `onTick()` or a signal handler stalls the entire worker.

## What blocks

```php
// ❌ All of these block the event loop:
sleep(1);
usleep(500_000);
file_get_contents('http://api.example.com/data');  // sync HTTP
curl_exec($ch);                                     // sync curl
$pdo->query('SELECT SLEEP(5)');                    // slow DB query
json_decode(file_get_contents('large.json'));       // large file read
```

## How to spot blocking code

- Worker becomes unresponsive for a period
- WS messages pile up and are delivered in bursts
- Response times spike inconsistently

## Correct approaches

### Async LLM calls

Use `AsyncChatLLMInterface` — non-blocking, poll with `tick()`:

```php
private AsyncChatLLMInterface $client;

public function onTick(): void {
    $this->client->tick(microtime(true) * 1000);
    if ($this->client->hasResult()) {
        $result = $this->client->consumeResult();
        // handle completed result
    }
}

private function startModeration(string $text): void {
    $this->client->startGenerate($messages, $options);
}
```

### Queue + one item per tick

```php
public function onTick(): void {
    if (!empty($this->queue)) {
        $this->processOne(array_shift($this->queue));
    }
}
```

The framework walks the protected-mode roster this way: a freeze or a lift only
queues its agents, and its ready portion
(`WorkerServer::advanceProtectedModeRoster()`) stops or brings back up to 64 of
them per master pass (HIL-1012, HIL-2122).

### Park the request, not the loop

A request that cannot be answered until state arrives from another process is
held, not waited for: the worker parks an agent start or a page subscription
whose collections have not landed, together with the frames addressed to the same
consumer, and releases them on a later pass once the state is here or the
deadline has passed (`WorkerManager::releaseParkedFrames()`, HIL-1012). A
`usleep()` loop inside the handler would hold every other frame of the link and
every agent of the worker for as long as it lasts.

### A declared long operation

Run a blocking step inside `longOperation()`. Any agent can declare one, but
the step holds its whole worker. Give long work to a monopolistic agent so
other agents can keep serving. See [Timing in a Dedicated Worker](../agent-system/monopolistic-agent.md#timing-in-a-dedicated-worker).

### Cron for periodic heavy work

Schedule infrequent work via `addCronRule()` in daemon, send signal to agent.
