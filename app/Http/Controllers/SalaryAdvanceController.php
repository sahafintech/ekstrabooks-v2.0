<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\PendingTransaction;
use App\Models\SalaryAdvance;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class SalaryAdvanceController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('salary_advances.view');
        $per_page = $request->get('per_page', 50);
        $search = $request->get('search', '');

        $query = SalaryAdvance::with('employee');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('amount', 'like', "%{$search}%")
                    ->orWhere('date', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';
        $query->orderBy($sortColumn, $sortDirection);

        $salaryAdvances = $query->paginate($per_page)->withQueryString();
        $years = range(date('Y') - 5, date('Y') + 1);

        return Inertia::render('Backend/User/SalaryAdvance/List', [
            'salaryAdvances' => $salaryAdvances->items(),
            'meta' => [
                'current_page' => $salaryAdvances->currentPage(),
                'from' => $salaryAdvances->firstItem(),
                'last_page' => $salaryAdvances->lastPage(),
                'links' => $salaryAdvances->linkCollection(),
                'path' => $salaryAdvances->path(),
                'per_page' => $salaryAdvances->perPage(),
                'to' => $salaryAdvances->lastItem(),
                'total' => $salaryAdvances->total(),
            ],
            'filters' => [
                'search' => $search,
                'columnFilters' => $request->get('columnFilters', []),
                'sorting' => $sorting,
            ],
            'trashed_salaryAdvances' => SalaryAdvance::onlyTrashed()->count(),
            'employees' => Employee::select('id', 'name')->get(),
            'accounts' => Account::select('id', 'account_name')->get(),
            'years' => $years,
            'currencies' => Currency::select('name', 'description', 'exchange_rate')->get(),
            'can_approve' => has_permission('salary_advances.approve') || (bool) request()->isOwner,
        ]);
    }

    public function trash(Request $request)
    {
        Gate::authorize('salary_advances.view');
        $per_page = $request->get('per_page', 50);
        $search = $request->get('search', '');

        $query = SalaryAdvance::onlyTrashed()->with('employee');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('amount', 'like', "%{$search}%")
                    ->orWhere('date', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';
        $query->orderBy($sortColumn, $sortDirection);

        $salaryAdvances = $query->paginate($per_page)->withQueryString();

        return Inertia::render('Backend/User/SalaryAdvance/Trash', [
            'salaryAdvances' => $salaryAdvances->items(),
            'meta' => [
                'current_page' => $salaryAdvances->currentPage(),
                'from' => $salaryAdvances->firstItem(),
                'last_page' => $salaryAdvances->lastPage(),
                'links' => $salaryAdvances->linkCollection(),
                'path' => $salaryAdvances->path(),
                'per_page' => $salaryAdvances->perPage(),
                'to' => $salaryAdvances->lastItem(),
                'total' => $salaryAdvances->total(),
            ],
            'filters' => [
                'search' => $search,
                'columnFilters' => $request->get('columnFilters', []),
                'sorting' => $sorting,
            ],
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('salary_advances.create');
        $request->validate([
            'employee_id' => 'required',
            'amount' => 'required',
            'date' => 'required',
            'payment_account_id' => 'required',
            'advance_account_id' => 'required',
            'payroll_month' => 'required',
            'payroll_year' => 'required',
            'notes' => 'nullable',
        ]);

        DB::beginTransaction();

        $salaryAdvance = new SalaryAdvance();
        $salaryAdvance->employee_id = $request->employee_id;
        $salaryAdvance->date = $request->date;
        $salaryAdvance->amount = $request->amount;
        $salaryAdvance->currency = $request->currency;
        $salaryAdvance->exchange_rate = Currency::where('name', $request->currency)->first()->exchange_rate;
        $salaryAdvance->payment_account_id = $request->payment_account_id;
        $salaryAdvance->advance_account_id = $request->advance_account_id;
        $salaryAdvance->payroll_month = $request->payroll_month;
        $salaryAdvance->payroll_year = $request->payroll_year;
        $salaryAdvance->notes = $request->notes;
        $salaryAdvance->approval_status = $this->canAutoApprove() ? 1 : 0;
        $salaryAdvance->save();

        $this->postDisbursementTransactions($salaryAdvance, $request);

        DB::commit();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Created Salary Advance ' . $salaryAdvance->id;
        $audit->save();

        return redirect()->route('salary_advances.index')->with('success', 'Salary advance created successfully.');
    }

    public function update(Request $request, $id)
    {
        Gate::authorize('salary_advances.update');
        $request->validate([
            'employee_id' => 'required',
            'amount' => 'required',
            'date' => 'required',
            'payment_account_id' => 'required',
            'advance_account_id' => 'required',
            'payroll_month' => 'required',
            'payroll_year' => 'required',
            'notes' => 'nullable',
        ]);

        DB::beginTransaction();

        $salaryAdvance = SalaryAdvance::findOrFail($id);
        $salaryAdvance->employee_id = $request->employee_id;
        $salaryAdvance->date = $request->date;
        $salaryAdvance->amount = $request->amount;
        $salaryAdvance->currency = $request->currency;
        $salaryAdvance->exchange_rate = Currency::where('name', $request->currency)->first()->exchange_rate;
        $salaryAdvance->payment_account_id = $request->payment_account_id;
        $salaryAdvance->advance_account_id = $request->advance_account_id;
        $salaryAdvance->payroll_month = $request->payroll_month;
        $salaryAdvance->payroll_year = $request->payroll_year;
        $salaryAdvance->notes = $request->notes;
        if ($this->canAutoApprove()) {
            $salaryAdvance->approval_status = 1;
        }
        $salaryAdvance->save();

        $this->deleteAdvanceTransactions((int) $salaryAdvance->id);
        $this->postDisbursementTransactions($salaryAdvance, $request);

        DB::commit();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Updated Salary Advance ' . $salaryAdvance->id;
        $audit->save();

        return redirect()->route('salary_advances.index')->with('success', 'Salary advance updated successfully.');
    }

    public function destroy($id)
    {
        Gate::authorize('salary_advances.delete');
        $salaryAdvance = SalaryAdvance::findOrFail($id);
        $salaryAdvance->delete();
        $this->deleteAdvanceTransactions((int) $salaryAdvance->id);

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Deleted Salary Advance ' . $salaryAdvance->id;
        $audit->save();

        return redirect()->route('salary_advances.index')->with('success', 'Salary advance deleted successfully.');
    }

    public function bulk_destroy(Request $request)
    {
        Gate::authorize('salary_advances.delete');
        foreach ((array) $request->ids as $id) {
            $salaryAdvance = SalaryAdvance::find($id);
            if (!$salaryAdvance) {
                continue;
            }
            $salaryAdvance->delete();
            $this->deleteAdvanceTransactions((int) $salaryAdvance->id);

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = Auth::id();
            $audit->event = 'Deleted Salary Advance ' . $salaryAdvance->id;
            $audit->save();
        }

        return redirect()->route('salary_advances.index')->with('success', 'Salary advances deleted successfully.');
    }

    public function approve($id)
    {
        Gate::authorize('salary_advances.approve');
        $this->approveAdvance(SalaryAdvance::findOrFail($id));

        return redirect()->route('salary_advances.index')->with('success', 'Salary advance approved successfully.');
    }

    public function reject($id)
    {
        Gate::authorize('salary_advances.reject');
        $this->rejectAdvance(SalaryAdvance::findOrFail($id));

        return redirect()->route('salary_advances.index')->with('success', 'Salary advance rejected successfully.');
    }

    public function bulk_approve(Request $request)
    {
        Gate::authorize('salary_advances.approve');
        foreach ((array) $request->ids as $id) {
            $salaryAdvance = SalaryAdvance::find($id);
            if ($salaryAdvance) {
                $this->approveAdvance($salaryAdvance);
            }
        }

        return redirect()->route('salary_advances.index')->with('success', 'Salary advances approved successfully.');
    }

    public function bulk_reject(Request $request)
    {
        Gate::authorize('salary_advances.reject');
        foreach ((array) $request->ids as $id) {
            $salaryAdvance = SalaryAdvance::find($id);
            if ($salaryAdvance) {
                $this->rejectAdvance($salaryAdvance);
            }
        }

        return redirect()->route('salary_advances.index')->with('success', 'Salary advances rejected successfully.');
    }

    public function restore($id)
    {
        Gate::authorize('salary_advances.restore');
        $salaryAdvance = SalaryAdvance::onlyTrashed()->findOrFail($id);
        $salaryAdvance->restore();
        $this->advanceTransactionQuery(Transaction::onlyTrashed(), (int) $salaryAdvance->id)->restore();
        $this->advanceTransactionQuery(PendingTransaction::onlyTrashed(), (int) $salaryAdvance->id)->restore();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Restored Salary Advance ' . $salaryAdvance->id;
        $audit->save();

        return redirect()->route('salary_advances.trash')->with('success', 'Salary advance restored successfully.');
    }

    public function bulk_restore(Request $request)
    {
        Gate::authorize('salary_advances.restore');
        foreach ((array) $request->ids as $id) {
            $salaryAdvance = SalaryAdvance::onlyTrashed()->find($id);
            if (!$salaryAdvance) {
                continue;
            }
            $salaryAdvance->restore();
            $this->advanceTransactionQuery(Transaction::onlyTrashed(), (int) $salaryAdvance->id)->restore();
            $this->advanceTransactionQuery(PendingTransaction::onlyTrashed(), (int) $salaryAdvance->id)->restore();

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = Auth::id();
            $audit->event = 'Restored Salary Advance ' . $salaryAdvance->id;
            $audit->save();
        }

        return redirect()->route('salary_advances.trash')->with('success', 'Salary advances restored successfully.');
    }

    public function permanent_destroy($id)
    {
        Gate::authorize('salary_advances.delete');
        $salaryAdvance = SalaryAdvance::onlyTrashed()->findOrFail($id);
        $this->advanceTransactionQuery(Transaction::withTrashed(), (int) $salaryAdvance->id)->forceDelete();
        $this->advanceTransactionQuery(PendingTransaction::withTrashed(), (int) $salaryAdvance->id)->forceDelete();
        $salaryAdvance->forceDelete();

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = Auth::id();
        $audit->event = 'Permanently Deleted Salary Advance ' . $salaryAdvance->id;
        $audit->save();

        return redirect()->route('salary_advances.trash')->with('success', 'Salary advance permanently deleted successfully.');
    }

    public function bulk_permanent_destroy(Request $request)
    {
        Gate::authorize('salary_advances.delete');
        foreach ((array) $request->ids as $id) {
            $salaryAdvance = SalaryAdvance::onlyTrashed()->find($id);
            if (!$salaryAdvance) {
                continue;
            }
            $this->advanceTransactionQuery(Transaction::withTrashed(), (int) $salaryAdvance->id)->forceDelete();
            $this->advanceTransactionQuery(PendingTransaction::withTrashed(), (int) $salaryAdvance->id)->forceDelete();
            $salaryAdvance->forceDelete();

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = Auth::id();
            $audit->event = 'Permanently Deleted Salary Advance ' . $salaryAdvance->id;
            $audit->save();
        }

        return redirect()->route('salary_advances.trash')->with('success', 'Salary advances permanently deleted successfully.');
    }

    private function canAutoApprove(): bool
    {
        return has_permission('salary_advances.approve') || (bool) request()->isOwner;
    }

    private function approveAdvance(SalaryAdvance $salaryAdvance): void
    {
        if ((int) $salaryAdvance->approval_status === 1) {
            return;
        }

        DB::transaction(function () use ($salaryAdvance) {
            $salaryAdvance->approval_status = 1;
            $salaryAdvance->save();

            $pending = $this->advanceTransactionQuery(PendingTransaction::query(), (int) $salaryAdvance->id)->get();
            foreach ($pending as $transaction) {
                $payload = collect($transaction->getAttributes())
                    ->except(['id', 'deleted_at', 'deleted_user_id'])
                    ->all();

                // Assign properties directly — Transaction::$fillable omits employee_id.
                $posted = new Transaction();
                foreach ($payload as $key => $value) {
                    $posted->{$key} = $value;
                }
                $posted->save();
                $transaction->forceDelete();
            }

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = Auth::id();
            $audit->event = 'Approved Salary Advance ' . $salaryAdvance->id;
            $audit->save();
        });
    }

    private function rejectAdvance(SalaryAdvance $salaryAdvance): void
    {
        if ((int) $salaryAdvance->approval_status === 2) {
            return;
        }

        DB::transaction(function () use ($salaryAdvance) {
            $salaryAdvance->approval_status = 2;
            $salaryAdvance->save();

            // Rejected advances should not remain posted or pending in the ledger.
            $this->deleteAdvanceTransactions((int) $salaryAdvance->id);

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = Auth::id();
            $audit->event = 'Rejected Salary Advance ' . $salaryAdvance->id;
            $audit->save();
        });
    }

    private function postDisbursementTransactions(SalaryAdvance $salaryAdvance, Request $request): void
    {
        $currentTime = Carbon::now();
        $transDate = Carbon::parse($request->input('date'))
            ->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)
            ->format('Y-m-d H:i:s');

        $baseAmount = convert_currency(
            $request->currency,
            $request->activeBusiness->currency,
            convert_currency($request->activeBusiness->currency, $request->currency, $request->amount)
        );
        $txnAmount = convert_currency($request->activeBusiness->currency, $request->currency, $request->amount);

        // Match ledger posting to advance approval: approved → Transaction, else Pending.
        $modelClass = (int) $salaryAdvance->approval_status === 1
            ? Transaction::class
            : PendingTransaction::class;

        $credit = new $modelClass();
        $credit->trans_date = $transDate;
        $credit->account_id = $request->payment_account_id;
        $credit->dr_cr = 'cr';
        $credit->transaction_currency = $request->currency;
        $credit->currency_rate = $salaryAdvance->exchange_rate;
        $credit->base_currency_amount = $baseAmount;
        $credit->transaction_amount = $txnAmount;
        $credit->description = _lang('Salary Advance') . ' #' . $salaryAdvance->id;
        $credit->ref_id = $salaryAdvance->id;
        $credit->ref_type = 'salary advance payment';
        $credit->employee_id = $salaryAdvance->employee_id;
        $credit->save();

        $debit = new $modelClass();
        $debit->trans_date = $transDate;
        $debit->account_id = $request->advance_account_id;
        $debit->dr_cr = 'dr';
        $debit->transaction_currency = $request->currency;
        $debit->currency_rate = $salaryAdvance->exchange_rate;
        $debit->base_currency_amount = $baseAmount;
        $debit->transaction_amount = $txnAmount;
        $debit->description = _lang('Salary Advance') . ' #' . $salaryAdvance->id;
        $debit->ref_id = $salaryAdvance->id;
        $debit->ref_type = 'salary advance';
        $debit->employee_id = $salaryAdvance->employee_id;
        $debit->save();
    }

    private function deleteAdvanceTransactions(int $advanceId): void
    {
        $this->advanceTransactionQuery(Transaction::query(), $advanceId)->delete();
        $this->advanceTransactionQuery(PendingTransaction::query(), $advanceId)->delete();
    }

    private function advanceTransactionQuery(Builder $query, int $advanceId): Builder
    {
        return $query->where('ref_id', $advanceId)
            ->whereIn('ref_type', ['salary advance', 'salary advance payment']);
    }
}
