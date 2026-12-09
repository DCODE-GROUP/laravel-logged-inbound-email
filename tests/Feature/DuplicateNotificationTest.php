<?php

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Jobs\ProcessInboundEmailJob;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Illuminate\Support\Facades\Bus;

function mailgunPost($test, string $messageId, string $token = 'tok'): void
{
    $ts = (string) time();

    $test->post('/webhooks/inbound/mailgun', [
        'timestamp' => $ts,
        'token' => $token,
        'signature' => hash_hmac('sha256', $ts.$token, 'test-mailgun-key'),
        'subject' => 'Hello',
        'from' => 'from@example.com',
        'sender' => 'from@example.com',
        'recipient' => 'to@example.com',
        'body-plain' => 'Test body',
        'Message-Id' => $messageId,
    ])->assertOk();
}

it('records a repeat notification as duplicate and dispatches once', function (): void {
    Bus::fake();

    mailgunPost($this, '<a@example.com>', 'one');
    mailgunPost($this, '<a@example.com>', 'two');

    Bus::assertDispatchedTimes(ProcessInboundEmailJob::class, 1);
    expect(InboundEmail::count())->toBe(2);
    expect(InboundEmail::where('status', InboundEmailStatus::Duplicate)->count())->toBe(1);
    expect(InboundEmail::where('status', InboundEmailStatus::Received)->count())->toBe(1);
});

it('treats different message ids as distinct', function (): void {
    Bus::fake();

    mailgunPost($this, '<a@example.com>', 'one');
    mailgunPost($this, '<b@example.com>', 'two');

    Bus::assertDispatchedTimes(ProcessInboundEmailJob::class, 2);
});

it('reprocesses a retry when the earlier attempt failed', function (): void {
    Bus::fake();

    mailgunPost($this, '<a@example.com>', 'one');
    InboundEmail::query()->update(['status' => InboundEmailStatus::Failed]);
    mailgunPost($this, '<a@example.com>', 'two');

    Bus::assertDispatchedTimes(ProcessInboundEmailJob::class, 2);
});

it('does not deduplicate when disabled', function (): void {
    config(['inbound-email.deduplicate' => false]);
    Bus::fake();

    mailgunPost($this, '<a@example.com>', 'one');
    mailgunPost($this, '<a@example.com>', 'two');

    Bus::assertDispatchedTimes(ProcessInboundEmailJob::class, 2);
});
