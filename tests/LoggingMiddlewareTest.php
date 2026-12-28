<?php

namespace Emargareten\ClientLogger\Tests;

use Emargareten\ClientLogger\ClientLoggerInterface;
use Emargareten\ClientLogger\LogEntry;
use Emargareten\ClientLogger\LoggingMiddleware;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;
use RuntimeException;

class LoggingMiddlewareTest extends TestCase
{
    public function test_logs_response()
    {
        $logger = new RecordingLogger;
        $response = new Response(200, [], 'Hello, World');

        $result = $this->client(new LoggingMiddleware($logger, 'Test Message'), $response)->get('https://example.com/path');

        $this->assertSame($response, $result);
        $this->assertCount(1, $logger->entries);
        $this->assertSame('Test Message', $logger->entries[0]->message);
        $this->assertSame('https://example.com/path', (string) $logger->entries[0]->request->getUri());
        $this->assertSame($response, $logger->entries[0]->response);
        $this->assertNull($logger->entries[0]->exception);
        $this->assertGreaterThan(0, $logger->entries[0]->duration);
    }

    public function test_logs_failure_and_rethrows_it()
    {
        $logger = new RecordingLogger;
        $exception = new ConnectException('Connection error', new Request('GET', '/'));

        try {
            $this->client(new LoggingMiddleware($logger), $exception)->get('/');
            $this->fail('The exception was not rethrown.');
        } catch (ConnectException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertCount(1, $logger->entries);
        $this->assertNull($logger->entries[0]->response);
        $this->assertSame($exception, $logger->entries[0]->exception);
    }

    public function test_logs_failure_thrown_by_handler()
    {
        $logger = new RecordingLogger;
        $exception = new RuntimeException('Thrown');
        $middleware = new LoggingMiddleware($logger);

        try {
            $middleware(fn () => throw $exception)(new Request('GET', '/'), []);
            $this->fail('The exception was not rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertCount(1, $logger->entries);
        $this->assertSame($exception, $logger->entries[0]->exception);
    }

    public function test_failure_includes_response_when_there_is_one()
    {
        $logger = new RecordingLogger;
        $response = new Response(404);
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->unshift(new LoggingMiddleware($logger));

        try {
            (new Client(['handler' => $stack]))->get('/');
            $this->fail('The exception was not rethrown.');
        } catch (ClientException $e) {
            $this->assertSame($e, $logger->entries[0]->exception);
            $this->assertSame($response, $logger->entries[0]->response);
        }
    }

    public function test_message_defaults_to_config()
    {
        config(['client-logger.message' => 'From config']);

        $logger = new RecordingLogger;
        $this->client(new LoggingMiddleware($logger), new Response)->get('/');

        $this->assertSame('From config', $logger->entries[0]->message);
    }

    public function test_options_are_merged_with_config()
    {
        config(['client-logger' => [
            'message' => 'Message',
            'channel' => 'single',
            'level' => ['2xx' => 'info', '4xx' => 'error'],
            'hidden_request_headers' => ['authorization'],
            'hidden_request_params' => 'token',
            'hidden_response_headers' => null,
        ]]);

        $logger = new RecordingLogger;
        $this->client(new LoggingMiddleware($logger, config: [
            'level' => ['4xx' => 'critical'],
            'hidden_request_headers' => ['authorization', 'x-secret'],
            'hidden_response_params' => ['email'],
        ]), new Response)->get('/');

        $this->assertSame([
            'message' => 'Message',
            'channel' => 'single',
            'level' => ['4xx' => 'critical'],
            'hidden_request_headers' => ['authorization', 'x-secret'],
            'hidden_request_params' => ['token'],
            'hidden_response_headers' => [],
            'hidden_response_params' => ['email'],
        ], $logger->entries[0]->config);
    }

    public function test_uses_the_config_at_the_time_of_the_request()
    {
        $logger = new RecordingLogger;
        $middleware = new LoggingMiddleware($logger, config: ['hidden_request_params' => ['card']]);

        config(['client-logger.message' => 'Changed', 'client-logger.hidden_request_params' => ['ssn']]);
        $this->client($middleware, new Response)->get('/');

        $this->assertSame('Changed', $logger->entries[0]->message);
        $this->assertSame(['ssn', 'card'], $logger->entries[0]->config['hidden_request_params']);
    }

    public function test_missing_config_does_not_affect_the_request()
    {
        Exceptions::fake();
        config(['client-logger' => null]);

        $response = $this->client(new LoggingMiddleware(new RecordingLogger), new Response(200))->get('/');

        $this->assertSame(200, $response->getStatusCode());
        Exceptions::assertReportedCount(1);
    }

    public function test_logs_again_after_logger_failed()
    {
        Exceptions::fake();
        $this->client(new LoggingMiddleware($this->failingLogger()), new Response)->get('/');

        $logger = new RecordingLogger;
        $this->client(new LoggingMiddleware($logger), new Response)->get('/');

        $this->assertCount(1, $logger->entries);
    }

    public function test_failing_logger_is_reported_without_affecting_the_request()
    {
        Exceptions::fake();

        $response = $this->client(new LoggingMiddleware($this->failingLogger()), new Response(200))->get('/');

        $this->assertSame(200, $response->getStatusCode());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Disk full');
    }

    public function test_failing_exception_handler_does_not_affect_the_request()
    {
        $this->mock(ExceptionHandler::class, function (MockInterface $mock) {
            $mock->shouldReceive('report')->once()->andThrow(new RuntimeException('Disk still full'));
        });

        $response = $this->client(new LoggingMiddleware($this->failingLogger()), new Response(200))->get('/');

        $this->assertSame(200, $response->getStatusCode());
    }

    private function client(LoggingMiddleware $middleware, mixed ...$results): Client
    {
        $stack = HandlerStack::create(new MockHandler($results));
        $stack->push($middleware);

        return new Client(['handler' => $stack]);
    }

    private function failingLogger(): ClientLoggerInterface
    {
        return new class implements ClientLoggerInterface
        {
            public function log(LogEntry $entry): void
            {
                throw new RuntimeException('Disk full');
            }
        };
    }
}
