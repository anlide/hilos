<?php

declare(strict_types=1);

namespace Hilos\Log;

use Hilos\Fs\FsPath;

/**
 * A rotated log file the log owner keeps open until a viewer has read it to its end (HIL-2565).
 *
 * The owner takes the file in hand before the rotation renames it: the open handle pins the inode, so neither the
 * rename nor the batch carrier moving the file on afterwards changes what it reads, and the lines written before
 * the rotation still reach the viewer before it is told the file was rotated and starts the new one from zero.
 *
 * Final means nobody will open the file by its name again. A write that caught the rename may still be finishing
 * its line on the old file, so the first read after the rotation leaves a trailing fragment without a newline in
 * place, and the reads after it, of a file marked final, hand that fragment out as the file's last line.
 *
 * Whoever holds the object closes it: the read that reaches the end of the file, the owner when the rotation did
 * not move this stream after all, or the viewer's own object going away — {@see __destruct()} closes what is left.
 */
final class LogHeldFile
{
    /** @var resource|null Open read handle, null once closed */
    private $handle;

    private bool $final = false;

    /**
     * @param string $stream Path of the held file relative to the log root, as the viewer follows it
     * @param resource $handle Open read handle from {@see FsPath::openForReading()}, owned by this object from now on
     */
    public function __construct(public readonly string $stream, $handle)
    {
        $this->handle = $handle;
    }

    /**
     * Close the handle the object still owns.
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return resource|null Open read handle, or null once the file is closed
     */
    public function handle()
    {
        return $this->handle;
    }

    /**
     * @return bool True once nobody will open the file by its name again, so a trailing fragment is its last line
     */
    public function isFinal(): bool
    {
        return $this->final;
    }

    /**
     * Mark the file final: from now on a read hands a trailing fragment without a newline out as its last line.
     */
    public function markFinal(): void
    {
        $this->final = true;
    }

    /**
     * Close the handle and forget it; closing a closed file does nothing.
     */
    public function close(): void
    {
        if ($this->handle === null) {
            return;
        }

        fclose($this->handle);
        $this->handle = null;
    }
}
