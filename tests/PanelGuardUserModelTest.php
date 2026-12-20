<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class PanelGuardFrontUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

class PanelGuardAdmin extends User implements FilamentUser
{
    protected $table = 'admins';

    protected $guarded = [];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}

function setUpAdminGuardPanel(FilamentOtpLoginPlugin $plugin): void
{
    setUpOtpLoginPanel($plugin, fn (Panel $panel): Panel => $panel->authGuard('admin'));
}

function loginWithKnownCode(string $email): void
{
    $component = Livewire::test(Login::class)->set('data.email', $email)->call('sendOtp');
    useKnownOtpCode('123456');
    $component->set('data.otp', '123456')->call('authenticate');
}

beforeEach(function () {
    foreach (['users', 'admins'] as $tableName) {
        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    createOtpCodesTable();

    config()->set('auth.providers.users.model', PanelGuardFrontUser::class);
    config()->set('auth.providers.admins', ['driver' => 'eloquent', 'model' => PanelGuardAdmin::class]);
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'admins']);

    PanelGuardAdmin::create(['email' => 'admin@example.com', 'password' => bcrypt('secret')]);
    PanelGuardFrontUser::create(['email' => 'front@example.com', 'password' => bcrypt('secret')]);
});

it('looks users up through the panel guard model by default', function () {
    setUpAdminGuardPanel(FilamentOtpLoginPlugin::make()->passwordless());

    expect(FilamentOtpLoginPlugin::get()->getUserModel())->toBe(PanelGuardAdmin::class);

    loginWithKnownCode('admin@example.com');

    expect(Filament::auth()->user())->toBeInstanceOf(PanelGuardAdmin::class);
});

it('does not sign a user of another model into the panel guard', function (?string $userModel) {
    $plugin = FilamentOtpLoginPlugin::make()->passwordless();

    setUpAdminGuardPanel($userModel ? $plugin->userModel($userModel) : $plugin);

    loginWithKnownCode('front@example.com');

    auth()->forgetGuards();

    expect(Filament::auth()->check())->toBeFalse()
        ->and(mailRecipients())->toBe([]);
})->with(['default user model' => null, 'mismatched user model' => PanelGuardFrontUser::class]);
