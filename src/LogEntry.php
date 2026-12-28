<?php

namespace Emargareten\ClientLogger;

use GuzzleHttp\Exception\BadResponseException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Everything known about a single HTTP request once it has settled.
 */
final readonly class LogEntry
{
    /**
     * @param  array<string, mixed>  $config  The package config, merged with the options given for this request.
     * @param  ResponseInterface|null  $response  Null when no response was received. May be incomplete if the request failed.
     * @param  Throwable|null  $exception  The reason the request was rejected, if it was.
     * @param  float|null  $duration  Milliseconds between sending the request and it settling.
     */
    public function __construct(
        public string $message,
        public array $config,
        public RequestInterface $request,
        public ?ResponseInterface $response = null,
        public ?Throwable $exception = null,
        public ?float $duration = null,
    ) {}

    /**
     * Determine if the request failed without a complete response, e.g. the connection was refused or lost.
     *
     * A 4xx or 5xx response is not a failure, even if Guzzle is configured to throw an exception for it.
     *
     * @phpstan-assert-if-false ResponseInterface $this->response
     */
    public function failed(): bool
    {
        return $this->response === null
            || ($this->exception !== null && ! $this->exception instanceof BadResponseException);
    }
}
