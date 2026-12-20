<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\Contracts\CanLoginDirectly;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class MultiFactorTestUser extends User implements CanLoginDirectly, HasAppAuthentication
{
    protected $table = 'users';

    protected $guarded = [];

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        $this->update(['app_authentication_secret' => $secret]);
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    public function canLoginDirectly(): bool
    {
        return (bool) $this->can_login_directly;
    }
}

function setUpMultiFactorPanel(FilamentOtpLoginPlugin $plugin): void
{
    setUpOtpLoginPanel($plugin, fn (Panel $panel): Panel => $panel->multiFactorAuthentication([AppAuthentication::make()]));
}

beforeEach(function () {
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email')->unique();
        $table->string('password');
        $table->string('app_authentication_secret')->nullable();
        $table->boolean('can_login_directly')->default(false);
        $table->timestamps();
    });

    createOtpCodesTable();

    config()->set('auth.providers.users.model', MultiFactorTestUser::class);

    MultiFactorTestUser::create(['email' => 'user@example.com', 'password' => bcrypt('secret'), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP']);
});

it('refuses a passwordless login for a user with filament multi-factor authentication', function () {
    setUpMultiFactorPanel(FilamentOtpLoginPlugin::make()->passwordless());

    $component = Livewire::test(Login::class)->set('data.email', 'user@example.com')->call('sendOtp');
    useKnownOtpCode('123456');

    $component->set('data.otp', '123456')->call('authenticate')->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse();
});

it('refuses a password and otp login for a user with filament multi-factor authentication', function () {
    setUpMultiFactorPanel(FilamentOtpLoginPlugin::make());

    $component = Livewire::test(Login::class)->set('data.email', 'user@example.com')->set('data.password', 'secret')->call('sendOtp');
    useKnownOtpCode('123456');

    $component->set('data.otp', '123456')->call('authenticate')->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse();
});

it('refuses a direct login for a user with filament multi-factor authentication', function () {
    setUpMultiFactorPanel(FilamentOtpLoginPlugin::make());
    MultiFactorTestUser::query()->update(['can_login_directly' => true]);

    Livewire::test(Login::class)->set('data.email', 'user@example.com')->set('data.password', 'secret')->call('sendOtp');

    expect(Filament::auth()->check())->toBeFalse();
});

it('logs in a user without filament multi-factor authentication on the same panel', function () {
    setUpMultiFactorPanel(FilamentOtpLoginPlugin::make()->passwordless());
    MultiFactorTestUser::query()->update(['app_authentication_secret' => null]);

    $component = Livewire::test(Login::class)->set('data.email', 'user@example.com')->call('sendOtp');
    useKnownOtpCode('123456');

    $component->set('data.otp', '123456')->call('authenticate')->assertHasNoErrors();

    expect(Filament::auth()->check())->toBeTrue();
});
