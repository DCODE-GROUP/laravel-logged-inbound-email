<?php

use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function migrationStub(): object
{
    return include __DIR__.'/../../../database/migrations/migrate_and_drop_inbound_email_morphs.php.stub';
}

function addLegacyColumns(bool $attachments = true): void
{
    Schema::table('inbound_emails', function (Blueprint $table) {
        $table->nullableMorphs('contactable');
        $table->nullableMorphs('processable');
    });

    if ($attachments) {
        Schema::table('inbound_email_attachments', function (Blueprint $table) {
            $table->nullableMorphs('processable');
            $table->nullableMorphs('referencable', 'inbound_email_attachments_referencable_index');
        });
    }
}

function seedLegacy(): array
{
    $withAll = InboundEmail::factory()->create();
    $withNone = InboundEmail::factory()->create();
    $halfSet = InboundEmail::factory()->create();

    $attachment = $withAll->attachments()->create(['filename' => 'a.pdf', 'disk' => 'local', 'path' => 'a.pdf']);
    $bare = $withAll->attachments()->create(['filename' => 'b.pdf', 'disk' => 'local', 'path' => 'b.pdf']);

    DB::table('inbound_emails')->where('id', $withAll->id)->update([
        'contactable_type' => 'App\\Contact', 'contactable_id' => 11,
        'processable_type' => 'App\\Order', 'processable_id' => 22,
    ]);
    // Type without id must not be copied.
    DB::table('inbound_emails')->where('id', $halfSet->id)->update(['contactable_type' => 'App\\Contact']);

    DB::table('inbound_email_attachments')->where('id', $attachment->id)->update([
        'processable_type' => 'App\\Order', 'processable_id' => 33,
        'referencable_type' => 'App\\Job', 'referencable_id' => 44,
    ]);

    return compact('withAll', 'withNone', 'halfSet', 'attachment', 'bare');
}

function links(): array
{
    return DB::table('inbound_email_records')->orderBy('id')->get()
        ->map(fn ($l) => [class_basename($l->source_type), (int) $l->source_id, $l->record_type, (int) $l->record_id, $l->relationship])
        ->all();
}

beforeEach(function (): void {
    // The workbench migrations already dropped the legacy columns; put them back.
    addLegacyColumns();
});

it('copies legacy morph values into links before dropping the columns', function (): void {
    $rows = seedLegacy();

    migrationStub()->up();

    expect(links())->toEqualCanonicalizing([
        ['InboundEmail', $rows['withAll']->id, 'App\\Order', 22, 'created'],
        ['InboundEmail', $rows['withAll']->id, 'App\\Contact', 11, 'contact'],
        ['InboundEmailAttachment', $rows['attachment']->id, 'App\\Order', 33, 'created'],
        ['InboundEmailAttachment', $rows['attachment']->id, 'App\\Job', 44, 'referenced'],
    ]);

    foreach (['contactable', 'processable'] as $column) {
        expect(Schema::hasColumn('inbound_emails', $column.'_type'))->toBeFalse()
            ->and(Schema::hasColumn('inbound_emails', $column.'_id'))->toBeFalse();
    }
    foreach (['processable', 'referencable'] as $column) {
        expect(Schema::hasColumn('inbound_email_attachments', $column.'_type'))->toBeFalse()
            ->and(Schema::hasColumn('inbound_email_attachments', $column.'_id'))->toBeFalse();
    }
});

it('copies rows of soft-deleted sources', function (): void {
    $rows = seedLegacy();
    $rows['withAll']->delete();

    migrationStub()->up();

    expect(links())->toHaveCount(4);
});

it('exposes migrated links through the model api', function (): void {
    $rows = seedLegacy();

    migrationStub()->up();

    expect($rows['withAll']->fresh()->createdRecordLinks()->count())->toBe(1)
        ->and($rows['withAll']->fresh()->contactRecordLinks()->first()->record_id)->toBe(11)
        ->and($rows['attachment']->fresh()->referencedRecordLinks()->first()->record_type)->toBe('App\\Job');
});

it('runs cleanly when the unreleased attachment columns were never added', function (): void {
    Schema::table('inbound_email_attachments', function (Blueprint $table) {
        $table->dropMorphs('referencable', 'inbound_email_attachments_referencable_index');
        $table->dropMorphs('processable');
    });
    $email = InboundEmail::factory()->create();
    DB::table('inbound_emails')->where('id', $email->id)->update([
        'processable_type' => 'App\\Order', 'processable_id' => 5,
    ]);

    migrationStub()->up();

    expect(links())->toBe([['InboundEmail', $email->id, 'App\\Order', 5, 'created']]);
});

it('runs cleanly when no legacy columns exist', function (): void {
    migrationStub()->up();

    expect(fn () => migrationStub()->up())->not->toThrow(Throwable::class)
        ->and(links())->toBe([]);
});

it('restores the columns and the earliest link per relationship on rollback', function (): void {
    $rows = seedLegacy();
    migrationStub()->up();

    // A second created link on the same email: the earliest must win.
    $rows['withAll']->linkCreated(new class extends Model
    {
        protected $table = 'x';

        public $exists = true;

        public function getKey(): int
        {
            return 99;
        }

        public function getMorphClass(): string
        {
            return 'App\\Later';
        }
    });

    migrationStub()->down();

    $email = DB::table('inbound_emails')->where('id', $rows['withAll']->id)->first();
    $attachment = DB::table('inbound_email_attachments')->where('id', $rows['attachment']->id)->first();

    expect($email->processable_type)->toBe('App\\Order')
        ->and((int) $email->processable_id)->toBe(22)
        ->and($email->contactable_type)->toBe('App\\Contact')
        ->and((int) $attachment->processable_id)->toBe(33)
        ->and($attachment->referencable_type)->toBe('App\\Job')
        ->and((int) $attachment->referencable_id)->toBe(44)
        ->and(DB::table('inbound_emails')->where('id', $rows['withNone']->id)->value('processable_type'))->toBeNull();
});

it('can run up again after a rollback without colliding with the unique link index', function (): void {
    seedLegacy();

    migrationStub()->up();
    migrationStub()->down();
    migrationStub()->up();

    expect(links())->not->toBeEmpty();
});
