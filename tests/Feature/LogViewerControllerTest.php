<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Tests\Feature;

use Illuminate\Support\Carbon;
use Monolog\Level;
use Monolog\LogRecord;
use Nabafzar\LogCenter\Factories\LogPayloadFactory;
use Nabafzar\LogCenter\Formatters\PlainTextFormatter;
use Nabafzar\LogCenter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class LogViewerControllerTest extends TestCase
{
    public function test_it_renders_the_selected_log_file(): void
    {
        $directory = storage_path('logs/logcenter-feature-tests');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $file = $directory.'/feature.log';
        file_put_contents($file, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: Feature test failure
LOG);

        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?file='.urlencode($file));

        $response->assertOk();
        $response->assertSee('Feature test failure');
        $response->assertSee('1 entry');
        $response->assertSee('Log Center Test App');
    }

    public function test_it_downloads_the_selected_log_file(): void
    {
        $directory = storage_path('logs/logcenter-feature-tests');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $file = $directory.'/download.log';
        file_put_contents($file, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: Download test failure
LOG);

        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer/download?file='.urlencode($file));

        $response->assertOk();
        $response->assertDownload('download.log');
        $response->assertHeader('content-type', 'text/plain; charset=UTF-8');
    }

    public function test_it_returns_a_404_for_files_outside_the_configured_viewer_roots(): void
    {
        $allowedDirectory = storage_path('logs/logcenter-feature-allowed');
        $outsideDirectory = storage_path('logs/logcenter-feature-outside');

        if (! is_dir($allowedDirectory)) {
            mkdir($allowedDirectory, 0777, true);
        }

        if (! is_dir($outsideDirectory)) {
            mkdir($outsideDirectory, 0777, true);
        }

        $allowedFile = $allowedDirectory.'/allowed.log';
        $outsideFile = $outsideDirectory.'/outside.log';

        file_put_contents($allowedFile, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: Allowed file
LOG);

        file_put_contents($outsideFile, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: Outside file
LOG);

        config()->set('logcenter.viewer.paths', [$allowedDirectory]);

        $this->get('/log-viewer?file='.urlencode($outsideFile))->assertNotFound();
        $this->get('/log-viewer/download?file='.urlencode($outsideFile))->assertNotFound();
    }

    public function test_it_returns_a_404_for_oversized_files(): void
    {
        $directory = storage_path('logs/logcenter-feature-large-tests');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $largeFile = $directory.'/large.log';
        file_put_contents($largeFile, str_repeat("[2026-05-08 10:00:00] local.ERROR: Oversized file\n", 5));

        config()->set('logcenter.viewer.paths', [$directory]);
        config()->set('logcenter.viewer.max_file_size', 64);

        $this->get('/log-viewer?file='.urlencode($largeFile))->assertNotFound();
        $this->get('/log-viewer/download?file='.urlencode($largeFile))->assertNotFound();
    }

    public function test_it_uses_the_fingerprint_to_pick_the_matching_file_when_no_file_is_provided(): void
    {
        $directory = storage_path('logs/logcenter-feature-fingerprint-tests');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $record = new LogRecord(
            datetime: Carbon::parse('2026-05-08 09:00:00')->toDateTimeImmutable(),
            channel: 'local',
            level: Level::Error,
            message: 'Fingerprint target failure',
            context: [],
            extra: [],
        );
        $payload = LogPayloadFactory::fromLogRecord($record);

        $matchingFile = $directory.'/older.log';
        file_put_contents($matchingFile, <<<'LOG'
[2026-05-08 09:00:00] local.ERROR: Fingerprint target failure
LOG);

        $otherFile = $directory.'/newer.log';
        file_put_contents($otherFile, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: Unrelated failure
LOG);

        touch($matchingFile, strtotime('2026-05-08 09:00:00'));
        touch($otherFile, strtotime('2026-05-08 10:00:00'));

        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?fingerprint='.urlencode($payload->fingerprint));

        $response->assertOk();
        $response->assertViewHas('selectedFile', realpath($matchingFile) ?: $matchingFile);
        $response->assertSee('Fingerprint target failure');
    }

    public function test_a_notification_link_opens_the_matching_issue_by_fingerprint(): void
    {
        $directory = $this->logDirectory('logcenter-feature-deeplink-tests');
        $payload = LogPayloadFactory::fromLogRecord(new LogRecord(
            datetime: Carbon::parse('2026-05-08 09:00:00')->toDateTimeImmutable(),
            channel: 'local',
            level: Level::Error,
            message: 'Deep link failure',
        ));

        file_put_contents($directory.'/laravel.log', <<<'LOG'
[2026-05-08 09:00:00] local.ERROR: Deep link failure
[2026-05-08 09:05:00] local.ERROR: Another failure
LOG);
        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?fingerprint='.substr($payload->fingerprint, 0, 14).'&search='.urlencode('Deep link failure'));

        $response->assertOk();
        $response->assertSee('Showing the error from your notification link');
        $response->assertSee('Deep link failure');
        $response->assertDontSee('Another failure');
        $response->assertViewHas('fingerprintMatched', true);
        // The exact fingerprint matched, so the redundant search term is dropped.
        $response->assertViewHas('filters', fn (array $filters): bool => $filters['search'] === '');
        $this->assertMatchesRegularExpression('/<details class="issue[^"]*" id="issue-[0-9a-f]+" data-issue\s+open/', $response->getContent());
    }

    public function test_a_stale_notification_link_falls_back_to_its_search_term(): void
    {
        $directory = $this->logDirectory('logcenter-feature-stale-link-tests');
        file_put_contents($directory.'/laravel.log', <<<'LOG'
[2026-05-08 09:00:00] local.ERROR: Stale link failure
LOG);
        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?fingerprint=0000000000dead&search='.urlencode('Stale link failure'));

        $response->assertOk();
        $response->assertSee('Stale link failure');
        $response->assertViewHas('fingerprintMatched', false);
        $response->assertSee('The exact occurrence wasn', false);
    }

    public function test_a_notification_link_for_a_missing_entry_explains_why(): void
    {
        $directory = $this->logDirectory('logcenter-feature-missing-link-tests');
        file_put_contents($directory.'/laravel.log', <<<'LOG'
[2026-05-08 09:00:00] local.INFO: Something else
LOG);
        config()->set('logcenter.viewer.paths', [$directory]);

        $this->get('/log-viewer?fingerprint=0000000000dead')
            ->assertOk()
            ->assertSee('This error is no longer in the log files');
    }

    public function test_level_chips_keep_counts_for_every_level_while_filtering(): void
    {
        $directory = $this->logDirectory('logcenter-feature-level-tests');
        file_put_contents($directory.'/laravel.log', <<<'LOG'
[2026-05-08 09:00:00] local.EMERGENCY: Down
[2026-05-08 09:01:00] local.CRITICAL: Payment failed
[2026-05-08 09:02:00] local.ERROR: Broken
[2026-05-08 09:03:00] local.INFO: Fine
LOG);
        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?level=info');

        $response->assertOk();
        $response->assertViewHas('levelCounts', fn (array $counts): bool => $counts['emergency'] === 1
            && $counts['critical'] === 1
            && $counts['error'] === 1
            && $counts['info'] === 1);
        $response->assertSee('Fine');
        $response->assertDontSee('Payment failed');
    }

    public function test_an_issue_offers_its_stack_trace_and_an_ai_prompt_to_copy(): void
    {
        $directory = $this->logDirectory('logcenter-feature-ai-prompt-tests');
        $file = base_path('app/Services/Billing.php');
        file_put_contents($directory.'/laravel.log', <<<LOG
[2026-05-08 09:00:00] local.ERROR: Charge failed token=sk_live_123 {"exception":"[object] (RuntimeException(code: 0): Charge failed at {$file}:12)
[stacktrace]
#0 {$file}(12): App\\\\Services\\\\Billing->charge()
#1 {main}
"}
LOG);
        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer');

        $response->assertOk();
        $response->assertSee('Copy stack trace');
        $response->assertSee('Copy AI prompt');
        $this->assertSame(1, preg_match('/<textarea id="issue-[0-9a-f]+-ai-prompt" hidden>([^<]*)<\/textarea>/', $response->getContent(), $match));
        $prompt = html_entity_decode($match[1]);
        $this->assertStringContainsString('Exception: RuntimeException', $prompt);
        $this->assertStringContainsString('Log message: Charge failed token=******', $prompt);
        $this->assertStringContainsString('Location: app/Services/Billing.php:12', $prompt);
        $this->assertStringContainsString('#0 app/Services/Billing.php(12): App\\Services\\Billing->charge()', $prompt);
        $this->assertStringNotContainsString('sk_live_123', $prompt);
    }

    private function logDirectory(string $name): string
    {
        $directory = storage_path('logs/'.$name);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            @unlink($file);
        }

        return $directory;
    }

    public function test_it_only_serves_log_files_from_a_directory_root(): void
    {
        $directory = $this->logDirectory('logcenter-feature-extension-tests');
        $secret = $directory.'/session-file';
        file_put_contents($secret, 'secret session data');

        config()->set('logcenter.viewer.paths', [$directory]);

        $this->get('/log-viewer/download?file='.urlencode($secret))->assertNotFound();
        $this->get('/log-viewer?file='.urlencode($secret))->assertNotFound();
        $this->getJson('/log-viewer/tail/poll?file='.urlencode($secret))
            ->assertOk()
            ->assertJson(['entries' => [], 'offset' => 0]);
    }

    public function test_tail_poll_handles_invalid_utf8_in_log_lines(): void
    {
        $directory = $this->logDirectory('logcenter-feature-utf8-tests');
        $file = $directory.'/utf8.log';
        file_put_contents($file, "[2026-05-08 10:00:00] local.ERROR: Broken \xB1 bytes\n");

        config()->set('logcenter.viewer.paths', [$directory]);

        $this->getJson('/log-viewer/tail/poll?offset=0&file='.urlencode($file))
            ->assertOk()
            ->assertJsonCount(1, 'entries');
    }

    public function test_a_shortened_search_term_from_a_long_message_still_finds_the_entry(): void
    {
        $directory = $this->logDirectory('logcenter-feature-long-link-tests');
        $message = 'SQLSTATE[42S22]: select * from orders where '.str_repeat('id = 1 and ', 50).'id = 2';

        file_put_contents($directory.'/laravel.log', "[2026-05-08 09:00:00] local.ERROR: {$message}\n[2026-05-08 09:05:00] local.ERROR: Another failure\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        $formatted = (new PlainTextFormatter)->format($this->makePayload(['message' => $message]));
        preg_match('/search=([^&\s]+)/', $formatted->content, $matches);
        $search = rawurldecode($matches[1] ?? '');

        $this->assertLessThanOrEqual(100, mb_strlen($search));

        $response = $this->get('/log-viewer?fingerprint=0000000000dead&search='.rawurlencode($search));

        $response->assertOk();
        $response->assertSee('SQLSTATE[42S22]');
        $response->assertDontSee('Another failure');
    }

    public function test_an_invalid_utf8_search_term_does_not_break_the_page(): void
    {
        $directory = $this->logDirectory('logcenter-feature-utf8-search-tests');
        file_put_contents($directory.'/laravel.log', "[2026-05-08 09:00:00] local.ERROR: Something\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        $response = $this->get('/log-viewer?search=%FF%FE');

        $response->assertOk();
        $this->assertMatchesRegularExpression('/var term = \("[^"]*"\)\.trim\(\);/', $response->getContent());
    }

    #[DataProvider('oddQueryProvider')]
    public function test_odd_query_values_do_not_cause_a_server_error(string $path): void
    {
        $directory = $this->logDirectory('logcenter-feature-odd-query-tests');
        file_put_contents($directory.'/laravel.log', "[2026-05-08 09:00:00] local.ERROR: Something\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        $this->get($path)->assertOk();
    }

    public static function oddQueryProvider(): array
    {
        return [
            'huge page' => ['/log-viewer?page=99999999999999999999'],
            'array level' => ['/log-viewer?level[]=error'],
            'array search' => ['/log-viewer?search[]=x'],
            'array file' => ['/log-viewer?file[]=x'],
            'array fingerprint' => ['/log-viewer?fingerprint[]=x'],
            'array page' => ['/log-viewer?page[]=2'],
            'poll array file' => ['/log-viewer/tail/poll?file[]=x'],
            'poll array offset' => ['/log-viewer/tail/poll?offset[]=1'],
        ];
    }

    public function test_viewer_responses_are_not_cached_or_framed(): void
    {
        $directory = $this->logDirectory('logcenter-feature-header-tests');
        $file = $directory.'/headers.log';
        file_put_contents($file, "[2026-05-08 10:00:00] local.ERROR: Header check\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        foreach (['/log-viewer', '/log-viewer/download?file='.urlencode($file), '/log-viewer/tail/poll?file='.urlencode($file)] as $url) {
            $response = $this->get($url)->assertOk();

            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $url);
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $url);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $url);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'), $url);
        }
    }

    public function test_a_null_byte_or_stream_wrapper_in_the_file_name_is_a_404(): void
    {
        $this->get('/log-viewer?file='.urlencode("laravel.log\0"))->assertNotFound();
        $this->get('/log-viewer/download?file='.urlencode('ftp://127.0.0.1/laravel.log'))->assertNotFound();
        $this->getJson('/log-viewer/tail/poll?file='.urlencode("laravel.log\0"))
            ->assertOk()
            ->assertJson(['entries' => [], 'offset' => 0]);
    }

    public function test_the_streaming_endpoint_is_off_unless_sse_is_chosen(): void
    {
        $this->get('/log-viewer/tail')->assertNotFound();

        $directory = $this->logDirectory('logcenter-feature-transport-tests');
        file_put_contents($directory.'/transport.log', "[2026-05-08 10:00:00] local.ERROR: Page\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        $this->get('/log-viewer')->assertOk()->assertSee('data-transport="poll"', false);
    }

    public function test_sse_streams_are_capped_and_extra_viewers_get_429(): void
    {
        config()->set('logcenter.viewer.live.transport', 'sse');
        config()->set('logcenter.viewer.live.max_connections', 2);

        $this->get('/log-viewer/tail')->assertOk();
        $this->get('/log-viewer/tail')->assertOk();
        $this->get('/log-viewer/tail')->assertStatus(429)->assertHeader('Retry-After', '5');
    }

    public function test_poll_with_a_negative_offset_starts_at_the_end_of_the_file(): void
    {
        $directory = $this->logDirectory('logcenter-feature-poll-tests');
        $file = $directory.'/poll.log';
        file_put_contents($file, "[2026-05-08 10:00:00] local.ERROR: Old entry\n");
        config()->set('logcenter.viewer.paths', [$directory]);

        $this->getJson('/log-viewer/tail/poll?offset=-1&file='.urlencode($file))
            ->assertOk()
            ->assertExactJson(['entries' => [], 'offset' => filesize($file), 'rotated' => false]);

        file_put_contents($file, "[2026-05-08 10:01:00] local.ERROR: New entry\n", FILE_APPEND);

        $this->getJson('/log-viewer/tail/poll?offset=0&file='.urlencode($file))->assertOk()->assertJsonCount(2, 'entries');
    }
}
