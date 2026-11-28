<?php

namespace App\Http\Controllers\User;

use App\Exports\PayslipsExport;
use App\Http\Controllers\Controller;
use App\Mail\GeneralMail;
use App\Models\Account;
use App\Models\Approvals;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\EmailTemplate;
use App\Models\Holiday;
use App\Models\Payroll;
use App\Models\SalaryAdvance;
use App\Models\SalaryBenefit;
use App\Models\Timesheet;
use App\Models\Transaction;
use App\Models\TransactionMethod;
use App\Models\User;
use App\Notifications\SendPayrollApprovalRequest;
use App\Services\EmployeeLoanService;
use App\Utilities\Overrider;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Validator;
use Illuminate\Support\Facades\Gate;

class PayrollController extends Controller
{

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {

            if (package()->payroll_module != 1) {
                if (!$request->ajax()) {
                    return back()->with('error', _lang('Sorry, This module is not available in your current package !'));
                } else {
                    return response()->json(['result' => 'error', 'message' => _lang('Sorry, This module is not available in your current package !')]);
                }
            }

            return $next($request);
        });
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        Gate::authorize('payslips.view');
        $month = $request->month ?? date('m');
        $year = $request->year ?? date('Y');
        $search = $request->search;
        $per_page = $request->per_page ?? 50;

        // Store month and year in session
        session(['month' => $month, 'year' => $year]);

        // Check if current user is a configured approver
        $currentUserId = auth()->id();
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        $hasConfiguredApprovers = is_array($configuredUserIds) && count($configuredUserIds) > 0;
        $isCurrentUserApprover = $hasConfiguredApprovers && in_array($currentUserId, $configuredUserIds);

        // Check if current user is a configured payroll verifier
        $checkerUsersJson = get_business_option('payroll_checker_users', '[]');
        $configuredCheckerUserIds = json_decode($checkerUsersJson, true);
        $hasConfiguredCheckers = is_array($configuredCheckerUserIds) && count($configuredCheckerUserIds) > 0;
        $isCurrentUserChecker = $hasConfiguredCheckers && in_array($currentUserId, $configuredCheckerUserIds);

        $approvers = [];
        if ($hasConfiguredApprovers) {
            $approvers = User::whereIn('id', $configuredUserIds)
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->get();
        }

        $approvalEmailTemplate = EmailTemplate::where('slug', 'PAYROLL_APPROVAL_REQUEST')
            ->where('email_status', 1)
            ->first();

        $query = Payroll::query()
            ->where('payslips.business_id', $request->activeBusiness->id)
            ->where('month', $month)
            ->where('year', $year)
            ->with('staff', 'staff.salary_benefits', 'approvals.actionUser', 'business');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('employee_id', 'like', "%$search%")
                    ->orWhereHas('employee', function ($q) use ($search) {
                        $q->where('name', 'like', "%$search%");
                    })
                    ->orWhere('current_salary', 'like', "%$search%");
            });
        }

        // Handle sorting
        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';

        // Handle relationship sorting
        if (str_contains($sortColumn, '.')) {
            $parts = explode('.', $sortColumn);
            $column = $parts[1];
            $query->join('employees', 'payslips.employee_id', '=', 'employees.id')
                ->where('employees.business_id', $request->activeBusiness->id)
                ->orderBy('employees.' . $column, $sortDirection)
                ->select('payslips.*');
        } else {
            $query->orderBy('payslips.' . $sortColumn, $sortDirection);
        }

        $payrolls = $query->paginate($per_page);

        // Calculate totals
        $totals = [
            'net_salary' => $payrolls->sum('net_salary'),
            'current_salary' => $payrolls->sum('current_salary'),
            'total_allowance' => $payrolls->sum('total_allowance'),
            'total_deduction' => $payrolls->sum('total_deduction'),
            'tax_amount' => $payrolls->sum('tax_amount'),
            'advance' => $payrolls->sum('advance'),
            'loan' => $payrolls->sum('loan'),
        ];

        return Inertia::render('Backend/User/Payroll/List', [
            'payrolls' => $payrolls->items(),
            'meta' => [
                'current_page' => $payrolls->currentPage(),
                'per_page' => $payrolls->perPage(),
                'from' => $payrolls->firstItem(),
                'to' => $payrolls->lastItem(),
                'total' => $payrolls->total(),
                'last_page' => $payrolls->lastPage(),
            ],
            'filters' => [
                'search' => $search,
                'sorting' => $sorting,
            ],
            'years' => range(date('Y') - 5, date('Y') + 5),
            'year' => $year,
            'month' => $month,
            'totals' => $totals,
            'accounts' => Account::where('business_id', $request->activeBusiness->id)->get(),
            'methods' => TransactionMethod::where('business_id', $request->activeBusiness->id)->get(),
            'trashed_payrolls' => Payroll::onlyTrashed()->where('business_id', $request->activeBusiness->id)->count(),
            'hasConfiguredApprovers' => $hasConfiguredApprovers,
            'isCurrentUserApprover' => $isCurrentUserApprover,
            'hasConfiguredCheckers' => $hasConfiguredCheckers,
            'isCurrentUserChecker' => $isCurrentUserChecker,
            'approvers' => $approvers,
            'emailTemplate' => $approvalEmailTemplate,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */

    public function store(Request $request)
    {
        Gate::authorize('payslips.create');
        $validator = Validator::make($request->all(), [
            'month' => 'required',
            'year'  => 'required|integer',
        ]);

        if ($validator->fails()) {
            return redirect()->route('payslips.create')
                ->withErrors($validator)
                ->withInput();
        }

        $month = str_pad($request->month, 2, '0', STR_PAD_LEFT);
        $year  = $request->year;

        DB::beginTransaction();
        // Get employees for payroll generation
        $employees = $this->getEmployeesForPayroll($month, $year);

        if ($employees->isEmpty()) {
            DB::rollBack();
            return back()->with('error', _lang('Payslip is already generated for the selected period !'));
        }

        // Get business settings
        $businessSettings = $this->getBusinessSettings();

        foreach ($employees as $employee) {
            $this->validateEmployeeRequirements($employee);
            $this->generateEmployeePayroll($employee, $month, $year, $businessSettings);
        }

        // Create audit log
        $this->createAuditLog(count($employees));

        DB::commit();
        return redirect()->back()->with('success', _lang('Payslip Generated Successfully'));
    }

    /**
     * Duplicate employee benefits from previous month
     */

    /**
     * Get employees for payroll generation
     */
    private function getEmployeesForPayroll($month, $year)
    {
        return Employee::with([
            'salary_benefits' => function ($q) use ($month, $year) {
                $q->where('month', $month)->where('year', $year);
            },
        ])
            ->whereDoesntHave('payslips', function ($query) use ($month, $year) {
                $query->where('month', $month)->where('year', $year);
            })
            ->where(function (Builder $query) {
                $query->whereNull('end_date')->orWhere('end_date', '>', now());
            })
            ->get();
    }

    /**
     * Get business settings for payroll calculations
     */
    private function getBusinessSettings()
    {
        $business = request()->activeBusiness;

        return [
            'business' => $business,
            'weekendOption' => (function_exists('package') && package()->time_sheet_module == 1)
                ? (json_decode(get_business_option('weekends'), true) ?: [])
                : null,
            'overtimeMultiplier' => floatval(get_business_option('overtime_rate_multiplier') ?: 1),
            'publicHolidayMultiplier' => floatval(get_business_option('public_holiday_rate_multiplier') ?: 1),
            'weekendMultiplier' => floatval(get_business_option('weekend_holiday_rate_multiplier') ?: 1),
        ];
    }

    /**
     * Validate employee requirements based on timesheet setting
     */
    private function validateEmployeeRequirements($employee)
    {
        if ($employee->time_sheet_based == 1) {
            if (empty($employee->working_hours) || $employee->working_hours == 0) {
                throw new \Exception("Working hours is not set for {$employee->name}");
            }
        }
        // If time_sheet_based == 0, working_hours and max_overtime are not required
    }

    /**
     * Generate payroll for a single employee
     */
    private function generateEmployeePayroll($employee, $month, $year, $businessSettings)
    {
        $calculationData = $this->calculateWorkingData($employee, $month, $year, $businessSettings);
        $benefitsData = $this->getSalaryBenefits($employee, $month, $year);

        $payroll = $this->createPayrollRecord($employee, $month, $year, $calculationData, $benefitsData, $businessSettings);
        $payroll->save();

        if (($benefitsData['loan'] ?? 0) > 0) {
            app(EmployeeLoanService::class)->applyPayrollDeductions(
                (int) $employee->id,
                (int) $month,
                (int) $year,
                (int) $payroll->id
            );
        }

        // Create approval records for configured approvers
        $this->createPayrollApprovalRecords($payroll);
        $this->createPayrollCheckerRecords($payroll);
    }

    /**
     * Create approval records for a payroll
     */
    private function createPayrollApprovalRecords(Payroll $payroll): void
    {
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        
        if (!is_array($configuredUserIds) || empty($configuredUserIds)) {
            return;
        }

        // Filter to only include user IDs that actually exist in the database
        $validUserIds = \App\Models\User::whereIn('id', $configuredUserIds)->pluck('id')->toArray();
        
        if (empty($validUserIds)) {
            return;
        }

        foreach ($validUserIds as $userId) {
            $payroll->approvals()->create([
                'ref_name' => 'payroll',
                'checker_type' => 'approval',
                'action_user' => $userId,
                'status' => 0, // pending
            ]);
        }
    }

    /**
     * Create verification records for a payroll.
     */
    private function createPayrollCheckerRecords(Payroll $payroll): void
    {
        $checkerUsersJson = get_business_option('payroll_checker_users', '[]');
        $configuredUserIds = json_decode($checkerUsersJson, true);

        if (!is_array($configuredUserIds) || empty($configuredUserIds)) {
            return;
        }

        $validUserIds = \App\Models\User::whereIn('id', $configuredUserIds)->pluck('id')->toArray();

        foreach ($validUserIds as $userId) {
            $existingChecker = Approvals::where('ref_id', $payroll->id)
                ->where('ref_name', 'payroll')
                ->where('checker_type', 'checker')
                ->where('action_user', $userId)
                ->first();

            if (!$existingChecker) {
                $payroll->checkers()->create([
                    'ref_name' => 'payroll',
                    'checker_type' => 'checker',
                    'action_user' => $userId,
                    'status' => 0,
                ]);
            }
        }
    }

    /**
     * Sync approval records for a payroll with the configured approvers
     * Adds missing approvers and removes approvers no longer in the list (if they haven't acted)
     */
    private function syncApprovalRecordsForPayroll(Payroll $payroll, array $configuredUserIds): void
    {
        // Filter to only include user IDs that actually exist in the database
        $validUserIds = \App\Models\User::whereIn('id', $configuredUserIds)->pluck('id')->toArray();
        
        if (empty($validUserIds)) {
            return;
        }

        // Get existing approval user IDs for this payroll
        $existingApproverIds = $payroll->approvals->pluck('action_user')->toArray();

        // Add missing approvers
        foreach ($validUserIds as $userId) {
            if (!in_array($userId, $existingApproverIds)) {
                $payroll->approvals()->create([
                    'ref_name' => 'payroll',
                    'checker_type' => 'approval',
                    'action_user' => $userId,
                    'status' => 0, // pending
                ]);
            }
        }

        // Remove approvers who are no longer in the configured list
        // Only remove if they haven't taken action yet (status = 0)
        Approvals::where('ref_id', $payroll->id)
            ->where('ref_name', 'payroll')
            ->where('checker_type', 'approval')
            ->where('status', 0) // Only remove pending approvals
            ->whereNotIn('action_user', $validUserIds)
            ->delete();
    }

    /**
     * Sync verification records for a payroll with configured checkers.
     */
    private function syncCheckerRecordsForPayroll(Payroll $payroll, array $configuredUserIds): void
    {
        $validUserIds = \App\Models\User::whereIn('id', $configuredUserIds)->pluck('id')->toArray();
        $existingCheckerIds = $payroll->checkers->pluck('action_user')->toArray();

        foreach ($validUserIds as $userId) {
            if (!in_array($userId, $existingCheckerIds)) {
                $payroll->checkers()->create([
                    'ref_name' => 'payroll',
                    'checker_type' => 'checker',
                    'action_user' => $userId,
                    'status' => 0,
                ]);
            }
        }

        $pendingCheckers = Approvals::where('ref_id', $payroll->id)
            ->where('ref_name', 'payroll')
            ->where('checker_type', 'checker')
            ->where('status', 0);

        if (empty($validUserIds)) {
            $pendingCheckers->delete();
        } else {
            $pendingCheckers->whereNotIn('action_user', $validUserIds)->delete();
        }
    }

    /**
     * Calculate working data for employee
     */
    private function calculateWorkingData($employee, $month, $year, $businessSettings)
    {
        $required_working_days = cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $public_holidays = 0;
        $weekend = 0;
        $required_working_hours = $employee->working_hours * $required_working_days;
        $actual_working_hours = $required_working_hours;
        $overtime_hours = 0;

        if ($employee->time_sheet_based == 1 && package()->time_sheet_module == 1) {
            return $this->calculateTimesheetBasedData($employee, $month, $year, $businessSettings);
        }

        return [
            'required_working_days' => $required_working_days,
            'public_holidays' => $public_holidays,
            'weekend' => $weekend,
            'required_working_hours' => $required_working_hours,
            'actual_working_hours' => $actual_working_hours,
            'overtime_hours' => $overtime_hours,
        ];
    }

    /**
     * Calculate timesheet-based working data
     */
    private function calculateTimesheetBasedData($employee, $month, $year, $businessSettings)
    {
        $weekends = array_map('strtolower', $businessSettings['weekendOption'] ?: []);
        $business = $businessSettings['business'];

        $holidays = Holiday::where('business_id', $business->id)
            ->whereMonth('date', $month)
            ->whereYear('date', $year)
            ->get();

        $specificWeekendDays = $this->countSpecificDaysInMonth($year, $month, $businessSettings['weekendOption']);
        $required_working_days = cal_days_in_month(CAL_GREGORIAN, $month, $year) - $holidays->count() - $specificWeekendDays;

        $public_holidays = Timesheet::where('employee_id', $employee->id)
            ->whereIn('date', $holidays->pluck('date'))
            ->sum('working_hours');

        $timesheets = Timesheet::where('employee_id', $employee->id)
            ->whereMonth('date', $month)
            ->whereYear('date', $year)
            ->get();

        $weekend = $timesheets
            ->filter(function ($ts) use ($weekends) {
                $dayName = strtolower(Carbon::createFromFormat(get_date_format(), $ts->date)->format('l'));
                return in_array($dayName, $weekends);
            })
            ->sum('working_hours');

        $required_working_hours = $required_working_days * $employee->working_hours;
        $actual_working_hours = $timesheets->sum('working_hours');

        $maxOvertimePerDay = $employee->max_overtime_hours ?? 0;
        $overtime_hours = min(max($actual_working_hours - $required_working_hours, 0), $maxOvertimePerDay * max($required_working_days, 0));

        return [
            'required_working_days' => $required_working_days,
            'public_holidays' => $public_holidays,
            'weekend' => $weekend,
            'required_working_hours' => $required_working_hours,
            'actual_working_hours' => $actual_working_hours,
            'overtime_hours' => $overtime_hours,
        ];
    }

    /**
     * Get employee benefits and deductions
     */
    private function getSalaryBenefits($employee, $month, $year)
    {
        $benefits = $employee->salary_benefits()
            ->where('month', $month)
            ->where('year', $year)
            ->where('type', 'add')->get();
        $deductions = $employee->salary_benefits()
            ->where('month', $month)
            ->where('year', $year)
            ->where('type', 'deduct')->get();

        $approvedAdvanceAmount = SalaryAdvance::where('employee_id', $employee->id)
            ->where('payroll_month', $month)
            ->where('payroll_year', $year)
            ->where('approval_status', 1)
            ->sum('amount');

        if ($approvedAdvanceAmount > 0) {
            $salary_benefit = new SalaryBenefit;
            $salary_benefit->employee_id = $employee->id;
            $salary_benefit->month = $month;
            $salary_benefit->year = $year;
            $salary_benefit->description = 'Salary Advance for ' . $month . '/' . $year;
            $salary_benefit->amount = $approvedAdvanceAmount;
            $salary_benefit->type = 'advance';
            $salary_benefit->save();
        }

        $advance = $employee->salary_benefits()
            ->where('month', $month)
            ->where('year', $year)
            ->where('type', 'advance')->sum('amount') ?? 0;

        $loanDue = app(EmployeeLoanService::class)->dueLoansForEmployee((int) $employee->id, (int) $month, (int) $year);
        $loan = (float) ($loanDue['loan'] ?? 0);

        return [
            'benefits' => $benefits,
            'deductions' => $deductions,
            'advance' => $advance,
            'loan' => $loan,
            'total_benefits' => $benefits->sum('amount'),
            // Manual deductions only — advance/loan are stored on their own columns.
            'total_deduction' => $deductions->sum('amount'),
        ];
    }

    /**
     * Create payroll record
     */
    private function createPayrollRecord($employee, $month, $year, $calculationData, $benefitsData, $businessSettings)
    {
        // Guard against division by zero
        $cost_base = $calculationData['required_working_hours'] > 0
            ? ($employee->basic_salary / $calculationData['required_working_hours'])
            : 0;

        $payroll = new Payroll();
        $payroll->employee_id = $employee->id;
        $payroll->month = $month;
        $payroll->year = $year;
        $payroll->required_working_days = $calculationData['required_working_days'];
        $payroll->public_holiday = $calculationData['public_holidays'];
        $payroll->weekend = $calculationData['weekend'];
        $payroll->required_working_hours = $calculationData['required_working_hours'];
        $payroll->overtime_hours = $calculationData['overtime_hours'];
        $payroll->cost_normal_hours = $cost_base;
        $payroll->cost_overtime_hours = $cost_base * $businessSettings['overtimeMultiplier'];
        $payroll->cost_public_holiday = $cost_base * $businessSettings['publicHolidayMultiplier'];
        $payroll->cost_weekend = $cost_base * $businessSettings['weekendMultiplier'];
        $payroll->total_cost_normal_hours = $payroll->cost_normal_hours * $calculationData['actual_working_hours'];
        $payroll->total_cost_overtime_hours = $payroll->cost_overtime_hours * $calculationData['overtime_hours'];
        $payroll->total_cost_public_holiday = $payroll->cost_public_holiday * $calculationData['public_holidays'];
        $payroll->total_cost_weekend = $payroll->cost_weekend * $calculationData['weekend'];
        $payroll->current_salary = $employee->basic_salary;
        $advance = (float) ($benefitsData['advance'] ?? 0);
        $loan = (float) ($benefitsData['loan'] ?? 0);
        $payroll->net_salary = $payroll->total_cost_normal_hours
            + $payroll->total_cost_overtime_hours
            + $payroll->total_cost_public_holiday
            + $payroll->total_cost_weekend
            + $benefitsData['total_benefits']
            - $benefitsData['total_deduction']
            - $advance
            - $loan;
        $payroll->tax_amount = 0;
        $payroll->total_allowance = $benefitsData['total_benefits'];
        $payroll->total_deduction = $benefitsData['total_deduction'];
        $payroll->absence_fine = 0;
        $payroll->advance = $advance;
        $payroll->loan = $loan;
        $payroll->loan_description = $loan > 0
            ? 'Employee loan installment (includes carry-forward if any)'
            : null;
        $payroll->status = 0;

        return $payroll;
    }

    /**
     * Create audit log entry
     */
    private function createAuditLog($employeeCount)
    {
        $audit = new AuditLog();
        $audit->date_changed = now()->format('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Generated Payslip for ' . $employeeCount . ' employees';
        $audit->save();
    }

    function countSpecificDaysInMonth($year, $month, $weekends)
    {
        $totalDays = cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $count = 0;

        // Map day names to numbers for easy comparison
        $dayMap = [
            'sunday' => 0,
            'monday' => 1,
            'tuesday' => 2,
            'wednesday' => 3,
            'thursday' => 4,
            'friday' => 5,
            'saturday' => 6,
        ];

        // Convert weekend names to day numbers
        $weekendNumbers = array_map(function ($day) use ($dayMap) {
            return $dayMap[$day];
        }, $weekends);

        // Loop through each day of the month
        for ($day = 1; $day <= $totalDays; $day++) {
            $timestamp = mktime(0, 0, 0, $month, $day, $year);
            $dayOfWeek = date('w', $timestamp); // 0 (Sun) to 6 (Sat)

            if (in_array($dayOfWeek, $weekendNumbers)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $payroll = Payroll::with(
            'staff',
            'staff.department',
            'staff.designation',
            'approvals.actionUser',
            'checkers.actionUser'
        )->find($id);

        if (!$payroll) {
            abort(404, 'Payroll not found');
        }

        // Check if there are configured approval users for this business
        $payrollApprovalUsersJson = get_business_option('payroll_approval_users', '[]');
        $approvalUsersCount = 0;
        $hasConfiguredApprovers = false;
        $configuredUserIds = [];
        
        $usersArray = json_decode($payrollApprovalUsersJson, true);
        if (is_array($usersArray) && count($usersArray) > 0) {
            $approvalUsersCount = count($usersArray);
            $hasConfiguredApprovers = true;
            $configuredUserIds = $usersArray;
        }

        // Sync approval records for draft payrolls
        // This ensures new approvers are added to existing payrolls
        if ($hasConfiguredApprovers && $payroll->status == 0) {
            $this->syncApprovalRecordsForPayroll($payroll, $configuredUserIds);
            // Reload approvals with actionUser relationship
            $payroll->load('approvals.actionUser');
        }

        $payrollCheckerUsersJson = get_business_option('payroll_checker_users', '[]');
        $configuredCheckerUserIds = json_decode($payrollCheckerUsersJson, true);
        $hasConfiguredCheckers = is_array($configuredCheckerUserIds) && count($configuredCheckerUserIds) > 0;

        if ((int) $payroll->status === 0 && $payroll->checker_status == 0) {
            $this->syncCheckerRecordsForPayroll(
                $payroll,
                $hasConfiguredCheckers ? $configuredCheckerUserIds : []
            );
            $payroll->load('checkers.actionUser');
        }

        $working_days = Attendance::whereMonth('date', $payroll->month)
            ->whereYear('date', $payroll->year)
            ->groupBy('date')->get()->count();

        $absence = Attendance::where('employee_id', $payroll->employee_id)
            ->selectRaw("SUM(CASE WHEN attendance.leave_duration = 'half_day' THEN 0.5 ELSE 1 END) as absence")
            ->whereMonth('date', $payroll->month)
            ->whereYear('date', $payroll->year)
            ->where('attendance.status', 0)
            ->first();

        $absence = $absence ? $absence->absence : 0;

        $allowances = array();
        $deductions = array();

        $benefits = $payroll->employee->salary_benefits()
            ->where('month', $payroll->month)
            ->where('year', $payroll->year)
            ->get();

        foreach ($benefits as $benefit) {
            if ($benefit->type == 'add') {
                $allowances[] = [
                    'description' => $benefit->description,
                    'amount' => $benefit->amount
                ];
            } elseif ($benefit->type == 'deduct') {
                $deductions[] = [
                    'description' => $benefit->description,
                    'amount' => $benefit->amount
                ];
            }
        }

        $approvedAdvanceAmount = SalaryAdvance::where('employee_id', $payroll->employee_id)
            ->where('payroll_month', $payroll->month)
            ->where('payroll_year', $payroll->year)
            ->where('approval_status', 1)
            ->sum('amount');

        if ($approvedAdvanceAmount > 0) {
            $salary_benefit = new SalaryBenefit;
            $salary_benefit->employee_id = $payroll->employee_id;
            $salary_benefit->month = $payroll->month;
            $salary_benefit->year = $payroll->year;
            $salary_benefit->description = 'Salary Advance for ' . $payroll->month . '/' . $payroll->year;
            $salary_benefit->amount = $approvedAdvanceAmount;
            $salary_benefit->type = 'advance';
            $salary_benefit->save();
        }

        $advance = $payroll->employee->salary_benefits()
            ->where('month', $payroll->month)
            ->where('year', $payroll->year)
            ->where('type', 'advance')
            ->sum('amount');

        $actual_normal_working_hours = Timesheet::where('employee_id', $payroll->employee_id)
            ->whereMonth('date', $payroll->month)
            ->whereYear('date', $payroll->year)
            ->sum('working_hours');
        $overtime_hours = min(max($actual_normal_working_hours - $payroll->required_working_hours, 0), $payroll->employee->max_overtime_hours * $payroll->required_working_days);

        $actual_working_hours = $actual_normal_working_hours - $overtime_hours;

        return Inertia::render('Backend/User/Payroll/View', [
            'payroll' => $payroll,
            'working_days' => $working_days,
            'absence' => $absence,
            'allowances' => $allowances,
            'deductions' => $deductions,
            'advance' => $advance,
            'actual_working_hours' => $actual_working_hours,
            'approvalUsersCount' => $payroll->approvals->count(),
            'hasConfiguredApprovers' => $hasConfiguredApprovers,
            'checkerUsersCount' => $payroll->checkers->count(),
            'hasConfiguredCheckers' => $hasConfiguredCheckers,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        DB::beginTransaction();

        $payroll = Payroll::find($id);
        if ($payroll->status != 0) {
            return redirect()->back()->with('error', _lang('Sorry, Only unpaid payslip can be modified !'));
        }

        // Delete the employee benefit for this employee/month/year and its salary benefits
        $salaryBenefit = SalaryBenefit::where('employee_id', $payroll->employee_id)
            ->where('month', $payroll->month)
            ->where('year', $payroll->year)
            ->get();

        if (!empty($salaryBenefit)) {
            // Delete salary benefits first if not using cascade
            foreach ($salaryBenefit as $eb) {
                $eb->forceDelete();
            }
        }

        if (isset($request->advance) && $request->advance > 0) {
            $salaryBenefit = new SalaryBenefit;
            $salaryBenefit->employee_id = $payroll->employee_id;
            $salaryBenefit->month = $payroll->month;
            $salaryBenefit->year = $payroll->year;
            $salaryBenefit->description = $request->advance_description;
            $salaryBenefit->amount = $request->advance;
            $salaryBenefit->type = 'advance';
            $salaryBenefit->save();
        }

        $benefits = 0;
        if (isset($request->allowances)) {
            for ($i = 0; $i < count($request->allowances); $i++) {
                if (!empty($request->allowances[$i]['amount'])) {
                    $salary_benefit = new SalaryBenefit;
                    $salary_benefit->employee_id = $payroll->employee_id;
                    $salary_benefit->month = $payroll->month;
                    $salary_benefit->year = $payroll->year;
                    $salary_benefit->description = $request->allowances[$i]['description'];
                    $salary_benefit->amount = $request->allowances[$i]['amount'];
                    $salary_benefit->type = 'add';
                    $salary_benefit->save();

                    $benefits += $request->allowances[$i]['amount'];
                }
            }
        }

        $deductions = 0;
        if (isset($request->deductions)) {
            for ($i = 0; $i < count($request->deductions); $i++) {
                if (!empty($request->deductions[$i]['amount'])) {
                    $salary_benefit = new SalaryBenefit;
                    $salary_benefit->employee_id = $payroll->employee_id;
                    $salary_benefit->month = $payroll->month;
                    $salary_benefit->year = $payroll->year;
                    $salary_benefit->description = $request->deductions[$i]['description'];
                    $salary_benefit->amount = $request->deductions[$i]['amount'];
                    $salary_benefit->type = 'deduct';
                    $salary_benefit->account_id = $request->deductions[$i]['account_id'];
                    $salary_benefit->save();

                    $deductions += $request->deductions[$i]['amount'];
                }
            }
        }

        $advance = (float) ($request->advance ?? 0);
        $requestedLoan = $request->has('loan')
            ? (float) $request->loan
            : (float) ($payroll->loan ?? 0);
        $loanDescription = $request->has('loan_description')
            ? $request->loan_description
            : $payroll->loan_description;

        // Keep payslip loan, repayment rows, and loan remaining_balance in sync.
        $loan = app(EmployeeLoanService::class)->syncPayslipLoanDeduction(
            (int) $payroll->employee_id,
            (int) $payroll->month,
            (int) $payroll->year,
            $requestedLoan,
            (int) $payroll->id
        );

        $total_benefits  = $payroll->current_salary + $benefits;
        $total_deduction = $deductions + $advance + $loan;

        $payroll->net_salary = ($total_benefits - $total_deduction - $payroll->tax_amount);
        $payroll->total_allowance = $benefits;
        $payroll->total_deduction = $deductions;
        $payroll->advance = $advance;
        $payroll->advance_description = $request->advance_description;
        $payroll->loan = $loan;
        $payroll->loan_description = $loan > 0
            ? ($loanDescription ?: 'Employee loan installment (includes carry-forward if any)')
            : null;
        $payroll->save();

        DB::commit();

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Updated Payslip for ' . $payroll->employee->name;
        $audit->save();

        return redirect()->back()->with('success', _lang('Updated Successfully'));
    }

    public function bulk_payment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payments'             => 'required|array',
            'payments.*.id'        => 'required|integer',
            'payments.*.amount'    => 'required|numeric|min:0',
            'credit_account_id'    => 'required',
            'debit_account_id'     => 'required',
            'advance_account_id'   => 'required',
            'payment_date'         => 'required|date',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $currentTime = now();
        $paymentDate = Carbon::parse($request->input('payment_date'))
            ->setTime($currentTime->hour, $currentTime->minute, $currentTime->second);
        $currency = Currency::where('name', request()->activeBusiness->currency)->first();
        $exchange_rate = $currency ? $currency->exchange_rate : 1;

        DB::beginTransaction();
        try {
            $payslipIds = array_column($request->payments, 'id');
            $payslips = Payroll::with('employee')->whereIn('id', $payslipIds)->get();
            $payslipMap = $payslips->keyBy('id');

            foreach ($request->payments as $payment) {
                if (!isset($payslipMap[$payment['id']])) {
                    continue;
                }
                $payslip = $payslipMap[$payment['id']];

                // Only process payslips with status 1 (approved), 2 (accrued), or 3 (partially paid)
                if (!in_array($payslip->status, [1, 2, 3])) {
                    continue;
                }

                $wasAccrued = $this->wasPayslipAccrued($payslip);

                $amount = floatval($payment['amount']);
                $payslip->paid = ($payslip->paid ?? 0) + $amount;

                // Determine status
                if ($payslip->paid >= $payslip->net_salary) {
                    $payslip->status = 4;
                } else {
                    $payslip->status = 3;
                }

                $payslip->save();

                // Credit transaction
                $creditTx = new Transaction();
                $creditTx->trans_date = $paymentDate->format('Y-m-d H:i');
                $creditTx->account_id = $request->credit_account_id;
                $creditTx->dr_cr = 'cr';
                $creditTx->transaction_amount = $amount;
                $creditTx->currency_rate = $exchange_rate;
                $creditTx->base_currency_amount = $amount;
                $creditTx->description = _lang('Staff Salary Payment ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                $creditTx->ref_id = $payslip->employee_id;
                $creditTx->ref_type = 'payslip';
                $creditTx->employee_id = $payslip->employee_id;
                $creditTx->save();

                $payslip->transaction_id = $creditTx->id;
                $payslip->save();

                if ($wasAccrued) {
                    $settlementAmount = $this->getAccruedPaymentSettlementAmount($payslip);

                    if ($settlementAmount > 0) {
                        $debitTx = new Transaction();
                        $debitTx->trans_date = $paymentDate->format('Y-m-d H:i');
                        $debitTx->account_id = $request->debit_account_id;
                        $debitTx->dr_cr = 'dr';
                        $debitTx->transaction_amount = $settlementAmount;
                        $debitTx->currency_rate = $exchange_rate;
                        $debitTx->base_currency_amount = $settlementAmount;
                        $debitTx->description = _lang('Staff Salary ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $debitTx->ref_id = $payslip->employee_id;
                        $debitTx->ref_type = 'payslip';
                        $debitTx->employee_id = $payslip->employee_id;
                        $debitTx->save();
                    }
                }

                // If fully paid, create debit transactions
                if (!$wasAccrued && $payslip->status == 4) {
                    // Payslip was not accrued, post full accounting entries
                    // Get deductions with specific accounts
                    $deductions = SalaryBenefit::where('employee_id', $payslip->employee_id)
                        ->where('month', $payslip->month)
                        ->where('year', $payslip->year)
                        ->where('type', 'deduct')
                        ->whereNotNull('account_id')
                        ->get();

                    $totalDeductions = $deductions->sum('amount');
                    $hasAdvance = $payslip->advance > 0;
                    $loanRepayments = app(EmployeeLoanService::class)->repaymentsForPayslip(
                        (int) $payslip->employee_id,
                        (int) $payslip->month,
                        (int) $payslip->year
                    );
                    $hasLoan = $loanRepayments->sum('amount') > 0 || (float) $payslip->loan > 0;
                    $hasDeductionsOrAdvance = $totalDeductions > 0 || $hasAdvance || $hasLoan;

                    if ($hasDeductionsOrAdvance) {
                        // If deductions or advance exist: Dr Current Salary, Cr Net Salary, Cr Deduction/Advance Accounts

                        // Debit current salary
                        $debitTx = new Transaction();
                        $debitTx->trans_date = $paymentDate->format('Y-m-d H:i');
                        $debitTx->account_id = $request->debit_account_id;
                        $debitTx->dr_cr = 'dr';
                        $debitTx->transaction_amount = $payslip->current_salary;
                        $debitTx->currency_rate = $exchange_rate;
                        $debitTx->base_currency_amount = $payslip->current_salary;
                        $debitTx->description = _lang('Staff Salary ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $debitTx->ref_id = $payslip->employee_id;
                        $debitTx->ref_type = 'payslip';
                        $debitTx->employee_id = $payslip->employee_id;
                        $debitTx->save();

                        // Credit deduction accounts
                        foreach ($deductions as $deduction) {
                            $deductTx = new Transaction();
                            $deductTx->trans_date = $paymentDate->format('Y-m-d H:i');
                            $deductTx->account_id = $deduction->account_id;
                            $deductTx->dr_cr = 'cr';
                            $deductTx->transaction_amount = $deduction->amount;
                            $deductTx->currency_rate = $exchange_rate;
                            $deductTx->base_currency_amount = $deduction->amount;
                            $deductTx->description = _lang('Payroll Deduction: ' . $deduction->description . ' - ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                            $deductTx->ref_id = $payslip->employee_id;
                            $deductTx->ref_type = 'payslip deduction';
                            $deductTx->employee_id = $payslip->employee_id;
                            $deductTx->save();
                        }

                        // Credit advance account if any
                        if ($hasAdvance) {
                            $advanceTx = new Transaction();
                            $advanceTx->trans_date = $paymentDate->format('Y-m-d H:i');
                            $advanceTx->account_id = $request->advance_account_id;
                            $advanceTx->dr_cr = 'cr';
                            $advanceTx->transaction_amount = $payslip->advance;
                            $advanceTx->currency_rate = $exchange_rate;
                            $advanceTx->base_currency_amount = $payslip->advance;
                            $advanceTx->description = _lang('Staff Salary Advance ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                            $advanceTx->ref_id = $payslip->employee_id;
                            $advanceTx->ref_type = 'payslip advance';
                            $advanceTx->employee_id = $payslip->employee_id;
                            $advanceTx->save();
                        }

                        foreach ($loanRepayments as $repayment) {
                            if (!$repayment->loan?->loan_account_id || $repayment->amount <= 0) {
                                continue;
                            }
                            $loanTx = new Transaction();
                            $loanTx->trans_date = $paymentDate->format('Y-m-d H:i');
                            $loanTx->account_id = $repayment->loan->loan_account_id;
                            $loanTx->dr_cr = 'cr';
                            $loanTx->transaction_amount = $repayment->amount;
                            $loanTx->currency_rate = $exchange_rate;
                            $loanTx->base_currency_amount = $repayment->amount;
                            $loanTx->description = _lang('Staff Loan Deduction ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                            $loanTx->ref_id = $repayment->employee_loan_id;
                            $loanTx->ref_type = 'payslip loan';
                            $loanTx->employee_id = $payslip->employee_id;
                            $loanTx->save();
                        }
                    } else {
                        // Debit net salary 
                        $debitTx = new Transaction();
                        $debitTx->trans_date = $paymentDate->format('Y-m-d H:i');
                        $debitTx->account_id = $request->debit_account_id;
                        $debitTx->dr_cr = 'dr';
                        $debitTx->transaction_amount = $payslip->net_salary;
                        $debitTx->currency_rate = $exchange_rate;
                        $debitTx->base_currency_amount = $payslip->net_salary;
                        $debitTx->description = _lang('Staff Salary ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $debitTx->ref_id = $payslip->employee_id;
                        $debitTx->ref_type = 'payslip';
                        $debitTx->employee_id = $payslip->employee_id;
                        $debitTx->save();

                        // Note: Net salary credit is already handled above in the main credit transaction
                    }
                }
            }

            // audit log
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->user()->id;
            $audit->event = 'Processed Payslip Payment for ' . count($payslips ?? []) . ' employees';
            $audit->save();

            DB::commit();

            return redirect()->back()->with('success', _lang('Payment Processed Successfully'));
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function wasPayslipAccrued(Payroll $payslip): bool
    {
        if ((int) $payslip->status === 2) {
            return true;
        }

        return Transaction::where('ref_id', $payslip->employee_id)
            ->where('ref_type', 'payslip')
            ->where('dr_cr', 'dr')
            ->where('description', 'like', '%' . $payslip->month . ' ' . $payslip->year . '%')
            ->exists();
    }

    private function getAccruedPaymentSettlementAmount(Payroll $payslip): float
    {
        $postedSettlementAmount = (float) Transaction::where('ref_id', $payslip->employee_id)
            ->where('ref_type', 'payslip')
            ->where('dr_cr', 'dr')
            ->where('description', 'like', '%' . $payslip->month . '/' . $payslip->year . '%')
            ->sum('transaction_amount');

        $paidAmount = min((float) ($payslip->paid ?? 0), (float) $payslip->net_salary);

        return max(0, $paidAmount - $postedSettlementAmount);
    }

    public function bulk_accrue(Request $request)
    {
        if (empty($request->ids) || !is_array($request->ids)) {
            return back()->with('error', _lang('You must select at least one employee'))->withInput();
        }

        $validator = Validator::make($request->all(), [
            'liability_account_id' => 'required',
            'expense_account_id'   => 'required',
            'advance_account_id'   => 'required',
            'accrue_date'          => 'required|date',
        ], [
            'liability_account_id.required' => 'You must select debit account',
            'expense_account_id.required'   => 'Expense account is required',
            'advance_account_id.required'   => 'Advance account is required',
            'accrue_date.required'          => 'Accrue date is required',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        DB::beginTransaction();
        try {
            $currency = Currency::where('name', request()->activeBusiness->currency)->first();
            $exchange_rate = $currency ? $currency->exchange_rate : 1;

            $payslips = Payroll::with('employee')
                ->whereIn('id', $request->ids)
                ->where('status', 1)
                ->get();

            if ($payslips->isEmpty()) {
                DB::rollBack();
                return back()->with('error', _lang('No active payslips found'));
            }

            foreach ($payslips as $payslip) {
                // Get deductions with specific accounts
                $deductions = SalaryBenefit::where('employee_id', $payslip->employee_id)
                    ->where('month', $payslip->month)
                    ->where('year', $payslip->year)
                    ->where('type', 'deduct')
                    ->whereNotNull('account_id')
                    ->get();

                $totalDeductions = $deductions->sum('amount');
                $hasAdvance = $payslip->advance > 0;
                $loanRepayments = app(EmployeeLoanService::class)->repaymentsForPayslip(
                    (int) $payslip->employee_id,
                    (int) $payslip->month,
                    (int) $payslip->year
                );
                $hasLoan = $loanRepayments->sum('amount') > 0 || (float) $payslip->loan > 0;
                $hasDeductionsOrAdvance = $totalDeductions > 0 || $hasAdvance || $hasLoan;

                // Credit liability (net salary)
                $liabilityTx = new Transaction();
                $liabilityTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                $liabilityTx->account_id = $request->liability_account_id;
                $liabilityTx->transaction_method = $request->method ?? null;
                $liabilityTx->dr_cr = 'cr';
                $liabilityTx->transaction_amount = $payslip->net_salary;
                $liabilityTx->currency_rate = $exchange_rate;
                $liabilityTx->base_currency_amount = $payslip->net_salary;
                $liabilityTx->description = _lang('Staff Salary ' . $payslip->month . '/' . $payslips->first()->year) . ' - ' . $payslip->employee->name;
                $liabilityTx->ref_id = $payslip->employee_id;
                $liabilityTx->ref_type = 'payslip';
                $liabilityTx->employee_id = $payslip->employee_id;
                $liabilityTx->save();

                if ($hasDeductionsOrAdvance) {
                    // Debit expense (current salary)
                    $expenseTx = new Transaction();
                    $expenseTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                    $expenseTx->account_id = $request->expense_account_id;
                    $expenseTx->dr_cr = 'dr';
                    $expenseTx->transaction_amount = $payslip->current_salary;
                    $expenseTx->currency_rate = $exchange_rate;
                    $expenseTx->base_currency_amount = $payslip->current_salary;
                    $expenseTx->description = _lang('Staff Salary Expense ' . $payslip->month . ' ' . $payslips->first()->year) . ' - ' . $payslip->employee->name;
                    $expenseTx->ref_id = $payslip->employee_id;
                    $expenseTx->ref_type = 'payslip';
                    $expenseTx->employee_id = $payslip->employee_id;
                    $expenseTx->save();

                    // Credit deduction accounts
                    foreach ($deductions as $deduction) {
                        $deductTx = new Transaction();
                        $deductTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                        $deductTx->account_id = $deduction->account_id;
                        $deductTx->dr_cr = 'cr';
                        $deductTx->transaction_amount = $deduction->amount;
                        $deductTx->currency_rate = $exchange_rate;
                        $deductTx->base_currency_amount = $deduction->amount;
                        $deductTx->description = _lang('Payroll Deduction: ' . $deduction->description . ' - ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $deductTx->ref_id = $payslip->employee_id;
                        $deductTx->ref_type = 'payslip deduction';
                        $deductTx->employee_id = $payslip->employee_id;
                        $deductTx->save();
                    }

                    // Credit advance account if any
                    if ($hasAdvance) {
                        $advanceTx = new Transaction();
                        $advanceTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                        $advanceTx->account_id = $request->advance_account_id;
                        $advanceTx->dr_cr = 'cr';
                        $advanceTx->transaction_amount = $payslip->advance;
                        $advanceTx->currency_rate = $exchange_rate;
                        $advanceTx->base_currency_amount = $payslip->advance;
                        $advanceTx->description = _lang('Staff Salary Advance ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $advanceTx->ref_id = $payslip->employee_id;
                        $advanceTx->ref_type = 'payslip advance';
                        $advanceTx->employee_id = $payslip->employee_id;
                        $advanceTx->save();
                    }

                    foreach ($loanRepayments as $repayment) {
                        if (!$repayment->loan?->loan_account_id || $repayment->amount <= 0) {
                            continue;
                        }
                        $loanTx = new Transaction();
                        $loanTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                        $loanTx->account_id = $repayment->loan->loan_account_id;
                        $loanTx->dr_cr = 'cr';
                        $loanTx->transaction_amount = $repayment->amount;
                        $loanTx->currency_rate = $exchange_rate;
                        $loanTx->base_currency_amount = $repayment->amount;
                        $loanTx->description = _lang('Staff Loan Deduction ' . $payslip->month . '/' . $payslip->year) . ' - ' . $payslip->employee->name;
                        $loanTx->ref_id = $repayment->employee_loan_id;
                        $loanTx->ref_type = 'payslip loan';
                        $loanTx->employee_id = $payslip->employee_id;
                        $loanTx->save();
                    }
                } else {
                    // Debit expense (net salary)
                    $expenseTx = new Transaction();
                    $expenseTx->trans_date = Carbon::parse($request->accrue_date)->format('Y-m-d H:i:s');
                    $expenseTx->account_id = $request->expense_account_id;
                    $expenseTx->dr_cr = 'dr';
                    $expenseTx->transaction_amount = $payslip->net_salary;
                    $expenseTx->currency_rate = $exchange_rate;
                    $expenseTx->base_currency_amount = $payslip->net_salary;
                    $expenseTx->description = _lang('Staff Salary Expense ' . $payslip->month . ' ' . $payslips->first()->year) . ' - ' . $payslip->employee->name;
                    $expenseTx->ref_id = $payslip->employee_id;
                    $expenseTx->ref_type = 'payslip';
                    $expenseTx->employee_id = $payslip->employee_id;
                    $expenseTx->save();
                }

                $payslip->status = 2;
                $payslip->transaction_id = $expenseTx->id;
                $payslip->save();
            }

            // audit log
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->user()->id;
            $audit->event = 'Accruement made for ' . count($payslips) . ' employees';
            $audit->save();

            DB::commit();

            return back()->with('success', _lang('Payroll accrued successfully'));
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */

    public function destroy($id)
    {
        Gate::authorize('payslips.delete');
        $payroll = Payroll::with('employee')->find($id);

        if (!$payroll) {
            return redirect()->back()->with('error', _lang('Payslip not found'));
        }

        DB::beginTransaction();
        try {
            // Delete related transactions
            Transaction::where('ref_id', $payroll->employee_id)
                ->where(function($query) {
                    $query->where('ref_type', 'payslip')
                        ->orWhere('ref_type', 'payslip advance')
                        ->orWhere('ref_type', 'payslip deduction')
                        ->orWhere('ref_type', 'payslip loan');
                })
                ->where(function($query) use ($payroll) {
                    $query->where('description', 'like', '%' . $payroll->month . '/' . $payroll->year . '%')
                        ->orWhere('description', 'like', '%' . $payroll->month . ' ' . $payroll->year . '%');
                })
                ->delete();

            app(EmployeeLoanService::class)->reversePayrollDeductions(
                (int) $payroll->employee_id,
                (int) $payroll->month,
                (int) $payroll->year
            );

            $salaryBenefit = SalaryBenefit::where('employee_id', $payroll->employee_id)
                ->where('month', $payroll->month)
                ->where('year', $payroll->year)
                ->get();

            foreach ($salaryBenefit as $sb) {
                $sb->delete();
            }

            // Audit log
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->user()->id;
            $audit->event = 'Deleted Payslip and related benefits for ' . $payroll->employee->name . " ({$payroll->month}/{$payroll->year})";
            $audit->save();

            // Delete payroll
            $payroll->delete();

            DB::commit();
            return redirect()->back()->with('success', _lang('Deleted Successfully'));
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }


    public function export_payslips()
    {
        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Exported Payslips for ' . date('F', mktime(0, 0, 0, session('month'), 10)) . ' ' . session('year');
        $audit->save();

        return Excel::download(new PayslipsExport(), 'Payroll ' . date('F', mktime(0, 0, 0, session('month'), 10)) . ' ' . session('year') . '.xlsx');
    }

    public function bulk_approve(Request $request)
    {
        Gate::authorize('payslips.approve');
        $currentUserId = auth()->id();
        
        // Check if current user is a configured approver
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        $hasConfiguredApprovers = is_array($configuredUserIds) && count($configuredUserIds) > 0;
        
        if (!$hasConfiguredApprovers) {
            return back()->with('error', _lang('No approvers are configured. Please configure approvers in business settings first.'));
        }
        
        if (!in_array($currentUserId, $configuredUserIds)) {
            return back()->with('error', _lang('You are not assigned as an approver for payrolls'));
        }

        $payrolls = Payroll::with('approvals')
            ->where('business_id', $request->activeBusiness->id)
            ->where('status', 0)
            ->whereIn('id', $request->ids)
            ->get();

        if ($payrolls->count() == 0) {
            return back()->with('error', _lang('No draft payslips found to approve'));
        }

        if ($this->payrollRequiresVerification() && $payrolls->contains(
            fn (Payroll $payroll) => (int) $payroll->checker_status !== 1
        )) {
            return back()->with('error', _lang('Please verify the selected payrolls before approval'));
        }

        $approvedCount = 0;
        foreach ($payrolls as $payroll) {
            // Ensure approval records exist (for payrolls created before this feature)
            if ($payroll->approvals->isEmpty()) {
                $this->createPayrollApprovalRecords($payroll);
                $payroll->load('approvals');
            }
            
            // Find this user's approval record
            $approval = $payroll->approvals()
                ->where('action_user', $currentUserId)
                ->first();
            
            if ($approval) {
                $approval->update([
                    'status' => 1, // Approved
                    'comment' => 'Bulk approved',
                    'action_date' => now(),
                ]);
                
                // Check and update payroll status
                $this->checkAndUpdatePayrollStatus($payroll);
                $approvedCount++;
            }
        }

        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        Overrider::load("BusinessSettings");

        $approvedPayrolls = Payroll::where('status', 1)->where('month', session('month'))->where('year', session('year'))->get();

        //Send Email
        $email   = $request->activeBusiness->email;
        $message = 'Dear ' . $request->activeBusiness->name . ',<br><br>';
        $message .= 'We are pleased to inform you that the payroll for the period ' . date('F', mktime(0, 0, 0, session('month'), 10)) . ' ' . session('year') . ' has been successfully approved.<br><br>
        Details:<br>
        Approval Date:' . now()->format(get_date_format()) . '<br>
        Total Amount:' . currency_symbol($request->activeBusiness->currency) . $approvedPayrolls->sum('net_salary') . '<br>
        Number of Employees Paid:' . count($approvedPayrolls) . '<br><br>';

        $mail          = new \stdClass();
        $mail->subject = "Payroll Approved";
        $mail->body    = $message;

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Bulk approved ' . $approvedCount . ' payslips';
        $audit->save();

        try {
            Mail::to($email)->send(new GeneralMail($mail));
            return back()->with('success', _lang('Your approval has been recorded for ' . $approvedCount . ' payslips'));
        } catch (\Exception $e) {
            return back()->with('success', _lang('Your approval has been recorded for ' . $approvedCount . ' payslips'));
        }
    }

    public function bulk_reject(Request $request)
    {
        Gate::authorize('payslips.reject');
        $currentUserId = auth()->id();
        
        // Check if current user is a configured approver
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        $hasConfiguredApprovers = is_array($configuredUserIds) && count($configuredUserIds) > 0;
        
        if (!$hasConfiguredApprovers) {
            return back()->with('error', _lang('No approvers are configured. Please configure approvers in business settings first.'));
        }
        
        if (!in_array($currentUserId, $configuredUserIds)) {
            return back()->with('error', _lang('You are not assigned as an approver for payrolls'));
        }

        $payrolls = Payroll::with('approvals')
            ->whereIn('id', $request->ids)
            ->where('status', 0) // Only draft payrolls can be rejected
            ->get();

        if ($payrolls->count() == 0) {
            return back()->with('error', _lang('No draft payslips found to reject'));
        }

        $rejectedCount = 0;
        foreach ($payrolls as $payroll) {
            // Ensure approval records exist (for payrolls created before this feature)
            if ($payroll->approvals->isEmpty()) {
                $this->createPayrollApprovalRecords($payroll);
                $payroll->load('approvals');
            }
            
            // Find this user's approval record
            $approval = $payroll->approvals()
                ->where('action_user', $currentUserId)
                ->first();
            
            if ($approval) {
                $approval->update([
                    'status' => 2, // Rejected
                    'comment' => 'Bulk rejected',
                    'action_date' => now(),
                ]);
                
                // Check and update payroll status
                $this->checkAndUpdatePayrollStatus($payroll);
                $rejectedCount++;
            }
        }

        @ini_set('max_execution_time', 0);
        @set_time_limit(0);

        Overrider::load("BusinessSettings");

        $payroll = Payroll::where('status', 0)->where('month', session('month'))->where('year', session('year'))->get();

        //Send Email
        $email   = $request->activeBusiness->email;
        $message = 'Dear ' . $request->activeBusiness->name . ',<br><br>';
        $message .= 'We are sorry to inform you that the payroll for the period ' . date('F', mktime(0, 0, 0, session('month'), 10)) . ' ' . session('year') . ' has been rejected.<br><br>
        Details:<br>
        Reject Date:' . now()->format(get_date_format()) . '<br>
        Total Amount:' . currency_symbol($request->activeBusiness->currency) . $payroll->sum('net_salary') . '<br>
        Number of Employees Paid:' . count($payroll) . '<br><br>';

        $mail          = new \stdClass();
        $mail->subject = "Payroll Rejected";
        $mail->body    = $message;

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Bulk rejected ' . $rejectedCount . ' payslips';
        $audit->save();

        try {
            Mail::to($email)->send(new GeneralMail($mail));
            return back()->with('success', _lang('Your rejection has been recorded for ' . $rejectedCount . ' payslips'));
        } catch (\Exception $e) {
            return back()->with('success', _lang('Your rejection has been recorded for ' . $rejectedCount . ' payslips'));
        }
    }

    /**
     * Verify selected draft payrolls before approval.
     */
    public function bulk_verify(Request $request)
    {
        Gate::authorize('payslips.verify');

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $currentUserId = auth()->id();
        $checkerUsersJson = get_business_option('payroll_checker_users', '[]');
        $configuredUserIds = json_decode($checkerUsersJson, true);
        $hasConfiguredCheckers = is_array($configuredUserIds) && count($configuredUserIds) > 0;

        if (!$hasConfiguredCheckers) {
            return back()->with('error', _lang('No payroll verifiers are configured. Please configure them in business settings first.'));
        }

        if (!in_array($currentUserId, $configuredUserIds)) {
            return back()->with('error', _lang('You are not assigned as a verifier for payrolls'));
        }

        $payrolls = Payroll::with('checkers', 'employee')
            ->where('business_id', $request->activeBusiness->id)
            ->where('status', 0)
            ->whereIn('id', $validated['ids'])
            ->get();

        if ($payrolls->isEmpty()) {
            return back()->with('error', _lang('No draft payslips found to verify'));
        }

        $verifiedCount = 0;

        foreach ($payrolls as $payroll) {
            if ($payroll->checkers->isEmpty()) {
                $this->createPayrollCheckerRecords($payroll);
                $payroll->load('checkers');
            }

            $checker = $payroll->checkers()
                ->where('action_user', $currentUserId)
                ->first();

            if (!$checker) {
                continue;
            }

            $checker->update([
                'status' => 1,
                'comment' => 'Bulk verified',
                'action_date' => now(),
            ]);

            $this->checkAndUpdatePayrollCheckerStatus($payroll);

            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = $currentUserId;
            $audit->event = 'Bulk Verified Payroll for ' . $payroll->employee->name . ' (' . $payroll->month . '/' . $payroll->year . ')';
            $audit->save();

            $verifiedCount++;
        }

        if ($verifiedCount === 0) {
            return back()->with('error', _lang('No payslips were verified'));
        }

        return back()->with('success', _lang('Verification recorded for ' . $verifiedCount . ' payslips'));
    }

    /**
     * Share selected payrolls with a configured payroll approver by email.
     */
    public function bulk_email(Request $request)
    {
        Gate::authorize('payslips.send_email');

        $approvalUserIds = json_decode(
            get_business_option('payroll_approval_users', '[]'),
            true
        );
        $approvalUserIds = is_array($approvalUserIds) ? $approvalUserIds : [];

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:payslips,id'],
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
        ]);

        if (!in_array((int) $validated['recipient_id'], array_map('intval', $approvalUserIds), true)) {
            return back()->withErrors([
                'recipient_id' => _lang('The recipient must be a configured payroll approver'),
            ]);
        }

        $requestedIds = collect($validated['ids'])->map(fn ($id) => (int) $id)->unique();
        $payrolls = Payroll::with(['employee', 'business'])
            ->where('business_id', $request->activeBusiness->id)
            ->whereIn('id', $requestedIds)
            ->get();

        if ($payrolls->count() !== $requestedIds->count()) {
            return back()->with('error', _lang('One or more selected payslips are unavailable for this business'));
        }

        $recipient = User::find($validated['recipient_id']);
        if (!$recipient || empty($recipient->email)) {
            return back()->withErrors([
                'recipient_id' => _lang('The selected approver does not have an email address'),
            ]);
        }

        $customMessage = [
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'origin' => rtrim($request->getSchemeAndHttpHost(), '/'),
        ];

        try {
            Notification::send(
                $recipient,
                new SendPayrollApprovalRequest($payrolls, $recipient, $customMessage)
            );
        } catch (\Exception $e) {
            $errorMessage = $e->getMessage() ?: 'Failed to send email. Please check mail configuration and try again.';

            return back()->with('error', $errorMessage);
        }

        foreach ($payrolls as $payroll) {
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->id();
            $audit->event = 'Sent Payroll Approval Request for Payslip ' . $payroll->id
                . ' (' . $payroll->employee->name . ', ' . $payroll->month . '/' . $payroll->year . ')'
                . ' to ' . $recipient->email;
            $audit->save();
        }

        return back()->with('success', _lang('Email has been sent'));
    }

    /**
     * Approve a payroll (single user approval)
     */
    public function approve(Request $request, $id)
    {
        Gate::authorize('payslips.approve');
        $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $payroll = Payroll::with('approvals')->find($id);

        if (!$payroll) {
            return back()->with('error', _lang('Payroll not found'));
        }

        // Only allow approval actions on draft payrolls (status = 0)
        if ($payroll->status != 0) {
            return back()->with('error', _lang('Only draft payrolls can be approved'));
        }

        if ($this->payrollRequiresVerification() && (int) $payroll->checker_status !== 1) {
            return back()->with('error', _lang('Please verify this payroll before approval'));
        }

        $currentUserId = auth()->id();

        // Check if there are any configured approval users for this business
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        $hasConfiguredApprovers = is_array($configuredUserIds) && count($configuredUserIds) > 0;

        // If no approvers configured, tell user to configure them first
        if (!$hasConfiguredApprovers) {
            return back()->with('error', _lang('No approvers are configured. Please configure approvers in business settings first.'));
        }

        // Check if current user is in the configured approvers list
        if (!in_array($currentUserId, $configuredUserIds)) {
            return back()->with('error', _lang('You are not assigned as an approver for this payroll'));
        }

        // Find the approval record by action_user (who is assigned as approver)
        $approval = $payroll->approvals()
            ->where('action_user', $currentUserId)
            ->first();

        if (!$approval) {
            return back()->with('error', _lang('You are not assigned as an approver for this payroll'));
        }

        // Update the approval record
        $approval->update([
            'status' => 1, // Approved
            'comment' => $request->input('comment'),
            'action_date' => now(),
        ]);

        // Check if payroll should be marked as approved based on required approvals
        $this->checkAndUpdatePayrollStatus($payroll);

        // Audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = $currentUserId;
        $audit->event = 'Approved Payroll for ' . $payroll->employee->name . ' (' . $payroll->month . '/' . $payroll->year . ')';
        $audit->save();

        return back()->with('success', _lang('Payroll approved successfully'));
    }

    /**
     * Reject a payroll (single user approval)
     */
    public function reject(Request $request, $id)
    {
        Gate::authorize('payslips.reject');
        $request->validate([
            'comment' => ['required', 'string', 'max:1000'],
        ], [
            'comment.required' => _lang('Comment is required when rejecting'),
        ]);

        $payroll = Payroll::with('approvals')->find($id);

        if (!$payroll) {
            return back()->with('error', _lang('Payroll not found'));
        }

        // Only allow rejection on draft payrolls (status = 0)
        if ($payroll->status != 0) {
            return back()->with('error', _lang('Only draft payrolls can be rejected'));
        }

        $currentUserId = auth()->id();

        // Check if there are any configured approval users for this business
        $approvalUsersJson = get_business_option('payroll_approval_users', '[]');
        $configuredUserIds = json_decode($approvalUsersJson, true);
        $hasConfiguredApprovers = is_array($configuredUserIds) && count($configuredUserIds) > 0;

        // If no approvers configured, tell user to configure them first
        if (!$hasConfiguredApprovers) {
            return back()->with('error', _lang('No approvers are configured. Please configure approvers in business settings first.'));
        }

        // Check if current user is in the configured approvers list
        if (!in_array($currentUserId, $configuredUserIds)) {
            return back()->with('error', _lang('You are not assigned as an approver for this payroll'));
        }

        // Find the approval record by action_user (who is assigned as approver)
        $approval = $payroll->approvals()
            ->where('action_user', $currentUserId)
            ->first();

        if (!$approval) {
            return back()->with('error', _lang('You are not assigned as an approver for this payroll'));
        }

        // Update the approval record
        $approval->update([
            'status' => 2, // Rejected
            'comment' => $request->input('comment'),
            'action_date' => now(),
        ]);

        // Check if payroll status should be updated
        $this->checkAndUpdatePayrollStatus($payroll);

        // Audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = $currentUserId;
        $audit->event = 'Rejected Payroll for ' . $payroll->employee->name . ' (' . $payroll->month . '/' . $payroll->year . ')';
        $audit->save();

        return back()->with('success', _lang('Payroll rejection recorded'));
    }

    /**
     * Check and update payroll status based on all approval records
     * - Approved (status=1): Required count of approvers reached
     * - Draft (status=0): Not enough approvals yet or rejected
     */
    private function checkAndUpdatePayrollStatus(Payroll $payroll): void
    {
        if ($this->payrollRequiresVerification() && (int) $payroll->checker_status !== 1) {
            return;
        }

        // Reload approvals to get the most current state
        $payroll->load('approvals');
        $approvals = $payroll->approvals;
        
        // If no approvals configured, nothing to check
        if ($approvals->isEmpty()) {
            return;
        }

        // Get the required approval count from settings for the current business
        // Default to 1 if not set (any single approver can approve)
        $requiredApprovalCount = (int) get_business_option('payroll_approval_required_count', 1);

        $totalApprovers = $approvals->count();
        $approvedCount = $approvals->where('status', 1)->count();
        $rejectedCount = $approvals->where('status', 2)->count();
        
        // Ensure required count doesn't exceed total approvers
        $requiredApprovalCount = min($requiredApprovalCount, $totalApprovers);
        
        // Store previous status to detect changes
        $previousStatus = $payroll->status;

        // If ALL assigned users have rejected (unanimous rejection), keep as draft
        if ($rejectedCount === $totalApprovers) {
            // Stay in draft status
            return;
        }

        // If we have enough approvals AND not everyone rejected
        if ($approvedCount >= $requiredApprovalCount && $rejectedCount < $totalApprovers) {
            // Only update if not already approved (status 1 or higher)
            if ($previousStatus == 0) {
                $payroll->update([
                    'status' => 1, // Approved
                ]);
            }
            return;
        }

        // Default: Not enough approvals yet - stay in draft
    }

    /**
     * Determine whether the current business has an active payroll verification workflow.
     */
    private function payrollRequiresVerification(): bool
    {
        $checkerUsers = json_decode(
            get_business_option('payroll_checker_users', '[]'),
            true
        );

        return is_array($checkerUsers) && count($checkerUsers) > 0;
    }

    /**
     * Update payroll verification state once the configured checker threshold is met.
     */
    private function checkAndUpdatePayrollCheckerStatus(Payroll $payroll): void
    {
        $payroll->load('checkers');
        $checkers = $payroll->checkers;

        if ($checkers->isEmpty()) {
            return;
        }

        $requiredCheckerCount = (int) get_business_option('payroll_checker_required_count', 1);
        $requiredCheckerCount = min($requiredCheckerCount, $checkers->count());
        $verifiedCount = $checkers->where('status', 1)->count();

        if ($verifiedCount >= $requiredCheckerCount) {
            if ((int) $payroll->checker_status !== 1) {
                $payroll->update([
                    'checker_status' => 1,
                    'checked_by' => auth()->id(),
                ]);
            }

            return;
        }

        if ((int) $payroll->checker_status === 1) {
            $payroll->update([
                'checker_status' => 0,
                'checked_by' => null,
            ]);
        }
    }

    public function bulk_delete(Request $request)
    {
        if ($request->ids == null) {
            return redirect()->back()->with('error', _lang('Please Select Payslip'));
        }

        $payslips = Payroll::whereIn('id', $request->ids)->get();

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Deleted Payslip for ' . count($payslips) . ' employees';
        $audit->save();

        foreach ($payslips as $payslip) {
            // delete transactions
            $transactions = Transaction::where('ref_id', $payslip->employee_id)
            ->where(function($query) {
                $query->where('ref_type', 'payslip')
                    ->orWhere('ref_type', 'payslip advance')
                    ->orWhere('ref_type', 'payslip deduction')
                    ->orWhere('ref_type', 'payslip loan');
            })
            ->where(function($query) use ($payslip) {
                $query->where('description', 'like', '%' . $payslip->month . '/' . $payslip->year . '%')
                    ->orWhere('description', 'like', '%' . $payslip->month . ' ' . $payslip->year . '%');
            })
            ->get();
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }

            app(EmployeeLoanService::class)->reversePayrollDeductions(
                (int) $payslip->employee_id,
                (int) $payslip->month,
                (int) $payslip->year
            );

            $salaryBenefit = SalaryBenefit::where('employee_id', $payslip->employee_id)
                ->where('month', $payslip->month)
                ->where('year', $payslip->year)
                ->get();

            foreach ($salaryBenefit as $sb) {
                $sb->delete();
            }

            $payslip->delete();
        }

        return redirect()->back()->with('success', _lang('Deleted Successfully'));
    }

    /**
     * Display a listing of trashed payrolls.
     *
     * @return \Illuminate\Http\Response
     */
    public function trash(Request $request)
    {
        $month = $request->month ?? date('m');
        $year = $request->year ?? date('Y');
        $search = $request->search;
        $per_page = $request->per_page ?? 50;

        // Store month and year in session
        session(['month' => $month, 'year' => $year]);

        $query = Payroll::onlyTrashed()
            ->where('payslips.business_id', $request->activeBusiness->id)
            ->where('month', $month)
            ->where('year', $year)
            ->with('staff');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('employee_id', 'like', "%$search%")
                    ->orWhereHas('employee', function ($q) use ($search) {
                        $q->where('name', 'like', "%$search%");
                    })
                    ->orWhere('current_salary', 'like', "%$search%");
            });
        }

        // Handle sorting
        $sorting = $request->get('sorting', []);
        $sortColumn = $sorting['column'] ?? 'id';
        $sortDirection = $sorting['direction'] ?? 'desc';

        // Handle relationship sorting
        if (str_contains($sortColumn, '.')) {
            $parts = explode('.', $sortColumn);
            $column = $parts[1];
            $query->join('employees', 'payslips.employee_id', '=', 'employees.id')
                ->where('employees.business_id', $request->activeBusiness->id)
                ->orderBy('employees.' . $column, $sortDirection)
                ->select('payslips.*');
        } else {
            $query->orderBy('payslips.' . $sortColumn, $sortDirection);
        }

        $payrolls = $query->paginate($per_page);

        // Calculate totals
        $totals = [
            'total_payrolls' => $payrolls->total(),
            'total_salary' => $payrolls->sum('current_salary'),
            'total_net_salary' => $payrolls->sum('net_salary'),
            'total_tax' => $payrolls->sum('tax_amount'),
            'total_allowance' => $payrolls->sum('total_allowance'),
            'total_deduction' => $payrolls->sum('total_deduction'),
        ];

        $years = range(date('Y') - 5, date('Y') + 1);
        $months = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December'
        ];

        return Inertia::render('Backend/User/Payroll/Trash', [
            'payrolls' => $payrolls->items(),
            'meta' => [
                'current_page' => $payrolls->currentPage(),
                'per_page' => $payrolls->perPage(),
                'last_page' => $payrolls->lastPage(),
                'total' => $payrolls->total(),
            ],
            'filters' => [
                'search' => $search,
                'month' => $month,
                'year' => $year,
                'sorting' => $sorting,
            ],
            'totals' => $totals,
            'years' => $years,
            'months' => $months,
            'year' => $year,
            'month' => $month,
        ]);
    }

    /**
     * Restore a soft deleted payroll.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function restore($id)
    {
        $payroll = Payroll::onlyTrashed()->find($id);

        if (!$payroll) {
            return redirect()->back()->with('error', _lang('Payslip not found'));
        }

        DB::beginTransaction();
        try {
            // Restore related transactions
            Transaction::onlyTrashed()
                ->where('ref_id', $payroll->employee_id)
                ->whereIn('ref_type', ['payslip', 'payslip_deduction'])
                ->where('description', 'like', '%' . $payroll->month . '/' . $payroll->year . '%')
                ->restore();

            $salaryBenefit = SalaryBenefit::onlyTrashed()
                ->where('employee_id', $payroll->employee_id)
                ->where('month', $payroll->month)
                ->where('year', $payroll->year)
                ->first();

            if (!empty($salaryBenefit)) {
                foreach ($salaryBenefit as $sb) {
                    $sb->restore();
                }
                $salaryBenefit->restore();
            }

            // Audit log
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->user()->id;
            $audit->event = 'Restored Payslip and related benefits for ' . $payroll->employee->name . " ({$payroll->month}/{$payroll->year})";
            $audit->save();

            // Restore payroll
            $payroll->restore();

            DB::commit();
            return redirect()->back()->with('success', _lang('Restored Successfully'));
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Bulk restore soft deleted payrolls.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function bulk_restore(Request $request)
    {
        if ($request->ids == null) {
            return redirect()->back()->with('error', _lang('Please Select Payslip'));
        }

        $payslips = Payroll::onlyTrashed()->whereIn('id', $request->ids)->get();

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Restored Payslip for ' . count($payslips) . ' employees';
        $audit->save();

        foreach ($payslips as $payslip) {
            // restore transactions
            $transactions = Transaction::onlyTrashed()
                ->where('ref_id', $payslip->employee_id)
                ->where('ref_type', 'payslip')
                ->where('description', 'like', '%' . $payslip->month . '/' . $payslip->year . '%')
                ->get();
            foreach ($transactions as $transaction) {
                $transaction->restore();
            }
            $payslip->restore();
        }

        return redirect()->back()->with('success', _lang('Restored Successfully'));
    }

    /**
     * Permanently delete a soft deleted payroll.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function permanent_destroy($id)
    {
        $payroll = Payroll::onlyTrashed()->find($id);

        if (!$payroll) {
            return redirect()->back()->with('error', _lang('Payslip not found'));
        }

        DB::beginTransaction();
        try {
            // Permanently delete related transactions
            Transaction::onlyTrashed()
                ->where('ref_id', $payroll->employee_id)
                ->where(function($query) {
                    $query->where('ref_type', 'payslip')
                        ->orWhere('ref_type', 'payslip advance')
                        ->orWhere('ref_type', 'payslip deduction');
                })
                ->where(function($query) use ($payroll) {
                    $query->where('description', 'like', '%' . $payroll->month . '/' . $payroll->year . '%')
                        ->orWhere('description', 'like', '%' . $payroll->month . ' ' . $payroll->year . '%');
                })
                ->forceDelete();

            // Permanently delete the employee benefit for this employee/month/year and its salary benefits
            $salaryBenefit = SalaryBenefit::onlyTrashed()
                ->where('employee_id', $payroll->employee_id)
                ->where('month', $payroll->month)
                ->where('year', $payroll->year)
                ->get();

            foreach ($salaryBenefit as $sb) {
                $sb->forceDelete();
            }

            // Audit log
            $audit = new AuditLog();
            $audit->date_changed = now()->format('Y-m-d H:i:s');
            $audit->changed_by = auth()->user()->id;
            $audit->event = 'Permanently Deleted Payslip and related benefits for ' . $payroll->employee->name . " ({$payroll->month}/{$payroll->year})";
            $audit->save();

            // Permanently delete payroll
            $payroll->forceDelete();

            DB::commit();
            return redirect()->back()->with('success', _lang('Permanently Deleted Successfully'));
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Bulk permanently delete soft deleted payrolls.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function bulk_permanent_destroy(Request $request)
    {
        if ($request->ids == null) {
            return redirect()->back()->with('error', _lang('Please Select Payslip'));
        }

        $payslips = Payroll::onlyTrashed()->whereIn('id', $request->ids)->get();

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Permanently Deleted Payslip for ' . count($payslips) . ' employees';
        $audit->save();

        foreach ($payslips as $payslip) {
            // permanently delete transactions
            $transactions = Transaction::onlyTrashed()
                ->where('ref_id', $payslip->employee_id)
                ->where(function($query) {
                    $query->where('ref_type', 'payslip')
                        ->orWhere('ref_type', 'payslip advance')
                        ->orWhere('ref_type', 'payslip deduction');
                })
                ->where(function($query) use ($payslip) {
                    $query->where('description', 'like', '%' . $payslip->month . '/' . $payslip->year . '%')
                        ->orWhere('description', 'like', '%' . $payslip->month . ' ' . $payslip->year . '%');
                })
                ->get();
            foreach ($transactions as $transaction) {
                $transaction->forceDelete();
            }

            $salaryBenefit = SalaryBenefit::onlyTrashed()
                ->where('employee_id', $payslip->employee_id)
                ->where('month', $payslip->month)
                ->where('year', $payslip->year)
                ->get();

            foreach ($salaryBenefit as $sb) {
                $sb->forceDelete();
            }

            $payslip->forceDelete();
        }

        return redirect()->back()->with('success', _lang('Permanently Deleted Successfully'));
    }
}
