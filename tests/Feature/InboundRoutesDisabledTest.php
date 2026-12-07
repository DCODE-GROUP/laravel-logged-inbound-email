<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Tests\Feature;

use Dcodegroup\LaravelLoggedInboundEmail\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;

class InboundRoutesDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('inbound-email.enabled', false);
    }

    #[Test]
    public function it_does_not_register_inbound_routes_when_disabled(): void
    {
        $this->post('/webhooks/inbound/mailgun')->assertNotFound();

        $this->assertFalse(
            collect(Route::getRoutes()->getRoutes())->contains(fn ($r) => str_starts_with($r->uri(), 'webhooks/inbound'))
        );
    }
}
