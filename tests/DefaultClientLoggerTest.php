<?php

namespace Emargareten\ClientLogger\Tests;

use Emargareten\ClientLogger\DefaultClientLogger;
use Emargareten\ClientLogger\LogEntry;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TiMacDonald\Log\LogEntry as LoggedEntry;
use TiMacDonald\Log\LogFake;

class DefaultClientLoggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LogFake::bind();
    }

    public function test_logs_request()
    {
        $this->log(config: ['channel' => null]);

        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'info' && $log->message === 'Test Message');
    }

    public function test_logs_to_configured_channel()
    {
        $this->log(config: ['channel' => 'single']);

        Log::assertNothingLogged();
        Log::channel('single')->assertLogged(fn (LoggedEntry $log) => $log->message === 'Test Message');
    }

    #[DataProvider('levels')]
    public function test_level_is_determined_by_response_status(array|string|null $levels, int $status, ?string $expected)
    {
        $this->log(response: new Response($status), config: ['level' => $levels]);

        $expected === null
            ? Log::assertNothingLogged()
            : Log::assertLogged(fn (LoggedEntry $log) => $log->level === $expected);
    }

    public static function levels(): array
    {
        return [
            'range' => [['4xx' => 'warning'], 404, 'warning'],
            'specific status' => [['404' => 'critical', '4xx' => 'warning'], 404, 'critical'],
            'disabled range' => [['4xx' => null], 404, null],
            'disabled status' => [['404' => null, '4xx' => 'warning'], 404, null],
            'unmapped status' => [['2xx' => 'info'], 404, null],
            'single level' => ['debug', 404, 'debug'],
            'disabled' => [null, 200, null],
        ];
    }

    public function test_context_for_response()
    {
        $context = $this->log(
            new Request('POST', 'https://example.com/path?a=b', ['X-Foo' => 'Bar', 'Content-Type' => 'application/json'], '{"key":"value"}'),
            new Response(201, ['X-Baz' => ['1', '2']], '{"id":1}'),
            duration: 12.3456,
        );

        $this->assertSame([
            'method' => 'POST',
            'uri' => 'https://example.com/path?a=b',
            'headers' => ['host' => 'example.com', 'x-foo' => 'Bar', 'content-type' => 'application/json'],
            'payload' => ['key' => 'value'],
            'response_status' => 201,
            'response_headers' => ['x-baz' => '1, 2'],
            'response' => ['id' => 1],
            'duration_ms' => 12.35,
        ], $context);
    }

    public function test_context_for_failure()
    {
        $request = new Request('GET', 'https://user:pass@example.com?token=secret');

        $context = $this->log($request, exception: new ConnectException('Timed out for https://user:***@example.com?token=secret', $request));

        $this->assertSame([
            'method' => 'GET',
            'uri' => 'https://********@example.com?token=********',
            'headers' => ['host' => 'example.com'],
            'payload' => [],
            'error' => 'Timed out for https://********@example.com?token=********',
            'error_type' => ConnectException::class,
        ], $context);

        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'error');
    }

    #[DataProvider('failuresWithoutScheme')]
    public function test_masks_credentials_in_failure_when_uri_has_no_scheme(string $uri, string $message, string $expected)
    {
        $request = new Request('GET', $uri);

        $context = $this->log($request, exception: new ConnectException($message, $request));

        $this->assertSame('********@example.com/a', $context['uri']);
        $this->assertSame($expected, $context['error']);
    }

    public static function failuresWithoutScheme(): array
    {
        return [
            'uri in message' => ['user:pass@example.com/a', 'Timed out for user:pass@example.com/a', 'Timed out for ********@example.com/a'],
            'username in message' => ['key123:@example.com/a', "The scheme 'key123' is not supported.", "The scheme '********' is not supported."],
        ];
    }

    public function test_interrupted_response_is_logged_as_failure()
    {
        $request = new Request('GET', 'https://example.com');
        $response = new Response(200, ['Content-Type' => 'application/json'], '{"id":1');

        $context = $this->log($request, $response, exception: new RequestException('Connection lost for https://example.com?token=x', $request, $response));

        $this->assertSame(200, $context['response_status']);
        $this->assertSame('[application/json, 7 bytes]', $context['response']);
        $this->assertSame('Connection lost for https://example.com?token=********', $context['error']);
        $this->assertSame(RequestException::class, $context['error_type']);
        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'error');
    }

    public function test_exception_for_error_status_is_logged_as_response()
    {
        $request = new Request('GET', 'https://example.com');
        $response = new Response(404);

        $context = $this->log($request, $response, ['level' => ['4xx' => 'notice']], new ClientException('Not found', $request, $response));

        $this->assertSame(404, $context['response_status']);
        $this->assertArrayNotHasKey('error', $context);
        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'notice');
    }

    public function test_failure_level_can_be_changed()
    {
        $this->log(exception: new ConnectException('', new Request('GET', '/')), config: ['failure_level' => 'critical']);

        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'critical');
    }

    public function test_failure_level_can_be_disabled()
    {
        $this->log(exception: new ConnectException('', new Request('GET', '/')), config: ['failure_level' => null]);

        Log::assertNothingLogged();
    }

    public function test_masks_headers()
    {
        $context = $this->log(
            new Request('GET', 'https://example.com', ['X-Secret' => 'a', 'Referer' => 'https://example.com?token=b']),
            new Response(200, ['X-Private' => 'c']),
            ['hidden_request_headers' => ['x-secret'], 'hidden_response_headers' => ['X-PRIVATE']],
        );

        $this->assertSame('********', $context['headers']['x-secret']);
        $this->assertSame('https://example.com?token=********', $context['headers']['referer']);
        $this->assertSame('********', $context['response_headers']['x-private']);
    }

    public function test_uris_and_headers_are_masked_with_request_and_response_params()
    {
        $uri = 'https://example.com/cb?code=x&state=y&sig=z';
        $masked = 'https://example.com/cb?code=********&state=y&sig=********';

        $context = $this->log(
            new Request('GET', $uri, ['Referer' => $uri]),
            new Response(302, ['Location' => $uri, 'Link' => "<{$uri}>; rel=\"next\""]),
            ['hidden_request_params' => ['sig'], 'hidden_response_params' => ['code']],
        );

        $this->assertSame($masked, $context['uri']);
        $this->assertSame($masked, $context['headers']['referer']);
        $this->assertSame($masked, $context['response_headers']['location']);
        $this->assertSame("Redirected to {$masked}", $context['response']);
        $this->assertSame('[57 bytes]', $context['response_headers']['link']);
    }

    public function test_hidden_location_is_not_exposed_by_redirect()
    {
        $context = $this->log(
            response: new Response(302, ['Location' => 'https://example.com/reset/secret'], '<html>'),
            config: ['hidden_response_headers' => ['Location']],
        );

        $this->assertSame('********', $context['response_headers']['location']);
        $this->assertSame('Redirected to ********', $context['response']);
    }

    public function test_masks_common_credentials_by_default()
    {
        $context = $this->log(
            new Request('POST', 'https://user:LEAK@example.com?access_token=LEAK', [
                'Authorization' => 'Bearer LEAK',
                'Cookie' => 'session=LEAK',
                'X-Api-Key' => 'LEAK',
                'Api-Key' => 'LEAK',
                'X-Goog-Api-Key' => 'LEAK',
                'Private-Token' => 'LEAK',
                'X-Amz-Security-Token' => 'LEAK',
                'X-CSRF-TOKEN' => 'LEAK',
                'Content-Type' => 'application/json',
            ], '{"client_secret":"LEAK","Password":"LEAK","user":{"refreshToken":"LEAK"},"newPassword":"LEAK","current_password":"LEAK","private_key":"LEAK"}'),
            new Response(200, [
                'Set-Cookie' => 'session=LEAK',
                'Authorization' => 'Bearer LEAK',
                'X-Api-Key' => 'LEAK',
                'X-Auth-Token' => 'LEAK',
                'X-CSRF-Token' => 'LEAK',
            ], '{"access_token":"LEAK","data":{"api_key":"LEAK"},"private_key":"LEAK"}'),
        );

        $this->assertStringNotContainsString('LEAK', json_encode($context));
    }

    #[DataProvider('payloads')]
    public function test_payload(string $contentType, string $body, mixed $expected)
    {
        $this->assertSame($expected, $this->payload($contentType, $body));
    }

    public static function payloads(): array
    {
        return [
            'json' => ['application/json', '{"key":"value","user":{"token":"x"}}', ['key' => 'value', 'user' => ['token' => '********']]],
            'json api' => ['application/vnd.api+json', '{"key":"value"}', ['key' => 'value']],
            'json string' => ['application/json', '"hello"', '[application/json, 7 bytes]'],
            'malformed json' => ['application/json', '{"token":"x"', '[application/json, 12 bytes]'],
            'form' => ['application/x-www-form-urlencoded', 'key=value&user[token]=x', ['key' => 'value', 'user' => ['token' => '********']]],
            'form with repeated content type' => ['application/x-www-form-urlencoded; charset=UTF-8, application/x-www-form-urlencoded', 'key=value', ['key' => 'value']],
            'form with field without value' => ['application/x-www-form-urlencoded', 'a=&flag&token=', ['a' => '', 'flag' => '', 'token' => '********']],
            'form with json field' => ['application/x-www-form-urlencoded', 'a=b&key=%7B%22token%22%3A%22x%22%7D', ['a' => 'b', 'key' => '[13 bytes]']],
            'json sent as form' => ['application/x-www-form-urlencoded', '{"token":"x"}', ['token' => '********']],
            'malformed json sent as form' => ['application/x-www-form-urlencoded', '{"token":"x="', '[application/x-www-form-urlencoded, 13 bytes]'],
            'uri sent as form' => ['application/x-www-form-urlencoded', 'https://user:x@example.com/?a=b', '[application/x-www-form-urlencoded, 31 bytes]'],
            'token sent as form' => ['application/x-www-form-urlencoded', 'YWJjZGU=', '[application/x-www-form-urlencoded, 8 bytes]'],
            'multipart' => ['multipart/form-data; boundary=b', "--b--\r\n", '[multipart/form-data, 7 bytes]'],
            'text' => ['text/plain', 'Hello', '[text/plain, 5 bytes]'],
            'no content type' => ['', 'Hello', '[unknown type, 5 bytes]'],
            'empty' => ['application/json', '', []],
        ];
    }

    #[DataProvider('responses')]
    public function test_response_body(string $contentType, string $body, mixed $expected)
    {
        $response = new Response(200, array_filter(['Content-Type' => $contentType]), $body);

        $this->assertSame($expected, $this->log(response: $response)['response']);
    }

    public static function responses(): array
    {
        return [
            'json' => ['application/json', '{"key":"value","token":"x"}', ['key' => 'value', 'token' => '********']],
            'json string' => ['application/json', '"eyJhbGciOi.x"', '[application/json, 14 bytes]'],
            'json without content type' => ['', '[{"token":"x"}]', [['token' => '********']]],
            'json sent as html' => ['text/html', '{"token":"x"}', ['token' => '********']],
            'json with byte order mark' => ['application/json', "\xEF\xBB\xBF".'{"token":"x"}', ['token' => '********']],
            'form' => ['application/x-www-form-urlencoded', 'token=x&scope=repo', ['token' => '********', 'scope' => 'repo']],
            'form sent as html' => ['text/html; charset=utf-8', 'token=x&user_id=1', ['token' => '********', 'user_id' => '1']],
            'text' => ['text/plain', 'Hello {name}', 'Hello {name}'],
            'text with something to hide' => ['text/plain', 'Your token: x', '[text/plain, 13 bytes]'],
            'long text' => ['text/plain', str_repeat('a', 1001), str_repeat('a', 1000).'...'],
            'xml' => ['text/xml', '<user><name>John</name></user>', '<user><name>John</name></user>'],
            'xml with something to hide' => ['text/xml', '<user><token>x</token></user>', '[text/xml, 29 bytes]'],
            'no content type' => ['', 'Hello', '[unknown type, 5 bytes]'],
            'binary' => ['application/pdf', '%PDF', '[application/pdf, 4 bytes]'],
            'empty' => ['application/json', '', 'Empty Response'],
        ];
    }

    public function test_text_response_is_not_truncated_when_limit_is_null()
    {
        $text = str_repeat('a', 5000);

        $context = $this->log(response: new Response(200, ['Content-Type' => 'text/plain'], $text), config: ['content_chars_limit' => null]);

        $this->assertSame($text, $context['response']);
    }

    public function test_does_not_consume_non_seekable_bodies()
    {
        $requestBody = new BufferStream;
        $requestBody->write('streamed request');
        $responseBody = new BufferStream;
        $responseBody->write('streamed response');

        $context = $this->log(new Request('POST', 'https://example.com', [], $requestBody), new Response(200, [], $responseBody));

        $this->assertSame('Streamed Request', $context['payload']);
        $this->assertSame('Streamed Response', $context['response']);
        $this->assertSame('streamed request', $requestBody->getContents());
        $this->assertSame('streamed response', $responseBody->getContents());
    }

    public function test_large_bodies_that_are_not_logged_are_not_read()
    {
        $body = FnStream::decorate(Utils::streamFor('video'), ['__toString' => fn () => $this->fail('The body was read.')]);

        $this->assertSame('[video/mp4, 5 bytes]', $this->payload('video/mp4', $body));
    }

    public function test_rewinds_seekable_bodies()
    {
        $response = new Response(200, ['Content-Type' => 'text/plain'], 'content');

        $this->log(response: $response);

        $this->assertSame('content', $response->getBody()->getContents());
    }

    /**
     * Log a request with the given body and return the logged payload.
     */
    private function payload(string|array $contentType, mixed $body, array $config = []): mixed
    {
        $request = new Request('POST', 'https://example.com', array_filter(['Content-Type' => $contentType]), $body);

        return $this->log($request, config: $config)['payload'];
    }

    /**
     * Log an entry and return the logged context.
     */
    private function log(
        ?RequestInterface $request = null,
        ?ResponseInterface $response = null,
        array $config = [],
        ?Throwable $exception = null,
        ?float $duration = null,
    ): array {
        (new DefaultClientLogger)->log(new LogEntry(
            message: 'Test Message',
            config: [...config('client-logger'), ...$config],
            request: $request ?? new Request('GET', 'https://example.com'),
            response: $exception ? $response : $response ?? new Response,
            exception: $exception,
            duration: $duration,
        ));

        return Log::logs()->last()->context ?? [];
    }
}
