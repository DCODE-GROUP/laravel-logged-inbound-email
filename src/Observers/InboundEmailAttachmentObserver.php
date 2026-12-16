<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Observers;

use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmailAttachment;

class InboundEmailAttachmentObserver
{
    public function deleting(InboundEmailAttachment $attachment): void
    {
        if ($attachment->isForceDeleting()) {
            $attachment->recordLinks()->delete();
        }
    }
}
