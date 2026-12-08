<?php

namespace App\Filament\Resources\Subscribers\Pages;

use App\Filament\Actions\ActivationReminderActions;
use App\Filament\Actions\NoteActions;
use App\Filament\Actions\Operations;
use App\Filament\Resources\Blacklist\BlacklistResource;
use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\Subscribers\SubscriberResource;
use App\Services\SubscriberService;
use App\Support\Arabic;
use App\Support\MapLinks;
use App\Support\SubscriberFlags;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewSubscriber extends ViewRecord
{
    protected static string $resource = SubscriberResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->full_name.($this->getRecord()->whatsapp_muted ? ' 🔕' : '');
    }

    /** «إيقاف رسائل الواتساب» on or off for this subscriber. */
    private function muteAction(): Action
    {
        $muted = fn () => (bool) $this->getRecord()->whatsapp_muted;

        return Action::make('whatsappMute')
            ->label(fn () => $muted() ? 'تشغيل رسائل الواتساب' : 'إيقاف رسائل الواتساب')
            ->icon(fn () => $muted() ? Heroicon::OutlinedBellAlert : Heroicon::OutlinedBellSlash)
            ->color(fn () => $muted() ? 'warning' : 'gray')
            ->visible(fn () => auth()->user()->can('subscribers.update'))
            ->requiresConfirmation()
            ->modalHeading(fn () => $muted() ? 'تشغيل رسائل الواتساب لهذا المشترك؟' : 'إيقاف رسائل الواتساب لهذا المشترك؟')
            ->modalDescription(fn () => $muted()
                ? 'ترجع توصله الرسائل التلقائية (التفعيل، الانتهاء، الديون، الدفعات) من الآن.'
                : 'ما توصله أي رسالة واتساب (تفعيل، انتهاء، دين، دفعة، جماعية أو تذكير) حتى تشغّلها، والرسائل المنتظرة له تُلغى. تقدر تعدّل عليه بدون ما يوصله شي. تنبيهات الموظفين تبقى.')
            ->action(function () use ($muted) {
                app(SubscriberService::class)->setWhatsappMuted($this->getRecord(), ! $muted());
                Notification::make()->success()->title($muted() ? 'أوقفت رسائل الواتساب لهذا المشترك' : 'رجعت رسائل الواتساب لهذا المشترك')->send();
            });
    }

    /**
     * «واتساب»: one button with a single number; with two, a menu to open a chat with either, and
     * the choice of which number gets the messages (the company's may be out of use).
     */
    private function whatsappActions(): array
    {
        $subscriber = $this->getRecord();
        $chat = fn (string $name, string $label, ?string $phone) => Action::make($name)->label($label)->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')
            ->url('https://wa.me/'.preg_replace('/^00/', '', Arabic::phone((string) $phone)))->openUrlInNewTab();
        if (blank($subscriber->alt_phone)) {
            return [$chat('whatsapp', 'واتساب', $subscriber->phone)];
        }
        $usesAlt = (bool) $subscriber->notify_alt_phone;

        return [ActionGroup::make([
            $chat('whatsappFirst', 'واتساب الرقم الأول: '.$subscriber->phone.($usesAlt ? '' : ' ✓'), $subscriber->phone),
            $chat('whatsappSecond', 'واتساب الرقم الثاني: '.$subscriber->alt_phone.($usesAlt ? ' ✓' : ''), $subscriber->alt_phone),
            Action::make('notifyPhone')
                ->label($usesAlt ? 'الرسائل تصل للرقم الثاني ← حوّلها للأول' : 'الرسائل تصل للرقم الأول ← حوّلها للثاني')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->visible(fn () => auth()->user()->can('subscribers.update'))
                ->requiresConfirmation()
                ->modalHeading('رقم رسائل الواتساب')
                ->modalDescription(fn () => 'من الآن تصل رسائل المشترك (التفعيل، الانتهاء، الديون، الدفعات، الجماعية، التذكيرات) إلى: '.($usesAlt ? $subscriber->phone.' (الأول)' : $subscriber->alt_phone.' (الثاني)'))
                ->action(function () use ($usesAlt) {
                    app(SubscriberService::class)->setNotifyAltPhone($this->getRecord(), ! $usesAlt);
                    Notification::make()->success()->title('تغيّر رقم رسائل الواتساب')->send();
                }),
        ])->label('واتساب')->icon(Heroicon::OutlinedChatBubbleLeftRight)->button()->color('gray')];
    }

    /**
     * «الاتجاه»: directions to the house in the map app the employee picks (\App\Support\MapLinks), only when
     * its location is saved (the location page, else the GPS the company site gave the account).
     */
    private function directionsAction(): ActionGroup
    {
        $point = function (): ?array {
            $location = $this->getRecord()->location;
            if ($location?->hasCoordinates()) {
                return [$location->latitude, $location->longitude];
            }

            return MapLinks::parse($this->getRecord()->accounts()->whereNotNull('gps')->orderBy('id')->value('gps'));
        };
        $actions = [];
        foreach (MapLinks::APPS as $app => $label) {
            $action = Action::make("directions_{$app}")->label($label)
                ->url(fn () => ($p = $point()) ? MapLinks::for(...$p)[$app] : null, shouldOpenInNewTab: MapLinks::newTab($app));
            // Darbuna takes no location link: the coordinates are copied first, to paste in its search.
            $actions[] = $app === 'darbuna'
                ? $action->extraAttributes(fn () => ($p = $point()) ? ['onclick' => MapLinks::darbunaJs(MapLinks::coordinates(...$p))] : [])
                : $action;
        }
        $actions[] = Action::make('directions_copy')->label('📋 نسخ الإحداثيات')
            ->alpineClickHandler(fn () => ($p = $point()) ? MapLinks::copyJs(MapLinks::coordinates(...$p))
                ."; new FilamentNotification().title('نُسخت الإحداثيات: ".MapLinks::coordinates(...$p)."').success().send()" : '');

        return ActionGroup::make($actions)->label('الاتجاه')->icon(Heroicon::OutlinedMapPin)->color('success')->button()
            ->visible(fn () => auth()->user()->can('locations.directions') && $point() !== null);
    }

    protected function getHeaderActions(): array
    {
        return [
            NoteActions::open('subscriberNotes', $this->getRecord()),
            Operations::activate(),
            $this->directionsAction(),
            ActivationReminderActions::set($this->getRecord()),
            ActivationReminderActions::cancel($this->getRecord()),
            Operations::pay(),
            DebtResource::manualDebtAction($this->getRecord()->accounts()->count() === 1 ? $this->getRecord()->accounts()->first() : null),
            Action::make('call')->label('اتصال')->icon(Heroicon::OutlinedPhone)->color('gray')
                ->url(fn () => 'tel:'.$this->getRecord()->phone),
            ...$this->whatsappActions(),
            $this->muteAction(),
            ActionGroup::make([
                BlacklistResource::addAction($this->getRecord()),
            ])->label('المزيد')->button()->color('gray')
                ->visible(fn () => auth()->user()->can('blacklist.manage') && ! SubscriberFlags::blacklisted($this->getRecord()->id)),
            EditAction::make(),
        ];
    }
}
