<?php

namespace App\Filament\Pages\Auth;

use App\Enums\DocumentStatus;
use App\Models\Payment;
use App\Support\SubscriberStatus;
use Carbon\CarbonImmutable;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Employees sign in with a username, not an email. Disabled users cannot sign in.
 *
 * «الراوتر يرحب بيك» (view `filament.interface.login-router`, render hook AUTH_LOGIN_FORM_BEFORE): a router
 * above the form follows the username, closes its eyes on the password and, once signed in, cheers and
 * flips the card to a short welcome (greeting, name and a few numbers the user may see) before going on.
 * The sign-in itself is Filament's (rate limit, «تذكرني», the checks); the page only waits WELCOME_MS
 * before the same redirect, and that redirect never depends on the animation's script.
 */
class Login extends BaseLogin
{
    public const WELCOME_MS = 2600;

    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $user = Filament::auth()->user();
        if ($response === null || $user === null) {
            return $response;
        }
        $url = session()->pull('url.intended', Filament::getUrl());
        $this->dispatch('subs-welcome', ...$this->welcome($user));
        $this->js('setTimeout(() => window.location.assign('.json_encode($url).'), '.self::WELCOME_MS.')');

        return null;
    }

    /** What the welcome card shows: only numbers the user is allowed to see. */
    protected function welcome($user): array
    {
        $tz = config('app.timezone');
        $now = CarbonImmutable::now($tz);
        $tiles = [];
        try {
            if ($user->can('subscribers.view')) {
                $tiles[] = ['label' => 'مشتركين فعّالين', 'value' => SubscriberStatus::apply(SubscriberStatus::base(), 'active')->count()];
                $tiles[] = ['label' => 'يجب التفعيل', 'value' => SubscriberStatus::apply(SubscriberStatus::base(), 'must_activate')->count()];
            }
            $today = Payment::where('status', DocumentStatus::Posted)->where('received_at', '>=', $now->startOfDay());
            if ($user->can('payments.view')) {
                $tiles[] = ['label' => 'مقبوضات اليوم', 'value' => (int) $today->sum('amount'), 'money' => true];
            } else {
                $tiles[] = ['label' => 'قبضك اليوم', 'value' => (int) $today->where('created_by', $user->id)->sum('amount'), 'money' => true];
            }
        } catch (\Throwable $e) {
            report($e); // the welcome is decoration: never let it stop a sign-in
            $tiles = [];
        }

        return [
            'greeting' => $now->hour < 12 ? 'صباح الخير' : 'مساء الخير',
            'name' => (string) $user->name,
            'date' => $now->locale('ar')->translatedFormat('l j F'),
            'tiles' => $tiles,
        ];
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('username')
            ->label('اسم المستخدم')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'username' => $data['username'],
            'password' => $data['password'],
            'is_active' => true,
        ];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.username' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }
}
