<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Tests\Unit\CircuitBreaker;

use Illuminate\Support\Facades\Http;
use Nabafzar\LogCenter\CircuitBreaker\CircuitBreaker;
use Nabafzar\LogCenter\Facades\LogCenter;
use Nabafzar\LogCenter\Services\LogDispatcher;
use Nabafzar\LogCenter\Tests\TestCase;

final class CircuitBreakerTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('logcenter.default', 'telegram');
        $app['config']->set('logcenter.drivers.telegram.token', 'test-token');
        $app['config']->set('logcenter.drivers.telegram.chat_id', '123');
        $app['config']->set('logcenter.circuit_breaker.threshold', 3);
    }

    public function test_it_stops_calling_a_driver_that_keeps_failing(): void
    {
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 3; $i++) {
            $this->assertArrayNotHasKey('circuit_open', $dispatcher->sendNow($this->makePayload())->meta);
        }

        $result = $dispatcher->sendNow($this->makePayload());

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->retryable);
        $this->assertTrue($result->meta['circuit_open']);
        Http::assertSentCount(3);
    }

    public function test_the_fallback_still_runs_while_the_primary_is_paused(): void
    {
        config()->set('logcenter.fallback', 'null');
        Http::fake(['*' => Http::response(['ok' => false], 503)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 5; $i++) {
            $result = $dispatcher->sendNow($this->makePayload());

            $this->assertTrue($result->isSuccess());
            $this->assertSame('null', $result->driver);
        }

        Http::assertSentCount(3);
    }

    public function test_it_sends_again_after_the_cooldown(): void
    {
        config()->set('logcenter.circuit_breaker.cooldown', 30);
        Http::fake(['*' => Http::sequence()
            ->push(['ok' => false], 500)
            ->push(['ok' => false], 500)
            ->push(['ok' => false], 500)
            ->push(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 4; $i++) {
            $this->assertTrue($dispatcher->sendNow($this->makePayload())->isFailure());
        }

        $this->travel(31)->seconds();

        $this->assertTrue($dispatcher->sendNow($this->makePayload())->isSuccess());
    }

    public function test_configuration_errors_do_not_pause_the_driver(): void
    {
        // 4xx is not retryable: one rejected message must not block the next.
        Http::fake(['*' => Http::response(['ok' => false], 400)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 6; $i++) {
            $dispatcher->sendNow($this->makePayload());
        }

        Http::assertSentCount(6);
        $this->assertFalse($this->app->make(CircuitBreaker::class)->isOpen('telegram'));
    }

    public function test_it_can_be_turned_off(): void
    {
        config()->set('logcenter.circuit_breaker.enabled', false);
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 6; $i++) {
            $dispatcher->sendNow($this->makePayload());
        }

        Http::assertSentCount(6);
    }

    public function test_a_cache_outage_keeps_sending(): void
    {
        config()->set('logcenter.circuit_breaker.store', 'redis');
        config()->set('database.redis.client', 'missing');
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 5; $i++) {
            $this->assertArrayNotHasKey('circuit_open', $dispatcher->sendNow($this->makePayload())->meta);
        }

        Http::assertSentCount(5);
    }

    public function test_reset_closes_the_circuit_and_the_test_command_uses_it(): void
    {
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $dispatcher = $this->app->make(LogDispatcher::class);
        $breaker = $this->app->make(CircuitBreaker::class);

        for ($i = 0; $i < 3; $i++) {
            $dispatcher->sendNow($this->makePayload());
        }

        $this->assertTrue($breaker->isOpen('telegram'));

        $this->artisan('logcenter:test-log')->assertFailed();

        // The command reached the provider instead of being skipped.
        Http::assertSentCount(4);
    }

    public function test_the_fake_turns_the_breaker_off(): void
    {
        $fake = LogCenter::fake()->failing('telegram');
        $dispatcher = $this->app->make(LogDispatcher::class);

        for ($i = 0; $i < 6; $i++) {
            $result = $dispatcher->sendNow($this->makePayload());

            $this->assertSame('Log Center fake: sending is set to fail.', $result->errorMessage);
        }

        $fake->assertNothingSent();
    }
}
