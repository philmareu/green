<?php

namespace App\Filament\Widgets\Forecast;

use App\Filament\Resources\Transactions\Tables\TransactionsTable;
use App\Models\Transaction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

/**
 * The forecast account's latest transactions, for the Register's slide-over,
 * so you can check what has posted without leaving the Forecast page.
 */
class RecentTransactions extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    #[Locked]
    public ?int $accountId = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Transaction::query()
                ->ownedBy(auth()->user())
                ->where('account_id', $this->accountId)
                ->with(['account.book.categorySet', 'occurrence.recurring']))
            ->columns(collect(TransactionsTable::columns(withinAccount: true))
                // A flex spend's budget counts spending by category, so a new category can change the forecast.
                ->map(fn (Column $column): Column => $column instanceof SelectColumn
                    ? $column->afterStateUpdated(fn () => $this->dispatch(ForecastRegister::UPDATED_EVENT))
                    : $column)
                ->all())
            ->defaultSort(fn (Builder $query) => $query
                ->orderByDesc($query->qualifyColumn('pending'))
                ->orderByDesc($query->qualifyColumn('date'))
                ->orderByDesc($query->qualifyColumn('id')))
            ->heading(null)
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('No transactions yet')
            ->emptyStateDescription('Transactions appear here after the account syncs.');
    }
}
