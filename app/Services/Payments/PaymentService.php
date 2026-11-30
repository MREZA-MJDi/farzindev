<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Services\Inventory\InventoryReservationService;
use App\Services\Payments\Gateways\BitPayGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PaymentService
{
    public function __construct(
        protected PaymentManager $paymentManager,
        protected InventoryReservationService $inventoryReservationService
    ) {
    }

    /**
     * Start a full payment or the approved BitPay cheque deposit.
     */
    public function startInstallmentPayment(
        Order $order,
        string $gateway
    ): array {
        $gateway = $this->normalizeGateway($gateway);

        $gatewayService = $this->paymentManager->driver(
            $gateway
        );

        /*
        |--------------------------------------------------------------------------
        | Create local payment attempt
        |--------------------------------------------------------------------------
        */

        $payment = DB::transaction(function () use (
            $order,
            $gateway
        ) {
            /*
             * Lock the order so two parallel requests cannot
             * create conflicting payment state.
             */
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revalidate against the current locked order. The model passed
            // into this method may have been loaded before a cancellation or
            // another payment attempt completed.
            $this->validateOrderForPayment($lockedOrder, $gateway);

            if ($lockedOrder->payments()->where('status', 'paid')->exists()) {
                throw new RuntimeException(
                    'برای این سفارش پرداخت موفق ثبت شده است.'
                );
            }

            // Never open two live gateway sessions for one order. Both could
            // succeed and charge the customer twice. Failed attempts can be
            // retried; stale attempts are closed by orders:expire-unpaid.
            $active = $lockedOrder->payments()->whereIn('status', ['pending', 'initiated'])->first();
            if ($active) {
                if ($gateway === 'bitpay' && $active->gateway === 'bitpay' && $active->status === 'initiated') {
                    return $active;
                }

                throw new RuntimeException(
                    'برای این سفارش یک پرداخت در حال انجام است. وضعیت همان پرداخت را بررسی کنید.'
                );
            }

            $cash = $lockedOrder->payment_method === 'installment'
                ? $lockedOrder->installments()->where('type', 'cash')->where('status', 'pending')->firstOrFail()
                : null;
            $amount = $this->normalizeAmount($cash?->amount ?? $lockedOrder->total);
            if ($gateway === 'bitpay' && $amount < 500) {
                throw new RuntimeException('حداقل مبلغ پرداخت بیت‌پی ۵۰۰ تومان است.');
            }

            if ($amount <= 0) {
                throw new RuntimeException(
                    'مبلغ سفارش معتبر نیست.'
                );
            }

            // Preserve actionable order/payment errors above, but refuse all
            // new attempts until the provider contract and secure config are confirmed.
            if (! $this->paymentManager->isReady($gateway)) {
                throw new RuntimeException(
                    'اتصال این درگاه هنوز تکمیل و تأیید نشده است؛ پرداختی آغاز نشده و مبلغی کسر نشده است.'
                );
            }

            // A previous failed/cancelled attempt may have released the
            // reservation. Re-reserve under row locks before opening a new
            // gateway attempt; failure prevents sending the customer to pay.
            if ($lockedOrder->inventory_issue_at !== null) {
                throw new RuntimeException('موجودی سفارش نیاز به بررسی دارد.');
            }

            $this->inventoryReservationService->reserveForOrder($lockedOrder);
            if ($gateway === 'bitpay') {
                $lockedOrder->forceFill(['inventory_reserved_at' => now()])->save();
            }

            // The provider pays only the deposit on a cheque order.
            $lockedOrder->update([
                'payment_method' => $cash ? 'installment' : 'online',
                'payment_provider' => $cash ? $lockedOrder->payment_provider : $gateway,
                'payment_status' => 'pending',
            ]);

            return Payment::create([
                'order_id' => $lockedOrder->id,

                'user_id' => $lockedOrder->user_id,

                'gateway' => $gateway,

                'amount' => $amount,

                'status' => 'pending',

                'metadata' => [
                    'payment_method' => $cash ? 'installment' : 'online',
                    'cash_installment_id' => $cash?->id,

                    'payment_flow' => 'external_gateway',

                    'order_number' =>
                        $lockedOrder->order_number,

                    'created_at' =>
                        now()->toISOString(),
                ],
            ]);
        });

        if ($gatewayService instanceof BitPayGateway && $payment->status === 'initiated') {
            $reference = substr((string) $payment->authority, strlen('bitpay:'));
            if (! $this->paymentManager->isReady($gateway) || ! BitPayGateway::validReference($reference)) {
                throw new RuntimeException('امکان ادامه پرداخت قبلی وجود ندارد.');
            }

            return ['success' => true, 'redirect_url' => $gatewayService->paymentUrl($reference)];
        }

        /*
        |--------------------------------------------------------------------------
        | Communicate with gateway
        |--------------------------------------------------------------------------
        */

        try {
            $result = $gatewayService->createPayment(
                $order->fresh(),
                $payment->fresh()
            );

            if (!($result['success'] ?? false)) {
                $this->markPaymentAsFailed(
                    $payment,
                    $result['message']
                    ?? 'Payment initialization failed.',
                    [
                        'gateway' => $gateway,
                        'response' => $result,
                    ]
                );

                return [
                    'success' => false,

                    'payment' =>
                        $payment->fresh(),

                    'gateway' => $gateway,

                    'redirect_url' => null,

                    'message' =>
                        $result['message']
                        ?? 'Payment initialization failed.',

                    'data' =>
                        $result['data'] ?? [],
                ];
            }

            $payment = $payment->fresh();

            $this->markPaymentAsInitiated(
                $payment,
                $result
            );

            $payment = $payment->fresh();

            if ($payment?->status === 'paid') {
                return [
                    'success' => true,
                    'already_paid' => true,
                    'payment' => $payment,
                    'gateway' => $gateway,
                    'redirect_url' => null,
                    'message' => 'پرداخت در همین فاصله تأیید شده است.',
                    'data' => [],
                ];
            }

            if (! $payment || $payment->status !== 'initiated') {
                return [
                    'success' => false,
                    'payment' => $payment,
                    'gateway' => $gateway,
                    'redirect_url' => null,
                    'message' => 'این درخواست پرداخت در همین فاصله منقضی یا لغو شده است؛ وضعیت سفارش را بررسی کنید.',
                    'data' => [],
                ];
            }

            $redirectUrl =
                $result['payment_url']
                ?? null;

            if (
                blank($redirectUrl)
            ) {
                $this->markPaymentAsFailed(
                    $payment,
                    'Gateway did not return a valid payment URL.',
                    [
                        'gateway' => $gateway,
                        'response' => $result,
                    ]
                );

                return [
                    'success' => false,

                    'payment' =>
                        $payment->fresh(),

                    'gateway' => $gateway,

                    'redirect_url' => null,

                    'message' =>
                        'درگاه پرداخت لینک انتقال معتبری برنگرداند.',

                    'data' =>
                        $result['data'] ?? [],
                ];
            }

            return [
                'success' => true,

                'payment' => $payment,

                'gateway' => $gateway,

                'redirect_url' => $redirectUrl,

                'message' =>
                    $result['message'] ?? null,

                'data' =>
                    $result['data'] ?? [],
            ];
        } catch (Throwable $e) {
            if ($gateway === 'bitpay') {
                Log::warning('BitPay initiation outcome is unknown.', ['payment_id' => $payment->id, 'exception' => $e::class]);

                return ['success' => false, 'message' => 'نتیجه شروع پرداخت مشخص نیست. وضعیت سفارش را پیگیری کنید.'];
            }

            report($e);

            $this->markPaymentAsFailed(
                $payment,
                'Gateway communication failed.',
                [
                    'exception' =>
                        $e::class,
                ]
            );

            return [
                'success' => false,

                'payment' =>
                    $payment->fresh(),

                'gateway' => $gateway,

                'redirect_url' => null,

                'message' =>
                    'خطایی هنگام اتصال به درگاه پرداخت رخ داد. لطفاً دوباره تلاش کنید.',

                'data' => [],
            ];
        }
    }

    /**
     * Handle normalized external gateway callback.
     */
    public function handleCallback(
        string $gateway,
        array $callbackData
    ): array {
        $gateway = $this->normalizeGateway(
            $gateway
        );

        if ($gateway === 'bitpay') {
            return $this->handleBitPayCallback($callbackData);
        }

        $payment =
            $this->findPaymentFromCallback(
                $gateway,
                $callbackData
            );

        if (!$payment) {
            return [
                'success' => false,

                'order_id' => null,

                'payment_id' => null,

                'transaction_id' => null,

                'message' =>
                    'رکورد پرداخت مربوط به این درخواست پیدا نشد.',

                'data' => [],
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Idempotency
        |--------------------------------------------------------------------------
        */

        if ($payment->isPaid()) {
            return [
                'success' => true,

                'order_id' =>
                    $payment->order_id,

                'payment_id' =>
                    $payment->id,

                'transaction_id' =>
                    $payment->transaction_id,

                'message' =>
                    'این پرداخت قبلاً با موفقیت ثبت شده است.',

                'data' => [
                    'already_paid' => true,
                ],
            ];
        }

        // Never ask a placeholder adapter to verify a real/pending transaction.
        // Keep its state untouched for manual reconciliation; a failed API
        // integration must not incorrectly mark a possibly charged order failed.
        if (! $this->paymentManager->isReady($gateway)) {
            return [
                'success' => false,
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'transaction_id' => $payment->transaction_id,
                'message' => 'اتصال رسمی این درگاه تأیید نشده است؛ وضعیت پرداخت تغییر نکرده و نیاز به بررسی دارد.',
                'data' => ['verification_skipped' => true],
            ];
        }

        $gatewayService = $this->paymentManager->driver($gateway);

        try {
            $result =
                $gatewayService->verifyPayment(
                    $payment
                );

            if (!($result['success'] ?? false)) {
                $this->markPaymentAsFailed(
                    $payment,
                    $result['message']
                    ?? 'Payment verification failed.',
                    [
                        'callback' =>
                            $callbackData,

                        'verify_response' =>
                            $result,
                    ]
                );

                return [
                    'success' => false,

                    'order_id' =>
                        $payment->order_id,

                    'payment_id' =>
                        $payment->id,

                    'transaction_id' =>
                        $payment->transaction_id,

                    'message' =>
                        'پرداخت تأیید نشد. در صورت کسر وجه، وضعیت تراکنش بررسی خواهد شد.',

                    'data' =>
                        $result['data'] ?? [],
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Amount validation
            |--------------------------------------------------------------------------
            */

            $this->validateVerifiedAmount(
                $payment,
                $result
            );

            $this->markPaymentAsPaid(
                $payment,
                $result['transaction_id']
                ?? null,
                [
                    'callback' =>
                        $callbackData,

                    'verify_response' =>
                        $result,
                ]
            );

            $freshPayment =
                $payment->fresh();

            return [
                'success' => true,

                'order_id' =>
                    $freshPayment->order_id,

                'payment_id' =>
                    $freshPayment->id,

                'transaction_id' =>
                    $freshPayment->transaction_id,

                'message' =>
                    'پرداخت با موفقیت تأیید شد.',

                'data' =>
                    $result['data'] ?? [],
            ];
        } catch (RuntimeException $e) {
            report($e);

            /*
             * If verification reached a business/security
             * mismatch, payment must not be marked as paid.
             */
            $this->markPaymentAsFailed(
                $payment,
                $e->getMessage(),
                [
                    'callback' =>
                        $callbackData,

                    'verification_error' =>
                        $e::class,
                ]
            );

            return [
                'success' => false,

                'order_id' =>
                    $payment->order_id,

                'payment_id' =>
                    $payment->id,

                'transaction_id' =>
                    $payment->transaction_id,

                'message' =>
                    'اطلاعات پرداخت با سفارش مطابقت ندارد.',

                'data' => [],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,

                'order_id' =>
                    $payment->order_id,

                'payment_id' =>
                    $payment->id,

                'transaction_id' =>
                    $payment->transaction_id,

                'message' =>
                    'خطایی هنگام تأیید پرداخت رخ داد.',

                'data' => [],
            ];
        }
    }

    private function handleBitPayCallback(array $callbackData): array
    {
        $reference = $callbackData['id_get'] ?? null;
        $transaction = $callbackData['trans_id'] ?? null;

        if (! BitPayGateway::validReference($reference) || ! BitPayGateway::validReference($transaction)) {
            return ['success' => false, 'message' => 'شناسه بازگشت بیت‌پی معتبر نیست.'];
        }

        $payment = Payment::query()->where('gateway', 'bitpay')->where('authority', 'bitpay:'.$reference)->first();
        if (! $payment) {
            return ['success' => false, 'message' => 'پرداخت بیت‌پی پیدا نشد.'];
        }

        if ($payment->isPaid()) {
            return [
                'success' => $payment->transaction_id === 'bitpay:'.$transaction,
                'order_id' => $payment->order_id,
            ];
        }

        if (! $this->paymentManager->isReady('bitpay')) {
            return ['success' => false, 'message' => 'استعلام بیت‌پی در حال حاضر در دسترس نیست.'];
        }

        try {
            $result = app(BitPayGateway::class)->verifyCallback($payment, (string) $reference, (string) $transaction);
            if (! $result['success']) {
                return $result;
            }

            $this->validateVerifiedAmount($payment, $result);
            $this->markPaymentAsPaid($payment, $result['transaction_id']);

            return [
                'success' => $payment->fresh()->transaction_id === $result['transaction_id'],
                'order_id' => $payment->order_id,
            ];
        } catch (Throwable $exception) {
            Log::warning('BitPay verification requires reconciliation.', [
                'payment_id' => $payment->id,
                'exception' => $exception::class,
            ]);

            return ['success' => false, 'message' => 'پرداخت هنوز تأیید نشده است. در صورت کسر وجه، شماره تراکنش را به پشتیبانی بدهید.'];
        }
    }

    /**
     * Verify an existing payment.
     */
    public function verifyPayment(
        Payment $payment
    ): array {
        if ($payment->isPaid()) {
            return [
                'success' => true,

                'payment' => $payment,

                'order' =>
                    $payment->order,

                'message' =>
                    'Payment is already paid.',
            ];
        }

        $gateway =
            $this->normalizeGateway(
                $payment->gateway
            );

        if (! $this->paymentManager->isReady($gateway)) {
            return [
                'success' => false,
                'payment' => $payment,
                'order' => $payment->order,
                'message' => 'اتصال رسمی این درگاه تأیید نشده است؛ وضعیت پرداخت تغییر نکرد.',
            ];
        }

        try {
            $gatewayService =
                $this->paymentManager->driver(
                    $gateway
                );

            $result =
                $gatewayService->verifyPayment(
                    $payment
                );

            if (!($result['success'] ?? false)) {
                if ($gateway !== 'bitpay') {
                    $this->markPaymentAsFailed(
                        $payment,
                        $result['message'] ?? 'Payment verification failed.',
                        ['verify_response' => $result]
                    );
                }

                return [
                    'success' => false,

                    'payment' =>
                        $payment->fresh(),

                    'order' =>
                        $payment->order?->fresh(),

                    'message' =>
                        $result['message']
                        ?? 'Payment verification failed.',
                ];
            }

            $this->validateVerifiedAmount(
                $payment,
                $result
            );

            $this->markPaymentAsPaid(
                $payment,
                $result['transaction_id']
                ?? null,
                [
                    'verify_response' =>
                        $result,
                ]
            );

            return [
                'success' => true,

                'payment' =>
                    $payment->fresh(),

                'order' =>
                    $payment->order?->fresh(),

                'message' =>
                    $result['message']
                    ?? 'Payment verified successfully.',
            ];
        } catch (RuntimeException $e) {
            report($e);

            $this->markPaymentAsFailed(
                $payment,
                $e->getMessage(),
                [
                    'verification_error' =>
                        $e::class,
                ]
            );

            return [
                'success' => false,

                'payment' =>
                    $payment->fresh(),

                'order' =>
                    $payment->order?->fresh(),

                'message' =>
                    'اطلاعات پرداخت معتبر نیست.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,

                'payment' =>
                    $payment->fresh(),

                'order' =>
                    $payment->order?->fresh(),

                'message' =>
                    'خطایی در تأیید پرداخت رخ داد.',
            ];
        }
    }

    /**
     * Get payment status from gateway.
     */
    public function getStatus(
        Payment $payment
    ): array {
        $gateway =
            $this->normalizeGateway(
                $payment->gateway
            );

        if (! $this->paymentManager->isReady($gateway)) {
            return [
                'success' => false,
                'status' => 'unknown',
                'message' => 'اتصال رسمی این درگاه تأیید نشده است؛ وضعیت از ارائه‌دهنده استعلام نشد.',
                'data' => ['status_check_skipped' => true],
            ];
        }

        try {
            $gatewayService =
                $this->paymentManager->driver(
                    $gateway
                );

            return $gatewayService->getStatus(
                $payment
            );
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,

                'status' => 'unknown',

                'message' =>
                    'امکان دریافت وضعیت پرداخت وجود ندارد.',

                'data' => [],
            ];
        }
    }

    /**
     * Cancel unpaid payment.
     */
    public function cancelPayment(
        Payment $payment
    ): array {
        if ($payment->isPaid()) {
            return [
                'success' => false,

                'message' =>
                    'پرداخت موفق را نمی‌توان لغو کرد.',
            ];
        }

        if (
            $payment->status === 'cancelled'
        ) {
            return [
                'success' => true,

                'message' =>
                    'این پرداخت قبلاً لغو شده است.',
            ];
        }

        $gateway =
            $this->normalizeGateway(
                $payment->gateway
            );

        if (! $this->paymentManager->isReady($gateway)) {
            return [
                'success' => false,
                'message' => 'اتصال رسمی این درگاه تأیید نشده است؛ لغو پرداخت از راه دور انجام نشد.',
            ];
        }

        try {
            $gatewayService =
                $this->paymentManager->driver(
                    $gateway
                );

            $result =
                $gatewayService->cancelPayment(
                    $payment
                );

            if ($result['success'] ?? false) {
                DB::transaction(
                    function () use (
                        $payment,
                        $result
                    ) {
                        $lockedOrder = Order::query()
                            ->whereKey($payment->order_id)
                            ->lockForUpdate()
                            ->first();

                        if (! $lockedOrder) {
                            return;
                        }

                        $lockedPayment = Payment::query()
                            ->whereKey($payment->id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($lockedPayment->status === 'paid') {
                            return;
                        }

                        $lockedPayment->update([
                            'status' => 'cancelled',
                            'metadata' => array_merge(
                                $lockedPayment->metadata ?? [],
                                [
                                    'cancel_response' => $result,
                                    'cancelled_at' => now()->toISOString(),
                                ]
                            ),
                        ]);

                        $this->syncOrderPaymentStatus($lockedOrder);
                        $this->releaseInventoryIfNoActivePaymentAttempts($lockedOrder);
                    }
                );
            }

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,

                'message' =>
                    'لغو پرداخت انجام نشد.',

                'data' => [],
            ];
        }
    }

    /**
     * Refund a paid payment.
     */
    public function refundPayment(
        Payment $payment
    ): array {
        if (! $payment->isPaid()) {
            return [
                'success' => false,

                'message' =>
                    'فقط پرداخت موفق قابل استرداد است.',
            ];
        }

        $gateway =
            $this->normalizeGateway(
                $payment->gateway
            );

        if (! $this->paymentManager->isReady($gateway)) {
            return [
                'success' => false,
                'message' => 'اتصال رسمی این درگاه تأیید نشده است؛ استرداد خودکار انجام نشد و باید دستی بررسی شود.',
            ];
        }

        try {
            $gatewayService =
                $this->paymentManager->driver(
                    $gateway
                );

            $result =
                $gatewayService->refundPayment(
                    $payment
                );

            if ($result['success'] ?? false) {
                DB::transaction(
                    function () use (
                        $payment,
                        $result
                    ) {
                        $lockedOrder = Order::query()
                            ->whereKey($payment->order_id)
                            ->lockForUpdate()
                            ->first();

                        if (! $lockedOrder) {
                            return;
                        }

                        $lockedPayment = Payment::query()
                            ->whereKey($payment->id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($lockedPayment->status !== 'paid') {
                            return;
                        }

                        $lockedPayment->update([
                            'status' => 'refunded',
                            'metadata' => array_merge(
                                $lockedPayment->metadata ?? [],
                                [
                                    'refund_response' => $result,
                                    'refunded_at' => now()->toISOString(),
                                ]
                            ),
                        ]);

                        $this->syncOrderPaymentStatus($lockedOrder);
                    }
                );
            }

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,

                'message' =>
                    'استرداد وجه انجام نشد.',

                'data' => [],
            ];
        }
    }

    /**
     * Mark payment as initiated.
     */
    protected function markPaymentAsInitiated(
        Payment $payment,
        array $result
    ): void {
        DB::transaction(
            function () use (
                $payment,
                $result
            ) {
                $lockedPayment =
                    Payment::query()
                        ->whereKey(
                            $payment->id
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                // A gateway init response may arrive after a timeout or
                // expiry job has already moved this attempt to a terminal state.
                // Only the original pending attempt may become initiated.
                if ($lockedPayment->status !== 'pending') {
                    return;
                }

                $lockedPayment->update([
                    'status' =>
                        'initiated',

                    'authority' =>
                        $result['authority']
                        ?? $lockedPayment->authority,

                    'transaction_id' =>
                        $result['transaction_id']
                        ?? $lockedPayment->transaction_id,

                    'metadata' =>
                        array_merge(
                            $lockedPayment->metadata ?? [],
                            [
                                'create_response' =>
                                    $result,

                                'initiated_at' =>
                                    now()->toISOString(),
                            ]
                        ),
                ]);
            }
        );
    }

    /**
     * Mark payment as paid.
     */
    protected function markPaymentAsPaid(
        Payment $payment,
        ?string $transactionId = null,
        array $extraMetadata = []
    ): void {
        DB::transaction(
            function () use (
                $payment,
                $transactionId,
                $extraMetadata
            ) {
                // Use one lock order for all payment-state transitions:
                // parent order first, then the payment attempt.
                $order = Order::query()
                    ->whereKey($payment->order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPayment = Payment::query()
                    ->whereKey($payment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /*
                 * Idempotency.
                 */
                if (
                    $lockedPayment->status === 'paid'
                ) {
                    return;
                }

                /*
                 * A refunded/cancelled payment must not
                 * magically become paid without a new attempt.
                 */
                if (
                    in_array(
                        $lockedPayment->status,
                        [
                            'cancelled',
                            'refunded',
                        ],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'این تلاش پرداخت دیگر قابل تأیید نیست.'
                    );
                }

                $cashId = $lockedPayment->metadata['cash_installment_id'] ?? null;
                $cash = $cashId ? $order->installments()->where('type', 'cash')->findOrFail($cashId) : null;

                $duplicate = $order->payments()->where('status', 'paid')->exists();
                if ($duplicate) {
                    $extraMetadata['duplicate_payment'] = true;
                }

                $lockedPayment->update([
                    'status' =>
                        'paid',

                    'transaction_id' =>
                        $transactionId
                        ?? $lockedPayment->transaction_id,

                    'paid_at' =>
                        now(),

                    'metadata' =>
                        array_merge(
                            $lockedPayment->metadata ?? [],
                            $extraMetadata,
                            [
                                'paid_at' =>
                                    now()->toISOString(),
                            ]
                        ),
                ]);

                if ($duplicate) {
                    Log::critical('Multiple verified payments for one order.', [
                        'order_id' => $order->id,
                        'payment_id' => $lockedPayment->id,
                    ]);

                    return;
                }

                if ($cash && $cash->status !== 'paid') {
                    $cash->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
                }

                $order->update([
                    'payment_status' => $cash && $order->installments()->where('status', '!=', 'paid')->exists()
                        ? 'pending'
                        : 'paid',
                    'payment_method' => $cash ? 'installment' : 'online',
                    'payment_provider' => $cash ? $order->payment_provider : $lockedPayment->gateway,
                    'status' => $order->status === 'cancelled'
                        ? ($cash ? 'processing' : 'pending')
                        : $order->status,
                ]);

                $this->inventoryReservationService->commitForPaidOrder(
                    $order->fresh()
                );
            }
        );
    }

    /**
     * Mark payment as failed and synchronize order state.
     */
    protected function markPaymentAsFailed(
        Payment $payment,
        ?string $message = null,
        array $data = []
    ): void {
        DB::transaction(
            function () use (
                $payment,
                $message,
                $data
            ) {
                // Match expiry/success/cancellation lock order: order -> payment.
                $lockedOrder = Order::query()
                    ->whereKey($payment->order_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedOrder) {
                    return;
                }

                $lockedPayment = Payment::query()
                    ->whereKey($payment->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedPayment) {
                    return;
                }

                // A concurrent successful attempt or refund must not be downgraded.
                if (in_array($lockedPayment->status, ['paid', 'refunded', 'cancelled'], true)) {
                    return;
                }

                $lockedPayment->update([
                    'status' => 'failed',
                    'metadata' => array_merge(
                        $lockedPayment->metadata ?? [],
                        [
                            'failure_message' => $message,
                            'failure_response' => $data,
                            'failed_at' => now()->toISOString(),
                        ]
                    ),
                ]);

                $this->syncOrderPaymentStatus($lockedOrder);
                $this->releaseInventoryIfNoActivePaymentAttempts($lockedOrder);
            }
        );
    }

    /**
     * Synchronize order payment status from its attempts.
     */
    protected function syncOrderPaymentStatus(
        ?Order $order
    ): void {
        if (! $order) {
            return;
        }

        /*
         * A paid attempt always wins.
         */
        $paid = $order->payments()->where('status', 'paid')->get();

        if ($paid->isNotEmpty()) {
            $depositOnly = $paid->every(fn (Payment $payment) => isset($payment->metadata['cash_installment_id']));
            $order->update([
                'payment_status' => $depositOnly && $order->installments()->where('status', '!=', 'paid')->exists()
                    ? 'pending'
                    : 'paid',
            ]);

            return;
        }

        /*
         * If another attempt is still active,
         * the order remains payable.
         */
        $hasActive =
            $order->payments()
                ->whereIn(
                    'status',
                    [
                        'pending',
                        'initiated',
                    ]
                )
                ->exists();

        if ($hasActive) {
            $order->update([
                'payment_status' => 'pending',
            ]);

            return;
        }

        /*
         * No paid or active attempt remains.
         */
        $hasRefunded =
            $order->payments()
                ->where(
                    'status',
                    'refunded'
                )
                ->exists();

        if ($hasRefunded) {
            $order->update([
                'payment_status' => 'refunded',
            ]);

            return;
        }

        $order->update([
            'payment_status' => 'failed',
        ]);
    }

    /**
     * Release stock only when no successful or in-flight payment attempt
     * remains. This lets customers retry a failed gateway attempt safely.
     */
    protected function releaseInventoryIfNoActivePaymentAttempts(
        ?Order $order
    ): void {
        if (! $order) {
            return;
        }

        $order = $order->fresh();

        if (! $order || $order->payment_status === 'paid') {
            return;
        }

        if ($order->payments()->where('status', 'paid')->exists()) {
            return;
        }

        if ($order->payments()->whereIn('status', ['pending', 'initiated'])->exists()) {
            return;
        }

        $this->inventoryReservationService->releaseForOrder($order);
    }

    /**
     * Find local payment from callback data.
     */
    protected function findPaymentFromCallback(
        string $gateway,
        array $callbackData
    ): ?Payment {
        /*
        |--------------------------------------------------------------------------
        | 1. Local payment ID
        |--------------------------------------------------------------------------
        */

        foreach ([
                     'payment_id',
                     'paymentId',
                 ] as $key) {
            if (
                isset($callbackData[$key])
                && is_numeric($callbackData[$key])
            ) {
                $payment =
                    Payment::query()
                        ->whereKey(
                            (int) $callbackData[$key]
                        )
                        ->where(
                            'gateway',
                            $gateway
                        )
                        ->first();

                if ($payment) {
                    return $payment;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Authority / Transaction / Provider reference
        |--------------------------------------------------------------------------
        */

        foreach ([
                     'authority',
                     'Authority',
                     'transaction_id',
                     'transactionId',
                     'tracking_code',
                     'trackingCode',
                     'token',
                     'Token',
                     'reference_id',
                     'referenceId',
                     'invoice_id',
                     'invoiceId',
                 ] as $key) {
            if (
                ! array_key_exists(
                    $key,
                    $callbackData
                )
                || ! is_scalar($callbackData[$key])
                || blank($callbackData[$key])
            ) {
                continue;
            }

            $value =
                (string) $callbackData[$key];

            $payment =
                Payment::query()
                    ->where(
                        'gateway',
                        $gateway
                    )
                    ->where(
                        function (Builder $query) use (
                            $value
                        ) {
                            $query
                                ->where(
                                    'authority',
                                    $value
                                )
                                ->orWhere(
                                    'transaction_id',
                                    $value
                                );
                        }
                    )
                    ->latest('id')
                    ->first();

            if ($payment) {
                return $payment;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | 3. Internal order number
        |--------------------------------------------------------------------------
        |
        | This is only a fallback.
        | Final authenticity still depends on gateway verification.
        |
        */

        foreach ([
                     'order_number',
                     'orderNumber',
                     'merchant_order_id',
                     'merchantOrderId',
                 ] as $key) {
            if (
                ! array_key_exists(
                    $key,
                    $callbackData
                )
                || ! is_scalar($callbackData[$key])
                || blank($callbackData[$key])
            ) {
                continue;
            }

            $order =
                Order::query()
                    ->where(
                        'order_number',
                        $callbackData[$key]
                    )
                    ->first();

            if (! $order) {
                continue;
            }

            return $order
                ->payments()
                ->where(
                    'gateway',
                    $gateway
                )
                ->whereIn(
                    'status',
                    [
                        'pending',
                        'initiated',
                    ]
                )
                ->latest('id')
                ->first();
        }

        return null;
    }

    /**
     * Validate verified gateway amount.
     */
    protected function validateVerifiedAmount(
        Payment $payment,
        array $result
    ): void {
        $order = $payment->order;

        if (! $order) {
            throw new RuntimeException(
                'سفارش مربوط به پرداخت پیدا نشد.'
            );
        }

        $expectedPaymentAmount = $this->normalizeAmount($payment->amount);

        if ($expectedPaymentAmount <= 0) {
            throw new RuntimeException(
                'مبلغ پرداخت معتبر نیست.'
            );
        }

        // A gateway callback must carry an amount from the server-side
        // verification response. Missing metadata on an older payment row
        // must never turn a partial/ambiguous verification into a paid order.
        if (
            ! array_key_exists('amount', $result)
            || $result['amount'] === null
            || $result['amount'] === ''
        ) {
            throw new RuntimeException(
                'Gateway verification did not return a verified amount.'
            );
        }

        $receivedAmount = $this->normalizeAmount($result['amount']);

        if ($expectedPaymentAmount !== $receivedAmount) {
            throw new RuntimeException(
                'Payment amount mismatch.'
            );
        }

        $cashId = $payment->metadata['cash_installment_id'] ?? null;
        $cash = $cashId ? $order->installments()->where('type', 'cash')->findOrFail($cashId) : null;
        $orderAmount = $this->normalizeAmount($cash?->amount ?? $order->total);

        if ($expectedPaymentAmount !== $orderAmount) {
            throw new RuntimeException(
                'Payment amount does not match order total.'
            );
        }
    }

    /**
     * Validate order state before initiating online payment.
     */
    protected function validateOrderForPayment(
        Order $order,
        string $gateway
    ): void {
        if (
            $order->payment_status === 'paid'
        ) {
            throw new RuntimeException(
                'این سفارش قبلاً پرداخت شده است.'
            );
        }

        if (
            $order->status === 'cancelled'
        ) {
            throw new RuntimeException(
                'سفارش لغو شده قابل پرداخت نیست.'
            );
        }

        if (
            (float) $order->total <= 0
        ) {
            throw new RuntimeException(
                'مبلغ سفارش معتبر نیست.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Installment-created order is still payable only
        | through its correct installment flow.
        |--------------------------------------------------------------------------
        */

        if (
            $order->payment_method === 'installment'
            && ($gateway !== 'bitpay' || $order->cheque_review_status !== 'approved'
                || $order->status !== 'processing'
                || ! $order->installments()->where('type', 'cash')->where('status', 'pending')->exists())
        ) {
            throw new RuntimeException(
                'برای این سفارش ابتدا باید فرآیند پرداخت اقساطی ادامه پیدا کند.'
            );
        }
    }

    /**
     * Normalize gateway.
     */
    protected function normalizeGateway(
        string $gateway
    ): string {
        return strtolower(
            trim($gateway)
        );
    }

    /**
     * Normalize monetary values.
     *
     * Current database stores money with decimals, but
     * the project works with whole تومان for gateway comparison.
     */
    protected function normalizeAmount(
        mixed $amount
    ): int {
        return (int) round(
            (float) $amount
        );
    }
}
