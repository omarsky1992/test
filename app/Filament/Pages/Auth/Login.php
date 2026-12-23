<?php

namespace App\Filament\Pages\Auth;

use App\Enums\DocumentStatus;
use App\Models\Payment;
use App\Services\Settings;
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
 * The sign-in page's look is chosen in Settings (STYLES, view `filament.interface.login-styles`, render hook
 * AUTH_LOGIN_FORM_BEFORE): each one reacts to the typing and, once signed in, shows a short welcome
 * (greeting, name and a few numbers the user may see) its own way before going on; «plain» goes straight in.
 * The sign-in itself is Filament's (rate limit, «تذكرني», the checks); the page only waits WELCOME_MS
 * before the same redirect, and that redirect never depends on the animation's script.
 */
class Login extends BaseLogin
{
    public const WELCOME_MS = 2600;

    /** The looks the admin picks from Settings → «شاشة الدخول» (`login.style`). */
    public const STYLES = [
        'router' => 'الراوتر يرحب بيك',
        'house' => 'الضوء يوصل للبيت',
        'portal' => 'البوابة',
        'map' => 'خريطة المشتركين',
        'lock' => 'المفتاح والباب',
        'plain' => 'بدون حركة',
    ];

    public static function style(): string
    {
        try {
            $style = (string) app(Settings::class)->get('login.style');
        } catch (\Throwable) {
            $style = 'router'; // the sign-in page must open even when settings cannot be read
        }

        return array_key_exists($style, self::STYLES) ? $style : 'router';
    }

    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $user = Filament::auth()->user();
        if ($response === null || $user === null || self::style() === 'plain') {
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
