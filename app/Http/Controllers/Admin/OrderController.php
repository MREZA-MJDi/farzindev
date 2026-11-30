<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Order\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Services\Inventory\InventoryReservationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OrderController extends Controller
{
    /**
     * Display a listing of orders.
     */
    public function index(Request $request): View
    {
        $query = Order::query()
            ->with('user')
            ->latest();

        if ($request->filled('status')) {
            $query->where(
                'status',
                $request->string('status')
            );
        }

        if ($request->filled('payment_status')) {
            $query->where(
                'payment_status',
                $request->string('payment_status')
            );
        }

        if ($request->boolean('inventory_issue')) {
            $query->whereNotNull('inventory_issue_at');
        }

        if ($request->filled('search')) {
            $search = trim(
                $request->string('search')->toString()
            );

            $query->where(function ($query) use ($search) {
                $query->where(
                    'order_number',
                    'like',
                    "%{$search}%"
                )
                    ->orWhere(
                        'first_name',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'last_name',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'phone',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'email',
                        'like',
                        "%{$search}%"
                    );
            });
        }

        $orders = $query
            ->paginate(20)
            ->withQueryString();

        return view(
            'admin.orders.index',
            compact('orders')
        );
    }

    /**
     * Display the specified order.
     */
    public function show(Order $order): View
    {
        $order->load([
            'user',
            'items.product',
            'items.variant',
            'latestPayment',
            'installments'
        ]);

        return view(
            'admin.orders.show',
            compact('order')
        );
    }

    /**
     * Update the order status.
     */
    public function updateStatus(
        UpdateOrderStatusRequest $request,
        Order $order,
        InventoryReservationService $inventoryReservationService
    ): RedirectResponse {
        $status = $request->validated('status');

        $error = DB::transaction(function () use (
            $order,
            $status,
            $inventoryReservationService
        ): ?string {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Cancellation is not a refund. Keep paid orders fulfilment-safe
            // until a verified refund workflow is completed separately.
            if ($status === 'cancelled' && (
                $lockedOrder->payment_status === 'paid'
                || $lockedOrder->payments()->where('status', 'paid')->exists()
                || $lockedOrder->installments()->where('status', 'paid')->exists()
            )) {
                return 'این سفارش پرداخت موفق دارد. ابتدا بازپرداخت را پیگیری کنید.';
            }

            if ($status === 'cancelled' && $lockedOrder->payments()->whereIn('status', ['pending', 'initiated'])->exists()) {
                return 'پرداخت سفارش در حال بررسی است. ابتدا وضعیت تراکنش را مشخص کنید.';
            }

            if (in_array($status, ['processing', 'shipped', 'delivered'], true) && $lockedOrder->inventory_issue_at !== null) {
                return 'ابتدا مشکل موجودی سفارش را برطرف کنید.';
            }

            if ($lockedOrder->status === 'cancelled' && $status !== 'cancelled'
                && ($lockedOrder->payment_provider === 'bitpay' || $lockedOrder->payment_method === 'installment')
            ) {
                return 'این سفارش لغو شده است. وضعیت پرداخت را جداگانه بررسی کنید.';
            }

            if ($lockedOrder->payment_method === 'online' && in_array($status, ['shipped', 'delivered'], true)
                && $lockedOrder->payment_status !== 'paid'
            ) {
                return 'پرداخت کامل سفارش هنوز تأیید نشده است.';
            }

            if ($lockedOrder->payment_method === 'installment' && in_array($status, ['processing', 'shipped', 'delivered'], true)) {
                if ($lockedOrder->cheque_review_status !== 'approved') {
                    return 'ابتدا درخواست خرید با چک را تأیید کنید.';
                }

                if ($status !== 'processing' && ! $lockedOrder->installments()->where('type', 'cash')->where('status', 'paid')->exists()) {
                    return 'پیش‌پرداخت سفارش هنوز تأیید نشده است.';
                }
            }

            $lockedOrder->update([
                'status' => $status,
            ]);

            if ($status === 'cancelled') {
                $inventoryReservationService->releaseForOrder($lockedOrder);
            }

            return null;
        });

        if ($error !== null) {
            return redirect()->route('admin.orders.show', $order)->with('error', $error);
        }

        return redirect()
            ->route('admin.orders.show', $order)
            ->with(
                'success',
                'وضعیت سفارش با موفقیت بروزرسانی شد.'
            );
    }
}
