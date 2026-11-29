<?php

namespace App\Http\Controllers;

use App\Cronjobs\DefferedInvoiceTask;
use App\Exports\DefferedRecognitionExport;
use App\Imports\DefferedInvoiceImport;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\DefferedAddition;
use App\Models\DefferedDeduction;
use App\Models\DefferedEarning;
use App\Models\DefferedPayment;
use App\Models\EmailTemplate;
use App\Models\InsuranceBenefit;
use App\Models\InsuranceFamilySize;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceItemTax;
use App\Models\Product;
use App\Models\Tax;
use App\Models\Transaction;
use App\Notifications\SendDefferedInvoice;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use function Spatie\LaravelPdf\Support\pdf;

class DefferedInvoiceController extends Controller
{

    public function __construct()
    {
        $this->middleware(function ($request, $next) {

            if (package()->deffered_invoice != 1) {
                if (!$request->ajax()) {
                    return back()->with('error', _lang('Sorry, This module is not available in your current package !'));
                } else {
                    return response()->json(['result' => 'error', 'message' => _lang('Sorry, This module is not available in your current package !')]);
                }
            }

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $per_page = $request->get('per_page', 50);
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', ['column' => 'id', 'direction' => 'desc']);
        $customer_id = $request->get('customer_id', '');
        $dateRange = $request->get('date_range', null);
        $status = $request->get('status', '');

        $query = Invoice::where('is_deffered', 1)->with('customer');

        // Apply search if provided
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('customer', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%");
                })
                    ->orWhere('invoice_number', 'like', "%{$search}%")
                    ->orWhere('grand_total', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        // Apply customer filter
        if (!empty($customer_id)) {
            $query->where('customer_id', $customer_id);
        }

        // Apply date range filter
        if (!empty($dateRange)) {
            $query->whereDate('invoice_date', '>=', Carbon::parse($dateRange[0]))
                ->whereDate('invoice_date', '<=', Carbon::parse($dateRange[1]));
        }

        // Apply status filter
        if ($status) {
            $query->where('status', $status);
        }

        // Calculate summary from all records
        $summary = $this->calculateSummary($query->clone());

        // Get paginated results
        $invoices = $query->orderBy($sorting['column'], $sorting['direction'])
            ->paginate($per_page);

        // Get all customers for the filter dropdown
        $customers = Customer::all();

        return Inertia::render('Backend/User/Invoice/deffered/List', [
            'invoices' => $invoices->items(),
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'from' => $invoices->firstItem(),
                'to' => $invoices->lastItem(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
            ],
            'filters' => request()->only(['search', 'per_page', 'customer_id', 'date_range', 'status']),
            'customers' => Customer::select('id', 'name')->orderBy('id')->get(),
            'summary' => $summary,
            'trashed_invoices' => Invoice::onlyTrashed()->where('is_deffered', 1)->count(),
        ]);
    }

    public function recognition(Request $request)
    {
        $per_page = $request->get('per_page', 50);
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', ['column' => 'id', 'direction' => 'desc']);
        $customer_id = $request->get('customer_id', '');
        $recognitionStatus = $request->get('recognition_status', '');
        $today = Carbon::today()->toDateString();

        $allowedSortColumns = [
            'id',
            'invoice_number',
            'deffered_start',
            'deffered_end',
            'grand_total',
        ];
        $sortColumn = in_array($sorting['column'] ?? '', $allowedSortColumns, true)
            ? $sorting['column']
            : 'id';
        $sortDirection = ($sorting['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query = Invoice::query()
            ->where('is_deffered', 1)
            ->with([
                'customer:id,name',
                'deffered_earnings' => function ($q) {
                    $q->whereNull('deleted_at')->orderBy('start_date')->orderBy('id');
                },
            ])
            ->withSum(['deffered_earnings as earnings_total' => function ($q) {
                $q->whereNull('deleted_at');
            }], 'transaction_amount')
            ->withSum(['deffered_earnings as earned_total' => function ($q) {
                $q->whereNull('deleted_at')->where('status', 1);
            }], 'transaction_amount')
            ->withSum(['deffered_earnings as unearned_total' => function ($q) {
                $q->whereNull('deleted_at')->where('status', 0);
            }], 'transaction_amount')
            ->withCount([
                'deffered_earnings as earnings_count' => function ($q) {
                    $q->whereNull('deleted_at');
                },
                'deffered_earnings as earned_count' => function ($q) {
                    $q->whereNull('deleted_at')->where('status', 1);
                },
                'deffered_earnings as unearned_count' => function ($q) {
                    $q->whereNull('deleted_at')->where('status', 0);
                },
                'deffered_earnings as due_pending_count' => function ($q) use ($today) {
                    $q->whereNull('deleted_at')
                        ->where('status', 0)
                        ->whereDate('end_date', '<=', $today);
                },
            ]);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('customer', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%");
                })
                    ->orWhere('invoice_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        if (!empty($customer_id)) {
            $query->where('customer_id', $customer_id);
        }

        if ($recognitionStatus === 'overdue') {
            $query->whereHas('deffered_earnings', function ($q) use ($today) {
                $q->where('status', 0)->whereDate('end_date', '<=', $today);
            });
        } elseif ($recognitionStatus === 'unearned') {
            $query->whereDoesntHave('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'partial') {
            $query->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'full') {
            $query->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereDoesntHave('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'no_schedule') {
            $query->whereDoesntHave('deffered_earnings');
        }

        $summaryQuery = Invoice::query()->where('is_deffered', 1);
        if (!empty($customer_id)) {
            $summaryQuery->where('customer_id', $customer_id);
        }

        $invoiceIdsForSummary = (clone $summaryQuery)->pluck('id');

        $earningsAgg = DefferedEarning::query()
            ->whereIn('invoice_id', $invoiceIdsForSummary)
            ->selectRaw('
                COALESCE(SUM(transaction_amount), 0) as total,
                COALESCE(SUM(CASE WHEN status = 1 THEN transaction_amount ELSE 0 END), 0) as earned,
                COALESCE(SUM(CASE WHEN status = 0 THEN transaction_amount ELSE 0 END), 0) as unearned,
                SUM(CASE WHEN status = 0 AND DATE(end_date) <= ? THEN 1 ELSE 0 END) as due_pending
            ', [$today])
            ->first();

        $summary = [
            'total_invoices' => $invoiceIdsForSummary->count(),
            'total' => (float) ($earningsAgg->total ?? 0),
            'earned' => (float) ($earningsAgg->earned ?? 0),
            'unearned' => (float) ($earningsAgg->unearned ?? 0),
            'due_pending' => (int) ($earningsAgg->due_pending ?? 0),
            'currency' => get_business_option('currency'),
        ];

        $invoices = $query->orderBy($sortColumn, $sortDirection)
            ->paginate($per_page)
            ->through(function (Invoice $invoice) use ($today) {
                $earningsTotal = (float) ($invoice->earnings_total ?? 0);
                $earnedTotal = (float) ($invoice->earned_total ?? 0);
                $unearnedTotal = (float) ($invoice->unearned_total ?? 0);
                $duePendingCount = (int) ($invoice->due_pending_count ?? 0);
                $earnedCount = (int) ($invoice->earned_count ?? 0);
                $unearnedCount = (int) ($invoice->unearned_count ?? 0);
                $earningsCount = (int) ($invoice->earnings_count ?? 0);

                if ($earningsCount === 0) {
                    $recognitionStatusLabel = 'no_schedule';
                } elseif ($unearnedCount === 0) {
                    $recognitionStatusLabel = 'full';
                } elseif ($earnedCount === 0) {
                    $recognitionStatusLabel = 'unearned';
                } else {
                    $recognitionStatusLabel = 'partial';
                }

                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'title' => $invoice->title,
                    'customer' => $invoice->customer ? [
                        'id' => $invoice->customer->id,
                        'name' => $invoice->customer->name,
                    ] : null,
                    'period_start' => $invoice->getRawOriginal('deffered_start'),
                    'period_end' => $invoice->getRawOriginal('deffered_end'),
                    'period_start_formatted' => $invoice->deffered_start,
                    'period_end_formatted' => $invoice->deffered_end,
                    'currency' => $invoice->currency,
                    'payment_status' => (int) $invoice->status,
                    'total' => $earningsTotal,
                    'earned' => $earnedTotal,
                    'unearned' => $unearnedTotal,
                    'recognition_status' => $recognitionStatusLabel,
                    'due_pending_count' => $duePendingCount,
                    'earnings_count' => $earningsCount,
                    'earnings' => $invoice->deffered_earnings->map(function (DefferedEarning $earning) use ($today) {
                        $endDate = $earning->getRawOriginal('end_date');
                        $status = (int) $earning->status;
                        $isDue = $status === 0 && $endDate && $endDate <= $today;

                        return [
                            'id' => $earning->id,
                            'start_date' => $earning->getRawOriginal('start_date'),
                            'end_date' => $endDate,
                            'start_date_formatted' => $earning->start_date,
                            'end_date_formatted' => $earning->end_date,
                            'number_of_days' => (int) ($earning->getRawOriginal('number_of_days') ?? $earning->getRawOriginal('days') ?? 0),
                            'transaction_amount' => (float) $earning->getRawOriginal('transaction_amount'),
                            'currency' => $earning->currency,
                            'status' => $status,
                            'is_due' => $isDue,
                        ];
                    })->values(),
                ];
            });

        return Inertia::render('Backend/User/Invoice/deffered/Recognition', [
            'invoices' => $invoices->items(),
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'from' => $invoices->firstItem(),
                'to' => $invoices->lastItem(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
            ],
            'filters' => [
                'search' => $search,
                'per_page' => $per_page,
                'customer_id' => $customer_id,
                'recognition_status' => $recognitionStatus,
                'sorting' => [
                    'column' => $sortColumn,
                    'direction' => $sortDirection,
                ],
            ],
            'customers' => Customer::select('id', 'name')->orderBy('name')->get(),
            'summary' => $summary,
            'today' => $today,
        ]);
    }

    public function exportRecognition(Request $request)
    {
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', ['column' => 'id', 'direction' => 'desc']);
        $customer_id = $request->get('customer_id', '');
        $recognitionStatus = $request->get('recognition_status', '');
        $today = Carbon::today()->toDateString();

        $allowedSortColumns = [
            'id',
            'invoice_number',
            'deffered_start',
            'deffered_end',
            'grand_total',
        ];
        $sortColumn = in_array($sorting['column'] ?? '', $allowedSortColumns, true)
            ? $sorting['column']
            : 'id';
        $sortDirection = ($sorting['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query = Invoice::query()
            ->where('is_deffered', 1)
            ->with([
                'customer:id,name',
                'deffered_earnings' => function ($q) {
                    $q->whereNull('deleted_at')->orderBy('start_date')->orderBy('id');
                },
            ])
            ->withSum(['deffered_earnings as earnings_total' => function ($q) {
                $q->whereNull('deleted_at');
            }], 'transaction_amount')
            ->withSum(['deffered_earnings as earned_total' => function ($q) {
                $q->whereNull('deleted_at')->where('status', 1);
            }], 'transaction_amount')
            ->withSum(['deffered_earnings as unearned_total' => function ($q) {
                $q->whereNull('deleted_at')->where('status', 0);
            }], 'transaction_amount')
            ->withCount([
                'deffered_earnings as earnings_count' => function ($q) {
                    $q->whereNull('deleted_at');
                },
                'deffered_earnings as earned_count' => function ($q) {
                    $q->whereNull('deleted_at')->where('status', 1);
                },
                'deffered_earnings as unearned_count' => function ($q) {
                    $q->whereNull('deleted_at')->where('status', 0);
                },
                'deffered_earnings as due_pending_count' => function ($q) use ($today) {
                    $q->whereNull('deleted_at')
                        ->where('status', 0)
                        ->whereDate('end_date', '<=', $today);
                },
            ]);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('customer', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%");
                })
                    ->orWhere('invoice_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        if (!empty($customer_id)) {
            $query->where('customer_id', $customer_id);
        }

        if ($recognitionStatus === 'overdue') {
            $query->whereHas('deffered_earnings', function ($q) use ($today) {
                $q->where('status', 0)->whereDate('end_date', '<=', $today);
            });
        } elseif ($recognitionStatus === 'unearned') {
            $query->whereDoesntHave('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'partial') {
            $query->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'full') {
            $query->whereHas('deffered_earnings', function ($q) {
                $q->where('status', 1);
            })->whereDoesntHave('deffered_earnings', function ($q) {
                $q->where('status', 0);
            });
        } elseif ($recognitionStatus === 'no_schedule') {
            $query->whereDoesntHave('deffered_earnings');
        }

        $statusLabels = [
            'full' => 'Fully earned',
            'partial' => 'Partial',
            'unearned' => 'Unearned',
            'no_schedule' => 'No schedule',
        ];

        $rows = collect();

        $query->orderBy($sortColumn, $sortDirection)
            ->get()
            ->each(function (Invoice $invoice) use ($rows, $today, $statusLabels) {
                $earningsCount = (int) ($invoice->earnings_count ?? 0);
                $earnedCount = (int) ($invoice->earned_count ?? 0);
                $unearnedCount = (int) ($invoice->unearned_count ?? 0);

                if ($earningsCount === 0) {
                    $recognitionStatusLabel = 'no_schedule';
                } elseif ($unearnedCount === 0) {
                    $recognitionStatusLabel = 'full';
                } elseif ($earnedCount === 0) {
                    $recognitionStatusLabel = 'unearned';
                } else {
                    $recognitionStatusLabel = 'partial';
                }

                $base = [
                    'invoice_number' => $invoice->invoice_number,
                    'title' => $invoice->title,
                    'customer' => optional($invoice->customer)->name,
                    'invoice_period_start' => $invoice->getRawOriginal('deffered_start'),
                    'invoice_period_end' => $invoice->getRawOriginal('deffered_end'),
                    'currency' => $invoice->currency,
                    'invoice_total' => (float) ($invoice->earnings_total ?? 0),
                    'invoice_earned' => (float) ($invoice->earned_total ?? 0),
                    'invoice_unearned' => (float) ($invoice->unearned_total ?? 0),
                    'invoice_status' => $statusLabels[$recognitionStatusLabel] ?? $recognitionStatusLabel,
                    'due_pending_count' => (int) ($invoice->due_pending_count ?? 0),
                ];

                if ($invoice->deffered_earnings->isEmpty()) {
                    $rows->push(array_merge($base, [
                        'period_start' => '',
                        'period_end' => '',
                        'days' => '',
                        'period_amount' => '',
                        'period_status' => '',
                    ]));

                    return;
                }

                foreach ($invoice->deffered_earnings as $earning) {
                    $endDate = $earning->getRawOriginal('end_date');
                    $status = (int) $earning->status;
                    $isDue = $status === 0 && $endDate && $endDate <= $today;

                    if ($status === 1) {
                        $periodStatus = 'Earned';
                    } elseif ($isDue) {
                        $periodStatus = 'Due / pending';
                    } else {
                        $periodStatus = 'Unearned';
                    }

                    $rows->push(array_merge($base, [
                        'period_start' => $earning->getRawOriginal('start_date'),
                        'period_end' => $endDate,
                        'days' => (int) ($earning->getRawOriginal('number_of_days') ?? $earning->getRawOriginal('days') ?? 0),
                        'period_amount' => (float) $earning->getRawOriginal('transaction_amount'),
                        'period_status' => $periodStatus,
                    ]));
                }
            });

        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Exported Deferred Recognition';
        $audit->save();

        return Excel::download(
            new DefferedRecognitionExport(
                $rows,
                now()->format('Y-m-d H:i:s'),
                $today
            ),
            'deferred-recognition-' . now()->format('Y-m-d-His') . '.xlsx'
        );
    }

    public function runRecognition(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invoice_ids' => 'nullable|array',
            'invoice_ids.*' => 'integer',
            'earning_ids' => 'nullable|array',
            'earning_ids.*' => 'integer',
            'recognize_all_due' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->errors()->first());
        }

        $recognizeAllDue = (bool) $request->boolean('recognize_all_due');
        $invoiceIds = $request->input('invoice_ids');
        $earningIds = $request->input('earning_ids');

        if (!$recognizeAllDue && empty($invoiceIds) && empty($earningIds)) {
            return redirect()->back()->with('error', _lang('Please select at least one invoice or period to recognize.'));
        }

        if (!$recognizeAllDue) {
            $invoiceIds = !empty($invoiceIds) ? array_map('intval', $invoiceIds) : null;
            $earningIds = !empty($earningIds) ? array_map('intval', $earningIds) : null;

            // Scope to current business deferred invoices only.
            if ($invoiceIds !== null) {
                $invoiceIds = Invoice::query()
                    ->where('is_deffered', 1)
                    ->whereIn('id', $invoiceIds)
                    ->pluck('id')
                    ->all();
            }

            if ($earningIds !== null) {
                $earningIds = DefferedEarning::query()
                    ->whereIn('id', $earningIds)
                    ->whereHas('invoice', function ($q) {
                        $q->where('is_deffered', 1);
                    })
                    ->pluck('id')
                    ->all();
            }

            if (($invoiceIds === null || $invoiceIds === []) && ($earningIds === null || $earningIds === [])) {
                return redirect()->back()->with('error', _lang('No valid deferred invoices or periods found to recognize.'));
            }
        } else {
            $invoiceIds = null;
            $earningIds = null;
        }

        $summary = (new DefferedInvoiceTask())->run(
            earningIds: !empty($earningIds) ? $earningIds : null,
            invoiceIds: $recognizeAllDue ? null : (!empty($invoiceIds) ? $invoiceIds : null),
            onlyDue: true
        );

        $processed = (int) ($summary['processed'] ?? 0);
        $failed = (int) ($summary['failed'] ?? 0);
        $already = (int) ($summary['already_processed'] ?? 0);

        if ($processed === 0 && $failed === 0) {
            return redirect()->back()->with(
                'error',
                _lang('No due periods were pending recognition for the selected items.')
            );
        }

        $message = _lang('Recognition finished') . ": {$processed} " . _lang('processed');
        if ($already > 0) {
            $message .= ", {$already} " . _lang('already processed');
        }
        if ($failed > 0) {
            $message .= ", {$failed} " . _lang('failed');
        }

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Deferred recognition run: ' . $message;
        $audit->save();

        return redirect()->back()->with(
            $failed > 0 && $processed === 0 ? 'error' : 'success',
            $message
        );
    }

    public function trash(Request $request)
    {
        $per_page = $request->get('per_page', 50);
        $search = $request->get('search', '');
        $sorting = $request->get('sorting', ['column' => 'id', 'direction' => 'desc']);
        $customer_id = $request->get('customer_id', '');
        $dateRange = $request->get('date_range', null);
        $status = $request->get('status', '');

        $query = Invoice::onlyTrashed()->where('is_deffered', 1)->with('customer');

        // Apply search if provided
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('customer', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%");
                })
                    ->orWhere('invoice_number', 'like', "%{$search}%")
                    ->orWhere('grand_total', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%");
            });
        }

        // Apply customer filter
        if (!empty($customer_id)) {
            $query->where('customer_id', $customer_id);
        }

        // Apply date range filter
        if (!empty($dateRange)) {
            $query->whereDate('invoice_date', '>=', Carbon::parse($dateRange[0]))
                ->whereDate('invoice_date', '<=', Carbon::parse($dateRange[1]));
        }

        // Apply status filter
        if ($status) {
            $query->where('status', $status);
        }

        // Get paginated results
        $invoices = $query->orderBy($sorting['column'], $sorting['direction'])
            ->paginate($per_page);

        return Inertia::render('Backend/User/Invoice/deffered/Trash', [
            'invoices' => $invoices->items(),
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'from' => $invoices->firstItem(),
                'to' => $invoices->lastItem(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
            ],
            'filters' => request()->only(['search', 'per_page', 'customer_id', 'date_range', 'status']),
            'customers' => Customer::select('id', 'name')->orderBy('id')->get(),
        ]);
    }

    private function calculateSummary($query)
    {
        $summary = [
            'total_invoices' => $query->count(),
            'grand_total' => $query->sum('grand_total'),
            'total_paid' => $query->sum('paid'),
            'currency' => get_business_option('currency')
        ];
        
        $summary['total_due'] = $summary['grand_total'] - $summary['total_paid'];
        
        return $summary;
    }

    public function create()
    {
        $invoice_title = get_business_option('invoice_title', 'Invoice');
        $customers = Customer::all();
        $currencies = Currency::all();
        $products = Product::all();
        $taxes = Tax::all();
        $familySizes = InsuranceFamilySize::all();
        $benefits = InsuranceBenefit::all();
        $decimalPlace = get_business_option('decimal_place', 2);
        $dateFormat = get_business_option('date_format', 'Y-m-d');

        return Inertia::render('Backend/User/Invoice/deffered/Create', [
            'invoice_title' => $invoice_title,
            'customers' => $customers,
            'currencies' => $currencies,
            'products' => $products,
            'taxes' => $taxes,
            'decimalPlace' => $decimalPlace,
            'familySizes' => $familySizes,
            'benefits' => $benefits,
            'dateFormat' => $dateFormat,
            'base_currency' => get_business_option('currency')
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id'    => 'required',
            'title'          => 'required',
            'deffered_start' => 'required|date',
            'deffered_end'   => 'required|after_or_equal:deffered_start',
            'product_id'     => 'required',
            'template'       => 'required',
            'currency'       => 'required',
            'invoice_category' => 'required',
            'invoice_date'   => 'required|date',
            'due_date'       => 'required|after_or_equal:invoice_date',
            'earnings'  => 'required',
        ], [
            'product_id.required' => _lang('You must add at least one item'),
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        DB::beginTransaction();

        $this->ensureDefaultAccounts($request);

        $summary = $this->calculateTotal($request);

        $currentTime = Carbon::now();

        $invoice                  = new Invoice();
        $invoice->customer_id     = $request->input('customer_id');
        $invoice->title           = $request->input('title');
        $invoice->invoice_number  = get_business_option('invoice_number');
        $invoice->order_number    = $request->input('order_number');
        $invoice->invoice_date    = Carbon::parse($request->input('invoice_date'))->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $invoice->due_date        = Carbon::parse($request->input('due_date'))->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $invoice->sub_total       = $summary['subTotal'];
        $invoice->grand_total     = $summary['grandTotal'];
        $invoice->currency        = $request['currency'];
        $invoice->converted_total = $request->input('converted_total');
        $invoice->exchange_rate   = Currency::where('name', $request->currency)->first()->exchange_rate;
        $invoice->paid            = 0;
        $invoice->discount        = $summary['discountAmount'];
        $invoice->discount_type   = $request->input('discount_type');
        $invoice->discount_value  = $request->input('discount_value');
        $invoice->template_type   = is_numeric($request->template) ? 1 : 0;
        $invoice->template        = $request->input('template');
        $invoice->note            = $request->input('note');
        $invoice->footer          = $request->input('footer');
        $invoice->short_code      = rand(100000, 9999999) . uniqid();
        // deffered invoice
        $invoice->is_deffered     = 1;
        $invoice->invoice_category = $request->input('invoice_category');
        $invoice->deffered_start  = Carbon::parse($request->input('deffered_start'))->format('Y-m-d');
        $invoice->deffered_end    = Carbon::parse($request->input('deffered_end'))->format('Y-m-d');
        $invoice->active_days     = $request->input('active_days');
        $invoice->cost_per_day    = $request->input('cost_per_day');
        $invoice->save();

        // if attachments then upload
        if (isset($request->attachments) && $request->attachments != null) {
            for ($i = 0; $i < count($request->attachments); $i++) {
                $theFile = $request->file("attachments.$i");
                if ($theFile == null) {
                    continue;
                }
                app(\App\Services\AttachmentStorageService::class)->storeUploadedFile(
                    $theFile,
                    'invoice',
                    $invoice->id,
                    $request->attachments[$i]->getClientOriginalName(),
                    $request
                );
            }
        }

        $this->syncPendingDefferedEarnings($request, $invoice);
        $this->syncPendingDefferedPayments($request, $invoice, (float) $summary['grandTotal']);

        for ($i = 0; $i < count($request->product_id); $i++) {
            $invoiceItem = $invoice->items()->save(new InvoiceItem([
                'invoice_id'   => $invoice->id,
                'product_id'   => $request->product_id[$i],
                'product_name' => $request->product_name[$i] ?? optional(Product::find($request->product_id[$i]))->name,
                'description'  => $request->description[$i] ?? null,
                'sum_insured'  => $request->sum_insured[$i] ?? null,
                'benefits'     => $request->benefits[$i] ?? null,
                'family_size'  => $request->family_size[$i] ?? null,
                'quantity'     => $request->quantity[$i],
                'unit_cost'    => $request->unit_cost[$i],
                'sub_total'    => ($request->unit_cost[$i] * $request->quantity[$i]),
            ]));

            $product = Product::where('id', $request->product_id[$i])->first();

            if ($product->stock_management == 1) {
                $transaction              = new Transaction();
                $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                $transaction->account_id  = get_account('Inventory')->id;
                $transaction->dr_cr       = 'cr';
                $transaction->transaction_currency    = $request->currency;
                $transaction->currency_rate           = $invoice->exchange_rate;
                $transaction->base_currency_amount    = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity));
                $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity);
                $transaction->description = $invoiceItem->product_name . ' Sales #' . $invoiceItem->quantity;
                $transaction->ref_id      = $invoice->id;
                $transaction->ref_type    = 'd invoice';
                $transaction->customer_id = $invoice->customer_id;
                $transaction->save();
            }

            if ($product->allow_for_purchasing == 1) {
                $transaction              = new Transaction();
                $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                $transaction->account_id  = $product->expense_account_id;
                $transaction->dr_cr       = 'dr';
                $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity);
                $transaction->transaction_currency    = $request->currency;
                $transaction->currency_rate = $invoice->exchange_rate;
                $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity));
                $transaction->ref_type    = 'd invoice';
                $transaction->customer_id = $invoice->customer_id;
                $transaction->ref_id      = $invoice->id;
                $transaction->description = 'Deffered Invoice #' . $invoice->invoice_number;
                $transaction->save();
            }

            if (isset($request->taxes)) {
                foreach ($request->taxes as $taxId) {
                    $tax = Tax::find($taxId);

                    $invoiceItem->taxes()->save(new InvoiceItemTax([
                        'invoice_id' => $invoice->id,
                        'tax_id'     => $taxId,
                        'name'       => $tax->name . ' ' . $tax->rate . ' %',
                        'amount'     => ($invoiceItem->sub_total / 100) * $tax->rate,
                    ]));

                    $transaction              = new Transaction();
                    $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                    $transaction->account_id  = $tax->account_id;
                    $transaction->dr_cr       = 'cr';
                    $transaction->transaction_currency    = $request->currency;
                    $transaction->currency_rate = $invoice->exchange_rate;
                    $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, (($invoiceItem->sub_total / $invoice->exchange_rate) / 100) * $tax->rate));
                    $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, (($invoiceItem->sub_total / $invoice->exchange_rate) / 100) * $tax->rate);;
                    $transaction->description = _lang('Deffered Invoice Tax') . ' #' . $invoice->invoice_number;
                    $transaction->ref_id      = $invoice->id;
                    $transaction->ref_type    = 'd invoice tax';
                    $transaction->tax_id      = $tax->id;
                    $transaction->save();
                }
            }

            //Update Stock
            $product = $invoiceItem->product;
            if ($product->type == 'product' && $product->stock_management == 1) {
                //Check Available Stock Quantity
                if ($product->stock < $request->quantity[$i]) {
                    DB::rollBack();
                    return back()->with('error', $product->name . ' ' . _lang('Stock is not available!'));
                }

                $product->stock = $product->stock - $request->quantity[$i];
                $product->save();
            }
        }

        //Increment Invoice Number
        BusinessSetting::where('name', 'invoice_number')->increment('value');

        $transaction              = new Transaction();
        $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $transaction->account_id  = get_account('Unearned Revenue')->id;
        $transaction->dr_cr       = 'cr';
        $transaction->transaction_currency    = $request->currency;
        $transaction->currency_rate = $invoice->exchange_rate;
        $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $summary['subTotal']);
        $transaction->transaction_currency    = $request->currency;
        $transaction->base_currency_amount    = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['subTotal']));
        $transaction->description = _lang('Deffered Invoice Liability') . ' #' . $invoice->invoice_number;
        $transaction->ref_id      = $invoice->id;
        $transaction->ref_type    = 'd invoice';
        $transaction->customer_id = $invoice->customer_id;
        $transaction->save();

        $transaction              = new Transaction();
        $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $transaction->account_id  = get_account('Accounts Receivable')->id;
        $transaction->dr_cr       = 'dr';
        $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $summary['grandTotal']);
        $transaction->transaction_currency    = $request->currency;
        $transaction->currency_rate           = $invoice->exchange_rate;
        $transaction->base_currency_amount    = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['grandTotal']));
        $transaction->ref_id      = $invoice->id;
        $transaction->ref_type    = 'd invoice';
        $transaction->customer_id = $invoice->customer_id;
        $transaction->description = 'Deffered Invoice #' . $invoice->invoice_number;
        $transaction->save();

        if ($request->input('discount_value') > 0) {
            $transaction              = new Transaction();
            $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
            $transaction->account_id  = get_account('Sales Discount Allowed')->id;
            $transaction->dr_cr       = 'dr';
            $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $summary['discountAmount']);
            $transaction->transaction_currency    = $request->currency;
            $transaction->currency_rate           = $invoice->exchange_rate;
            $transaction->base_currency_amount    = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['discountAmount']));
            $transaction->description = _lang('Deffered Invoice Discount') . ' #' . $invoice->invoice_number;
            $transaction->ref_id      = $invoice->id;
            $transaction->ref_type    = 'd invoice';
            $transaction->customer_id = $invoice->customer_id;
            $transaction->save();
        }

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Deffered Invoice Created: ' . $invoice->title;
        $audit->save();

        DB::commit();

        return redirect()->route('deffered_invoices.show', $invoice->id)->with('success', _lang('Saved Successfully'));
    }

    private function ensureDefaultAccounts(Request $request): void
    {
        $defaultAccounts = ['Accounts Receivable', 'Sales Tax Payable', 'Sales Discount Allowed', 'Inventory', 'Unearned Revenue'];

        foreach ($defaultAccounts as $account) {
            if (Account::where('account_name', $account)->where('business_id', $request->activeBusiness->id)->exists()) {
                continue;
            }

            $accountObj = new Account();

            if ($account == 'Accounts Receivable') {
                $accountObj->account_code = '1100';
                $accountObj->account_type = 'Other Current Asset';
                $accountObj->dr_cr = 'dr';
            } elseif ($account == 'Sales Tax Payable') {
                $accountObj->account_code = '2200';
                $accountObj->account_type = 'Current Liability';
                $accountObj->dr_cr = 'cr';
            } elseif ($account == 'Sales Discount Allowed') {
                $accountObj->account_code = '4009';
                $accountObj->account_type = 'Other Income';
                $accountObj->dr_cr = 'dr';
            } elseif ($account == 'Inventory') {
                $accountObj->account_code = '1000';
                $accountObj->account_type = 'Other Current Asset';
                $accountObj->dr_cr = 'dr';
            } else {
                $accountObj->account_code = '2300';
                $accountObj->account_type = 'Current Liability';
                $accountObj->dr_cr = 'cr';
            }

            $accountObj->account_name = $account;
            $accountObj->business_id = $request->activeBusiness->id;
            $accountObj->user_id = $request->activeBusiness->user->id;
            $accountObj->opening_date = now()->format('Y-m-d');
            $accountObj->opening_balance = 0;
            $accountObj->currency = $request->activeBusiness->currency;
            $accountObj->save();
        }
    }

    private function syncPendingDefferedEarnings(Request $request, Invoice $invoice): void
    {
        // Never delete or rewrite recognized (status=1) earnings — that would orphan income txs.
        DefferedEarning::where('invoice_id', $invoice->id)
            ->where('status', 0)
            ->forceDelete();

        foreach ($request->input('earnings', []) as $earning) {
            if ((int) ($earning['status'] ?? 0) === 1) {
                continue;
            }

            $days = $earning['number_of_days'] ?? $earning['days'] ?? 0;
            $currency = $earning['currency'] ?? $request->currency;
            $exchangeRate = $earning['exchange_rate'] ?? $invoice->exchange_rate ?? 1;
            $transactionAmount = $earning['transaction_amount'] ?? $earning['amount'] ?? 0;

            $defferedEarnings = new DefferedEarning();
            $defferedEarnings->invoice_id = $invoice->id;
            $defferedEarnings->start_date = Carbon::parse($earning['start_date'])->format('Y-m-d');
            $defferedEarnings->end_date = Carbon::parse($earning['end_date'])->format('Y-m-d');
            $defferedEarnings->number_of_days = $days;
            $defferedEarnings->days = $days;
            $defferedEarnings->currency = $currency;
            $defferedEarnings->exchange_rate = $exchangeRate;
            $defferedEarnings->base_currency_amount = convert_currency($currency, $request->activeBusiness->currency, $transactionAmount);
            $defferedEarnings->transaction_amount = $transactionAmount;
            $defferedEarnings->save();
        }
    }

    /**
     * Ensure receive-payment UI has installment rows.
     * Uses request schedule when provided; otherwise one installment for outstanding balance.
     */
    private function syncPendingDefferedPayments(Request $request, Invoice $invoice, float $grandTotal): void
    {
        $paymentsInput = $request->input('payments');

        // Explicit schedule: payments[date][], due_date[], amount[]
        if (is_array($paymentsInput) && ! empty($paymentsInput['date'][0] ?? null)) {
            DefferedPayment::where('invoice_id', $invoice->id)
                ->where('status', 0)
                ->where('paid', '<=', 0)
                ->forceDelete();

            foreach ($paymentsInput['date'] as $key => $date) {
                if (empty($date)) {
                    continue;
                }

                $amount = (float) ($paymentsInput['amount'][$key] ?? 0);
                if ($amount <= 0) {
                    continue;
                }

                $payment = new DefferedPayment();
                $payment->invoice_id = $invoice->id;
                $payment->date = Carbon::parse($date)->format('Y-m-d');
                $payment->due_date = Carbon::parse($paymentsInput['due_date'][$key] ?? $date)->format('Y-m-d');
                $payment->amount = $amount;
                $payment->paid = 0;
                $payment->status = 0;
                $payment->save();
            }

            return;
        }

        $paidOnInstallments = (float) DefferedPayment::where('invoice_id', $invoice->id)->sum('paid');
        $remaining = round(max(0, $grandTotal - $paidOnInstallments), 8);

        // Drop unpaid open installments so we can refresh the outstanding row.
        DefferedPayment::where('invoice_id', $invoice->id)
            ->where('status', 0)
            ->where('paid', '<=', 0)
            ->forceDelete();

        if ($remaining <= 0) {
            return;
        }

        $payment = new DefferedPayment();
        $payment->invoice_id = $invoice->id;
        $payment->date = Carbon::parse($invoice->getRawOriginal('invoice_date') ?? $invoice->invoice_date)->format('Y-m-d');
        $payment->due_date = Carbon::parse($invoice->getRawOriginal('due_date') ?? $invoice->due_date)->format('Y-m-d');
        $payment->amount = $remaining;
        $payment->paid = 0;
        $payment->status = 0;
        $payment->save();
    }

    private function calculateTotal(Request $request)
    {
        $subTotal       = 0;
        $taxAmount      = 0;
        $discountAmount = 0;
        $grandTotal     = 0;

        for ($i = 0; $i < count($request->product_id); $i++) {
            //Calculate Sub Total
            $line_qnt       = $request->quantity[$i];
            $line_unit_cost = $request->unit_cost[$i];
            $line_total     = ($line_qnt * $line_unit_cost);

            //Show Sub Total
            $subTotal = ($subTotal + $line_total);

            //Calculate Taxes
            if (isset($request->taxes)) {
                for ($j = 0; $j < count($request->taxes); $j++) {
                    $taxId       = $request->taxes[$j];
                    $tax         = Tax::find($taxId);
                    $product_tax = ($line_total / 100) * $tax->rate;
                    $taxAmount += $product_tax;
                }
            }

            //Calculate Discount
            if ($request->discount_type == '0') {
                $discountAmount = ($subTotal / 100) * $request->discount_value ?? 0;
            } else if ($request->discount_type == '1') {
                $discountAmount = $request->discount_value ?? 0;
            }
        }

        //Calculate Grand Total
        $grandTotal = ($subTotal + $taxAmount) - $discountAmount;

        return array(
            'subTotal'       => $subTotal / $request->exchange_rate,
            'taxAmount'      => $taxAmount / $request->exchange_rate,
            'discountAmount' => $discountAmount / $request->exchange_rate,
            'grandTotal'     => $grandTotal / $request->exchange_rate,
        );
    }

    public function import()
    {
        return Inertia::render('Backend/User/Invoice/deffered/Import');
    }

    public function uploadImportFile(Request $request)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('deffered_invoices.import.page');
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        try {
            $sessionId = session()->getId();
            $tempDir = storage_path("app/imports/temp/{$sessionId}");

            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            $fileName = uniqid() . '_' . $request->file('file')->getClientOriginalName();
            $fullPath = $tempDir . '/' . $fileName;
            $request->file('file')->move($tempDir, $fileName);

            if (!file_exists($fullPath)) {
                throw new \Exception('Failed to store uploaded file');
            }

            $relativePath = "imports/temp/{$sessionId}/{$fileName}";
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($fullPath);
            $worksheet = $spreadsheet->getActiveSheet();
            $headers = [];

            foreach ($worksheet->getRowIterator(1, 1) as $row) {
                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(false);

                foreach ($cellIterator as $cell) {
                    $value = $cell->getValue();
                    if ($value !== null && trim((string) $value) !== '') {
                        $headers[] = (string) $value;
                    }
                }
            }

            session()->put('deffered_invoice_import_file_path', $relativePath);
            session()->put('deffered_invoice_import_full_path', $fullPath);
            session()->put('deffered_invoice_import_file_name', $request->file('file')->getClientOriginalName());
            session()->put('deffered_invoice_import_headers', $headers);
            session()->save();

            return Inertia::render('Backend/User/Invoice/deffered/Import', [
                'previewData' => [
                    'headers' => $headers,
                ],
            ]);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to process file: ' . $e->getMessage());
        }
    }

    public function previewImport(Request $request)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('deffered_invoices.import.page');
        }

        $mappings = $request->input('mappings', []);
        $fullPath = session('deffered_invoice_import_full_path');
        $headers = session('deffered_invoice_import_headers', []);

        if (!$fullPath || !file_exists($fullPath)) {
            return back()->with('error', 'Import session expired or file not found. Please upload your file again.');
        }

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($fullPath);
            $worksheet = $spreadsheet->getActiveSheet();

            $previewRecords = [];
            $validCount = 0;
            $errorCount = 0;
            $totalRows = 0;
            $groupedInvoices = [];
            $autoGroupCounter = 0;

            foreach ($worksheet->getRowIterator(2) as $row) {
                $rowIndex = $row->getRowIndex();
                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(false);

                $rawRow = [];
                $cellIndex = 0;

                foreach ($cellIterator as $cell) {
                    if ($cellIndex < count($headers)) {
                        $rawRow[$headers[$cellIndex]] = $cell->getValue();
                    }
                    $cellIndex++;
                }

                $rowData = $this->mapDefferedInvoiceImportRow($rawRow, $mappings);
                $policyNumber = $this->normalizeDefferedInvoiceImportNumber($rowData['order_number'] ?? ($rowData['policy_number'] ?? null));
                $productName = trim((string) ($rowData['product_name'] ?? ''));

                if ($policyNumber === null && $productName === '') {
                    continue;
                }

                $totalRows++;

                $groupKey = $policyNumber !== null ? 'policy::' . strtolower($policyNumber) : 'auto::' . (++$autoGroupCounter);

                if (!isset($groupedInvoices[$groupKey])) {
                    $groupedInvoices[$groupKey] = [
                        'order_number' => $policyNumber,
                        'header' => $rowData,
                        'rows' => [],
                    ];
                }

                $groupedInvoices[$groupKey]['rows'][] = [
                    'row' => $rowIndex,
                    'data' => $rowData,
                ];
            }

            $customerLookupCache = [];
            $currencyLookupCache = [];
            $productLookupCache = [];
            $taxLookupCache = [];
            $familySizeLookupCache = [];

            foreach ($groupedInvoices as $group) {
                $header = $group['header'];
                $groupErrors = [];

                $invoiceDate = $this->parseDefferedInvoiceImportDate($header['invoice_date'] ?? null);
                $dueDate = $this->parseDefferedInvoiceImportDate($header['due_date'] ?? null);
                $policyStart = $this->parseDefferedInvoiceImportDate($header['deffered_start'] ?? null);
                $policyEnd = $this->parseDefferedInvoiceImportDate($header['deffered_end'] ?? null);

                if ($invoiceDate === null) {
                    $groupErrors[] = 'Invoice date is required and must be valid';
                }

                if ($dueDate === null) {
                    $groupErrors[] = 'Due date is required and must be valid';
                }

                if ($policyStart === null) {
                    $groupErrors[] = 'Policy start date is required and must be valid';
                }

                if ($policyEnd === null) {
                    $groupErrors[] = 'Policy end date is required and must be valid';
                }

                if ($invoiceDate !== null && $dueDate !== null && Carbon::parse($dueDate)->lt(Carbon::parse($invoiceDate))) {
                    $groupErrors[] = 'Due date must be on or after the invoice date';
                }

                if ($policyStart !== null && $policyEnd !== null && Carbon::parse($policyEnd)->lt(Carbon::parse($policyStart))) {
                    $groupErrors[] = 'Policy end date must be on or after the policy start date';
                }

                $category = $this->normalizeDefferedInvoiceImportCategory($header['invoice_category'] ?? null);
                if ($category === null) {
                    $groupErrors[] = 'Invoice category must be medical, gpa, or other';
                }

                $policyNumber = trim((string) ($header['order_number'] ?? ''));
                if ($policyNumber === '') {
                    $groupErrors[] = 'Policy number is required';
                }

                $customerName = trim((string) ($header['customer_name'] ?? ''));
                if ($customerName === '') {
                    $groupErrors[] = 'Customer name is required';
                } else {
                    $customerKey = strtolower($customerName);
                    if (!array_key_exists($customerKey, $customerLookupCache)) {
                        $customerLookupCache[$customerKey] = Customer::where('name', 'like', '%' . $customerName . '%')->first();
                    }

                    if (!$customerLookupCache[$customerKey]) {
                        $groupErrors[] = 'Customer "' . $customerName . '" not found';
                    }
                }

                if (!empty($header['currency'])) {
                    $currencyName = trim((string) $header['currency']);
                    $currencyKey = strtolower($currencyName);
                    if (!array_key_exists($currencyKey, $currencyLookupCache)) {
                        $currencyLookupCache[$currencyKey] = Currency::where('name', $currencyName)->first();
                    }

                    if (!$currencyLookupCache[$currencyKey]) {
                        $groupErrors[] = 'Currency "' . $currencyName . '" not found';
                    }
                }

                if (
                    isset($header['exchange_rate']) &&
                    $header['exchange_rate'] !== null &&
                    trim((string) $header['exchange_rate']) !== '' &&
                    (!is_numeric($header['exchange_rate']) || (float) $header['exchange_rate'] <= 0)
                ) {
                    $groupErrors[] = 'Exchange rate must be greater than 0';
                }

                if (
                    isset($header['discount_type']) &&
                    $header['discount_type'] !== null &&
                    trim((string) $header['discount_type']) !== '' &&
                    !in_array(trim((string) $header['discount_type']), ['0', '1'], true)
                ) {
                    $groupErrors[] = 'Discount type must be 0 or 1';
                }

                if (
                    isset($header['discount_value']) &&
                    $header['discount_value'] !== null &&
                    trim((string) $header['discount_value']) !== '' &&
                    (!is_numeric($header['discount_value']) || (float) $header['discount_value'] < 0)
                ) {
                    $groupErrors[] = 'Discount value must be a non-negative number';
                }

                foreach ($group['rows'] as $rowEntry) {
                    $rowData = $rowEntry['data'];
                    $rowErrors = $groupErrors;
                    $productName = trim((string) ($rowData['product_name'] ?? ''));

                    if ($productName === '') {
                        $rowErrors[] = 'Product name is required';
                    } else {
                        $productKey = strtolower($productName);
                        if (!array_key_exists($productKey, $productLookupCache)) {
                            $productLookupCache[$productKey] = Product::where('name', 'like', '%' . $productName . '%')->first();
                        }

                        $product = $productLookupCache[$productKey];

                        if (!$product) {
                            $rowErrors[] = 'Product "' . $productName . '" not found';
                        } else {
                            if ((int) $product->allow_for_purchasing === 1 && empty($product->expense_account_id)) {
                                $rowErrors[] = 'Product "' . $product->name . '" is missing an expense account';
                            }

                            if (
                                isset($rowData['quantity']) &&
                                $rowData['quantity'] !== null &&
                                $rowData['quantity'] !== '' &&
                                is_numeric($rowData['quantity']) &&
                                (int) $product->stock_management === 1 &&
                                $product->type === 'product' &&
                                (float) $product->stock < (float) $rowData['quantity']
                            ) {
                                $rowErrors[] = 'Insufficient stock for product "' . $product->name . '"';
                            }
                        }
                    }

                    if (!isset($rowData['quantity']) || $rowData['quantity'] === '' || !is_numeric($rowData['quantity']) || (float) $rowData['quantity'] <= 0) {
                        $rowErrors[] = 'Quantity must be greater than 0';
                    }

                    if (!isset($rowData['unit_cost']) || $rowData['unit_cost'] === '' || !is_numeric($rowData['unit_cost']) || (float) $rowData['unit_cost'] < 0) {
                        $rowErrors[] = 'Unit cost is required and must be non-negative';
                    }

                    if (
                        isset($rowData['sum_insured']) &&
                        $rowData['sum_insured'] !== null &&
                        trim((string) $rowData['sum_insured']) !== '' &&
                        (!is_numeric($rowData['sum_insured']) || (float) $rowData['sum_insured'] < 0)
                    ) {
                        $rowErrors[] = 'Sum insured must be a non-negative number';
                    }

                    $familySizeValue = trim((string) ($rowData['family_size'] ?? ''));
                    if ($category === 'medical' && $familySizeValue === '') {
                        $rowErrors[] = 'Family size is required for medical items';
                    }

                    if ($familySizeValue !== '') {
                        $familySizeKey = strtolower($familySizeValue);
                        if (!array_key_exists($familySizeKey, $familySizeLookupCache)) {
                            $familySizeLookupCache[$familySizeKey] = InsuranceFamilySize::where('size', 'like', '%' . $familySizeValue . '%')->first();
                        }

                        if (!$familySizeLookupCache[$familySizeKey]) {
                            $rowErrors[] = 'Family size "' . $familySizeValue . '" not found';
                        }
                    }

                    foreach ($this->parseDefferedInvoiceImportTaxNames($rowData['tax'] ?? null) as $taxName) {
                        $taxKey = strtolower($taxName);
                        if (!array_key_exists($taxKey, $taxLookupCache)) {
                            $taxLookupCache[$taxKey] = Tax::where('name', 'like', '%' . $taxName . '%')->first();
                        }

                        $tax = $taxLookupCache[$taxKey];
                        if (!$tax) {
                            $rowErrors[] = 'Tax "' . $taxName . '" not found';
                        } elseif (!$tax->account_id) {
                            $rowErrors[] = 'Tax "' . $tax->name . '" is missing an account';
                        }
                    }

                    $rowErrors = array_values(array_unique($rowErrors));
                    $status = $rowErrors === [] ? 'valid' : 'error';

                    if ($status === 'error') {
                        $errorCount++;
                    } else {
                        $validCount++;
                    }

                    if ($status === 'error' && count($previewRecords) < 50) {
                        $previewRecords[] = [
                            'row' => $rowEntry['row'],
                            'data' => [
                                'order_number' => $group['order_number'],
                                'product_name' => $rowData['product_name'] ?? null,
                            ],
                            'status' => $status,
                            'errors' => $rowErrors,
                        ];
                    }
                }
            }

            session()->put('deffered_invoice_import_mappings', $mappings);
            session()->save();

            return Inertia::render('Backend/User/Invoice/deffered/Import', [
                'previewData' => [
                    'headers' => $headers,
                    'total_rows' => $totalRows,
                    'unique_invoices' => count($groupedInvoices),
                    'preview_records' => $previewRecords,
                    'valid_count' => $validCount,
                    'error_count' => $errorCount,
                ],
            ]);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to preview import: ' . $e->getMessage());
        }
    }

    public function executeImport(Request $request)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('deffered_invoices.import.page');
        }

        $mappings = session('deffered_invoice_import_mappings', []);
        $fullPath = session('deffered_invoice_import_full_path');

        if (!$fullPath || !file_exists($fullPath)) {
            return redirect()
                ->route('deffered_invoices.index')
                ->with('error', 'Import session expired or file not found. Please start over.');
        }

        try {
            Excel::import(new DefferedInvoiceImport($mappings), $fullPath);

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = auth()->id();
            $audit->event = 'Imported Deffered Invoices - ' . session('deffered_invoice_import_file_name');
            $audit->save();

            if (file_exists($fullPath)) {
                unlink($fullPath);
            }

            session()->forget([
                'deffered_invoice_import_file_path',
                'deffered_invoice_import_full_path',
                'deffered_invoice_import_file_name',
                'deffered_invoice_import_headers',
                'deffered_invoice_import_mappings',
            ]);

            return redirect()
                ->route('deffered_invoices.index')
                ->with('success', 'Deffered invoices imported successfully.');
        } catch (\Exception $e) {
            return redirect()
                ->route('deffered_invoices.index')
                ->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    public function import_deffered_invoices(Request $request)
    {
        $request->validate([
            'invoices_file' => 'required|mimes:xls,xlsx',
        ]);

        try {
            Excel::import(new DefferedInvoiceImport(), $request->file('invoices_file'));

            $audit = new AuditLog();
            $audit->date_changed = date('Y-m-d H:i:s');
            $audit->changed_by = auth()->id();
            $audit->event = 'Imported Deffered Invoices';
            $audit->save();

            return redirect()->route('deffered_invoices.index')->with('success', _lang('Invoices Imported'));
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    private function mapDefferedInvoiceImportRow(array $row, array $mappings): array
    {
        $mappedData = [];

        foreach ($row as $header => $value) {
            if ($mappings !== []) {
                $normalizedHeader = $this->normalizeDefferedInvoiceImportHeader((string) $header);

                foreach ($mappings as $excelHeader => $systemField) {
                    if ($this->normalizeDefferedInvoiceImportHeader((string) $excelHeader) !== $normalizedHeader) {
                        continue;
                    }

                    $normalizedField = $this->normalizeDefferedInvoiceImportField((string) $systemField);
                    if ($normalizedField !== null && $normalizedField !== 'skip') {
                        $mappedData[$normalizedField] = $value;
                    }

                    continue 2;
                }

                continue;
            }

            $normalizedField = $this->normalizeDefferedInvoiceImportField((string) $header);
            if ($normalizedField !== null && $normalizedField !== 'skip') {
                $mappedData[$normalizedField] = $value;
            }
        }

        return $mappedData;
    }

    private function normalizeDefferedInvoiceImportHeader(string $header): string
    {
        return trim((string) preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', trim($header)))));
    }

    private function normalizeDefferedInvoiceImportField(string $field): ?string
    {
        $normalized = $this->normalizeDefferedInvoiceImportHeader($field);

        $aliases = [
            'policy_number' => 'order_number',
            'policy_no' => 'order_number',
            'invoice_number' => 'order_number',
            'invoice_no' => 'order_number',
            'customer' => 'customer_name',
            'category' => 'invoice_category',
            'policy_start' => 'deffered_start',
            'policy_end' => 'deffered_end',
            'start_date' => 'deffered_start',
            'end_date' => 'deffered_end',
            'transaction_currency' => 'currency',
            'order_number' => 'order_number',
            'service_name' => 'product_name',
            'service' => 'product_name',
            'members' => 'quantity',
            'rate' => 'unit_cost',
            'unit_price' => 'unit_cost',
            'family' => 'family_size',
            'family_members' => 'family_size',
            'benefit' => 'benefits',
            'suminsured' => 'sum_insured',
            'taxes' => 'tax',
        ];

        return $aliases[$normalized] ?? $normalized;
    }

    private function normalizeDefferedInvoiceImportNumber($invoiceNumber): ?string
    {
        if ($invoiceNumber === null) {
            return null;
        }

        $normalized = trim((string) $invoiceNumber);
        return $normalized === '' ? null : $normalized;
    }

    private function parseDefferedInvoiceImportTaxNames($value): array
    {
        if ($value === null) {
            return [];
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[;,]/', $raw) ?: [];
        $names = [];

        foreach ($parts as $part) {
            $name = trim((string) $part);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    private function parseDefferedInvoiceImportDate($date): ?string
    {
        if ($date === null || trim((string) $date) === '') {
            return null;
        }

        if (is_numeric($date)) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date)->format('Y-m-d');
            } catch (\Exception $e) {
                return null;
            }
        }

        $rawDate = trim((string) $date);

        if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $rawDate) === 1) {
            try {
                return Carbon::createFromFormat('d/m/Y', $rawDate)->format('Y-m-d');
            } catch (\Exception $e) {
            }
        }

        if (preg_match('/^\d{1,2}-\d{1,2}-\d{4}$/', $rawDate) === 1) {
            try {
                return Carbon::createFromFormat('d-m-Y', $rawDate)->format('Y-m-d');
            } catch (\Exception $e) {
            }
        }

        foreach (['Y-m-d', 'Y/m/d', 'm/d/Y', 'm-d-Y', 'n/j/Y', 'n-j-Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $rawDate)->format('Y-m-d');
            } catch (\Exception $e) {
            }
        }

        try {
            return Carbon::parse($rawDate)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    private function normalizeDefferedInvoiceImportCategory($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        $aliases = [
            '1' => 'medical',
            'medical' => 'medical',
            'medical insurance invoice' => 'medical',
            'medical_insurance_invoice' => 'medical',
            '2' => 'gpa',
            'gpa' => 'gpa',
            'gpa insurance invoice' => 'gpa',
            'gpa_insurance_invoice' => 'gpa',
            '3' => 'other',
            'other' => 'other',
            'other insurance invoice' => 'other',
            'other_insurance_invoice' => 'other',
        ];

        return $aliases[$normalized] ?? null;
    }

    public function payments($id)
    {
        $payments = DefferedPayment::where('invoice_id', $id)->get();
        return view('backend.user.invoice.deffered.modals.payments', compact('payments'));
    }

    public function earnings($id)
    {
        $payments = DefferedEarning::where('invoice_id', $id)->get();
        return view('backend.user.invoice.deffered.modals.earnings', compact('payments'));
    }

    public function destroy($id)
    {
        $invoice = Invoice::find($id);
        if ($invoice) {
            $invoice->items()->delete();
            // deffered payments
            $defferedPayments = DefferedPayment::where('invoice_id', $id)->get();
            foreach ($defferedPayments as $defferedPayment) {
                $defferedPayment->delete();
            }
            // transactions
            $transactions = Transaction::where('ref_id', $invoice->id)
                ->where(function ($query) {
                    $query->where('ref_type', 'd invoice')
                        ->orWhere('ref_type', 'd invoice tax')
                        ->orWhere('ref_type', 'd invoice payment')
                        ->orWhere('ref_type', 'd invoice income');
                })
                ->get();
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }

            $invoice->delete();
            return redirect()->route('deffered_invoices.index')->with('success', _lang('Deleted Successfully'));
        } else {
            return redirect()->route('deffered_invoices.index')->with('error', _lang('Something going wrong, Please try again'));
        }
    }

    public function bulk_destroy(Request $request)
    {
        foreach ($request->ids as $id) {
            $invoice = Invoice::find($id);
            if ($invoice) {
                $invoice->items()->delete();
                // deffered payments
                $defferedPayments = DefferedPayment::where('invoice_id', $id)->get();
                foreach ($defferedPayments as $defferedPayment) {
                    $defferedPayment->delete();
                }
                // transactions
                $transactions = Transaction::where('ref_id', $invoice->id)
                    ->where(function ($query) {
                        $query->where('ref_type', 'd invoice')
                            ->orWhere('ref_type', 'd invoice tax')
                            ->orWhere('ref_type', 'd invoice payment')
                            ->orWhere('ref_type', 'd invoice income');
                    })
                    ->get();
                foreach ($transactions as $transaction) {
                    $transaction->delete();
                }

                $invoice->delete();
            }
        }
        return redirect()->route('deffered_invoices.index')->with('success', _lang('Deleted Successfully'));
    }

    public function permanent_destroy($id)
    {
        $invoice = Invoice::onlyTrashed()->find($id);
        if ($invoice) {
            $invoice->items()->forceDelete();
            // deffered payments
            $defferedPayments = DefferedPayment::onlyTrashed()->where('invoice_id', $id)->get();
            foreach ($defferedPayments as $defferedPayment) {
                $defferedPayment->forceDelete();
            }

            // transactions
            $transactions = Transaction::onlyTrashed()->where('ref_id', $invoice->id)
                ->where(function ($query) {
                    $query->where('ref_type', 'd invoice')
                        ->orWhere('ref_type', 'd invoice tax')
                        ->orWhere('ref_type', 'd invoice payment')
                        ->orWhere('ref_type', 'd invoice income');
                })
                ->get();
            foreach ($transactions as $transaction) {
                $transaction->forceDelete();
            }
            // delete attachments
            $attachments = Attachment::where('ref_id', $invoice->id)->where('ref_type', 'invoice')->get();
            foreach ($attachments as $attachment) {
                $filePath = public_path($attachment->path);
                if (file_exists($filePath)) {
                    unlink($filePath);
                }
                $attachment->delete();
            }

            $invoice->forceDelete();
            return redirect()->route('deffered_invoices.trash')->with('success', _lang('Deleted Successfully'));
        } else {
            return redirect()->route('deffered_invoices.trash')->with('error', _lang('Something going wrong, Please try again'));
        }
    }

    public function bulk_permanent_destroy(Request $request)
    {
        foreach ($request->ids as $id) {
            $invoice = Invoice::onlyTrashed()->find($id);
            if ($invoice) {
                $invoice->items()->forceDelete();
                // deffered payments
                $defferedPayments = DefferedPayment::onlyTrashed()->where('invoice_id', $id)->get();
                foreach ($defferedPayments as $defferedPayment) {
                    $defferedPayment->forceDelete();
                }

                // transactions
                $transactions = Transaction::onlyTrashed()->where('ref_id', $invoice->id)
                    ->where(function ($query) {
                        $query->where('ref_type', 'd invoice')
                            ->orWhere('ref_type', 'd invoice tax')
                            ->orWhere('ref_type', 'd invoice payment')
                            ->orWhere('ref_type', 'd invoice income');
                    })
                    ->get();
                foreach ($transactions as $transaction) {
                    $transaction->forceDelete();
                }
                // delete attachments
                $attachments = Attachment::where('ref_id', $invoice->id)->where('ref_type', 'invoice')->get();
                foreach ($attachments as $attachment) {
                    $filePath = public_path($attachment->path);
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                    $attachment->delete();
                }
                $invoice->forceDelete();
            }
        }
        return redirect()->route('deffered_invoices.trash')->with('success', _lang('Deleted Successfully'));
    }
    
    public function restore($id)
    {
        $invoice = Invoice::onlyTrashed()->find($id);
        if ($invoice) {
            $invoice->items()->restore();
            // deffered payments
            $defferedPayments = DefferedPayment::onlyTrashed()->where('invoice_id', $id)->get();
            foreach ($defferedPayments as $defferedPayment) {
                $defferedPayment->restore();
            }

            // transactions
            $transactions = Transaction::onlyTrashed()->where('ref_id', $invoice->id)
                ->where(function ($query) {
                    $query->where('ref_type', 'd invoice')
                        ->orWhere('ref_type', 'd invoice tax')
                        ->orWhere('ref_type', 'd invoice payment')
                        ->orWhere('ref_type', 'd invoice income');
                })
                ->get();
            foreach ($transactions as $transaction) {
                $transaction->restore();
            }

            $invoice->restore();
            return redirect()->route('deffered_invoices.trash')->with('success', _lang('Restored Successfully'));
        } else {
            return redirect()->route('deffered_invoices.trash')->with('error', _lang('Something going wrong, Please try again'));
        }
    }

    public function bulk_restore(Request $request)
    {
        foreach ($request->ids as $id) {
            $invoice = Invoice::onlyTrashed()->find($id);
            if ($invoice) {
                $invoice->items()->restore();
                // deffered payments
                $defferedPayments = DefferedPayment::onlyTrashed()->where('invoice_id', $id)->get();
                foreach ($defferedPayments as $defferedPayment) {
                    $defferedPayment->restore();
                }

                // transactions
                $transactions = Transaction::onlyTrashed()->where('ref_id', $invoice->id)
                    ->where(function ($query) {
                        $query->where('ref_type', 'd invoice')
                            ->orWhere('ref_type', 'd invoice tax')
                            ->orWhere('ref_type', 'd invoice payment')
                            ->orWhere('ref_type', 'd invoice income');
                    })
                    ->get();
                foreach ($transactions as $transaction) {
                    $transaction->restore();
                }

                $invoice->restore();
            }
        }
        return redirect()->route('deffered_invoices.trash')->with('success', _lang('Restored Successfully'));
    }

    public function edit($id)
    {
        $invoice = Invoice::where('id', $id)->with('deffered_earnings', 'items', 'taxes')
        ->where('status', '!=', 2)
        ->first();

        if ($invoice == null) {
            return back()->with('error', _lang('This invoice is already paid'));
        }

        $theAttachments = Attachment::where('ref_id', $id)->where('ref_type', 'invoice')->get();
        $customers = Customer::all();
        $currencies = Currency::all();
        $products = Product::all();
        $taxes = Tax::all();
        $familySizes = InsuranceFamilySize::all();
        $benefits = InsuranceBenefit::all();
        $decimalPlace = get_business_option('decimal_place', 2);
        $dateFormat = get_business_option('date_format', 'Y-m-d');
        $taxIds = $invoice->taxes
            ->pluck('tax_id')
            ->map(fn($id) => (string) $id)
            ->toArray();

        return Inertia::render('Backend/User/Invoice/deffered/Edit', [
            'invoice' => $invoice,
            'theAttachments' => $theAttachments,
            'customers' => $customers,
            'currencies' => $currencies,
            'products' => $products,
            'taxes' => $taxes,
            'taxIds' => $taxIds,
            'decimalPlace' => $decimalPlace,
            'familySizes' => $familySizes,
            'benefits' => $benefits,
            'dateFormat' => $dateFormat
        ]);
    }

    public function get_invoices(Request $request)
    {
        return Customer::where('id', $request->id)
            ->with(['invoices' => function ($query) {
                $query->where('status', '!=', 2)
                    ->where('is_deffered', 1)
                    ->with('deffered_payments');
            }])
            ->first();
    }

    public function update(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'customer_id'    => 'required',
            'title'          => 'required',
            'deffered_start' => 'required|date',
            'deffered_end'   => 'required|after_or_equal:deffered_start',
            'product_id'     => 'required',
            'template'       => 'required',
            'currency'       => 'required',
            'invoice_category' => 'required',
            'invoice_date'   => 'required|date',
            'due_date'       => 'required|after_or_equal:invoice_date',
            'earnings'  => 'required',
        ], [
            'product_id.required' => _lang('You must add at least one item'),
        ]);

        if ($validator->fails()) {
			return redirect()->route('deffered_invoices.edit', $id)
				->withErrors($validator)
				->withInput();
        }

        $invoice = Invoice::findOrFail($id);

        // Recognized revenue posts must not be rewritten — editing would corrupt Unearned/AR vs income.
        if (DefferedEarning::where('invoice_id', $invoice->id)->where('status', 1)->exists()) {
            return redirect()
                ->route('deffered_invoices.edit', $id)
                ->with('error', _lang('This deferred invoice has recognized revenue and cannot be edited. Reverse recognition before making changes.'));
        }

        DB::beginTransaction();

        $this->ensureDefaultAccounts($request);

        $summary = $this->calculateTotal($request);

        $currentTime = Carbon::now();
        $invoice->customer_id     = $request->input('customer_id');
        $invoice->title           = $request->input('title');
        $invoice->invoice_date    = Carbon::parse($request->input('invoice_date'))->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $invoice->due_date        = Carbon::parse($request->input('due_date'))->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $invoice->order_number    = $request->input('order_number');
        $invoice->sub_total       = $summary['subTotal'];
        $invoice->grand_total     = $summary['grandTotal'];
        $invoice->currency        = $request['currency'];
        $invoice->converted_total = $request->input('converted_total');
        $invoice->exchange_rate   = Currency::where('name', $request->currency)->first()->exchange_rate;
        $invoice->discount        = $summary['discountAmount'];
        $invoice->discount_type   = $request->input('discount_type');
        $invoice->discount_value  = $request->input('discount_value');
        $invoice->template_type   = is_numeric($request->template) ? 1 : 0;
        $invoice->template        = $request->input('template');
        $invoice->note            = $request->input('note');
        $invoice->footer          = $request->input('footer');
        // deffered invoice
        $invoice->invoice_category = $request->input('invoice_category');
        $invoice->is_deffered     = 1;
        $invoice->deffered_start  = Carbon::parse($request->input('deffered_start'))->format('Y-m-d');
        $invoice->deffered_end    = Carbon::parse($request->input('deffered_end'))->format('Y-m-d');
        $invoice->active_days     = $request->input('active_days');
        $invoice->cost_per_day    = $request->input('cost_per_day');
        $invoice->save();

        // delete old attachments
        $attachments = Attachment::where('ref_id', $invoice->id)->where('ref_type', 'invoice')->get(); // Get attachments from the database

        if (isset($request->attachments)) {
            foreach ($attachments as $attachment) {
                if (!in_array($attachment->path, $request->attachments)) {
                    $filePath = public_path($attachment->path);
                    if (file_exists($filePath)) {
                        unlink($filePath); // Delete the file
                    }
                    $attachment->delete(); // Delete the database record
                }
            }
        }

        // if attachments then upload
        if (isset($request->attachments) && $request->attachments != null) {
            for ($i = 0; $i < count($request->attachments); $i++) {
                $theFile = $request->file("attachments.$i");
                if ($theFile == null) {
                    continue;
                }
                app(\App\Services\AttachmentStorageService::class)->storeUploadedFile(
                    $theFile,
                    'invoice',
                    $invoice->id,
                    $request->attachments[$i]->getClientOriginalName(),
                    $request
                );
            }
        }

        $this->syncPendingDefferedEarnings($request, $invoice);
        $this->syncPendingDefferedPayments($request, $invoice, (float) $summary['grandTotal']);

        // if ($request->deductions['amount'][0] != null) {
        //     $deductions = DefferedDeduction::where('invoice_id', $invoice->id)->get();

        //     foreach ($deductions as $deduction) {
        //         $deduction->delete();
        //     }

        //     $invoice->grand_total = $invoice->grand_total - array_sum($request->deductions['amount']);
        //     $invoice->converted_total = convert_currency($request->currency, $request->activeBusiness->currency, $invoice->grand_total);
        //     $invoice->save();

        //     foreach ($request->deductions['amount'] as $key => $amount) {
        //         $defferedDeduction = new DefferedDeduction();
        //         $defferedDeduction->invoice_id = $invoice->id;
        //         $defferedDeduction->amount = $amount;
        //         $defferedDeduction->description = $request->deductions['description'][$key];
        //         $defferedDeduction->save();
        //     }
        // }

        // if ($request->additions['amount'][0] != null) {
        //     $additions = DefferedAddition::where('invoice_id', $invoice->id)->get();

        //     foreach ($additions as $addition) {
        //         $addition->delete();
        //     }

        //     $invoice->grand_total = $invoice->grand_total + array_sum($request->additions['amount']);
        //     $invoice->converted_total = convert_currency($request->currency, $request->activeBusiness->currency, $invoice->grand_total);
        //     $invoice->save();

        //     foreach ($request->additions['amount'] as $key => $amount) {
        //         $defferedAddition = new DefferedAddition();
        //         $defferedAddition->invoice_id = $invoice->id;
        //         $defferedAddition->amount = $amount;
        //         $defferedAddition->description = $request->additions['description'][$key];
        //         $defferedAddition->save();
        //     }
        // }

        //Update Invoice item
        foreach ($invoice->items as $invoice_item) {
            $product = $invoice_item->product;
            if ($product->type == 'product' && $product->stock_management == 1) {
                $product->stock = $product->stock + $invoice_item->quantity;
                $product->save();
            }

            if ($invoice_item->taxes) {
                $invoice_item->taxes()->forceDelete();

                $transaction = Transaction::where('ref_id', $invoice->id)->where('ref_type', 'd invoice tax')
                    ->get();

                foreach ($transaction as $t) {
                    $t->forceDelete();
                }
            }

            $invoice_item->forceDelete();

            $transaction = Transaction::where('ref_id', $invoice->id)->where('ref_type', 'd invoice')
                ->where('account_id', $product->income_account_id)
                ->first();

            if ($transaction != null) {
                $transaction->forceDelete();
            }

            if ($product->stock_management == 1) {
                $transaction = Transaction::where('ref_id', $invoice->id)->where('ref_type', 'd invoice')
                    ->where('account_id', get_account('Inventory')->id)
                    ->first();

                if ($transaction != null) {
                    $transaction->forceDelete();
                }
            }

            if ($product->allow_for_purchasing == 1) {
                $transaction = Transaction::where('ref_id', $invoice->id)->where('ref_type', 'd invoice')
                    ->where('account_id', $product->expense_account_id)
                    ->first();

                if ($transaction != null) {
                    $transaction->forceDelete();
                }
            }
        }

        for ($i = 0; $i < count($request->product_id); $i++) {
            $invoiceItem = $invoice->items()->save(new InvoiceItem([
                'invoice_id'   => $invoice->id,
                'product_id'   => $request->product_id[$i],
                'product_name' => $request->product_name[$i] ?? optional(Product::find($request->product_id[$i]))->name,
                'description'  => $request->description[$i] ?? null,
                'sum_insured'  => $request->sum_insured[$i] ?? null,
                'benefits'     => $request->benefits[$i] ?? null,
                'family_size'  => $request->family_size[$i] ?? null,
                'quantity'     => $request->quantity[$i],
                'unit_cost'    => $request->unit_cost[$i],
                'sub_total'    => ($request->unit_cost[$i] * $request->quantity[$i]),
            ]));

            $product = Product::where('id', $request->product_id[$i])->first();

            if ($product->stock_management == 1) {
                $transaction              = new Transaction();
                $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                $transaction->account_id  = get_account('Inventory')->id;
                $transaction->dr_cr       = 'cr';
                $transaction->transaction_currency    = $request->currency;
                $transaction->currency_rate           = $invoice->exchange_rate;
                $transaction->base_currency_amount    = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity));
                $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity);
                $transaction->description = $invoiceItem->product_name . ' Sales #' . $invoiceItem->quantity;
                $transaction->ref_id      = $invoice->id;
                $transaction->ref_type    = 'd invoice';
                $transaction->customer_id = $invoice->customer_id;
                $transaction->save();
            }

            if ($product->allow_for_purchasing == 1) {
                $transaction              = new Transaction();
                $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                $transaction->account_id  = $product->expense_account_id;
                $transaction->dr_cr       = 'dr';
                $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity);
                $transaction->transaction_currency    = $request->currency;
                $transaction->currency_rate = $invoice->exchange_rate;
                $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $product->purchase_cost * $invoiceItem->quantity));
                $transaction->ref_type    = 'd invoice';
                $transaction->customer_id = $invoice->customer_id;
                $transaction->ref_id      = $invoice->id;
                $transaction->description = 'Deffered Invoice #' . $invoice->invoice_number;
                $transaction->save();
            }



            if (isset($request->taxes)) {
                foreach ($request->taxes as $taxId) {
                    $tax = Tax::find($taxId);

                    $invoiceItem->taxes()->save(new InvoiceItemTax([
                        'invoice_id' => $invoice->id,
                        'tax_id'     => $taxId,
                        'name'       => $tax->name . ' ' . $tax->rate . ' %',
                        'amount'     => ($invoiceItem->sub_total / 100) * $tax->rate,
                    ]));

                    $transaction              = new Transaction();
                    $transaction->trans_date  = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
                    $transaction->account_id  = $tax->account_id;
                    $transaction->dr_cr       = 'cr';
                    $transaction->transaction_currency    = $request->currency;
                    $transaction->currency_rate = $invoice->exchange_rate;
                    $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, (($invoiceItem->sub_total / $invoice->exchange_rate) / 100) * $tax->rate));
                    $transaction->transaction_amount      = convert_currency($request->activeBusiness->currency, $request->currency, (($invoiceItem->sub_total / $invoice->exchange_rate) / 100) * $tax->rate);;
                    $transaction->description = _lang('Deffered Invoice Tax') . ' #' . $invoice->invoice_number;
                    $transaction->ref_id      = $invoice->id;
                    $transaction->ref_type    = 'd invoice tax';
                    $transaction->tax_id      = $taxId;
                    $transaction->save();
                }
            }

            //Update Stock
            $product = $invoiceItem->product;
            if ($product->type == 'product' && $product->stock_management == 1) {
                //Check Available Stock Quantity
                if ($product->stock < $request->quantity[$i]) {
                    DB::rollBack();
                    return back()->with('error', $product->name . ' ' . _lang('Stock is not available!'));
                }

                $product->stock = $product->stock - $request->quantity[$i];
                $product->save();
            }
        }

        $transaction = Transaction::firstOrNew([
            'ref_id' => $invoice->id,
            'ref_type' => 'd invoice',
            'account_id' => get_account('Unearned Revenue')->id,
        ]);
        $transaction->trans_date = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $transaction->dr_cr = 'cr';
        $transaction->transaction_currency = $request->currency;
        $transaction->currency_rate = $invoice->exchange_rate;
        $transaction->description = _lang('Deffered Invoice Liability') . ' #' . $invoice->invoice_number;
        $transaction->customer_id = $invoice->customer_id;
        $transaction->transaction_amount = convert_currency($request->activeBusiness->currency, $request->currency, $summary['subTotal']);
        $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['subTotal']));
        $transaction->save();

        $transaction = Transaction::firstOrNew([
            'ref_id' => $invoice->id,
            'ref_type' => 'd invoice',
            'account_id' => get_account('Accounts Receivable')->id,
        ]);
        $transaction->trans_date = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
        $transaction->dr_cr = 'dr';
        $transaction->transaction_currency = $request->currency;
        $transaction->currency_rate = $invoice->exchange_rate;
        $transaction->description = 'Deffered Invoice #' . $invoice->invoice_number;
        $transaction->customer_id = $invoice->customer_id;
        $transaction->transaction_amount = convert_currency($request->activeBusiness->currency, $request->currency, $summary['grandTotal']);
        $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['grandTotal']));
        $transaction->save();

        if ($request->input('discount_value') == 0) {
            $transaction = Transaction::where('ref_id', $invoice->id)->where('ref_type', 'd invoice')
                ->where('account_id', get_account('Sales Discount Allowed')->id)
                ->get();
            foreach ($transaction as $discountTransaction) {
                $discountTransaction->forceDelete();
            }
        }

        if ($request->input('discount_value') > 0) {
            $transaction = Transaction::firstOrNew([
                'ref_id' => $invoice->id,
                'ref_type' => 'd invoice',
                'account_id' => get_account('Sales Discount Allowed')->id,
            ]);
            $transaction->trans_date = Carbon::createFromFormat(get_date_format(), $invoice->invoice_date)->setTime($currentTime->hour, $currentTime->minute, $currentTime->second)->format('Y-m-d H:i:s');
            $transaction->dr_cr = 'dr';
            $transaction->transaction_amount = convert_currency($request->activeBusiness->currency, $request->currency, $summary['discountAmount']);
            $transaction->transaction_currency = $request->currency;
            $transaction->currency_rate = $invoice->exchange_rate;
            $transaction->base_currency_amount = convert_currency($request->currency, $request->activeBusiness->currency, convert_currency($request->activeBusiness->currency, $request->currency, $summary['discountAmount']));
            $transaction->description = _lang('Differed Invoice Discount') . ' #' . $invoice->invoice_number;
            $transaction->customer_id = $invoice->customer_id;
            $transaction->save();
        }

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Deffered Invoice Updated: ' . $invoice->title;
        $audit->save();

        DB::commit();

        return redirect()->route('deffered_invoices.show', $invoice->id)->with('success', _lang('Invoice Updated Successfully'));
    }

    public function send_email(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'email'   => 'required',
            'subject' => 'required',
            'message' => 'required',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->errors()->all());
        }

        $customMessage = [
            'subject' => $request->subject,
            'message' => $request->message,
        ];

        $defferedInvoice         = Invoice::find($id);
        $customer        = $defferedInvoice->customer;
        $customer->email = $request->email;

        try {
            Notification::send($customer, new SendDefferedInvoice($defferedInvoice, $customMessage, $request->template));
            $defferedInvoice->email_send    = 1;
            $defferedInvoice->email_send_at = now();
            $defferedInvoice->save();
            return redirect()->back()->with('success', _lang('Email has been sent'));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        // audit log
        $audit = new AuditLog();
        $audit->date_changed = date('Y-m-d H:i:s');
        $audit->changed_by = auth()->user()->id;
        $audit->event = 'Sent Deffered Invoice ' . $defferedInvoice->invoice_number . ' to ' . $customer->email;
        $audit->save();
    }

    /**
     * Preview Public Invoice
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show_public_deffered_invoice($short_code)
    {
        $defferedInvoice   = Invoice::withoutGlobalScopes()->with(['customer', 'business', 'items', 'taxes'])
            ->where('short_code', $short_code)
            ->first();

        $request = request();
        // add activeBusiness object to request
        $request->merge(['activeBusiness' => $defferedInvoice->business]);

        return Inertia::render('Backend/User/Invoice/deffered/PublicView', [
            'defferedInvoice' => $defferedInvoice,
        ]);
    }

    /**
     * Preview Private Invoice
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $invoice = Invoice::with([
            'business',
            'business.systemSettings',
            'business.bank_accounts',
            'items',
            'deffered_earnings',
            'customer',
            'taxes',
            'createdBy',
        ])->find($id);

        $attachments = Attachment::where('ref_id', $id)
            ->where('ref_type', 'invoice')
            ->get();

        $decimalPlaces = get_business_option('decimal_places', 2);
        $email_templates = EmailTemplate::whereIn('slug', ['NEW_DEFFERED_INVOICE_CREATED'])
            ->where('email_status', 1)
            ->get();

        return Inertia::render('Backend/User/Invoice/deffered/View', [
            'invoice' => $invoice,
            'attachments' => $attachments,
            'decimalPlaces' => $decimalPlaces,
            'email_templates' => $email_templates
        ]);
    }

    public function pdf($id)
    {
        $invoice = Invoice::with([
            'business',
            'business.systemSettings',
            'business.bank_accounts',
            'items',
            'taxes',
            'customer',
            'createdBy',
        ])->find($id);
        return pdf()
        ->view('backend.user.pdf.deffered-invoice', compact('invoice'))
        ->name('deffered-invoice-' . $invoice->invoice_number . '.pdf')
        ->download();
    }

    public function deffered_invoices_filter(Request $request)
    {
        $from =  explode('to', $request->date_range)[0] ?? '';
        $to = explode('to', $request->date_range)[1] ?? '';

        $query = Invoice::select('invoices.*')
            ->with('customer')
            ->where('is_recurring', 0)
            ->where('is_deffered', 1);

        if ($request->customer_id != '') {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->status != '') {
            if ($request->status == 1) {
                $query->where('deffered_end', '>=', Carbon::now()->format('Y-m-d'));
            } else {
                $query->where('deffered_end', '<', Carbon::now()->format('Y-m-d'));
            }
        }

        if ($from != '' && $to != '') {
            $query->whereDate('invoice_date', '>=', Carbon::parse($from)->format('Y-m-d'))
                ->whereDate('due_date', '<=', Carbon::parse($to)->format('Y-m-d'));
        }

        $invoices = $query->get();

        $status = $request->status;
        $customer_id = $request->customer_id;
        $date_range = $request->date_range;

        return view('backend.user.invoice.deffered.list', compact('invoices', 'status', 'customer_id', 'date_range'));
    }
}
