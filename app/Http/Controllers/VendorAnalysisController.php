<?php

namespace App\Http\Controllers;

use App\Models\Payments;
use App\Models\Rented;
use App\Models\Sections;
use App\Models\Stalls;
use App\Models\VendorDetails;
use App\Services\StallRateHistoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VendorAnalysisController extends Controller
{
    protected $rateHistoryService;

    public function __construct(StallRateHistoryService $rateHistoryService)
    {
        $this->rateHistoryService = $rateHistoryService;
    }

    /**
     * Calculate prorated monthly rate based on rental start date and month using historical rates
     */
    private function calculateProratedMonthlyRate($stallId, $rentalStartDate, $targetYear, $targetMonth, $daysInMonth)
    {
        return $this->rateHistoryService->calculateProratedMonthlyRate(
            $stallId, 
            $rentalStartDate, 
            $targetYear, 
            $targetMonth, 
            $daysInMonth
        );
    }
    public function getVendors()
    {
        $vendors = VendorDetails::select('id', 'first_name', 'middle_name', 'last_name')
            ->where('status', 'active')
            ->orderBy('last_name')
            ->get()
            ->map(function ($vendor) {
                return [
                    'id' => $vendor->id,
                    'fullname' => $vendor->full_name
                ];
            });

        return response()->json($vendors);
    }

        public function getVendorAnalysis($vendorId, Request $request)
        {
            $vendor = VendorDetails::findOrFail($vendorId);
            
            // Get the year from request, default to current year
            $targetYear = $request->input('year', now()->year);
            
            // Get the section filter from request (optional)
            $sectionFilter = $request->input('section', null);
            
            // Get all rented stalls for this vendor that were active during target year (for monthly breakdown)
            $rentedStalls = Rented::with(['stall.section', 'payments'])
                ->where('vendor_id', $vendorId)
                ->where(function($query) use ($targetYear) {
                    // Include currently active rentals
                    $query->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
                        // OR rentals that were active during the target year but are now unoccupied
                        ->orWhere(function($subQuery) use ($targetYear) {
                            $subQuery->where('status', 'unoccupied')
                                    ->whereYear('created_at', '<=', $targetYear)
                                    ->where(function($dateQuery) use ($targetYear) {
                                        // Either rental was created in the target year or was updated to unoccupied in the target year
                                        $dateQuery->whereYear('created_at', $targetYear)
                                                    ->orWhereYear('updated_at', $targetYear);
                                    });
                        });
                })
                ->get();

            // Get only currently active rentals for summary statistics
            $currentlyActiveRentedStalls = Rented::with(['stall.section'])
                ->where('vendor_id', $vendorId)
                ->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
                ->get();

            $stallCount = $currentlyActiveRentedStalls->count();
            $activeStallIds = $currentlyActiveRentedStalls->pluck('stall_id')->all();
            $removedStalls = $rentedStalls
                ->where('status', 'unoccupied')
                ->reject(fn ($rental) => in_array($rental->stall_id, $activeStallIds))
                ->unique('stall_id')
                ->map(function ($rental) {
                    return [
                        'section_name' => $rental->stall->section->name,
                        'stall_number' => $rental->stall->stall_number
                    ];
                })
                ->values();
            $totalDaily = 0;
            $totalSpaceRights = 0;

            foreach ($currentlyActiveRentedStalls as $rental) {
                $section = $rental->stall->section;
                $stall = $rental->stall;
                $currentRates = $this->rateHistoryService->getRatesForDate($stall->id, now());
                $dailyRent = $currentRates?->daily_rate ?? $rental->daily_rent ?? $stall->daily_rate;
                if ($stall->is_monthly && ($currentRates?->monthly_rate ?? $stall->monthly_rate)) {
                    $dailyRent = $currentRates?->monthly_rate ?? $stall->monthly_rate;
                }
                $totalDaily += $dailyRent;

                // Sum space rights numeric values with better error handling
                $rightsType = $section->rights_type ?? 'none';
                
                if ($rightsType === 'stall_right') {
                    $stallRights = floatval($section->stall_rights ?? 0);
                    $totalSpaceRights += $stallRights;
                } elseif ($rightsType === 'space_right') {
                    $spaceRights = floatval($section->space_right ?? 0);
                    $totalSpaceRights += $spaceRights;
                } elseif ($rightsType === 'both') {
                    $stallRights = floatval($section->stall_rights ?? 0);
                    $spaceRights = floatval($section->space_right ?? 0);
                    $totalSpaceRights += $stallRights;
                    $totalSpaceRights += $spaceRights;
                }
            }

        

            // Calculate rates based on totals using currently active rentals
            $totalMonthly = 0;
            $totalAnnual = 0;
            $hasAnyAnnualRate = false;
            
            $currentMonthStart = now()->copy()->startOfMonth();
            $daysInCurrentMonth = now()->daysInMonth;
            
            foreach ($currentlyActiveRentedStalls as $rental) {
                $stall = $rental->stall;
                $currentRates = $this->rateHistoryService->getRatesForDate($stall->id, now());
                $annualRate = $currentRates?->annual_rate ?? $stall->annual_rate;
                if ($annualRate > 0) {
                    $totalAnnual += $annualRate;
                    $hasAnyAnnualRate = true;
                }

                for ($day = 1; $day <= $daysInCurrentMonth; $day++) {
                    $date = $currentMonthStart->copy()->day($day);
                    $totalMonthly += $this->getDailyRentForDate($rental, $date);
                }
            }
            
            // If no annual rates were found, calculate from monthly
            if (!$hasAnyAnnualRate) {
                $totalAnnual = $totalMonthly * 12;
            }

            // Create aggregated vendor data with 2 decimal places
            $vendorAggregatedData = [
                'vendor_name' => $vendor->full_name,
                'stall_count' => $stallCount,
                'removed_stall_count' => $removedStalls->count(),
                'removed_stalls' => $removedStalls,
                'daily' => (float) number_format($totalDaily, 2, '.', ''),
                'daily_display' => $this->getDailyDisplayText($currentlyActiveRentedStalls),
                'monthly' => (float) number_format($totalMonthly, 2, '.', ''),
                'annual' => (float) number_format($totalAnnual, 2, '.', ''),
                'space_rights' => (float) number_format($totalSpaceRights, 2, '.', '')
            ];

            // Get monthly payments for the specified year
            $paymentTotals = $this->getMonthlyPayments($vendorId, $targetYear);
            $monthlyPayments = $paymentTotals['rent'];
            $monthlyElectricityPayments = $paymentTotals['electricity'];
            
            // Get section-specific payment breakdown
            $sectionBreakdown = $this->getSectionBreakdown($vendorId, $targetYear);
            
            // Detailed daily payments are only needed by the ledger and OR-number editor.
            $monthlyPaymentDetails = $request->boolean('include_payment_details', true)
                ? $this->getMonthlyPaymentDetails($vendorId, $targetYear, $sectionFilter)
                : [];
            
            // Calculate monthly balances
            $monthlyBalances = [];
            $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            
            // Check for leap year and adjust February days
            $isLeapYear = ($targetYear % 4 == 0 && ($targetYear % 100 != 0 || $targetYear % 400 == 0));
            $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
            
            foreach ($months as $index => $month) {
                $payment = $monthlyPayments[$index] ?? 0;
                $electricityPaid = $monthlyElectricityPayments[$index] ?? 0;
                
                // Calculate monthly rate using day-by-day approach for accurate proration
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
                    $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
                    $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonths[$index])->endOfDay();

                    Log::info('Rental date info', [
                        'vendor_id' => $vendorId,
                        'month' => $month,
                        'rental_id' => $rental->id,
                        'stall_number' => $stall->stall_number,
                        'rental_start' => $rentalStart->format('Y-m-d'),
                        'month_start' => $monthStart->format('Y-m-d'),
                        'month_end' => $monthEnd->format('Y-m-d'),
                        'original_created_at' => $rental->created_at->format('Y-m-d H:i:s'),
                    ]);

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
                    
                    // Add this stall's daily rate to each day it was active
                    for ($day = 1; $day <= $daysInMonths[$index]; $day++) {
                        $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();

                        // Check if this stall is active on this specific day
                        $isStallActiveOnDay = true;

                        // Rental is active if current day is on or after the rental start date
                        if ($currentDay->lessThan($rentalStart)) {
                            $isStallActiveOnDay = false;
                        }

                        // If rental ended before this day, it's not active
                        if ($rentalEnd && $currentDay->greaterThan($rentalEnd)) {
                            $isStallActiveOnDay = false;
                        }

                        // Add the daily rate if the stall is active on this day
                        if ($isStallActiveOnDay) {
                            $dailyRates[$day] += $this->getDailyRentForDate($rental, $currentDay);
                        }
                    }
                }
                
                // Sum up all daily rates to get the monthly rate
                $monthlyRateForMonth = array_sum($dailyRates);
                
                Log::info('Calculated monthly rate using day-by-day approach', [
                    'vendor_id' => $vendorId,
                    'month' => $month,
                    'target_year' => $targetYear,
                    'days_in_month' => $daysInMonths[$index],
                    'daily_rates_sum' => $monthlyRateForMonth,
                    'daily_rates_breakdown' => $dailyRates
                ]);
                
                // Calculate deposit (excess payment)
                $deposit = $payment > $monthlyRateForMonth ? $payment - $monthlyRateForMonth : 0;
                
                // If there's a deposit, the balance should be 0, otherwise calculate normally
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
                
                $monthlyBalances[] = [
                    'month' => $month,
                    'payment' => (float) $formattedPayment,
                    'electricity_paid' => (float) number_format($electricityPaid, 2, '.', ''),
                    'balance' => (float) $formattedBalance,
                    'deposit' => (float) $formattedDeposit,
                    'monthly_rate' => (float) $formattedMonthlyRate // Include the dynamic monthly rate for this specific month
                ];
            }

            $response = [
                'vendor' => [
                    'id' => $vendor->id,
                    'fullname' => $vendor->full_name
                ],
                'vendor_analysis' => $vendorAggregatedData,
                'monthly_breakdown' => $monthlyBalances,
                'monthly_payment_details' => $monthlyPaymentDetails,
                'section_breakdown' => $sectionBreakdown,
                'yearly_totals' => [
                    'total_payments' => (float) number_format(array_sum($monthlyPayments), 2, '.', ''),
                    'total_electricity_paid' => (float) number_format(array_sum($monthlyElectricityPayments), 2, '.', ''),
                    'total_balance' => (float) number_format(array_sum(array_column($monthlyBalances, 'balance')), 2, '.', '') // Use dynamic balances
                ]
            ];

            return response()->json($response);
        }

    public function getVendorPaymentDetails($vendorId, Request $request)
    {
        VendorDetails::findOrFail($vendorId);

        return response()->json($this->getMonthlyPaymentDetails(
            $vendorId,
            $request->input('year', now()->year),
            $request->input('section')
        ));
    }

    private function getMonthlyPayments($vendorId, $year = null)
    {
        $targetYear = $year ?? now()->year;
        
        $payments = Payments::where('vendor_id', $vendorId)
            ->whereIn('status', ['paid', 'collected'])
            ->where('payment_type', '!=', 'unapplied')
            ->where(function ($query) use ($targetYear) {
                $query->whereYear('payment_date', $targetYear)
                    ->orWhereHas('allocations', function ($allocationQuery) use ($targetYear) {
                        $allocationQuery->where('applied_year', $targetYear);
                    });
            })
            ->with('allocations')
            ->get();

        return $this->getPaymentTotalsByAppliedPeriod($payments, $targetYear);
    }

    private function getPaymentTotalsByAppliedPeriod($payments, $targetYear)
    {
        $rent = array_fill(0, 12, 0.0);
        $electricity = array_fill(0, 12, 0.0);

        foreach ($payments as $payment) {
            if (! in_array($payment->status, ['paid', 'collected'], true)
                || $payment->payment_type === 'unapplied') {
                continue;
            }

            $paymentDate = Carbon::parse($payment->payment_date);
            $allocations = $payment->allocations;

            if ($allocations->isNotEmpty()) {
                foreach ($allocations->where('applied_year', (int) $targetYear) as $allocation) {
                    $monthIndex = (int) $allocation->applied_month - 1;
                    if ($monthIndex >= 0 && $monthIndex < 12) {
                        $rent[$monthIndex] += (float) $allocation->amount;
                    }
                }

                if ($paymentDate->year === (int) $targetYear) {
                    $electricity[$paymentDate->month - 1] += (float) $payment->electricity_amount;
                }

                continue;
            }

            if ($paymentDate->year === (int) $targetYear) {
                $rent[$paymentDate->month - 1] += (float) $payment->amount;
                $electricity[$paymentDate->month - 1] += (float) $payment->electricity_amount;
            }
        }

        return [
            'rent' => $rent,
            'electricity' => $electricity,
        ];
    }

    private function getSectionBreakdown($vendorId, $year = null)
    {
        $targetYear = $year ?? now()->year;
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        
        // Check for leap year and adjust February days
        $isLeapYear = ($targetYear % 4 == 0 && ($targetYear % 100 != 0 || $targetYear % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        
        // Get all rented stalls for this vendor with their sections and payments
        $rentedStalls = Rented::with(['stall.section', 'payments.allocations'])
            ->where('vendor_id', $vendorId)
            ->where(function($query) use ($targetYear) {
                // Include currently active rentals
                $query->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
                      // OR rentals that were active during the target year but are now unoccupied
                      ->orWhere(function($subQuery) use ($targetYear) {
                          $subQuery->where('status', 'unoccupied')
                                   ->whereYear('created_at', '<=', $targetYear)
                                   ->where(function($dateQuery) use ($targetYear) {
                                       // Either the rental was created in the target year or was updated to unoccupied in the target year
                                       $dateQuery->whereYear('created_at', $targetYear)
                                                ->orWhereYear('updated_at', $targetYear);
                                   });
                      });
            })
            ->get();

        // Group by section
        $sectionsData = [];
        
        // First, calculate summary statistics using only currently active rentals
        $currentlyActiveRentedStallsForSections = Rented::with(['stall.section'])
            ->where('vendor_id', $vendorId)
            ->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
            ->get();

        foreach ($rentedStalls as $rental) {
            if (!$rental->stall || !$rental->stall->section) {
                continue;
            }

            $section = $rental->stall->section;
            $sectionId = $section->id;
            if (!isset($sectionsData[$sectionId])) {
                $sectionsData[$sectionId] = [
                    'section_id' => $sectionId,
                    'section_name' => $section->name,
                    'stall_count' => 0,
                    'daily_total' => 0,
                    'daily_display' => '',
                    'monthly_total' => 0,
                    'space_rights' => 0,
                    'monthly_breakdown' => [],
                ];
            }
        }
        
        foreach ($currentlyActiveRentedStallsForSections as $rental) {
            $section = $rental->stall->section;
            $sectionId = $section->id;
            $sectionName = $section->name;
            
            // Initialize section if not exists
            if (!isset($sectionsData[$sectionId])) {
                $sectionsData[$sectionId] = [
                    'section_id' => $sectionId,
                    'section_name' => $sectionName,
                    'stall_count' => 0,
                    'daily_total' => 0,
                    'daily_display' => '',
                    'monthly_total' => 0,
                    'space_rights' => 0,
                    'monthly_breakdown' => []
                ];
            }
            
            // Update section totals for summary statistics
            $sectionsData[$sectionId]['stall_count']++;
            
            // Check if stall is marked as monthly and has monthly rate
            $dailyRentForSection = $rental->daily_rent;
            if ($rental->stall->is_monthly && $rental->stall->monthly_rate) {
                // Use monthly rate for daily display when is_monthly is true
                $dailyRentForSection = $rental->stall->monthly_rate;
                // Set display text to "Month" for sections with monthly stalls
                $sectionsData[$sectionId]['daily_display'] = 'Month';
            }
            
            $sectionsData[$sectionId]['daily_total'] += $dailyRentForSection;
            
            // Calculate space rights for this section
            $rightsType = $section->rights_type ?? 'none';
            if ($rightsType === 'stall_right') {
                $sectionsData[$sectionId]['space_rights'] += floatval($section->stall_rights ?? 0);
            } elseif ($rightsType === 'space_right') {
                $sectionsData[$sectionId]['space_rights'] += floatval($section->space_right ?? 0);
            } elseif ($rightsType === 'both') {
                $sectionsData[$sectionId]['space_rights'] += floatval($section->stall_rights ?? 0) + floatval($section->space_right ?? 0);
            }
        }
        
        // Calculate monthly breakdown for each section
        foreach ($sectionsData as $sectionId => &$sectionData) {
            $stallBalanceData = [];
            foreach ($rentedStalls as $rental) {
                if (!$rental->stall || $rental->stall->section->id != $sectionId) {
                    continue;
                }

                $stallKey = strtolower(trim((string) $rental->stall->stall_number));
                if (!isset($stallBalanceData[$stallKey])) {
                    $stallBalanceData[$stallKey] = [
                        'section_name' => $rental->stall->section->name,
                        'stall_number' => $rental->stall->stall_number,
                        'remaining_balance' => 0,
                        'monthly_payments' => array_fill(0, 12, 0),
                    ];
                }
            }

            // Get all rentals in this section to calculate monthly total using historical rates
            $sectionMonthlyTotal = 0;
            foreach ($currentlyActiveRentedStallsForSections as $rental) {
                if ($rental->stall->section->id == $sectionId) {
                    $section = $rental->stall->section;
                    $stall = $rental->stall;
                    
                    $monthStart = now()->copy()->startOfMonth();
                    for ($day = 1; $day <= $monthStart->daysInMonth; $day++) {
                        $sectionMonthlyTotal += $this->getDailyRentForDate($rental, $monthStart->copy()->day($day));
                    }
                }
            }
            $sectionData['monthly_total'] = $sectionMonthlyTotal;
            
            // Get all payments for this section
            $sectionMonthlyPayments = [];
            $sectionMonthlyElectricityPayments = [];
            for ($i = 0; $i < 12; $i++) {
                $sectionMonthlyPayments[$i] = 0;
                $sectionMonthlyElectricityPayments[$i] = 0;
            }
            
            // Sum payments across all rentals in this section
            foreach ($rentedStalls as $rental) {
                if ($rental->stall->section->id == $sectionId) {
                    $rentalPayments = $this->getPaymentTotalsByAppliedPeriod($rental->payments, $targetYear);
                    
                    for ($i = 0; $i < 12; $i++) {
                        $monthPayment = $rentalPayments['rent'][$i];
                        $monthElectricityPayment = $rentalPayments['electricity'][$i];
                        $sectionMonthlyPayments[$i] += $monthPayment;
                        $sectionMonthlyElectricityPayments[$i] += $monthElectricityPayment;

                        $stallKey = strtolower(trim((string) $rental->stall->stall_number));
                        if (isset($stallBalanceData[$stallKey])) {
                            $stallBalanceData[$stallKey]['monthly_payments'][$i] += $monthPayment;
                        }
                    }
                }
            }
            
            // Create monthly breakdown for this section using day-by-day approach
            foreach ($months as $index => $month) {
                $payment = $sectionMonthlyPayments[$index] ?? 0;
                
                // Calculate monthly rate using day-by-day approach for accurate proration
                $monthlyRateForMonth = 0;
                $targetMonth = $index + 1;
                
                // Create an array to hold daily rates for each day of the month
                $dailyRates = [];
                for ($day = 1; $day <= $daysInMonths[$index]; $day++) {
                    $dailyRates[$day] = 0;
                }
                $stallDailyRates = [];
                foreach ($stallBalanceData as $stallKey => $stallData) {
                    $stallDailyRates[$stallKey] = array_fill(1, $daysInMonths[$index], 0);
                }
                
                // Calculate the daily rate for each day based on active stalls in this section
                foreach ($rentedStalls as $rental) {
                    if ($rental->stall->section->id == $sectionId) {
                        $section = $rental->stall->section;
                        $stall = $rental->stall;
                        
                        // Check if this rental was active during the target month
                        $rentalStart = $rental->created_at->copy()->startOfDay();
                        $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
                        $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonths[$index])->endOfDay();
                        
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
                        
                        // Add this stall's daily rate to each day it was active
                        for ($day = 1; $day <= $daysInMonths[$index]; $day++) {
                            $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
                            
                            // Check if this stall is active on this specific day
                            $isStallActiveOnDay = true;
                            
                            // If rental starts after this day, it's not active
                            if ($rentalStart->greaterThan($currentDay)) {
                                $isStallActiveOnDay = false;
                            }
                            
                            // If rental ended before this day, it's not active
                            if ($rentalEnd && $rentalEnd->lessThan($currentDay)) {
                                $isStallActiveOnDay = false;
                            }
                            
                            // Add the daily rate if the stall is active on this day
                            if ($isStallActiveOnDay) {
                                $dailyRent = $this->getDailyRentForDate($rental, $currentDay);
                                $dailyRates[$day] += $dailyRent;
                                $stallKey = strtolower(trim((string) $stall->stall_number));
                                if (isset($stallDailyRates[$stallKey])) {
                                    $stallDailyRates[$stallKey][$day] += $dailyRent;
                                }
                            }
                        }
                    }
                }
                
                // Sum up all daily rates to get the monthly rate
                $monthlyRateForMonth = array_sum($dailyRates);
                
                $balance = $monthlyRateForMonth - $payment;
                
                // Calculate deposit (excess payment)
                $deposit = $payment > $monthlyRateForMonth ? $payment - $monthlyRateForMonth : 0;
                
                // If there's a deposit, the balance should be 0, otherwise calculate normally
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
                
                $sectionData['monthly_breakdown'][] = [
                    'month' => $month,
                    'payment' => (float) $formattedPayment,
                    'electricity_paid' => (float) number_format($sectionMonthlyElectricityPayments[$index] ?? 0, 2, '.', ''),
                    'balance' => (float) $formattedBalance,
                    'deposit' => (float) $formattedDeposit,
                    'monthly_rate' => (float) $formattedMonthlyRate
                ];

                foreach ($stallBalanceData as $stallKey => &$stallData) {
                    $stallMonthlyRate = array_sum($stallDailyRates[$stallKey] ?? []);
                    $stallPayment = $stallData['monthly_payments'][$index] ?? 0;
                    $stallBalance = max(0, $stallMonthlyRate - $stallPayment);
                    $stallData['remaining_balance'] = round(
                        $stallData['remaining_balance'] + $stallBalance,
                        2
                    );
                }
                unset($stallData);
            }
            
            // Format totals
            $sectionData['stall_balances'] = array_values($stallBalanceData);
            $sectionData['daily_total'] = (float) number_format($sectionData['daily_total'], 2, '.', '');
            $sectionData['monthly_total'] = (float) number_format($sectionData['monthly_total'], 2, '.', '');
            $sectionData['space_rights'] = (float) number_format($sectionData['space_rights'], 2, '.', '');
        }
        
        // Convert to array and sort by section name
        $sectionsArray = array_values($sectionsData);
        usort($sectionsArray, function ($a, $b) {
            return strcmp($a['section_name'], $b['section_name']);
        });
        
        return $sectionsArray;
    }

    /**
     * Get display text for daily rate based on monthly stalls
     */
    private function getDailyRentForDate($rental, $date)
    {
        return $this->rateHistoryService->getDailyRentForRentalDate($rental, $date);
    }

    private function getDailyDisplayText($rentedStalls)
    {
        $hasMonthlyStalls = false;
        
        foreach ($rentedStalls as $rental) {
            if ($rental->stall->is_monthly) {
                $hasMonthlyStalls = true;
                break;
            }
        }
        
        return $hasMonthlyStalls ? 'Month' : '';
    }

    /**
     * Add or update OR numbers for payments on a specific date
     */
    public function updateOrNumbersForDate(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|integer|exists:vendor_details,id',
            'payment_date' => 'required|date',
            'or_number' => 'required|string|max:255',
            'section' => 'nullable|integer' // Optional section filter
        ]);

        $vendorId = $request->input('vendor_id');
        $paymentDate = $request->input('payment_date');
        $newOrNumber = trim($request->input('or_number'));
        $sectionFilter = $request->input('section');

        // Get all payments for the vendor on the specified date
        $paymentsQuery = Payments::where('vendor_id', $vendorId)
            ->whereDate('payment_date', $paymentDate)
            ->whereIn('status', ['paid', 'collected']);
            
        // If section filter is provided, filter payments by section
        if ($sectionFilter && $sectionFilter !== 'all') {
            $paymentsQuery->whereHas('rented', function($query) use ($sectionFilter) {
                $query->whereHas('stall', function($stallQuery) use ($sectionFilter) {
                    $stallQuery->where('section_id', $sectionFilter);
                });
            });
        }
        
        $payments = $paymentsQuery->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot add OR number: No payments have been made for this date. OR numbers can only be added for dates with existing payments.'
            ], 404);
        }

        // Get existing OR numbers for this date
        $existingOrNumbers = $payments->pluck('or_number')->filter()->unique()->toArray();

        // Combine existing OR numbers with new one using '/' separator
        if (!empty($existingOrNumbers)) {
            // Remove any existing OR numbers that are the same as the new one
            $existingOrNumbers = array_filter($existingOrNumbers, function($or) use ($newOrNumber) {
                return trim($or) !== $newOrNumber;
            });

            if (!empty($existingOrNumbers)) {
                $combinedOrNumber = implode(' / ', array_merge($existingOrNumbers, [$newOrNumber]));
            } else {
                $combinedOrNumber = $newOrNumber;
            }
        } else {
            $combinedOrNumber = $newOrNumber;
        }

        // Update all payments for this date with the combined OR number
        $updateQuery = Payments::where('vendor_id', $vendorId)
            ->whereDate('payment_date', $paymentDate)
            ->whereIn('status', ['paid', 'collected']);
            
        // If section filter is provided, filter updates by section
        if ($sectionFilter && $sectionFilter !== 'all') {
            $updateQuery->whereHas('rented', function($query) use ($sectionFilter) {
                $query->whereHas('stall', function($stallQuery) use ($sectionFilter) {
                    $stallQuery->where('section_id', $sectionFilter);
                });
            });
        }
        
        $updatedCount = $updateQuery->update(['or_number' => $combinedOrNumber]);

        return response()->json([
            'success' => true,
            'message' => "Successfully updated OR number for {$updatedCount} payment(s).",
            'updated_payments' => $updatedCount,
            'or_number' => $combinedOrNumber,
            'payment_date' => $paymentDate
        ]);
    }

    /**
     * Get OR numbers for a specific payment date
     */
    public function getOrNumbersForDate(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|integer|exists:vendor_details,id',
            'payment_date' => 'required|date'
        ]);

        $vendorId = $request->input('vendor_id');
        $paymentDate = $request->input('payment_date');

        $payments = Payments::where('vendor_id', $vendorId)
            ->whereDate('payment_date', $paymentDate)
            ->whereIn('status', ['paid', 'collected'])
            ->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No payments found for the specified date. OR numbers can only be retrieved for dates with existing payments.'
            ], 404);
        }

        $orNumbers = $payments->pluck('or_number')->filter()->unique()->toArray();

        return response()->json([
            'success' => true,
            'or_numbers' => $orNumbers,
            'payment_count' => $payments->count(),
            'payment_date' => $paymentDate
        ]);
    }

    private function getMonthlyPaymentDetails($vendorId, $year = null, $sectionFilter = null)
    {
        $targetYear = $year ?? now()->year;
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        
        // Get all payments for the vendor in the specified year
        $paymentsQuery = Payments::where('vendor_id', $vendorId)
            ->whereYear('payment_date', $targetYear)
            ->whereIn('status', ['paid', 'collected']);
            
        // If section filter is provided, join with rented table to filter by section
        if ($sectionFilter && $sectionFilter !== 'all') {
            $paymentsQuery->whereHas('rented', function($query) use ($sectionFilter) {
                $query->whereHas('stall', function($stallQuery) use ($sectionFilter) {
                    $stallQuery->where('section_id', $sectionFilter);
                });
            });
        }
        
        $payments = $paymentsQuery->orderBy('payment_date')->get();

        // Group payments by date and combine OR numbers
        $groupedPayments = [];
        
        foreach ($payments as $payment) {
            $date = $payment->payment_date->format('Y-m-d');
            $month = $payment->payment_date->format('n') - 1; // 0-based month index
            $monthName = $months[$month];
            
            if (!isset($groupedPayments[$date])) {
                $groupedPayments[$date] = [
                    'date' => $date,
                    'month' => $monthName,
                    'or_numbers' => [],
                    'total_amount' => 0,
                    'total_electricity_amount' => 0,
                ];
            }
            
            // Add OR number if it exists and is not already added
            $orNumber = $payment->or_number ?? null;
            if ($orNumber && !in_array($orNumber, $groupedPayments[$date]['or_numbers'])) {
                $groupedPayments[$date]['or_numbers'][] = $orNumber;
            }
            
            // Sum the amount
            $groupedPayments[$date]['total_amount'] += $payment->amount;
            $groupedPayments[$date]['total_electricity_amount'] += $payment->electricity_amount;
        }

        // Group payments by month and create the structure for the table
        $monthlyDetails = [];
        
        foreach ($months as $monthIndex => $monthName) {
            $monthPayments = array_filter($groupedPayments, function($payment) use ($monthName) {
                return $payment['month'] === $monthName;
            });

            $monthlyDetails[$monthName] = [
                'payments' => array_map(function($payment, $index) {
                    // Combine OR numbers with '/' separator
                    $combinedOrNumber = !empty($payment['or_numbers']) ? implode(' / ', $payment['or_numbers']) : '-';
                    
                    return [
                        'no' => $index + 1,
                        'date' => $payment['date'],
                        'or_no' => $combinedOrNumber,
                        'amount' => (float) number_format($payment['total_amount'], 2, '.', ''),
                        'electricity_amount' => (float) number_format($payment['total_electricity_amount'], 2, '.', '')
                    ];
                }, array_values($monthPayments), array_keys(array_values($monthPayments)))
            ];
        }

        return $monthlyDetails;
    }

    /**
     * Get all vendors with balances for the current year
     */
    public function getAllVendorsWithBalances(Request $request)
    {
        $targetYear = $request->input('year', now()->year);
        $currentMonth = now()->month;
        
        // Get all active vendors
        $vendors = VendorDetails::where('status', 'active')
            ->orderBy('last_name')
            ->get();

        // Notice PDFs use balances and section names, not the detailed daily ledger.
        $request->query->set('include_payment_details', false);
        
        $vendorsWithBalances = [];
        
        foreach ($vendors as $vendor) {
            // Get vendor analysis data
            $vendorAnalysis = $this->getVendorAnalysis($vendor->id, $request);
            $vendorData = $vendorAnalysis->getData();
            
            // Filter months with balances and only show months before current month
            $monthsWithBalance = [];
            $monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 
                         'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            
            foreach ($vendorData->monthly_breakdown as $index => $monthData) {
                // Only include months before current month and with balance > 0
                if ($index < $currentMonth - 1 && $monthData->balance > 0) {
                    $monthsWithBalance[] = [
                        'month' => $monthNames[$index] . ' ' . $targetYear,
                        'balance' => $monthData->balance
                    ];
                }
            }
            
            // Only include vendors with delinquent months
            if (!empty($monthsWithBalance)) {
                $totalBalance = array_sum(array_column($monthsWithBalance, 'balance'));
                
                $vendorsWithBalances[] = [
                    'vendor' => [
                        'id' => $vendor->id,
                        'fullname' => $vendor->full_name
                    ],
                    'vendor_analysis' => $vendorData->vendor_analysis,
                    'monthsWithBalance' => $monthsWithBalance,
                    'totalBalance' => $totalBalance,
                    'section_breakdown' => $vendorData->section_breakdown
                ];
            }
        }
        
        return response()->json($vendorsWithBalances);
    }

}
