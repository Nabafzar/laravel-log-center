<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Http\Controllers;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Nabafzar\LogCenter\Viewer\AiPrompt;
use Nabafzar\LogCenter\Viewer\CodeSnippet;
use Nabafzar\LogCenter\Viewer\LogFileRepository;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class LogViewerController extends Controller
{
    private const EDITORS = [
        'vscode' => 'vscode://file/{file}:{line}',
        'cursor' => 'cursor://file/{file}:{line}',
        'phpstorm' => 'phpstorm://open?file={file}&line={line}',
        'sublime' => 'subl://open?url=file://{file}&line={line}',
    ];

    public function __construct(
        private readonly LogFileRepository $files,
        private readonly CodeSnippet $snippets,
        private readonly AiPrompt $prompts,
    ) {}

    public function index(Request $request): View
    {
        $availableFiles = $this->files->all();
        $file = $this->queryString($request, 'file');
        $level = $this->queryString($request, 'level');
        // An invalid UTF-8 search term breaks the page script's JSON literal.
        $search = mb_scrub($this->queryString($request, 'search'), 'UTF-8');
        $fingerprint = $this->normalizeFingerprint($this->queryString($request, 'fingerprint'));
        $filters = [
            'level' => $level,
            'search' => $search,
            'fingerprint' => $fingerprint,
        ];

        $selectedFile = $file !== ''
            ? $this->files->path($file)
            : $this->resolveSelectedFile($availableFiles, $filters);

        abort_if($file !== '' && $selectedFile === null, 404);

        $effectiveFilters = $this->effectiveFilters($selectedFile, $filters);

        $entries = $selectedFile !== null
            ? $this->files->entries($selectedFile, $effectiveFilters)
            : collect();

        $allGroups = $this->files->groupedEntries($entries);
        $perPage = is_numeric($perPage = config('logcenter.viewer.per_page')) && (int) $perPage > 0 ? (int) $perPage : 50;
        $totalGroups = $allGroups->count();
        $pageCount = max(1, (int) ceil($totalGroups / $perPage));
        // Past the last page stays empty, but a huge number must not overflow the offset.
        $page = min(max(1, (int) $this->queryString($request, 'page', '1')), $pageCount + 1);
        $items = $allGroups->slice(($page - 1) * $perPage, $perPage)
            ->map(function (array $group) use ($selectedFile): array {
                $group['latest'] = $this->files->hydrate((string) $selectedFile, $group['latest']);
                $exception = $group['exception'] ?? [];
                $group['snippet'] = $this->snippets->around($exception['file'] ?? null, $exception['line'] ?? null);
                $group['ai_prompt'] = $this->prompts->build($group);

                return $group;
            })
            ->values();
        $levelCounts = $level !== '' && $level !== 'all' && $selectedFile !== null
            ? $this->files->stats($this->files->entries($selectedFile, array_merge($effectiveFilters, ['level' => ''])))['levels']
            : $this->files->stats($entries)['levels'];

        return view('logcenter::index', [
            'files' => $availableFiles,
            'selectedFile' => $selectedFile,
            'selectedFileMeta' => $selectedFile !== null ? ($availableFiles[$selectedFile] ?? null) : null,
            'groups' => $items,
            'pagination' => [
                'page' => $page,
                'perPage' => $perPage,
                'total' => $totalGroups,
                'pageCount' => $pageCount,
                'hasMore' => $page < $pageCount,
                'hasPrevious' => $page > 1,
            ],
            'filters' => [
                'level' => $level,
                'search' => (string) ($effectiveFilters['search'] ?? ''),
                'fingerprint' => $fingerprint,
            ],
            'stats' => $this->files->stats($entries),
            'levelCounts' => $levelCounts,
            'timeline' => $this->files->timeline($entries),
            'editorUrl' => $this->editorTemplate(),
            'fingerprintMatched' => $fingerprint === '' || ($effectiveFilters['fingerprint'] ?? '') !== '',
            'groupStats' => [
                'total' => $totalGroups,
                'average' => $totalGroups > 0 ? round($entries->count() / $totalGroups, 2) : 0,
            ],
        ]);
    }

    /**
     * Server-Sent Events stream for real-time log tail.
     * Streams new entries as they appear in the file, for at most
     * `viewer.live.max_seconds` per connection. The client should reconnect
     * using the last received offset.
     *
     * Every open stream keeps one PHP worker busy, so the endpoint exists only
     * with `viewer.live.transport` set to `sse`, and the number of simultaneous
     * streams is capped by `viewer.live.max_connections`.
     */
    public function tail(Request $request): StreamedResponse|Response
    {
        abort_unless($this->liveTransport() === 'sse', Response::HTTP_NOT_FOUND);

        $slot = $this->acquireStreamSlot();

        if ($slot === false) {
            return response('Too many live streams.', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '5']);
        }

        $file = $this->queryString($request, 'file');
        $offset = (int) $this->queryString($request, 'offset', '-1');

        if ($offset < 0) {
            $path = $this->files->path($file);
            $offset = $path !== null ? (@filesize($path) ?: 0) : 0;
        }

        $maxSeconds = $this->liveMaxSeconds();

        return response()->stream(function () use ($file, $offset, $slot, $maxSeconds): void {
            @set_time_limit($maxSeconds + 30);
            @ignore_user_abort(true);

            // Free the stream slot even when the
            // client disconnects mid-loop (the lock also expires on its own).
            try {
                $this->streamTail($file, $offset, $maxSeconds);
            } finally {
                $slot?->release();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    private function streamTail(string $file, int $offset, int $maxSeconds): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        // Send something straight away so the browser can confirm the
        // connection instead of waiting for the first heartbeat.
        echo "retry: 3000\n: connected\n\n";
        flush();

        $iterations = 0;
        $maxIterations = $maxSeconds;

        while ($iterations < $maxIterations) {
            $result = $this->files->tailFrom($file, $offset);
            $offset = $result['offset'];

            if (! empty($result['entries']) || $result['rotated']) {
                $payload = json_encode([
                    'entries' => $result['entries'],
                    'offset' => $offset,
                    'rotated' => $result['rotated'],
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

                echo "data: {$payload}\n\n";
                flush();
            }

            $iterations++;

            if ($iterations % 10 === 0) {
                echo 'data: '.json_encode(['heartbeat' => true, 'offset' => $offset])."\n\n";
                flush();
            }

            if (connection_aborted()) {
                break;
            }

            sleep(1);
        }

        echo 'data: '.json_encode(['done' => true, 'offset' => $offset])."\n\n";
        flush();
    }

    private function liveTransport(): string
    {
        return strtolower(trim((string) config('logcenter.viewer.live.transport', 'poll'))) === 'sse' ? 'sse' : 'poll';
    }

    private function liveMaxSeconds(): int
    {
        $seconds = config('logcenter.viewer.live.max_seconds');

        return is_numeric($seconds) && (int) $seconds > 0 ? min(300, (int) $seconds) : 30;
    }

    /**
     * Take one of `max_connections` slots, kept as cache locks that expire on
     * their own if a worker dies. Returns null when the cache store has no
     * locks (the cap cannot be enforced) and false when every slot is taken.
     */
    private function acquireStreamSlot(): Lock|false|null
    {
        $max = config('logcenter.viewer.live.max_connections');
        $max = is_numeric($max) && (int) $max > 0 ? min(50, (int) $max) : 3;

        try {
            $store = Cache::store();

            if (! $store->getStore() instanceof LockProvider) {
                return null;
            }

            for ($slot = 1; $slot <= $max; $slot++) {
                $lock = $store->getStore()->lock('logcenter:live-tail:'.$slot, $this->liveMaxSeconds() + 60);

                if ($lock->get()) {
                    return $lock;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return false;
    }

    /**
     * JSON polling endpoint for external consumers (CLI clients, external apps).
     * Returns new entries since the given byte offset and the new offset.
     */
    public function tailPoll(Request $request): JsonResponse
    {
        $file = $this->queryString($request, 'file');
        $offset = (int) $this->queryString($request, 'offset', '0');

        // A negative offset means "from now": return the current end of the
        // file without entries, so a client starts at the newest line.
        if ($offset < 0) {
            $path = $this->files->path($file);

            return response()->json(
                ['entries' => [], 'offset' => $path !== null ? (@filesize($path) ?: 0) : 0, 'rotated' => false],
            );
        }

        $result = $this->files->tailFrom($file, $offset);

        return response()->json($result, options: JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    public function download(Request $request): BinaryFileResponse
    {
        $availableFiles = $this->files->all();
        $file = $this->queryString($request, 'file');
        $selectedFile = $file !== '' ? $this->files->path($file) : (string) array_key_first($availableFiles);
        $path = $selectedFile !== '' ? $selectedFile : null;

        abort_unless($path !== null, 404);

        return response()->download(
            file: $path,
            name: basename($path),
            headers: ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * Prefer the explicitly selected file, but fall back to the first file that
     * actually contains a matching fingerprint/search result.
     *
     * @param  array<string, array<string, mixed>>  $availableFiles
     * @param  array{level?: string, search?: string, fingerprint?: string}  $filters
     */
    private function resolveSelectedFile(array $availableFiles, array $filters): ?string
    {
        $defaultFile = array_key_first($availableFiles);
        $fingerprint = trim((string) ($filters['fingerprint'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));
        $level = trim((string) ($filters['level'] ?? ''));

        if ($fingerprint === '' && $search === '' && ($level === '' || $level === 'all')) {
            return is_string($defaultFile) && $defaultFile !== '' ? $defaultFile : null;
        }

        foreach (array_keys($availableFiles) as $candidate) {
            $entries = $this->files->entries($candidate, $this->effectiveFilters($candidate, $filters));

            if ($entries->isNotEmpty()) {
                return $candidate;
            }
        }

        return is_string($defaultFile) && $defaultFile !== '' ? $defaultFile : null;
    }

    /**
     * Notification links carry a fingerprint plus a search term. The
     * fingerprint is exact, so when it matches it is used on its own; the
     * search term is only a fallback for entries the fingerprint misses
     * (for example logs written before a parser change).
     *
     * @param  array{level?: string, search?: string, fingerprint?: string}  $filters
     * @return array{level?: string, search?: string, fingerprint?: string}
     */
    private function effectiveFilters(?string $file, array $filters): array
    {
        $fingerprint = trim((string) ($filters['fingerprint'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));

        if ($file === null || $fingerprint === '' || $search === '') {
            return $filters;
        }

        $fingerprintOnly = array_merge($filters, ['search' => '']);

        if ($this->files->entries($file, $fingerprintOnly)->isNotEmpty()) {
            return $fingerprintOnly;
        }

        return array_merge($filters, ['fingerprint' => '']);
    }

    /**
     * Query values can arrive as arrays (`?file[]=x`); treat those as absent
     * instead of failing on an array-to-string conversion.
     */
    private function queryString(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    private function editorTemplate(): ?string
    {
        $editor = trim((string) config('logcenter.viewer.editor', ''));

        if ($editor === '') {
            return null;
        }

        $template = self::EDITORS[strtolower($editor)] ?? $editor;

        return str_contains($template, '{file}') ? $template : null;
    }

    private function normalizeFingerprint(string $fingerprint): string
    {
        $fingerprint = strtolower(trim($fingerprint));

        if ($fingerprint === '') {
            return '';
        }

        $fingerprint = ltrim($fingerprint, '#');

        if (str_starts_with($fingerprint, 'group-')) {
            $fingerprint = substr($fingerprint, 6);
        }

        return trim($fingerprint);
    }
}
