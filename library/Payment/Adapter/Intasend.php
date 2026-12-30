<?php
/**
 * FOSSBilling IntaSend Payment Gateway
 * Hosted checkout integration for FOSSBilling.
 *
 * @author Davis Vawiz
 * @version 1.0.0
 * @license MIT
 */

class Payment_Adapter_Intasend implements FOSSBilling\InjectionAwareInterface
{
    protected ?Pimple\Container $di = null;
    private string $publicKey;
    private string $secretKey;

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public function __construct(private $config)
    {
        $testMode = !empty($config['test_mode']);
        $this->publicKey = (string) ($testMode
            ? ($config['test_public_key'] ?? '')
            : ($config['public_key'] ?? ''));
        $this->secretKey = (string) ($testMode
            ? ($config['test_secret_key'] ?? '')
            : ($config['secret_key'] ?? ''));

        if ($this->publicKey === '') {
            throw new Payment_Exception('IntaSend publishable key is missing');
        }
        if ($this->secretKey === '') {
            throw new Payment_Exception('IntaSend secret key is missing');
        }
    }

    public static function getConfig()
    {
        return [
            'supports_one_time_payments' => true,
            'description' => 'IntaSend hosted checkout (M-Pesa, cards and supported payment methods)',
            'logo' => [
                'logo' => 'intasend.png',
                'height' => '40px',
                'width' => '150px',
            ],
            'form' => [
                'public_key' => ['text', ['label' => 'Live Publishable Key']],
                'secret_key' => ['text', ['label' => 'Live Secret Key']],
                'test_public_key' => ['text', ['label' => 'Test Publishable Key', 'required' => false]],
                'test_secret_key' => ['text', ['label' => 'Test Secret Key', 'required' => false]],
                'test_mode' => ['checkbox', ['label' => 'Enable Test Mode', 'required' => false]],
            ],
        ];
    }

    public function getHtml($api_admin, $invoice_id, $subscription)
    {
        $invoice = $this->di['db']->load('Invoice', $invoice_id);
        return $this->_generateForm($invoice);
    }

    protected function getAmount(Model_Invoice $invoice): float
    {
        $invoiceService = $this->di['mod_service']('Invoice');
        return round((float) $invoiceService->getTotalWithTax($invoice), 2);
    }

    /** Make a JSON request to the IntaSend API and return its decoded response. */
    private function apiRequest(string $path, array $payload, bool $useSecret = false): array
    {
        if (!function_exists('curl_init')) {
            throw new Payment_Exception('The PHP cURL extension is required for IntaSend payments');
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($useSecret) {
            $headers[] = 'Authorization: Bearer ' . $this->secretKey;
        } else {
            $headers[] = 'X-IntaSend-Public-API-Key: ' . $this->publicKey;
        }

        $curl = curl_init('https://api.intasend.com/api/v1/' . ltrim($path, '/'));
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        ]);
        $response = curl_exec($curl);
        $curlError = curl_error($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($response === false) {
            throw new Payment_Exception('IntaSend API connection failed: ' . $curlError);
        }
        $decoded = json_decode($response, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            // IntaSend may return validation details under different keys (including errors).
            // Surface the response body so an admin can identify invalid fields instead of
            // seeing only the unhelpful generic "API request failed" message.
            $message = null;
            if (is_array($decoded)) {
                foreach (['detail', 'message', 'error', 'errors', 'non_field_errors'] as $key) {
                    if (isset($decoded[$key]) && $decoded[$key] !== '') {
                        $value = $decoded[$key];
                        $message = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES);
                        break;
                    }
                }
            }
            if (!$message) {
                $message = trim(strip_tags((string) $response));
            }
            if ($message === '') {
                $message = 'Empty or unrecognized API error response';
            }
            // Avoid logging or displaying credential headers; only the response body is used.
            $message = substr($message, 0, 1200);
            throw new Payment_Exception('IntaSend API error (' . $httpCode . '): ' . $message);
        }
        return $decoded;
    }

    public function processTransaction($api_admin, $id, $data, $gateway_id)
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        if ($tx->status === 'processed') {
            return;
        }

        try {
            $checkoutId = (string) ($data['get']['checkout_id'] ?? $data['get']['id'] ?? '');
            $signature = (string) ($data['get']['signature'] ?? '');
            if ($checkoutId === '' || $signature === '') {
                throw new Payment_Exception('Missing IntaSend checkout verification details');
            }

            // First fetch checkout details using the public key. Never trust the redirect alone.
            $details = $this->apiRequest('checkout/details/', [
                'checkout_id' => $checkoutId,
                'signature' => $signature,
            ], false);

            $invoiceData = $details['invoice'] ?? $details['payment']['invoice'] ?? $details;
            $providerInvoiceId = (string) ($invoiceData['invoice_id'] ?? $details['invoice_id'] ?? '');

            // The checkout details response is tied to the checkout ID and signature. Its api_ref
            // is the reference supplied when the checkout was created; use that as the canonical
            // reference instead of comparing the payment-status response to whichever Transaction
            // row FOSSBilling happens to pass into this callback.
            $checkoutReference = (string) ($invoiceData['api_ref'] ?? $details['api_ref'] ?? '');
            if ($checkoutReference === '') {
                throw new Payment_Exception('IntaSend checkout did not return its payment reference');
            }

            // The browser return is not trusted, but when it includes api_ref it must agree with
            // the provider-verified checkout details.
            $returnedReference = (string) ($data['get']['api_ref'] ?? '');
            if ($returnedReference !== '' && !hash_equals($checkoutReference, $returnedReference)) {
                throw new Payment_Exception('IntaSend return reference does not match the verified checkout');
            }

            // Ensure this provider checkout reference was originally created for this FOSSBilling
            // invoice. The adapter creates a Transaction row before redirecting to IntaSend; the
            // callback may be processed with a different transaction row by FOSSBilling.
            $storedReferenceTx = $this->di['db']->findOne(
                'Transaction',
                'invoice_id = ? AND txn_id = ?',
                [$tx->invoice_id, $checkoutReference]
            );
            $currentTransactionMatches = hash_equals((string) ($tx->txn_id ?? ''), $checkoutReference);
            if (!$storedReferenceTx && !$currentTransactionMatches) {
                throw new Payment_Exception('IntaSend payment reference is not linked to this invoice');
            }

            // Where the checkout response exposes an invoice ID, independently verify its status
            // with the authenticated payment-status endpoint.
            if ($providerInvoiceId !== '') {
                $statusResponse = $this->apiRequest('payment/status/', ['invoice_id' => $providerInvoiceId], true);
                $payment = $statusResponse['invoice'] ?? $statusResponse;
            } else {
                $payment = $invoiceData;
            }

            $paid = ($payment['state'] ?? '') === 'COMPLETE'
                || !empty($details['paid']) || !empty($invoiceData['paid']);
            if (!$paid) {
                throw new Payment_Exception('IntaSend payment has not been confirmed as complete');
            }

            $invoice = $this->di['db']->getExistingModelById('Invoice', $tx->invoice_id);
            $expectedAmount = $this->getAmount($invoice);
            $paidAmount = (float) ($payment['value'] ?? $payment['amount'] ?? $details['amount'] ?? 0);
            $paidCurrency = strtoupper((string) ($payment['currency'] ?? $details['currency'] ?? ''));

            if (abs($paidAmount - $expectedAmount) > 0.01) {
                throw new Payment_Exception('IntaSend payment amount mismatch');
            }
            if ($paidCurrency !== strtoupper((string) $invoice->currency)) {
                throw new Payment_Exception('IntaSend payment currency mismatch');
            }
            // Compare the provider's payment-status reference to the verified checkout reference,
            // not to $tx->txn_id: FOSSBilling may pass a callback Transaction row whose txn_id is
            // different from the pre-created checkout reference.
            $paymentReference = (string) ($payment['api_ref'] ?? '');
            if ($paymentReference !== '' && !hash_equals($checkoutReference, $paymentReference)) {
                throw new Payment_Exception('IntaSend payment reference mismatch');
            }

            // Re-check before applying the payment to avoid processing the same transaction twice.
            if ($tx->status === 'processed') {
                return;
            }

            $providerReference = (string) ($payment['provider_ref'] ?? $providerInvoiceId ?: $checkoutId);
            // Keep api_ref as txn_id so it remains linked to the original checkout and retries
            // can resolve the same reference. Preserve the provider's receipt/ID in txn_status.
            $tx->txn_id = $checkoutReference;
            $tx->txn_status = (string) ($payment['state'] ?? 'COMPLETE')
                . ($providerReference !== '' ? ' (' . $providerReference . ')' : '');
            $tx->amount = $paidAmount;
            $tx->currency = $paidCurrency;
            $tx->status = 'processed';
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);

            $client = $this->di['db']->getExistingModelById('Client', $invoice->client_id);
            $clientService = $this->di['mod_service']('client');
            $invoiceService = $this->di['mod_service']('Invoice');
            $description = 'IntaSend payment ' . $checkoutReference
                . ($providerReference !== '' ? ' (provider reference ' . $providerReference . ')' : '');
            $booking = [
                'amount' => $paidAmount,
                'description' => $description,
                'type' => 'transaction',
                'rel_id' => $tx->id,
            ];
            $clientService->addFunds($client, $paidAmount, $description, $booking);
            $invoiceService->payInvoiceWithCredits($invoice);
        } catch (\Throwable $e) {
            $tx->status = 'error';
            $tx->error = $e->getMessage();
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);
            throw new Payment_Exception($e->getMessage());
        }
    }

    protected function _generateForm(Model_Invoice $invoice)
    {
        if (strtolower((string) $invoice->status) === 'paid') {
            return '<div class="alert alert-success">Invoice already paid.</div>';
        }

        $amount = $this->getAmount($invoice);
        if ($amount <= 0) {
            throw new Payment_Exception('Invoice amount must be greater than zero');
        }
        $currency = strtoupper((string) $invoice->currency);
        $supportedCurrencies = ['KES', 'USD', 'EUR', 'GBP', 'UGX', 'TZS', 'RWF', 'CDF'];
        if (!in_array($currency, $supportedCurrencies, true)) {
            throw new Payment_Exception('IntaSend checkout does not support invoice currency ' . $currency . '. Supported currencies: ' . implode(', ', $supportedCurrencies));
        }
        $reference = 'FB_' . bin2hex(random_bytes(12));

        $tx = $this->di['db']->dispense('Transaction');
        $tx->invoice_id = $invoice->id;
        $tx->txn_id = $reference;
        $tx->status = 'received';
        $tx->created_at = date('Y-m-d H:i:s');
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        $payGateway = $this->di['db']->findOne('PayGateway', 'gateway = ?', ['Intasend']);
        if (!$payGateway) {
            throw new Payment_Exception('IntaSend gateway record could not be found');
        }
        $gatewayService = $this->di['mod_service']('Invoice', 'PayGateway');
        $callback = $gatewayService->getCallbackUrl($payGateway, $invoice);

        // IntaSend redirect_url accepts only a restricted query string. Preserve the
        // complete FOSSBilling callback (including its invoice hash/signature parameters)
        // in a base64url token; the local relay decodes it and forwards the provider's
        // return fields to ipn.php. Do not replace this with just gateway_invoice IDs.
        $callbackParts = parse_url($callback);
        if (!is_array($callbackParts) || ($callbackParts['scheme'] ?? '') !== 'https'
            || empty($callbackParts['host']) || empty($callbackParts['path'])) {
            throw new Payment_Exception('FOSSBilling generated an invalid HTTPS callback URL');
        }
        if (strtolower(basename($callbackParts['path'])) !== 'ipn.php') {
            throw new Payment_Exception('Unexpected FOSSBilling callback path; expected ipn.php');
        }

        // FOSSBilling's normal callback URL contains gateway_id and invoice_id only.
        // Add its documented browser-redirect parameters so ipn.php processes the
        // payment first, then redirects to the invoice. The relay below performs
        // that callback as a same-origin fetch and finally uses /invoice/payment-return
        // to establish the same-site browser context before opening the invoice.
        $callbackQuery = [];
        if (!empty($callbackParts['query'])) {
            parse_str((string) $callbackParts['query'], $callbackQuery);
        }
        $callbackQuery['redirect'] = '1';
        $callbackQuery['invoice_hash'] = (string) $invoice->hash;
        $callback = $callbackParts['scheme'] . '://' . $callbackParts['host'];
        if (!empty($callbackParts['port'])) {
            $callback .= ':' . (int) $callbackParts['port'];
        }
        $callback .= $callbackParts['path'] . '?' . http_build_query($callbackQuery, '', '&', PHP_QUERY_RFC3986);

        $callbackDirectory = rtrim(str_replace('\\', '/', dirname($callbackParts['path'])), '/');
        $relayPath = ($callbackDirectory === '' ? '' : $callbackDirectory) . '/intasend-return.php';
        $relayUrl = 'https://' . $callbackParts['host'];
        if (!empty($callbackParts['port'])) {
            $relayUrl .= ':' . (int) $callbackParts['port'];
        }
        $callbackToken = rtrim(strtr(base64_encode($callback), '+/', '-_'), '=');
        $relayUrl .= $relayPath . '?cb=' . $callbackToken;


        $buyerEmail = (string) ($invoice->buyer_email ?? '');
        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'api_ref' => $reference,
            'unique_api_ref' => true,
            'redirect_url' => $relayUrl,
        ];
        if ($buyerEmail !== '') {
            $payload['email'] = $buyerEmail;
        }
        $clientHost = $this->di['tools']->url('');
        if (is_string($clientHost) && $clientHost !== '') {
            $payload['host'] = rtrim($clientHost, '/');
        }

        $checkout = $this->apiRequest('checkout/', $payload, false);
        $checkoutUrl = (string) ($checkout['url'] ?? '');
        if ($checkoutUrl === '' || !filter_var($checkoutUrl, FILTER_VALIDATE_URL) || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https') {
            throw new Payment_Exception('IntaSend did not return a valid secure checkout URL');
        }

        $safeUrl = htmlspecialchars($checkoutUrl, ENT_QUOTES, 'UTF-8');
        return '<div class="intasend-payment">'
            . '<p>Pay securely using IntaSend (M-Pesa, cards and other available methods).</p>'
            . '<a class="btn btn-primary" href="' . $safeUrl . '">Pay Now</a>'
            . '</div>';
    }
}
