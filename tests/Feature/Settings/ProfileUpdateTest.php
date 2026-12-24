<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Qiick\Audit\Models\Activity;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->withIdentityConfirmationFixture()
            ->patch(route('profile.update'), [
                'first_name' => 'Test',
                'last_name' => 'User',
                'email' => 'test@example.com',
                'locale' => 'en',
                'timezone' => 'UTC',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'first_name' => 'Test',
                'last_name' => 'User',
                'email' => $user->email,
                'locale' => 'en',
                'timezone' => 'UTC',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->withIdentityConfirmationFixture()
            ->delete(route('profile.destroy'));

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertSoftDeleted($user);

        $completed = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();
        $this->assertNull($completed->causer_id);
        $this->assertFalse($completed->properties->hasAny(['ip', 'user_agent']));
    }

    public function test_correct_password_must_be_provided_to_delete_account()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $context = $this->deleteJson(route('profile.destroy'))->assertStatus(423)->json('context');
        $attempt = $this->postJson(route('access.step-up.begin'), [
            'context' => $context,
            'method' => 'password',
            'typed_name' => $user->name,
        ])->assertOk()->json('attempt');
        $this->postJson(route('access.step-up.verify'), [
            'attempt' => $attempt,
            'password' => 'wrong-password',
            'typed_name' => $user->name,
        ])->assertUnprocessable();

        $this->assertNotNull($user->fresh());
    }
}
