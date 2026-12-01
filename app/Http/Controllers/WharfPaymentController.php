<?php

namespace App\Http\Controllers;

use App\Models\WharfPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WharfPaymentController extends Controller
{
    public function index(Request $request)
    {
        $this->ensureStaffAccess($request);

        return response()->json([
            'payments' => WharfPayment::query()
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get(),
            'payment_types' => WharfPayment::query()
                ->select('payment_type')
                ->distinct()
                ->orderBy('payment_type')
                ->pluck('payment_type'),
        ]);
    }

    public function suggestions(Request $request)
    {
        $this->ensureStaffAccess($request);

        $validated = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:100'],
            'payment_type' => ['nullable', 'string', 'max:100'],
        ]);

        $payerNames = WharfPayment::query()
            ->where('payer_name', 'like', '%'.$validated['query'].'%')
            ->when($validated['payment_type'] ?? null, function ($query, $paymentType) {
                $query->where('payment_type', $paymentType);
            })
            ->select('payer_name')
            ->distinct()
            ->orderBy('payer_name')
            ->limit(10)
            ->pluck('payer_name');

        return response()->json(['suggestions' => $payerNames]);
    }

    public function store(Request $request)
    {
        $this->ensureStaffAccess($request);

        $validated = $request->validate([
            'payer_name' => ['required', 'string', 'max:255'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'or_number' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.payment_type' => ['required_with:items', 'string', 'max:100'],
            'items.*.amount' => ['required_with:items', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'items.*.notes' => ['nullable', 'string', 'max:5000'],
            'payment_type' => ['required_without:items', 'string', 'max:100'],
            'amount' => ['required_without:items', 'numeric', 'min:0.01', 'max:9999999999.99'],
        ]);
        $items = $validated['items'] ?? [[
            'payment_type' => $validated['payment_type'],
            'amount' => $validated['amount'],
        ]];

        $payments = DB::transaction(function () use ($validated, $items) {
            $createdPayments = [];

            foreach ($items as $item) {
                $createdPayments[] = WharfPayment::create([
                    'payer_name' => $validated['payer_name'],
                    'payment_type' => $item['payment_type'],
                    'payment_date' => $validated['payment_date'],
                    'or_number' => $validated['or_number'],
                    'amount' => $item['amount'],
                    'notes' => $item['notes'] ?? $validated['notes'] ?? null,
                ]);
            }

            return $createdPayments;
        });

        return response()->json([
            'message' => 'Wharf payment recorded successfully.',
            'payment' => $payments[0],
            'payments' => $payments,
        ], 201);
    }

    public function update(Request $request, WharfPayment $wharfPayment)
    {
        $this->ensureStaffAccess($request);

        $wharfPayment->update($this->validatePayment($request));

        return response()->json([
            'message' => 'Wharf payment updated successfully.',
            'payment' => $wharfPayment->fresh(),
        ]);
    }

    public function destroy(Request $request, WharfPayment $wharfPayment)
    {
        $this->ensureStaffAccess($request);

        $wharfPayment->delete();

        return response()->json([
            'message' => 'Wharf payment deleted successfully.',
        ]);
    }

    private function validatePayment(Request $request): array
    {
        return $request->validate([
            'payer_name' => ['required', 'string', 'max:255'],
            'payment_type' => ['required', 'string', 'max:100'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'or_number' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    private function ensureStaffAccess(Request $request): void
    {
        abort_unless($request->user()?->role === 'staff', 403, 'Staff access is required.');
    }
}
