<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Support;

use Dcodegroup\LaravelLoggedInboundEmail\Contracts\ProcessesInboundEmail;
use Dcodegroup\LaravelLoggedInboundEmail\Jobs\ProcessInboundEmailJob;
use Dcodegroup\LaravelLoggedInboundEmail\Models\InboundEmail;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

/**
 * Resolves and dispatches the configured processing job for an inbound email.
 * Shared by the webhook controller (first delivery) and InboundEmail::reprocess().
 */
class InboundEmailJobDispatcher
{
    public function dispatch(InboundEmail $inboundEmail, string $orgAlias = ''): void
    {
        $jobClass = config('inbound-email.job', ProcessInboundEmailJob::class);

        if (! is_string($jobClass)) {
            throw new RuntimeException(
                'Config inbound-email.job must be a queued job class-string (FQCN). Set INBOUND_EMAIL_JOB or config inbound-email.job.'
            );
        }

        if (! class_exists($jobClass)) {
            throw new RuntimeException(sprintf('Inbound email job class [%s] does not exist.', $jobClass));
        }

        if (! in_array(ProcessesInboundEmail::class, class_implements($jobClass), true)) {
            throw new RuntimeException(sprintf(
                'Class [%s] must implement %s.',
                $jobClass,
                ProcessesInboundEmail::class
            ));
        }

        if (! in_array(Dispatchable::class, class_uses_recursive($jobClass), true)) {
            throw new RuntimeException(sprintf(
                'Class [%s] must use %s.',
                $jobClass,
                Dispatchable::class
            ));
        }

        $passOrg = (bool) config('inbound-email.organization_in_route', false);
        $pending = $passOrg
            ? $jobClass::dispatch($inboundEmail, $orgAlias)
            : $jobClass::dispatch($inboundEmail);

        $connection = config('inbound-email.queue_connection');
        if (is_string($connection) && $connection !== '') {
            $pending->onConnection($connection);
        }

        $queue = config('inbound-email.queue');
        if (is_string($queue) && $queue !== '') {
            $pending->onQueue($queue);
        }
    }
}
