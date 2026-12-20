<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class PasswordModeTestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function () {
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    createOtpCodesTable();

    config()->set('auth.providers.users.model', PasswordModeTestUser::class);

    setUpOtpLoginPanel(FilamentOtpLoginPlugin::make());

    PasswordModeTestUser::create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
});

it('does not resend a code without the password', function (string $password) {
    Livewire::test(Login::class)
        ->set('data.email', 'user@example.com')
        ->set('data.password', $password)
        ->call('resendCode')
        ->assertHasErrors('data.email');

    expect(mailRecipients())->toBe([])
        ->and(OtpCode::query()->count())->toBe(0);
})->with(['empty password' => '', 'wrong password' => 'wrong']);

it('resends a code with the right password', function () {
    Livewire::test(Login::class)
        ->set('data.email', 'user@example.com')
        ->set('data.password', 'secret')
        ->call('resendCode')
        ->assertHasNoErrors();

    expect(mailRecipients())->toBe(['user@example.com']);
});
