<?php

namespace App\Filament\Tenant\Pages;

use App\Filament\Tenant\LeaveActionErrors;
use App\Models\LeaveCreditLot;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Leave\LeaveBalanceService;
use App\Services\Leave\LeaveBalanceSummaryService;
use App\Services\Leave\LeaveSettingsService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class LeaveBalances extends Page implements HasTable
{
    use InteractsWithTable {
        getTableRecords as private getFilamentTableRecords;
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static \UnitEnum|string|null $navigationGroup = 'Payroll';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.tenant.pages.leave-balances';

    protected array $employeeBalances = [];

    protected array $balanceSelections = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasManagementAccess();
    }

    public function selection(): array
    {
        $key = json_encode($this->getTableFilterState('balance') ?? []);
        if (isset($this->balanceSelections[$key])) {
            return $this->balanceSelections[$key];
        }
        if (! LeaveType::where('active', true)->where('is_paid', true)->exists()) {
            return $this->balanceSelections[$key] = ['leave_type_id' => 0, 'as_of' => today(LeaveSettingsService::timezone())->toDateString()];
        }

        return $this->balanceSelections[$key] = Validator::make($this->getTableFilterState('balance') ?? [], ['leave_type_id' => 'required|integer|exists:leave_types,id', 'as_of' => 'required|date_format:Y-m-d'])->validate();
    }

    #[Unexposed]
    public function getTableRecords(): Collection | Paginator | CursorPaginator
    {
        $records = $this->getFilamentTableRecords();
        $selection = $this->selection();
        $prefix = $this->balanceKey($selection);
        $employees = ($records instanceof Collection ? $records : collect($records->items()))->filter(fn (User $employee) => ! isset($this->employeeBalances[$prefix.$employee->id]));
        if ($employees->isNotEmpty()) {
            $balances = app(LeaveBalanceSummaryService::class)->getMany($employees, $selection['leave_type_id'], Carbon::parse($selection['as_of']));
            foreach ($balances as $employeeId => $balance) {
                $this->employeeBalances[$prefix.$employeeId] = $balance;
            }
        }

        return $records;
    }

    public function employeeBalance(User $user): array
    {
        $selection = $this->selection();

        return $this->employeeBalances[$this->balanceKey($selection).$user->id]
            ??= app(LeaveBalanceSummaryService::class)->get($user, $selection['leave_type_id'], Carbon::parse($selection['as_of']));
    }

    private function balanceKey(array $selection): string
    {
        return tenant('id').':'.$selection['leave_type_id'].':'.$selection['as_of'].':';
    }

    private function deductibleCredits(User $employee): Builder
    {
        $today = today(LeaveSettingsService::timezone())->toDateString();

        return LeaveCreditLot::where('user_id', $employee->id)
            ->where('leave_type_id', $this->selection()['leave_type_id'])
            ->where('source_kind', '!=', 'compensatory')
            ->where('available_on', '<=', $today)->where('expires_on', '>=', $today);
    }

    public function table(Table $table): Table
    {
        return $table->query(User::employees())->heading(function (): string {
            $selection = $this->selection();
            $leaveType = LeaveType::whereKey($selection['leave_type_id'])->value('name');

            return $leaveType
                ? $leaveType.' · As of '.Carbon::parse($selection['as_of'])->format('d M Y')
                : 'No paid leave types';
        })->columns([
            TextColumn::make('name')->label('Employee')->searchable()->description(fn ($record) => 'PIN '.$record->pin),
            ...collect(['available' => 'Available', 'reserved' => 'Held for requests', 'expiring' => 'Expiring soon'])
                ->map(fn ($label, $key) => TextColumn::make($key)->label($label)->suffix(' d')->state(fn (User $record) => $this->employeeBalance($record)[$key.'_half_units'] / 2))->values()->all(),
        ])->filters([
            Filter::make('balance')->schema([
                Select::make('leave_type_id')->label('Leave type')->options(fn () => LeaveType::where('active', true)->where('is_paid', true)->pluck('name', 'id'))->default(fn () => LeaveType::where('active', true)->where('is_paid', true)->value('id'))->required(),
                DatePicker::make('as_of')->label('As of')->default(fn () => today(LeaveSettingsService::timezone())->toDateString())->required(),
            ])->columns(2)->columnSpan(2),
            SelectFilter::make('branch_id')->relationship('branch', 'name')->label('Branch'),
            SelectFilter::make('department_id')->relationship('department', 'name')->label('Department'),
        ], layout: FiltersLayout::AboveContent)->filtersFormColumns(['md' => 4])->recordActions([
            Action::make('history')->label('History')->modalHeading('Balance history')->modalContent(function (User $record) {
                $v = $this->selection();

                return view('filament.tenant.pages.leave-credit-history', ['balance' => $this->employeeBalance($record), 'lots' => LeaveCreditLot::with('entries')->where('user_id', $record->id)->where('leave_type_id', $v['leave_type_id'])->orderByDesc('id')->get()]);
            })->modalSubmitAction(false),
            ActionGroup::make([
                Action::make('reduce')->label('Deduct days')->icon('heroicon-o-minus-circle')->modalHeading('Deduct leave days')
                    ->modalDescription('Deductions take effect today.')
                    ->schema([
                        Select::make('lot_id')->label('Leave credit')->options(function (User $record): array {
                            $ledger = app(LeaveBalanceService::class);

                            return $this->deductibleCredits($record)->with('policyRevision')->orderBy('expires_on')->get()
                                ->mapWithKeys(function (LeaveCreditLot $lot) use ($ledger): array {
                                    $days = $ledger->remaining($lot) / 2;

                                    return $days > 0 ? [$lot->id => $days.' d left · Expires '.$lot->expires_on->format('d M Y')] : [];
                                })->all();
                        })->required()->searchable()->live(),
                        TextInput::make('days')->numeric()->step(0.5)->rules(['multiple_of:0.5'])->minValue(0.5)->maxValue(732)->required()->live(onBlur: true)
                            ->helperText(function (Get $get, User $record): ?string {
                                $lotId = $get('lot_id');
                                if (! is_numeric($lotId) || ! ($lot = $this->deductibleCredits($record)->find($lotId))) {
                                    return null;
                                }
                                $remaining = app(LeaveBalanceService::class)->remaining($lot) / 2;
                                $days = $get('days');
                                if (! is_numeric($days) || $days <= 0) {
                                    return $remaining.' d available on this credit.';
                                }

                                return $days > $remaining
                                    ? 'Only '.$remaining.' d can be deducted from this credit.'
                                    : ($remaining - $days).' d left on this credit after deduction.';
                            }),
                        Textarea::make('reason')->required()->maxLength(1000),
                        Hidden::make('request_key')->default(fn () => (string) Str::uuid()),
                    ])->action(function (User $record, array $data, Schema $schema) {
                        $lot = $this->deductibleCredits($record)->findOrFail($data['lot_id']);
                    LeaveActionErrors::run($schema, fn () => app(LeaveBalanceService::class)->reduce($lot, (int) round($data['days'] * 2), $data['reason'], auth()->user(), $data['request_key']));
                    $this->employeeBalances = [];
                }),
                Action::make('opening')->label('Credit days')->icon('heroicon-o-plus-circle')->modalHeading('Credit leave days')
                    ->modalDescription('Use for an opening balance or a one-off correction.')->schema([
                    Select::make('leave_type_id')->label('Leave type')->options(fn () => LeaveType::where('is_paid', true)->where('active', true)->pluck('name', 'id'))->default(fn () => $this->selection()['leave_type_id'] ?: null)->required(),
                    TextInput::make('half_units')->label('Leave days')->numeric()->step(0.5)->rules(['multiple_of:0.5'])->minValue(0.5)->maxValue(732)->required()->dehydrateStateUsing(fn ($state) => (int) round(((float) $state) * 2)),
                    DatePicker::make('available_on')->label('Usable from')->required()->default(fn () => today(LeaveSettingsService::timezone())), DatePicker::make('expires_on')->required(),
                    Textarea::make('reason')->label('Reason')->required()->maxLength(1000), Hidden::make('request_key')->default(fn () => (string) Str::uuid()),
                ])->action(function (User $record, array $data, Schema $schema) {
                    LeaveActionErrors::run($schema, fn () => app(LeaveBalanceService::class)->opening($record, LeaveType::findOrFail($data['leave_type_id']), (int) $data['half_units'], Carbon::parse($data['available_on']), Carbon::parse($data['expires_on']), $data['reason'], auth()->user(), $data['request_key']));
                    $this->employeeBalances = [];
                    Notification::make()->title('Leave days credited')->success()->send();
                }),
            ])->label('Adjust')->link()->tooltip('Adjust leave balance'),
        ])->emptyStateHeading('No employees or leave types')->emptyStateDescription('Create leave types and review Leave Settings before using balances.');
    }
}
