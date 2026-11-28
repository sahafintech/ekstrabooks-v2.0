<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PendingTransaction;
use App\Models\Transaction;
use App\Services\EmployeeLoanService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class EmployeeLoanController extends Controller
{
    public function __construct(private EmployeeLoanService $loanService)
    {
    }

    public function index(Request $request)
    {
        Gate::authorize('employee_loans.view');

        $perPage = $request->get('per_page', 50);
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';

        $query = EmployeeLoan::with(['employee', 'paymentAccount', 'loanAccount']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('total_amount', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($q2) use ($search) {
                        $q2->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderBy($sortColumn, $sortDirection);
        $loans = $query->paginate($perPage)->withQueryString();

        return Inertia::render('Backend/User/EmployeeLoan/List', [
            'loans' => collect($loans->items())->map(fn (EmployeeLoan $loan) => $this->transformLoan($loan)),
            'meta' => [
                'current_page' => $loans->currentPage(),
                'from' => $loans->firstItem(),
                'last_page' => $loans->lastPage(),
                'links' => $loans->linkCollection(),
                'path' => $loans->path(),
                'per_page' => $loans->perPage(),
                'to' => $loans->lastItem(),
                'total' => $loans->total(),
            ],
            'filters' => [
                'search' => $search,
                'sorting' => $sorting,
            ],
            'trashed_loans' => EmployeeLoan::onlyTrashed()->count(),
            'employees' => Employee::select('id', 'name')->orderBy('name')->get(),
            'accounts' => Account::select('id', 'account_name', 'account_code')->orderBy('account_name')->get(),
            'currencies' => Currency::select('name', 'description', 'exchange_rate')->get(),
        ]);
    }

    public function trash(Request $request)
    {
        Gate::authorize('employee_loans.view');

        $perPage = $request->get('per_page', 50);
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';

        $query = EmployeeLoan::onlyTrashed()->with(['employee']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('total_amount', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($q2) use ($search) {
                        $q2->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderBy($sortColumn, $sortDirection);
        $loans = $query->paginate($perPage)->withQueryString();

        return Inertia::render('Backend/User/EmployeeLoan/Trash', [
            'loans' => collect($loans->items())->map(fn (EmployeeLoan $loan) => $this->transformLoan($loan)),
            'meta' => [
                'current_page' => $loans->currentPage(),
                'from' => $loans->firstItem(),
                'last_page' => $loans->lastPage(),
                'links' => $loans->linkCollection(),
                'path' => $loans->path(),
                'per_page' => $loans->perPage(),
                'to' => $loans->lastItem(),
                'total' => $loans->total(),
            ],
            'filters' => [
                'search' => $search,
                'sorting' => $sorting,
            ],
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('employee_loans.create');

        $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'total_amount' => 'required|numeric|min:0.01',
            'currency' => 'required|string',
            'disbursement_date' => 'required|date',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'payment_account_id' => 'required|exists:accounts,id',
            'loan_account_id' => 'required|exists:accounts,id',
            'notes' => 'nullable|string',
        ]);

        $tenure = $this->loanService->calculateTenureMonths($request->start_date, $request->end_date);
        $monthly = $this->loanService->calculateMonthlyAmount((float) $request->total_amount, $tenure);
        $exchangeRate = Currency::where('name', $request->currency)->value('exchange_rate') ?? 1;

        DB::beginTransaction();

        $loan = new EmployeeLoan();
        $loan->employee_id = $request->employee_id;
        $loan->total_amount = $request->total_amount;
        $loan->monthly_amount = $monthly;
        $loan->tenure_months = $tenure;
        $loan->remaining_balance = $request->total_amount;
        $loan->currency = $request->currency;
        $loan->exchange_rate = $exchangeRate;
        $loan->disbursement_date = $request->disbursement_date;
        $loan->start_date = $request->start_date;
        $loan->end_date = $request->end_date;
        $loan->payment_account_id = $request->payment_account_id;
        $loan->loan_account_id = $request->loan_account_id;
        $loan->notes = $request->notes;
        $loan->status = EmployeeLoan::STATUS_ACTIVE;
        $loan->approval_status = (has_permission('employee_loans.approve') || request()->isOwner) ? 1 : 0;
        $loan->save();

        $this->postDisbursementTransactions($loan, $request);

        DB::commit();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Created Employee Loan #' . $loan->id;
        $audit->save();

        return redirect()->route('employee_loans.index')->with('success', _lang('Employee loan created successfully.'));
    }

    public function update(Request $request, $id)
    {
        Gate::authorize('employee_loans.update');

        $loan = EmployeeLoan::findOrFail($id);
        if (!$loan->isEditable()) {
            return redirect()->route('employee_loans.index')
                ->with('error', _lang('This loan already has repayments and cannot be edited.'));
        }

        $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'total_amount' => 'required|numeric|min:0.01',
            'currency' => 'required|string',
            'disbursement_date' => 'required|date',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'payment_account_id' => 'required|exists:accounts,id',
            'loan_account_id' => 'required|exists:accounts,id',
            'notes' => 'nullable|string',
        ]);

        $tenure = $this->loanService->calculateTenureMonths($request->start_date, $request->end_date);
        $monthly = $this->loanService->calculateMonthlyAmount((float) $request->total_amount, $tenure);
        $exchangeRate = Currency::where('name', $request->currency)->value('exchange_rate') ?? 1;

        DB::beginTransaction();

        $loan->employee_id = $request->employee_id;
        $loan->total_amount = $request->total_amount;
        $loan->monthly_amount = $monthly;
        $loan->tenure_months = $tenure;
        $loan->remaining_balance = $request->total_amount;
        $loan->currency = $request->currency;
        $loan->exchange_rate = $exchangeRate;
        $loan->disbursement_date = $request->disbursement_date;
        $loan->start_date = $request->start_date;
        $loan->end_date = $request->end_date;
        $loan->payment_account_id = $request->payment_account_id;
        $loan->loan_account_id = $request->loan_account_id;
        $loan->notes = $request->notes;
        $loan->status = EmployeeLoan::STATUS_ACTIVE;
        $loan->save();

        $this->deleteLoanTransactions($loan->id);
        $this->postDisbursementTransactions($loan, $request);

        DB::commit();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Updated Employee Loan #' . $loan->id;
        $audit->save();

        return redirect()->route('employee_loans.index')->with('success', _lang('Employee loan updated successfully.'));
    }

    public function destroy($id)
    {
        Gate::authorize('employee_loans.delete');

        $loan = EmployeeLoan::findOrFail($id);
        $loan->delete();
        $this->deleteLoanTransactions($loan->id);

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Deleted Employee Loan #' . $loan->id;
        $audit->save();

        return redirect()->route('employee_loans.index')->with('success', _lang('Employee loan deleted successfully.'));
    }

    public function bulk_destroy(Request $request)
    {
        Gate::authorize('employee_loans.delete');

        foreach ((array) $request->ids as $id) {
            $loan = EmployeeLoan::find($id);
            if (!$loan) {
                continue;
            }
            $loan->delete();
            $this->deleteLoanTransactions($loan->id);
        }

        return redirect()->route('employee_loans.index')->with('success', _lang('Employee loans deleted successfully.'));
    }

    public function restore($id)
    {
        Gate::authorize('employee_loans.restore');
        $loan = EmployeeLoan::onlyTrashed()->findOrFail($id);
        $loan->restore();

        return redirect()->route('employee_loans.trash')->with('success', _lang('Employee loan restored successfully.'));
    }

    public function bulk_restore(Request $request)
    {
        Gate::authorize('employee_loans.restore');
        EmployeeLoan::onlyTrashed()->whereIn('id', (array) $request->ids)->restore();

        return redirect()->route('employee_loans.trash')->with('success', _lang('Employee loans restored successfully.'));
    }

    public function permanent_destroy($id)
    {
        Gate::authorize('employee_loans.delete');
        $loan = EmployeeLoan::onlyTrashed()->findOrFail($id);
        $this->deleteLoanTransactions($loan->id);
        $loan->forceDelete();

        return redirect()->route('employee_loans.trash')->with('success', _lang('Employee loan permanently deleted.'));
    }

    public function bulk_permanent_destroy(Request $request)
    {
        Gate::authorize('employee_loans.delete');
        $loans = EmployeeLoan::onlyTrashed()->whereIn('id', (array) $request->ids)->get();
        foreach ($loans as $loan) {
            $this->deleteLoanTransactions($loan->id);
            $loan->forceDelete();
        }

        return redirect()->route('employee_loans.trash')->with('success', _lang('Employee loans permanently deleted.'));
    }

    private function transformLoan(EmployeeLoan $loan): array
    {
        return [
            'id' => $loan->id,
            'employee_id' => $loan->employee_id,
            'employee' => $loan->employee ? ['id' => $loan->employee->id, 'name' => $loan->employee->name] : null,
            'total_amount' => (float) $loan->getRawOriginal('total_amount'),
            'monthly_amount' => (float) $loan->getRawOriginal('monthly_amount'),
            'tenure_months' => (int) $loan->tenure_months,
            'remaining_balance' => (float) $loan->getRawOriginal('remaining_balance'),
            'currency' => $loan->currency,
            'disbursement_date' => $loan->disbursement_date,
            'disbursement_date_raw' => $loan->getRawOriginal('disbursement_date'),
            'start_date' => $loan->start_date,
            'start_date_raw' => $loan->getRawOriginal('start_date'),
            'end_date' => $loan->end_date,
            'end_date_raw' => $loan->getRawOriginal('end_date'),
            'payment_account_id' => $loan->payment_account_id,
            'loan_account_id' => $loan->loan_account_id,
            'payment_account' => $loan->paymentAccount?->account_name,
            'loan_account' => $loan->loanAccount?->account_name,
            'notes' => $loan->notes,
            'status' => $loan->status,
            'approval_status' => $loan->approval_status,
            'editable' => $loan->isEditable(),
        ];
    }

    private function postDisbursementTransactions(EmployeeLoan $loan, Request $request): void
    {
        $currentTime = Carbon::now();
        $transDate = Carbon::parse($request->input('disbursement_date'))
            ->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)
            ->format('Y-m-d H:i:s');

        $baseAmount = convert_currency(
            $request->currency,
            $request->activeBusiness->currency,
            convert_currency($request->activeBusiness->currency, $request->currency, $request->total_amount)
        );
        $txnAmount = convert_currency($request->activeBusiness->currency, $request->currency, $request->total_amount);

        $usePosted = has_permission('bill_invoices.bulk_approve') || request()->isOwner;
        $modelClass = $usePosted ? Transaction::class : PendingTransaction::class;

        $credit = new $modelClass();
        $credit->trans_date = $transDate;
        $credit->account_id = $request->payment_account_id;
        $credit->dr_cr = 'cr';
        $credit->transaction_currency = $request->currency;
        $credit->currency_rate = $loan->exchange_rate;
        $credit->base_currency_amount = $baseAmount;
        $credit->transaction_amount = $txnAmount;
        $credit->description = _lang('Employee Loan') . ' #' . $loan->id;
        $credit->ref_id = $loan->id;
        $credit->ref_type = 'employee loan payment';
        $credit->employee_id = $loan->employee_id;
        $credit->save();

        $debit = new $modelClass();
        $debit->trans_date = $transDate;
        $debit->account_id = $request->loan_account_id;
        $debit->dr_cr = 'dr';
        $debit->transaction_currency = $request->currency;
        $debit->currency_rate = $loan->exchange_rate;
        $debit->base_currency_amount = $baseAmount;
        $debit->transaction_amount = $txnAmount;
        $debit->description = _lang('Employee Loan') . ' #' . $loan->id;
        $debit->ref_id = $loan->id;
        $debit->ref_type = 'employee loan';
        $debit->employee_id = $loan->employee_id;
        $debit->save();
    }

    private function deleteLoanTransactions(int $loanId): void
    {
        Transaction::where('ref_id', $loanId)
            ->whereIn('ref_type', ['employee loan', 'employee loan payment'])
            ->delete();

        PendingTransaction::where('ref_id', $loanId)
            ->whereIn('ref_type', ['employee loan', 'employee loan payment'])
            ->delete();
    }
}
