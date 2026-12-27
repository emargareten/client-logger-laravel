<?php

namespace Emargareten\ClientLogger\Tests;

use Emargareten\ClientLogger\ClientLoggerInterface;
use Emargareten\ClientLogger\LogEntry;
use Emargareten\ClientLogger\LoggingMiddleware;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use TiMacDonald\Log\LogEntry as LoggedEntry;
use TiMacDonald\Log\LogFake;

class HttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LogFake::bind();
        Http::preventStrayRequests();
    }

    public function test_logs_request_with_defaults()
    {
        Http::fake(['*' => Http::response(['id' => 1])]);

        $response = Http::log()->post('https://example.com', ['name' => 'John']);

        $this->assertSame(['id' => 1], $response->json());
        Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'info'
            && $log->message === 'HTTP Client Request'
            && $log->context['payload'] === ['name' => 'John']
            && $log->context['response'] === ['id' => 1]
            && is_float($log->context['duration_ms']));
    }

    public function test_message_and_options_can_be_given()
    {
        Http::fake(['*' => Http::response(['email' => 'john@example.com'])]);

        Http::log('Fetch user', ['hidden_response_params' => ['email']])->get('https://example.com');

        Log::assertLogged(fn (LoggedEntry $log) => $log->message === 'Fetch user'
            && $log->context['response'] === ['email' => '********']);
    }

    public function test_does_not_log_without_calling_log()
    {
        Http::fake();

        Http::get('https://example.com');

        Log::assertNothingLogged();
    }

    public function test_logs_connection_failure()
    {
        Http::fake(['*' => Http::failedConnection()]);

        try {
            Http::log('Fetch user')->get('https://example.com?token=secret');
            $this->fail('The exception was not rethrown.');
        } catch (ConnectionException) {
            Log::assertLogged(fn (LoggedEntry $log) => $log->level === 'error'
                && $log->message === 'Fetch user'
                && str_contains($log->context['error'], 'example.com?token=********')
                && ! str_contains($log->context['error'], 'secret'));
        }
    }

    public function test_json_body_that_is_not_an_array_does_not_break_the_request()
    {
        Http::fake();

        $response = Http::log()->withBody('"hello"', 'application/json')->post('https://example.com');

        $this->assertTrue($response->ok());
        Log::assertLogged(fn (LoggedEntry $log) => $log->context['payload'] === '[application/json, 7 bytes]');
    }

    public function test_logs_form_when_content_type_is_also_given_as_header()
    {
        Http::fake();

        Http::log()
            ->asForm()
            ->withHeaders(['Content-Type' => 'application/x-www-form-urlencoded'])
            ->post('https://example.com', ['name' => 'John']);

        Log::assertLogged(fn (LoggedEntry $log) => $log->context['payload'] === ['name' => 'John']);
    }

    public function test_hidden_options_can_be_given_as_string()
    {
        Http::fake();

        Http::log(config: ['hidden_request_headers' => 'x-signature'])
            ->withHeaders(['X-Signature' => 'x', 'Authorization' => 'x'])
            ->get('https://example.com');

        Log::assertLogged(fn (LoggedEntry $log) => $log->context['headers']['x-signature'] === '********'
            && $log->context['headers']['authorization'] === '********');
    }

    public function test_logs_every_attempt_when_retrying()
    {
        Http::fakeSequence()->push(status: 500)->push(status: 200);

        Http::log()->retry(2)->get('https://example.com');

        $this->assertSame([500, 200], Log::logs()->pluck('context.response_status')->all());
    }

    public function test_options_do_not_leak_between_requests_sharing_a_logger()
    {
        Http::fake();
        $logger = new RecordingLogger;

        Http::log('First', ['hidden_response_params' => ['email']], $logger)->get('https://example.com');
        Http::log('Second', logger: $logger)->get('https://example.com');

        $this->assertContains('email', $logger->entries[0]->config['hidden_response_params']);
        $this->assertNotContains('email', $logger->entries[1]->config['hidden_response_params']);
    }

    public function test_logger_can_be_configured()
    {
        Http::fake();
        $this->app->instance(RecordingLogger::class, $logger = new RecordingLogger);
        config(['client-logger.logger' => RecordingLogger::class]);

        Http::log()->get('https://example.com');

        $this->assertCount(1, $logger->entries);
        Log::assertNothingLogged();
    }

    public function test_can_be_used_as_global_middleware()
    {
        Http::fake();
        Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class), 'Global'));

        Http::get('https://example.com');

        Log::assertLogged(fn (LoggedEntry $log) => $log->message === 'Global');
    }

    public function test_global_middleware_does_not_log_requests_with_their_own_logging()
    {
        Http::fake();
        Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class), 'Global'));

        Http::log('Own', ['hidden_request_params' => ['ssn']])->post('https://example.com', ['ssn' => 'x']);

        $this->assertSame(['Own'], Log::logs()->pluck('message')->all());
        $this->assertSame(['ssn' => '********'], Log::logs()->first()->context['payload']);

        Http::post('https://example.com');

        $this->assertSame(['Own', 'Global'], Log::logs()->pluck('message')->all());
    }

    public function test_parameters_hidden_in_redirect_are_hidden_in_redirected_request()
    {
        Http::fake([
            'example.com/start' => Http::response('', 302, ['Location' => 'https://example.com/callback?code=secret']),
            'example.com/callback*' => Http::response(['id' => 1]),
        ]);

        Http::log(config: ['hidden_response_params' => ['code']])->get('https://example.com/start');

        $contexts = Log::logs()->pluck('context');

        $this->assertSame('Redirected to https://example.com/callback?code=********', $contexts[0]['response']);
        $this->assertSame('https://example.com/callback?code=********', $contexts[1]['uri']);
    }

    public function test_disabling_logging_for_a_request_also_disables_global_middleware()
    {
        Http::fake();
        Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class), 'Global'));

        Http::log(config: ['level' => null])->get('https://example.com');

        Log::assertNothingLogged();
    }

    public function test_only_the_last_log_call_applies()
    {
        Http::fake();

        Http::log('First')->log('Second')->get('https://example.com');

        $this->assertSame(['Second'], Log::logs()->pluck('message')->all());
    }

    public function test_reused_client_logs_each_request_with_its_own_options()
    {
        Http::fake();
        $client = Http::timeout(5);

        $client->log('First')->post('https://example.com');
        $client->log('Second', ['hidden_request_params' => ['card']])->post('https://example.com', ['card' => 'x']);

        $this->assertSame(['First', 'Second'], Log::logs()->pluck('message')->all());
        $this->assertSame(['card' => '********'], Log::logs()->last()->context['payload']);
    }

    public function test_reused_client_keeps_logging_after_a_log_call()
    {
        Http::fake();
        $client = Http::log('Shared');

        $client->get('https://example.com');
        $client->get('https://example.com');

        $this->assertSame(['Shared', 'Shared'], Log::logs()->pluck('message')->all());
    }

    public function test_cloned_clients_do_not_log_requests_of_each_other()
    {
        Http::fake();
        $client = Http::timeout(5);

        (clone $client)->log('First')->post('https://example.com');
        (clone $client)->log('Second')->post('https://example.com');

        $this->assertSame(['First', 'Second'], Log::logs()->pluck('message')->all());

        $client->post('https://example.com');

        $this->assertCount(2, Log::logs());
    }

    public function test_clone_can_replace_the_logging_of_the_original_client()
    {
        Http::fake();
        $client = Http::log('Original');

        (clone $client)->log('Clone')->get('https://example.com');
        $client->get('https://example.com');

        $this->assertSame(['Clone', 'Original'], Log::logs()->pluck('message')->all());
    }

    public function test_global_middleware_logs_requests_without_their_own_logging_after_a_clone_was_logged()
    {
        Http::fake();
        Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class), 'Global'));
        $client = Http::timeout(5);

        (clone $client)->log('Clone')->get('https://example.com');
        $client->get('https://example.com');

        $this->assertSame(['Clone', 'Global'], Log::logs()->pluck('message')->all());
    }

    public function test_pooled_requests_are_logged_with_their_own_options()
    {
        Http::fake();

        Http::pool(fn (Pool $pool) => [
            $pool->log('First', ['hidden_request_params' => ['card']])->post('https://example.com', ['card' => 'x']),
            $pool->log('Second')->post('https://example.com', ['name' => 'John']),
        ]);

        $this->assertEqualsCanonicalizing(
            ['First' => ['card' => '********'], 'Second' => ['name' => 'John']],
            Log::logs()->mapWithKeys(fn ($log) => [$log->message => $log->context['payload']])->all(),
        );
        $this->assertCount(2, Log::logs());
    }

    public function test_global_middleware_uses_config_that_is_changed_after_it_was_added()
    {
        Http::fake();
        Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class)));

        config(['client-logger.hidden_request_params' => ['ssn']]);
        Http::post('https://example.com', ['ssn' => 'x']);

        $this->assertSame(['ssn' => '********'], Log::logs()->first()->context['payload']);
    }

    public function test_requests_sent_while_logging_are_not_logged()
    {
        Http::fake();

        $logger = new class extends RecordingLogger
        {
            public function log(LogEntry $entry): void
            {
                parent::log($entry);

                if (count($this->entries) < 10) {
                    Http::post('https://logs.example.com');
                }
            }
        };

        Http::globalMiddleware(new LoggingMiddleware($logger));

        Http::get('https://example.com/1');
        Http::get('https://example.com/2');

        $this->assertSame(
            ['https://example.com/1', 'https://example.com/2'],
            array_map(fn (LogEntry $entry) => (string) $entry->request->getUri(), $logger->entries),
        );
        Http::assertSentCount(4);
    }
}
