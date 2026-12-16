<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Enums;

/**
 * How an InboundEmail or InboundEmailAttachment relates to a record in the
 * consuming app (see InboundEmailRecord).
 *
 * `Contact` (the sender) only applies to an InboundEmail; attachments expose
 * no contact methods. The package never creates links; the consuming app does.
 */
enum InboundEmailRecordRelationship: string
{
    /** The record was produced from the source. */
    case Created = 'created';

    /** The record is mentioned by, or relates to, the source. */
    case Referenced = 'referenced';

    /** The record represents who an InboundEmail came from. */
    case Contact = 'contact';
}
