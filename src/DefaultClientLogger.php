<?php

namespace Emargareten\ClientLogger;

use Illuminate\Support\Facades\Log;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class DefaultClientLogger implements ClientLoggerInterface
{
    /**
     * Headers that consist of a single URI, instead of a value that may contain some.
     */
    protected const URI_HEADERS = ['location', 'content-location', 'referer'];

    public function log(LogEntry $entry): void
    {
        $level = $this->level($entry);

        if ($level === null) {
            return;
        }

        Log::channel($entry->config['channel'] ?? null)->log($level, $entry->message, $this->context($entry));
    }

    /**
     * Get the level to log the entry at, or null to skip it.
     */
    protected function level(LogEntry $entry): ?string
    {
        if ($entry->failed()) {
            return $entry->config['failure_level'] ?? null;
        }

        $levels = $entry->config['level'] ?? null;

        if (! is_array($levels)) {
            return $levels;
        }

        $status = $entry->response->getStatusCode();

        return array_key_exists($status, $levels)
            ? $levels[$status]
            : $levels[intdiv($status, 100).'xx'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function context(LogEntry $entry): array
    {
        $context = [
            'method' => $entry->request->getMethod(),
            'uri' => $this->redactor($entry, $entry->request)->uri((string) $entry->request->getUri()),
            'headers' => $this->headers($entry, $entry->request),
            'payload' => $this->body($entry, $entry->request),
        ];

        if ($entry->response !== null) {
            $context += $this->responseContext($entry, $entry->response);
        }

        if ($entry->exception !== null && $entry->failed()) {
            $context += $this->failureContext($entry, $entry->exception);
        }

        if ($entry->duration !== null) {
            $context['duration_ms'] = round($entry->duration, 2);
        }

        return $context;
    }

    /**
     * @return array<string, mixed>
     */
    protected function responseContext(LogEntry $entry, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $headers = $this->headers($entry, $response);
        $location = $headers['location'] ?? '';

        return [
            'response_status' => $status,
            'response_headers' => $headers,
            'response' => $status >= 300 && $status < 400 && $location !== ''
                ? 'Redirected to '.$location
                : $this->body($entry, $response),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function failureContext(LogEntry $entry, Throwable $exception): array
    {
        $redactor = $this->redactor($entry, $entry->request);
        $uri = $entry->request->getUri();

        // Guzzle adds the URI to its messages. Without a scheme, it takes the username for one and complains about that.
        $error = str_replace([(string) $uri, "'{$uri->getScheme()}'"], [$redactor->uri((string) $uri), "'".Redactor::MASK."'"], $exception->getMessage());

        return [
            'error' => $redactor->text(preg_replace_callback('~\S*://\S+~', fn (array $match) => $redactor->uri($match[0]), $error) ?? ''),
            'error_type' => $exception::class,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function headers(LogEntry $entry, MessageInterface $message): array
    {
        $hidden = $message instanceof ResponseInterface ? 'hidden_response_headers' : 'hidden_request_headers';
        $names = new Redactor($entry->config[$hidden] ?? []);
        $redactor = $this->redactor($entry, $message);
        $headers = [];

        foreach ($message->getHeaders() as $name => $values) {
            $name = strtolower($name);
            $mask = in_array($name, static::URI_HEADERS, true) ? $redactor->uri(...) : $redactor->text(...);

            $headers[$name] = $names->hides($name) ? Redactor::MASK : implode(', ', array_map($mask, $values));
        }

        return $headers;
    }

    protected function body(LogEntry $entry, MessageInterface $message): mixed
    {
        return (new BodyFormatter($this->redactor($entry, $message), $entry->config['content_chars_limit'] ?? null))->format($message);
    }

    /**
     * Get the redactor for a request or response. Text and URIs may have parameters of the other one too,
     * such as the URI of a redirect, which becomes that of the next request.
     */
    protected function redactor(LogEntry $entry, MessageInterface $message): Redactor
    {
        $request = $entry->config['hidden_request_params'] ?? [];
        $response = $entry->config['hidden_response_params'] ?? [];

        return $message instanceof ResponseInterface ? new Redactor($response, $request) : new Redactor($request, $response);
    }
}
