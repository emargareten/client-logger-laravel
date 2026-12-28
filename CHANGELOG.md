# Changelog

## 0.1.0 - 2026-12-28

### Upgrading from 0.0.8

Calls to `Http::log()` don't need to be changed, unless `log()` is called more than once for the same request. Depending on what you use, you may need to:

- **Combine multiple `log()` calls.** Only the last call for a request applies, its options are not combined with those of earlier calls.
- **Update custom loggers.** `ClientLoggerInterface` now has a single `log(LogEntry $entry)` method. `setMessage()` and `setConfig()` were removed, use `$entry->message` and `$entry->config` instead (the config already includes the options given for the request). Failed requests are now logged as well, so `$entry->response` may be `null`. Use `$entry->failed()` to check for them.
- **Update classes extending `DefaultClientLogger`.** Its protected methods have changed, they now receive the `LogEntry`.
- **Update direct usages of the middleware.** Replace `(new LoggingMiddleware($logger))($message, $config)` with `new LoggingMiddleware($logger, $message, $config)`.
- **Update your published config.** The new default `hidden_*` values only apply if you copy them to your published config file. New options use their default value until you add them.
- **Rebuild the config cache** by running `php artisan config:cache`, if you use it.

### Added

- Failed requests, such as connection errors, interrupted responses and timeouts, are now logged. Set `failure_level` to `null` to disable this.
- `duration_ms` was added to the log context.
- `level` can be set to a single level for all responses.
- `LoggingMiddleware` can be used as a global middleware or with any Guzzle client. Requests that use `Http::log()` are then only logged once, with their own options.

### Changed

- More credentials are masked by default, including cookies, `access_token`, `client_secret`, `private_key`, common API key headers and authentication headers in responses.
- Hidden parameters are matched regardless of case, dashes and underscores.
- Usernames and passwords in URLs are masked, and `hidden_response_params` apply to all URLs, such as the `Location` header and the URL of the redirected request.
- Text that has something to hide is replaced by its size. This applies to text responses, headers, error messages and the values of JSON and form data.
- Bodies that can't be masked, such as malformed JSON and multipart data, are described by type and size.

### Fixed

- Requests of a reused or cloned client are no longer logged again by earlier `log()` calls, which also exposed parameters that were only hidden by a later call.
- A JSON request body that isn't an object or array no longer makes the request throw.
- An error in the logger no longer makes the request fail, it is reported instead.
- Options no longer leak between requests that share a logger instance.
- A hidden `Location` header is no longer exposed by the `Redirected to` text.
- `hidden_*` options given as a string are no longer ignored.
