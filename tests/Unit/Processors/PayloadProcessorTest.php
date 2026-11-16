<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Tests\Unit\Processors;

use Nabafzar\LogCenter\Contracts\PayloadEnricherInterface;
use Nabafzar\LogCenter\DTO\LogPayload;
use Nabafzar\LogCenter\Processors\PayloadProcessor;
use Nabafzar\LogCenter\Tests\TestCase;

final class PayloadProcessorTest extends TestCase
{
    public function test_it_masks_secrets_in_nested_payloads(): void
    {
        $payload = $this->makePayload([
            'message' => 'password=super-secret token: abc123',
            'trace' => 'token=trace-secret',
            'context' => [
                'password' => 'super-secret',
                'nested' => [
                    'api_key' => 'key-123',
                    'visible' => 'kept',
                ],
            ],
            'extra' => [
                'secret' => 'hidden-value',
            ],
            'request' => [
                'body' => [
                    'token' => 'request-token',
                ],
            ],
            'user' => [
                'access_token' => 'user-token',
            ],
            'labels' => [
                'authorization' => 'header-token',
            ],
        ]);

        $processed = (new PayloadProcessor)->process($payload);

        $this->assertStringContainsString('password=******', $processed->message);
        $this->assertStringContainsString('token: ******', $processed->message);
        $this->assertStringContainsString('token=******', $processed->trace ?? '');
        $this->assertSame('******', $processed->context['password']);
        $this->assertSame('******', $processed->context['nested']['api_key']);
        $this->assertSame('kept', $processed->context['nested']['visible']);
        $this->assertSame('******', $processed->extra['secret']);
        $this->assertSame('******', $processed->request['body']['token']);
        $this->assertSame('******', $processed->user['access_token']);
        $this->assertSame('******', $processed->labels['authorization']);
    }

    public function test_it_masks_array_valued_secret_keys(): void
    {
        $payload = $this->makePayload([
            'context' => [
                'token' => ['real-secret', 'another-secret'],
                'headers' => [
                    'authorization' => ['Bearer real-secret'],
                ],
                'visible' => ['kept'],
            ],
        ]);

        $processed = (new PayloadProcessor)->process($payload);

        $this->assertSame('******', $processed->context['token']);
        $this->assertSame('******', $processed->context['headers']['authorization']);
        $this->assertSame(['kept'], $processed->context['visible']);
    }

    public function test_enrichers_run_before_masking(): void
    {
        $enricher = new class implements PayloadEnricherInterface
        {
            public function enrich(LogPayload $payload): LogPayload
            {
                return new LogPayload(
                    level: $payload->level,
                    message: $payload->message,
                    channel: $payload->channel,
                    datetime: $payload->datetime,
                    context: array_merge($payload->context, [
                        'deploy_sha' => 'abc123',
                        'token' => 'should-be-masked',
                    ]),
                );
            }
        };

        $processor = new PayloadProcessor;
        $processor->addEnricher($enricher);

        $processed = $processor->process($this->makePayload([]));

        $this->assertSame('abc123', $processed->context['deploy_sha']);
        $this->assertSame('******', $processed->context['token']);
    }

    public function test_multiple_enrichers_run_in_order(): void
    {
        $log = [];

        $first = new class($log) implements PayloadEnricherInterface
        {
            public function __construct(private array &$log) {}

            public function enrich(LogPayload $payload): LogPayload
            {
                $this->log[] = 'first';

                return new LogPayload(
                    level: $payload->level,
                    message: $payload->message,
                    channel: $payload->channel,
                    datetime: $payload->datetime,
                    extra: ['step' => 'first'],
                );
            }
        };

        $second = new class($log) implements PayloadEnricherInterface
        {
            public function __construct(private array &$log) {}

            public function enrich(LogPayload $payload): LogPayload
            {
                $this->log[] = 'second';

                return new LogPayload(
                    level: $payload->level,
                    message: $payload->message,
                    channel: $payload->channel,
                    datetime: $payload->datetime,
                    extra: array_merge($payload->extra, ['step' => 'second']),
                );
            }
        };

        $processor = new PayloadProcessor;
        $processor->addEnricher($first);
        $processor->addEnricher($second);

        $processed = $processor->process($this->makePayload([]));

        $this->assertSame(['first', 'second'], $log);
        $this->assertSame('second', $processed->extra['step']);
    }

    public function test_it_replaces_invalid_utf8_so_providers_can_encode_the_payload(): void
    {
        $payload = (new PayloadProcessor)->process($this->makePayload([
            'message' => "broken \xB1 bytes",
            'context' => ['note' => "also \xFF broken"],
        ]));

        $this->assertTrue(mb_check_encoding($payload->message, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($payload->context['note'], 'UTF-8'));
        $this->assertNotFalse(json_encode([$payload->message, $payload->context]));
    }

    public function test_it_masks_keys_that_contain_a_sensitive_key(): void
    {
        $payload = (new PayloadProcessor)->process($this->makePayload([
            'request' => ['body' => [
                'current_password' => 'old-secret',
                'new_password' => 'new-secret',
                '_token' => 'csrf-token',
                'client_secret' => 'client-secret',
                'X-Api-Token' => 'api-token',
                'email' => 'user@example.com',
            ]],
        ]));

        $this->assertSame([
            'current_password' => '******',
            'new_password' => '******',
            '_token' => '******',
            'client_secret' => '******',
            'X-Api-Token' => '******',
            'email' => 'user@example.com',
        ], $payload->request['body']);
    }

    public function test_it_masks_the_whole_secret_value_in_text(): void
    {
        $cases = [
            'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc.def' => 'Authorization: Bearer ******',
            'curl -H "Authorization: Basic dXNlcjpwYXNz"' => 'curl -H "Authorization: Basic ******"',
            "password: 'hunter 2' next" => "password: '******' next",
            '{"password":"a \"quoted\" pass","name":"kept"}' => '{"password":"******","name":"kept"}',
            'password=hunter2&x=1' => 'password=******&x=1',
            'token: abc123, other' => 'token: ******, other',
        ];

        $processor = new PayloadProcessor;

        foreach ($cases as $message => $expected) {
            $this->assertSame($expected, $processor->process($this->makePayload(['message' => $message]))->message);
        }
    }

    public function test_it_normalizes_tags_to_a_list_of_valid_strings(): void
    {
        $payload = (new PayloadProcessor)->process($this->makePayload([
            'tags' => ['payments', ['nested'], null, 42, " broken \xB1 ", 'payments', ''],
        ]));

        $this->assertSame(['payments', '42', 'broken ?'], $payload->tags);
    }

    public function test_text_that_defeats_the_quoted_value_pattern_is_still_masked(): void
    {
        $processor = new PayloadProcessor;

        // An unclosed quote followed by backslashes, and a very long quoted
        // value, used to make PCRE give up, and the text went out unmasked.
        $cases = [
            'api_key=sk-live-REAL password="'.str_repeat('\\', 60),
            'api_key=sk-live-REAL password="'.str_repeat('a\\"', 300000).'" end',
        ];

        foreach ($cases as $message) {
            $masked = $processor->process($this->makePayload(['message' => $message, 'trace' => $message]));

            $this->assertStringStartsWith('api_key=****** password=******', $masked->message);
            $this->assertStringNotContainsString('sk-live-REAL', $masked->message);
            $this->assertStringNotContainsString('sk-live-REAL', (string) $masked->trace);
        }
    }

    public function test_an_unclosed_quote_masks_the_rest_of_the_line(): void
    {
        $payload = (new PayloadProcessor)->process($this->makePayload([
            'message' => "token='abc def\nnext line stays",
        ]));

        $this->assertSame("token=******\nnext line stays", $payload->message);
    }

    public function test_it_masks_passwords_inside_urls(): void
    {
        $cases = [
            'SQLSTATE: could not connect to mysql://root:p@ss:w0rd@127.0.0.1:3306/app' => 'SQLSTATE: could not connect to mysql://root:******@127.0.0.1:3306/app',
            'redis://:hunter2@cache:6379 refused' => 'redis://:******@cache:6379 refused',
            'GET http://host:8080/users/a@b.test failed' => 'GET http://host:8080/users/a@b.test failed',
        ];

        $processor = new PayloadProcessor;

        foreach ($cases as $message => $expected) {
            $this->assertSame($expected, $processor->process($this->makePayload(['message' => $message]))->message);
        }

        $context = $processor->process($this->makePayload(['context' => ['dsn' => 'amqp://app:s3cret@mq/vhost']]))->context;

        $this->assertSame('amqp://app:******@mq/vhost', $context['dsn']);
    }

    public function test_a_replacement_with_regex_characters_is_used_literally(): void
    {
        config()->set('logcenter.mask.replacement', '$1\\0[hidden]');

        $payload = (new PayloadProcessor)->process($this->makePayload(['message' => 'see https://u:pw@host/x']));

        $this->assertSame('see https://u:$1\\0[hidden]@host/x', $payload->message);
    }

    public function test_it_caps_very_long_messages_and_traces(): void
    {
        $long = str_repeat('é', 100000);

        $payload = (new PayloadProcessor)->process($this->makePayload(['message' => $long, 'trace' => $long]));

        $this->assertLessThan(70000, strlen($payload->message));
        $this->assertStringEndsWith('... [truncated]', $payload->message);
        $this->assertStringEndsWith('... [truncated]', (string) $payload->trace);
        $this->assertTrue(mb_check_encoding($payload->message, 'UTF-8'));
    }

    public function test_default_keys_cover_common_credential_names(): void
    {
        // The shipped defaults, not the shorter list the test case sets.
        config()->set('logcenter.mask.keys', (require __DIR__.'/../../../config/logcenter.php')['mask']['keys']);

        $context = (new PayloadProcessor)->process($this->makePayload(['context' => [
            'private_key' => 'k', 'aws_credentials' => 'c', 'passwd' => 'p', 'cookie' => 'a=b', 'card_number' => '4111', 'cvv' => '123', 'apikey' => 'x', 'name' => 'kept',
        ]]))->context;

        $this->assertSame('kept', $context['name']);
        unset($context['name']);
        $this->assertSame(['******'], array_values(array_unique($context)));
    }
}
