<?php
declare(strict_types=1);
namespace CourierFlow\Payments;

use CourierFlow\Config;
use CourierFlow\Support\LogisticsException;

/**
 * WP1 - talks to the external MockGateway API (our gateway uses MockGateway's "Stripe" template).
 *
 * Only two calls are needed:
 *   1. createPayment()  POST /api/pg/{slug}/init          start a payment, get the checkout page URL
 *   2. fetchStatus()    GET  /api/pg/{slug}/verify/{id}   ask what really happened
 *
 * Amounts are sent in CENTS (9.70 EUR -> 970), like the real Stripe API: integers avoid rounding errors.
 * (MockGateway's own checkout page displays the cent value without dividing by 100 - a display quirk.)
 *
 * Simulation mode (payment_mode = 'simulation') replaces MockGateway with our own page
 * payment-simulator.html - a fallback for the live demo if MockGateway or the network is down.
 */
final class MockGatewayClient {
    private const BASE_URL = 'https://mockgateway.com/api/pg/';

    public function __construct(
        private string $slug,
        private string $apiKey,
        private bool $simulation = false,
    ) {}

    public static function fromConfig(): self {
        return new self(Config::mockGatewaySlug(), Config::mockGatewayKey(), Config::paymentMode() === 'simulation');
    }

    /**
     * Starts a payment at the gateway.
     * @return array{id: string, url: string} the gateway's payment id + the checkout page for the client
     */
    public function createPayment(int $amountCents, string $currency, string $returnUrl, string $description): array {
        if ($amountCents <= 0) throw LogisticsException::invalid('Amount must be positive');

        if ($this->simulation) {
            $id = 'SIM_' . bin2hex(random_bytes(8));
            $base = substr($returnUrl, 0, (int)strrpos($returnUrl, '/') + 1);
            return ['id' => $id, 'url' => $base . 'payment-simulator.html?' . http_build_query([
                'payment_intent' => $id, 'amount' => $amountCents, 'currency' => $currency, 'return' => $returnUrl,
            ])];
        }

        $response = $this->request('POST', 'init', [
            'amount' => $amountCents,
            'currency' => $currency,
            'return_url' => $returnUrl,
            'description' => $description,
        ]);
        // Stripe format: the checkout page is in next_action.redirect_to_url.url
        $id = $response['id'] ?? null;
        $url = $response['next_action']['redirect_to_url']['url'] ?? null;
        if (!is_string($id) || !is_string($url)) {
            throw new LogisticsException('Unexpected answer from MockGateway', 502);
        }
        return ['id' => $id, 'url' => $url];
    }

    /**
     * Asks the gateway for the real status of a payment. We never trust the status in the
     * redirect URL, because anyone could type "redirect_status=succeeded" into the address bar.
     * @return string 'Succeeded', 'Failed' or 'Pending'
     */
    public function fetchStatus(string $gatewayPaymentId): string {
        if ($this->simulation) {
            // payment-simulator.html stores the chosen outcome in the server-side session (POST /payments/simulate).
            return self::normalizeStatus((string)($_SESSION['simulated_payments'][$gatewayPaymentId] ?? 'pending'));
        }
        $response = $this->request('GET', 'verify/' . rawurlencode($gatewayPaymentId));
        // Stripe reports a declined card as "requires_payment_method" + an error object.
        if (!empty($response['last_payment_error'])) return 'Failed';
        return self::normalizeStatus((string)($response['status'] ?? 'pending'));
    }

    /** Maps the gateway's wording to the three values our database uses. */
    public static function normalizeStatus(string $gatewayStatus): string {
        $status = strtolower(trim($gatewayStatus));
        return match (true) {
            in_array($status, ['succeeded', 'success', 'paid'], true) => 'Succeeded',
            in_array($status, ['failed', 'declined', 'canceled', 'cancelled', 'expired', 'timeout', 'error'], true) => 'Failed',
            default => 'Pending', // e.g. processing, requires_action, requires_payment_method
        };
    }

    /** One HTTPS request to MockGateway, returns the decoded JSON. */
    private function request(string $method, string $path, ?array $body = null): array {
        if ($this->slug === '' || $this->apiKey === '') {
            throw new LogisticsException('MockGateway is not configured (see api/config.example.php)', 500);
        }
        $curl = curl_init(self::BASE_URL . rawurlencode($this->slug) . '/' . $path);
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'Accept: application/json'];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        // MAMP/XAMPP PHP sometimes has no certificate list; macOS ships one here.
        if (!ini_get('curl.cainfo') && is_file('/etc/ssl/cert.pem')) $options[CURLOPT_CAINFO] = '/etc/ssl/cert.pem';
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) throw new LogisticsException('Cannot reach MockGateway: ' . $error, 502);
        $data = json_decode((string)$raw, true);
        if ($httpCode >= 400 || !is_array($data)) {
            error_log("[MockGateway] HTTP $httpCode: " . substr((string)$raw, 0, 500));
            throw new LogisticsException("Payment provider error (HTTP $httpCode)", 502);
        }
        return $data;
    }
}
