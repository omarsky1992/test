<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\SubscriberCards\SubscriberCardResource;
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\ApplyUserTheme;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            ->login(Login::class)
            ->brandName(config('app.name'))
            ->font('IBM Plex Sans Arabic')
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->favicon('/icons/icon.svg')
            ->colors([
                'primary' => Color::Teal,
                'gray' => Color::Stone,
            ])
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->spa()
            ->globalSearchKeyBindings(['/', 'mod+k'])
            ->navigationGroups([
                NavigationGroup::make('العمليات اليومية'),
                NavigationGroup::make('المالية'),
                NavigationGroup::make('الموظفون'),
                NavigationGroup::make('التقارير'),
                NavigationGroup::make('واتساب')->collapsed(),
                NavigationGroup::make('الإدارة')->collapsed(),
            ])
            ->navigationItems([
                // A direct way to the secondary debts (renewals and 7-day activations), kept apart from the primary ones.
                NavigationItem::make('الديون الثانوية')
                    ->group('المالية')
                    ->sort(2)
                    ->icon('heroicon-o-clock')
                    // In the employee interface: the same subscriber cards as the primary debts (better on a phone).
                    ->url(fn (): string => auth()->user()?->usesEmployeeUi() && auth()->user()->can('accounts.view')
                        ? SubscriberCardResource::getUrl('index', ['tab' => 'secondary'])
                        : DebtResource::getUrl('index', ['tab' => 'secondary']))
                    ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.debts.index', 'filament.admin.resources.cards.index') && request()->query('tab') === 'secondary')
                    ->visible(fn (): bool => auth()->user()?->can('debts.view') ?? false),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => Blade::render(<<<'HTML'
                <link rel="manifest" href="/manifest.webmanifest">
                <meta name="theme-color" content="#0f766e">
                <meta name="apple-mobile-web-app-capable" content="yes">
                <link rel="apple-touch-icon" href="/icons/icon-192.png">
                <script>if ('serviceWorker' in navigator) { navigator.serviceWorker.register('/sw.js'); }</script>
            HTML))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.interface.styles')->render())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.interface.back-trail')->render())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.interface.location-map')->render())
            // Another client's managers see the platform's «اشتراكك سينتهي…» notice (never client 1).
            // «الراوتر يرحب بيك» on the sign-in page (App\Filament\Pages\Auth\Login).
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE, fn (): string => view('filament.interface.login-router')->render())
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => view('filament.interface.back-button')->render())
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => view('filament.interface.subscription-banner')->render())
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => view('filament.interface.topbar')->render())
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.interface.bottom-nav')->render())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                ApplyUserTheme::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
