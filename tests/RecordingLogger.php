<?php

namespace Emargareten\ClientLogger\Tests;

use Emargareten\ClientLogger\ClientLoggerInterface;
use Emargareten\ClientLogger\LogEntry;

class RecordingLogger implements ClientLoggerInterface
{
    /** @var array<int, LogEntry> */
    public array $entries = [];

    public function log(LogEntry $entry): void
    {
        $this->entries[] = $entry;
    }
}
