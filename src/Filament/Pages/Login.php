<?php

namespace Afsakar\FilamentOtpLogin\Filament\Pages;

use Afsakar\FilamentOtpLogin\FilamentOtpLoginPlugin;
use Afsakar\FilamentOtpLogin\Models\Contracts\CanLoginDirectly;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class Login extends BaseLogin
{
    use Notifiable;
    use WithRateLimiting;

    public ?array $data = [];

    protected int $step = 1;

    private string $otpCode = '';

    public string $email = '';

    public string $identifier = '';

    protected string $notificationRoute = '';

    public int $countDown = 120;

    protected function plugin(): FilamentOtpLoginPlugin
    {
        return FilamentOtpLoginPlugin::get();
    }

    public function getView(): string
    {
        return 'filament-otp-login::pages.login';
    }

    public function getStep(): int
    {
        return $this->step;
    }

    protected function isPasswordless(): bool
    {
        return $this->plugin()->isPasswordless();
    }

    public function mount(): void
    {

        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        $this->form->fill();

        $this->countDown = $this->plugin()->getOtpCodeExpiresIn();
    }

    protected function rateLimiter(): bool
    {
        try {
            $this->rateLimit(
                $this->plugin()->getRateLimitAttempts(),
                $this->plugin()->getRateLimitDecaySeconds(),
            );
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title(__('filament-panels::auth/pages/login.notifications.throttled.title', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]))
                ->body(array_key_exists('body', __('filament-panels::auth/pages/login.notifications.throttled') ?: []) ? __('filament-panels::auth/pages/login.notifications.throttled.body', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]) : null)
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    protected function resendRateLimiter(): void
    {
        $this->rateLimit(
            $this->plugin()->getResendLimitAttempts(),
            $this->plugin()->getResendLimitDecaySeconds(),
            method: 'resendCode',
        );
    }

    public function authenticate(): ?LoginResponse
    {
        if (! $this->rateLimiter()) {
            return null;
        }

        $this->verifyCode();

        $this->doLogin();

        return app(LoginResponse::class);
    }

    protected function doLogin(): void
    {
        $data = $this->form->getState();

        if ($this->isPasswordless()) {
            $user = $this->getUserFromFormData($data);

            $this->ensureUserHasNoMultiFactorAuthentication($user);

            Filament::auth()->login($user, $data['remember'] ?? false);

            session()->regenerate();

            return;
        }

        if (! Filament::auth()->attempt($this->getCredentialsFromFormData($data), $data['remember'] ?? false)) {
            $this->throwFailureValidationException();
        }

        $user = Filament::auth()->user();

        $this->ensureUserCanAccessPanel($user);

        $this->ensureUserHasNoMultiFactorAuthentication($user);

        session()->regenerate();
    }

    // The plugin cannot run Filament's multi-factor challenge, so it must not sign in a user who relies on it.
    protected function ensureUserHasNoMultiFactorAuthentication(Authenticatable $user): void
    {
        foreach (Filament::getMultiFactorAuthenticationProviders() as $provider) {
            if (! $provider->isEnabled($user)) {
                continue;
            }

            Filament::auth()->logout();

            $message = __('filament-otp-login::translations.validation.multi_factor_not_supported');

            Notification::make()->title($message)->danger()->send();

            throw ValidationException::withMessages(['data.otp' => $message]);
        }
    }

    protected function verifyCode(): void
    {
        $user = $this->findUser($this->data);

        if ($user && (! $this->withinVerificationLimit($user))) {
            $seconds = RateLimiter::availableIn($this->verificationAttemptsKey($user));

            throw ValidationException::withMessages([
                'data.otp' => __('filament-panels::auth/pages/login.notifications.throttled.title', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        $code = $user ? $this->codesFor($user)->first() : null;

        if ((! $code) || (! Hash::check((string) ($this->data['otp'] ?? ''), $code->code))) {
            throw ValidationException::withMessages([
                'data.otp' => __('filament-otp-login::translations.validation.invalid_code'),
            ]);
        } elseif (! $code->isValid()) {
            throw ValidationException::withMessages([
                'data.otp' => __('filament-otp-login::translations.validation.expired_code'),
            ]);
        } else {
            RateLimiter::clear($this->verificationAttemptsKey($user));

            $this->dispatch('codeVerified');

            $code->delete();
        }
    }

    // Counted before the code is compared, so parallel and rotating-IP guesses share one budget per account,
    // and a new code does not reset it.
    protected function withinVerificationLimit(Authenticatable $user): bool
    {
        $attempts = RateLimiter::hit($this->verificationAttemptsKey($user), $this->plugin()->getRateLimitDecaySeconds());

        return $attempts <= $this->plugin()->getRateLimitAttempts();
    }

    protected function verificationAttemptsKey(Authenticatable $user): string
    {
        return 'filament-otp-login:verification-attempts:' . sha1(Filament::getCurrentPanel()->getId() . '|' . $this->storedIdentifier($user));
    }

    /**
     * The identifier column may compare accent- or case-insensitively, so only exact matches belong to this user.
     *
     * @return Collection<int, OtpCode>
     */
    protected function codesFor(Authenticatable $user): Collection
    {
        $column = $this->plugin()->getIdentifierColumn();
        $identifier = $this->storedIdentifier($user);

        return OtpCode::query()
            ->where('panel_id', Filament::getCurrentPanel()->getId())
            ->where($column, $identifier)
            ->latest('id')
            ->get()
            ->filter(fn (OtpCode $code): bool => $code->getAttribute($column) === $identifier)
            ->values();
    }

    protected function generateCode(Authenticatable $user): void
    {
        $length = $this->plugin()->getOtpCodeLength();

        $this->otpCode = str_pad(random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        $this->codesFor($user)->each->delete();

        OtpCode::create([
            'panel_id' => Filament::getCurrentPanel()->getId(),
            $this->plugin()->getIdentifierColumn() => $this->storedIdentifier($user),
            'code' => Hash::make($this->otpCode),
            'expires_at' => now()->addSeconds($this->plugin()->getOtpCodeExpiresIn()),
        ]);
    }

    public function sendOtp(): void
    {

        if (! $this->rateLimiter()) {
            return;
        }

        $data = $this->form->getState();

        $this->checkCredentials($data);
    }

    #[On('resendCode')]
    public function resendCode(): void
    {
        if (! $this->rateLimiter()) {
            return;
        }

        $this->resendRateLimiter();

        // Resend must not skip the password check that sendOtp() enforces.
        if ((! $this->isPasswordless()) && (! Filament::auth()->validate($this->getCredentialsFromFormData($this->data)))) {
            $this->throwFailureValidationException();
        }

        $this->requestCode($this->findUser($this->data));
    }

    // Answers the same way whether or not the identifier belongs to a panel user, so the form cannot reveal accounts.
    protected function requestCode(?Authenticatable $user): void
    {
        $this->identifier = (string) ($this->data[$this->plugin()->getIdentifierFormField()] ?? '');
        $this->email = $this->identifier;

        // The timebox keeps a known account's hashing and mailing from showing up in the response time.
        app(Timebox::class)->call(function () use ($user): void {
            if (! $user) {
                return;
            }

            $this->generateCode($user);

            // Route to the stored value, never the typed one: the lookup may match through collation folding.
            $this->notificationRoute = $this->storedIdentifier($user);

            $notificationClass = $this->plugin()->getNotificationClass();

            $this->notify(new $notificationClass($this->otpCode, $this->plugin()->getOtpCodeExpiresIn()));
        }, (int) config('auth.timebox_duration', 200_000));

        $this->dispatch('countDownStarted');

        $this->step = 2;

        Notification::make()
            ->title(__('filament-otp-login::translations.notifications.title'))
            ->body(__('filament-otp-login::translations.notifications.body', ['seconds' => $this->plugin()->getOtpCodeExpiresIn()]))
            ->success()
            ->send();
    }

    public function form(Schema $schema): Schema
    {
        $components = [
            $this->getEmailFormComponent(),
        ];

        if (! $this->isPasswordless()) {
            $components[] = $this->getPasswordFormComponent();
        }

        $components[] = $this->getRememberFormComponent();

        return $schema
            ->components($components);
    }

    public function otpForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getOtpCodeFormComponent(),
            ])
            ->statePath('data');
    }

    protected function getOtpCodeFormComponent(): Component
    {
        return OneTimeCodeInput::make('otp')
            ->label(__('filament-otp-login::translations.otp_code'))
            ->length($this->plugin()->getOtpCodeLength())
            ->hint(new HtmlString('<button type="button" wire:click="goBack()" class="focus:outline-none font-bold focus:underline hover:text-primary-400 text-primary-600 text-sm">' . __('filament-otp-login::translations.view.go_back') . '</button>'))
            ->required();
    }

    public function goBack(): void
    {
        $this->step = 1;
    }

    /**
     * @return array<Action | ActionGroup>
     */
    public function getFormActions(): array
    {
        return [
            $this->getAuthenticateFormAction(),
        ];
    }

    /**
     * @return array<Action | ActionGroup>
     */
    public function getOtpFormActions(): array
    {
        return [
            $this->getSendOtpAction(),
        ];
    }

    protected function getSendOtpAction(): Action
    {
        return Action::make('send-otp')
            ->label(__('filament-otp-login::translations.view.verify'))
            ->submit('sendOtp');
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label(__('filament-panels::auth/pages/login.form.actions.authenticate.label'))
            ->submit('authenticate');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        $credentials = [
            $this->plugin()->getUserIdentifierColumn() => $data[$this->plugin()->getIdentifierFormField()],
        ];

        if ($this->isPasswordless()) {
            return $credentials;
        }

        return $credentials + ['password' => $data['password']];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function getUserFromFormData(array $data): Authenticatable
    {
        return $this->findUser($data) ?? $this->throwFailureValidationException();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function findUser(array $data): ?Authenticatable
    {
        $userModel = $this->plugin()->getUserModel();

        $user = $userModel::query()
            ->where($this->plugin()->getUserIdentifierColumn(), $data[$this->plugin()->getIdentifierFormField()] ?? null)
            ->first();

        if ((! $user) || (! $this->belongsToPanelGuard($user))) {
            return null;
        }

        if (($user instanceof FilamentUser) && (! $user->canAccessPanel(Filament::getCurrentPanel()))) {
            return null;
        }

        return $user;
    }

    // The panel guard restores the session by id through its own model, so a user of another model must not sign in.
    protected function belongsToPanelGuard(Authenticatable $user): bool
    {
        $model = $this->plugin()->getPanelGuardModel();

        return ($model === null) || ($user instanceof $model);
    }

    protected function storedIdentifier(Authenticatable $user): string
    {
        return (string) data_get($user, $this->plugin()->getUserIdentifierColumn());
    }

    protected function getEmailFormComponent(): Component
    {
        $input = TextInput::make($this->plugin()->getIdentifierFormField())
            ->label($this->plugin()->getIdentifierLabel())
            ->required()
            ->autocomplete()
            ->autofocus();

        return match ($this->plugin()->getIdentifierType()) {
            'email' => $input->email(),
            'tel', 'phone' => $input->tel(),
            default => $input,
        };
    }

    public function routeNotificationForMail(): string
    {
        return $this->notificationRoute;
    }

    public function routeNotificationForVonage(): string
    {
        return $this->notificationRoute;
    }

    protected function ensureUserCanAccessPanel(?Authenticatable $user): void
    {
        if (
            ($user instanceof FilamentUser) &&
            (! $user->canAccessPanel(Filament::getCurrentPanel()))
        ) {
            Filament::auth()->logout();

            $this->throwFailureValidationException();
        }
    }

    protected function checkCanLoginDirectly($data)
    {
        $user = Filament::auth()->getProvider()->retrieveByCredentials($this->getCredentialsFromFormData($data)); // @phpstan-ignore-line

        if (
            ($user instanceof CanLoginDirectly) &&
            ($user->canLoginDirectly())
        ) {
            $this->doLogin();

            $path = Filament::getCurrentPanel()->getPath();

            return redirect()->intended($path);
        } else {
            $this->requestCode($this->findUser($data));
        }
    }

    protected function checkCredentials($data): void
    {
        if ($this->isPasswordless()) {
            $this->requestCode($this->findUser($data));

            return;
        }

        if (! Filament::auth()->validate($this->getCredentialsFromFormData($data))) {
            $this->throwFailureValidationException();
        }

        $this->checkCanLoginDirectly($data);
    }
}
