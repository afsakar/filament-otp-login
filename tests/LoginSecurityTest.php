<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

class SecurityTestUser extends User implements FilamentUser
{
    protected $table = 'users';

    protected $guarded = [];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->email !== 'denied@example.com';
    }
}

class SecurityTestPartner extends User
{
    protected $table = 'partners';

    protected $guarded = [];
}

beforeEach(function () {
    // Emulates MySQL's accent-insensitive utf8mb4_unicode_ci, where victim@victím.com = victim@victim.com.
    DB::connection()->getPdo()->sqliteCreateCollation(
        'accent_insensitive',
        fn (string $a, string $b): int => strcmp(Str::ascii(mb_strtolower($a)), Str::ascii(mb_strtolower($b))),
    );

    // Raw SQL because Laravel 10's SQLite grammar ignores ->collation().
    foreach (['users', 'partners'] as $table) {
        DB::statement("create table {$table} (
            id integer primary key autoincrement,
            email varchar not null collate accent_insensitive unique,
            password varchar not null,
            remember_token varchar,
            created_at datetime,
            updated_at datetime
        )");
    }

    DB::statement('create table otp_codes (
        id integer primary key autoincrement,
        panel_id varchar,
        code varchar not null,
        email varchar not null collate accent_insensitive,
        expires_at datetime not null,
        created_at datetime,
        updated_at datetime
    )');

    config()->set('mail.default', 'array');
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    config()->set('auth.providers.users.model', SecurityTestUser::class);
    config()->set('auth.providers.partners', ['driver' => 'eloquent', 'model' => SecurityTestPartner::class]);
    config()->set('auth.guards.partner', ['driver' => 'session', 'provider' => 'partners']);

    $admin = Panel::make()->id('admin')->path('admin')->default()->plugin(FilamentOtpLoginPlugin::make());
    $partner = Panel::make()->id('partner')->path('partner')->authGuard('partner')->plugin(FilamentOtpLoginPlugin::make());

    app(PanelRegistry::class)->register($admin);
    app(PanelRegistry::class)->register($partner);
    Filament::setCurrentPanel($admin);

    SecurityTestUser::create(['email' => 'victim@victim.com', 'password' => bcrypt('secret')]);

    $GLOBALS['clientIp'] = '10.0.0.1';
    // Livewire's test requests drop custom server vars, so set the client address right before each call.
    \Livewire\on('call', function () {
        request()->server->set('REMOTE_ADDR', $GLOBALS['clientIp']);
    });
});

function otpMailRecipients(): array
{
    return collect(Mail::getSymfonyTransport()->messages())
        ->flatMap(fn ($message) => $message->getEnvelope()->getRecipients())
        ->map(fn ($address) => $address->getAddress())
        ->all();
}

function lastMailedOtp(): string
{
    $message = collect(Mail::getSymfonyTransport()->messages())->last()->getOriginalMessage();

    preg_match('/Your OTP code is: (\d+)/', $message->getTextBody(), $match);

    return $match[1];
}

function passStepOne(string $email = 'victim@victim.com', string $password = 'secret'): Testable
{
    return Livewire::test(Login::class)
        ->set('data.email', $email)
        ->set('data.password', $password)
        ->call('sendOtp')
        ->assertHasNoErrors();
}

function wrongOtp(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

it('logs in with the mailed code after the password step', function () {
    $component = passStepOne();

    $component->set('data.otp', lastMailedOtp())->call('authenticate')->assertHasNoErrors();

    expect(Filament::auth()->user()?->email)->toBe('victim@victim.com');
});

it('mails the otp to the stored address, not a look-alike typed one', function () {
    $component = passStepOne('victim@victím.com');
    $component->call('resendCode')->assertHasNoErrors();

    expect(otpMailRecipients())->toBe(['victim@victim.com', 'victim@victim.com']);
});

it('stores the otp as a hash', function () {
    passStepOne();

    $code = lastMailedOtp();
    $stored = OtpCode::query()->sole()->code;

    expect($stored)->not->toBe($code)
        ->and(Hash::check($code, $stored))->toBeTrue();
});

it('accepts only the newest code for an account', function () {
    $component = passStepOne();
    $first = lastMailedOtp();

    OtpCode::create(['panel_id' => 'admin', 'email' => 'victim@victim.com', 'code' => Hash::make('999999'), 'expires_at' => now()->addMinute()]);

    $component->set('data.otp', $first)->call('authenticate')->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse();
});

it('does not expose code generation or verification as livewire actions', function (string $method) {
    expect(fn () => Livewire::test(Login::class)->set('data.email', 'victim@victim.com')->call($method))
        ->toThrow(MethodNotFoundException::class);

    expect(OtpCode::query()->count())->toBe(0);
})->with(['generateCode', 'verifyCode', 'sendOtpToUser']);

it('does not keep the account address in a public livewire property', function () {
    expect((new ReflectionProperty(Login::class, 'email'))->isPublic())->toBeFalse();
});

it('does not send or resend a code without passing the password step', function (string $password) {
    Livewire::test(Login::class)
        ->set('data.email', 'victim@victim.com')
        ->set('data.password', $password)
        ->call('resendCode')
        ->assertHasErrors('data.email');

    expect(otpMailRecipients())->toBe([])
        ->and(OtpCode::query()->count())->toBe(0);
})->with(['no password' => '', 'wrong password' => 'wrong', 'right password' => 'secret']);

it('does not log in on step two without passing the password step', function () {
    passStepOne();
    $code = lastMailedOtp();
    auth()->guard('web')->logout();
    session()->flush();

    Livewire::test(Login::class)
        ->set('data.email', 'victim@victim.com')
        ->set('data.password', 'secret')
        ->set('data.otp', $code)
        ->call('authenticate')
        ->assertHasErrors('data.otp');

    expect(Filament::auth()->check())->toBeFalse();
});

it('stops password guessing once the rate limit is reached', function () {
    $component = Livewire::test(Login::class)->set('data.email', 'victim@victim.com');

    foreach (range(1, 5) as $attempt) {
        $component->set('data.password', 'wrong')->call('sendOtp');
    }

    $component->set('data.password', 'secret')->call('sendOtp');

    expect(otpMailRecipients())->toBe([]);
});

it('stops otp guessing once the rate limit is reached', function () {
    $component = passStepOne();
    $code = lastMailedOtp();

    foreach (range(1, 5) as $attempt) {
        $component->set('data.otp', wrongOtp($code))->call('authenticate');
    }

    $component->set('data.otp', $code)->call('authenticate');

    expect(Filament::auth()->check())->toBeFalse();
});

it('limits otp checks per account, whatever the client ip', function () {
    $component = passStepOne();
    $code = lastMailedOtp();

    foreach (range(2, 6) as $host) {
        $GLOBALS['clientIp'] = "10.0.0.{$host}";
        $component->set('data.otp', wrongOtp($code))->call('authenticate');
    }

    $GLOBALS['clientIp'] = '10.0.0.7';
    $component->set('data.otp', $code)->call('authenticate');

    expect(Filament::auth()->check())->toBeFalse();
});

it('gives the same failure for a right password when the user cannot access the panel', function () {
    SecurityTestUser::create(['email' => 'denied@example.com', 'password' => bcrypt('secret')]);

    Livewire::test(Login::class)
        ->set('data.email', 'denied@example.com')
        ->set('data.password', 'secret')
        ->call('sendOtp')
        ->assertHasErrors('data.email')
        ->assertSet('step', 1);

    expect(otpMailRecipients())->toBe([]);
});

it('does not let a look-alike account on another panel produce a code for the victim', function (bool $victimStartsStepOne) {
    SecurityTestPartner::create(['email' => 'victim@victím.com', 'password' => bcrypt('attacker')]);

    Filament::setCurrentPanel(Filament::getPanel('partner'));
    passStepOne('victim@victím.com', 'attacker');
    $attackerCode = lastMailedOtp();

    expect(otpMailRecipients())->toBe(['victim@victím.com']);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $component = $victimStartsStepOne
        ? passStepOne()
        : Livewire::test(Login::class)->set('data.email', 'victim@victim.com')->set('data.password', 'secret');

    $component->set('data.otp', $attackerCode)->call('authenticate');

    expect(auth()->guard('web')->check())->toBeFalse();
})->with(['without step one' => false, 'after step one' => true]);

it('logs in the account that passed the password step, not one typed later', function () {
    SecurityTestUser::create(['email' => 'attacker@example.com', 'password' => bcrypt('attacker')]);

    $component = passStepOne('attacker@example.com', 'attacker');

    $component
        ->set('data.email', 'victim@victim.com')
        ->set('data.password', 'secret')
        ->set('data.otp', lastMailedOtp())
        ->call('authenticate');

    expect(Filament::auth()->user()?->email)->not->toBe('victim@victim.com');
});

it('says the account is throttled, not that a fresh code is invalid, after too many wrong codes', function () {
    $component = passStepOne();

    foreach (range(2, 6) as $host) {
        $GLOBALS['clientIp'] = "10.0.0.{$host}";
        $component->set('data.otp', wrongOtp(lastMailedOtp()))->call('authenticate');
    }

    $GLOBALS['clientIp'] = '10.0.0.7';
    $component->call('resendCode')->set('data.otp', lastMailedOtp())->call('authenticate');

    expect($component->errors()->first('data.otp'))
        ->not->toBe(__('filament-otp-login::translations.validation.invalid_code'))
        ->and(Filament::auth()->check())->toBeFalse();
});

it('forgets the passed password step on going back or on a failed password step', function (bool $retryWithWrongPassword) {
    $component = passStepOne()->call('goBack');

    if ($retryWithWrongPassword) {
        $component->set('data.email', 'victim@victim.com')->set('data.password', 'wrong')->call('sendOtp');
    }

    Livewire::test(Login::class)->call('resendCode')->assertHasErrors('data.email');

    expect(otpMailRecipients())->toHaveCount(1);
})->with(['go back' => false, 'failed password step' => true]);

it('forgets the passed password step once it is no longer recent', function () {
    passStepOne();

    $this->travel((int) config('auth.password_timeout', 10800) + 1)->seconds();

    Livewire::test(Login::class)->call('resendCode')->assertHasErrors('data.email');

    expect(otpMailRecipients())->toHaveCount(1);
});

it('does not keep the password in the livewire state after the password step', function () {
    passStepOne()->assertSet('data.password', null);
});

it('keeps codes of the same address on another panel apart', function () {
    SecurityTestPartner::create(['email' => 'victim@victim.com', 'password' => bcrypt('partner')]);

    $component = passStepOne();
    $victimCode = lastMailedOtp();

    Filament::setCurrentPanel(Filament::getPanel('partner'));
    passStepOne('victim@victim.com', 'partner');
    $partnerCode = lastMailedOtp();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $component->set('data.otp', $partnerCode)->call('authenticate');

    expect(Filament::auth()->check())->toBeFalse();

    $component->set('data.otp', $victimCode)->call('authenticate');

    expect(Filament::auth()->user()?->email)->toBe('victim@victim.com');
});

it('adds the panel column to an existing otp codes table', function () {
    DB::statement('drop table otp_codes');

    (include __DIR__ . '/../database/migrations/create_filament_otp_login_table.php.stub')->up();
    (include __DIR__ . '/../database/migrations/add_panel_id_to_filament_otp_login_table.php.stub')->up();

    expect(Schema::hasColumn('otp_codes', 'panel_id'))->toBeTrue();
});
