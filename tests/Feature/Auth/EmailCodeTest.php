<?php

use App\Enums\EmailCodePurpose;
use App\Models\EmailCode;
use App\Models\User;
use App\Notifications\EmailCodeNotification;
use App\Support\TrustedDevice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00'));
    config(['carhub.auth.email_codes' => true]);
});

/**
 * The last code emailed to the user for the purpose, read from the faked notification.
 */
function lastEmailedCode(User $user, EmailCodePurpose $purpose): string
{
    $code = null;

    Notification::assertSentTo($user, EmailCodeNotification::class, function (EmailCodeNotification $notification) use ($purpose, &$code) {
        if ($notification->purpose === $purpose) {
            $code = $notification->code;
        }

        return $notification->purpose === $purpose;
    });

    return (string) $code;
}

test('with email codes off, nobody is asked for a code', function () {
    config(['carhub.auth.email_codes' => false]);
    $user = User::factory()->unverified()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();
});

test('logging in on a new device asks for the code emailed to the account', function () {
    $user = User::factory()->unverified()->create(['email' => 'ana@example.com']);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])
        ->assertRedirect(route('login.code'));

    $this->assertGuest();

    $code = lastEmailedCode($user, EmailCodePurpose::Login);

    expect($code)->toMatch('/^\d{6}$/')
        ->and(EmailCode::sole()->code_hash)->not->toBe($code);

    $this->get(route('login.code'))
        ->assertOk()
        ->assertSee('We sent a 6-digit code to ana@example.com.');

    $this->post(route('login.code.store'), ['code' => $code === '000000' ? '111111' : '000000'])
        ->assertSessionHasErrors('code');

    $this->assertGuest();

    $this->post(route('login.code.store'), ['code' => substr($code, 0, 3).' '.substr($code, 3)])
        ->assertRedirect(route('dashboard', absolute: false))
        ->assertCookie(TrustedDevice::COOKIE);

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

test('a browser that finished a code is trusted until the password changes', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $trusted = $this->post(route('login.code.store'), ['code' => lastEmailedCode($user, EmailCodePurpose::Login)])
        ->getCookie(TrustedDevice::COOKIE)
        ->getValue();

    $this->post(route('logout'));
    Notification::fake();

    $this->withCookie(TrustedDevice::COOKIE, $trusted)
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    Notification::assertNothingSent();

    $this->post(route('logout'));
    $user->forceFill(['password' => 'a-new-password'])->save();

    $this->withCookie(TrustedDevice::COOKIE, $trusted)
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'a-new-password'])
        ->assertRedirect(route('login.code'));

    $this->assertGuest();
});

test('a wrong password fails as usual and sends no code', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    Notification::assertNothingSent();
    $this->get(route('login.code'))->assertRedirect(route('login'));
});

test('codes expire, allow only a few wrong guesses, and can be sent again once a minute', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $first = lastEmailedCode($user, EmailCodePurpose::Login);

    $this->from(route('login.code'))->post(route('login.code.resend'))->assertSessionHasErrors('code');

    $this->travel(11)->minutes();

    $this->post(route('login.code.store'), ['code' => $first])
        ->assertSessionHasErrors(['code' => 'This code has expired. Tap “Send a new code” and use the newest email.']);

    Notification::fake();
    $this->from(route('login.code'))->post(route('login.code.resend'))->assertSessionHasNoErrors();
    $second = lastEmailedCode($user, EmailCodePurpose::Login);
    $wrong = $second === '000000' ? '111111' : '000000';

    foreach (range(1, EmailCode::MAX_ATTEMPTS) as $attempt) {
        $this->post(route('login.code.store'), ['code' => $wrong])->assertSessionHasErrors('code');
    }

    $this->post(route('login.code.store'), ['code' => $second])->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('new accounts confirm their email with a code before using CarHub', function () {
    $this->post(route('register.store'), [
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'phone' => '09171234567',
        'account_type' => 'renter',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('identity.edit', absolute: false));

    $user = User::where('email', 'john@example.com')->sole();
    $code = lastEmailedCode($user, EmailCodePurpose::Verify);

    $this->get(route('identity.edit'))->assertRedirect(route('verification.notice'));

    $this->get(route('verification.notice'))
        ->assertOk()
        ->assertSee('We sent a 6-digit code to john@example.com.');

    $this->post(route('verification.code'), ['code' => $code === '000000' ? '111111' : '000000'])
        ->assertSessionHasErrors('code');

    $this->post(route('verification.code'), ['code' => $code])
        ->assertRedirect(route('identity.edit'));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('identity.edit'))->assertOk();
});

test('accounts made before codes were turned on verify their email when they next log in', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    $this->travel(2)->minutes();
    $this->post(route('verification.code.resend'))->assertSessionHas('status', 'verification-code-sent');

    $this->post(route('verification.code'), ['code' => lastEmailedCode($user, EmailCodePurpose::Verify)])
        ->assertRedirect(route('dashboard', absolute: false));

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

test('if the code email cannot be sent, the login page says so', function () {
    $user = User::factory()->create();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP is down'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => 'We could not send the email just now. Try again in a minute.']);

    $this->assertGuest();
    expect(EmailCode::count())->toBe(0);
});

test('the code email shows the six digits in boxes, with a plain-text copy', function () {
    $user = User::factory()->create(['name' => 'Ana Reyes']);

    $mail = (new EmailCodeNotification('482915', EmailCodePurpose::Verify, 10))->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('Your CarHub code: 482915')
        ->and($html)->toContain('Verify your email')
        ->and($html)->toContain('Ana Reyes')
        ->and(substr_count($html, 'class="otp-digit"'))->toBe(6)
        ->and($html)->toContain('<strong>10 minutes</strong>')
        ->and(view($mail->view['text'] ?? '', $mail->viewData)->render())->toContain('Your code: 482915');

    $login = (string) (new EmailCodeNotification('482915', EmailCodePurpose::Login, 10))->toMail($user)->render();

    expect($login)->toContain('Your login code');
});

test('administrators log in with their password only, since their address has no inbox', function () {
    $admin = User::factory()->admin()->unverified()->create(['email' => 'admin@carhub.site']);

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($admin);
    Notification::assertNothingSent();

    expect($admin->usesEmailCodes())->toBeFalse()
        ->and($admin->hasVerifiedEmail())->toBeTrue()
        ->and(User::factory()->create()->usesEmailCodes())->toBeTrue();

    $this->get(route('admin.dashboard'))->assertOk();
});
