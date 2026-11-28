<?php

namespace App\Services;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanRepayment;
use App\Models\SalaryBenefit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EmployeeLoanService
{
    public function calculateTenureMonths(string $startDate, string $endDate): int
    {
        $start = Carbon::parse($startDate)->startOfMonth();
        $end = Carbon::parse($endDate)->startOfMonth();

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        return max(1, $start->diffInMonths($end) + 1);
    }

    public function calculateMonthlyAmount(float $totalAmount, int $tenureMonths): float
    {
        $tenureMonths = max(1, $tenureMonths);

        return round($totalAmount / $tenureMonths, 2);
    }

    /**
     * Amount due for this payroll period, including carry-forward from missed months.
     */
    public function amountDueForPeriod(EmployeeLoan $loan, int $month, int $year): float
    {
        if ($loan->status !== EmployeeLoan::STATUS_ACTIVE) {
            return 0.0;
        }

        $remaining = round((float) $loan->remaining_balance, 2);
        if ($remaining <= 0) {
            return 0.0;
        }

        $period = Carbon::create($year, $month, 1)->startOfMonth();
        $start = Carbon::parse($loan->getRawOriginal('start_date'))->startOfMonth();

        if ($period->lt($start)) {
            return 0.0;
        }

        $monthsElapsed = $start->diffInMonths($period) + 1;
        $expectedDue = min(
            round($monthsElapsed * (float) $loan->monthly_amount, 2),
            round((float) $loan->total_amount, 2)
        );

        $alreadyRepaid = round((float) $loan->total_amount - $remaining, 2);
        $due = round($expectedDue - $alreadyRepaid, 2);

        if ($due <= 0) {
            return 0.0;
        }

        return min($due, $remaining);
    }

    /**
     * @return array{loan: float, items: Collection<int, array{loan: EmployeeLoan, amount: float}>}
     */
    public function dueLoansForEmployee(int $employeeId, int $month, int $year): array
    {
        $loans = EmployeeLoan::query()
            ->where('employee_id', $employeeId)
            ->where('status', EmployeeLoan::STATUS_ACTIVE)
            ->where('remaining_balance', '>', 0)
            ->orderBy('id')
            ->get();

        $items = collect();
        $total = 0.0;

        foreach ($loans as $loan) {
            // Skip if this period already has a repayment (e.g. regenerate safety).
            $exists = EmployeeLoanRepayment::query()
                ->where('employee_loan_id', $loan->id)
                ->where('payroll_month', $month)
                ->where('payroll_year', $year)
                ->exists();

            if ($exists) {
                continue;
            }

            $amount = $this->amountDueForPeriod($loan, $month, $year);
            if ($amount <= 0) {
                continue;
            }

            $items->push([
                'loan' => $loan,
                'amount' => $amount,
            ]);
            $total += $amount;
        }

        return [
            'loan' => round($total, 2),
            'items' => $items,
        ];
    }

    public function applyPayrollDeductions(int $employeeId, int $month, int $year, ?int $payslipId = null): float
    {
        $due = $this->dueLoansForEmployee($employeeId, $month, $year);
        if ($due['loan'] <= 0) {
            return 0.0;
        }

        DB::transaction(function () use ($due, $employeeId, $month, $year, $payslipId) {
            foreach ($due['items'] as $item) {
                /** @var EmployeeLoan $loan */
                $loan = $item['loan'];
                $amount = (float) $item['amount'];

                EmployeeLoanRepayment::create([
                    'employee_loan_id' => $loan->id,
                    'employee_id' => $employeeId,
                    'payslip_id' => $payslipId,
                    'payroll_month' => $month,
                    'payroll_year' => $year,
                    'amount' => $amount,
                    'business_id' => $loan->business_id,
                    'user_id' => Auth::id() ?? $loan->user_id,
                ]);

                $loan->remaining_balance = round(max(0, (float) $loan->remaining_balance - $amount), 2);
                if ($loan->remaining_balance <= 0.00001) {
                    $loan->remaining_balance = 0;
                    $loan->status = EmployeeLoan::STATUS_COMPLETED;
                }
                $loan->save();
            }

            SalaryBenefit::query()
                ->where('employee_id', $employeeId)
                ->where('month', $month)
                ->where('year', $year)
                ->where('type', 'loan')
                ->delete();

            $salaryBenefit = new SalaryBenefit();
            $salaryBenefit->employee_id = $employeeId;
            $salaryBenefit->month = $month;
            $salaryBenefit->year = $year;
            $salaryBenefit->description = 'Employee Loan deduction for ' . $month . '/' . $year;
            $salaryBenefit->amount = $due['loan'];
            $salaryBenefit->type = 'loan';
            $salaryBenefit->save();
        });

        return $due['loan'];
    }

    public function reversePayrollDeductions(int $employeeId, int $month, int $year): void
    {
        $repayments = EmployeeLoanRepayment::query()
            ->with('loan')
            ->where('employee_id', $employeeId)
            ->where('payroll_month', $month)
            ->where('payroll_year', $year)
            ->get();

        if ($repayments->isEmpty()) {
            SalaryBenefit::query()
                ->where('employee_id', $employeeId)
                ->where('month', $month)
                ->where('year', $year)
                ->where('type', 'loan')
                ->delete();

            return;
        }

        DB::transaction(function () use ($repayments, $employeeId, $month, $year) {
            foreach ($repayments as $repayment) {
                $loan = $repayment->loan;
                if ($loan) {
                    $loan->remaining_balance = round((float) $loan->remaining_balance + (float) $repayment->amount, 2);
                    if ($loan->remaining_balance > 0 && $loan->status === EmployeeLoan::STATUS_COMPLETED) {
                        $loan->status = EmployeeLoan::STATUS_ACTIVE;
                    }
                    // Cap at total
                    if ($loan->remaining_balance > (float) $loan->total_amount) {
                        $loan->remaining_balance = (float) $loan->total_amount;
                    }
                    $loan->save();
                }
                $repayment->delete();
            }

            SalaryBenefit::query()
                ->where('employee_id', $employeeId)
                ->where('month', $month)
                ->where('year', $year)
                ->where('type', 'loan')
                ->delete();
        });
    }

    public function repaymentsForPayslip(int $employeeId, int $month, int $year): Collection
    {
        return EmployeeLoanRepayment::query()
            ->with('loan')
            ->where('employee_id', $employeeId)
            ->where('payroll_month', $month)
            ->where('payroll_year', $year)
            ->get();
    }

    /**
     * Replace this period's loan repayments with a (possibly manual) amount.
     * Restores previous remaining balances first, then re-applies up to available balance.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function syncPayslipLoanDeduction(
        int $employeeId,
        int $month,
        int $year,
        float $amount,
        ?int $payslipId = null
    ): float {
        $amount = round(max(0, $amount), 2);

        return DB::transaction(function () use ($employeeId, $month, $year, $amount, $payslipId) {
            // Undo any repayment already posted for this period.
            $this->reversePayrollDeductions($employeeId, $month, $year);

            if ($amount <= 0) {
                return 0.0;
            }

            // After reverse, balances are restored and completed loans may be active again.
            $loans = EmployeeLoan::query()
                ->where('employee_id', $employeeId)
                ->where('status', EmployeeLoan::STATUS_ACTIVE)
                ->where('remaining_balance', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $available = round((float) $loans->sum(fn ($loan) => (float) $loan->remaining_balance), 2);

            if ($amount > $available + 0.00001) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'loan' => _lang('Loan deduction cannot exceed remaining loan balance') . ' (' . number_format($available, 2) . ').',
                ]);
            }

            $remainingToApply = $amount;
            $applied = 0.0;

            foreach ($loans as $loan) {
                if ($remainingToApply <= 0) {
                    break;
                }

                $take = min(round((float) $loan->remaining_balance, 2), $remainingToApply);
                if ($take <= 0) {
                    continue;
                }

                EmployeeLoanRepayment::create([
                    'employee_loan_id' => $loan->id,
                    'employee_id' => $employeeId,
                    'payslip_id' => $payslipId,
                    'payroll_month' => $month,
                    'payroll_year' => $year,
                    'amount' => $take,
                    'business_id' => $loan->business_id,
                    'user_id' => Auth::id() ?? $loan->user_id,
                ]);

                $loan->remaining_balance = round((float) $loan->remaining_balance - $take, 2);
                if ($loan->remaining_balance <= 0.00001) {
                    $loan->remaining_balance = 0;
                    $loan->status = EmployeeLoan::STATUS_COMPLETED;
                }
                $loan->save();

                $applied = round($applied + $take, 2);
                $remainingToApply = round($remainingToApply - $take, 2);
            }

            SalaryBenefit::query()
                ->where('employee_id', $employeeId)
                ->where('month', $month)
                ->where('year', $year)
                ->where('type', 'loan')
                ->delete();

            if ($applied > 0) {
                $salaryBenefit = new SalaryBenefit();
                $salaryBenefit->employee_id = $employeeId;
                $salaryBenefit->month = $month;
                $salaryBenefit->year = $year;
                $salaryBenefit->description = 'Employee Loan deduction for ' . $month . '/' . $year;
                $salaryBenefit->amount = $applied;
                $salaryBenefit->type = 'loan';
                $salaryBenefit->save();
            }

            return $applied;
        });
    }
}
