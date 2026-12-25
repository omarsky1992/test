<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\SecondarySales\SecondarySaleResource;
use App\Services\SecondarySaleService;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * «المبيعات الثانوية» on the home page: their own running total since their last «تصفير», apart from
 * the sales, the purchases, the profit and every balance.
 */
class SecondarySalesStat extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()->can('secondary_sales.view');
    }

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $t = app(SecondarySaleService::class)->totals();

        return [
            Stat::make('المبيعات الثانوية', Money::format($t['total']))
                ->description("{$t['count']} مادة منذ آخر تصفير · تُحسب وحدها ولا تدخل أي رصيد")
                ->descriptionIcon('heroicon-m-square-2-stack')
                ->color('info')
                ->url(SecondarySaleResource::getUrl())
                ->extraAttributes(['data-test' => 'secondary-sales']),
            Stat::make('المشتريات الثانوية', Money::format($t['purchases']))
                ->description('سعر شراء المواد الثانوية منذ آخر تصفير')
                ->descriptionIcon('heroicon-m-shopping-cart')
                ->url(SecondarySaleResource::getUrl()),
            Stat::make('ربح الثانوية', ($t['profit'] > 0 ? '+' : '').Money::format($t['profit']))
                ->description($t['priced'] < $t['count'] ? 'من '.$t['priced'].' مادة مكتوب سعر شرائها' : 'المبيعات ناقص المشتريات')
                ->color($t['profit'] < 0 ? 'danger' : 'success')
                ->extraAttributes(['data-test' => 'secondary-profit']),
        ];
    }
}
