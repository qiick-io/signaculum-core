<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Public self-registration stays off: Signaculum is invite-only until a later product decision.
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_routes_are_unavailable(): void
    {
        // Guests on an unknown path are redirected to login (RenderHttpErrorResponse), so
        // /register must not exist as a Fortify route and must not create a user.
        $this->get('/register')->assertRedirect(route('login'));

        $this->post('/register', [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
        expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse();
    }

    public function test_login_page_has_no_registration_prop(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/login')
                ->missing('canRegister'));
    }
}
