<?php

namespace App\Repository\Services\SSLPayment;

use Exception;
use Illuminate\Support\Facades\Http;

class SSLPaymentService
{
    // Set SSLCOMMERZ_URL=https://securepay.sslcommerz.com in .env to take real payments.
    private function url($path)
    {
        return rtrim(env('SSLCOMMERZ_URL', 'https://dev-securepay.sslcommerz.com'), '/') . $path;
    }

    private function credentials()
    {
        return [
            'store_id' => env('STORE_ID'),
            'store_passwd' => env('STORE_PASSWORD'),
        ];
    }

    public function initSSLTransaction($data)
    {
        try {
            $response = Http::asForm()->timeout(15)->post($this->url('/gwprocess/v4/api.php'), $data + $this->credentials());
            $sslResponse = $response->json();
            if (!empty($sslResponse['GatewayPageURL'])) {
                return [
                    'status' => 'success',
                    'url' => $sslResponse['GatewayPageURL'],
                    'tran_id' => $data['tran_id'],
                    'message' => 'Redirect to SSLCommerz gateway'
                ];
            }

            return ['status' => 'failed', 'message' => 'SSLCommerz gateway initialization failed'];
        } catch (Exception $ex) {
            return ['status' => 'failed', 'message' => $ex->getMessage()];
        }
    }

    /**
     * Ask the gateway about a payment. Never trust the callback itself: anyone can post to it.
     *
     * @return array|null the payment, or null when it is not a completed one
     */
    public function verifyPayment($valId)
    {
        try {
            $payment = Http::timeout(15)->get($this->url('/validator/api/validationserverAPI.php'), [
                'val_id' => $valId,
                'v' => 1,
                'format' => 'json',
            ] + $this->credentials())->json();
        } catch (Exception $ex) {
            // The original message contains the URL with the store password, and callers log it.
            throw new Exception('SSLCommerz validation request failed: ' . get_class($ex));
        }

        if (!in_array($payment['status'] ?? null, ['VALID', 'VALIDATED'], true)) {
            return null;
        }

        return ['val_id' => $valId] + $payment;
    }
}
