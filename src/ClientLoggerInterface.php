<?php

namespace Emargareten\ClientLogger;

interface ClientLoggerInterface
{
    /**
     * Log a request that was either answered or failed.
     */
    public function log(LogEntry $entry): void;
}
