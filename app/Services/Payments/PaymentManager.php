<?php

namespace App\Services\Payments;

use App\Services\Payments\Contracts\InstallmentPaymentGatewayInterface;
use App\Services\Payments\Gateways\BitPayGateway;
use App\Services\Payments\Gateways\DigiPayGateway;
use App\Services\Payments\Gateways\SnapPayGateway;
use App\Services\Payments\Gateways\TorobPayGateway;
use InvalidArgumentException;

class PaymentManager
{
    /**
     * Provider adapters listed here must implement the provider's actual
     * signed/authenticated merchant API contract and verified callback flow.
     *
     * Placeholder adapters remain disabled until their contracts are mapped.
     */
    public function isReady(string $gateway): bool
    {
        if (strtolower($gateway) !== 'bitpay' || config('payment.bitpay.enabled') !== true) {
            return false;
        }

        $key = config('payment.bitpay.api_key');
        $url = config('payment.bitpay.callback_url');
        if (! is_string($key) || ! preg_match('/^\S{52}$/D', $key)
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $callback = parse_url($url);

        return ($callback['scheme'] ?? '') === 'https'
            && ! isset($callback['user'])
            && ! isset($callback['pass'])
            && ! isset($callback['query'])
            && ! isset($callback['fragment'])
            && ($callback['path'] ?? '') === '/checkout/payment/callback/bitpay';
    }

    /**
     * Resolve an installment payment gateway.
     */
    public function driver(
        string $gateway
    ): InstallmentPaymentGatewayInterface {
        return match (strtolower($gateway)) {
            'bitpay' => app(BitPayGateway::class),
            'digipay' =>
            app(DigiPayGateway::class),

            'snappay' =>
            app(SnapPayGateway::class),

            'torobpay' =>
            app(TorobPayGateway::class),

            default =>
            throw new InvalidArgumentException(
                "Unsupported payment gateway [{$gateway}]."
            ),
        };
    }
}
