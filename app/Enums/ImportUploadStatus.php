<?php

namespace App\Enums;

/** Where an uploaded import file stands (spec 055). */
enum ImportUploadStatus: string
{
    case WAITING = 'waiting';     // may be checked, imported or discarded
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case IMPORTED = 'imported';   // final
    case FAILED = 'failed';       // nothing was saved; may be tried again

    /** Queued or being imported: nothing else may touch the upload. */
    public function isBusy(): bool
    {
        return in_array($this, self::busy(), true);
    }

    /** @return list<self> */
    public static function busy(): array
    {
        return [self::QUEUED, self::RUNNING];
    }
}
