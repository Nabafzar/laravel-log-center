<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Factories;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Monolog\LogRecord;
use Nabafzar\LogCenter\Attributes\LogTopic;
use Nabafzar\LogCenter\DTO\LogPayload;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class LogPayloadFactory
{
    /** Largest request body (as JSON) copied into a payload. */
    private const MAX_REQUEST_BODY_BYTES = 32768;

    public static function fromLogRecord(LogRecord $record, ?LogTopic $topic = null): LogPayload
    {
        $context = $record->context;
        $exception = self::extractException($context);
        $resolvedRequest = self::extractRequest($context) ?? self::currentRequest();
        $user = self::arrayValue($context['user'] ?? null);

        if ($user === null) {
            $user = self::requestUser($resolvedRequest);
        } else {
            $requestUser = self::requestUser($resolvedRequest);

            if ($requestUser !== null) {
                if (! array_key_exists('id', $user) || $user['id'] === null || $user['id'] === '') {
                    $user['id'] = $requestUser['id'];
                }

                if (! array_key_exists('name', $user) || $user['name'] === null || $user['name'] === '') {
                    $user['name'] = $requestUser['name'];
                }
            }
        }

        // Map context['userId'] into $user before discarding it, so non-HTTP logs
        // that pass a bare userId scalar don't silently lose user identity.
        if ($user === null && isset($context['userId'])) {
            $rawId = $context['userId'];

            if (is_scalar($rawId) && $rawId !== '' && $rawId !== null) {
                $user = ['id' => $rawId];
            }
        }

        // Allow explicit routing from context — used when #[LogTopic] is not on the
        // call stack (queue workers, Octane, console commands). Attribute takes priority.
        $rawTopicId = $context['logcenter_topic_id'] ?? null;
        $contextTopicId = (is_int($rawTopicId) || (is_string($rawTopicId) && $rawTopicId !== ''))
            ? $rawTopicId
            : null;

        $contextTags = self::normalizeTags($context['logcenter_tags'] ?? null);

        unset(
            $context['exception'],
            $context['request'],
            $context['userId'],
            $context['logcenter_topic_id'],
            $context['logcenter_tags'],
        );

        $tags = $topic !== null ? $topic->tags : $contextTags;
        $meta = ($topic !== null && $topic->topicId !== null)
            ? ['logcenter_topic_id' => $topic->topicId]
            : ($contextTopicId !== null ? ['logcenter_topic_id' => $contextTopicId] : []);

        return new LogPayload(
            level: $record->level->getName(),
            message: $record->message,
            channel: $record->channel,
            datetime: $record->datetime,
            exception: $exception ? self::exceptionToArray($exception) : null,
            context: self::normalizeArray($context),
            extra: self::normalizeArray($record->extra),
            environment: config('app.env'),
            application: config('app.name'),
            source: app()->runningInConsole() ? 'console' : 'http',
            trace: $exception?->getTraceAsString() ?: self::stringValue($context['trace'] ?? null),
            fingerprint: self::fingerprint(
                level: $record->level->getName(),
                channel: $record->channel,
                message: $record->message,
                exception: $exception ? self::exceptionToArray($exception) : null,
            ),
            tags: $tags,
            request: $resolvedRequest,
            user: $user,
            meta: $meta,
        );
    }

    /**
     * @return list<string>
     */
    private static function normalizeTags(mixed $tags): array
    {
        $tags = is_array($tags) ? $tags : [$tags];
        $normalized = [];

        foreach ($tags as $tag) {
            if (! is_string($tag) && ! is_int($tag)) {
                continue;
            }

            $tag = trim((string) $tag);

            if ($tag !== '') {
                $normalized[$tag] = $tag;
            }
        }

        return array_values($normalized);
    }

    private static function extractException(array $context): ?Throwable
    {
        $exception = $context['exception'] ?? null;

        return $exception instanceof Throwable ? $exception : null;
    }

    private static function exceptionToArray(Throwable $exception): array
    {
        $data = [
            'class' => $exception::class,
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];

        if ($exception instanceof HttpExceptionInterface) {
            // abort(404), abort(500), etc. — use the declared HTTP status.
            $data['http_status'] = $exception->getStatusCode();
        } elseif ($exception instanceof RequestException) {
            // HTTP client error — status comes from the upstream response.
            $data['http_status'] = $exception->response?->status();
        } elseif (! app()->runningInConsole()) {
            // Any unhandled exception during an HTTP request becomes 500.
            $data['http_status'] = 500;
        }

        return $data;
    }

    private static function extractRequest(array $context): ?array
    {
        $request = $context['request'] ?? null;

        if ($request instanceof Request) {
            return self::requestToArray($request) ?: null;
        }

        if (is_array($request)) {
            $request = self::normalizeRequestArray($request);

            return $request === [] ? null : $request;
        }

        return null;
    }

    private static function currentRequest(): ?array
    {
        // Artisan binds a placeholder request built from app.url, so queue
        // workers and commands would report a fake "GET http://app-url".
        if (! app()->bound('request') || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? self::requestToArray($request) : null;
    }

    private static function requestToArray(Request $request): array
    {
        $body = array_replace_recursive(
            $request->request->all(),
            $request->json()->all(),
        );
        $user = self::resolveUser($request);
        $bodySize = strlen((string) json_encode($body, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        // The body travels with every log: onto the queue and to the webhook.
        // A large upload or import would make each of those megabytes big.
        if ($bodySize > self::MAX_REQUEST_BODY_BYTES) {
            $body = ['_omitted' => 'Request body of '.$bodySize.' bytes is over the '.self::MAX_REQUEST_BODY_BYTES.' byte limit.'];
        }

        return self::normalizeRequestArray(array_filter([
            'ip' => $request->ip(),
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'query' => $request->query(),
            'referer' => self::requestReferer($request),
            'user_id' => self::userId($user),
            'user_name' => self::userName($user),
            'body' => $body,
        ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== ''));
    }

    private static function requestReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer') ?? $request->headers->get('referrer');

        if (! is_string($referer) || $referer === '') {
            return null;
        }

        $parts = parse_url($referer);

        if (! is_array($parts)) {
            return $referer;
        }

        $normalized = '';

        if (isset($parts['scheme'])) {
            $normalized .= $parts['scheme'].'://';
        }

        if (isset($parts['user'])) {
            $normalized .= $parts['user'].'@';
            // Intentionally omit :pass — passwords must never appear in logs.
        }

        if (isset($parts['host'])) {
            $normalized .= $parts['host'];
        }

        if (isset($parts['port'])) {
            $normalized .= ':'.$parts['port'];
        }

        $normalized .= $parts['path'] ?? '';

        return $normalized !== '' ? $normalized : $referer;
    }

    /**
     * Resolving the user can hit the database (session guard). When the error
     * being logged is the database going down, that query throws too, and the
     * alert would be lost, so a failed lookup just means "no user".
     */
    private static function resolveUser(Request $request): mixed
    {
        try {
            return $request->user();
        } catch (Throwable) {
            return null;
        }
    }

    private static function userId(mixed $user): mixed
    {
        if (! is_object($user) || ! method_exists($user, 'getAuthIdentifier')) {
            return null;
        }

        $identifier = $user->getAuthIdentifier();

        return $identifier === '' ? null : $identifier;
    }

    private static function userName(mixed $user): ?string
    {
        if (! is_object($user)) {
            return null;
        }

        foreach (['username', 'name'] as $property) {
            if (! isset($user->{$property})) {
                continue;
            }

            $value = $user->{$property};

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        if (method_exists($user, '__toString')) {
            $value = (string) $user;

            return $value !== '' ? $value : null;
        }

        return null;
    }

    private static function requestUser(?array $request): ?array
    {
        if ($request === null) {
            return null;
        }

        $userId = $request['user_id'] ?? null;
        $userName = $request['user_name'] ?? null;

        if (($userId === null || $userId === '') && ($userName === null || $userName === '')) {
            return null;
        }

        return array_filter([
            'id' => $userId === '' ? null : $userId,
            'name' => $userName === '' ? null : $userName,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private static function normalizeRequestArray(array $request): array
    {
        return self::normalizeArray($request);
    }

    private static function normalizeArray(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = self::normalizeValue($value);
        }

        return $data;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof Throwable) {
            return self::exceptionToArray($value);
        }

        if (is_array($value)) {
            return self::normalizeArray($value);
        }

        if (is_object($value)) {
            return method_exists($value, '__toString')
                ? (string) $value
                : get_debug_type($value);
        }

        return $value;
    }

    private static function arrayValue(mixed $value): ?array
    {
        return is_array($value) ? self::normalizeArray($value) : null;
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function fingerprint(
        string $level,
        string $channel,
        string $message,
        ?array $exception,
    ): string {
        $payload = [
            'level' => strtolower($level),
            'channel' => $channel,
            'message' => $message,
            'exception_class' => $exception['class'] ?? null,
            'exception_message' => $exception['message'] ?? null,
            'exception_file' => $exception['file'] ?? null,
            'exception_line' => $exception['line'] ?? null,
        ];

        return sha1(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
