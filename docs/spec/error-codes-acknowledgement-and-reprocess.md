# Error codes, acknowledgement, needs-attention and reprocess

Kanopi ticket: https://kanopi.live/app/ticket/71957

## Problem Statement

The package records inbound emails and attachments but gives consuming apps no structured way to say *why* something failed or needs a human, nor to mark that a human has dealt with it. Today there is only free-text `error` / `review_reason`, so apps cannot reliably list, count or triage problem emails, and a reprocessed email carries stale failure state.

## Solution

Add a machine-readable `error_code` (enum-backed) to emails and attachments, an acknowledgement (who/when, polymorphic) on emails, a `needsAttention` scope and accessor, an `acknowledge()` method, and a package-level `reprocess()` that resets failure and acknowledgement state and redispatches the configured job. As with `status`, the app sets error codes; the package never assigns them.

## User Stories

1. As a host-app developer, I want a fixed set of error codes on emails, so that I can branch UI and alerts on a stable value instead of parsing free text.
2. As a host-app developer, I want error codes on attachments too, so that per-attachment failures (e.g. extraction failed) are distinguishable from email-level ones.
3. As a host-app developer, I want `error_code` cast to an enum on both models, so that comparisons are type-safe.
4. As a host-app developer, I want `error` text to remain alongside `error_code`, so that I keep human-readable detail.
5. As a support user, I want a list of emails needing attention, so that I can work through problems.
6. As a host-app developer, I want a `needsAttention()` query scope, so that I can build that list and count badges in one query.
7. As a host-app developer, I want a `needs_attention` accessor, so that I can show a flag per email without re-deriving the rule.
8. As a support user, I want an email to need attention when it is unacknowledged and has `Failed` status, an `error_code`, or any attachment with an `error_code` or `review_reason`, so that nothing problematic slips through.
9. As a support user, I want `Duplicate` emails excluded from needs-attention, so that I'm not asked to act on mail that was never dispatched.
10. As a support user, I want to acknowledge an email, so that it leaves the needs-attention list once I've dealt with it.
11. As an auditor, I want the acknowledgement to record when and by whom, so that there is a trail.
12. As a host-app developer, I want `acknowledged_by` to be polymorphic, so that the acknowledger can be any model (user, API client, system actor) without the package knowing my user model.
13. As a host-app developer, I want `acknowledge()` to accept an optional model, so that system acknowledgements are possible.
13a. As an auditor, I want re-acknowledging to leave the original acknowledgement untouched, so that the first acknowledger and time are preserved.
14. As a host-app developer, I want an `acknowledgedBy()` morphTo relation, so that I can show who acknowledged.
15. As a host-app developer, I want an `acknowledged()` scope (inverse), so that I can list handled items.
16. As a support user, I want acknowledging not to change `status` or `error_code`, so that the failure history stays visible.
17. As a support user, I want to reprocess an email, so that a fixed problem can be retried.
18. As a support user, I want reprocessing to clear acknowledgement, so that a re-failure surfaces again.
19. As a support user, I want reprocessing to clear email `error_code`/`error`, so that stale failures don't linger.
20. As a support user, I want reprocessing to reset attachments' `error_code`, `error`, `review_reason` and `status` to null, so that the app's job re-evaluates them cleanly.
21. As a host-app developer, I want reprocessing to set status to `Received` and dispatch the same job the webhook would, so that retry behaves like first delivery.
22. As an existing-install maintainer, I want new additive migration stubs, so that I can migrate without editing published migrations.

## Implementation Decisions

- **Enum**: new string-backed `InboundEmailErrorCode`, shared by emails and attachments. Cases: `extraction_failed`, `client_not_found`, `owner_missing`, `sender_not_allowed`, `unrecognised_mailbox`, `no_relevant_attachments`, `transient_exhausted`, `unexpected`. Not enforced per-table. Set only by the consuming app (docblock states this, like the status enums).
- **Columns, emails**: nullable indexed string `error_code`; nullable timestamp `acknowledged_at`; nullable morphs `acknowledged_by` (`acknowledged_by_type`/`acknowledged_by_id`), no FK. **Attachments**: nullable indexed string `error_code`.
- **Migrations**: new additive stubs (error_code on emails + attachments; acknowledgement columns on emails). Existing stubs untouched. Honour the project's morph-map conventions used for existing morph columns.
- **Models**: cast `error_code` to the enum on both; cast `acknowledged_at` to datetime; add `acknowledgedBy()` morphTo; update docblock properties.
- **Needs-attention rule**: status != `Duplicate` AND `acknowledged_at` is null AND (status = `Failed` OR `error_code` not null OR any attachment has `error_code` or `review_reason` not null). Exposed as `scopeNeedsAttention`, `needs_attention` accessor (must agree with the scope), plus `scopeAcknowledged` as inverse. Accessor should use a loaded attachments relation if present to avoid N+1 where feasible.
- **acknowledge(?Model $by = null)**: sets `acknowledged_at` to now and `acknowledged_by` to the model (or null). Re-acknowledging an already-acknowledged email is a no-op: the original `acknowledged_at` and `acknowledged_by` are kept. Does not touch status/error_code.
- **reprocess()**: on `InboundEmail`. Clears email `error_code`, `error`, `acknowledged_at`, `acknowledged_by`; sets status `Received`; resets all attachments' `error_code`, `error`, `review_reason`, `status` to null; dispatches the configured processing job. Extract the controller's job-resolution/dispatch logic (config `inbound-email.job` / `ProcessesInboundEmail` binding, org-alias argument handling, Dispatchable validation) into a shared support class used by both controller and `reprocess()`, behaviour of the webhook path unchanged. Reset+status change should be atomic (transaction) before dispatch.
- **Observer**: attachment-level changes to these columns create no record-link side-effects (unchanged from existing spec).
- **Out-of-package follow-up**: the host app sets codes and consumes scope/acknowledge; ships after this package release.

## Testing Decisions

- Test external behavior only: scope results, accessor value, acknowledge/reprocess outcomes, dispatched jobs, migrated schema.
- Highest seam: the `InboundEmail` model public API (scope, accessor, `acknowledge`, `reprocess`) with factory-built emails/attachments; plus the existing webhook feature tests to prove dispatch refactor didn't regress.
- Cases: each needs-attention branch; Duplicate exclusion; acknowledged exclusion; scope/accessor parity; reprocess clears email + attachment state and redispatches (Queue::fake) with and without org alias / custom job; acknowledge with model and null; re-acknowledge is a no-op preserving the original timestamp and actor.
- Prior art: `tests/Unit/Models/InboundEmailTest.php`, `InboundEmailRecordTest.php`, and the webhook Feature tests; migration test in `tests/Unit/Migrations`.

## Out of Scope

- Host-app UI, alerting, and code assignment logic.
- Enforcing which codes apply to emails vs attachments.
- Auto-acknowledging, notifications, or bulk acknowledge/reprocess helpers.
- Changing `status` lifecycle or `review_reason` semantics.

## Further Notes

- Reprocess previously did not exist in the package; this spec introduces it.
- Factory (`InboundEmailFactory`) may need states for failed/acknowledged emails.
