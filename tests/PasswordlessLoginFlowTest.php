<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

class PasswordlessTestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function () {
    registerAccentInsensitiveCollation();

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email')->collation('accent_insensitive')->unique();
        $table->string('password');
        $table->timestamps();
    });

    createOtpCodesTable();

    config()->set('auth.providers.users.model', PasswordlessTestUser::class);

    setUpOtpLoginPanel(FilamentOtpLoginPlugin::make()->passwordless());

    PasswordlessTestUser::create(['email' => 'victim@victim.com', 'password' => bcrypt('secret')]);
});

function requestOtpWithKnownCode(string $code): Testable
{
    $component = Livewire::test(Login::class)
        ->set('data.email', 'victim@victim.com')
        ->call('sendOtp')
        ->assertHasNoErrors();

    useKnownOtpCode($code);

    return $component;
}

it('sends and stores the otp for the stored identifier, not a look-alike typed one', function () {
    Livewire::test(Login::class)
        ->set('data.email', 'victim@victím.com')
        ->call('sendOtp')
        ->assertHasNoErrors();

    expect(mailRecipients())->toBe(['victim@victim.com'])
        ->and(OtpCode::query()->pluck('identifier')->all())->toBe(['victim@victim.com']);
});

it('logs in with the right otp code', function () {
    requestOtpWithKnownCode('123456')
        ->set('data.otp', '123456')
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Filament::auth()->check())->toBeTrue();
});

it('rejects even the right otp code once the rate limit is reached', function () {
    FilamentOtpLoginPlugin::get()->rateLimit(attempts: 2);

    requestOtpWithKnownCode('123456')
        ->set('data.otp', '000000')
        ->call('authenticate')
        ->assertHasErrors('data.otp')
        ->set('data.otp', '123456')
        ->call('authenticate');

    expect(Filament::auth()->check())->toBeFalse()
        ->and(OtpCode::query()->count())->toBe(1);
});

it('does not expose otp verification as a livewire action', function () {
    Livewire::test(Login::class)->call('verifyCode');
})->throws(MethodNotFoundException::class);

it('answers an unknown identifier exactly like a known one', function () {
    $component = Livewire::test(Login::class)
        ->set('data.email', 'nobody@example.com')
        ->call('sendOtp')
        ->assertHasNoErrors()
        ->assertNotified(__('filament-otp-login::translations.notifications.title'));

    expect($component->instance()->getStep())->toBe(2)
        ->and(mailRecipients())->toBe([])
        ->and(OtpCode::query()->count())->toBe(0);

    $component->set('data.otp', '123456')
        ->call('authenticate')
        ->assertHasErrors(['data.otp' => __('filament-otp-login::translations.validation.invalid_code')])
        ->assertHasNoErrors('data.email');
});

it('stops checking codes for an account after too many guesses, whatever the client ip', function () {
    $clientIp = '10.0.0.1';

    \Livewire\on('call', function () use (&$clientIp) {
        request()->server->set('REMOTE_ADDR', $clientIp);
    });

    $component = requestOtpWithKnownCode('123456');

    foreach (range(1, FilamentOtpLoginPlugin::get()->getRateLimitAttempts()) as $attempt) {
        $clientIp = "10.1.0.{$attempt}";

        $component->set('data.otp', '000000')->call('authenticate')->assertHasErrors('data.otp');
    }

    $clientIp = '10.2.0.1';

    $component->set('data.otp', '123456')->call('authenticate')->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse()
        ->and(OtpCode::query()->count())->toBe(1);

    $component->call('sendOtp');
    useKnownOtpCode('654321');

    $component->set('data.otp', '654321')->call('authenticate')->assertHasErrors('data.otp');

    expect($component->errors()->first('data.otp'))
        ->not->toBe(__('filament-otp-login::translations.validation.invalid_code'));

    $this->travel(FilamentOtpLoginPlugin::get()->getRateLimitDecaySeconds() + 1)->seconds();

    $clientIp = '10.3.0.1';

    $component->set('data.otp', '654321')->call('authenticate')->assertHasNoErrors();

    expect(Filament::auth()->check())->toBeTrue();
});
