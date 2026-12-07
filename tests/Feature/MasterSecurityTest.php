<?php

namespace Tests\Feature;

use App\Models\Admin;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MasterSecurityTest extends TestCase
{
    public function test_master_authenticator_is_available_without_enrolling_existing_accounts(): void
    {
        $provider = AppAuthentication::make();
        $panel = Filament::getPanel('master');

        $this->assertTrue($panel->hasProfile());
        $this->assertTrue($panel->hasMultiFactorAuthentication());
        $this->assertFalse($panel->isMultiFactorAuthenticationRequired());
        $this->assertFalse($provider->isEnabled(new Admin));
    }

    public function test_legacy_login_is_absent_and_signed_quick_login_remains_registered(): void
    {
        $this->get('/magic-login')->assertNotFound();

        $route = Route::getRoutes()->getByName('tenant.impersonate');
        $this->assertNotNull($route);
        $this->assertContains('signed', $route->gatherMiddleware());
    }

    public function test_master_login_sends_browser_security_headers_over_https(): void
    {
        $this->get('https://localhost/master/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'")
            ->assertHeader('Referrer-Policy', 'same-origin');
    }
}
