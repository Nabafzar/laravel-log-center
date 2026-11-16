<p align="center">
  <img src="art/logo.svg" width="320" alt="Laravel Log Center logo">
</p>

<h1 align="center">Laravel Log Center</h1>

<p align="center">
  <a href="https://packagist.org/packages/nabafzar/laravel-log-center"><img src="https://img.shields.io/packagist/v/nabafzar/laravel-log-center.svg?style=flat-square" alt="Latest Version on Packagist"></a>
  <a href="https://packagist.org/packages/nabafzar/laravel-log-center"><img src="https://img.shields.io/packagist/dt/nabafzar/laravel-log-center.svg?style=flat-square" alt="Total Downloads"></a>
  <a href="https://github.com/nabafzar/laravel-log-center/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/nabafzar/laravel-log-center/tests.yml?branch=main&label=tests&style=flat-square" alt="Tests"></a>
  <a href="LICENSE.md"><img src="https://img.shields.io/packagist/l/nabafzar/laravel-log-center.svg?style=flat-square" alt="License"></a>
</p>

Route every Laravel log event to **Telegram, Bale, Mattermost, or any HTTP endpoint** — with secret masking, async queuing, fallback transport, alert suppression, payload enrichment, a built-in log viewer, and an HTTP ingress for external services.

```php
// One channel. Errors land in Telegram, secrets masked, off the request path.
Log::error('Payment gateway timeout', ['order_id' => 'ORD-999']);
```

## Features

- 🚚 **Multiple transports** — Telegram (with forum topics), Bale, Mattermost, generic webhook, and a null sink.
- 🎭 **Per-transport formatters** — plain, JSON, Markdown, Telegram HTML, Bale Markdown.
- 🔒 **Secret masking** — keys *and* in-message patterns are masked before formatting, queuing, or sending.
- ⚡ **Async dispatch** — push delivery onto a queue so logging never blocks a request.
- 🛟 **Fallback transport** — automatically retry through a second driver when the primary fails.
- 🔌 **Circuit breaker** — stop waiting on a destination that is down; resume automatically.
- 🔕 **Alert suppression** — collapse duplicate errors within a TTL window to stop notification floods.
- 📊 **Daily / weekly digest** — a summary of entry counts and the top issues, sent through your driver.
- 🧩 **Payload enrichment** — attach git SHA, hostname, or any context to every log.
- 🧭 **Attribute routing** — `#[LogTopic]` routes a controller's logs to a specific Telegram thread.
- 👀 **Built-in log viewer** — read-only viewer with search, live tail, and downloads.
- 📥 **Incoming ingress** — accept structured logs from other apps over HTTP.

## Why Log Center?

### Built *on* Monolog, not instead of it

Log Center does not replace Laravel's logging — it **plugs into it**. The integration point is a
standard Monolog handler ([`LogCenterHandler`](src/Logging/LogCenterHandler.php)) that you register
on a normal logging channel, exactly like any other handler:

```php
'logcenter' => [
    'driver'  => 'monolog',
    'handler' => \Nabafzar\LogCenter\Logging\LogCenterHandler::class,
],
```

So every `Log::error()`, every Monolog processor, every channel and `stack` you already use keeps
working unchanged. Monolog stays the logging engine; Log Center is what happens **after** a record
is emitted — turning that single record into masked, formatted, routed, deduplicated delivery
across one or more providers.

### Why not just use Monolog's own transport handlers?

Monolog ships a `TelegramBotHandler`, and there are community handlers for other services. They
are perfectly fine when all you need is *"write this record to one chat."* The reason this package
exists is that a raw handler is a **sink** — it takes a `LogRecord` and writes it to one
destination — whereas real alerting needs a **pipeline**. Stack several Monolog handlers together
and you end up re-implementing masking, queuing, fallback, and deduplication in each one, with no
shared contract between providers. Log Center makes that pipeline the product:

| Concern           | Raw Monolog handler       | Log Center                                                                 |
|-------------------|---------------------------|----------------------------------------------------------------------------|
| Context           | Whatever is in the record | Lifts exception, request, and authenticated user into a typed `LogPayload` |
| Secrets           | Sent as-is                | Masked by key **and** message pattern before formatting/queue/send         |
| Formatting        | Baked into the handler    | Swappable `LogFormatterInterface` per transport                            |
| Delivery cost     | On the request thread     | Optional queue dispatch with retry + backoff                               |
| Resilience        | Fails silently            | Fallback driver, `LogDispatchFailed` event, recursion-safe error handling  |
| Noise             | Every duplicate sent      | Fingerprint-based suppression with occurrence counts                       |
| Routing           | One channel               | `#[LogTopic]` → Telegram forum thread / `#hashtag` on other drivers        |
| Iranian platforms | Not covered               | First-class **Bale** support                                               |

**Rule of thumb:** if you need "ship this record to one chat," a Monolog handler is enough. If you
need masking, async delivery, fallback, deduplication, and routing as **one contract across several
providers**, that is what this package adds on top of Monolog.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [How It Works](#how-it-works)
- [Drivers](#drivers)
- [Formatters](#formatters)
- [Queue Dispatch](#queue-dispatch)
- [Fallback Transport](#fallback-transport)
- [Circuit Breaker](#circuit-breaker)
- [Failure Channel](#failure-channel)
- [Alert Suppression](#alert-suppression)
- [Log Digest](#log-digest)
- [Secret Masking](#secret-masking)
- [Payload Enrichment](#payload-enrichment)
- [Events](#events)
- [Log Topic Attribute](#log-topic-attribute)
- [Log Viewer](#log-viewer)
- [Incoming Log Ingress](#incoming-log-ingress)
- [Custom Transports](#custom-transports)
- [Custom Formatters](#custom-formatters)
- [Testing Your App](#testing-your-app)
- [Testing](#testing)
- [Running at Scale](#running-at-scale)

## Requirements

| Requirement | Supported                              |
|-------------|----------------------------------------|
| PHP         | 8.2, 8.3, 8.4 (Laravel 13 needs 8.3+)  |
| Laravel     | 10, 11, 12, 13                         |
| Monolog     | 3.x                                    |

## Installation

```bash
composer require nabafzar/laravel-log-center
```

The service provider is auto-discovered. Publish the configuration file:

```bash
php artisan vendor:publish --tag=logcenter-config
```

## Quick Start

Add a channel to `config/logging.php`:

```php
'channels' => [
    'logcenter' => [
        'driver'  => 'monolog',
        'handler' => \Nabafzar\LogCenter\Logging\LogCenterHandler::class,
        'with'    => ['level' => env('LOG_LEVEL', 'error')],
    ],
],
```

A record is sent only when it meets both the channel level and `LOGCENTER_LEVEL` (default `error`),
so a channel left at Laravel's default `debug` level still sends errors and above only. Set
`LOGCENTER_LEVEL=debug` to let the channel level decide on its own.

Set it as your log channel and configure a transport driver:

```dotenv
LOG_CHANNEL=logcenter

LOGCENTER_DRIVER=telegram
LOGCENTER_TELEGRAM_TOKEN=your-bot-token
LOGCENTER_TELEGRAM_CHAT_ID=-100xxxxxxxxxx
```

Or stack it alongside an existing channel so file logging keeps working:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=daily,logcenter
```

Every `Log::error()`, `Log::critical()`, or uncaught exception now lands in your configured
transport. Verify your setup without triggering a real error:

```bash
php artisan logcenter:check      # checks the setup without sending anything
php artisan logcenter:test-log   # sends a real test message
```

`logcenter:check` lists each part of the setup as `OK`, `WARN`, `FAIL` or `SKIP` and exits with code
1 when something is broken, so it also fits a deploy pipeline. It checks that Log Center is attached
to a log channel, the level, the default and fallback drivers and their formatters, and the
credentials: Telegram and Bale tokens with `getMe` and chat access with `getChat`, a Mattermost bot
token with `/users/me` — read-only calls that never post a message. Webhook URLs are only validated,
because checking one would mean posting to it. It also checks the queue connection, the suppression
cache, the failure channel, the viewer gate and the incoming token.

```bash
php artisan logcenter:check --driver=bale   # check one driver
php artisan logcenter:check --offline       # skip calls to the providers
```

## How It Works

```
Monolog LogRecord
   │
   ▼
LogCenterHandler::write()
   │  • resolve #[LogTopic] (call stack → current route)
   │  • build a typed LogPayload (exception, request, user lifted from context)
   ▼
LogDispatcher::dispatch()
   │  • enrich payload  • mask secrets  • check suppression fingerprint
   │  • (optional) push DispatchLogJob onto a queue
   ▼
TransportManager  ── resolves the active Formatter + Transport
   │
   ▼
Formatter → FormattedMessage → Transport.send()
   │
   └─ on failure → fallback driver → LogDispatchFailed event
```

Masking runs **before** formatting and before the payload is serialized onto a queue, so
unmasked secrets never reach queue storage, transport metadata, or error logs.

## Drivers

### Telegram

Delivers messages via the Telegram Bot API. Supports forum topics, message splitting, and
per-level routing.

```dotenv
LOGCENTER_DRIVER=telegram
LOGCENTER_TELEGRAM_TOKEN=your-bot-token
LOGCENTER_TELEGRAM_CHAT_ID=-100xxxxxxxxxx
LOGCENTER_TELEGRAM_PARSE_MODE=HTML          # HTML or MarkdownV2
LOGCENTER_TELEGRAM_TIMEOUT=5
```

**Per-level forum topics** — route different log levels to different threads:

```php
// config/logcenter.php
'drivers' => [
    'telegram' => [
        'topics_level' => [
            'critical' => 1001,
            'error'    => 1002,
            'warning'  => 1003,
        ],
    ],
],
```

**Tag-to-topic routing** — map `#[LogTopic]` tag names to thread IDs (takes priority over `topics_level`):

```php
'drivers' => [
    'telegram' => [
        'tag_topics' => [
            'payments' => 1010,
            'checkout' => 1011,
        ],
    ],
],
```

**Message splitting** — split long messages instead of truncating:

```dotenv
LOGCENTER_TELEGRAM_SPLIT_LONG_MESSAGES=true
LOGCENTER_TELEGRAM_DELAY_BETWEEN_MESSAGES=true
```

### Bale

Delivers via the [Bale](https://bale.ai) messenger Bot API — the Iranian messaging platform.

```dotenv
LOGCENTER_DRIVER=bale
LOGCENTER_BALE_TOKEN=your-bot-token
LOGCENTER_BALE_CHAT_ID=your-chat-id
```

### Mattermost

Supports two modes: incoming webhook and bot API.

```dotenv
# Incoming webhook
LOGCENTER_DRIVER=mattermost
LOGCENTER_MATTERMOST_WEBHOOK=https://your-mattermost.com/hooks/abc123

# Bot API
LOGCENTER_MATTERMOST_BASE_URL=https://your-mattermost.com
LOGCENTER_MATTERMOST_BOT_TOKEN=your-bot-token
LOGCENTER_MATTERMOST_CHANNEL_ID=channel_id_here
```

### Webhook

Sends a structured payload to any HTTP endpoint.

```dotenv
LOGCENTER_DRIVER=webhook
LOGCENTER_WEBHOOK_URL=https://your-endpoint.example.com/logs
LOGCENTER_WEBHOOK_METHOD=POST
```

Custom headers:

```php
'drivers' => [
    'webhook' => [
        'headers' => ['Authorization' => 'Bearer your-token'],
    ],
],
```

### Null

Discards all messages silently. Useful as the default driver in local or testing environments.

```dotenv
LOGCENTER_DRIVER=null
```

## Formatters

| Name            | Best for            | Description                       |
|-----------------|---------------------|-----------------------------------|
| `plain`         | Webhook, generic    | Plain text                        |
| `markdown`      | Mattermost, generic | GitHub-flavoured Markdown         |
| `json`          | Log aggregators     | Structured JSON object            |
| `telegram_html` | Telegram            | HTML with Telegram entity support |
| `bale_markdown` | Bale                | Markdown formatted for Bale       |

Each driver defaults to a sensible formatter (Telegram → `telegram_html`, Bale → `bale_markdown`,
Mattermost → `markdown`). Override globally or per driver:

```dotenv
LOGCENTER_FORMATTER=telegram_html          # global default
LOGCENTER_TELEGRAM_FORMATTER=telegram_html # per driver
```

## Queue Dispatch

Dispatch log jobs asynchronously so transport delivery never blocks a request:

```dotenv
LOGCENTER_QUEUE_ENABLED=true
LOGCENTER_QUEUE_CONNECTION=redis
LOGCENTER_QUEUE_NAME=logs
LOGCENTER_QUEUE_TRIES=3
```

Failed jobs are retried with exponential backoff: **10 s → 60 s → 300 s**. Permanent failures
fire a `LogDispatchFailed` event.

> Masking runs before the job is pushed to the queue — sensitive data never enters queue storage.

> **Use the queue in production.** Without it, logs are sent during the request that wrote them.
> That costs nothing while the destination is healthy, but if it accepts the connection and then
> stops answering, every request that logs an error waits for the driver timeout (5 s by default)
> before the user gets a response — plus the same again when a fallback driver is configured. The
> [circuit breaker](#circuit-breaker) limits this to the first few failures, but does not remove it. If
> you send synchronously, keep the timeouts short (`LOGCENTER_TELEGRAM_TIMEOUT`,
> `LOGCENTER_BALE_TIMEOUT`, `LOGCENTER_MATTERMOST_TIMEOUT`, `LOGCENTER_WEBHOOK_TIMEOUT`).

## Fallback Transport

When the primary driver fails, a fallback driver is tried automatically:

```dotenv
LOGCENTER_DRIVER=telegram
LOGCENTER_FALLBACK_DRIVER=webhook
```

The fallback must differ from the primary driver. Any failed send triggers it — a timeout, HTTP
429 or 5xx, and also a configuration error such as a wrong token (4xx) — so the alert still gets out.

## Circuit Breaker

When a destination is down, every log would otherwise wait for the driver timeout: seconds added to
each failing request, or a queue worker held for the same time on every attempt. The circuit breaker
(on by default) stops that. After 5 retryable failures (timeout, HTTP 429 or 5xx) of one driver
within 60 seconds, sends to that driver are skipped for 60 seconds, then tried again.

```dotenv
LOGCENTER_CIRCUIT_BREAKER_ENABLED=true     # default: true
LOGCENTER_CIRCUIT_BREAKER_THRESHOLD=5      # retryable failures before the driver is paused
LOGCENTER_CIRCUIT_BREAKER_COOLDOWN=60      # seconds: the counting window and the pause
LOGCENTER_CIRCUIT_BREAKER_STORE=redis      # null = app's default cache store
```

While a driver is paused:

- the fallback driver still receives the log;
- a skipped send counts as a failed, retryable send (`$result->meta['circuit_open']` is `true`), so
  queued logs are retried after their backoff and `LogDispatchFailed` fires as usual;
- the pause is written once to the [failure channel](#failure-channel);
- `php artisan logcenter:test-log` resets the breaker for its driver before sending.

Configuration errors (HTTP 4xx, missing credentials) never pause a driver. The state is kept in the
cache, so use a store that all workers share; if the store is unavailable, sending continues as if
the breaker were off.

## Failure Channel

Log Center never interrupts your app: if it cannot deliver a log, or something fails inside the
package, the request carries on. To keep a record of those problems in your own log files, name a
Laravel log channel:

```dotenv
LOGCENTER_FAILURE_CHANNEL=single   # or daily, or any channel from config/logging.php
```

It then writes a warning there for every log that could not be delivered after the fallback and all
queue retries, and for errors inside the package:

```
local.WARNING: Log Center could not deliver a log {"driver":"telegram","error":"HTTP request returned status code 401","level":"ERROR","message":"Order 42 failed",...}
```

Secrets in the error text (bot tokens, webhook URLs) are already masked. Without the setting, the same
messages go to PHP's `error_log`. The original log itself is written by your other channels as usual,
for example `single` in `LOG_STACK=single,logcenter`.

## Alert Suppression

Prevent notification floods by suppressing repeated identical logs within a time window:

```dotenv
LOGCENTER_SUPPRESSION_ENABLED=true
LOGCENTER_SUPPRESSION_TTL=300       # seconds (default: 5 minutes)
LOGCENTER_SUPPRESSION_STORE=redis   # null = app's default cache store
```

The first occurrence is delivered normally. Duplicates within the TTL window fire a
`LogSuppressed` event with an `$occurrences` counter instead of re-sending.

> **Production note:** suppression and its occurrence counter are backed by the configured cache
> store. In a multi-worker deployment, point `LOGCENTER_SUPPRESSION_STORE` at a **shared, atomic**
> store such as Redis. With per-process stores (e.g. `array`), each worker tracks its own counts
> and suppression will not be global.

## Log Digest

A summary of the last day or week, sent through your driver like any other log: entry counts per level and the most
frequent issues, with new ones marked `[NEW]`.

```text
Daily log digest · Oct 10, 09:00 – Oct 11, 09:00

152 entries · 12 issues · 3 new
CRITICAL 2 · ERROR 120 · WARNING 30

Top issues:
1. [NEW] ERROR ×45 — RuntimeException: Order total is negative (app/Http/Controllers/OrderController.php:42)
2. ERROR ×31 — QueryException: Deadlock found when trying to get lock
...
… and 2 more issues.

Log viewer: https://app.test/log-viewer
```

Run it by hand, or let Log Center add it to Laravel's scheduler:

```bash
php artisan logcenter:digest                      # last 24 hours
php artisan logcenter:digest --period=weekly      # last 7 days
php artisan logcenter:digest --since="48 hours ago" --level=error
php artisan logcenter:digest --driver=mattermost  # another driver for this run
php artisan logcenter:digest --dry-run            # print it, send nothing
```

```dotenv
LOGCENTER_DIGEST_ENABLED=true        # schedule it (your cron must run `php artisan schedule:run`)
LOGCENTER_DIGEST_FREQUENCY=daily     # daily or weekly
LOGCENTER_DIGEST_TIME=09:00
LOGCENTER_DIGEST_DAY=1               # weekly only: 0 = Sunday … 6 = Saturday
LOGCENTER_DIGEST_TIMEZONE=           # default: app.timezone
LOGCENTER_DIGEST_DRIVER=             # default: LOGCENTER_DRIVER
LOGCENTER_DIGEST_LEVEL=warning       # lowest level counted
LOGCENTER_DIGEST_TOP=10              # issues listed
LOGCENTER_DIGEST_SKIP_EMPTY=true     # send nothing for a quiet period
```

How it works:

- The counts come from the log files in `viewer.paths` (the viewer does not have to be enabled), grouped exactly like
  the viewer groups issues. Write your logs to a file channel (`single` or `daily`) alongside `logcenter`.
- An issue is `[NEW]` when it does not appear before the period in the files still kept.
- The digest is sent as an `info` log on the `digest` channel with the tag `digest`, so masking, the fallback driver and
  `LogCenter::fake()` apply. On Telegram, map the tag to a forum topic with `'tag_topics' => ['digest' => 1234]`.
- Files up to `LOGCENTER_DIGEST_MAX_FILE_SIZE` (100 MB by default, `0` for no limit) are read, even when they are
  larger than the viewer's own limit.
- On several servers, schedule the command yourself with `->onOneServer()` instead of `LOGCENTER_DIGEST_ENABLED`,
  so only one digest is sent.

## Secret Masking

Sensitive values are masked before formatting, queue dispatch, and sending — including nested
arrays and message string patterns.

**Default masked keys:** `password`, `password_confirmation`, `token`, `access_token`,
`refresh_token`, `authorization`, `api_key`, `apikey`, `secret`, `private_key`, `credential`,
`passwd`, `cookie`, `card_number`, `cvv`

A key is masked when its name *contains* one of these (case-insensitive by default), so `password`
also covers `current_password` and `new_password`, and `token` covers `api_token` and Laravel's
CSRF `_token`.

```php
'mask' => [
    'keys'           => ['password', 'token', 'stripe_key'],
    'replacement'    => '******',
    'case_sensitive' => false,
],
```

> A published `config/logcenter.php` replaces the key list as a whole. Keep the defaults you still
> want when you add your own keys.

What is masked:

| Where | Example | Result |
|---|---|---|
| Array keys (context, extra, request, user, exception, labels, meta), at any depth | `['api_token' => 'abc']` | `['api_token' => '******']` |
| `key=value` and `key: value` in the message and trace | `password=hunter2&x=1` | `password=******&x=1` |
| Quoted values, JSON included | `{"password":"a b"}` | `{"password":"******"}` |
| Auth headers | `Authorization: Bearer eyJ...` | `Authorization: Bearer ******` |
| Passwords in URLs (always, whatever the key list) | `mysql://root:secret@db/app` | `mysql://root:******@db/app` |

Masking fails closed: if a text cannot be processed, it is replaced rather than sent unmasked.

Limits to know about:

- Masking works on key names and on the patterns above. A secret with no key next to it (a bare token
  in a sentence, a card number in free text) is not recognized. Do not put secrets in log messages.
- Messages and traces longer than 64 KB are cut before masking, and a request body larger than 32 KB
  is replaced by a short note, so one log cannot put megabytes on the queue or into a webhook call.

## Payload Enrichment

Attach custom context to every log payload before masking and dispatch:

```php
use Nabafzar\LogCenter\Contracts\PayloadEnricherInterface;
use Nabafzar\LogCenter\DTO\LogPayload;
use Nabafzar\LogCenter\Processors\PayloadProcessor;

// In AppServiceProvider::boot()
$this->app->make(PayloadProcessor::class)
    ->addEnricher(new class implements PayloadEnricherInterface {
        public function enrich(LogPayload $payload): LogPayload
        {
            $data = (array) $payload;
            $data['extra'] = array_merge($payload->extra, [
                'git_sha'     => config('app.git_sha'),
                'server_name' => gethostname(),
            ]);

            return new LogPayload(...$data);
        }
    });
```

Enrichers run before secret masking, so any sensitive values added here are still masked.

## Events

| Event               | Fired when                                           |
|---------------------|------------------------------------------------------|
| `LogDispatched`     | A log was delivered successfully                     |
| `LogDispatchFailed` | A delivery attempt failed (primary or fallback)      |
| `LogSuppressed`     | A duplicate log was suppressed within the TTL window |

```php
use Nabafzar\LogCenter\Events\LogDispatched;
use Nabafzar\LogCenter\Events\LogDispatchFailed;
use Nabafzar\LogCenter\Events\LogSuppressed;

Event::listen(LogDispatched::class, function (LogDispatched $event): void {
    // $event->payload  — the LogPayload that was sent
    // $event->result   — the TransportResult
});

Event::listen(LogSuppressed::class, function (LogSuppressed $event): void {
    // $event->occurrences — suppression count for this fingerprint
});

Event::listen(LogDispatchFailed::class, function (LogDispatchFailed $event): void {
    // $event->retryable         — whether the queue will retry
    // $event->result->errorMessage
});
```

## Log Topic Attribute

Route logs to a specific Telegram topic thread and append a hashtag on every other driver by
decorating a method or class with `#[LogTopic]`.

The resolver checks the active call stack and the current Laravel route action, so controller
attributes still apply when an exception is logged after the action has unwound.

```php
use Nabafzar\LogCenter\Attributes\LogTopic;

#[LogTopic(tag: 'payments', topicId: 1234)]
public function charge(ChargeRequest $request): JsonResponse
{
    // Telegram  → routed to forum topic 1234
    // All others → "#payments" appended to message
}
```

Multiple tags, class-level, or tag-only (no topic ID) are all supported. Topic resolution priority:

1. `topicId` from the `#[LogTopic]` attribute
2. `tag_topics` config (tag → topic ID)
3. `topics_level` config (level → topic ID)
4. `drivers.telegram.topic_id` config default

> **Octane & queue workers:** attribute resolution walks the live call stack and falls back to
> the current Laravel route action. In a **queued job** or long-running **Octane** worker where
> the decorated controller frame is gone and no route is bound, the `#[LogTopic]` attribute will
> not resolve. Two alternatives:
>
> **Option A — decorate the job's `handle()` method:**
> ```php
> #[LogTopic(tag: 'payments', topicId: 1234)]
> public function handle(): void { ... }
> ```
>
> **Option B — pass routing explicitly in the log context:**
> ```php
> Log::error('Payment job failed', [
>     'logcenter_topic_id' => 1234,
>     'logcenter_tags'     => ['payments'],
>     'order_id'           => 'ORD-999',
> ]);
> ```
>
> The attribute always takes priority. Context values are the fallback when no attribute is
> on the stack. Both `logcenter_topic_id` and `logcenter_tags` are consumed and do not appear
> in the log payload's context.

## Log Viewer

A read-only viewer for your Laravel log files, built to answer "what broke, where, and how often?" quickly.

```dotenv
LOGCENTER_VIEWER_ENABLED=true
LOGCENTER_VIEWER_ROUTE_PREFIX=log-viewer    # → /log-viewer
LOGCENTER_VIEWER_AUTH_ENABLED=true          # default: true
LOGCENTER_VIEWER_CODE_SNIPPETS=true         # default: follows APP_DEBUG
LOGCENTER_VIEWER_EDITOR=vscode              # vscode, cursor, phpstorm, sublime, or a URL template
LOGCENTER_VIEWER_CACHE=true                 # default: true
```

Large logs stay fast: parsed entries are kept between requests in `storage/framework/cache/logcenter`,
and when a log grows only the new lines are read. A rotated or truncated file is parsed again from
the start. On a 4 MB log with 4,000 entries, a page load drops from about 190 ms to about 45 ms.

What you get:

- **Issues, not lines** — identical errors are grouped, with event count, first seen and last seen.
- **Exception details** — class, message and `file:line` parsed from Laravel's log format, plus a
  preview of the source lines around the error (PHP files inside your app only, and only when
  `code_snippets` is on).
- **Readable stack traces** — your application frames are highlighted and vendor frames are folded.
  "Caused by" chains for previous exceptions are shown too.
- **Context, occurrences and raw tabs** — highlighted JSON context, every occurrence with its raw
  entry, and the latest raw entry with a copy button.
- **Copy for AI** — "Copy stack trace" copies the raw trace, and "Copy AI prompt" copies a ready-to-paste
  prompt for ChatGPT, Claude or any other assistant: the exception, location, occurrence counts, source
  lines, "Caused by" chain, stack trace and context. Secrets are masked with your `mask` rules and your
  app's base path is removed from file paths. Nothing is sent anywhere; the text only goes to your clipboard.
- **Activity chart** — errors, warnings and other entries over time, following your filters.
- **Search and level filters** — level chips keep their counts while you filter.
- **Notification links** — the "open in viewer" link in Telegram, Bale and Mattermost messages opens
  the exact error, already expanded.
- **Live tail, download, dark mode, mobile layout and keyboard shortcuts** (`/` search, `j`/`k` move,
  `e` expand all, `l` live, `t` theme, `?` help).

`LOGCENTER_VIEWER_EDITOR` turns file paths into "open in editor" links. A custom template can use
`{file}` and `{line}`, for example `idea://open?file={file}&line={line}`.

### Who can open the viewer

The viewer exposes raw log contents, including stack traces and request data, so being logged in is
not enough. Access is decided by the `viewLogCenter` gate. Until you define it, the viewer is only
available in the `local` environment and returns 403 everywhere else.

Define the gate in a service provider's `boot()` method, for example `AppServiceProvider`:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewLogCenter', function ($user) {
    return in_array($user->email, [
        'admin@example.com',
    ]);
});
```

The gate runs after the `auth` middleware (enabled by default with `LOGCENTER_VIEWER_AUTH_ENABLED`),
so guests are redirected to log in first. If your app has no `login` route (an API-only app, for
example), guests get a 401 instead of an error. Inside a directory listed in `viewer.paths`, only `*.log`
files can be opened, downloaded or tailed.

Every viewer response is sent with `Cache-Control: no-store`, `X-Frame-Options: DENY`,
`X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer`, because the pages contain log
data and the URL contains the file path and search term.

**Live Tail** — click the **Live** button to see new entries as they are written. By default the page
polls every 2.5 seconds with short requests, so an open Live view never holds a PHP worker. Only
entries written after you press the button appear.

```dotenv
LOGCENTER_VIEWER_LIVE_TRANSPORT=poll        # poll (default) or sse
LOGCENTER_VIEWER_LIVE_MAX_CONNECTIONS=3     # sse only: simultaneous streams
LOGCENTER_VIEWER_LIVE_MAX_SECONDS=30        # sse only: length of one stream before it reconnects
```

`sse` streams over one connection, which is a little faster, but each open view keeps a PHP worker
busy for up to `MAX_SECONDS`. At most `MAX_CONNECTIONS` streams run at once (the cap needs a cache
store with locks, such as Redis, file or database); further viewers get `429` and the page falls
back to polling. The `/tail` endpoint answers 404 unless `sse` is chosen.

For non-browser consumers:

```http
GET /log-viewer/tail/poll?file=/path/to/laravel.log&offset=12345
```

`offset=-1` returns the current end of the file without entries, to start from now.

One tail call reads at most the newest 2 MB of the file. When more than that is waiting (for
example `offset=0` on a large log), the older part is skipped and the response has `"skipped": true`.
Use the download for the whole file.


## Incoming Log Ingress

Accept structured log payloads from external applications and dispatch them through the configured
transport:

```dotenv
LOGCENTER_INCOMING_ENABLED=true
LOGCENTER_INCOMING_TOKEN=your-secret-token
LOGCENTER_INCOMING_ROUTE_PREFIX=incoming-logs
```

```http
POST /incoming-logs HTTP/1.1
X-LogCenter-Token: your-secret-token
Content-Type: application/json

{
  "level": "error",
  "message": "Payment gateway timeout",
  "channel": "payments",
  "context": { "order_id": "ORD-999" }
}
```

Rate-limited to 60 requests per minute by default. Override via `config/logcenter.php`:

```php
'incoming' => [
    'middleware' => ['api', 'throttle:120,1'],
],
```

The token is read from the `X-LogCenter-Token` header (`LOGCENTER_INCOMING_AUTH_HEADER`) or from
`Authorization: Bearer`. With `LOGCENTER_INCOMING_AUTH_ENABLED=true` (the default) and no token set,
every request is rejected with 401.

Things to know before you expose the endpoint:

- **Use a long random token and HTTPS.** Anyone who has the token can post messages to your
  Telegram, Bale or Mattermost channel. Do not turn `LOGCENTER_INCOMING_AUTH_ENABLED` off on a
  public URL.
- **Limits:** `message` up to 10,000 characters, `trace` up to 65,536, at most 20 `tags` of up to
  100 characters each. The total size is bounded by your web server's request body limit.
- **Responses:** `202` accepted (`"queued": true` when the queue is on), `401` wrong or missing
  token, `422` validation error, `502` delivery failed, `503` delivery failed and worth retrying.
  A failed delivery answers `Failed to dispatch log.` only; the provider's error text is written to
  the [failure channel](#failure-channel), not sent to the client.
- **Routing:** a client may set `meta.logcenter_topic_id` to choose the Telegram topic and
  `fingerprint` to control grouping and [suppression](#alert-suppression). Treat ingress clients as
  trusted senders.
- Incoming payloads go through the same masking as local logs.
- Turn on the [queue](#queue-dispatch): without it, each request waits for the provider.

## Custom Transports

**1. Create the transport class** — suggested path: `app/Logging/DiscordTransport.php`

```php
<?php

namespace App\Logging;

use Illuminate\Support\Facades\Http;
use Nabafzar\LogCenter\Contracts\LogTransportInterface;
use Nabafzar\LogCenter\DTO\FormattedMessage;
use Nabafzar\LogCenter\DTO\LogPayload;
use Nabafzar\LogCenter\DTO\TransportResult;
use Nabafzar\LogCenter\Enums\MessageFormatEnum;

final class DiscordTransport implements LogTransportInterface
{
    public function __construct(
        private readonly string $webhookUrl,
        private readonly int $timeout,
    ) {}

    public function send(LogPayload $payload, FormattedMessage $message): TransportResult
    {
        $response = Http::timeout($this->timeout)
            ->post($this->webhookUrl, ['content' => $message->content]);

        return $response->successful()
            ? TransportResult::success('discord', statusCode: $response->status())
            : TransportResult::failed('discord', errorMessage: $response->body(), statusCode: $response->status());
    }

    public function supportedFormats(): array
    {
        return [MessageFormatEnum::PLAIN, MessageFormatEnum::MARKDOWN];
    }

    public function supportsTopics(): bool
    {
        // Return true only if your transport can route messages to
        // sub-channels / threads based on #[LogTopic] tag names.
        // Either way, the built-in formatters render tags as "#hashtags" in the message body.
        return false;
    }
}
```

**2. Register the driver** in `AppServiceProvider::boot()`:

```php
use App\Logging\DiscordTransport;
use Nabafzar\LogCenter\Factories\TransportFactory;

$this->app->resolving(TransportFactory::class, function (TransportFactory $factory, $app): void {
    $factory->extend('discord', fn () => new DiscordTransport(
        webhookUrl: config('services.discord.webhook_url'),
        timeout:    config('services.discord.timeout', 5),
    ));
});
```

**3. Add config** to `config/services.php`:

```php
'discord' => [
    'webhook_url' => env('DISCORD_WEBHOOK_URL'),
    'timeout'     => env('DISCORD_TIMEOUT', 5),
],
```

**4. Activate it**:

```dotenv
LOGCENTER_DRIVER=discord
DISCORD_WEBHOOK_URL=https://discord.com/api/webhooks/...
```

---

**`supportsTopics()` reference**

| Return value        | Behaviour when `#[LogTopic]` is present                                                              |
|---------------------|------------------------------------------------------------------------------------------------------|
| `false` *(default)* | Tag appended as `#payments` in the message body                                                      |
| `true`              | Transport receives `$payload->tags` and is responsible for routing to the correct sub-channel/thread |

Built-in transports: `TelegramTransport` returns `true` (routes to forum topic threads); all
others return `false`.

## Custom Formatters

A formatter turns a log into the text a transport sends. Write your own when the built-in ones do
not fit, for example to send JSON in the shape your webhook expects.

**1. Create the formatter** by implementing `LogFormatterInterface`:

```php
namespace App\Logging;

use Nabafzar\LogCenter\Contracts\LogFormatterInterface;
use Nabafzar\LogCenter\DTO\FormattedMessage;
use Nabafzar\LogCenter\DTO\LogPayload;

final class OpsgenieFormatter implements LogFormatterInterface
{
    public function format(LogPayload $payload): FormattedMessage
    {
        return new FormattedMessage(
            content: json_encode([
                'message'  => mb_substr($payload->message, 0, 130),
                'priority' => $payload->level === 'CRITICAL' ? 'P1' : 'P3',
                'details'  => $payload->context,
            ]),
            format: 'json',
        );
    }
}
```

The payload is already masked when it reaches the formatter, so secrets stay hidden.

**2. Register it** in `AppServiceProvider::boot()`:

```php
use App\Logging\OpsgenieFormatter;
use Nabafzar\LogCenter\Factories\FormatterFactory;

$this->app->make(FormatterFactory::class)
    ->extend('opsgenie', fn ($app) => new OpsgenieFormatter);
```

The resolver receives the container. Registering a built-in name (`plain`, `json`, `markdown`,
`telegram_html`, `bale_markdown`) replaces that formatter. Names are case-insensitive.

**3. Use it** globally or for one driver:

```dotenv
LOGCENTER_FORMATTER=opsgenie            # every driver without its own formatter
LOGCENTER_WEBHOOK_PAYLOAD=text          # send the formatted text as the request body
```

Or per driver in `config/logcenter.php`: `'drivers' => ['webhook' => ['formatter' => 'opsgenie', ...]]`.

## Testing Your App

`LogCenter::fake()` records what would be sent instead of sending it, so you can test your own
alerts. The rest of the pipeline still runs — level filter, masking, formatter, `#[LogTopic]` routing,
suppression and fallback — and delivery becomes synchronous, so it works with the queue enabled.

```php
use Nabafzar\LogCenter\DTO\FormattedMessage;
use Nabafzar\LogCenter\DTO\LogPayload;
use Nabafzar\LogCenter\Facades\LogCenter;

public function test_a_failed_payment_alerts_the_team(): void
{
    $fake = LogCenter::fake();

    $this->postJson('/checkout', ['card' => 'declined'])->assertStatus(402);

    $fake->assertSentTo('telegram', fn (LogPayload $payload, FormattedMessage $message) =>
        $payload->message === 'Payment failed' && $payload->context['order_id'] === 42
    );
}
```

| Method | Checks |
|---|---|
| `assertSent(?callable)` | at least one log was sent (matching the callback) |
| `assertSentTo($driver, ?callable)` | a log was sent to that driver |
| `assertNotSent(callable)` | no sent log matches the callback |
| `assertSentCount($n)` / `assertNothingSent()` | how many logs were sent |
| `sent(?callable)` | the recorded logs (`driver`, `payload`, `message`) for your own assertions |

Callbacks receive the masked `LogPayload`, the `FormattedMessage` the driver's formatter produced,
and the driver name. To test the fallback driver or `LogDispatchFailed` listeners, make a driver
fail: `LogCenter::fake()->failing('telegram')`.

## Testing

```bash
composer test          # run the PHPUnit suite
composer lint          # check code style (Pint)
composer lint:fix      # fix code style
```

All transport tests use Laravel's `Http::fake()` — no real network calls are made.

## Running at Scale

A short checklist for production traffic:

| Concern | What to do |
|---|---|
| Sends block the request | Turn on the [queue](#queue-dispatch) (`LOGCENTER_QUEUE_ENABLED=true`) and run a worker for the `logs` queue. |
| Destination is down or rate-limiting | The [circuit breaker](#circuit-breaker) is on by default. Add a [fallback driver](#fallback-transport). |
| The same error thousands of times | Turn on [suppression](#alert-suppression). Telegram allows roughly 20 messages per minute to a group; anything above that is rejected with HTTP 429. |
| Several servers or workers | Point `LOGCENTER_SUPPRESSION_STORE` and `LOGCENTER_CIRCUIT_BREAKER_STORE` at a shared store such as Redis. With a per-process or per-server store, each one counts on its own. |
| Too many low-value logs | Keep `LOGCENTER_LEVEL=error` (the default) or higher. Sending `debug` or `info` to a chat does not scale. |
| Large log files in the viewer | Files over `LOGCENTER_VIEWER_MAX_FILE_SIZE` (10 MB) are not listed. Use daily log rotation (`LOG_CHANNEL=daily`) rather than raising the limit: a file is parsed into memory, and a search reads every listed file in turn. |
| Digest on large logs | `logcenter:digest` reads each file line by line and keeps a small summary per issue, so memory does not grow with the file. Up to 5,000 distinct issues are listed; further ones are counted only. Files over `LOGCENTER_DIGEST_MAX_FILE_SIZE` (100 MB) are skipped; `0` removes the limit. Run time still grows with size, so rotate daily. |
| Many people on the Live view | The default `poll` transport costs one short request per viewer every 2.5 seconds. Keep `sse` for a few viewers only. |

Log Center is an alerting channel, not a log store: keep writing the full log to `single`/`daily`
(or your log platform) in the same stack.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for details on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please do not open a public issue for a security problem. See [SECURITY.md](SECURITY.md) for how to
report it privately and for the security notes on the viewer, the ingress endpoint and masking.

## Credits

- [Sayyed Abdollah Mahmoudzadeh](https://github.com/nabafzar)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
