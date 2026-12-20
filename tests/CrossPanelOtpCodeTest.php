<?php

use Afsakar\FilamentOtpLogin\Filament\Pages\Login;
use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class CrossPanelAdminUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

class CrossPanelPartnerUser extends User
{
    protected $table = 'partners';

    protected $guarded = [];
}

beforeEach(function () {
    foreach (['users', 'partners'] as $tableName) {
        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    createOtpCodesTable();

    config()->set('auth.providers.users.model', CrossPanelAdminUser::class);
    config()->set('auth.providers.partners', ['driver' => 'eloquent', 'model' => CrossPanelPartnerUser::class]);
    config()->set('auth.guards.partner', ['driver' => 'session', 'provider' => 'partners']);

    setUpOtpLoginPanel(FilamentOtpLoginPlugin::make()->passwordless());

    app(PanelRegistry::class)->register(
        Panel::make()->id('partner')->path('partner')->authGuard('partner')->plugin(FilamentOtpLoginPlugin::make()->passwordless())
    );

    CrossPanelAdminUser::create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    CrossPanelPartnerUser::create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
});

it('keeps codes for the same identifier on two panels apart', function () {
    Filament::setCurrentPanel('admin');
    $admin = Livewire::test(Login::class)->set('data.email', 'user@example.com')->call('sendOtp');
    OtpCode::query()->update(['code' => bcrypt('111111')]);

    Filament::setCurrentPanel('partner');
    Livewire::test(Login::class)->set('data.email', 'user@example.com')->call('sendOtp');
    OtpCode::query()->where('panel_id', 'partner')->update(['code' => bcrypt('222222')]);

    expect(OtpCode::query()->pluck('panel_id')->sort()->values()->all())->toBe(['admin', 'partner']);

    Filament::setCurrentPanel('admin');
    $admin->set('data.otp', '222222')->call('authenticate');

    expect(Filament::auth()->check())->toBeFalse();

    $admin->set('data.otp', '111111')->call('authenticate');

    expect(Filament::auth()->check())->toBeTrue();
});

it('adds the panel column to an existing otp codes table', function () {
    Schema::drop('otp_codes');

    (include __DIR__ . '/../database/migrations/create_filament_otp_login_table.php.stub')->up();
    (include __DIR__ . '/../database/migrations/rename_filament_otp_login_email_column.php.stub')->up();
    (include __DIR__ . '/../database/migrations/add_panel_id_to_filament_otp_login_table.php.stub')->up();

    expect(Schema::hasColumn('otp_codes', 'panel_id'))->toBeTrue();
});
