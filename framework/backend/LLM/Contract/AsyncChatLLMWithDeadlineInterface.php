<?php

declare(strict_types=1);

namespace Hilos\LLM\Contract;

/** An async chat client that can end a generation at the caller's deadline. */
interface AsyncChatLLMWithDeadlineInterface extends AsyncChatLLMInterface
{
    /** Ends an active generation as timed out and discards any unread result. */
    public function timeout(): void;
}
