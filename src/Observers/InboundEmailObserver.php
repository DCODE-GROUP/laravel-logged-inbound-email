<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Observers;

use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailRecord;

class InboundEmailObserver
{
    /**
     * A real tenant change (not the first assignment) invalidates the links
     * made under the old tenant, so remove them.
     */
    public function updating(InboundEmail $inboundEmail): void
    {
        if (
            (bool) config('inbound-email.multi_tenant_enabled')
            && $inboundEmail->isDirty('tenant_id')
            && $inboundEmail->getOriginal('tenant_id') !== null
        ) {
            $this->deleteLinks($inboundEmail);
        }
    }

    public function deleting(InboundEmail $inboundEmail): void
    {
        if ($inboundEmail->isForceDeleting()) {
            $this->deleteLinks($inboundEmail);

            return;
        }

        $inboundEmail->attachments->each->delete();
    }

    /**
     * Attachments go via the database cascade, which fires no model events,
     * so remove their links here along with the email's own.
     */
    private function deleteLinks(InboundEmail $inboundEmail): void
    {
        InboundEmailRecord::query()
            ->where('source_type', (new InboundEmailAttachment)->getMorphClass())
            ->whereIn('source_id', $inboundEmail->attachments()->withTrashed()->select('id'))
            ->delete();

        $inboundEmail->recordLinks()->delete();
    }
}
