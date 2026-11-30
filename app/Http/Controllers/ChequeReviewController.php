<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderInstallment;
use App\Services\Inventory\InventoryReservationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ChequeReviewController extends Controller
{
    public function submit(Request $request, Order $order, InventoryReservationService $inventory): RedirectResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id, 403);

        $cheques = $order->installments()->where('type', 'cheque')->get();
        $rules = ['cheques' => ['required', 'array', 'size:'.$cheques->count()]];

        foreach ($cheques as $cheque) {
            $field = 'cheques.'.$cheque->id;
            $rules[$field.'.number'] = ['required', 'string', 'max:32', 'distinct', 'regex:/^\p{Nd}+$/uD'];
            $rules[$field.'.bank'] = ['required', 'string', 'max:100'];
            $rules[$field.'.holder'] = ['required', 'string', 'max:120'];
            $rules[$field.'.image'] = ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'];
        }

        $data = $request->validate($rules)['cheques'];
        $disk = Storage::disk('local');
        $newPaths = [];

        try {
            $oldPaths = DB::transaction(function () use ($order, $data, $inventory, &$newPaths): array {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $this->validateReviewableOrder($locked);

                if (! in_array($locked->cheque_review_status, [null, 'rejected'], true)) {
                    throw ValidationException::withMessages(['cheques' => 'درخواست قبلاً ثبت شده است.']);
                }

                $cheques = $locked->installments()->where('type', 'cheque')->get();
                if ($cheques->isEmpty() || count($data) !== $cheques->count()
                    || array_diff($cheques->modelKeys(), array_keys($data)) !== []
                ) {
                    throw ValidationException::withMessages(['cheques' => 'برنامه چک‌ها تغییر کرده است. صفحه را دوباره باز کنید.']);
                }

                $this->reserveInventory($locked, $inventory);
                $oldPaths = [];

                foreach ($cheques as $cheque) {
                    $details = $data[$cheque->id];
                    $path = $details['image']->store('order-cheques', 'local');
                    if (! $path) {
                        throw ValidationException::withMessages(['cheques' => 'ذخیره تصویر چک انجام نشد. دوباره تلاش کنید.']);
                    }

                    $newPaths[] = $path;
                    if ($cheque->cheque_image_path) {
                        $oldPaths[] = $cheque->cheque_image_path;
                    }

                    $cheque->forceFill([
                        'cheque_number' => $details['number'],
                        'cheque_bank' => $details['bank'],
                        'cheque_holder' => $details['holder'],
                        'cheque_image_path' => $path,
                    ])->save();
                }

                $locked->forceFill([
                    'cheque_review_status' => 'submitted',
                    'inventory_reserved_at' => now(),
                ])->save();

                return $oldPaths;
            });
        } catch (Throwable $exception) {
            $disk->delete($newPaths);
            throw $exception;
        }

        $disk->delete($oldPaths);

        return back()->with('success', 'درخواست خرید با چک برای بررسی ارسال شد.');
    }

    public function decide(Request $request, Order $order, InventoryReservationService $inventory): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'revision' => ['required', 'string', 'size:64'],
        ]);
        $decision = $validated['decision'];

        DB::transaction(function () use ($order, $decision, $validated, $inventory): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! hash_equals($locked->chequeReviewRevision(), $validated['revision'])) {
                throw ValidationException::withMessages(['decision' => 'درخواست تغییر کرده است. صفحه را دوباره باز کنید.']);
            }

            if ($locked->cheque_review_status === $decision) {
                return;
            }

            $this->validateReviewableOrder($locked);
            if ($locked->cheque_review_status !== 'submitted') {
                throw ValidationException::withMessages(['decision' => 'درخواست در انتظار بررسی وجود ندارد.']);
            }

            if ($decision === 'approved') {
                $cheques = $locked->installments()->where('type', 'cheque')->get();
                $disk = Storage::disk('local');
                if ($cheques->isEmpty() || $cheques->contains(fn (OrderInstallment $cheque) =>
                    ! $cheque->cheque_image_path || ! $disk->exists($cheque->cheque_image_path)
                )) {
                    throw ValidationException::withMessages(['decision' => 'تصاویر چک کامل نیستند.']);
                }

                $this->reserveInventory($locked, $inventory);
                $locked->forceFill([
                    'status' => 'processing',
                    'inventory_reserved_at' => now(),
                ]);
            } else {
                $inventory->releaseForOrder($locked);
            }

            $locked->forceFill(['cheque_review_status' => $decision])->save();
        });

        return back()->with('success', 'نتیجه بررسی چک ثبت شد.');
    }

    public function download(Order $order, OrderInstallment $installment): StreamedResponse
    {
        abort_unless((int) $installment->order_id === (int) $order->id && $installment->isCheque(), 404);

        $disk = Storage::disk('local');
        abort_unless($installment->cheque_image_path && $disk->exists($installment->cheque_image_path), 404);

        return $disk->download($installment->cheque_image_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function validateReviewableOrder(Order $order): void
    {
        if ($order->payment_method !== 'installment' || ! $order->installment_enabled
            || $order->status !== 'pending' || $order->payment_status === 'paid'
            || $order->inventory_issue_at !== null
            || $order->payments()->whereIn('status', ['pending', 'initiated', 'paid'])->exists()
        ) {
            throw ValidationException::withMessages(['cheques' => 'این سفارش برای بررسی چک در دسترس نیست.']);
        }
    }

    private function reserveInventory(Order $order, InventoryReservationService $inventory): void
    {
        try {
            $inventory->reserveForOrder($order);
        } catch (RuntimeException $exception) {
            if ($exception instanceof QueryException) {
                throw $exception;
            }

            throw ValidationException::withMessages(['cheques' => $exception->getMessage()]);
        }
    }
}
