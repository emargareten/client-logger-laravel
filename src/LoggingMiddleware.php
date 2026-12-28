<?php

namespace Emargareten\ClientLogger;

use Closure;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class LoggingMiddleware
{
    /**
     * Request option with the only middleware that should log the request.
     */
    protected const LOGGED_BY_OPTION = 'client_logger_logged_by';

    /**
     * Config lists that are extended, rather than replaced, by the given options.
     */
    protected const APPENDED_CONFIG_KEYS = [
        'hidden_request_headers',
        'hidden_request_params',
        'hidden_response_headers',
        'hidden_response_params',
    ];

    /**
     * Whether an entry is currently being written, by any instance.
     */
    private static bool $logging = false;

    /**
     * Whether to only log requests that have this middleware in their options.
     */
    protected bool $attached = false;

    /**
     * @param  string|null  $message  Defaults to the message in the config file.
     * @param  array<string, mixed>  $config  Options to merge with the config file.
     */
    public function __construct(
        protected ClientLoggerInterface $logger,
        protected ?string $message = null,
        protected array $config = [],
    ) {}

    /**
     * Log the requests of the client with this middleware, instead of any other one.
     *
     * Middleware can't be removed from a client and is shared with its clones, options are not. Without
     * them a request would also be logged by middleware that doesn't know what to hide for it.
     */
    public function attachTo(PendingRequest $client): PendingRequest
    {
        $this->attached = true;

        return $client->withMiddleware($this)->withOptions([self::LOGGED_BY_OPTION => $this]);
    }

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            // Log channels may send requests themselves, logging those would never end.
            if (self::$logging || ! $this->shouldLog($options)) {
                return $handler($request, $options);
            }

            // The config may have been changed since this instance was created, which can be when the app boots.
            $config = Arr::wrap(config('client-logger'));
            $startedAt = hrtime(true);

            $log = fn (?ResponseInterface $response, ?Throwable $exception = null) => $this->log(
                $request, $response, $exception, $config, $startedAt,
            );

            try {
                $promise = $handler($request, $options);
            } catch (Throwable $e) {
                // Handlers should return a rejected promise, but Http::fake() throws.
                $log(null, $e);

                throw $e;
            }

            return $promise->then(
                function (ResponseInterface $response) use ($log): ResponseInterface {
                    $log($response);

                    return $response;
                },
                function (mixed $reason) use ($log): PromiseInterface {
                    if ($reason instanceof Throwable) {
                        $log(null, $reason);
                    }

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function shouldLog(array $options): bool
    {
        return ($options[self::LOGGED_BY_OPTION] ?? null) === ($this->attached ? $this : null);
    }

    /**
     * Log the request, without letting a problem with the logger affect the request itself.
     *
     * @param  array<string, mixed>  $config
     */
    protected function log(
        RequestInterface $request,
        ?ResponseInterface $response,
        ?Throwable $exception,
        array $config,
        int $startedAt,
    ): void {
        $duration = (hrtime(true) - $startedAt) / 1_000_000;

        // Requests sent concurrently may settle while another one is being logged.
        $wasLogging = self::$logging;
        self::$logging = true;

        try {
            $config = $this->mergeConfig($config);

            $this->logger->log(new LogEntry(
                message: $this->message ?? $config['message'],
                config: $config,
                request: $request,
                response: $response ?? ($exception instanceof RequestException ? $exception->getResponse() : null),
                exception: $exception,
                duration: $duration,
            ));
        } catch (Throwable $e) {
            // Reporting usually writes to the log as well, which may be what failed.
            rescue(fn () => report($e), report: false);
        } finally {
            self::$logging = $wasLogging;
        }
    }

    /**
     * Merge the options of this instance into the package config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function mergeConfig(array $config): array
    {
        $overrides = $this->config;

        foreach (static::APPENDED_CONFIG_KEYS as $key) {
            $overrides[$key] = array_values(array_unique([
                ...Arr::wrap($config[$key] ?? null),
                ...Arr::wrap($overrides[$key] ?? null),
            ]));
        }

        return [...$config, ...$overrides];
    }
}
