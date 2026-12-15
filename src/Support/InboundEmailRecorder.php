<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Support;

use Dcodegroup\LaravelLoggedInboundEmail\Contracts\EmailBasedTenantResolver;
use Dcodegroup\LaravelLoggedInboundEmail\Contracts\InboundWebhookHandler;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailAttachmentStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\InboundEmailStatus;
use Dcodegroup\LaravelLoggedInboundEmail\Enums\Provider;
use Dcodegroup\LaravelLoggedInboundEmail\InboundMessage;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Persists the InboundEmail row for an incoming webhook and drives it
 * through the package-owned portion of its status lifecycle:
 * Pending -> Receiving -> Received, or Failed, or Duplicate when the message
 * was already accepted earlier.
 *
 * One row is created per webhook and updated in place; nothing here ever
 * runs before InboundWebhookTenantPolicy::assertInboundAllowed() has already
 * succeeded, but the row is created before the provider handler's verify()
 * runs, so a failed verification still leaves a durable Failed record
 * rather than being silently dropped.
 */
class InboundEmailRecorder
{
    /**
     * Create the Pending row, verify the request via the given handler,
     * parse it, and advance the row through Receiving to Received/Failed
     * accordingly.
     *
     * Returns the parsed InboundMessage, or null when the handler
     * legitimately determined the webhook was never an email (e.g. an SNS
     * SubscriptionConfirmation) — in which case no InboundEmail row is left
     * behind at all.
     *
     * The given $organizationAlias should already be resolved by the caller
     * to null unless multi-tenant routing (`organization_in_route`) is
     * enabled and the `{orgAlias}` route segment was present. When null and
     * email-based tenancy is enabled, the tenant identifier is instead parsed
     * from the recipient address once the message has been parsed — the
     * route segment always wins when both are present and disagree.
     *
     * @throws Throwable re-thrown after marking the row Failed
     */
    public function record(Request $request, Provider $provider, InboundWebhookHandler $handler, ?string $organizationAlias = null): ?InboundEmail
    {
        $inboundEmail = $this->createPending($request, $provider, $organizationAlias);

        try {
            $handler->verify($request);
        } catch (Throwable $e) {
            $inboundEmail->update([
                'status' => InboundEmailStatus::Failed,
                'error' => 'Verification failed',
            ]);

            throw $e;
        }

        $inboundEmail->update(['status' => InboundEmailStatus::Receiving]);

        try {
            $message = $handler->toInboundMessage($request);
        } catch (Throwable $e) {
            $inboundEmail->update([
                'status' => InboundEmailStatus::Failed,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if ($message === null) {
            return null;
        }

        $alias = $this->resolveTenantAlias($organizationAlias, $message);

        if ($this->isDuplicate($inboundEmail, $message, $alias)) {
            $this->markDuplicate($inboundEmail, $message, $alias);

            return null;
        }

        $this->markReceived($inboundEmail, $message, $alias);

        return $inboundEmail;
    }

    /**
     * Route-derived alias wins when present; otherwise fall back to
     * email-based tenancy (when enabled) parsed from the recipient address.
     */
    private function resolveTenantAlias(?string $organizationAlias, InboundMessage $message): ?string
    {
        if ($organizationAlias !== null) {
            return $organizationAlias;
        }

        if (! (bool) config('inbound-email.email_based_tenancy_enabled', false)) {
            return null;
        }

        return $this->emailBasedTenantResolver()->resolve($message->to);
    }

    /**
     * Instantiates the class named by config('inbound-email.tenant_resolver'),
     * defaulting to the package's own EmailAddressTenantResolver. Host apps
     * override this config to provide their own email-based tenancy scheme.
     */
    private function emailBasedTenantResolver(): EmailBasedTenantResolver
    {
        $resolverClass = config('inbound-email.tenant_resolver', EmailAddressTenantResolver::class);

        if (! is_string($resolverClass) || ! class_exists($resolverClass)) {
            throw new RuntimeException(
                'Config inbound-email.tenant_resolver must be a class-string (FQCN). Set INBOUND_EMAIL_TENANT_RESOLVER or config inbound-email.tenant_resolver.'
            );
        }

        if (! in_array(EmailBasedTenantResolver::class, class_implements($resolverClass), true)) {
            throw new RuntimeException(sprintf(
                'Class [%s] must implement %s.',
                $resolverClass,
                EmailBasedTenantResolver::class
            ));
        }

        return app($resolverClass);
    }

    private function createPending(Request $request, Provider $provider, ?string $organizationAlias): InboundEmail
    {
        return InboundEmail::create([
            'payload' => $this->rawPayload($request),
            'provider' => $provider->value,
            'organization_alias' => $organizationAlias,
            'status' => InboundEmailStatus::Pending,
        ]);
    }

    /**
     * A repeat notification for a message already accepted: same provider,
     * same provider message ID, same tenant alias, and an earlier row that did
     * not fail. Failed rows don't count, so a provider retry after a failure is
     * still processed. Disabled via config inbound-email.deduplicate.
     */
    private function isDuplicate(InboundEmail $current, InboundMessage $message, ?string $organizationAlias): bool
    {
        if (! (bool) config('inbound-email.deduplicate', true)) {
            return false;
        }

        $messageId = $this->extractMessageId($message);

        if ($messageId === null) {
            return false;
        }

        return InboundEmail::query()
            ->where('provider', $message->provider->value)
            ->where('message_id', $messageId)
            ->where('organization_alias', $organizationAlias)
            ->whereKeyNot($current->getKey())
            ->where([
                ['status', '!=', InboundEmailStatus::Pending],
                ['status', '!=', InboundEmailStatus::Receiving],
                ['status', '!=', InboundEmailStatus::Failed],
                ['status', '!=', InboundEmailStatus::Duplicate],
            ])
            ->first(['id']) !== null;
    }

    private function markDuplicate(InboundEmail $inboundEmail, InboundMessage $message, ?string $organizationAlias): void
    {
        $inboundEmail->update([
            'provider' => $message->provider->value,
            'message_id' => $this->extractMessageId($message),
            'organization_alias' => $organizationAlias,
            'received_at' => Carbon::now(),
            'status' => InboundEmailStatus::Duplicate,
        ]);
    }

    private function markReceived(InboundEmail $inboundEmail, InboundMessage $message, ?string $organizationAlias): void
    {
        $inboundEmail->update([
            'provider' => $message->provider->value,
            'metadata' => $message->metadata,
            'from' => $message->from,
            'to' => $message->to,
            'cc' => $message->cc,
            'bcc' => $message->bcc,
            'reply_to' => $message->replyTo,
            'subject' => $message->subject,
            'text_content' => $message->text,
            'html_content' => $message->html,
            'message_id' => $this->extractMessageId($message),
            'organization_alias' => $organizationAlias,
            'received_at' => Carbon::now(),
            'status' => InboundEmailStatus::Received,
        ]);

        $this->storeAttachments($inboundEmail, $message);
    }

    /**
     * Write each InboundMessage attachment's (base64-encoded) content to the
     * configured disk, and create one InboundEmailAttachment row per file.
     */
    private function storeAttachments(InboundEmail $inboundEmail, InboundMessage $message): void
    {
        if ($message->attachments === []) {
            return;
        }

        $disk = (string) config('inbound-email.attachments.disk');

        foreach ($message->attachments as $attachment) {
            $filename = $attachment['filename'];
            $contentType = $attachment['content_type'];
            $content = base64_decode($attachment['content_base64'], true);
            $content = $content === false ? '' : $content;

            $path = sprintf(
                'inbound-email-attachments/%d/%s-%s',
                $inboundEmail->id,
                Str::random(20),
                $filename,
            );

            Storage::disk($disk)->put($path, $content);

            InboundEmailAttachment::create([
                'inbound_email_id' => $inboundEmail->id,
                'filename' => $filename,
                'disk' => $disk,
                'path' => $path,
                'content_type' => $contentType,
                'size' => strlen($content),
                'status' => InboundEmailAttachmentStatus::Pending,
            ]);
        }
    }

    /**
     * The verbatim webhook body, exactly as received. Falls back to a JSON
     * dump of the parsed request parameters for requests whose raw content
     * is unavailable — this includes both non-JSON POSTs in the test HTTP
     * client (where Symfony's Request::create() never populates
     * php://input) and real multipart/form-data webhooks with file uploads
     * (e.g. Mailgun's attachment-N fields), since PHP's SAPI consumes
     * multipart bodies into $_POST/$_FILES before userland code runs and
     * never exposes php://input for them — no framework can recover the
     * original bytes at that point. The fallback still preserves every
     * byte the provider sent: uploaded files are inlined as base64 content
     * alongside their metadata, so nothing is lost even though the exact
     * multipart framing (boundary, header order) can't be reconstructed.
     */
    private function rawPayload(Request $request): string
    {
        $content = $request->getContent();

        if ($content !== '') {
            return $content;
        }

        return (string) json_encode($this->serializableInput($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializableInput(Request $request): array
    {
        $data = [];

        foreach ($request->all() as $key => $value) {
            $data[$key] = $value instanceof UploadedFile ? [
                'filename' => $value->getClientOriginalName(),
                'content_type' => $value->getMimeType(),
                'size' => $value->getSize(),
                'content_base64' => base64_encode((string) file_get_contents($value->getRealPath())),
            ] : $value;
        }

        return $data;
    }

    /**
     * Provider message ID used for duplicate detection (best effort; no unique
     * constraint, so simultaneous deliveries can both pass). Every
     * handler that has a real provider message ID stores it in metadata
     * under a `*_message_id` key; fall back to a `Message-Id` header parsed
     * from raw MIME when present.
     */
    private function extractMessageId(InboundMessage $message): ?string
    {
        foreach ($message->metadata as $key => $value) {
            if (is_string($value) && $value !== '' && str_ends_with($key, '_message_id')) {
                return $value;
            }
        }

        foreach ($message->headers as $key => $value) {
            if ($value !== '' && strtolower($key) === 'message-id') {
                return $value;
            }
        }

        return null;
    }
}
