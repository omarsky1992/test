<?php

namespace App\Filament\Resources\SecondaryPurchases;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\SecondaryPurchases\Pages\ListSecondaryPurchases;
use App\Models\SecondaryPurchase;
use App\Models\Subscriber;
use App\Services\SecondaryPurchaseService;
use App\Support\Money;
use App\Support\SubscriberFlags;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * «المشتريات الثانوية»: their own list beside the secondary sales. Nothing here touches a box, a debt,
 * the general sales, purchases or profit, and nothing shows on the subscriber.
 */
class SecondaryPurchaseResource extends Resource
{
    protected static ?string $model = SecondaryPurchase::class;

    protected static ?string $slug = 'secondary-purchases';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = 'المالية';

    protected static ?int $navigationSort = 9;

    protected static ?string $modelLabel = 'شراء ثانوي';

    protected static ?string $pluralModelLabel = 'المشتريات الثانوية';

    public static function canViewAny(): bool
    {
        return auth()->user()->can('secondary_purchases.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $posted = fn ($query) => $query->where('status', 'posted');

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['subscriber', 'creator', 'sale']))
            ->recordClasses(fn (SecondaryPurchase $r) => $r->subscriber_id ? SubscriberFlags::rowClass($r->subscriber_id) : null)
            ->defaultSort('purchased_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('الرقم')->weight('bold')->searchable(),
                TextColumn::make('purchased_at')->label('التاريخ')->dateTime('Y/m/d H:i')->sortable(),
                TextColumn::make('description')->label('المادة')->wrap()->searchable()->description(fn (SecondaryPurchase $r) => $r->supplier ? 'من: '.$r->supplier : null),
                TextColumn::make('subscriber.full_name')->label('عند المشترك')->placeholder('—'),
                TextColumn::make('amount')->label('سعر الشراء')->formatStateUsing(fn ($state) => Money::format($state, false))
                    ->summarize(Sum::make()->label('المشتريات')->query($posted)->formatStateUsing(fn ($state) => Money::format((int) $state))),
                TextColumn::make('charged_amount')->label('السعر المحسوب عليه')->formatStateUsing(fn ($state) => Money::format((int) $state, false))->placeholder('—')
                    ->summarize(Sum::make()->label('المحسوب')->query($posted)->formatStateUsing(fn ($state) => Money::format((int) $state))),
                TextColumn::make('profit')->label('الربح')->placeholder('—')
                    ->state(fn (SecondaryPurchase $r) => $r->charged_amount === null ? null : $r->charged_amount - $r->amount)
                    ->formatStateUsing(fn ($state) => Money::format((int) $state, false))
                    ->color(fn ($state) => $state === null ? null : ($state < 0 ? 'danger' : 'success')),
                TextColumn::make('sale.number')->label('البيع المرتبط')->placeholder('—')->toggleable(),
                TextColumn::make('creator.name')->label('سجّله')->placeholder('—'),
                TextColumn::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn (string $state) => SecondaryPurchase::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => $state === 'posted' ? 'success' : 'gray')
                    ->description(fn (SecondaryPurchase $r) => $r->void_reason),
            ])
            ->filters([
                SelectFilter::make('status')->label('الحالة')->options(SecondaryPurchase::STATUSES),
            ])
            ->recordActions([
                Action::make('void')->label('إلغاء')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->visible(fn (SecondaryPurchase $r) => $r->status === 'posted' && auth()->user()->can('secondary_purchases.void'))
                    ->requiresConfirmation()
                    ->modalDescription('يلغي الشراء، والبيع الثانوي المرتبط بيه إذا انسجل وياه.')
                    ->schema([Textarea::make('reason')->label('السبب')->required()->maxLength(300)])
                    ->action(function (array $data, SecondaryPurchase $record, Action $action) {
                        self::run($action, fn () => app(SecondaryPurchaseService::class)->void($record, $data['reason']), 'أُلغي الشراء');
                    }),
            ]);
    }

    public static function recordAction(): Action
    {
        return Action::make('newSecondaryPurchase')->label('تسجيل شراء ثانوي')->icon(Heroicon::OutlinedPlus)
            ->visible(fn () => auth()->user()->can('secondary_purchases.create'))
            ->fillForm(fn () => ['idempotency_key' => (string) Str::uuid()])
            ->modalDescription('يُحسب وحده: ما يدخل الصناديق ولا المبيعات والمشتريات العامة ولا الربح، وما يطلع بحساب المشترك ولا يغيّر أي رصيد أو دين.')
            ->schema([
                Hidden::make('idempotency_key'),
                TextInput::make('description')->label('المادة المشتراة')->required()->maxLength(200)->placeholder('مثال: كيبل 50 متر + كونكتر'),
                Select::make('subscriber_id')->label('عند أي مشترك (اختياري)')->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Subscriber::query()->search($search)->limit(20)->pluck('full_name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => Subscriber::find($value)?->full_name),
                TextInput::make('amount')->label('سعر الشراء')->integer()->minValue(1)->suffix('د.ع')->required()->live(onBlur: true),
                TextInput::make('charged_amount')->label('السعر المحسوب عليه (اختياري)')->integer()->minValue(0)->suffix('د.ع')->live(onBlur: true)
                    ->helperText(fn (Get $get) => filled($get('charged_amount')) && filled($get('amount'))
                        ? 'الربح: '.Money::format((int) $get('charged_amount') - (int) $get('amount')).' · ينسجل بيع ثانوي بهذا السعر تلقائياً'
                        : 'إذا تكتبه ينسجل بيع ثانوي مرتبط بيه تلقائياً.'),
                TextInput::make('supplier')->label('اشتريتها من (اختياري)')->maxLength(120),
                Textarea::make('notes')->label('ملاحظات')->rows(2),
            ])
            ->action(function (array $data, Action $action) {
                self::run($action, fn () => app(SecondaryPurchaseService::class)->record(
                    $data['description'], (int) $data['amount'],
                    filled($data['charged_amount'] ?? null) ? (int) $data['charged_amount'] : null,
                    filled($data['subscriber_id'] ?? null) ? (int) $data['subscriber_id'] : null,
                    $data['supplier'] ?? null, $data['notes'] ?? null, $data['idempotency_key'] ?? null,
                ), 'سُجّل الشراء الثانوي');
            });
    }

    private static function run(Action $action, \Closure $callback, string $done): void
    {
        try {
            $callback();
            Notification::make()->success()->title($done)->send();
        } catch (BusinessRuleException|AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListSecondaryPurchases::route('/')];
    }
}
