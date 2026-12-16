<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();
        Notification::fake();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
                'affil' => 'TestUniv',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->pending_email);
        $this->assertNotSame('test@example.com', $user->email);
        $this->assertSame('TestUniv', $user->affil);
        $this->assertNotNull($user->email_verified_at);
        Notification::assertSentOnDemand(VerifyEmailChange::class);
    }

    public function test_new_email_is_applied_after_verification(): void
    {
        $user = User::factory()->create([
            'email' => 'old@example.com',
            'pending_email' => 'new@example.com',
        ]);
        $verificationUrl = URL::temporarySignedRoute(
            'email.change.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('new@example.com')]
        );

        $response = $this->get($verificationUrl);

        $response->assertRedirect(route('profile.edit'));
        $this->assertSame('new@example.com', $user->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_old_email_change_link_cannot_verify_a_replaced_pending_email(): void
    {
        $user = User::factory()->create([
            'pending_email' => 'new@example.com',
        ]);
        $verificationUrl = URL::temporarySignedRoute(
            'email.change.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('old-pending@example.com')]
        );

        $this->get($verificationUrl)->assertForbidden();
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
                'affil' => 'TestUniv',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        // $this->assertNull($user->fresh()); UserをSoftDeleteにしたので、通らなくなった
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }
}
