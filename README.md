# Client Logger for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/emargareten/client-logger-laravel.svg?style=flat-square)](https://packagist.org/packages/emargareten/client-logger-laravel)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/emargareten/client-logger-laravel/run-tests.yml?branch=master&label=tests&style=flat-square)](https://github.com/emargareten/client-logger-laravel/actions?query=workflow%3Arun-tests+branch%3Amaster)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/emargareten/client-logger-laravel/fix-php-code-style-issues.yml?branch=master&label=code%20style&style=flat-square)](https://github.com/emargareten/client-logger-laravel/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amaster)
[![Total Downloads](https://img.shields.io/packagist/dt/emargareten/client-logger-laravel.svg?style=flat-square)](https://packagist.org/packages/emargareten/client-logger-laravel)

The Client Logger is a Laravel package designed to log HTTP client requests and responses. It is user-friendly and offers a high degree of customization.

## Installation

To install the package, use composer:

```bash
composer require emargareten/client-logger-laravel
```

## Usage

After installing the package, you may publish the configuration file with the following command (optional):

```bash
php artisan vendor:publish --provider="Emargareten\ClientLogger\ClientLoggerServiceProvider"
```

The package adds a `log` method to the `PendingRequest` class. This method can be used to log the request and response of an HTTP request:

```php
use Illuminate\Support\Facades\Http;

$response = Http::log('Example message...')->get('https://example.com');
```

This will create a log entry with the following information (in the context):
- `method`: The HTTP method of the request.
- `uri`: The URI of the request.
- `headers`: The headers of the request.
- `payload`: The payload of the request.
- `response_status`: The status code of the response.
- `response_headers`: The headers of the response.
- `response`: The body of the response.
- `duration_ms`: How long the request took, in milliseconds.

If the request failed without a complete response, for example because the connection was refused or timed out, the message and class of the exception are added as `error` and `error_type`. The exception is still thrown as usual.

### Options

It is also possible to change the config for a given log by passing an array as the second argument:

```php
Http::log('Example message...', [
    'hidden_request_headers' => ['x-signature'],
])->get('https://example.com');
```

Here are some of the available config options:
- `channel`: The channel to use for the log.
- `level`: The level to use for the log (can be set separately for each status code or entirely disabled for a given status code).
- `failure_level`: The level to use when the request failed without a complete response (`null` to not log failures).
- `hidden_request_headers`: An array of headers that should be masked in the log.
- `hidden_request_params`: An array of request body and query parameters that should be masked in the log.
- `hidden_response_headers`: An array of headers that should be masked in the log.
- `hidden_response_params`: An array of response parameters that should be masked in the log.
- `content_chars_limit`: The maximum number of characters to log for text responses.

The `hidden_*` options are added to the ones in your config file, all other options replace them.

Please see the [config file](config/client-logger.php) for all available options.

Only the last `log()` call applies to a request, so a client can be reused with a different message and options for each request. This doesn't work for asynchronous requests, as Laravel only reads the options when they are sent. Use `Http::pool()` for those.

### Masking

Common credentials, such as the `Authorization` header, passwords and API tokens, are masked by default. Names are matched at any depth, regardless of case, dashes and underscores, so `api_key` also masks `apiKey`.

- **JSON, form data and URLs** are logged with the values of hidden parameters masked, and usernames and passwords in URLs.
- **Any other text**, such as text responses, headers and values in JSON, is replaced by its size (`[54 bytes]`) if it has a hidden name with a value (`token=x`, `"token":"x"` or `<token>x`) or a URL with a password.
- **Any other body**, such as files, multipart data and malformed JSON, is described by its type and size (`[application/pdf, 5000 bytes]`).

A secret without a name can't be recognized, for example when a text response is just a token.

### Logging all requests

To log every request, add the middleware globally in the `boot` method of a service provider:

```php
use Emargareten\ClientLogger\ClientLoggerInterface;
use Emargareten\ClientLogger\LoggingMiddleware;

Http::globalMiddleware(new LoggingMiddleware(app(ClientLoggerInterface::class)));
```

Requests that use `Http::log()` are only logged once, with their own message and options. This can also be used to not log a request at all:

```php
Http::log(config: ['level' => null, 'failure_level' => null])->get('https://example.com');
```

> [!WARNING]
> Requests that a logger or log channel sends itself are not logged, as long as it waits for them. Asynchronous ones may be logged when they are redirected or retried, which may never end. Pooled requests that start while an entry is being logged are not logged either.

`LoggingMiddleware` is a regular Guzzle middleware, so it can also be pushed to the handler stack of any Guzzle client.

### Custom logger

To take full control over what is logged, implement the `ClientLoggerInterface` and set your class as the `logger` in the config file, or pass an instance as the third argument of the `log` method:

```php
use Emargareten\ClientLogger\ClientLoggerInterface;
use Emargareten\ClientLogger\LogEntry;

class CustomLogger implements ClientLoggerInterface
{
    public function log(LogEntry $entry): void
    {
        // $entry->message, $entry->config, $entry->request,
        // $entry->response, $entry->exception, $entry->duration
    }
}
```

`$entry->response` is `null` if there was no response, and `$entry->failed()` tells if the request failed. For smaller changes you may extend `DefaultClientLogger`.

## Testing

To run the tests, use the following command:

```bash
composer test
```

## Code Analysis

To analyse the code, use the following command:

```bash
composer analyse
```

## Code Formatting

To format the code, use the following command:

```bash
composer format
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently and how to upgrade.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
