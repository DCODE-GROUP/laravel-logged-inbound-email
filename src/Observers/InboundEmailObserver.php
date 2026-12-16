<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Observers;

use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailRecord;

class InboundEmailObserver
{
    public function deleting(InboundEmail $inboundEmail): void
    {
        if ($inboundEmail->isForceDeleting()) {
            // Attachments go via the database cascade, which fires no model
            // events, so remove their links here along with the email's own.
            InboundEmailRecord::query()
                ->where('source_type', (new InboundEmailAttachment)->getMorphClass())
                ->whereIn('source_id', $inboundEmail->attachments()->withTrashed()->select('id'))
                ->delete();

            $inboundEmail->recordLinks()->delete();

            return;
        }

        $inboundEmail->attachments->each->delete();
    }
}
