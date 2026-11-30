<?php

namespace App\Services\Payments\Gateways;

use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\Contracts\InstallmentPaymentGatewayInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class BitPayGateway implements InstallmentPaymentGatewayInterface
{
    private const BASE_URL = 'https://bitpay.ir/payment/';

    public function createPayment(Order $order, Payment $payment): array
    {
        $response = $this->post('gateway-send', [
            'amount' => (int) $payment->amount * 10,
            'redirect' => config('payment.bitpay.callback_url'),
            'factorId' => $payment->id,
        ]);

        $reference = trim($response->body());
        if (in_array($reference, ['-1', '-2', '-3', '-4', '-5'], true)) {
            return ['success' => false, 'message' => 'بیت‌پی درخواست پرداخت را نپذیرفت.'];
        }

        if (! self::validReference($reference)) {
            throw new RuntimeException('Invalid BitPay payment reference.');
        }

        return [
            'success' => true,
            'authority' => 'bitpay:'.$reference,
            'payment_url' => $this->paymentUrl($reference),
        ];
    }

    public function paymentUrl(string $reference): string
    {
        return self::BASE_URL.'gateway-'.$reference.'-get';
    }

    public function verifyCallback(Payment $payment, string $reference, string $transaction): array
    {
        $result = $this->post('gateway-result-second', [
            'id_get' => $reference,
            'trans_id' => $transaction,
            'json' => 1,
        ])->json();

        if (! is_array($result) || ! in_array($result['status'] ?? null, [1, 11, '1', '11'], true)) {
            return $this->unavailable('تراکنش از بیت‌پی تأیید نشد. وضعیت آن را دوباره بررسی کنید.');
        }

        $factor = $result['factorId'] ?? null;
        $amount = $result['amount'] ?? null;
        if (! self::validReference($factor) || (string) $factor !== (string) $payment->id
            || ! self::validReference($amount) || (string) $amount !== (string) ((int) $payment->amount * 10)
        ) {
            throw new RuntimeException('BitPay verification amount or invoice mismatch.');
        }

        return [
            'success' => true,
            'transaction_id' => 'bitpay:'.$transaction,
            'amount' => (int) $payment->amount,
        ];
    }

    public static function validReference(mixed $value): bool
    {
        return (is_string($value) || is_int($value))
            && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $value) === 1;
    }

    public function verifyPayment(Payment $payment): array
    {
        return $this->unavailable('تأیید بیت‌پی به شناسه‌های بازگشت درگاه نیاز دارد.');
    }

    public function getStatus(Payment $payment): array
    {
        return $this->unavailable('وضعیت تراکنش را از پنل بیت‌پی بررسی کنید.');
    }

    public function cancelPayment(Payment $payment): array
    {
        return $this->unavailable('لغو تراکنش را از پنل بیت‌پی پیگیری کنید.');
    }

    public function refundPayment(Payment $payment): array
    {
        return $this->unavailable('بازپرداخت تراکنش را از پنل بیت‌پی پیگیری کنید.');
    }

    private function post(string $endpoint, array $fields): Response
    {
        return Http::asForm()
            ->connectTimeout(5)
            ->timeout(15)
            ->withoutRedirecting()
            ->post(self::BASE_URL.$endpoint, ['api' => config('payment.bitpay.api_key')] + $fields)
            ->throw();
    }

    private function unavailable(string $message): array
    {
        return ['success' => false, 'status' => 'unknown', 'message' => $message];
    }
}
