<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Enums;

/**
 * The processing lifecycle of an InboundEmailAttachment record.
 *
 * The package only creates attachments, with a null status (the column is
 * nullable and defaults to null).
 * Every later transition is set by the consuming app (apart from `InboundEmail::reprocess()`, which resets it to null) via a plain attribute
 * assignment, e.g. `$attachment->update(['status' => self::Processed])`.
 * Whether an attachment needs human review is signalled by a non-null
 * `review_reason`, not by a status.
 */
enum InboundEmailAttachmentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';
    case NotRelevant = 'not_relevant';
}
