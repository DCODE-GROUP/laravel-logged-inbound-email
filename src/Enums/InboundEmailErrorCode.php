<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Enums;

/**
 * Machine-readable reason an InboundEmail or InboundEmailAttachment failed or
 * needs a human.
 *
 * The package never assigns these: the consuming app sets them via a plain
 * attribute assignment (e.g. `$inboundEmail->update(['error_code' => self::OwnerMissing])`),
 * alongside the free-text `error`. The package only clears them on reprocess.
 * Which codes apply to emails versus attachments is not enforced.
 */
enum InboundEmailErrorCode: string
{
    case ExtractionFailed = 'extraction_failed';
    case ClientNotFound = 'client_not_found';
    case OwnerMissing = 'owner_missing';
    case SenderNotAllowed = 'sender_not_allowed';
    case UnrecognisedMailbox = 'unrecognised_mailbox';
    case NoRelevantAttachments = 'no_relevant_attachments';
    case TransientExhausted = 'transient_exhausted';
    case Unexpected = 'unexpected';
}
