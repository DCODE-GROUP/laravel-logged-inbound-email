<?php

use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship as Relationship;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailRecord;
use Dcodegroup\LaravelLoggedInboundEmail\Tests\Support\HostRecord;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('host_records', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });

    $this->email = InboundEmail::factory()->create();
    $this->attachment = $this->email->attachments()->create([
        'filename' => 'invoice.pdf',
        'disk' => 'local',
        'path' => 'inbound-email-attachments/1/invoice.pdf',
    ]);
});

function tenantColumns(): void
{
    foreach (['inbound_emails', 'host_records'] as $table) {
        if (! Schema::hasColumn($table, 'tenant_id')) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('tenant_id')->nullable());
        }
    }
}

it('links an inbound email to a record under each relationship', function (): void {
    $record = HostRecord::create(['name' => 'a']);

    $this->email->linkCreated($record);
    $this->email->linkReferenced($record);
    $this->email->linkContact($record);

    expect($this->email->recordLinks)->toHaveCount(3)
        ->and($this->email->createdRecordLinks)->toHaveCount(1)
        ->and($this->email->referencedRecordLinks)->toHaveCount(1)
        ->and($this->email->contactRecordLinks)->toHaveCount(1)
        ->and($this->email->createdRecordLinks->first()->relationship)->toBe(Relationship::Created);
});

it('links an attachment to created and referenced records', function (): void {
    $record = HostRecord::create();

    $this->attachment->linkCreated($record);
    $this->attachment->linkReferenced($record);

    expect($this->attachment->recordLinks)->toHaveCount(2)
        ->and($this->attachment->createdRecordLinks)->toHaveCount(1)
        ->and($this->attachment->referencedRecordLinks)->toHaveCount(1);
});

it('does not offer contact methods on attachments', function (): void {
    expect(method_exists($this->attachment, 'linkContact'))->toBeFalse()
        ->and(method_exists($this->attachment, 'contactRecords'))->toBeFalse()
        ->and(method_exists($this->email, 'linkContact'))->toBeTrue();
});

it('links idempotently and returns the link', function (): void {
    $record = HostRecord::create();

    $first = $this->email->linkReferenced($record);
    $second = $this->email->linkReferenced($record);

    expect($first)->toBeInstanceOf(InboundEmailRecord::class)
        ->and($second->is($first))->toBeTrue()
        ->and(InboundEmailRecord::count())->toBe(1);
});

it('rejects duplicate links at the database level', function (): void {
    $record = HostRecord::create();
    $this->email->linkCreated($record);

    InboundEmailRecord::create([
        'source_type' => $this->email->getMorphClass(),
        'source_id' => $this->email->getKey(),
        'record_type' => $record->getMorphClass(),
        'record_id' => $record->getKey(),
        'relationship' => Relationship::Created,
    ]);
})->throws(QueryException::class);

it('keeps links for an email and its attachment separate even with the same id', function (): void {
    $record = HostRecord::create();

    // email id and attachment id are both 1 here.
    $this->email->linkCreated($record);

    expect($this->attachment->recordLinks)->toHaveCount(0)
        ->and($this->email->recordLinks)->toHaveCount(1);
});

it('reads linked records of a class as an eloquent query', function (): void {
    $created = HostRecord::create(['name' => 'created']);
    $referenced = HostRecord::create(['name' => 'referenced']);
    HostRecord::create(['name' => 'unlinked']);

    $this->email->linkCreated($created);
    $this->email->linkReferenced($referenced);

    expect($this->email->createdRecords(HostRecord::class)->pluck('name')->all())->toBe(['created'])
        ->and($this->email->referencedRecords(HostRecord::class)->pluck('name')->all())->toBe(['referenced'])
        ->and($this->email->contactRecords(HostRecord::class)->count())->toBe(0)
        ->and($this->email->createdRecords(HostRecord::class)->where('name', 'nope')->count())->toBe(0);
});

it('only returns records of the requested class', function (): void {
    $this->email->linkReferenced(InboundEmail::factory()->create());

    expect($this->email->referencedRecords(HostRecord::class)->count())->toBe(0)
        ->and($this->email->referencedRecords(InboundEmail::class)->count())->toBe(1);
});

it('unlinks a record, optionally for one relationship', function (): void {
    $record = HostRecord::create();
    $this->email->linkCreated($record);
    $this->email->linkReferenced($record);

    expect($this->email->unlinkRecord($record, Relationship::Created))->toBe(1)
        ->and($this->email->recordLinks()->count())->toBe(1)
        ->and($this->email->unlinkRecord($record))->toBe(1)
        ->and($this->email->recordLinks()->count())->toBe(0);
});

it('does not unlink other sources', function (): void {
    $record = HostRecord::create();
    $this->email->linkCreated($record);
    $this->attachment->linkCreated($record);

    $this->email->unlinkRecord($record);

    expect($this->attachment->recordLinks()->count())->toBe(1);
});

it('keeps links when a source is soft deleted', function (): void {
    $this->email->linkCreated(HostRecord::create());

    $this->email->delete();

    expect(InboundEmailRecord::count())->toBe(1);
});

it('removes links when an attachment is force deleted', function (): void {
    $record = HostRecord::create();
    $this->attachment->linkCreated($record);
    $this->email->linkCreated($record);

    $this->attachment->forceDelete();

    expect(InboundEmailRecord::count())->toBe(1)
        ->and(InboundEmailRecord::first()->source_type)->toBe($this->email->getMorphClass());
});

it('removes email and attachment links when an email is force deleted', function (): void {
    $record = HostRecord::create();
    $this->attachment->linkReferenced($record);
    $this->email->linkContact($record);
    $other = InboundEmail::factory()->create();
    $other->linkContact($record);

    $this->email->forceDelete();

    expect(InboundEmailRecord::count())->toBe(1)
        ->and(InboundEmailRecord::first()->source_id)->toBe($other->getKey());
});

it('exposes linked emails and attachments from a record through the trait', function (): void {
    $record = HostRecord::create();
    $this->email->linkCreated($record);
    $this->attachment->linkReferenced($record);
    $other = InboundEmail::factory()->create();
    $other->linkContact($record);

    expect($record->inboundEmails)->toHaveCount(2)
        ->and($record->inboundEmails(Relationship::Created)->get()->pluck('id')->all())->toBe([$this->email->id])
        ->and($record->inboundEmails(Relationship::Contact)->get()->pluck('id')->all())->toBe([$other->id])
        ->and($record->inboundEmailAttachments)->toHaveCount(1)
        ->and($record->inboundEmailAttachments(Relationship::Referenced)->count())->toBe(1)
        ->and($record->inboundEmailAttachments(Relationship::Created)->count())->toBe(0)
        ->and($record->inboundEmails->first()->pivot->relationship)->toBeInstanceOf(Relationship::class);
});

it('does not mix emails and attachments that share an id in the trait relations', function (): void {
    $record = HostRecord::create();
    $this->attachment->linkCreated($record);

    expect($record->inboundEmails)->toHaveCount(0)
        ->and($record->inboundEmailAttachments)->toHaveCount(1);
});

it('refuses to link a record from another tenant when multi-tenancy is enabled', function (): void {
    config(['inbound-email.multi_tenant_enabled' => true]);

    tenantColumns();
    $this->email->update(['tenant_id' => 1]);

    $other = HostRecord::create(['tenant_id' => 2]);
    $same = HostRecord::create(['tenant_id' => 1]);

    expect(fn () => $this->email->linkCreated($other))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->attachment->linkReferenced($other))->toThrow(InvalidArgumentException::class)
        ->and($this->email->linkCreated($same)->record_id)->toBe($same->getKey());
});

it('refuses a record with no tenant column when multi-tenancy is enabled', function (): void {
    config(['inbound-email.multi_tenant_enabled' => true]);

    expect(fn () => $this->email->linkCreated(HostRecord::create()))->toThrow(InvalidArgumentException::class)
        ->and(InboundEmailRecord::count())->toBe(0);
});

it('allows linking when both source and record have no tenant', function (): void {
    config(['inbound-email.multi_tenant_enabled' => true]);

    tenantColumns();

    $record = HostRecord::create();

    expect($this->email->linkCreated($record))->toBeInstanceOf(InboundEmailRecord::class);
});

it('validates links created directly on the pivot', function (): void {
    $record = HostRecord::create();

    expect(fn () => InboundEmailRecord::create([
        'source_type' => $this->attachment->getMorphClass(),
        'source_id' => $this->attachment->getKey(),
        'record_type' => $record->getMorphClass(),
        'record_id' => $record->getKey(),
        'relationship' => Relationship::Contact->value,
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => InboundEmailRecord::create([
            'source_type' => 'missing',
            'source_id' => 1,
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'relationship' => Relationship::Created->value,
        ]))->toThrow(InvalidArgumentException::class)
        ->and(InboundEmailRecord::count())->toBe(0);
});

it('removes links when a source tenant changes, but not on first assignment', function (): void {
    tenantColumns();
    config(['inbound-email.multi_tenant_enabled' => true]);

    $email = InboundEmail::factory()->create();
    $attachment = $email->attachments()->create(['filename' => 'a.pdf', 'disk' => 'local', 'path' => 'a.pdf']);
    $record = HostRecord::create();

    $email->linkCreated($record);
    $attachment->linkReferenced($record);

    $email->update(['tenant_id' => 1]);
    expect(InboundEmailRecord::count())->toBe(2);

    $email->update(['tenant_id' => 2]);
    expect(InboundEmailRecord::count())->toBe(0);
});

it('does not check tenancy when multi-tenancy is disabled', function (): void {
    tenantColumns();
    $this->email->update(['tenant_id' => 1]);

    $record = HostRecord::create(['tenant_id' => 2]);

    expect($this->email->linkCreated($record))->toBeInstanceOf(InboundEmailRecord::class);
});

it('rejects a reader class that is not an Eloquent model', function (): void {
    expect(fn () => $this->email->createdRecords(stdClass::class))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->attachment->referencedRecords(stdClass::class))->toThrow(InvalidArgumentException::class);
});

it('removes a record\'s links when its tenant changes, but not on first assignment', function (): void {
    tenantColumns();
    config(['inbound-email.multi_tenant_enabled' => true]);

    $record = HostRecord::create();
    $this->email->linkCreated($record);

    $record->update(['tenant_id' => 1]);
    expect(InboundEmailRecord::count())->toBe(1);

    $this->email->update(['tenant_id' => 1]);
    $record->update(['tenant_id' => 2]);
    expect(InboundEmailRecord::count())->toBe(0);
});

it('removes a record\'s links when it is deleted', function (): void {
    $record = HostRecord::create();
    $this->email->linkCreated($record);
    $this->attachment->linkReferenced($record);

    $record->delete();

    expect(InboundEmailRecord::count())->toBe(0);
});
