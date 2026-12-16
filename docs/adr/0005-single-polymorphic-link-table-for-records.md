# Single polymorphic link table replaces per-model morph columns

`InboundEmail` carried two one-to-one morphs (`contactable`, `processable`) and `InboundEmailAttachment` two more (`processable`, `referencable`). A source could point at only one record per role, each role was baked into a column name, and a new role meant a schema change on every table.

We replace them with one table, `inbound_email_records`, where both ends are morphs: the source (an `InboundEmail` or `InboundEmailAttachment`) and the consuming app's record, plus a `relationship` backed by `InboundEmailRecordRelationship` (`created`, `referenced`, `contact`). The result is many-to-many in both directions and is unique per source, record and relationship.

Decisions and trade-offs:

- **Morph on both ends, no foreign keys.** One table serves both source models and any future source needs no schema change. The cost is no referential integrity on the source side; the package removes a source's links when it is force-deleted (attachments cascade at the database level without model events, so the email's observer clears their links too). Soft deletes keep links.
- **`Contact` is a relationship, not a role-specific column.** It only applies to emails; the attachment model exposes no `Contact` methods, but the shared pivot does not enforce that.
- **The API lives on each model, with no shared trait.** `link*`, `unlinkRecord` and the `*Records($class)` readers are idempotent and per-type; `HasInboundEmailRecords` is an optional trait for the consuming app's models to read links back.
- **The package never writes links**, as it never populated the old columns. No tenant column is added: a link inherits its tenant from its source.
- **Migration.** A guarded migration copies existing `processable`, `contactable` and `referencable` values into links, then drops the columns. Its `down()` is lossy when a source has several records of one relationship.
