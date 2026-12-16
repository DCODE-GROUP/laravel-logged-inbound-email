# Laravel Inbound Email

Multi-provider inbound email webhooks for Laravel. Incoming HTTP requests are verified per provider, normalized into an `InboundMessage` DTO, and handled asynchronously via **one** queued job class you configure.

**Supported providers:** Mailgun, Postmark, SendGrid, Amazon SES (via SNS), Mailpit, Resend.

**Requirements:** PHP `^8.2`, Laravel `10.44+` (Illuminate `^10.44`–`^13` per `composer.json`).

---

## Install

```bash
composer require dcodegroup/laravel-logged-inbound-email
```

The package registers its service provider automatically (`extra.laravel.providers` in Composer).

### Publish configuration (recommended)

```bash
php artisan vendor:publish --tag=logged-inbound-email-config
```

This copies `config/inbound-email.php` into your app. Until you publish, the package merges the same defaults from the vendor file.

---

## RoutesRoutes are registered under a configurable **prefix** (default `webhooks/inbound`). Middleware defaults to `api` (no session/CSRF). If you switch to `web`, add these paths to `VerifyCsrfToken` `$except` or use stateless verification.

### Single-tenant (default)

`organization_in_route` is `false`. Pattern:

```http
POST {prefix}/{provider}
```

Examples (default prefix):

| Provider  | Example path                      |
| --------- | --------------------------------- |
| Mailgun   | `POST /webhooks/inbound/mailgun`  |
| Postmark  | `POST /webhooks/inbound/postmark`   |
| SendGrid  | `POST /webhooks/inbound/sendgrid`   |
| SES (SNS) | `POST /webhooks/inbound/ses`        |
| Mailpit   | `POST /webhooks/inbound/mailpit`    |
| Resend    | `POST /webhooks/inbound/resend`     |

### Multi-tenant / SaaS

Set `INBOUND_EMAIL_ORG_IN_ROUTE=true` or `config(['inbound-email.organization_in_route' => true])`. Pattern:

```http
POST {prefix}/{orgAlias}/{provider}
```

Example: `POST https://your-app.test/webhooks/inbound/acme-corp/mailgun`- **`{orgAlias}`** — Your tenant slug (per organization). It must match the regex in `organization_alias_pattern` (default: slug-like ASCII; see `config/inbound-email.php`).
- The job receives **`$orgAlias` as a separate constructor argument** from the normalized message array (see [Processing messages](#processing-messages)).

**Switching modes:** With multi-tenant routes enabled, old single-segment URLs such as `POST /webhooks/inbound/mailgun` are **not** registered. Point each provider’s webhook at the per-organization URL instead.

**Prefix:** `INBOUND_EMAIL_ROUTE_PREFIX` or `config('inbound-email.route_prefix')` (no leading/trailing slashes required in env; the package trims as needed).

### Tenant column and relationship (opt-in)

By default the `inbound_emails` table has no `tenant_id` column at all. Set `INBOUND_EMAIL_MULTI_TENANT_ENABLED=true` (and `INBOUND_EMAIL_TENANT_MODEL` to your tenant model's FQCN) **before running `php artisan migrate`** in your app, and the migration adds a nullable, indexed `tenant_id` column, and `InboundEmail::tenant()` becomes available as a `belongsTo` relation to that model.

The package never populates `tenant_id` itself — your app sets it on the row after it exists.

**This is a one-time, initial-setup flag.** Flipping it after the table has already been migrated does not retroactively add or drop the column; write your own follow-up migration if you enable multi-tenancy later. Calling `tenant()` while the flag is off returns `null` rather than a relation instance.

### Email-based tenant discovery

An alternative to `organization_in_route` for setups where the webhook route isn't controllable (e.g. a fixed provider URL): identify the tenant from the recipient address itself. The package's default technique is plus-addressing, `{tenant_identifier}+{process}@domain`.

Set `INBOUND_EMAIL_EMAIL_BASED_TENANCY_ENABLED=true` or `config(['inbound-email.email_based_tenancy_enabled' => true])`. Unlike `organization_in_route`, this is **not mutually exclusive** — both strategies can be enabled at the same time. When both produce a tenant identifier and they disagree, the route-derived value wins (plus-addressing is a fallback, not an override).

The resolved identifier is stored on `InboundEmail::organization_alias`, same as route-based discovery.

To use your own scheme instead of plus-addressing, set `INBOUND_EMAIL_TENANT_RESOLVER` (or `config(['inbound-email.tenant_resolver' => ...])`) to the FQCN of a class implementing `Dcodegroup\LaravelLoggedInboundEmail\Contracts\EmailBasedTenantResolver`:

```php
use Dcodegroup\LaravelLoggedInboundEmail\Contracts\EmailBasedTenantResolver;

class SubdomainTenantResolver implements EmailBasedTenantResolver{
    public function resolve(array $recipients): ?string
    {
        // Your own parsing/lookup logic here.
    }
}
```

The class is resolved via the container, so it may declare its own constructor dependencies.

---

## Configuration overview

| Env / concern | Purpose |
| ------------- | ------- |
| `INBOUND_EMAIL_ENABLED` | `false` disables the package's inbound webhook routes and processing (default `true`). |
| `INBOUND_EMAIL_DEDUPLICATE` | `true` (default): a repeat webhook for a message ID already accepted (same provider and org alias) is stored with status `duplicate`, returns 200, and is not dispatched. Failed rows don't count. |
| `INBOUND_EMAIL_ROUTE_PREFIX` | URL prefix for all inbound routes (default `webhooks/inbound`). |
| `INBOUND_EMAIL_ORG_IN_ROUTE` | `true` = `{orgAlias}/{provider}` URLs; `false` = `{provider}` only. |
| `INBOUND_EMAIL_ORG_ALIAS_PATTERN` | Regex (no delimiters) for `{orgAlias}` when org routing is on. |
| `INBOUND_EMAIL_MULTI_TENANT_ENABLED` | `true` adds the `tenant_id` column/index at migration time and enables `InboundEmail::tenant()`. Default `false`. |
| `INBOUND_EMAIL_TENANT_MODEL` | FQCN of your tenant model, used by `InboundEmail::tenant()`. |
| `INBOUND_EMAIL_EMAIL_BASED_TENANCY_ENABLED` | `true` = also parse the tenant identifier from a plus-addressed recipient (`{tenant_identifier}+{process}@domain`). Can be combined with `INBOUND_EMAIL_ORG_IN_ROUTE`; the route value wins on disagreement. |
| `INBOUND_EMAIL_TENANT_RESOLVER` | FQCN of a class implementing `EmailBasedTenantResolver`, used when email-based tenancy is enabled. Default: package `EmailAddressTenantResolver`. |
| `INBOUND_EMAIL_JOB` | FQCN of your queued job (implements `ProcessesInboundEmail`). Default: package `ProcessInboundEmailJob` (debug log only). |
| `INBOUND_EMAIL_QUEUE_CONNECTION` | Optional queue connection for the dispatch. |
| `INBOUND_EMAIL_QUEUE` | Optional queue name for the dispatch. |

Provider secrets and options (set only what you use):| Env | Provider |
| --- | -------- |
| `INBOUND_EMAIL_MAILGUN_SIGNING_KEY` | Mailgun |
| `INBOUND_EMAIL_POSTMARK_WEBHOOK_SECRET` | Postmark |
| `INBOUND_EMAIL_SENDGRID_VERIFICATION_KEY` | SendGrid |
| `INBOUND_EMAIL_SES_ALLOW_UNSIGNED_SNS`, `INBOUND_EMAIL_SES_S3_DISK` | SES |
| `INBOUND_EMAIL_MAILPIT_BASE_URL`, `INBOUND_EMAIL_MAILPIT_API_TOKEN`, `INBOUND_EMAIL_MAILPIT_WEBHOOK_SECRET` | Mailpit |
| `INBOUND_EMAIL_RESEND_WEBHOOK_SECRET`, `INBOUND_EMAIL_RESEND_API_KEY`, `INBOUND_EMAIL_RESEND_API_BASE_URL` | Resend |

Full keys and comments live in the published `config/inbound-email.php`.

---

## Processing messages

The webhook controller verifies the request, builds an `InboundMessage`, and dispatches **your** job class from `config('inbound-email.job')`. There is no extra wrapper job.

### Job requirements

1. Implement `Dcodegroup\LaravelLoggedInboundEmail\Contracts\ProcessesInboundEmail` (extends `ShouldQueue`).
2. Use `Illuminate\Foundation\Bus\Dispatchable` (and typically `Queueable`, `InteractsWithQueue`, `SerializesModels`).
3. **`array $message`** — Serialized `InboundMessage` (`InboundMessage::toArray()` shape).
4. **Multi-tenant only:** second constructor parameter **`string $orgAlias`** — value of `{orgAlias}` from the URL. When `organization_in_route` is `false`, the package dispatches with **only** `$message`, so a one-argument constructor remains valid for single-tenant setups.

Rebuild the DTO in `handle()`:

```php
$inbound = \Dcodegroup\LaravelLoggedInboundEmail\InboundMessage::fromArray($this->message);
```### Dispatch behavior

| `organization_in_route` | Call |
| ------------------------ | ---- |
| `false` | `YourJob::dispatch($messageArray)` |
| `true` | `YourJob::dispatch($messageArray, $orgAlias)` |

Queue connection and queue name from config are applied to the pending dispatch when set.

### Example job

```php
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Dcodegroup\LaravelLoggedInboundEmail\Contracts\ProcessesInboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\InboundMessage;

final class HandleInboundEmail implements ProcessesInboundEmail
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $message
     */    public function __construct(
        public array $message,
        public string $orgAlias = '',
    ) {}

    public function handle(): void
    {
        $inbound = InboundMessage::fromArray($this->message);

        // When using organization_in_route, resolve the tenant from $this->orgAlias.
        // Use $inbound->provider, ->subject, ->text, ->metadata, etc.
    }
}
```

### Registering your job class

**Environment or published config:**

```env
INBOUND_EMAIL_JOB=App\Jobs\HandleInboundEmail
```

**Runtime (e.g. `AppServiceProvider`):**

```php
$this->app->boot(function (): void {
    config(['inbound-email.job' => \App\Jobs\HandleInboundEmail::class]);
});
```

---

## Linking records

Link an `InboundEmail` or an `InboundEmailAttachment` to your own models. The package never creates links; call these from your job. Links live in one table (`inbound_email_records`), and a record can be linked many times, with several relationships.

```php
$email->linkCreated($order);       // the order this email produced
$email->linkReferenced($customer); // a record the email mentions
$email->linkContact($contact);     // who it came from (emails only)

$attachment->linkCreated($invoice);
$attachment->linkReferenced($job);
```

`link*` is idempotent and returns the `InboundEmailRecord` link. Read and remove links:

```php
$email->createdRecords(Order::class)->get();      // Eloquent query on Order
$email->referencedRecords(Customer::class)->get();
$email->contactRecords(Contact::class)->first();

$email->recordLinks;          // every link (also createdRecordLinks(), referencedRecordLinks(), contactRecordLinks())
$email->unlinkRecord($order); // all relationships; pass an InboundEmailRecordRelationship to limit
```

To navigate from your model back to its emails, add the optional trait:

```php
use Dcodegroup\LaravelLoggedInboundEmail\Concerns\HasInboundEmailRecords;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailRecordRelationship;

class Order extends Model
{
    use HasInboundEmailRecords;
}

$order->inboundEmails;                                           // all linked emails
$order->inboundEmails(InboundEmailRecordRelationship::Created)->get();
$order->inboundEmailAttachments;
```

Force-deleting a source removes its links; soft-deleting keeps them. With `HasInboundEmailRecords`, deleting your own record also removes its links (soft deletes keep them). When `multi_tenant_enabled` is on, `link*` throws if the record's `tenant_id` differs from the source's, or only one of them is null. The `*Records($class)` readers throw unless `$class` is an Eloquent model.

Creating an `InboundEmailRecord` directly is validated the same way (tenant match, and only emails take `Contact`). Changing a source email's `tenant_id` from one tenant to another removes the links made under the old tenant; the first assignment keeps them. The same applies to a host record using `HasInboundEmailRecords` when its own `tenant_id` changes. On a multi-tenant install every linkable model needs a `tenant_id` column: linking a record without one throws.

Limits: link keys are integer morphs, so host records with UUID or string primary keys are not supported. Cleanup of a host record's links runs on model deletes; query-builder deletes (`Order::where(...)->delete()`), raw `DB::table` deletes and database cascades fire no model events, so delete or unlink those links yourself.

### Upgrading

Publish and run the new migrations (`create_inbound_email_records_table`, then `migrate_and_drop_inbound_email_morphs`). The second copies any existing `contactable`, `processable` and `referencable` values into links before dropping those columns. Rolling it back restores the columns but is lossy when a source has several records of one relationship.

## Error codes, acknowledgement and reprocessing

Set a machine-readable `error_code` (`InboundEmailErrorCode`) alongside `error` on an email or attachment from your job; the package never sets it.

```php
$inboundEmail->update([
    'status' => InboundEmailStatus::Failed,
    'error' => 'No client matches the sender',
    'error_code' => InboundEmailErrorCode::ClientNotFound,
]);

InboundEmail::query()->needsAttention()->get(); // unacknowledged, not Duplicate, and Failed / error_code / an attachment with error_code or review_reason
$inboundEmail->needs_attention;                 // same rule for one email

$inboundEmail->acknowledge($user);              // optional actor (any model); a no-op if already acknowledged
$inboundEmail->acknowledgedBy;                  // the actor, if any
InboundEmail::query()->acknowledged()->get();

$inboundEmail->reprocess();                     // clears errors, acknowledgement and attachment state, sets status Received, redispatches your job
```

These methods do no authorization or tenant scoping, and `reprocess()` does not check the current status. Scope your queries and gate the call in your app.

## Development

```bash
composer test      # PHPUnit
composer analyse   # PHPStan
composer format    # Laravel Pint
```
