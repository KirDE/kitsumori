# Telegram API client

`TelegramApiClient` binds the resolved bot token, storage identity and platform
endpoint at construction. Inject it as the third argument to `Bot` or construct
it from the same resolved configuration in a worker. A bot rejects a client
bound to a different identity or endpoint. No transport is cached globally.

| Operation | Connect / total deadline per attempt | Retry owner |
| --- | --- | --- |
| `request()` for messages and edits | 5 / 30 seconds | Client, up to three attempts |
| Multipart upload | 5 / 180 seconds for sends | Same as sends |
| Moderation, webhooks and callable client | 2 / 8 seconds | Guard, cleanup queue or reconciliation |
| `download()` metadata | 5 / 20 seconds | Read-only fallback |
| Stream to disk | 20 / 180 seconds | Read-only fallback |

Use method names and typed fields. Nested arrays are JSON-encoded individually,
including an explicit empty update list. Multipart file objects remain intact.
The client follows no HTTP redirects. An explicit local Telegram 404 for a
send, edit or answer allows a single switch to the official endpoint for that
request. Moderation and webhook operations stay on the configured endpoint.

Sends can retry a DNS or connection failure before submission or an explicit
429 with a positive integer `parameters.retry_after`. Their total sleep budget
is ten seconds. The callable form returns the delay for the worker to schedule.
Timeouts, malformed acknowledgements, contradictory HTTP responses and server
errors return `ok=false` and `delivery_uncertain=true`. Never replay a send or
try a second format when delivery is uncertain. Transport diagnostics omit
credential-bearing URLs, raw exceptions and malformed bodies.

File downloads can use the local Bot API's absolute filesystem path, then its
HTTP file service, then a fresh cloud lookup and stream. A rate-limited lookup
ends the attempt. The caller supplies the byte limit and local readiness
callback. Failed or oversized transfers leave no partial file.

For isolated tests, inject an HTTP callable accepting the URL and cURL options
and returning `[bodyOrTransferResult, httpStatus, curlErrno]`. The optional
third client argument replaces sleeping. See `tests/test_telegram_api_client.php`.
