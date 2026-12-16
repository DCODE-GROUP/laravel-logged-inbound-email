# Inbound email record links

## Problem Statement

A host app needs to relate inbound emails and their attachments to its own records: records they created, records they reference, and (for emails) the sender's contact record. Today this is done with one-to-one morph columns scattered across two tables (`contactable` and `processable` on emails, `processable` and `referencable` on attachments). A source can only point at one record per role, the roles are encoded in column names, and adding a role means a schema change on each table.

## Solution

Replace the per-model morph columns with a single polymorphic many-to-many link table. Each row links a source (an inbound email or an inbound email attachment) to a host-app record with a relationship type: Created, Referenced or Contact. Existing data is copied into the new table before the old columns are dropped. The package never writes links; the host app does, through a small API on each model.

## User Stories

1. As a host-app developer, I want to link an inbound email to a record it created, so that I can trace which business record came from which email.
2. As a host-app developer, I want to link an inbound email to several records it references, so that one email can relate to many records.
3. As a host-app developer, I want to link an inbound email to its sender's contact record, so that I can find a contact's emails.
4. As a host-app developer, I want to link an attachment to a record it created, so that I can trace records produced from a specific file.
5. As a host-app developer, I want to link an attachment to records it references, so that one file can relate to many records.
6. As a host-app developer, I want linking to be idempotent, so that retried jobs do not create duplicate links.
7. As a host-app developer, I want to link the same record to the same source under different relationship types, so that a record can be both referenced and created.
8. As a host-app developer, I want to unlink a record from a source, optionally for one relationship type, so that I can correct mistaken links.
9. As a host-app developer, I want to read the records linked to a source for a given model class and relationship, as an Eloquent query, so that I can filter, paginate and eager load.
10. As a host-app developer, I want an optional trait on my models that exposes the inbound emails and attachments linked to a record, so that I can navigate from a record back to its emails.
11. As a host-app developer, I want to filter those inverse relations by relationship type, so that I can ask only for emails that created a record.
12. As a host-app developer, I want attachments to have no Contact methods, so that the API only offers meaningful relationships.
13. As a package maintainer, I want one table for all links, so that new source models need no new columns.
14. As a package maintainer, I want the relationship stored as a backed enum, so that allowed values are explicit.
15. As a package maintainer, I want a unique constraint per source, record and relationship, so that duplicates are impossible at the database level.
16. As a package maintainer, I want the index name to stay within MySQL's 64-character limit, so that the migration runs on MySQL.
17. As a package maintainer, I want links removed when a source is force-deleted, so that no orphan rows remain.
18. As an existing-install operator, I want existing morph values copied into link rows before columns are dropped, so that no relationship data is lost.
19. As an existing-install operator, I want the migration to be safe whether or not I ran the unreleased attachment migration, so that upgrades do not fail.
20. As an existing-install operator, I want a documented rollback, with its lossy case stated, so that I know what reverting costs.
21. As an existing-install operator, I want an upgrade note in the changelog marking the breaking change, so that I know to publish and run the new migrations.
22. As a package maintainer, I want the package itself never to create links, so that host-app semantics stay in the host app.
23. As a multi-tenant host app, I want links to inherit tenancy from their source, so that no second tenant column can disagree.

## Implementation Decisions

- New table `inbound_email_records`: `id`, `source_type`, `source_id`, `record_type`, `record_id`, `relationship` (string), timestamps. Both ends are morphs; there are no foreign keys. The pivot has no tenant column, soft deletes or metadata.
- Unique index on (source_type, source_id, record_type, record_id, relationship) with an explicit short name for the MySQL 64-character limit.
- New backed enum `InboundEmailRecordRelationship` with cases Created, Referenced, Contact.
- New `MorphPivot` model `InboundEmailRecord` with the enum cast. It does not validate which source may take which relationship; the per-model API enforces that.
- No shared trait; relations and methods live directly on each source model.
  - Both `InboundEmail` and `InboundEmailAttachment`: `recordLinks()`, `createdRecordLinks()`, `referencedRecordLinks()`, `linkCreated(record)`, `linkReferenced(record)`, `createdRecords(class)`, `referencedRecords(class)`, `unlinkRecord(record, ?relationship)`.
  - `InboundEmail` only: `contactRecordLinks()`, `linkContact(record)`, `contactRecords(class)`.
  - `link*` methods are idempotent and return the pivot. The `*Records(class)` readers return an Eloquent query on the given class through the pivot. `unlinkRecord` is a single method, not one per type.
- Force-deleting a source deletes its links. Soft-deleting leaves them.
- Remove the old `processable()`, `contactable()` and `referencable()` relations and docblock properties from both models.
- Optional consumer trait `HasInboundEmailRecords`: `inboundEmails()` and `inboundEmailAttachments()` as `morphToMany` relations constrained with `wherePivot('source_type', …)` and `using(InboundEmailRecord)`, each with an optional relationship filter. Host models opt in.
- The package and `InboundEmailRecorder` never create links.
- Migrations, as stubs with workbench copies and registration in the service provider:
  1. Edit the unreleased `add_processing_columns…` attachment stub so it no longer adds `processable` or `referencable`. `status`, `error` and `review_reason` remain.
  2. Add `create_inbound_email_records_table`.
  3. Add `migrate_and_drop_inbound_email_morphs`, ordered after step 2, with every column access guarded by `Schema::hasColumn`. It copies with a chunked insert-select, only where both type and id are non-null, then drops the columns and their indexes:
     - `inbound_emails.processable` becomes Created.
     - `inbound_emails.contactable` becomes Contact.
     - `inbound_email_attachments.processable` becomes Created.
     - `inbound_email_attachments.referencable` becomes Referenced.
  4. `down()` of step 3 re-adds the columns and copies back the first matching link per relationship. This is lossy when a source has several records of one type; the docblock states it.
- Copy SQL must be portable across MySQL, Postgres and SQLite.
- Docs: add "Record link" and the three relationship types to `CONTEXT.md`; add ADR 0005, "Single polymorphic link table replaces per-model morph columns"; update the README; add a CHANGELOG entry marking the column drops as breaking, with an upgrade note (publish and run the new migrations).

## Testing Decisions

- Good tests assert external behaviour (rows, query results, schema state), not implementation details.
- Seam 1, model API: extend the existing Eloquent-model seam (`tests/Unit/Models/InboundEmailTest.php` style) on the testbench SQLite database, using `InboundEmail`, `InboundEmailAttachment` and a stub host model. Cover link, unlink, readers, idempotency, one record under multiple relationships, force-delete cleanup, Contact absent on attachments, and the consumer trait with its relationship filter.
- Seam 2, migration (new): build the legacy schema with the four old morph columns, seed rows including null-type and null-id rows, run the copy-then-drop migration, and assert the links exist, null rows are skipped, the columns are gone, and `down()` restores them. Also assert the migration runs cleanly when the unreleased attachment columns were never added.
- No end-to-end webhook test for links, because the package never writes them.
- Prior art: the existing Pest model tests and the provider-specific feature tests on testbench.

## Out of Scope

- The package creating links automatically.
- A tenant column on the link table.
- Pivot metadata, soft deletes or a created-by user.
- Foreign-key integrity on the source side.
- Validation on the pivot model of which source may take which relationship.
- Additional relationship types or source models beyond the two above.
- Any change to `status`, `error` or `review_reason` on attachments.

## Further Notes

- The `InboundEmail` morph columns are in the base create migration and have probably shipped, so the copy-then-drop migration is required for existing installs. The attachment `processable` and `referencable` columns are unreleased.
- Confirm `CONTEXT.md` has no naming conflict with "Record link" before finalizing.
- Draft only: not published to Kanopi, at the user's request.
