<?php

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailAttachmentStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailErrorCode;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Jobs\ProcessInboundEmailJob;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Tests\Support\HostRecord;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('host_records', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });
});

function addAttachment(InboundEmail $email, array $attributes = []): void
{
    $email->attachments()->create($attributes + [
        'filename' => 'invoice.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/invoice.pdf',
        'content_type' => 'application/pdf',
        'size' => 1234,
    ]);
}

it('casts error codes to the enum on emails and attachments', function (): void {
    $email = InboundEmail::factory()->create(['error_code' => InboundEmailErrorCode::OwnerMissing]);
    addAttachment($email, ['error_code' => 'extraction_failed']);

    expect($email->fresh()->error_code)->toBe(InboundEmailErrorCode::OwnerMissing)
        ->and($email->attachments()->first()->error_code)->toBe(InboundEmailErrorCode::ExtractionFailed);
});

it('flags emails needing attention on every branch, via scope and accessor', function (): void {
    $healthy = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed]);
    $failed = InboundEmail::factory()->failed()->create();
    $coded = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed, 'error_code' => InboundEmailErrorCode::Unexpected]);
    $attachmentCode = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed]);
    addAttachment($attachmentCode, ['error_code' => InboundEmailErrorCode::ExtractionFailed]);
    $attachmentReview = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed]);
    addAttachment($attachmentReview, ['review_reason' => 'Unclear total']);
    $cleanAttachment = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed]);
    addAttachment($cleanAttachment, ['status' => InboundEmailAttachmentStatus::Processed]);

    $expected = [$failed->id, $coded->id, $attachmentCode->id, $attachmentReview->id];

    expect(InboundEmail::query()->needsAttention()->pluck('id')->sort()->values()->all())->toBe($expected);

    foreach ([$healthy, $failed, $coded, $attachmentCode, $attachmentReview, $cleanAttachment] as $email) {
        expect($email->fresh()->needs_attention)->toBe(in_array($email->id, $expected, true))
            ->and($email->fresh()->load('attachments')->needs_attention)->toBe(in_array($email->id, $expected, true));
    }
});

it('excludes duplicates and acknowledged emails from needing attention', function (): void {
    $duplicate = InboundEmail::factory()->create([
        'status' => InboundEmailStatus::Duplicate,
        'error_code' => InboundEmailErrorCode::Unexpected,
    ]);
    $acknowledged = InboundEmail::factory()->failed()->acknowledged()->create();

    expect(InboundEmail::query()->needsAttention()->count())->toBe(0)
        ->and($duplicate->needs_attention)->toBeFalse()
        ->and($acknowledged->needs_attention)->toBeFalse()
        ->and(InboundEmail::query()->acknowledged()->pluck('id')->all())->toBe([$acknowledged->id]);
});

it('acknowledges with a model without touching status or error_code', function (): void {
    $by = HostRecord::create();
    $email = InboundEmail::factory()->failed(InboundEmailErrorCode::ClientNotFound)->create();

    $email->acknowledge($by);

    $fresh = $email->fresh();
    expect($fresh->acknowledged_at)->not->toBeNull()
        ->and($fresh->acknowledgedBy->is($by))->toBeTrue()
        ->and($fresh->status)->toBe(InboundEmailStatus::Failed)
        ->and($fresh->error_code)->toBe(InboundEmailErrorCode::ClientNotFound)
        ->and($fresh->needs_attention)->toBeFalse();
});

it('acknowledges without an actor', function (): void {
    $email = InboundEmail::factory()->failed()->create();

    $email->acknowledge();

    expect($email->fresh()->acknowledged_at)->not->toBeNull()
        ->and($email->fresh()->acknowledgedBy)->toBeNull();
});

it('clears a stale actor when acknowledged without one', function (): void {
    $email = InboundEmail::factory()->failed()->create();
    $email->forceFill([
        'acknowledged_by_type' => HostRecord::class,
        'acknowledged_by_id' => HostRecord::create()->getKey(),
    ])->save();

    expect($email->fresh()->acknowledged_at)->toBeNull()
        ->and($email->fresh()->acknowledged_by_id)->not->toBeNull();

    $email->fresh()->acknowledge();

    $fresh = $email->fresh();

    expect($fresh->acknowledged_at)->not->toBeNull()
        ->and($fresh->acknowledged_by_type)->toBeNull()
        ->and($fresh->acknowledged_by_id)->toBeNull();
});

it('keeps the original acknowledgement when acknowledged again', function (): void {
    $first = HostRecord::create();
    $second = HostRecord::create();
    $email = InboundEmail::factory()->failed()->create();

    $this->travelTo(now()->subHour()->startOfSecond());
    $email->acknowledge($first);
    $original = $email->fresh()->acknowledged_at;
    $this->travelBack();

    $email->fresh()->acknowledge($second);

    $fresh = $email->fresh();
    expect($fresh->acknowledged_at->equalTo($original))->toBeTrue()
        ->and($fresh->acknowledgedBy->is($first))->toBeTrue();
});

it('reprocess clears failure and acknowledgement state and redispatches', function (): void {
    Queue::fake();
    $email = InboundEmail::factory()->failed(InboundEmailErrorCode::ExtractionFailed)->create();
    addAttachment($email, [
        'status' => InboundEmailAttachmentStatus::Failed,
        'review_reason' => 'Unclear',
        'error' => 'boom',
        'error_code' => InboundEmailErrorCode::ExtractionFailed,
    ]);
    $email->acknowledge(HostRecord::create());

    $email->reprocess();

    $fresh = $email->fresh();
    $attachment = $fresh->attachments()->first();
    expect($fresh->status)->toBe(InboundEmailStatus::Received)
        ->and($fresh->error)->toBeNull()
        ->and($fresh->error_code)->toBeNull()
        ->and($fresh->acknowledged_at)->toBeNull()
        ->and($fresh->acknowledged_by_type)->toBeNull()
        ->and($fresh->acknowledged_by_id)->toBeNull()
        ->and($attachment->status)->toBeNull()
        ->and($attachment->review_reason)->toBeNull()
        ->and($attachment->error)->toBeNull()
        ->and($attachment->error_code)->toBeNull()
        ->and($fresh->needs_attention)->toBeFalse();

    Queue::assertPushed(ProcessInboundEmailJob::class, fn ($job) => $job->inboundEmail->is($email));
});

it('reprocess also resets soft-deleted attachments', function (): void {
    Queue::fake();
    $email = InboundEmail::factory()->failed()->create();
    addAttachment($email, ['error_code' => InboundEmailErrorCode::ExtractionFailed]);
    $email->attachments()->first()->delete();

    $email->reprocess();

    expect($email->attachments()->withTrashed()->first()->error_code)->toBeNull();
});

it('reprocess passes the org alias and honours queue config', function (): void {
    Queue::fake();
    config()->set('inbound-email.organization_in_route', true);
    config()->set('inbound-email.queue', 'inbound');
    $email = InboundEmail::factory()->failed()->create(['organization_alias' => 'acme']);

    $email->reprocess();

    Queue::assertPushedOn('inbound', ProcessInboundEmailJob::class, fn ($job) => $job->orgAlias === 'acme');
});
