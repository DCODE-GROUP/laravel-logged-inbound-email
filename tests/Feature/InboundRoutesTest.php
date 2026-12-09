<?php

use Illuminate\Support\Facades\Route;

it('returns 404 for an unknown provider', function (): void {
    $this->post('/webhooks/inbound/unknown-provider')->assertNotFound();
});

it('is enabled by default and registers inbound routes', function (): void {
    expect(config('inbound-email.enabled'))->toBeTrue();
    expect(collect(Route::getRoutes()->getRoutes())->contains(fn ($r) => str_starts_with($r->uri(), 'webhooks/inbound')))->toBeTrue();
});
