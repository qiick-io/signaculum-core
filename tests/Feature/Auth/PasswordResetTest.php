<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            // The shared policy applies to resets: 15 characters by default.
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'Short1!pass',
                'password_confirmation' => 'Short1!pass',
            ])->assertSessionHasErrors('password');

            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'a reset password long enough',
                'password_confirmation' => 'a reset password long enough',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            $this->assertSame('argon2id', password_get_info((string) $user->refresh()->password)['algoName']);

            return true;
        });
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_a_reset_request_is_answered_the_same_way_for_known_unknown_and_repeated_emails(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach ([$user->email, 'unknown@example.test', $user->email] as $email) {
            $this->from(route('password.request'))->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', __('passwords.sent'));
        }

        $this->postJson(route('password.email'), ['email' => 'unknown@example.test'])
            ->assertOk()
            ->assertExactJson(['message' => __('passwords.sent')]);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_an_invalid_token_is_refused_the_same_way_for_known_and_unknown_emails(): void
    {
        foreach ([User::factory()->create()->email, 'unknown@example.test'] as $email) {
            $this->post(route('password.update'), [
                'token' => 'invalid-token',
                'email' => $email,
                'password' => 'a reset password long enough',
                'password_confirmation' => 'a reset password long enough',
            ])->assertSessionHasErrors(['email' => __('passwords.token')]);
        }
    }
}
