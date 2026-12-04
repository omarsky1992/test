<?php

namespace App\Filament\Resources\Subscribers;

use App\Enums\DebtBucket;
use App\Enums\DebtStatus;
use App\Enums\SubscriberStatus;
use App\Filament\Resources\Subscribers\Pages\CreateSubscriber;
use App\Filament\Resources\Subscribers\Pages\EditSubscriber;
use App\Filament\Resources\Subscribers\Pages\ListSubscribers;
use App\Filament\Resources\Subscribers\Pages\ViewSubscriber;
use App\Models\Account;
use App\Models\Subscriber;
use App\Support\Arabic;
use App\Support\Money;
use App\Support\OpticalSignal;
use App\Support\SubscriberFlags;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

class SubscriberResource extends Resource
{
    protected static ?string $model = Subscriber::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'العمليات اليومية';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'مشترك';

    protected static ?string $pluralModelLabel = 'المشتركون';

    protected static ?string $recordTitleAttribute = 'full_name';

    public static function canViewAny(): bool
    {
        return auth()->user()->can('subscribers.view');
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('subscribers.create');
    }

    public static function canEdit($record): bool
    {
        return auth()->user()->can('subscribers.update');
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('بيانات المشترك')->columns(2)->schema([
                TextInput::make('full_name')->label('الاسم')->required()->maxLength(150),
                TextInput::make('phone')
                    ->label('رقم الهاتف المسجل في الشركة')
                    ->tel()
                    ->maxLength(20)
                    ->live(onBlur: true)
                    ->hint(fn (?string $state, ?Subscriber $record) => self::duplicatePhoneHint($state, $record))
                    ->hintColor('warning'),
                TextInput::make('alt_phone')->label('هاتف آخر')->tel()->maxLength(20),
                Select::make('status')->label('الحالة')->options(SubscriberStatus::class)->default('active')
                    ->visibleOn('edit')
                    ->disabled(fn () => ! auth()->user()->can('subscribers.archive')),
                Textarea::make('address')->label('العنوان')->rows(2),
                Textarea::make('notes')->label('ملاحظات')->rows(2),
            ]),
            Section::make('الحساب الأول (اليوزر)')->columns(3)->visibleOn('create')->schema(self::accountFields('account.')),
        ]);
    }

    /**
     * @return array<int, Component>
     */
    public static function accountFields(string $prefix = ''): array
    {
        return [
            TextInput::make("{$prefix}username")->label('يوزر الاشتراك')->required()->maxLength(80)
                ->unique('accounts', 'username', ignoreRecord: true)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make("{$prefix}secret")->label('الباسورد')->password()->revealable()->maxLength(100)
                ->helperText($prefix === '' ? 'اتركه فارغاً للإبقاء على الباسورد الحالي.' : null),
            TextInput::make("{$prefix}serial_number")->label('السيريال')->maxLength(60)->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make("{$prefix}phone")->label('هاتف الحساب')->tel()->maxLength(20),
            TextInput::make("{$prefix}fat_code")->label('الفات')->maxLength(50),
            TextInput::make("{$prefix}pole_number")->label('رقم العامود')->maxLength(50),
            TextInput::make("{$prefix}location_label")->label('البيت / الموقع')->placeholder('مثال: البيت الثاني')->maxLength(150),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)
                ->extraAttributes(fn (Subscriber $record) => SubscriberFlags::hasNotes($record->id) ? ['class' => 'subs-note-box'] : [])
                ->schema([
                    TextEntry::make('full_name')->label('الاسم')->weight('bold')->size('lg')
                        ->suffix(fn (Subscriber $r) => ($b = SubscriberFlags::badges($r->id)) !== '' ? ' '.$b : null)
                        ->helperText(fn (Subscriber $r) => SubscriberFlags::tooltip($r->id))
                        ->url(fn (Subscriber $r) => SubscriberFlags::hasNotes($r->id) ? SubscriberFlags::notesUrl($r->id) : null),
                    TextEntry::make('phone')->label('رقم الهاتف')->url(fn (Subscriber $r) => "tel:{$r->phone}")->extraAttributes(['dir' => 'ltr']),
                    // The second number, on the page itself (not only in «تعديل»); marked when it gets the messages.
                    TextEntry::make('alt_phone')->label('الرقم الثاني')->visible(fn (Subscriber $r) => filled($r->alt_phone))
                        ->url(fn (Subscriber $r) => "tel:{$r->alt_phone}")->extraAttributes(['dir' => 'ltr'])
                        ->helperText(fn (Subscriber $r) => $r->notify_alt_phone ? 'الرسائل تروح لهذا الرقم' : null),
                    TextEntry::make('code')->label('رقم المشترك'),
                    TextEntry::make('status')->label('الحالة')->badge(),
                    TextEntry::make('address')->label('العنوان')->placeholder('—')->columnSpan(2),
                    TextEntry::make('notes')->label('ملاحظات')->placeholder('—')->columnSpan(2),
                ]),
            Section::make('موقع المشترك')->compact()
                ->visible(fn () => collect(['locations.view', 'locations.create', 'photos.view'])->contains(fn ($p) => auth()->user()->can($p)))
                ->schema([ViewEntry::make('location')->hiddenLabel()->view('filament.locations.summary')]),
            Grid::make(2)->schema([
                TextEntry::make('secondary_total')->label('دين ثانوي')->state(fn (Subscriber $r) => Money::format(self::bucketTotal($r, DebtBucket::Secondary)))->color('warning')->weight('bold'),
                TextEntry::make('primary_total')->label('دين أولي')->state(fn (Subscriber $r) => Money::format(self::bucketTotal($r, DebtBucket::Primary)))->color('info')->weight('bold'),
            ]),
            // «ليش ما عليه دين؟»: his story in sentences, from what the system recorded (SubscriberTimeline).
            Section::make('📜 شنو صار ويا هذا المشترك')->collapsible()->compact()
                ->schema([ViewEntry::make('timeline')->hiddenLabel()->view('filament.subscribers.timeline')]),
        ]);
    }

    /**
     * «ملاحظات» in natural order: codes that are numbers first (1, 2, 10 …), then letter codes by their
     * letters and number (F1, F2, F10 …), the empty ones always last. Only the first code counts
     * («F15 + 9» sorts as F15).
     */
    public static function sortByNotes(Builder $query, string $direction): Builder
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query
            ->orderByRaw("(coalesce(trim(subscribers.notes), '') = '') asc")
            ->orderByRaw("(subscribers.notes ~ '^\\s*[0-9]') ".($dir === 'asc' ? 'desc' : 'asc'))
            ->orderByRaw("upper(substring(subscribers.notes from '^\\s*([A-Za-z]*)')) {$dir}")
            ->orderByRaw("substring(subscribers.notes from '^\\s*[A-Za-z]*\\s*([0-9]{1,15})')::bigint {$dir} nulls last")
            ->orderBy('subscribers.notes', $dir);
    }

    public static function table(Table $table): Table
    {
        return $table
            // A subscriber with an active note is shaded wherever it appears, until the note is closed.
            ->recordClasses(fn ($record) => SubscriberFlags::rowClass($record->id))
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('accounts')
                ->with(['accounts' => fn ($a) => $a->select('id', 'subscriber_id', 'username', 'fat_code', 'port_number', 'zone_code', 'rx_power', 'ont_status', 'rx_read_at')->orderBy('id')])
                ->withSum(['debts as open_debt' => fn (Builder $d) => $d->whereIn('status', [DebtStatus::Open, DebtStatus::Partial])], 'balance')
                ->withMax('accounts as service_ends_at', 'service_ends_at'))
            ->columns([
                TextColumn::make('code')->label('الرقم')->sortable(),
                SubscriberFlags::mark(TextColumn::make('full_name')->label('الاسم')->weight('bold')->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => $query->search($search))
                    ->url(fn (Subscriber $r) => SubscriberFlags::subscriberUrl($r->id)), fn (Subscriber $r) => $r->id),
                TextColumn::make('phone')->label('الهاتف')->extraAttributes(['dir' => 'ltr']),
                // «ملاحظات» holds the program code (9, 15, F1, F15 …): searchable, and sorted naturally.
                TextColumn::make('notes')->label('ملاحظات')->placeholder('—')->limit(30)->tooltip(fn (Subscriber $r) => $r->notes)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('subscribers.notes', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
                    ->sortable(query: fn (Builder $query, string $direction) => self::sortByNotes($query, $direction)),
                TextColumn::make('accounts_count')->label('الحسابات')->alignCenter(),
                // Where each subscription is plugged in: its FAT and port (several accounts, one line each).
                TextColumn::make('fat_port')->label('الفات / البورت')->listWithLineBreaks()->placeholder('—')
                    ->state(fn (Subscriber $r) => $r->accounts->filter(fn ($a) => $a->fat_code || $a->port_number)
                        ->map(fn ($a) => trim(($a->fat_code ?? '—').' · بورت '.($a->port_number ?? '—')))->values()->all())
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy(
                        Account::query()->selectRaw("min(coalesce(fat_code, '') || lpad(coalesce(nullif(regexp_replace(port_number, '\\D', '', 'g'), ''), '0'), 4, '0'))")
                            ->whereColumn('accounts.subscriber_id', 'subscribers.id'), $direction)),
                // «القدرة المستلمة»: the last fibre reading of each account, coloured by how good it is.
                TextColumn::make('signal')->label('القدرة المستلمة')->listWithLineBreaks()->badge()->placeholder('—')
                    ->state(fn (Subscriber $r) => $r->accounts->map(fn ($a) => OpticalSignal::label($a))->filter()->values()->all())
                    ->color(fn (?string $state) => collect(OpticalSignal::LEVELS)->first(fn ($l) => $state && str_ends_with($state, $l[0]))[1] ?? 'gray')
                    ->tooltip(fn (Subscriber $r) => $r->accounts->map(fn ($a) => OpticalSignal::readAt($a))->filter()->first()),
                TextColumn::make('open_debt')->label('الدين')->formatStateUsing(fn ($state) => Money::format((int) $state))
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'gray')->sortable(),
                TextColumn::make('service_ends_at')->label('أقرب/آخر انتهاء')->dateTime('Y/m/d H:i')->sortable()
                    ->color(fn ($state) => $state && now()->greaterThan($state) ? 'danger' : null),
                TextColumn::make('status')->label('الحالة')->badge(),
            ])
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('الاسم، الهاتف، اليوزر، السيريال، رقم السند…')
            ->filters([
                SelectFilter::make('status')->label('الحالة')->options(SubscriberStatus::class),
                // «من على هذا الفات»: the subscribers on one or more FATs, each with their port.
                SelectFilter::make('fat')->label('الفات')->multiple()->searchable()
                    ->options(fn () => Account::query()->whereNotNull('fat_code')->where('fat_code', '<>', '')->distinct()->orderBy('fat_code')->pluck('fat_code', 'fat_code')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['values'] ?? null)
                        ? $query->whereHas('accounts', fn (Builder $a) => $a->whereIn('fat_code', $data['values'])) : $query),
                SelectFilter::make('signal')->label('القدرة المستلمة')
                    ->options(collect(OpticalSignal::LEVELS)->map(fn ($l) => $l[0])->all())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'off' => $query->whereHas('accounts', fn (Builder $a) => $a->whereNotNull('rx_read_at')
                            ->where(fn ($q) => $q->whereRaw("lower(coalesce(ont_status, 'up')) <> 'up'")->orWhereNull('rx_power')->orWhere('rx_power', '<=', -39))),
                        'bad' => $query->whereHas('accounts', fn (Builder $a) => $a->whereRaw("lower(coalesce(ont_status, 'up')) = 'up'")->where('rx_power', '>', -39)->where('rx_power', '<', -28)),
                        'weak' => $query->whereHas('accounts', fn (Builder $a) => $a->whereRaw("lower(coalesce(ont_status, 'up')) = 'up'")->where('rx_power', '>=', -28)->where('rx_power', '<', -25)),
                        'good' => $query->whereHas('accounts', fn (Builder $a) => $a->whereRaw("lower(coalesce(ont_status, 'up')) = 'up'")->where('rx_power', '>=', -25)),
                        default => $query,
                    }),
                SelectFilter::make('zone')->label('المنطقة')->multiple()->searchable()
                    ->options(fn () => Account::query()->whereNotNull('zone_code')->where('zone_code', '<>', '')->distinct()->orderBy('zone_code')->pluck('zone_code', 'zone_code')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['values'] ?? null)
                        ? $query->whereHas('accounts', fn (Builder $a) => $a->whereIn('zone_code', $data['values'])) : $query),
                Filter::make('has_notes')->label('لديه ملاحظات نشطة')
                    ->query(fn (Builder $query) => $query->whereHas('notes', fn (Builder $n) => $n->where('status', 'active'))),
                Filter::make('blacklisted')->label('في القائمة السوداء')
                    ->query(fn (Builder $query) => $query->whereHas('blacklistEntries', fn (Builder $b) => $b->whereNull('removed_at'))),
                Filter::make('has_debt')->label('عليه دين')
                    ->query(fn (Builder $query) => $query->whereHas('debts', fn (Builder $d) => $d->whereIn('status', [DebtStatus::Open, DebtStatus::Partial]))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\AccountsRelationManager::class,
            RelationManagers\ActivationsRelationManager::class,
            RelationManagers\DebtsRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
            RelationManagers\FollowUpsRelationManager::class,
            RelationManagers\AuditLogsRelationManager::class,
            // Keyed so a link can open it directly: ?relation=notes.
            'notes' => RelationManagers\NotesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscribers::route('/'),
            'create' => CreateSubscriber::route('/create'),
            'view' => ViewSubscriber::route('/{record}'),
            'edit' => EditSubscriber::route('/{record}/edit'),
        ];
    }

    public static function getGlobalSearchResults(string $search): Collection
    {
        return Subscriber::search($search)->with('accounts')->limit(10)->get()
            ->map(fn (Subscriber $s) => new GlobalSearchResult(
                title: trim($s->full_name.' '.SubscriberFlags::badges($s->id)),
                url: static::getUrl('view', ['record' => $s]),
                details: ['الهاتف' => $s->phone, 'اليوزر' => $s->accounts->pluck('username')->join('، ')],
            ));
    }

    private static function bucketTotal(Subscriber $subscriber, DebtBucket $bucket): int
    {
        return (int) $subscriber->debts()->where('bucket', $bucket)->whereIn('status', [DebtStatus::Open, DebtStatus::Partial])->sum('balance');
    }

    private static function duplicatePhoneHint(?string $phone, ?Subscriber $record): ?string
    {
        if (blank($phone)) {
            return null;
        }
        $other = Subscriber::where('phone_normalized', Arabic::phone($phone))->when($record, fn ($query) => $query->whereKeyNot($record->id))->first();

        return $other ? "الرقم مسجل للمشترك {$other->full_name} ({$other->code}). أضف الحساب له بدل مشترك جديد." : null;
    }
}
