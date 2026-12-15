# Laravel Logged Inbound Email

Receives inbound email webhooks from multiple providers, verifies and normalizes them, and hands the result to the consuming application for processing — while durably logging every received email as an Eloquent record.

## Language

**InboundMessage**:
The immutable, provider-agnostic value object built from a verified inbound webhook request within a single request cycle. Carries parsed envelope/body/attachment data for hand-off to the consuming app's queued job. Not persisted by itself.
_Avoid_: Email, message, payload

**InboundEmail**:
The Eloquent model that durably records a received inbound email: both the raw webhook receipt and its processing lifecycle. Combines what the upstream `trady` project splits into a generic `Webhook` model (raw payload + status) and a separate `InboundEmail` model (parsed fields + relations). Created by the package from an `InboundMessage`; the app advances its status and attaches it to its own domain records via `contactable`/`processable`.
_Avoid_: Webhook, log entry

**InboundEmail status**:
The processing lifecycle of an `InboundEmail` record: Pending → Receiving → Received → Processing → Processed, or Failed, or Duplicate. `Duplicate` is set by the package when a webhook repeats a provider message ID already accepted (same provider and organization alias, earlier row not Failed): the row is kept for audit, never dispatched, and the response is still 200 (disable with `deduplicate`). One row is created per webhook and updated in place as it advances — never one row per transition. Tenant-policy rejections (unrecognized provider, disallowed tenant) are never recorded at all; the row only starts existing once tenant policy has already passed. A provider handler's signature verification failure *does* land on that row as `Failed`, with `error` set to `"Verification failed"` — the row exists first, verification runs against it, and failure is recorded rather than the request being dropped with no trace. A failure *after* verification (e.g. malformed MIME during parsing, or the app's job setting the status directly) lands on that same row as `Failed`, with `error` recording why.

**InboundEmailAttachment**:
A file attached to an inbound email, persisted to a configurable filesystem disk and linked to its parent `InboundEmail`. The attachment's content lives only on disk; `InboundEmail` never duplicates attachment bytes in its own columns. Soft-deleted in cascade with its parent `InboundEmail` — it has no independent audit value once the parent is gone. Carries its own processing state (`status`, `error`, `review_reason`) an optional `processable` morph to the app record it produced, and an optional `referencable` morph to the app record the attachment relates to (e.g. the model it belongs to); all of these are set by the consuming app, never the package.
_Avoid_: Media, file

**InboundEmailAttachment status**:
The processing lifecycle of an `InboundEmailAttachment`: Processing → Processed, or Failed, or NotRelevant (also `Pending`, never set by the package). The column is nullable and defaults to null; the package only creates rows with a null status, and every transition is set by the consuming app. There is no review status: a non-null `review_reason` (free-form text written by the app) means the attachment needs human review, regardless of status.
**payload** (on InboundEmail):
The verbatim webhook body exactly as the provider sent it, stored unmodified for audit purposes. Distinct from the normalized columns (`from`, `to`, `subject`, etc.), which hold the parsed values extracted from that payload — mirroring the column layout of `trady`'s `InboundEmail` model.

**tenant_id / tenant_model** (on InboundEmail):
A nullable reference to the consuming app's own tenant record, resolved against a single model class the app declares via config (`tenant_model`). The package never populates this itself — the host app sets it after the row exists. Distinct from `organization_alias`, which the package populates itself from one of two discovery strategies: the raw `{orgAlias}` route segment when multi-tenant routing (`organization_in_route`) is enabled, or — when route routing is absent and email-based tenancy (`email_based_tenancy_enabled`) is enabled — a tenant identifier parsed from the recipient address by the configured `tenant_resolver` (plus-addressing by default). Both strategies can be enabled at once; the route-derived value always wins on disagreement.
