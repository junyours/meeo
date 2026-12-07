<?php

namespace App\Http\Controllers;

use App\Models\Payments;
use App\Models\Rented;
use App\Models\VendorDetails;
use App\Services\StallRateHistoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorPaymentController extends Controller
{
    protected $rateHistoryService;

    public function __construct(StallRateHistoryService $rateHistoryService)
    {
        $this->rateHistoryService = $rateHistoryService;
    }

    /**
     * Get all vendors with their rented stalls and payment information
     */
    public function index()
    {
        $today = now();
        $currentYear = $today->year;
        $yearStart = Carbon::create($currentYear, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($currentYear, 12, 31)->endOfDay();

        $vendors = VendorDetails::query()
            ->select('id', 'first_name', 'last_name', 'contact_number', 'status')
            ->with([
                'rented' => function ($rentalQuery) use ($yearStart, $yearEnd) {
                    $rentalQuery->select(
                        'id',
                        'vendor_id',
                        'stall_id',
                        'status',
                        'daily_rent',
                        'monthly_rent',
                        'missed_days',
                        'remaining_balance',
                        'next_due_date',
                        'created_at',
                        'updated_at'
                    )->with([
                        'stall' => function ($stallQuery) {
                            $stallQuery->select(
                                'id',
                                'section_id',
                                'stall_number',
                                'status',
                                'is_monthly',
                                'daily_rate',
                                'monthly_rate',
                                'annual_rate'
                            )->with(['section' => function ($sectionQuery) {
                                $sectionQuery->select(
                                    'id',
                                    'name',
                                    'rate_type',
                                    'rate',
                                    'daily_rate',
                                    'monthly_rate'
                                );
                            }]);
                        },
                        'payments' => function ($paymentQuery) use ($yearStart, $yearEnd) {
                            $paymentQuery->select(
                                'id',
                                'rented_id',
                                'payment_date',
                                'status',
                                'amount'
                            )->with('allocations')->whereBetween('payment_date', [$yearStart, $yearEnd]);
                        },
                    ]);
                },
            ])
            ->where(function ($query) {
                $query->where('status', 'active')
                    ->orWhereHas('rented', function ($rentalQuery) {
                        $rentalQuery->where('status', 'unoccupied')
                            ->where('remaining_balance', '>', 0);
                    });
            })
            ->orderBy('first_name')
            ->get();

        $data = $vendors->map(function ($vendor) use ($today, $currentYear) {

            $rentals = $vendor->rented->filter(function ($rental) {
                if (! $rental->stall) {
                    return false;
                }

                if ($rental->status === 'unoccupied') {
                    return (float) ($rental->remaining_balance ?? 0) > 0;
                }

                return $rental->stall->status !== 'vacant';
            });

            $mappedRentals = $rentals->map(function ($rental) use ($today, $currentYear) {

                $dailyRent = (float) ($rental->daily_rent ?? 0);
                $monthlyRent = (float) ($rental->monthly_rent ?? 0);
                $dbMissedDays = (int) ($rental->missed_days ?? 0);

                // Check if stall is monthly
                $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

                // ✅ Compute missed days: DB value first, else calculate from next_due_date
                if ($dbMissedDays > 0) {
                    $missedDays = $dbMissedDays;
                } elseif ($rental->next_due_date) {
                    $nextDueDate = Carbon::parse($rental->next_due_date);
                    $missedDays = $today->gt($nextDueDate) ? $today->diffInDays($nextDueDate) : 0;
                } else {
                    $missedDays = 0;
                }

                // ✅ Check if paid today
                $paidToday = $rental->payments
                    ->whereBetween('payment_date', [
                        $today->copy()->startOfDay(),
                        $today->copy()->endOfDay(),
                    ])
                    ->isNotEmpty();

                // ✅ Remaining balance calculation
                $isUnoccupied = $rental->status === 'unoccupied';
                $remainingBalance = ($rental->remaining_balance !== null && $rental->remaining_balance > 0)
                ? (float) $rental->remaining_balance
                : ($missedDays * ($isMonthlyStall ? $monthlyRent : $dailyRent));

                // ✅ Calculate monthly balances for current year
                $monthlyBalances = $isUnoccupied
                    ? []
                    : $this->calculateMonthlyBalancesForRentalOptimized($rental, $currentYear);

                return [
                    'rental_id' => $rental->id,
                    'stall_number' => $rental->stall->stall_number,
                    'section_name' => $rental->stall->section->name ?? 'N/A',
                    'daily_rent' => $isMonthlyStall ? 0 : $dailyRent, // Set daily rent to 0 for monthly stalls
                    'monthly_rent' => $isMonthlyStall ? ($monthlyRent ?: $rental->stall->monthly_rate) : $monthlyRent,
                    'status' => $rental->status,
                    'is_unoccupied' => $isUnoccupied,
                    'missed_days' => $isMonthlyStall && ! $isUnoccupied ? 0 : $missedDays,
                    'remaining_balance' => $remainingBalance,
                    'paid_today' => $isUnoccupied ? false : $paidToday,
                    'next_due_date' => $rental->next_due_date,
                    'monthly_balances' => $monthlyBalances,
                    'is_monthly' => $isMonthlyStall, // Add this flag for frontend
                ];
            });

            // ✅ Calculate monthly balances for all rentals
            // Rental balances already include the historical rate calculation. Aggregate them
            // directly instead of recalculating every rental day a second time.
            $vendorMonthlyBalances = $this->calculateVendorMonthlyBalancesFallback($mappedRentals, $currentYear);

            return [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
                'contact_number' => $vendor->contact_number,
                'status' => $vendor->status,
                'total_stalls' => $mappedRentals->where('is_unoccupied', false)->count(),
                'rentals' => array_values($mappedRentals->toArray()),
                'total_remaining_balance' => $mappedRentals->sum('remaining_balance'),
                'paid_today_count' => $mappedRentals->where('is_unoccupied', false)->where('paid_today', true)->count(),
                'monthly_balances' => $vendorMonthlyBalances,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Get payment history for a specific vendor
     */
    public function getPaymentHistory($vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);
        $payments = Payments::with(['rented.stall.section'])
            ->where(function ($query) use ($vendor) {
                $query->where('vendor_id', $vendor->id)
                    ->orWhereHas('rented', function ($rentalQuery) use ($vendor) {
                        $rentalQuery->where('vendor_id', $vendor->id);
                    });
            })
            ->orderByDesc('payment_date')
            ->get()
            ->map(function ($payment) {
                return [
                    'id' => $payment->id,
                    'payment_date' => $payment->payment_date,
                    'amount' => $payment->amount,
                    'electricity_amount' => $payment->electricity_amount,
                    'payment_type' => $payment->payment_type,
                    'missed_days' => $payment->missed_days,
                    'advance_days' => $payment->advance_days,
                    'status' => $payment->status,
                    'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                    'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                    'daily_rent' => $payment->rented?->daily_rent ?? 0,
                ];
            });

        return response()->json([
            'success' => true,
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
                'contact_number' => $vendor->contact_number,
                'email' => $vendor->email,
            ],
            'payments' => $payments,
        ]);
    }

    /**
     * Bulk payment processing for vendor
     */
    public function bulkPayment(Request $request, $vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);

        $request->validate([
            'rental_ids' => 'required|array',
            'rental_ids.*' => 'exists:rented,id',
            'amounts' => 'required|array',
            'amounts.*' => 'required|numeric|min:0|max:99999999.99',
            'electricity_amounts' => 'nullable|array',
            'electricity_amounts.*' => 'nullable|numeric|min:0|max:99999999.99',
            'payment_types' => 'required|array',
            'payment_types.*' => 'required|in:partial,fully paid,advance,daily',
            'advance_days' => 'nullable|array',
            'advance_days.*' => 'nullable|integer|min:0',
            'or_number' => 'required|string|max:50',
            'payment_date' => 'required|date|before_or_equal:today',
        ]);

        $rentalIds = $request->input('rental_ids');
        $amounts = $request->input('amounts');
        $electricityAmounts = array_values($request->input('electricity_amounts') ?? []);
        $paymentTypes = $request->input('payment_types');
        $advanceDays = array_values($request->input('advance_days') ?? []);
        $paymentDate = Carbon::parse($request->input('payment_date'));
        $now = now();
        $orNumber = $request->input('or_number');
        $rentals = Rented::with(['vendor', 'stall', 'payments'])
            ->whereIn('id', $rentalIds)
            ->get()
            ->keyBy('id');
        $results = [];

        if (count($rentalIds) !== count($amounts)
            || count($rentalIds) !== count($paymentTypes)
            || ($electricityAmounts !== [] && count($rentalIds) !== count($electricityAmounts))
            || ($advanceDays !== [] && count($rentalIds) !== count($advanceDays))) {
            return response()->json([
                'success' => false,
                'message' => 'Each selected stall must have matching payment details.',
            ], 422);
        }

        foreach ($rentalIds as $index => $rentalId) {
            $amount = (float) $amounts[$index];
            $electricityAmount = (float) ($electricityAmounts[$index] ?? 0);

            if ($amount + $electricityAmount < 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "amounts.{$index}" => 'Rent and electricity must total at least 1.',
                ]);
            }
        }

        foreach ($rentalIds as $index => $rentalId) {
            $amount = $amounts[$index];
            $paymentType = $paymentTypes[$index];
            $frontendAdvanceDays = $advanceDays[$index] ?? null;
            $electricityAmount = $electricityAmounts[$index] ?? 0;
            $rental = $rentals->get($rentalId);

            if (! $rental) {
                abort(404);
            }

            if ($rental->vendor_id !== $vendor->id) {
                $results[] = [
                    'rental_id' => $rentalId,
                    'success' => false,
                    'message' => 'This rental does not belong to the specified vendor.',
                ];

                continue;
            }

            // Check if stall has active advance payment
            if ($rental->status === 'advance' && $rental->next_due_date) {
                $nextDueDate = Carbon::parse($rental->next_due_date);

                // If next due date is after today, advance is still active
                if ($nextDueDate->gt($now)) {
                    $results[] = [
                        'rental_id' => $rentalId,
                        'success' => false,
                        'message' => "This stall has an active advance payment and cannot be paid until {$nextDueDate->toDateString()}. Next due date: {$nextDueDate->toDateString()}.",
                    ];

                    continue;
                }
            }

            // Process payment using frontend advance days if provided
            $result = $this->processPaymentForRental(
                $rental,
                $amount,
                $paymentType,
                $paymentDate,
                $frontendAdvanceDays,
                $orNumber,
                $electricityAmount
            );
            $results[] = $result;
        }

        return response()->json([
            'success' => true,
            'message' => 'Bulk payment processing completed.',
            'results' => $results,
        ]);
    }

    public function storeMultiplePayments(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|exists:vendor_details,id',
            'rental_ids' => 'required|array|min:1',
            'rental_ids.*' => 'required|integer|distinct',
            'payments' => 'required|array|min:1',
            'payments.*.payment_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'payments.*.or_number' => 'required|string|max:50',
            'payments.*.amount' => 'required|numeric|min:0|max:99999999.99',
            'payments.*.electricity_amount' => 'nullable|numeric|min:0|max:99999999.99',
        ]);

        foreach ($request->input('payments') as $index => $payment) {
            $amount = (float) ($payment['amount'] ?? 0);
            $electricityAmount = (float) ($payment['electricity_amount'] ?? 0);

            if ($amount + $electricityAmount < 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "payments.{$index}.amount" => 'Rent and electricity must total at least 1.',
                ]);
            }
        }

        if (! auth()->check()) {
            abort(403, 'You are not authorized to create vendor payments.');
        }

        $vendorId = (int) $request->input('vendor_id');
        $vendor = VendorDetails::findOrFail($vendorId);
        $rentalIds = array_map('intval', $request->input('rental_ids'));
        $rentalsById = $vendor->rented()->whereIn('id', $rentalIds)->get()->keyBy('id');
        $selectedRentals = collect($rentalIds)
            ->map(fn ($rentalId) => $rentalsById->get($rentalId));

        if ($selectedRentals->contains(null) || $selectedRentals->contains(fn ($rental) => $rental->status === 'vacant')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'rental_ids' => 'Select active stalls belonging to this vendor.',
            ]);
        }

        $payments = $request->input('payments');

        $summary = [
            'imported' => 0,
            'skipped_duplicates' => 0,
        ];

        DB::transaction(function () use ($selectedRentals, $vendorId, $payments, &$summary) {
            foreach ($payments as $entry) {
                $paymentDate = trim((string) ($entry['payment_date'] ?? ''));
                $orNumber = trim((string) ($entry['or_number'] ?? ''));
                $amount = (float) ($entry['amount'] ?? 0);
                $electricityAmount = (float) ($entry['electricity_amount'] ?? 0);

                $duplicatePayment = Payments::where('vendor_id', $vendorId)
                    ->where(function ($query) use ($orNumber, $paymentDate, $amount, $electricityAmount) {
                        $query->whereRaw('LOWER(TRIM(or_number)) = ?', [strtolower(trim($orNumber))])
                            ->orWhere(function ($nestedQuery) use ($paymentDate, $amount, $electricityAmount) {
                                $nestedQuery->whereDate('payment_date', $paymentDate)
                                    ->where('amount', number_format($amount, 2, '.', ''))
                                    ->where('electricity_amount', number_format($electricityAmount, 2, '.', ''));
                            });
                    })
                    ->first();

                if ($duplicatePayment) {
                    $summary['skipped_duplicates']++;

                    continue;
                }

                $amountCents = (int) round($amount * 100);
                $baseCents = intdiv($amountCents, $selectedRentals->count());
                $remainingCents = $amountCents % $selectedRentals->count();
                $electricityCents = (int) round($electricityAmount * 100);
                $electricityBaseCents = intdiv($electricityCents, $selectedRentals->count());
                $electricityRemainingCents = $electricityCents % $selectedRentals->count();

                foreach ($selectedRentals->values() as $rentalIndex => $rental) {
                    $allocationCents = $baseCents + ($rentalIndex < $remainingCents ? 1 : 0);
                    $electricityAllocationCents = $electricityBaseCents
                        + ($rentalIndex < $electricityRemainingCents ? 1 : 0);
                    if ($allocationCents <= 0 && $electricityAllocationCents <= 0) {
                        continue;
                    }

                    Payments::create([
                        'rented_id' => $rental->id,
                        'vendor_id' => $vendorId,
                        'payment_type' => 'daily',
                        'amount' => number_format($allocationCents / 100, 2, '.', ''),
                        'electricity_amount' => number_format($electricityAllocationCents / 100, 2, '.', ''),
                        'or_number' => $orNumber,
                        'payment_date' => $paymentDate,
                        'missed_days' => 0,
                        'advance_days' => 0,
                        'status' => 'collected',
                    ]);
                    $summary['imported']++;
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Multiple payments saved successfully.',
            'summary' => $summary,
        ]);
    }

    /**
     * Get market collection report (daily or monthly)
     */
    public function getMarketCollectionReport(Request $request)
    {
        $request->validate([
            'type' => 'required|in:daily,monthly',
            'date' => 'nullable|date',
            'month' => 'nullable|date_format:Y-m',
            'year' => 'nullable|integer|min:2020|max:2030',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $type = $request->input('type');
        $date = $request->input('date');
        $month = $request->input('month');
        $year = $request->input('year');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        if ($type === 'daily') {
            // If date range is provided, get all payments for that range
            if ($startDate && $endDate) {
                return $this->getDailyReportByDateRange($startDate, $endDate);
            }
            // If month is provided for daily type, get all payments for that month
            elseif ($month) {
                return $this->getDailyReportByMonth($month);
            } else {
                return $this->getDailyReport($date);
            }
        } else {
            // For monthly type, if year is provided, get yearly summary
            if ($year) {
                return $this->getYearlyReport($year);
            } else {
                return $this->getMonthlyReport($month ?: date('Y-m'));
            }
        }
    }

    /**
     * Generate daily collection report by date range
     */
    private function getDailyReportByDateRange($startDate, $endDate)
    {
        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$start, $end])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'date_range' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'days_covered' => $start->diffInDays($end) + 1,
            ],
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily_range',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate yearly collection report (monthly totals from Jan to Dec)
     */
    private function getYearlyReport($year)
    {
        $startDate = Carbon::parse($year.'-01-01')->startOfYear();
        $endDate = Carbon::parse($year.'-12-31')->endOfYear();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        // Group by month and calculate totals for each month
        $monthlyTotals = [];
        $monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'];

        for ($i = 1; $i <= 12; $i++) {
            $monthDate = Carbon::create($year, $i, 1);
            $monthStart = $monthDate->copy()->startOfMonth();
            $monthEnd = $monthDate->copy()->endOfMonth();

            $monthPayments = $payments->filter(function ($payment) use ($monthStart, $monthEnd) {
                $paymentDate = Carbon::parse($payment->payment_date);

                return $paymentDate->between($monthStart, $monthEnd);
            });

            $monthlyTotals[] = [
                'month' => $monthNames[$i - 1],
                'month_number' => $i,
                'total_collections' => $monthPayments->sum('amount'),
                'total_transactions' => $monthPayments->count(),
                'payment_types' => [
                    'daily' => $monthPayments->where('payment_type', 'daily')->count(),
                    'partial' => $monthPayments->where('payment_type', 'partial')->count(),
                    'fully_paid' => $monthPayments->where('payment_type', 'fully paid')->count(),
                    'advance' => $monthPayments->where('payment_type', 'advance')->count(),
                ],
                'total_missed_days' => $monthPayments->sum('missed_days'),
                'total_advance_days' => $monthPayments->sum('advance_days'),
            ];
        }

        // Get all payment details for the year
        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'average_monthly_collection' => $payments->sum('amount') / 12,
            'highest_month' => collect($monthlyTotals)->max('total_collections'),
            'lowest_month' => collect($monthlyTotals)->min('total_collections'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'yearly',
            'year' => $year,
            'monthly_totals' => $monthlyTotals,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate daily collection report by month
     */
    private function getDailyReportByMonth($month)
    {
        $monthDate = Carbon::parse($month.'-01');
        $startDate = $monthDate->copy()->startOfMonth();
        $endDate = $monthDate->copy()->endOfMonth();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily',
            'month' => $month,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate daily collection report
     */
    private function getDailyReport($date)
    {
        $reportDate = Carbon::parse($date);

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereDate('payment_date', $reportDate)
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily',
            'date' => $date,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate monthly collection report
     */
    private function getMonthlyReport($month)
    {
        $monthDate = Carbon::parse($month.'-01');
        $startDate = $monthDate->copy()->startOfMonth();
        $endDate = $monthDate->copy()->endOfMonth();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        // Group by day for daily breakdown in monthly report
        $dailyBreakdown = $payments->groupBy(function ($payment) {
            return Carbon::parse($payment->payment_date)->format('Y-m-d');
        })->map(function ($dayPayments, $date) {
            return [
                'date' => $date,
                'total_collections' => $dayPayments->sum('amount'),
                'total_transactions' => $dayPayments->count(),
                'payment_types' => [
                    'daily' => $dayPayments->where('payment_type', 'daily')->count(),
                    'partial' => $dayPayments->where('payment_type', 'partial')->count(),
                    'fully_paid' => $dayPayments->where('payment_type', 'fully paid')->count(),
                    'advance' => $dayPayments->where('payment_type', 'advance')->count(),
                ],
            ];
        })->sortBy('date')->values();

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'average_daily_collection' => $payments->sum('amount') / $monthDate->daysInMonth,
        ];

        return response()->json([
            'success' => true,
            'type' => 'monthly',
            'month' => $month,
            'data' => $reportData,
            'daily_breakdown' => $dailyBreakdown,
            'summary' => $summary,
        ]);
    }

    /**
     * Process payment for a single rental (extracted from payMissedForRented)
     */
    public function processMobilePaymentForRental($rental, $amount, $paymentType, $paymentDate, $frontendAdvanceDays = null, $orNumber = null)
    {
        return $this->processPaymentForRental(
            $rental,
            $amount,
            $paymentType,
            $paymentDate,
            $frontendAdvanceDays,
            $orNumber
        );
    }

    private function processPaymentForRental($rental, $amount, $paymentType, $paymentDate, $frontendAdvanceDays = null, $orNumber = null, $electricityAmount = 0)
    {
        // Check if rental is unoccupied before processing payment
        if ($rental->status === 'unoccupied') {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Cannot process payment for unoccupied rental.',
            ];
        }

        if ((float) $amount <= 0 && (float) $electricityAmount > 0) {
            $payment = Payments::create([
                'rented_id' => $rental->id,
                'vendor_id' => $rental->vendor_id,
                'payment_type' => $paymentType,
                'amount' => 0,
                'electricity_amount' => $electricityAmount,
                'or_number' => $orNumber,
                'payment_date' => $paymentDate,
                'missed_days' => 0,
                'advance_days' => 0,
                'status' => 'collected',
            ]);

            return [
                'rental_id' => $rental->id,
                'success' => true,
                'message' => 'Electricity payment recorded successfully.',
                'payment' => $payment,
                'amount' => 0,
                'electricity_amount' => $electricityAmount,
                'or_number' => $orNumber,
                'missed_days_paid' => 0,
                'remaining_balance' => $rental->remaining_balance,
                'advance_days' => 0,
                'advance_until' => null,
            ];
        }

        // Check if stall is monthly
        $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

        $missedDays = (int) ($rental->missed_days ?? 0);
        $dailyRent = (float) ($rental->daily_rent ?? 0);
        $monthlyRent = (float) ($rental->monthly_rent ?? 0);
        if ($monthlyRent <= 0) {
            $monthlyRent = (float) ($rental->stall->monthly_rate ?? 0);
        }

        // For monthly stalls, daily rent should be 0 and we use monthly rent
        if ($isMonthlyStall) {
            $dailyRent = 0;
            $missedDays = 0; // Monthly stalls don't have missed days
        }

        if ($dailyRent <= 0 && ! $isMonthlyStall) {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Invalid daily rent for this rental.',
            ];
        }

        if ($isMonthlyStall && $monthlyRent <= 0) {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Invalid monthly rent for this monthly stall.',
            ];
        }

        $totalMissedAmount = $missedDays * $dailyRent;
        $effectiveRemaining = $rental->remaining_balance ?? $totalMissedAmount;

        $advanceDays = 0;
        $advanceUntil = null;
        $missedDaysPaid = 0;
        $missedDaysAfter = $missedDays;
        $reopened = false;

        if ($isMonthlyStall) {
            // Monthly stall logic - always treat as monthly payment
            $paymentType = 'monthly';
            $rental->last_payment_date = $paymentDate;

            // Set next due date to same day next month
            $nextDueDate = $paymentDate->copy()->addMonth();
            $rental->next_due_date = $nextDueDate->toDateString();
            $rental->status = 'occupied';

            // For monthly stalls, there's no missed days concept
            $missedDaysPaid = 0;
            $missedDaysAfter = 0;
            $rental->missed_days = 0;
            $rental->remaining_balance = 0;

        } elseif ($paymentType === 'daily') {
            // Daily payment - just record payment for today, don't deduct missed days
            $missedDaysPaid = 0;
            $missedDaysAfter = $missedDays; // Keep missed days unchanged
            $rental->last_payment_date = $paymentDate;
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            $rental->status = 'occupied';
        } elseif ($paymentType === 'partial') {
            // Partial payment - allow any amount
            $daysPaid = (int) floor($amount / $dailyRent);
            if ($daysPaid < 0) {
                $daysPaid = 0;
            }

            $daysPaid = min($daysPaid, $missedDays);
            $missedDaysPaid = $daysPaid;
            $missedDaysAfter = $missedDays - $daysPaid;

            // Calculate remaining balance after partial payment
            $remainingBalance = max(0, $effectiveRemaining - $amount);
            $rental->remaining_balance = $remainingBalance;

            // If no missed days left to pay, set status to occupied
            if ($missedDaysAfter <= 0) {
                $rental->status = 'occupied';
                $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            } else {
                $rental->status = 'partial';
            }

            $rental->last_payment_date = $paymentDate;
        } elseif ($paymentType === 'fully paid') {
            // Fully paid - covers all missed days + today (if not already paid)
            $missedDaysPaid = $missedDays;
            $missedDaysAfter = 0;
            $reopened = true;
            $rental->status = 'fully paid';
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
        } else {
            // Determine if today's rent is already covered
            $todayDue = 0;

            if (! $rental->last_payment_date ||
                $rental->last_payment_date->toDateString() !== $paymentDate->toDateString()) {
                $todayDue = $dailyRent;
            }

            $totalRequired = $effectiveRemaining + $todayDue;

            if ($amount < $totalRequired) {
                // Not enough to cover balance + today
                $daysPaid = (int) floor(($amount - $effectiveRemaining) / $dailyRent);
                $daysPaid = max(0, $daysPaid);
            }

            $missedDaysPaid = $missedDays;
            $missedDaysAfter = 0;

            // Use frontend advance days if provided, otherwise calculate
            if ($frontendAdvanceDays !== null && $paymentType === 'advance') {
                $advanceDays = (int) $frontendAdvanceDays;
            } else {
                $extraAmount = $amount - $totalRequired;
                if ($extraAmount > 0) {
                    $extraDays = (int) floor($extraAmount / $dailyRent);
                    if ($extraDays > 0) {
                        $advanceDays = $extraDays;
                    }
                }
            }

            if ($advanceDays > 0) {
                $paymentType = 'advance';
                $advanceUntil = $paymentDate->copy()->addDays($advanceDays)->toDateString();
                $rental->status = 'advance';
                $rental->next_due_date = $advanceUntil;
            } else {
                $rental->status = 'fully paid';
                $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            }
        }

        // Create payment record
        $payment = Payments::create([
            'rented_id' => $rental->id,
            'vendor_id' => $rental->vendor_id,
            'payment_type' => $paymentType,
            'amount' => $amount,
            'electricity_amount' => $electricityAmount,
            'or_number' => $orNumber,
            'payment_date' => $paymentDate,
            'missed_days' => $missedDaysPaid,
            'advance_days' => $advanceDays,
            'status' => 'collected',
        ]);

        // Update rental
        $rental->missed_days = $missedDaysAfter;
        $rental->remaining_balance = $missedDaysAfter * $dailyRent;
        $rental->last_payment_date = $paymentDate;

        if ($missedDaysAfter === 0 && ! $advanceDays && ! $isMonthlyStall) {
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
        }

        $rental->save();

        // Update stall status if needed
        $stall = $rental->stall;
        if ($reopened && in_array($stall->status, ['missed', 'temp_closed'])) {
            $stall->status = 'occupied';
            $stall->save();
        }

        return [
            'rental_id' => $rental->id,
            'success' => true,
            'message' => 'Payment processed successfully.',
            'payment' => $payment,
            'amount' => $amount,
            'or_number' => $orNumber,
            'missed_days_paid' => $missedDaysPaid,
            'remaining_balance' => $rental->remaining_balance,
            'advance_days' => $advanceDays,
            'advance_until' => $advanceUntil,
        ];
    }

    /**
     * Calculate monthly balances for a specific rental using pre-fetched historical rates (OPTIMIZED VERSION)
     */
    private function getAmountAppliedToMonth($payment, $year, $month): float
    {
        if ($payment->payment_type === 'unapplied') {
            return 0.0;
        }

        $allocations = $payment->allocations;
        if ($allocations->isNotEmpty()) {
            return (float) $allocations
                ->where('applied_year', (int) $year)
                ->where('applied_month', (int) $month)
                ->sum('amount');
        }

        $paymentDate = Carbon::parse($payment->payment_date);

        return $paymentDate->year === (int) $year && $paymentDate->month === (int) $month
            ? (float) $payment->amount
            : 0.0;
    }

    private function calculateMonthlyBalancesForRentalOptimized($rental, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthlyBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        $paymentsByMonth = collect();
        foreach ($rental->payments->where('status', 'collected') as $payment) {
            if ($payment->payment_type === 'unapplied') {
                continue;
            }

            $allocations = $payment->allocations;
            if ($allocations->isNotEmpty()) {
                foreach ($allocations->where('applied_year', $year) as $allocation) {
                    $monthIndex = (int) $allocation->applied_month - 1;
                    $paymentsByMonth[$monthIndex] = ($paymentsByMonth[$monthIndex] ?? collect())->push((object) [
                        'payment_id' => $payment->id,
                        'amount' => (float) $allocation->amount,
                    ]);
                }

                continue;
            }

            $paymentDate = Carbon::parse($payment->payment_date);
            if ($paymentDate->year === (int) $year) {
                $monthIndex = $paymentDate->month - 1;
                $paymentsByMonth[$monthIndex] = ($paymentsByMonth[$monthIndex] ?? collect())->push((object) [
                    'payment_id' => $payment->id,
                    'amount' => (float) $payment->amount,
                ]);
            }
        }

        $paymentIdsByMonth = $paymentsByMonth->map(function ($monthPayments) {
            return $monthPayments->first()->payment_id;
        });

        // Group by month for backward compatibility
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using pre-fetched historical rates
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonthOptimized($rental, $year, $targetMonth, $daysInMonths[$index]);

            $monthPayments = $paymentsByMonth->get($index, collect());

            $monthlyPayment = $monthPayments->sum('amount');

            // Calculate deposit (excess payment) - same logic as VendorAnalysisController
            $deposit = $monthlyPayment > $monthlyRate ? $monthlyPayment - $monthlyRate : 0;

            // If there's a deposit, the balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRate - $monthlyPayment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($monthlyPayment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRate, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $monthlyBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
                'payment_id' => $paymentIdsByMonth[$index] ?? null,
            ];
        }

        return $monthlyBalances;
    }

    /**
     * Calculate monthly rent from the rates effective on each active day.
     */
    private function calculateMonthlyRateForRentalInMonthOptimized($rental, $targetYear, $targetMonth, $daysInMonth)
    {
        $rentalStart = $rental->created_at->copy()->startOfDay();
        $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
        $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonth)->endOfDay();
        $rentalEnd = null;
        if ($rental->status === 'unoccupied' && $rental->updated_at) {
            $rentalEnd = $rental->updated_at->copy()->endOfDay();
        }

        if ($rentalStart->greaterThan($monthEnd) ||
            ($rentalEnd && $rentalEnd->lessThan($monthStart))) {
            return 0;
        }
        $monthlyRate = 0;
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
            if ($currentDay->lessThan($rentalStart) || ($rentalEnd && $currentDay->greaterThan($rentalEnd))) {
                continue;
            }

            $monthlyRate += $this->rateHistoryService->getDailyRentForRentalDate($rental, $currentDay);
        }

        return $monthlyRate;
    }

    private function calculateMonthlyBalancesForRental($rental, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthlyBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        // Check if stall is monthly
        $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

        // Get all individual payments for this rental in the current year
        $individualPayments = $rental->payments
            ->where('status', 'collected')
            ->filter(function ($payment) use ($year) {
                return \Carbon\Carbon::parse($payment->payment_date)->year == $year;
            })
            ->map(function ($payment) use ($rental, $daysInMonths) {
                // Calculate monthly rate using the same logic as VendorAnalysisController
                $paymentDate = \Carbon\Carbon::parse($payment->payment_date);
                $targetMonth = $paymentDate->month;
                $targetYear = $paymentDate->year;

                $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $targetYear, $targetMonth, $daysInMonths[$targetMonth - 1]);

                $deposit = max(0, $payment->amount - $monthlyRate);

                return [
                    'payment_id' => $payment->id,
                    'or_number' => $payment->or_number,
                    'payment_date' => $payment->payment_date,
                    'amount' => $payment->amount,
                    'monthly_rate' => (float) number_format($monthlyRate, 2, '.', ''),
                    'deposit' => (float) number_format($deposit, 2, '.', ''),
                    'month' => $paymentDate->format('M'),
                    'month_index' => $targetMonth - 1,
                ];
            })
            ->values();

        // Check which months have deposits based on total payments vs monthly rate
        $monthsWithDeposits = [];
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using day-by-day approach
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $year, $targetMonth, $daysInMonths[$index]);

            // Get total payments for this month
            $monthPayments = $rental->payments
                ->where('status', 'collected')
                ->filter(function ($payment) use ($year, $targetMonth) {
                    $paymentDate = \Carbon\Carbon::parse($payment->payment_date);

                    return $paymentDate->year == $year && $paymentDate->month == $targetMonth;
                });

            $totalMonthlyPayment = $monthPayments->sum('amount');
            $monthDeposit = max(0, $totalMonthlyPayment - $monthlyRate);

            if ($monthDeposit > 0) {
                $monthsWithDeposits[] = $index;
            }
        }

        // Group by month for backward compatibility
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using day-by-day approach
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $year, $targetMonth, $daysInMonths[$index]);

            // Get total payments for this month
            $monthPayments = $rental->payments
                ->where('status', 'collected')
                ->filter(function ($payment) use ($year, $targetMonth) {
                    $paymentDate = \Carbon\Carbon::parse($payment->payment_date);

                    return $paymentDate->year == $year && $paymentDate->month == $targetMonth;
                });

            $monthlyPayment = $monthPayments->sum('amount');

            // Calculate deposit (excess payment) - same logic as VendorAnalysisController
            $deposit = $monthlyPayment > $monthlyRate ? $monthlyPayment - $monthlyRate : 0;

            // If there's a deposit, the balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRate - $monthlyPayment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($monthlyPayment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRate, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $monthlyBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
                'payment_id' => null, // No single payment_id for monthly summary
                'or_number' => null,
                'payment_date' => null,
                'has_deposit' => in_array($index, $monthsWithDeposits), // Flag if month has any deposits
                'individual_payments' => in_array($index, $monthsWithDeposits) ?
                    $individualPayments->filter(function ($payment) use ($index) {
                        return $payment['month_index'] == $index;
                    })->values() : [], // Include all payments for months with deposits
            ];
        }

        return $monthlyBalances;
    }

    /**
     * Calculate monthly rate for a rental in a specific month using day-by-day approach (same as VendorAnalysisController)
     */
    private function calculateMonthlyRateForRentalInMonth($rental, $targetYear, $targetMonth, $daysInMonth)
    {
        $rentalStart = $rental->created_at->copy()->startOfDay();
        $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
        $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonth)->endOfDay();
        $rentalEnd = null;
        if ($rental->status === 'unoccupied' && $rental->updated_at) {
            $rentalEnd = $rental->updated_at->copy()->endOfDay();
        }

        if ($rentalStart->greaterThan($monthEnd) ||
            ($rentalEnd && $rentalEnd->lessThan($monthStart))) {
            return 0;
        }

        $monthlyRate = 0;
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
            if ($currentDay->lessThan($rentalStart) || ($rentalEnd && $currentDay->greaterThan($rentalEnd))) {
                continue;
            }

            $monthlyRate += $this->rateHistoryService->getDailyRentForRentalDate($rental, $currentDay);
        }

        return $monthlyRate;
    }

    /**
     * Get the number of days in a specific month (handles leap years)
     */
    private function getDaysInMonth($year, $monthIndex)
    {
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        return $daysInMonths[$monthIndex];
    }

    public function getPriorYearBalances(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:1900|max:'.(now()->year - 1),
        ]);
        $year = (int) $validated['year'];

        $vendor = VendorDetails::with([
            'rented' => function ($rentalQuery) {
                $rentalQuery->with(['stall.section', 'payments.allocations'])->orderBy('id');
            },
        ])->findOrFail($vendorId);

        $rentalDetails = [];
        $monthTotals = array_fill(0, 12, [
            'monthly_rate' => 0.0,
            'payment' => 0.0,
            'balance' => 0.0,
        ]);

        foreach ($vendor->rented as $rental) {
            if (! $rental->stall) {
                continue;
            }

            $rentalMonthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $year);
            $rentalTotalBalance = 0.0;
            foreach ($rentalMonthlyBalances as $monthIndex => $monthBalance) {
                $monthTotals[$monthIndex]['monthly_rate'] += (float) $monthBalance['monthly_rate'];
                $monthTotals[$monthIndex]['payment'] += (float) $monthBalance['payment'];
                $monthBalanceAmount = max(0, (float) $monthBalance['balance']);
                $monthTotals[$monthIndex]['balance'] += $monthBalanceAmount;
                $rentalTotalBalance += $monthBalanceAmount;
            }

            $rentalDetails[] = [
                'rental_id' => $rental->id,
                'stall_number' => $rental->stall->stall_number,
                'section_name' => $rental->stall->section?->name ?? 'N/A',
                'status' => $rental->status,
                'monthly_balances' => $rentalMonthlyBalances,
                'total_balance' => round($rentalTotalBalance, 2),
            ];
        }

        $months = array_map(function ($monthIndex, $totals) {
            return [
                'month_index' => $monthIndex,
                'month' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][$monthIndex],
                'monthly_rate' => round($totals['monthly_rate'], 2),
                'payment' => round($totals['payment'], 2),
                'balance' => round($totals['balance'], 2),
            ];
        }, array_keys($monthTotals), array_values($monthTotals));

        return response()->json([
            'success' => true,
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
            ],
            'year' => $year,
            'months' => $months,
            'total_balance' => round(array_sum(array_column($months, 'balance')), 2),
            'rentals' => $rentalDetails,
        ]);
    }

    public function storePriorYearPayment(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'applied_year' => 'required|integer|min:1900',
            'rental_ids' => 'required|array|min:1',
            'rental_ids.*' => 'required|integer|distinct',
            'or_number' => 'required|string|max:50',
            'payment_date' => 'required|date|before_or_equal:today',
            'amount' => 'required|numeric|min:0.01|max:99999999.99',
        ]);

        $paymentDate = Carbon::parse($validated['payment_date']);
        $appliedYear = (int) $validated['applied_year'];
        if ($appliedYear >= $paymentDate->year) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'applied_year' => 'Choose a balance year earlier than the payment date year.',
            ]);
        }

        $monthIndexes = range(0, 11);
        $amountCents = (int) round((float) $validated['amount'] * 100);
        $rentalIds = array_map('intval', $validated['rental_ids']);

        $paymentResult = DB::transaction(function () use ($vendorId, $validated, $paymentDate, $appliedYear, $monthIndexes, $amountCents, $rentalIds) {
            $vendor = VendorDetails::findOrFail($vendorId);
            $rentals = Rented::with(['stall.section', 'payments.allocations'])
                ->where('vendor_id', $vendor->id)
                ->whereIn('id', $rentalIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rentals->count() !== count($rentalIds) || $rentals->contains(fn ($rental) => ! $rental->stall)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'rental_ids' => 'Select stalls belonging to this vendor.',
                ]);
            }

            $balancesByRental = [];
            $totalBalanceCents = 0;
            foreach ($rentals as $rental) {
                $monthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $appliedYear);
                $balancesByRental[$rental->id] = $monthlyBalances;
                foreach ($monthIndexes as $monthIndex) {
                    $totalBalanceCents += (int) round(
                        max(0, (float) $monthlyBalances[$monthIndex]['balance']) * 100
                    );
                }
            }

            if ($totalBalanceCents === 0) {
                Payments::create([
                    'rented_id' => $rentals->count() === 1 ? $rentals->first()->id : null,
                    'vendor_id' => $vendor->id,
                    'payment_type' => 'unapplied',
                    'amount' => number_format($amountCents / 100, 2, '.', ''),
                    'electricity_amount' => 0,
                    'or_number' => trim($validated['or_number']),
                    'payment_date' => $paymentDate->toDateString(),
                    'missed_days' => 0,
                    'advance_days' => 0,
                    'status' => 'collected',
                ]);

                return [
                    'unapplied' => true,
                    'allocations' => [],
                    'stall_numbers' => $rentals->map(fn ($rental) => $rental->stall->stall_number)->values()->all(),
                ];
            }

            if ($amountCents > $totalBalanceCents) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'amount' => 'The payment cannot exceed the selected stalls’ past-year balance.',
                ]);
            }

            $remainingCents = $amountCents;
            $allocationsByRental = [];
            foreach ($monthIndexes as $monthIndex) {
                if ($remainingCents <= 0) {
                    break;
                }

                foreach ($rentals as $rental) {
                    if ($remainingCents <= 0) {
                        break;
                    }

                    $balanceCents = (int) round(
                        max(0, (float) $balancesByRental[$rental->id][$monthIndex]['balance']) * 100
                    );
                    $allocatedCents = min($remainingCents, $balanceCents);
                    if ($allocatedCents > 0) {
                        $allocationsByRental[$rental->id][$monthIndex] = $allocatedCents;
                        $remainingCents -= $allocatedCents;
                    }
                }
            }

            if ($remainingCents > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'amount' => 'The payment exceeds the outstanding balance for the selected stalls.',
                ]);
            }

            $savedAllocations = [];
            foreach ($allocationsByRental as $rentalId => $monthAllocations) {
                $rental = $rentals->firstWhere('id', $rentalId);
                $payment = Payments::create([
                    'rented_id' => $rental->id,
                    'vendor_id' => $vendor->id,
                    'payment_type' => 'partial',
                    'amount' => number_format(array_sum($monthAllocations) / 100, 2, '.', ''),
                    'electricity_amount' => 0,
                    'or_number' => trim($validated['or_number']),
                    'payment_date' => $paymentDate->toDateString(),
                    'missed_days' => 0,
                    'advance_days' => 0,
                    'status' => 'collected',
                ]);

                foreach ($monthAllocations as $monthIndex => $allocatedCents) {
                    $payment->allocations()->create([
                        'applied_year' => $appliedYear,
                        'applied_month' => $monthIndex + 1,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ]);

                    $savedAllocations[] = [
                        'stall_number' => $rental->stall->stall_number,
                        'month' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][$monthIndex],
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ];
                }
            }

            return [
                'unapplied' => false,
                'allocations' => $savedAllocations,
                'stall_numbers' => $rentals->map(fn ($rental) => $rental->stall->stall_number)->values()->all(),
            ];
        });

        return response()->json([
            'success' => true,
            'message' => $paymentResult['unapplied']
                ? 'Payment recorded as an unallocated collection because no past-year balance was due.'
                : 'Past-year payment recorded successfully.',
            'payment_year' => $paymentDate->year,
            'applied_year' => $appliedYear,
            'amount' => number_format($amountCents / 100, 2, '.', ''),
            'unapplied' => $paymentResult['unapplied'],
            'stall_numbers' => $paymentResult['stall_numbers'],
            'allocations' => $paymentResult['allocations'],
        ]);
    }

    /**
     * Calculate aggregate monthly balances for all vendor rentals (same as VendorAnalysisController)
     */
    private function calculateVendorMonthlyBalances($mappedRentals, $year)
    {
        // Get vendor ID from first rental
        $vendorId = null;
        foreach ($mappedRentals as $rental) {
            if (isset($rental['rental_id'])) {
                $rentalModel = \App\Models\Rented::find($rental['rental_id']);
                if ($rentalModel) {
                    $vendorId = $rentalModel->vendor_id;
                    break;
                }
            }
        }

        if (! $vendorId) {
            // Fallback to original logic if vendor ID not found
            return $this->calculateVendorMonthlyBalancesFallback($mappedRentals, $year);
        }

        // Use the exact same logic as VendorAnalysisController
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        // Get monthly payments using the same method as VendorAnalysisController
        $monthlyPayments = $this->getMonthlyPaymentsForVendor($vendorId, $year);

        // Get all rented stalls for this vendor (same as VendorAnalysisController)
        $rentedStalls = \App\Models\Rented::with(['stall.section', 'payments'])
            ->where('vendor_id', $vendorId)
            ->where(function ($query) use ($year) {
                $query->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
                    ->orWhere(function ($subQuery) use ($year) {
                        $subQuery->where('status', 'unoccupied')
                            ->whereYear('created_at', '<=', $year)
                            ->where(function ($dateQuery) use ($year) {
                                $dateQuery->whereYear('created_at', $year)
                                    ->orWhereYear('updated_at', $year);
                            });
                    });
            })
            ->get();

        $vendorBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        foreach ($months as $index => $month) {
            $payment = $monthlyPayments[$index] ?? 0;

            // Calculate monthly rate using day-by-day approach (exact same as VendorAnalysisController)
            $monthlyRateForMonth = 0;
            $targetMonth = $index + 1;

            // Create an array to hold daily rates for each day of the month
            $dailyRates = [];
            for ($day = 1; $day <= $daysInMonths[$index]; $day++) {
                $dailyRates[$day] = 0;
            }

            // Calculate the daily rate for each day based on active stalls
            foreach ($rentedStalls as $rental) {
                $section = $rental->stall->section;
                $stall = $rental->stall;

                // Check if this rental was active during the target month
                $rentalStart = $rental->created_at->copy()->startOfDay();
                $monthStart = \Carbon\Carbon::createFromDate($year, $targetMonth, 1)->startOfDay();
                $monthEnd = \Carbon\Carbon::createFromDate($year, $targetMonth, $daysInMonths[$index])->endOfDay();

                // Check if rental became unoccupied during this month or before
                $rentalEnd = null;
                if ($rental->status === 'unoccupied' && $rental->updated_at) {
                    $rentalEnd = $rental->updated_at->copy()->endOfDay();
                }

                // Skip if rental wasn't active during this month at all
                if ($rentalStart->greaterThan($monthEnd) ||
                    ($rentalEnd && $rentalEnd->lessThan($monthStart))) {
                    continue;
                }

                // Use the same rate calculation logic as VendorAnalysisController
                $dailyRateToUse = 0;

                // Get historical rates (simplified for this context)
                $hasStallDailyRate = ! is_null($stall->daily_rate) && $stall->daily_rate > 0;
                $hasStallMonthlyRate = ! is_null($stall->monthly_rate) && $stall->monthly_rate > 0;

                // Check if stall is monthly
                $isMonthlyStall = $stall->is_monthly;

                if ($isMonthlyStall && $hasStallMonthlyRate) {
                    // For monthly stalls, use monthly rate directly
                    $dailyRateToUse = $stall->monthly_rate / $daysInMonths[$index];
                } elseif ($hasStallDailyRate && $hasStallMonthlyRate) {
                    if ($stall->is_monthly) {
                        $dailyRateToUse = $stall->monthly_rate / $daysInMonths[$index];
                    } elseif ($stall->stall_number == 16 && strtolower($section->name) === 'meat & fish') {
                        $dailyRateToUse = $stall->monthly_rate / $daysInMonths[$index];
                    } else {
                        $dailyRateToUse = $hasStallDailyRate ? $stall->daily_rate : $rental->daily_rent;
                    }
                } elseif ($section->rate_type === 'fixed') {
                    $dailyRateToUse = floatval($section->monthly_rate ?? 0) / $daysInMonths[$index];
                } else {
                    $dailyRateToUse = $hasStallDailyRate ? $stall->daily_rate : $rental->daily_rent;
                }

                // Add this stall's daily rate to each day it was active
                for ($day = 1; $day <= $daysInMonths[$index]; $day++) {
                    $currentDay = \Carbon\Carbon::createFromDate($year, $targetMonth, $day)->startOfDay();

                    // Check if this stall is active on this specific day
                    $isStallActiveOnDay = true;

                    if ($rentalStart->greaterThan($currentDay)) {
                        $isStallActiveOnDay = false;
                    }

                    if ($rentalEnd && $rentalEnd->lessThan($currentDay)) {
                        $isStallActiveOnDay = false;
                    }

                    if ($isStallActiveOnDay) {
                        $dailyRates[$day] += $dailyRateToUse;
                    }
                }
            }

            // Sum up all daily rates to get the monthly rate
            $monthlyRateForMonth = array_sum($dailyRates);

            // Calculate deposit (exact same as VendorAnalysisController)
            $deposit = $payment > $monthlyRateForMonth ? $payment - $monthlyRateForMonth : 0;

            // If there's a deposit, balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRateForMonth - $payment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($payment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRateForMonth, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $vendorBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
            ];
        }

        return $vendorBalances;
    }

    /**
     * Get monthly payments for vendor (same as VendorAnalysisController)
     */
    private function getMonthlyPaymentsForVendor($vendorId, $year = null)
    {
        $targetYear = $year ?? now()->year;

        $payments = \App\Models\Payments::where('vendor_id', $vendorId)
            ->whereIn('status', ['paid', 'collected'])
            ->where('payment_type', '!=', 'unapplied')
            ->where(function ($query) use ($targetYear) {
                $query->whereYear('payment_date', $targetYear)
                    ->orWhereHas('allocations', function ($allocationQuery) use ($targetYear) {
                        $allocationQuery->where('applied_year', $targetYear);
                    });
            })
            ->with('allocations')
            ->get()
            ->flatMap(function ($payment) use ($targetYear) {
                if ($payment->allocations->isNotEmpty()) {
                    return $payment->allocations
                        ->where('applied_year', $targetYear)
                        ->map(fn ($allocation) => [
                            'month_index' => (int) $allocation->applied_month - 1,
                            'amount' => (float) $allocation->amount,
                        ]);
                }

                if ($payment->payment_date->year === (int) $targetYear) {
                    return [[
                        'month_index' => $payment->payment_date->format('n') - 1,
                        'amount' => (float) $payment->amount,
                    ]];
                }

                return [];
            })
            ->groupBy('month_index');

        $monthlyPayments = [];
        for ($i = 0; $i < 12; $i++) {
            $monthlyPayments[$i] = $payments->get($i, collect())->sum('amount');
        }

        return $monthlyPayments;
    }

    /**
     * Fallback method for vendor monthly balances calculation
     */
    private function calculateVendorMonthlyBalancesFallback($mappedRentals, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $vendorBalances = [];

        // Initialize array to hold totals
        $monthlyTotals = array_fill_keys($months, [
            'monthly_rate' => 0,
            'payment' => 0,
            'balance' => 0,
            'deposit' => 0,
        ]);

        // Sum up all rental data for each month
        foreach ($mappedRentals as $rental) {
            if (isset($rental['monthly_balances'])) {
                foreach ($rental['monthly_balances'] as $monthBalance) {
                    $month = $monthBalance['month'];
                    $monthlyTotals[$month]['monthly_rate'] += $monthBalance['monthly_rate'];
                    $monthlyTotals[$month]['payment'] += $monthBalance['payment'];
                    $monthlyTotals[$month]['balance'] += $monthBalance['balance'];
                    $monthlyTotals[$month]['deposit'] += $monthBalance['deposit'];
                }
            }
        }

        // Calculate deposit correctly at vendor level for each month
        foreach ($months as $month) {
            $totalPayment = $monthlyTotals[$month]['payment'];
            $totalMonthlyRate = $monthlyTotals[$month]['monthly_rate'];

            // Keep each stall's deposit separate; section totals are sums of their stalls.
            $deposit = $monthlyTotals[$month]['deposit'];
            $balance = $monthlyTotals[$month]['balance'];

            $vendorBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) number_format($totalMonthlyRate, 2, '.', ''),
                'payment' => (float) number_format($totalPayment, 2, '.', ''),
                'balance' => (float) number_format($balance, 2, '.', ''),
                'deposit' => (float) number_format($deposit, 2, '.', ''),
            ];
        }

        return $vendorBalances;
    }

    /**
     * Process payment for selected months
     */
    public function processSelectedMonthsPayment(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'applied_year' => ['required', 'integer', 'between:1900,2100'],
            'selected_months' => ['required', 'array', 'min:1'],
            'selected_months.*' => ['required', 'integer', 'min:0', 'max:11', 'distinct'],
            'rental_ids' => ['required', 'array', 'min:1'],
            'rental_ids.*' => ['required', 'integer', 'distinct', 'exists:rented,id'],
            'or_number' => ['required', 'string', 'max:50', 'unique:payments,or_number'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'custom_amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999.99'],
        ]);

        $vendor = VendorDetails::findOrFail($vendorId);
        $appliedYear = (int) $validated['applied_year'];
        $selectedMonths = collect($validated['selected_months'])
            ->map(fn ($monthIndex) => (int) $monthIndex)
            ->sort()
            ->values()
            ->all();
        $rentalIds = array_map('intval', $validated['rental_ids']);
        $paymentDate = Carbon::parse($validated['payment_date']);
        $orNumber = trim($validated['or_number']);
        $customAmount = $validated['custom_amount'] ?? null;

        $paymentResult = DB::transaction(function () use (
            $vendor,
            $appliedYear,
            $selectedMonths,
            $rentalIds,
            $paymentDate,
            $orNumber,
            $customAmount
        ) {
            $rentals = Rented::with(['stall.section', 'payments.allocations'])
                ->where('vendor_id', $vendor->id)
                ->whereIn('id', $rentalIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $rentals->count() !== count($rentalIds)
                || $rentals->contains(fn ($rental) => ! $rental->stall || $rental->status === 'unoccupied')
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'rental_ids' => 'Select occupied stalls belonging to this vendor.',
                ]);
            }

            $balancesByRental = [];
            $totalBalanceCents = 0;
            foreach ($rentals as $rental) {
                $monthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $appliedYear);
                foreach ($selectedMonths as $monthIndex) {
                    $balanceCents = (int) round(
                        max(0, (float) ($monthlyBalances[$monthIndex]['balance'] ?? 0)) * 100
                    );
                    $balancesByRental[$rental->id][$monthIndex] = $balanceCents;
                    $totalBalanceCents += $balanceCents;
                }
            }

            if ($totalBalanceCents <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'selected_months' => 'There is no outstanding balance for the selected rent month(s).',
                ]);
            }

            $amountCents = $customAmount === null
                ? $totalBalanceCents
                : (int) round((float) $customAmount * 100);
            if ($amountCents <= 0 || $amountCents > $totalBalanceCents) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'custom_amount' => 'The payment must be greater than zero and cannot exceed the selected months’ balance.',
                ]);
            }

            $remainingCents = $amountCents;
            $allocationsByRental = [];
            foreach ($selectedMonths as $monthIndex) {
                foreach ($rentals as $rental) {
                    if ($remainingCents <= 0) {
                        break 2;
                    }

                    $balanceCents = $balancesByRental[$rental->id][$monthIndex] ?? 0;
                    $allocatedCents = min($remainingCents, $balanceCents);
                    if ($allocatedCents > 0) {
                        $allocationsByRental[$rental->id][$monthIndex] = $allocatedCents;
                        $remainingCents -= $allocatedCents;
                    }
                }
            }

            if ($remainingCents > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'custom_amount' => 'The payment could not be allocated to the selected rent month(s).',
                ]);
            }

            $results = [];
            foreach ($rentals as $rental) {
                $monthAllocations = $allocationsByRental[$rental->id] ?? [];
                if ($monthAllocations === []) {
                    continue;
                }

                $rentalAmountCents = array_sum($monthAllocations);
                $result = $this->processPaymentForRental(
                    $rental,
                    $rentalAmountCents / 100,
                    'fully paid',
                    $paymentDate,
                    null,
                    $orNumber
                );
                if (! $result['success']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'rental_ids' => $result['message'],
                    ]);
                }

                foreach ($monthAllocations as $monthIndex => $allocatedCents) {
                    $result['payment']->allocations()->create([
                        'applied_year' => $appliedYear,
                        'applied_month' => $monthIndex + 1,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ]);
                }

                $result['selected_months'] = $selectedMonths;
                $result['applied_year'] = $appliedYear;
                $result['total_balance_paid'] = number_format($rentalAmountCents / 100, 2, '.', '');
                $result['custom_amount_used'] = $customAmount !== null;
                $results[] = $result;
            }

            return [
                'results' => $results,
                'total_balance_cents' => $totalBalanceCents,
                'amount_cents' => $amountCents,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded and applied to the selected rent month(s).',
            'payment_date' => $paymentDate->toDateString(),
            'applied_year' => $appliedYear,
            'selected_months' => $selectedMonths,
            'results' => $paymentResult['results'],
            'outstanding_balance' => number_format($paymentResult['total_balance_cents'] / 100, 2, '.', ''),
            'total_amount' => number_format($paymentResult['amount_cents'] / 100, 2, '.', ''),
        ]);
    }

    /**
     * Consume deposit for payment processing
     */
    public function consumeDeposit(Request $request, $vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);

        $request->validate([
            'rental_ids' => 'required|array',
            'rental_ids.*' => 'exists:rented,id',
            'amounts' => 'required|array',
            'amounts.*' => 'required|numeric|min:0.01',
            'payment_types' => 'required|array',
            'payment_types.*' => 'required|in:partial,fully paid,advance,daily',
            'electricity_amounts' => 'nullable|array',
            'electricity_amounts.*' => 'nullable|numeric|min:0|max:99999999.99',
            'advance_days' => 'nullable|array',
            'advance_days.*' => 'nullable|integer|min:0',
            'or_number' => 'required|string|max:50',
            'payment_date' => 'required|date',
            'payment_id' => 'nullable|required_without:deposit_month|integer|exists:payments,id',
            'source_rental_ids' => 'required_without:payment_id|array|min:1',
            'source_rental_ids.*' => 'integer|distinct|exists:rented,id',
            'deposit_month' => 'required_without:payment_id|integer|min:0|max:11',
            'deposit_year' => 'required_with:deposit_month|integer|min:2000|max:2100',
            'consume_deposit' => 'required|boolean',
            'custom_amount' => 'nullable|numeric|min:0',
        ]);

        return DB::transaction(function () use ($request, $vendor) {
            $vendor = VendorDetails::whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $rentalIds = $request->input('rental_ids');
            $amounts = $request->input('amounts');
            $electricityAmounts = array_values($request->input('electricity_amounts') ?? []);
            $paymentTypes = $request->input('payment_types');
            $advanceDays = $request->input('advance_days', []);
            $orNumber = $request->input('or_number');
            $paymentDate = Carbon::parse($request->input('payment_date'));
            $customAmount = $request->input('custom_amount');
            $now = now();
            $results = [];

            if (count($rentalIds) !== count($amounts)
                || count($rentalIds) !== count($paymentTypes)
                || ($electricityAmounts !== [] && count($rentalIds) !== count($electricityAmounts))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Each selected stall must have exactly one payment amount and payment type.',
                ], 422);
            }

            if ($request->filled('deposit_month')) {
                $paymentMonth = (int) $request->input('deposit_month') + 1;
                $paymentYear = (int) $request->input('deposit_year');
                $depositPayment = null;
            } else {
                $depositPayment = Payments::findOrFail($request->input('payment_id'));

                if ($depositPayment->vendor_id !== $vendor->id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Deposit payment does not belong to this vendor.',
                    ], 403);
                }

                $paymentMonth = Carbon::parse($depositPayment->payment_date)->month;
                $paymentYear = Carbon::parse($depositPayment->payment_date)->year;
            }
            $sourceRentalIds = array_values(array_unique(array_map(
                'intval',
                $request->input('source_rental_ids', [])
            )));
            if ($sourceRentalIds === [] && $depositPayment?->rented_id) {
                $sourceRentalIds = [(int) $depositPayment->rented_id];
            }

            // Get all rentals for this vendor
            $yearStart = Carbon::create($paymentYear, 1, 1)->startOfDay();
            $yearEnd = Carbon::create($paymentYear, 12, 31)->endOfDay();
            $vendorRentals = $vendor->rented()
                ->with([
                    'stall',
                    'payments' => function ($paymentQuery) use ($yearStart, $yearEnd) {
                        $paymentQuery->select('id', 'rented_id', 'payment_date', 'status', 'amount')
                            ->whereBetween('payment_date', [$yearStart, $yearEnd]);
                    },
                ])
                ->get();
            $vendorRentalsById = $vendorRentals->keyBy('id');

            $depositByRentalCents = $vendorRentals
                ->filter(function ($rental) {
                    return $rental->status !== 'unoccupied'
                        && $rental->stall
                        && $rental->stall->status !== 'vacant';
                })
                ->mapWithKeys(function ($rental) use ($paymentYear, $paymentMonth) {
                    $balances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $paymentYear);

                    return [
                        $rental->id => (int) round((float) ($balances[$paymentMonth - 1]['deposit'] ?? 0) * 100),
                    ];
                });
            $selectedSourceBalances = $depositByRentalCents->only($sourceRentalIds);
            if ($selectedSourceBalances->count() !== count($sourceRentalIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'A selected deposit source does not belong to this vendor or is not active.',
                ], 422);
            }
            $availableDepositCents = $selectedSourceBalances->sum();

            if ($availableDepositCents <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected stalls have no available deposit for this month.',
                ], 400);
            }
            if ($selectedSourceBalances->contains(fn ($balanceCents) => $balanceCents <= 0)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Every selected deposit source must have an available deposit.',
                ], 422);
            }

            $totalAmountCents = array_sum(array_map(
                fn ($amount) => (int) round((float) $amount * 100),
                $amounts
            ));
            $totalAmountNeeded = $totalAmountCents / 100;
            $customAmountCents = $customAmount === null
                ? $totalAmountCents
                : (int) round((float) $customAmount * 100);

            if ($customAmountCents !== $totalAmountCents) {
                return response()->json([
                    'success' => false,
                    'message' => 'The payment allocations must add up to the deposit amount being consumed.',
                ], 422);
            }

            if ($totalAmountCents > $availableDepositCents) {
                return response()->json([
                    'success' => false,
                    'message' => 'Insufficient deposit in the selected stalls. Available: ₱'.number_format($availableDepositCents / 100, 2).', Needed: ₱'.number_format($totalAmountNeeded, 2),
                ], 400);
            }

            foreach ($rentalIds as $rentalId) {
                $rental = $vendorRentalsById->get($rentalId);

                if (! $rental || $rental->vendor_id !== $vendor->id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'A selected stall does not belong to this vendor.',
                    ], 403);
                }

                if ($rental->status === 'unoccupied') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Removed stalls can only be paid through Pay Balance.',
                    ], 422);
                }

                if ($rental->status === 'advance' && $rental->next_due_date) {
                    $nextDueDate = Carbon::parse($rental->next_due_date);

                    if ($nextDueDate->gt($now)) {
                        return response()->json([
                            'success' => false,
                            'message' => "This stall has an active advance payment and cannot be paid until {$nextDueDate->toDateString()}. Next due date: {$nextDueDate->toDateString()}.",
                        ], 422);
                    }
                }
            }

            // Process payments using deposit
            $createdPaymentIds = [];
            foreach ($rentalIds as $index => $rentalId) {
                $amount = $amounts[$index];
                $paymentType = $paymentTypes[$index];
                $electricityAmount = $electricityAmounts[$index] ?? 0;
                $frontendAdvanceDays = isset($advanceDays[$index]) ? $advanceDays[$index] : null;

                $rental = $vendorRentalsById->get($rentalId);

                if (! $rental) {
                    abort(404);
                }

                if ($rental->vendor_id !== $vendor->id) {
                    $results[] = [
                        'rental_id' => $rentalId,
                        'success' => false,
                        'message' => 'This rental does not belong to the specified vendor.',
                    ];

                    continue;
                }

                // Check if stall has active advance payment
                if ($rental->status === 'advance' && $rental->next_due_date) {
                    $nextDueDate = Carbon::parse($rental->next_due_date);

                    if ($nextDueDate->gt($now)) {
                        $results[] = [
                            'rental_id' => $rentalId,
                            'success' => false,
                            'message' => "This stall has an active advance payment and cannot be paid until {$nextDueDate->toDateString()}. Next due date: {$nextDueDate->toDateString()}.",
                        ];

                        continue;
                    }
                }

                // Process payment using deposit - create a special payment record
                $payment = Payments::create([
                    'rented_id' => $rental->id,
                    'vendor_id' => $rental->vendor_id,
                    'payment_type' => $paymentType,
                    'amount' => $amount,
                    'electricity_amount' => $electricityAmount,
                    'or_number' => $orNumber,
                    'payment_date' => $paymentDate,
                    'missed_days' => 0, // Deposit consumption doesn't cover missed days
                    'advance_days' => 0, // Deposit consumption doesn't create advance days
                    'status' => 'collected',
                ]);
                $createdPaymentIds[] = $payment->id;

                // Update rental status based on payment type
                if ($paymentType === 'daily') {
                    $rental->last_payment_date = $paymentDate;
                    $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
                    $rental->status = 'occupied';
                } elseif ($paymentType === 'fully paid') {
                    $rental->last_payment_date = $paymentDate;
                    $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
                    $rental->status = 'fully paid';
                    $rental->missed_days = 0;
                    $rental->remaining_balance = 0;
                }

                $rental->save();

                $results[] = [
                    'rental_id' => $rentalId,
                    'success' => true,
                    'message' => 'Payment processed successfully using deposit.',
                    'payment' => $payment,
                    'or_number' => $orNumber,
                ];
            }

            // Deduct only from the selected source stalls, capped by each stall's deposit.
            $remainingToDeductCents = $totalAmountCents;
            $sourceDeductions = [];
            foreach ($sourceRentalIds as $sourceRentalId) {
                if ($remainingToDeductCents <= 0) {
                    break;
                }

                $deductCents = min(
                    (int) $depositByRentalCents->get($sourceRentalId, 0),
                    $remainingToDeductCents
                );
                if ($deductCents <= 0) {
                    continue;
                }

                $actualDeducted = $this->deductDepositFromPayments(
                    $vendor,
                    $paymentMonth,
                    $paymentYear,
                    $deductCents / 100,
                    $createdPaymentIds,
                    [$sourceRentalId]
                );
                $actualDeductedCents = (int) round($actualDeducted * 100);
                if ($actualDeductedCents !== $deductCents) {
                    throw new \RuntimeException('Unable to deduct the full deposit from the selected stall.');
                }

                $sourceDeductions[] = [
                    'rental_id' => $sourceRentalId,
                    'amount' => $deductCents / 100,
                ];
                $remainingToDeductCents -= $deductCents;
            }

            if ($remainingToDeductCents > 0) {
                throw new \RuntimeException('Unable to deduct the full deposit from the selected stalls.');
            }

            // Recalculate monthly balances after deposit consumption
            $this->recalculateMonthlyBalances($vendor, $paymentMonth, $paymentYear);

            // Calculate remaining deposit for response
            $remainingDeposit = ($availableDepositCents - $totalAmountCents) / 100;

            return response()->json([
                'success' => true,
                'message' => 'Deposit consumed successfully.',
                'results' => $results,
                'total_amount_consumed' => $totalAmountNeeded,
                'remaining_deposit' => $remainingDeposit,
                'source_deductions' => $sourceDeductions,
            ]);
        });
    }

    /**
     * Deduct deposit amount from payments, starting with highest amounts first
     */
    private function deductDepositFromPayments($vendor, $paymentMonth, $paymentYear, $amountToDeduct, $excludedPaymentIds = [], $sourceRentalIds = [])
    {

        // Get all payments for this vendor in the specified month, sorted by amount (highest first)
        $monthStart = Carbon::create($paymentYear, $paymentMonth, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();

        $allPayments = Payments::where('vendor_id', $vendor->id)
            ->where('status', 'collected')
            ->whereHas('rented', function ($query) use ($vendor) {
                $query->where('vendor_id', $vendor->id)
                    ->where('status', '!=', 'unoccupied')
                    ->whereHas('stall', function ($stallQuery) {
                        $stallQuery->where('status', '!=', 'vacant');
                    });
            })
            ->whereBetween('payment_date', [$monthStart, $monthEnd])
            ->whereNotIn('id', $excludedPaymentIds)
            ->whereIn('rented_id', $sourceRentalIds)
            ->orderByDesc('amount')
            ->get();

        $remainingToDeduct = $amountToDeduct;
        $actualDeducted = 0;

        foreach ($allPayments as $index => $payment) {
            if ($remainingToDeduct <= 0) {
                break;
            }

            // Calculate how much to deduct from this payment
            $deductFromThisPayment = min($payment->amount, $remainingToDeduct);

            // Update the payment amount
            $newAmount = $payment->amount - $deductFromThisPayment;

            if ($newAmount <= 0.01) { // Use small threshold to handle floating point precision
                // Delete the payment if amount is essentially zero
                $payment->delete();
            } else {
                // Update the payment with new amount
                $payment->amount = $newAmount;
                $payment->save();
            }

            $remainingToDeduct -= $deductFromThisPayment;
            $actualDeducted += $deductFromThisPayment;
        }

        return $actualDeducted; // Return actual amount deducted
    }

    /**
     * Recalculate monthly balances after deposit consumption
     */
    private function recalculateMonthlyBalances($vendor, $paymentMonth, $paymentYear)
    {

        // Get all rentals for this vendor
        $vendorRentals = $vendor->rented()->with(['stall', 'payments'])->get();

        foreach ($vendorRentals as $rental) {

            // Get monthly balances for this rental
            $monthlyBalances = $rental->monthly_balances ?: [];

            // Find the balance for the specific month
            $monthIndex = $paymentMonth - 1; // Convert to 0-based index

            if (isset($monthlyBalances[$monthIndex])) {
                $balance = &$monthlyBalances[$monthIndex];

                // Recalculate total payments for this month
                $monthPayments = $rental->payments
                    ->where('status', 'collected')
                    ->filter(function ($payment) use ($paymentMonth, $paymentYear) {
                        $paymentDate = Carbon::parse($payment->payment_date);

                        return $paymentDate->month == $paymentMonth && $paymentDate->year == $paymentYear;
                    });

                $totalMonthPayments = $monthPayments->sum('amount');

                // Calculate monthly rate
                $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;
                if ($isMonthlyStall) {
                    $monthlyRate = $rental->monthly_rent ?: ($rental->stall->monthly_rate ?? 0);
                } else {
                    // For daily stalls, get the actual days in that month
                    $isLeapYear = ($paymentYear % 4 == 0 && ($paymentYear % 100 != 0 || $paymentYear % 400 == 0));
                    $daysInMonth = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$paymentMonth - 1];
                    $monthlyRate = $rental->daily_rent * $daysInMonth;
                }

                // Recalculate deposit
                $newDeposit = max(0, $totalMonthPayments - $monthlyRate);

                // Update the balance
                $balance['deposit'] = $newDeposit;
                $balance['total_payments'] = $totalMonthPayments;

                // Save updated monthly balances
                $rental->monthly_balances = $monthlyBalances;
                $rental->save();
            }
        }

    }
}
