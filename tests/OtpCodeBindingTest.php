<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class OtpCodeBindingTestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function () {
    registerAccentInsensitiveCollation();

    // Users compare exactly, so look-alike identifiers are two accounts.
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    // The otp_codes column folds accents, so both accounts' rows match the same lookup.
    Schema::create('otp_codes', function (Blueprint $table) {
        $table->id();
        $table->string('panel_id')->nullable();
        $table->string('code');
        $table->string('identifier')->collation('accent_insensitive')->index();
        $table->dateTime('expires_at');
        $table->timestamps();
    });

    config()->set('auth.providers.users.model', OtpCodeBindingTestUser::class);

    setUpOtpLoginPanel(FilamentOtpLoginPlugin::make()->passwordless());

    OtpCodeBindingTestUser::create(['email' => 'ali@example.com', 'password' => bcrypt('secret')]);
    OtpCodeBindingTestUser::create(['email' => 'alı@example.com', 'password' => bcrypt('secret')]);
});

it('keeps a look-alike account from replacing or using another account code', function () {
    Livewire::test(Login::class)->set('data.email', 'ali@example.com')->call('sendOtp');
    useKnownOtpCode('111111', 'ali@example.com');

    Livewire::test(Login::class)->set('data.email', 'alı@example.com')->call('sendOtp');

    expect(OtpCode::query()->pluck('identifier')->sort()->values()->all())
        ->toBe(['ali@example.com', 'alı@example.com']);

    // Every row matches 'ali@example.com' through the collation; give the look-alike row a known code.
    OtpCode::query()->get()->firstWhere('identifier', 'alı@example.com')->update(['code' => bcrypt('222222')]);

    Livewire::test(Login::class)
        ->set('data.email', 'ali@example.com')
        ->call('sendOtp')
        ->set('data.otp', '222222')
        ->call('authenticate')
        ->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse();
});
