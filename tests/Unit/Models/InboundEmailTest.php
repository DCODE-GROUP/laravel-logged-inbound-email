<?php

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailAttachmentStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;

it('transitions status via plain attribute assignment', function (): void {
    $inboundEmail = InboundEmail::factory()->create(['status' => InboundEmailStatus::Received]);

    $inboundEmail->update(['status' => InboundEmailStatus::Processing]);

    expect($inboundEmail->fresh()->status)->toBe(InboundEmailStatus::Processing);
});

it('sets error alongside a failed status', function (): void {
    $inboundEmail = InboundEmail::factory()->create(['status' => InboundEmailStatus::Processing]);

    $inboundEmail->update([
        'status' => InboundEmailStatus::Failed,
        'error' => 'something went wrong',
    ]);

    $fresh = $inboundEmail->fresh();

    expect($fresh->status)->toBe(InboundEmailStatus::Failed)
        ->and($fresh->error)->toBe('something went wrong');
});

it('cascades soft deletes to attachments', function (): void {
    $inboundEmail = InboundEmail::factory()->create();

    $attachment = $inboundEmail->attachments()->create([
        'filename' => 'invoice.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/invoice.pdf',
        'content_type' => 'application/pdf',
        'size' => 1234,
    ]);

    $inboundEmail->delete();

    $this->assertSoftDeleted($inboundEmail);
    $this->assertSoftDeleted($attachment);

    expect(InboundEmailAttachment::find($attachment->id))->toBeNull()
        ->and(InboundEmailAttachment::withTrashed()->find($attachment->id)->deleted_at)->not->toBeNull();
});

it('does not run the soft delete cascade twice when force deleting', function (): void {
    $inboundEmail = InboundEmail::factory()->create();

    $inboundEmail->attachments()->create([
        'filename' => 'invoice.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/invoice.pdf',
        'content_type' => 'application/pdf',
        'size' => 1234,
    ]);

    $inboundEmail->forceDelete();

    $this->assertDatabaseCount('inbound_emails', 0);
});

it('defaults a new attachment to pending status', function (): void {
    $inboundEmail = InboundEmail::factory()->create();

    $attachment = $inboundEmail->attachments()->create([
        'filename' => 'invoice.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/invoice.pdf',
    ]);

    expect($attachment->fresh()->status)->toBe(InboundEmailAttachmentStatus::Pending)
        ->and($attachment->fresh()->review_reason)->toBeNull()
        ->and($attachment->fresh()->error)->toBeNull()
        ->and($attachment->fresh()->processable)->toBeNull();
});

it('records processing outcome, review reason and processable link on an attachment', function (): void {
    $inboundEmail = InboundEmail::factory()->create();
    $related = InboundEmail::factory()->create();

    $attachment = $inboundEmail->attachments()->create([
        'filename' => 'order.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/order.pdf',
    ]);

    $attachment->update([
        'status' => InboundEmailAttachmentStatus::Processed,
        'review_reason' => 'No match found.',
        'processable_type' => $related->getMorphClass(),
        'processable_id' => $related->getKey(),
    ]);

    $fresh = $attachment->fresh();

    expect($fresh->status)->toBe(InboundEmailAttachmentStatus::Processed)
        ->and($fresh->review_reason)->toBe('No match found.')
        ->and($fresh->processable->is($related))->toBeTrue();

    $attachment->update(['status' => InboundEmailAttachmentStatus::Failed, 'error' => 'boom']);

    expect($attachment->fresh()->error)->toBe('boom');
});
