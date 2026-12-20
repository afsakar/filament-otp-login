<?php

namespace Afsakar\FilamentOtpLogin\Filament\Pages;

use Afsakar\FilamentOtpLogin\Filament\Forms\OtpInput;
use Afsakar\FilamentOtpLogin\Models\Contracts\CanLoginDirectly;
use Afsakar\FilamentOtpLogin\Models\OtpCode;
use Afsakar\FilamentOtpLogin\Notifications\SendOtpCode;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Actions\Action as ActionComponent;
use Filament\Forms\Components\Component;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Pages\Auth\Login as BaseLogin;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class Login extends BaseLogin
{
    use InteractsWithFormActions;
    use Notifiable;
    use WithRateLimiting;

    protected static string $view = 'filament-otp-login::pages.login';

    public ?array $data = [];

    public int $step = 1;

    // Not public: Livewire would send the account's stored address back to the browser.
    protected string $email = '';

    public int $countDown = 120;

    public function mount(): void
    {

        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        $this->form->fill();

        $this->countDown = config('filament-otp-login.otp_code.expires');
    }

    protected function rateLimiter(string $method): bool
    {
        try {
            $this->rateLimit(5, method: $method);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title(__('filament-panels::pages/auth/login.notifications.throttled.title', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]))
                ->body(array_key_exists('body', __('filament-panels::pages/auth/login.notifications.throttled') ?: []) ? __('filament-panels::pages/auth/login.notifications.throttled.body', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]) : null)
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    public function authenticate(): ?LoginResponse
    {
        if (! $this->rateLimiter('authenticate')) {
            return null;
        }

        $user = $this->pendingUser() ?? $this->throwInvalidCode();

        $this->verifyCode($user);

        session()->forget($this->pendingUserKey());

        $this->doLogin($user);

        return app(LoginResponse::class);
    }

    protected function doLogin(Authenticatable $user): void
    {
        if (
            ($user instanceof FilamentUser) &&
            (! $user->canAccessPanel(Filament::getCurrentPanel()))
        ) {
            $this->throwFailureValidationException();
        }

        Filament::auth()->login($user, (bool) ($this->data['remember'] ?? false));

        session()->regenerate();
    }

    protected function verifyCode(Authenticatable $user): void
    {
        $email = $this->storedEmail($user);
        $attemptsKey = $this->verificationAttemptsKey($email);

        // Counted before the compare and per account, so parallel requests and new client IPs get no extra guesses.
        if (RateLimiter::hit($attemptsKey) > 5) {
            $seconds = RateLimiter::availableIn($attemptsKey);

            throw ValidationException::withMessages([
                'data.otp' => __('filament-panels::pages/auth/login.notifications.throttled.title', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        $code = $this->codesFor($email)->first();

        if ((! $code) || (! Hash::check((string) ($this->data['otp'] ?? ''), $code->code))) {
            $this->throwInvalidCode();
        }

        if (! $code->isValid()) {
            throw ValidationException::withMessages([
                'data.otp' => __('filament-otp-login::translations.validation.expired_code'),
            ]);
        }

        RateLimiter::clear($attemptsKey);

        $this->dispatch('codeVerified');

        $code->delete();
    }

    protected function throwInvalidCode(): never
    {
        throw ValidationException::withMessages([
            'data.otp' => __('filament-otp-login::translations.validation.invalid_code'),
        ]);
    }

    protected function generateCode(Authenticatable $user): string
    {
        $length = (int) config('filament-otp-login.otp_code.length');
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $email = $this->storedEmail($user);

        $this->codesFor($email)->each->delete();

        OtpCode::create([
            'panel_id' => Filament::getCurrentPanel()->getId(),
            'email' => $email,
            'code' => Hash::make($code),
            'expires_at' => now()->addSeconds(config('filament-otp-login.otp_code.expires')),
        ]);

        return $code;
    }

    /**
     * @return Collection<int, OtpCode>
     */
    protected function codesFor(string $email): Collection
    {
        // An accent-insensitive collation also returns look-alike addresses, so keep exact matches only.
        return OtpCode::query()
            ->where('panel_id', Filament::getCurrentPanel()->getId())
            ->where('email', $email)
            ->latest('id')
            ->get()
            ->filter(fn (OtpCode $code): bool => $code->email === $email)
            ->values();
    }

    public function sendOtp(): void
    {
        if (! $this->rateLimiter('sendOtp')) {
            return;
        }

        $data = $this->form->getState();

        $this->checkCredentials($data);
    }

    #[On('resendCode')]
    public function resendCode(): void
    {
        if (! $this->rateLimiter('resendCode')) {
            return;
        }

        $this->sendOtpToUser($this->pendingUser() ?? $this->throwFailureValidationException());
    }

    protected function sendOtpToUser(Authenticatable $user): void
    {
        $code = $this->generateCode($user);

        // Mail the stored address: an accent-insensitive collation also matches look-alike typed addresses.
        $this->email = $this->storedEmail($user);

        $notificationClass = config('filament-otp-login.notification_class', SendOtpCode::class);

        $this->notify(new $notificationClass($code));

        $this->dispatch('countDownStarted');

        Notification::make()
            ->title(__('filament-otp-login::translations.notifications.title'))
            ->body(__('filament-otp-login::translations.notifications.body', ['seconds' => config('filament-otp-login.otp_code.expires')]))
            ->success()
            ->send();
    }

    // The account that passed the password step, kept server side so later steps never trust the typed email.
    protected function pendingUser(): ?Authenticatable
    {
        $pending = session()->get($this->pendingUserKey());

        // A passed password step counts as recent for as long as Laravel's password confirmation does.
        if ((! is_array($pending)) || ($pending['at'] < now()->subSeconds((int) config('auth.password_timeout', 10800))->getTimestamp())) {
            return null;
        }

        return Filament::auth()->getProvider()->retrieveById($pending['id']); // @phpstan-ignore-line
    }

    protected function pendingUserKey(): string
    {
        return 'filament-otp-login.pending-user.' . Filament::getCurrentPanel()->getId();
    }

    protected function storedEmail(Authenticatable $user): string
    {
        return (string) data_get($user, 'email');
    }

    protected function verificationAttemptsKey(string $email): string
    {
        return 'filament-otp-login:verification-attempts:' . sha1(Filament::getCurrentPanel()->getId() . '|' . $email);
    }

    public function form(Form $form): Form
    {
        return $form;
    }

    /**
     * @return array<int | string, string | Form>
     */
    protected function getForms(): array
    {
        return [
            'form' => $this->form(
                $this->makeForm()
                    ->schema([
                        $this->getEmailFormComponent(),
                        $this->getPasswordFormComponent(),
                        $this->getRememberFormComponent(),
                    ])
                    ->statePath('data'),
            ),
            'otpForm' => $this->form(
                $this->makeForm()
                    ->schema([
                        $this->getOtpCodeFormComponent(),
                    ])
                    ->statePath('data'),
            ),
        ];
    }

    protected function getOtpCodeFormComponent(): Component
    {
        return OtpInput::make('otp')
            ->label(__('filament-otp-login::translations.otp_code'))
            ->hint(new HtmlString('<button type="button" wire:click="goBack()" class="focus:outline-none font-bold focus:underline hover:text-primary-400 text-primary-600 text-sm">' . __('filament-otp-login::translations.view.go_back') . '</button>'))
            ->required();
    }

    public function goBack(): void
    {
        session()->forget($this->pendingUserKey());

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

    protected function goBackAction(): ActionComponent
    {
        return ActionComponent::make('go-back')
            ->label(__('filament-otp-login::translations.view.go_back'))
            ->action(fn () => $this->goBack());
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label(__('filament-panels::pages/auth/login.form.actions.authenticate.label'))
            ->submit('authenticate');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            'email' => $data['email'],
            'password' => $data['password'],
        ];
    }

    protected function checkCanLoginDirectly($data): void
    {
        $user = Filament::auth()->getProvider()->retrieveByCredentials($this->getCredentialsFromFormData($data)); // @phpstan-ignore-line

        // Same failure as a wrong password, so step 1 does not reveal valid passwords of accounts without panel access.
        if (
            (! $user) ||
            (($user instanceof FilamentUser) && (! $user->canAccessPanel(Filament::getCurrentPanel())))
        ) {
            $this->throwFailureValidationException();
        }

        if (
            ($user instanceof CanLoginDirectly) &&
            ($user->canLoginDirectly())
        ) {
            $this->doLogin($user);

            $path = Filament::getCurrentPanel()->getPath();

            redirect()->intended($path);

            return;
        }

        session()->put($this->pendingUserKey(), ['id' => $user->getAuthIdentifier(), 'at' => now()->getTimestamp()]);

        $this->sendOtpToUser($user);

        // Step 2 no longer needs the password, so do not keep it in the Livewire snapshot.
        $this->data['password'] = null;

        $this->step = 2;
    }

    protected function checkCredentials($data): void
    {
        session()->forget($this->pendingUserKey());

        if (! Filament::auth()->validate($this->getCredentialsFromFormData($data))) {
            $this->throwFailureValidationException();
        }

        $this->checkCanLoginDirectly($data);
    }
}
