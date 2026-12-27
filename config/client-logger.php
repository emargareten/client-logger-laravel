<?php

use Emargareten\ClientLogger\DefaultClientLogger;

return [
    /*
    |--------------------------------------------------------------------------
    | Logger Class
    |--------------------------------------------------------------------------
    |
    | This configuration option sets the logger class that will be used to
    | log the HTTP client requests. The logger class must implement the
    | ClientLoggerInterface, by default it uses DefaultClientLogger.
    |
    */
    'logger' => DefaultClientLogger::class,

    /*
    |--------------------------------------------------------------------------
    | Log Channel
    |--------------------------------------------------------------------------
    |
    | This configuration option determines the channel that the logger will use
    | to log the HTTP client requests. If this option set to null the
    | default channel configured in config/logging.php will be used.
    |
    */
    'channel' => env('CLIENT_LOGGER_CHANNEL'),

    /*
     | --------------------------------------------------------------------------
     | Log Levels
     | --------------------------------------------------------------------------
     | Set the log level for different HTTP status codes. The log level is determined
     | by the response status code. Each status code can be set to a specific log
     | level (e.g. ['404' => 'critical']) or use a range (2xx, 3xx, 4xx, 5xx).
     | If the value for a status code is null, the log for that status
     | code/range won't be logged. A single level may also be given
     | as a string, it will be used for every response.
     */
    'level' => [
        '2xx' => 'info',
        '3xx' => 'info',
        '4xx' => 'error',
        '5xx' => 'error',
    ],

    /*
     | --------------------------------------------------------------------------
     | Failure Log Level
     | --------------------------------------------------------------------------
     | Set the log level for requests that failed without a complete response, for
     | example when the connection was refused, was lost or timed out. Set this
     | to null to not log them.
     */
    'failure_level' => 'error',

    /*
     | --------------------------------------------------------------------------
     | Default Log Message
     | --------------------------------------------------------------------------
     | This configuration option sets the default message that will be used when
     | logging the HTTP client requests and responses. This message is usually
     | overridden by the message given to the log method.
     */
    'message' => 'HTTP Client Request',

    /*
     | --------------------------------------------------------------------------
     | Hidden Headers / Parameters
     | --------------------------------------------------------------------------
     | These configuration options set the headers and parameters that will be
     | masked in the log with asterisks. Names are matched at any depth and
     | regardless of case, dashes and underscores ("api_key" also matches
     | "apiKey"). The parameters of both are masked in all logged URLs.
     */
    'hidden_request_headers' => [
        'authorization',
        'proxy-authorization',
        'cookie',
        'php-auth-pw',
        'api-key',
        'x-api-key',
        'x-goog-api-key',
        'private-token',
        'x-auth-token',
        'x-amz-security-token',
        'x-csrf-token',
    ],

    'hidden_request_params' => [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'api_token',
        'api_key',
        'secret',
        'client_secret',
        'private_key',
    ],

    'hidden_response_headers' => [
        'authorization',
        'set-cookie',
        'x-api-key',
        'x-auth-token',
        'x-csrf-token',
    ],

    'hidden_response_params' => [
        'password',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'api_token',
        'api_key',
        'secret',
        'client_secret',
        'private_key',
    ],

    /*
     |--------------------------------------------------------------------------
     | Content Characters Limit
     | --------------------------------------------------------------------------
     | This configuration option sets the maximum number of characters that will be
     | logged when response content is text. Set this to null to log the
     | entire response content.
     */
    'content_chars_limit' => 1000,
];
