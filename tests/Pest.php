<?php

use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Afsakar\FilamentOtpLogin\Tests\TestCase;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(TestCase::class)->in(__DIR__);

function setUpOtpLoginPanel(FilamentOtpLoginPlugin $plugin, ?Closure $configurePanel = null): void
{
    config()->set('mail.default', 'array');
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));

    $panel = Panel::make()->id('admin')->path('admin')->default()->plugin($plugin);

    app(PanelRegistry::class)->register($configurePanel ? $configurePanel($panel) : $panel);

    Filament::setCurrentPanel('admin');
}

// Emulates MySQL's accent-insensitive utf8mb4_unicode_ci, where victim@victím.com = victim@victim.com.
function registerAccentInsensitiveCollation(): void
{
    DB::connection()->getPdo()->createCollation(
        'accent_insensitive',
        fn (string $a, string $b): int => strcmp(Str::ascii(mb_strtolower($a)), Str::ascii(mb_strtolower($b))),
    );
}

function createOtpCodesTable(): void
{
    (include __DIR__ . '/../database/migrations/create_filament_otp_login_table.php.stub')->up();
    (include __DIR__ . '/../database/migrations/add_panel_id_to_filament_otp_login_table.php.stub')->up();
}

/**
 * @return array<int, string>
 */
function mailRecipients(): array
{
    return collect(Mail::getSymfonyTransport()->messages())
        ->flatMap(fn ($message) => $message->getEnvelope()->getRecipients())
        ->map(fn ($address) => $address->getAddress())
        ->all();
}

// Stands in for reading the mailed code: replaces the stored hash with one for a known code.
function useKnownOtpCode(string $code, ?string $identifier = null): void
{
    OtpCode::query()
        ->when($identifier, fn ($query) => $query->where('identifier', $identifier))
        ->update(['code' => Hash::make($code)]);
}
