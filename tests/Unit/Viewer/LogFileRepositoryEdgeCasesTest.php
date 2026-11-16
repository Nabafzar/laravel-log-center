<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Tests\Unit\Viewer;

use Illuminate\Support\Collection;
use Nabafzar\LogCenter\Tests\TestCase;
use Nabafzar\LogCenter\Viewer\LogFileRepository;

final class LogFileRepositoryEdgeCasesTest extends TestCase
{
    public function test_it_returns_no_entries_for_missing_files(): void
    {
        $repository = new LogFileRepository;

        $entries = $repository->entries(storage_path('logs/does-not-exist.log'));

        $this->assertInstanceOf(Collection::class, $entries);
        $this->assertCount(0, $entries);
    }

    public function test_it_returns_no_entries_for_empty_files_and_keeps_continuation_lines_with_the_previous_entry(): void
    {
        $directory = storage_path('logs/logcenter-edge-tests');

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $emptyFile = $directory.'/empty.log';
        file_put_contents($emptyFile, '');

        $continuationFile = $directory.'/continuation.log';
        file_put_contents($continuationFile, <<<'LOG'
[2026-05-08 10:00:00] local.ERROR: First failure
Continuation line
Orphan stack line
[2026-05-08 10:05:00] local.INFO: Job finished
LOG);

        config()->set('logcenter.viewer.paths', [$directory]);

        $repository = new LogFileRepository;

        $this->assertCount(0, $repository->entries($emptyFile));

        $entries = $repository->entries($continuationFile);

        $this->assertCount(2, $entries);
        $this->assertStringContainsString('Continuation line', $entries[0]['content']);
        $this->assertStringContainsString('Orphan stack line', $entries[0]['content']);
        $this->assertSame('Job finished', $entries[1]['message']);
    }

    public function test_live_tail_does_not_resend_an_entry_that_was_already_complete(): void
    {
        [$file, $repository] = $this->tailFixture("[2026-05-08 10:00:00] local.ERROR: First\n");
        $offset = filesize($file);

        file_put_contents($file, "[2026-05-08 10:00:05] local.INFO: Second\n", FILE_APPEND);
        $result = $repository->tailFrom($file, $offset);

        $this->assertSame(['Second'], array_column($result['entries'], 'message'));
        $this->assertSame(filesize($file), $result['offset']);
    }

    public function test_live_tail_completes_an_entry_whose_stack_trace_arrived_later(): void
    {
        [$file, $repository] = $this->tailFixture("[2026-05-08 10:00:00] local.ERROR: Boom\n");
        $offset = filesize($file);

        file_put_contents($file, "#0 /app/Foo.php(10): bar()\n#1 {main}\n[2026-05-08 10:00:05] local.INFO: Next\n", FILE_APPEND);
        $result = $repository->tailFrom($file, $offset);

        $this->assertSame(['Boom', 'Next'], array_column($result['entries'], 'message'));
        $this->assertSame(3, $result['entries'][0]['line_count']);
    }

    /**
     * @return array{0: string, 1: LogFileRepository}
     */
    private function tailFixture(string $contents): array
    {
        $directory = storage_path('logs/logcenter-tail-tests');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $file = $directory.'/tail.log';
        file_put_contents($file, $contents);
        config()->set('logcenter.viewer.paths', [$directory]);

        return [$file, new LogFileRepository];
    }

    public function test_one_tail_call_reads_only_the_newest_part_of_a_large_file(): void
    {
        $directory = storage_path('logs/logcenter-edge-tests');
        @mkdir($directory, 0777, true);
        $file = $directory.'/large.log';

        $lines = [];
        for ($i = 0; $i < 30000; $i++) {
            $lines[] = '[2026-05-08 10:00:00] local.ERROR: Entry '.$i.' '.str_repeat('x', 80);
        }
        file_put_contents($file, implode("\n", $lines)."\n");
        config()->set('logcenter.viewer.paths', [$directory]);
        config()->set('logcenter.viewer.max_file_size', 1024);

        $size = filesize($file);
        $this->assertGreaterThan(3 * 1024 * 1024, $size);

        $result = (new LogFileRepository)->tailFrom($file, 0);

        $this->assertTrue($result['skipped']);
        $this->assertSame($size, $result['offset']);
        $this->assertLessThan(25000, count($result['entries']));
        $this->assertSame('Entry 29999 '.str_repeat('x', 80), end($result['entries'])['message']);
        // The chunk starts mid-line; the partial line must not become an entry.
        $this->assertMatchesRegularExpression('/^Entry \d+ x{80}$/', $result['entries'][0]['message']);

        @unlink($file);
    }

    public function test_stream_wrapper_and_null_byte_paths_are_never_opened(): void
    {
        $repository = new LogFileRepository;

        foreach (['ftp://127.0.0.1/laravel.log', 'phar:///tmp/x.phar/laravel.log', "laravel.log\0.txt", 'php://filter/resource=/etc/passwd'] as $file) {
            $this->assertNull($repository->path($file));
            $this->assertSame(['entries' => [], 'offset' => 0, 'rotated' => false], $repository->tailFrom($file, 0));
        }
    }
}
