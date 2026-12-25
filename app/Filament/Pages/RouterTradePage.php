<?php

namespace App\Filament\Pages;

use App\Enums\DocumentStatus;
use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\DeviceSales\DeviceSaleResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Models\DeviceSale;
use App\Models\DeviceType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PeriodClosing;
use App\Services\AccountingPeriods;
use App\Services\RouterTrade;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «مبيعات ومشتريات الراوترات»: router sales and purchases, their profit since this section's own
 * «تصفير», and moving existing sales/purchases here (or back) from the general lists.
 */
class RouterTradePage extends Page
{
    protected string $view = 'filament.pages.router-trade';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWifi;

    protected static string|UnitEnum|null $navigationGroup = 'المالية';

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'مبيعات ومشتريات الراوترات';

    protected static ?string $slug = 'router-trade';

    public static function canAccess(): bool
    {
        return auth()->user()->can('routers.view');
    }

    /** The sale or purchase an «تعديل / نقل» acts on: the table row, or the one named in the arguments. */
    private static function item(?Model $record, array $arguments): Expense|DeviceSale|null
    {
        if ($record instanceof Expense || $record instanceof DeviceSale) {
            return $record;
        }

        return match ($arguments['kind'] ?? null) {
            'sale' => DeviceSale::find($arguments['id'] ?? 0),
            'purchase' => Expense::find($arguments['id'] ?? 0),
            default => null,
        };
    }

    /**
     * «تعديل / نقل»: edits the labels of a sale or a purchase (description, category or type, the other
     * party, notes) and chooses its section (general or routers). Never the amount or the box.
     */
    public static function editAction(): Action
    {
        return Action::make('editItem')->label('تعديل / نقل')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
            ->visible(fn (?Model $record = null) => auth()->user()->can('routers.manage') && (! $record || $record->status === DocumentStatus::Posted))
            ->modalHeading(fn (?Model $record = null, array $arguments = []) => 'تعديل '.(self::item($record, $arguments)?->number ?? ''))
            ->fillForm(function (?Model $record = null, array $arguments = []) {
                $item = self::item($record, $arguments);
                if (! $item) {
                    return [];
                }

                return $item instanceof Expense
                    ? ['section' => $item->is_router ? 'routers' : 'general', 'description' => $item->description, 'category_id' => $item->category_id, 'paid_to' => $item->paid_to, 'notes' => $item->notes]
                    : ['section' => $item->is_router ? 'routers' : 'general', 'description' => $item->description, 'item_type_id' => $item->item_type_id, 'buyer_name' => $item->buyer_name, 'notes' => $item->notes];
            })
            ->schema(function (?Model $record = null, array $arguments = []) {
                $item = self::item($record, $arguments);
                $sale = $item instanceof DeviceSale;

                return [
                    Text::make($item ? 'المبلغ: '.Money::format((int) ($sale ? $item->total_amount : $item->amount)).' · لا يتغيّر المبلغ ولا الصندوق، فقط القسم والبيانات.' : ''),
                    ToggleButtons::make('section')->label('القسم')->inline()->required()
                        ->options(['general' => $sale ? 'المبيعات العامة' : 'المشتريات العامة', 'routers' => 'مبيعات ومشتريات الراوترات']),
                    TextInput::make('description')->label('الوصف')->required(),
                    $sale
                        ? Select::make('item_type_id')->label('النوع')->options(fn () => DeviceType::pluck('name_ar', 'id'))->required()
                        : Select::make('category_id')->label('الفئة')->options(fn () => ExpenseCategory::pluck('name_ar', 'id'))->required(),
                    $sale ? TextInput::make('buyer_name')->label('اسم المشتري') : TextInput::make('paid_to')->label('الجهة المستلمة'),
                    Textarea::make('notes')->label('ملاحظات')->rows(2),
                ];
            })
            ->action(function (array $data, Action $action, ?Model $record = null, array $arguments = []) {
                $item = self::item($record, $arguments);
                if (! $item) {
                    return;
                }
                $data['is_router'] = ($data['section'] ?? 'general') === 'routers';
                unset($data['section']);
                try {
                    $moved = (bool) $item->is_router !== $data['is_router'];
                    app(RouterTrade::class)->edit($item, $data);
                } catch (BusinessRuleException|AuthorizationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($moved ? ($data['is_router'] ? 'نُقلت إلى مبيعات ومشتريات الراوترات' : 'رجعت إلى المبيعات والمشتريات العامة') : 'تم الحفظ')->send();
            });
    }

    /** «تصحيح الصندوق» of a router sale, from its row: mountAction('changeSaleBox', {id}). */
    public function changeSaleBoxAction(): Action
    {
        return DeviceSaleResource::changeBoxAction();
    }

    /** The rows of the lists on this page open it with mountAction('editItem', {kind, id}). */
    public function editItemAction(): Action
    {
        return self::editAction();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeviceSaleResource::recordAction(router: true)->color('success'),
            ExpenseResource::recordAction(router: true)->color('warning'),
            Action::make('resetRouters')->label('تصفير الراوترات')->icon(Heroicon::OutlinedLockClosed)->color('danger')
                ->visible(fn () => auth()->user()->can('routers.reset'))
                ->modalHeading('تصفير مبيعات ومشتريات الراوترات')
                ->schema([
                    Text::make(function () {
                        $t = app(RouterTrade::class)->totals();

                        return 'منذ '.$t['since']->setTimezone(config('app.timezone'))->format('Y/m/d H:i').': المبيعات '.Money::format($t['sales'])
                            .' · المشتريات '.Money::format($t['purchases']).' · الربح '.Money::format($t['difference'])
                            .'. التصفير يحفظ هذه المجاميع في سجل التصفير ويبدأ العدّ من الصفر الآن. لا يحذف أي عملية ولا يغيّر أي رصيد.';
                    }),
                    Textarea::make('notes')->label('ملاحظات')->rows(2),
                ])
                ->requiresConfirmation()
                ->action(function (array $data, Action $action) {
                    try {
                        $closing = app(RouterTrade::class)->close($data['notes'] ?? null);
                    } catch (BusinessRuleException|AuthorizationException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                        $action->halt();

                        return;
                    }
                    Notification::make()->success()->title('تم تصفير الراوترات')->body('الربح المحفوظ: '.Money::format($closing->total))->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $trade = app(RouterTrade::class);
        $totals = $trade->totals();

        return [
            'totals' => $totals,
            'operations' => app(AccountingPeriods::class)->operations($totals['since'], CarbonImmutable::now()->addSecond(), exact: true, routers: true),
            'closings' => PeriodClosing::with('closer')->where('scope', 'routers')->latest('ends_at')->limit(24)->get(),
            'canEdit' => auth()->user()->can('routers.manage'),
            'canChangeBox' => auth()->user()->can('sales.change_box'),
        ];
    }
}
