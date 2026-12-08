<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

/** Terminal outcome of a worker handoff for a portion from a former remote owner. */
enum UploadFrameAssignment
{
    case Interrupted;
}
