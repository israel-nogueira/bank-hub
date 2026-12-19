<?php

namespace IsraelNogueira\PaymentHub\Gateways\Asaas;

use IsraelNogueira\PaymentHub\Contracts\PaymentGatewayInterface;
use IsraelNogueira\PaymentHub\DataObjects\Requests\PixPaymentRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\CreditCardPaymentRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\DebitCardPaymentRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\BoletoPaymentRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\SubscriptionRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\RefundRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\TransferRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\SplitPaymentRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\SubAccountRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\WalletRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\EscrowRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\PaymentLinkRequest;
use IsraelNogueira\PaymentHub\DataObjects\Requests\CustomerRequest;
use IsraelNogueira\PaymentHub\DataObjects\Responses\PaymentResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\TransactionStatusResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\SubscriptionResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\RefundResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\TransferResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\SubAccountResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\WalletResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\EscrowResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\PaymentLinkResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\CustomerResponse;
use IsraelNogueira\PaymentHub\DataObjects\Responses\BalanceResponse;
use IsraelNogueira\PaymentHub\Enums\PaymentStatus;
use IsraelNogueira\PaymentHub\Enums\Currency;
use IsraelNogueira\PaymentHub\ValueObjects\Money;
use IsraelNogueira\PaymentHub\Exceptions\GatewayException;

class AsaasGateway implements PaymentGatewayInterface
{
    private const PRODUCTION_URL = 'https://api.asaas.com/v3';
    private const SANDBOX_URL = 'https://api-sandbox.asaas.com/v3';
    
    private string $apiKey;
    private string $baseUrl;
    private int $timeoutSeconds;
    private int $connectTimeoutSeconds;

    /**
     * @param int $timeoutSeconds          Timeout total (evita travar o worker).
     * @param int $connectTimeoutSeconds   Timeout so da conexao TLS/TCP.
     */
    public function __construct(string $apiKey, bool $sandbox = false, int $timeoutSeconds = 60, int $connectTimeoutSeconds = 10)
    {
        $this->apiKey = $apiKey;
        $this->baseUrl = $sandbox ? self::SANDBOX_URL : self::PRODUCTION_URL;
        $this->timeoutSeconds = $timeoutSeconds;
        $this->connectTimeoutSeconds = $connectTimeoutSeconds;
    }

    // ==================== MÉTODOS PRIVADOS ====================
    
    /**
     * Chamada HTTP unica do gateway: timeouts, TLS verificado e erros mapeados.
     *
     * @throws GatewayException em falha de rede, JSON invalido ou HTTP 4xx/5xx.
     */
    private function request(string $method, string $endpoint, array $data = [], array $queryParams = []): array
    {
        $url = $this->baseUrl . $endpoint;
        
        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }
        
        $headers = [
            'Content-Type: application/json',
            'access_token: ' . $this->apiKey,
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeoutSeconds);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        if ($method === 'POST' || $method === 'PUT') {
            try {
                $json = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new GatewayException('Falha ao serializar payload Asaas: ' . $e->getMessage());
            }
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
            } else {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        } elseif ($method === 'GET') {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }

        $response = curl_exec($ch);
        
        if (curl_errno($ch)) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new GatewayException('Falha de rede Asaas: ' . $err);
        }
        
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = (!is_string($response) || $response === '') ? [] : json_decode($response, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }

        if ($httpCode >= 400) {
            $errorMessage = $decoded['errors'][0]['description'] ?? $decoded['message'] ?? ('Asaas HTTP ' . $httpCode);
            throw new GatewayException(
                (string) $errorMessage,
                $httpCode,
                null,
                ['response' => $decoded]
            );
        }

        return $decoded;
    }

    private function mapAsaasStatus(string $asaasStatus): PaymentStatus
    {
        $statusMap = [
            'PENDING' => PaymentStatus::PENDING,
            'RECEIVED' => PaymentStatus::APPROVED,
            'CONFIRMED' => PaymentStatus::APPROVED,
            'OVERDUE' => PaymentStatus::PENDING, // Vencido mas ainda pendente
            'REFUNDED' => PaymentStatus::REFUNDED,
            'RECEIVED_IN_CASH' => PaymentStatus::APPROVED,
            'REFUND_REQUESTED' => PaymentStatus::PROCESSING,
            'CHARGEBACK_REQUESTED' => PaymentStatus::FAILED,
            'CHARGEBACK_DISPUTE' => PaymentStatus::PROCESSING,
            'AWAITING_CHARGEBACK_REVERSAL' => PaymentStatus::PROCESSING,
            'DUNNING_REQUESTED' => PaymentStatus::PROCESSING,
            'DUNNING_RECEIVED' => PaymentStatus::APPROVED,
            'AWAITING_RISK_ANALYSIS' => PaymentStatus::PROCESSING,
        ];

        return $statusMap[$asaasStatus] ?? PaymentStatus::fromString($asaasStatus);
    }

    private function mapSubscriptionCycle(string $interval): string
    {
        $cycleMap = [
            'daily' => 'DAILY',
            'weekly' => 'WEEKLY',
            'biweekly' => 'BIWEEKLY',
            'monthly' => 'MONTHLY',
            'bimonthly' => 'BIMONTHLY',
            'quarterly' => 'QUARTERLY',
            'semiannually' => 'SEMIANNUALLY',
            'yearly' => 'YEARLY',
        ];

        return $cycleMap[strtolower($interval)] ?? 'MONTHLY';
    }

    // ==================== PAGAMENTO GENÉRICO ====================

    /**
     * Asaas possui endpoint genérico /v3/payments que aceita billingType
     * UNDEFINED (cliente escolhe a forma na fatura), BOLETO, PIX ou
     * CREDIT_CARD. Diferente do Adyen, dá pra implementar de verdade.
     */
    /**
     * Garante chaves obrigatorias em payloads array (falha rapida e clara).
     */
    private function requireKeys(array $data, array $keys, string $where): void
    {
        $missing = [];
        foreach ($keys as $k) {
            if (!isset($data[$k]) || $data[$k] === '') {
                $missing[] = $k;
            }
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException($where . ': campos ausentes: ' . implode(', ', $missing));
        }
    }

    /**
     * Busca cliente por e-mail/cpfCnpj ou cria (evita duplicados no Asaas).
     * Sanitiza cpfCnpj para digitos e remove nulos antes do POST.
     */
    private function findOrCreateCustomer(array $data): string
    {
        if (isset($data['cpfCnpj'])) {
            $data['cpfCnpj'] = preg_replace('/\D/', '', (string) $data['cpfCnpj']);
        }
        $data = array_filter($data, fn($v) => $v !== null && $v !== '');
        $query = [];
        if (!empty($data['email'])) {
            $query['email'] = $data['email'];
        }
        if (!empty($data['cpfCnpj'])) {
            $query['cpfCnpj'] = $data['cpfCnpj'];
        }
        if ($query !== []) {
            $found = $this->request('GET', '/customers', [], $query);
            $first = $found['data'][0] ?? null;
            if (is_array($first) && isset($first['id'])) {
                return $first['id'];
            }
        }
        $created = $this->request('POST', '/customers', $data);
        return $created['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: cliente sem id');
    }

    /**
     * Cria cobranca generica (UNDEFINED/PIX/BOLETO/CREDIT_CARD).
    */
    public function createPayment(array $data): PaymentResponse
    {
        $this->requireKeys($data, ['customer_id', 'amount'], 'createPayment');

        $paymentData = [
            'customer' => $data['customer_id'],
            'billingType' => $data['billing_type'] ?? 'UNDEFINED',
            'value' => $data['amount'],
            'dueDate' => $data['due_date'] ?? date('Y-m-d'),
        ];

        if (isset($data['description'])) {
            $paymentData['description'] = $data['description'];
        }

        $response = $this->request('POST', '/payments', $paymentData);

        $amount = $response['value'] ?? $data['amount'];
        $money = Money::from($amount, Currency::BRL);

        return new PaymentResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            money: $money,
            message: 'Payment created successfully',
            rawResponse: $response,
            metadata: [
                'invoice_url' => $response['invoiceUrl'] ?? null,
            ]
        );
    }

    // ==================== CLIENTES ====================
    
    /**
     * Asaas: createCustomer via API v3.
    */
    public function createCustomer(CustomerRequest $request): CustomerResponse
    {
        $data = [
            'name' => $request->name,
            'email' => $request->email->value(),
        ];

        if ($request->document) {
            $data['cpfCnpj'] = preg_replace('/\D/', '', $request->document->value());
        }

        if ($request->phone) {
            $data['mobilePhone'] = preg_replace('/\D/', '', $request->phone);
        }

        if ($request->address) {
            $data['address'] = $request->address['street'] ?? null;
            $data['addressNumber'] = $request->address['number'] ?? null;
            $data['complement'] = $request->address['complement'] ?? null;
            $data['province'] = $request->address['district'] ?? null;
            $data['postalCode'] = preg_replace('/\D/', '', $request->address['zipcode'] ?? '');
        }

        $response = $this->request('POST', '/customers', $data);

        return new CustomerResponse(
            success: true,
            customerId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            message: 'Customer created successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: updateCustomer via API v3.
    */
    public function updateCustomer(string $customerId, array $data): CustomerResponse
    {
        $response = $this->request('PUT', "/customers/{$customerId}", $data);

        return new CustomerResponse(
            success: true,
            customerId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            message: 'Customer updated successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: getCustomer via API v3.
    */
    public function getCustomer(string $customerId): CustomerResponse
    {
        $response = $this->request('GET', "/customers/{$customerId}");

        return new CustomerResponse(
            success: true,
            customerId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            message: 'Customer retrieved successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: listCustomers via API v3.
    */
    public function listCustomers(array $filters = []): array
    {
        $response = $this->request('GET', '/customers', [], $filters);
        return $response['data'] ?? [];
    }

    // ==================== PIX ====================
    
    /**
     * Cria cobranca PIX (QR + copia-e-cola no rawResponse).
    */
    public function createPixPayment(PixPaymentRequest $request): PaymentResponse
    {
        // Primeiro, criar/buscar cliente
        $customerData = [
            'name' => $request->customerName ?? 'Cliente',
            'email' => $request->customerEmail?->value(),
        ];

        if ($request->customerDocument) {
            $customerData['cpfCnpj'] = $request->customerDocument->value();
        }

        $customerId = $this->findOrCreateCustomer($customerData);

        // Criar cobrança PIX
        $paymentData = [
            'customer' => $customerId,
            'billingType' => 'PIX',
            'value' => $request->money->amount(),
            'dueDate' => date('Y-m-d'),
        ];

        if ($request->description) {
            $paymentData['description'] = $request->description;
        }

        $response = $this->request('POST', '/payments', $paymentData);

        $amount = $response['value'] ?? $request->money->amount();
        $money = Money::from($amount, Currency::BRL);

        return new PaymentResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            money: $money,
            message: 'PIX payment created successfully',
            rawResponse: $response,
            metadata: [
                'customer_id' => $customerId,
                'invoice_url' => $response['invoiceUrl'] ?? null,
            ]
        );
    }

    /**
     * Asaas: getPixQrCode via API v3.
    */
    public function getPixQrCode(string $transactionId): string
    {
        $response = $this->request('GET', "/payments/{$transactionId}/pixQrCode");
        return $response['encodedImage'] ?? '';
    }

    /**
     * Asaas: getPixCopyPaste via API v3.
    */
    public function getPixCopyPaste(string $transactionId): string
    {
        $response = $this->request('GET', "/payments/{$transactionId}/pixQrCode");
        return $response['payload'] ?? '';
    }

    // ==================== CARTÃO DE CRÉDITO ====================
    
    /**
     * Cria cobranca no cartao (a vista ou parcelado via totalValue).
    */
    public function createCreditCardPayment(CreditCardPaymentRequest $request): PaymentResponse
    {
        if ($request->cardToken === null || $request->cardToken === '') {
            $missingCard = [];
            foreach (['cardNumber' => $request->cardNumber?->value(), 'cardHolderName' => $request->cardHolderName, 'cardExpiryMonth' => $request->cardExpiryMonth, 'cardExpiryYear' => $request->cardExpiryYear, 'cardCvv' => $request->cardCvv, 'customerDocument' => $request->customerDocument, 'customerEmail' => $request->customerEmail?->value()] as $k => $v) {
                if ($v === null || $v === '') { $missingCard[] = $k; }
            }
            $billAddr = is_array($request->billingAddress) ? $request->billingAddress : [];
            if (preg_replace('/\D/', '', (string) ($billAddr['zipcode'] ?? '')) === '') { $missingCard[] = 'billingAddress.zipcode'; }
            if ($missingCard !== []) {
                throw new \InvalidArgumentException('Cartao Asaas: campos ausentes: ' . implode(', ', $missingCard));
            }
        }

        // Criar/buscar cliente
        $customerData = [
            'name' => $request->customerName ?? 'Cliente',
            'email' => $request->customerEmail?->value(),
        ];

        if ($request->customerDocument) {
            $customerData['cpfCnpj'] = $request->customerDocument;
        }

        $customerId = $this->findOrCreateCustomer($customerData);

        // Criar cobrança
        $paymentData = [
            'customer' => $customerId,
            'billingType' => 'CREDIT_CARD',
            'value' => $request->money->amount(),
            'dueDate' => date('Y-m-d'),
        ];

        if ($request->description) {
            $paymentData['description'] = $request->description;
        }

        // Parcelamento
        if ($request->installments > 1) {
            $paymentData['installmentCount'] = $request->installments;
            $paymentData['totalValue'] = round($request->money->amount(), 2); // Asaas calcula as parcelas
        }

        // Dados do cartão
        if ($request->cardToken) {
            $paymentData['creditCardToken'] = $request->cardToken;
        } else {
            $paymentData['creditCard'] = [
                'holderName' => $request->cardHolderName,
                'number' => $request->cardNumber?->value() ?? '',
                'expiryMonth' => $request->cardExpiryMonth,
                'expiryYear' => $request->cardExpiryYear,
                'ccv' => $request->cardCvv,
            ];

            $bill = $request->billingAddress ?? [];
            $paymentData['creditCardHolderInfo'] = [
                'name' => $request->customerName ?? $request->cardHolderName,
                'email' => $request->customerEmail?->value(),
                'cpfCnpj' => preg_replace('/\D/', '', (string) $request->customerDocument),
                'postalCode' => preg_replace('/\D/', '', (string) ($bill['zipcode'] ?? '')),
                'addressNumber' => $bill['number'] ?? 'S/N',
                'phone' => preg_replace('/\D/', '', (string) ($bill['phone'] ?? '')),
            ];
            $paymentData['creditCardHolderInfo'] = array_filter($paymentData['creditCardHolderInfo'], fn($v) => $v !== null && $v !== '');
        }

        $paymentData['remoteIp'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $response = $this->request('POST', '/payments', $paymentData);

        $amount = $response['value'] ?? $request->money->amount();
        $money = Money::from($amount, Currency::BRL);

        return new PaymentResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            money: $money,
            message: 'Credit card payment created successfully',
            rawResponse: $response,
            metadata: [
                'customer_id' => $customerId,
                'credit_card_token' => $response['creditCardToken'] ?? null,
            ]
        );
    }

    /**
     * Asaas: tokenizeCard via API v3.
    */
    public function tokenizeCard(array $cardData): string
    {
        $this->requireKeys($cardData, ['customer_id', 'holder_name', 'number', 'expiry_month', 'expiry_year', 'cvv', 'email', 'document', 'postal_code', 'address_number', 'phone'], 'tokenizeCard');

        $data = [
            'customer' => $cardData['customer_id'],
            'creditCard' => [
                'holderName' => $cardData['holder_name'],
                'number' => $cardData['number'],
                'expiryMonth' => $cardData['expiry_month'],
                'expiryYear' => $cardData['expiry_year'],
                'ccv' => $cardData['cvv'],
            ],
            'creditCardHolderInfo' => [
                'name' => $cardData['holder_name'],
                'email' => $cardData['email'],
                'cpfCnpj' => $cardData['document'],
                'postalCode' => $cardData['postal_code'],
                'addressNumber' => $cardData['address_number'],
                'phone' => $cardData['phone'],
            ],
            'remoteIp' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        ];

        $response = $this->request('POST', '/creditCard/tokenize', $data);
        return ($response['creditCardToken'] ?? throw new GatewayException('Resposta inesperada do Asaas em tokenize: sem token'));
    }

    /**
     * Asaas: capturePreAuthorization via API v3.
    */
    public function capturePreAuthorization(string $transactionId, ?Money $amount = null): PaymentResponse
    {
        // Asaas não aceita valor no corpo: a captura sempre efetiva o total
        // que foi reservado na pré-autorização (parâmetro $amount é ignorado).
        $response = $this->request('POST', "/payments/{$transactionId}/captureAuthorizedPayment");

        $money = isset($response['value'])
            ? Money::from($response['value'], Currency::BRL)
            : null;

        return new PaymentResponse(
            success: true,
            transactionId: $response['id'] ?? $transactionId,
            status: $this->mapAsaasStatus($response['status'] ?? 'CONFIRMED'),
            money: $money,
            message: 'Pre-authorization captured successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: cancelPreAuthorization via API v3.
    */
    public function cancelPreAuthorization(string $transactionId): PaymentResponse
    {
        $response = $this->request('DELETE', "/payments/{$transactionId}");

        return new PaymentResponse(
            success: true,
            transactionId: $transactionId,
            status: PaymentStatus::CANCELLED,
            money: null,
            message: 'Pre-authorization cancelled successfully',
            rawResponse: $response
        );
    }

    // ==================== CARTÃO DE DÉBITO ====================
    
    /**
     * Asaas: createDebitCardPayment via API v3.
    */
    public function createDebitCardPayment(DebitCardPaymentRequest $request): PaymentResponse
    {
        throw new GatewayException('Debit card payments are processed through invoiceUrl in Asaas');
    }

    // ==================== BOLETO ====================
    
    /**
     * Cria boleto (multa/juros/desconto opcionais).
    */
    public function createBoleto(BoletoPaymentRequest $request): PaymentResponse
    {
        // Criar/buscar cliente
        $customerData = [
            'name' => $request->customerName ?? 'Cliente',
            'email' => $request->customerEmail?->value(),
        ];

        if ($request->customerDocument) {
            $customerData['cpfCnpj'] = $request->customerDocument->value();
        }

        if ($request->customerAddress) {
            $customerData['address'] = $request->customerAddress['street'] ?? null;
            $customerData['addressNumber'] = $request->customerAddress['number'] ?? null;
            $customerData['province'] = $request->customerAddress['district'] ?? null;
            $customerData['postalCode'] = preg_replace('/\D/', '', $request->customerAddress['zipcode'] ?? '');
        }

        $customerId = $this->findOrCreateCustomer($customerData);

        // Criar cobrança
        $paymentData = [
            'customer' => $customerId,
            'billingType' => 'BOLETO',
            'value' => $request->money->amount(),
            'dueDate' => $request->dueDate ?? date('Y-m-d', strtotime('+3 days')),
        ];

        if ($request->description) {
            $paymentData['description'] = $request->description;
        }

        // Juros e multa
        if ($request->hasFine()) {
            $fineValue = $request->finePercentage ?? 
                ($request->fineAmount ? ($request->fineAmount->amount() / $request->money->amount() * 100) : 0);
            $paymentData['fine'] = [
                'value' => $fineValue,
            ];
        }

        if ($request->hasInterest()) {
            $paymentData['interest'] = [
                'value' => $request->interestPercentage ?? 1,
            ];
        }

        // Desconto
        if ($request->hasDiscount()) {
            $paymentData['discount'] = [
                'value' => $request->discountAmount->amount(),
                'dueDateLimitDays' => 0,
            ];
        }

        $response = $this->request('POST', '/payments', $paymentData);

        $amount = $response['value'] ?? $request->money->amount();
        $money = Money::from($amount, Currency::BRL);

        return new PaymentResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            money: $money,
            message: 'Boleto created successfully',
            rawResponse: $response,
            metadata: [
                'customer_id' => $customerId,
                'invoice_url' => $response['invoiceUrl'] ?? null,
                'bank_slip_url' => $response['bankSlipUrl'] ?? null,
            ]
        );
    }

    /**
     * Asaas: getBoletoUrl via API v3.
    */
    public function getBoletoUrl(string $transactionId): string
    {
        $response = $this->request('GET', "/payments/{$transactionId}");
        return $response['bankSlipUrl'] ?? $response['invoiceUrl'] ?? '';
    }

    /**
     * Asaas: cancelBoleto via API v3.
    */
    public function cancelBoleto(string $transactionId): PaymentResponse
    {
        $response = $this->request('DELETE', "/payments/{$transactionId}");

        return new PaymentResponse(
            success: true,
            transactionId: $transactionId,
            status: PaymentStatus::CANCELLED,
            money: null,
            message: 'Boleto cancelled successfully',
            rawResponse: $response
        );
    }

    // ==================== ASSINATURAS ====================
    
    /**
     * Cria assinatura recorrente.
    */
    public function createSubscription(SubscriptionRequest $request): SubscriptionResponse
    {
        $data = [
            'customer' => $request->customerId,
            'billingType' => strtoupper($request->paymentMethod ?? 'BOLETO'),
            'value' => $request->money->amount(),
            'nextDueDate' => $request->startDate ?? date('Y-m-d', strtotime('+30 days')),
            'cycle' => $this->mapSubscriptionCycle($request->interval->value),
        ];

        if ($request->description) {
            $data['description'] = $request->description;
        }

        if ($request->cardToken) {
            $data['creditCardToken'] = $request->cardToken;
        }

        $response = $this->request('POST', '/subscriptions', $data);

        return new SubscriptionResponse(
            success: true,
            subscriptionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: 'active',
            message: 'Subscription created successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: cancelSubscription via API v3.
    */
    public function cancelSubscription(string $subscriptionId): SubscriptionResponse
    {
        $response = $this->request('DELETE', "/subscriptions/{$subscriptionId}");

        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'cancelled',
            message: 'Subscription cancelled successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: suspendSubscription via API v3.
    */
    public function suspendSubscription(string $subscriptionId): SubscriptionResponse
    {
        throw new GatewayException('Subscription suspension not directly supported - use cancelSubscription instead');
    }

    /**
     * Asaas: reactivateSubscription via API v3.
    */
    public function reactivateSubscription(string $subscriptionId): SubscriptionResponse
    {
        throw new GatewayException('Subscription reactivation not supported by Asaas - create new subscription');
    }

    /**
     * Asaas: updateSubscription via API v3.
    */
    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResponse
    {
        $response = $this->request('PUT', "/subscriptions/{$subscriptionId}", $data);

        return new SubscriptionResponse(
            success: true,
            subscriptionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: 'active',
            message: 'Subscription updated successfully',
            rawResponse: $response
        );
    }

    // ==================== TRANSAÇÕES ====================
    
    /**
     * Asaas: getTransactionStatus via API v3.
    */
    public function getTransactionStatus(string $transactionId): TransactionStatusResponse
    {
        $response = $this->request('GET', "/payments/{$transactionId}");

        $money = null;
        if (isset($response['value'])) {
            $money = Money::from($response['value'], Currency::BRL);
        }

        return new TransactionStatusResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            money: $money,
            rawResponse: $response
        );
    }

    /**
     * Asaas: listTransactions via API v3.
    */
    public function listTransactions(array $filters = []): array
    {
        $response = $this->request('GET', '/payments', [], $filters);
        return $response['data'] ?? [];
    }

    // ==================== ESTORNOS ====================
    
    /**
     * Asaas: refund via API v3.
    */
    public function refund(RefundRequest $request): RefundResponse
    {
        $data = [];
        
        if ($request->money !== null) {
            $data['value'] = $request->money->amount();
        }
        
        if ($request->reason) {
            $data['description'] = $request->reason;
        }

        $response = $this->request('POST', "/payments/{$request->transactionId}/refund", $data);

        $amount = $request->money?->amount() ?? ($response['value'] ?? 0.0);
        $money = Money::from($amount, Currency::BRL);

        return new RefundResponse(
            success: true,
            refundId: $response['id'] ?? $request->transactionId,
            transactionId: $request->transactionId,
            money: $money,
            status: PaymentStatus::REFUNDED,
            message: 'Refund processed successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: partialRefund via API v3.
    */
    public function partialRefund(string $transactionId, Money $amount): RefundResponse
    {
        return $this->refund(new RefundRequest($transactionId, $amount, 'Partial refund'));
    }

    /**
     * Asaas: getChargebacks via API v3.
    */
    public function getChargebacks(array $filters = []): array
    {
        // Asaas não tem endpoint específico para listar chargebacks
        // Chargebacks aparecem no status das cobranças
        $payments = $this->listTransactions($filters);
        
        return array_filter($payments, function($payment) {
            return in_array($payment['status'], ['CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL']);
        });
    }

    /**
     * Asaas: disputeChargeback via API v3.
    */
    public function disputeChargeback(string $chargebackId, array $evidence): PaymentResponse
    {
        // TODO: GUIA A FAZER
        // Asaas TEM endpoint real: POST /v3/chargebacks/{id}/dispute
        // Confirmar body params (evidências/documentos) antes de implementar.
        throw new GatewayException('Chargeback disputes must be handled through Asaas dashboard');
    }

    // ==================== SPLIT DE PAGAMENTO ====================
    
    /**
     * Cria cobranca com split Asaas (array split no POST /payments).
     *
     * Percentual: metadata['percentual'] = [recipient_id => pct].
     * Requer metadata['customer_id'] + Split habilitado na conta Asaas.
     */
    public function createSplitPayment(SplitPaymentRequest $request): PaymentResponse
    {
        $customerId = $request->metadata['customer_id'] ?? null;
        if (!is_string($customerId) || $customerId === '') {
            throw new \InvalidArgumentException('createSplitPayment: informe metadata[customer_id] (cliente Asaas).');
        }
        $billing = strtoupper(str_replace(['-', '_'], '', (string) ($request->paymentMethod ?? 'PIX')));
        $billingType = ['PIX' => 'PIX', 'CREDITCARD' => 'CREDIT_CARD', 'BOLETO' => 'BOLETO'][$billing] ?? 'PIX';
        $percents = $request->metadata['percentual'] ?? [];
        $split = [];
        foreach ($request->splits as $s) {
            $entry = ['walletId' => $s['recipient_id']];
            if (isset($percents[$s['recipient_id']])) {
                $entry['percentualValue'] = (float) $percents[$s['recipient_id']];
            } else {
                $entry['fixedValue'] = round((float) $s['amount'], 2);
            }
            $split[] = $entry;
        }
        $payment = $this->request('POST', '/payments', [
            'customer' => $customerId,
            'billingType' => $billingType,
            'value' => round($request->money->amount(), 2),
            'dueDate' => date('Y-m-d'),
            'description' => $request->description ?? 'Split payment',
            'split' => $split,
        ]);
        return new PaymentResponse(
            success: true,
            transactionId: ($payment['id'] ?? throw new GatewayException('Resposta inesperada do Asaas em split: sem id')),
            status: $this->mapAsaasStatus($payment['status'] ?? 'PENDING'),
            money: Money::from((float) ($payment['value'] ?? $request->money->amount()), Currency::BRL),
            message: 'Split payment created',
            rawResponse: $payment
        );
    }

    // ==================== SUB-CONTAS ====================
    
    /**
     * Asaas: createSubAccount via API v3.
    */
    public function createSubAccount(SubAccountRequest $request): SubAccountResponse
    {
        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'cpfCnpj' => preg_replace('/\D/', '', $request->documentNumber),
            'companyType' => $request->metadata['company_type'] ?? 'MEI',
            'mobilePhone' => preg_replace('/\D/', '', $request->phone ?? ''),
            'incomeValue' => $request->incomeValue,
            'address' => $request->address['street'] ?? '',
            'addressNumber' => $request->address['number'] ?? '',
            'province' => $request->address['district'] ?? '',
            'postalCode' => preg_replace('/\D/', '', $request->address['zipcode'] ?? ''),
        ];

        $response = $this->request('POST', '/accounts', $data);

        return new SubAccountResponse(
            success: true,
            subAccountId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: 'pending_approval',
            message: 'Sub-account created successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: updateSubAccount via API v3.
    */
    public function updateSubAccount(string $subAccountId, array $data): SubAccountResponse
    {
        throw new GatewayException('Sub-account update must be done through Asaas dashboard');
    }

    /**
     * Asaas: getSubAccount via API v3.
    */
    public function getSubAccount(string $subAccountId): SubAccountResponse
    {
        $response = $this->request('GET', "/accounts/{$subAccountId}");

        return new SubAccountResponse(
            success: true,
            subAccountId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: 'active',
            message: 'Sub-account retrieved successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: activateSubAccount via API v3.
    */
    public function activateSubAccount(string $subAccountId): SubAccountResponse
    {
        throw new GatewayException('Sub-account activation is handled automatically by Asaas');
    }

    /**
     * Asaas: deactivateSubAccount via API v3.
    */
    public function deactivateSubAccount(string $subAccountId): SubAccountResponse
    {
        throw new GatewayException('Sub-account deactivation must be done through Asaas dashboard');
    }

    // ==================== WALLETS (NÃO SUPORTADO) ====================
    
    /**
     * Asaas: createWallet via API v3.
    */
    public function createWallet(WalletRequest $request): WalletResponse
    {
        throw new GatewayException('Wallets not supported by Asaas - use accounts instead');
    }

    /**
     * Asaas: addBalance via API v3.
    */
    public function addBalance(string $walletId, Money $amount): WalletResponse
    {
        throw new GatewayException('Wallets not supported by Asaas');
    }

    /**
     * Asaas: deductBalance via API v3.
    */
    public function deductBalance(string $walletId, Money $amount): WalletResponse
    {
        throw new GatewayException('Wallets not supported by Asaas');
    }

    /**
     * Asaas: getWalletBalance via API v3.
    */
    public function getWalletBalance(string $walletId): BalanceResponse
    {
        throw new GatewayException('Wallets not supported by Asaas - use getBalance() instead');
    }

    /**
     * Asaas: transferBetweenWallets via API v3.
    */
    public function transferBetweenWallets(string $fromWalletId, string $toWalletId, Money $amount): TransferResponse
    {
        throw new GatewayException('Wallets not supported by Asaas - use transfer() instead');
    }

    // ==================== ESCROW ====================
    // Escrow Asaas e por subconta (config no dashboard). Cobrancas retidas
    // sao liberadas via POST /escrow/{id}/finish (doc: Finish payment escrow).
    // Hold avulso e liberacao parcial nao existem na API: falham explicito.

    /**
     * Asaas: holdInEscrow via API v3.
    */
    public function holdInEscrow(EscrowRequest $request): EscrowResponse
    {
        // TODO: GUIA A FAZER - confirmar endpoint de criação/configuração de escrow
        throw new GatewayException('Escrow must be configured per sub-account in Asaas');
    }

    /**
     * Libera escrow Asaas (POST /escrow/{id}/finish).
    */
    public function releaseEscrow(string $escrowId): EscrowResponse
    {
        // Endpoint verificado na doc oficial (finish escrow).
        $response = $this->request('POST', "/escrow/{$escrowId}/finish");

        return new EscrowResponse(
            success: true,
            escrowId: $escrowId,
            amount: null,
            status: 'released',
            message: 'Escrow released successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: partialReleaseEscrow via API v3.
    */
    public function partialReleaseEscrow(string $escrowId, Money $amount): EscrowResponse
    {
        // TODO: GUIA A FAZER - confirmar se Asaas suporta liberação parcial
        throw new GatewayException('Partial escrow release not supported by Asaas');
    }

    /**
     * Asaas: cancelEscrow via API v3.
    */
    public function cancelEscrow(string $escrowId): EscrowResponse
    {
        // TODO: GUIA A FAZER - confirmar endpoint de cancelamento de escrow
        throw new GatewayException('Escrow cancellation not supported by Asaas');
    }

    // ==================== TRANSFERÊNCIAS ====================
    
    /**
     * Transferencia PIX ou TED. Campos do request; metadata so p/ extras.
     * TED exige: bankCode, agencyNumber, accountNumber (NNN-D), documentNumber, recipientName.
     */
    public function transfer(TransferRequest $request): TransferResponse
    {
        $meta = $request->metadata ?? [];
        $pixKey = $request->pixKey ?? $meta['pix_key'] ?? null;
        if (is_string($pixKey) && $pixKey !== '') {
            $payload = [
                'value' => round($request->money->amount(), 2),
                'pixAddressKey' => $pixKey,
                'pixAddressKeyType' => $meta['pix_key_type'] ?? 'EVP',
            ];
            if ($request->description) {
                $payload['description'] = $request->description;
            }
            $response = $this->request('POST', '/transfers', $payload);
            return new TransferResponse(
                success: true,
                transferId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas em transfer: sem id')),
                money: Money::from((float) ($response['value'] ?? $request->money->amount()), Currency::BRL),
                status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
                message: 'PIX transfer scheduled',
                rawResponse: $response
            );
        }
        $bankCode = $request->bankCode ?? $meta['bank_code'] ?? null;
        $agency = $request->agencyNumber ?? $meta['agency'] ?? null;
        $account = $request->accountNumber ?? $meta['account'] ?? null;
        $doc = $request->documentNumber ?? $meta['document'] ?? null;
        $name = $request->recipientName ?? $meta['owner_name'] ?? null;
        $missingTed = [];
        foreach (['bankCode' => $bankCode, 'agencyNumber' => $agency, 'accountNumber' => $account, 'documentNumber' => $doc, 'recipientName' => $name] as $k => $v) {
            if (!is_string($v) || $v === '') { $missingTed[] = $k; }
        }
        if ($missingTed !== []) {
            throw new \InvalidArgumentException('TED Asaas: campos ausentes: ' . implode(', ', $missingTed));
        }
        [$acc, $digit] = array_pad(explode('-', $account, 2), 2, '0');
        $payload = [
            'value' => round($request->money->amount(), 2),
            'bankAccount' => array_filter([
                'bank' => ['code' => $bankCode],
                'accountName' => $meta['account_name'] ?? $name,
                'ownerName' => $name,
                'ownerBirthDate' => $meta['owner_birth_date'] ?? null,
                'cpfCnpj' => preg_replace('/\D/', '', $doc),
                'agency' => $agency,
                'account' => $acc,
                'accountDigit' => $digit,
            ], fn($v) => $v !== null && $v !== ''),
        ];
        if ($request->description) {
            $payload['description'] = $request->description;
        }
        $response = $this->request('POST', '/transfers', $payload);
        return new TransferResponse(
            success: true,
            transferId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas em transfer: sem id')),
            money: Money::from((float) ($response['value'] ?? $request->money->amount()), Currency::BRL),
            status: $this->mapAsaasStatus($response['status'] ?? 'PENDING'),
            message: 'Bank transfer scheduled',
            rawResponse: $response
        );
    }

    /**
     * Asaas: scheduleTransfer via API v3.
    */
    public function scheduleTransfer(TransferRequest $request, string $date): TransferResponse
    {
        $data = [
            'value' => $request->money->amount(),
            'scheduleDate' => $date,
        ];

        if (isset($request->metadata['pix_key'])) {
            $data['pixAddressKey'] = $request->metadata['pix_key'];
        }

        $response = $this->request('POST', '/transfers', $data);

        $money = Money::from((float) ($response['value'] ?? $request->money->amount()), Currency::BRL);

        return new TransferResponse(
            success: true,
            transferId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            money: $money,
            status: PaymentStatus::PENDING,
            message: 'Transfer scheduled successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: cancelScheduledTransfer via API v3.
    */
    public function cancelScheduledTransfer(string $transferId): TransferResponse
    {
        $response = $this->request('DELETE', "/transfers/{$transferId}");

        return new TransferResponse(
            success: true,
            transferId: $transferId,
            money: null,
            status: PaymentStatus::CANCELLED,
            message: 'Transfer cancelled successfully',
            rawResponse: $response
        );
    }

    // ==================== LINK DE PAGAMENTO ====================
    
    /**
     * Asaas: createPaymentLink via API v3.
    */
    public function createPaymentLink(PaymentLinkRequest $request): PaymentLinkResponse
    {
        $data = [
            'name' => $request->description ?? 'Payment Link',
            'description' => $request->description,
            'value' => $request->amount,
            'billingType' => 'UNDEFINED',
            'chargeType' => 'DETACHED',
        ];

        if (isset($request->metadata['due_date_limit_days'])) {
            $data['dueDateLimitDays'] = $request->metadata['due_date_limit_days'];
        }

        if (isset($request->metadata['max_installments'])) {
            $data['maxInstallmentCount'] = $request->metadata['max_installments'];
        }

        $response = $this->request('POST', '/paymentLinks', $data);

        return new PaymentLinkResponse(
            success: true,
            linkId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            url: ($response['url'] ?? throw new GatewayException('Resposta inesperada do Asaas em link: sem url')),
            status: 'active',
            message: 'Payment link created successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: getPaymentLink via API v3.
    */
    public function getPaymentLink(string $linkId): PaymentLinkResponse
    {
        $response = $this->request('GET', "/paymentLinks/{$linkId}");

        return new PaymentLinkResponse(
            success: true,
            linkId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            url: ($response['url'] ?? throw new GatewayException('Resposta inesperada do Asaas em link: sem url')),
            status: ($response['deleted'] ?? false) ? 'inactive' : 'active',
            message: 'Payment link retrieved successfully',
            rawResponse: $response
        );
    }

    /**
     * Asaas: expirePaymentLink via API v3.
    */
    public function expirePaymentLink(string $linkId): PaymentLinkResponse
    {
        $response = $this->request('DELETE', "/paymentLinks/{$linkId}");

        return new PaymentLinkResponse(
            success: true,
            linkId: $linkId,
            url: null,
            status: 'expired',
            message: 'Payment link expired successfully',
            rawResponse: $response
        );
    }

    // ==================== ANTIFRAUDE ====================
    
    /**
     * Asaas: analyzeTransaction via API v3.
    */
    public function analyzeTransaction(string $transactionId): array
    {
        throw new GatewayException('Anti-fraud analysis is automatic in Asaas');
    }

    /**
     * Asaas: addToBlacklist via API v3.
    */
    public function addToBlacklist(string $identifier, string $type): bool
    {
        throw new GatewayException('Blacklist management not available via API');
    }

    /**
     * Asaas: removeFromBlacklist via API v3.
    */
    public function removeFromBlacklist(string $identifier, string $type): bool
    {
        throw new GatewayException('Blacklist management not available via API');
    }

    // ==================== WEBHOOKS ====================
    
    /**
     * Registra webhook (valida URL; events real).
    */
    public function registerWebhook(string $url, array $events): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('registerWebhook: URL invalida.');
        }
        // POST /webhooks: events filtra por tipo (vazio = todos). O authToken
        // gerado aqui deve ser guardado: ele volta no header asaas-access-token.
        $data = [
            'name' => 'Webhook - ' . date('Y-m-d H:i:s'),
            'url' => $url,
            'enabled' => true,
            'interrupted' => false,
            'authToken' => bin2hex(random_bytes(32)),
        ];

        // Asaas não permite selecionar eventos específicos por webhook
        // Todos os eventos são enviados para todos os webhooks

                if ($events !== []) {
            $data['events'] = array_values($events);
        }

        $response = $this->request('POST', '/webhooks', $data);

        return [
            'webhook_id' => ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            'url' => $url,
            'events' => $events === [] ? ['all'] : array_values($events),
            'auth_token' => $data['authToken'],
        ];
    }

    /**
     * Asaas: listWebhooks via API v3.
    */
    public function listWebhooks(): array
    {
        $response = $this->request('GET', '/webhooks');
        return $response['data'] ?? [];
    }

    /**
     * Asaas: deleteWebhook via API v3.
    */
    public function deleteWebhook(string $webhookId): bool
    {
        $this->request('DELETE', "/webhooks/{$webhookId}");
        return true;
    }

    // ==================== SALDO ====================
    
    /**
     * Saldo da conta Asaas.
    */
    public function getBalance(): BalanceResponse
    {
        // TODO: GUIA A FAZER - endpoint e nome dos campos de resposta
        // (balance vs totalBalance) não confirmados contra a doc oficial
        // "Recuperar saldo da conta".
        $response = $this->request('GET', '/finance/balance');

        return new BalanceResponse(
            success: true,
            balance: $response['balance'] ?? $response['totalBalance'] ?? 0,
            availableBalance: $response['balance'] ?? $response['totalBalance'] ?? 0,
            pendingBalance: 0.0,
            currency: 'BRL',
            rawResponse: $response
        );
    }

    /**
     * Asaas: getSettlementSchedule via API v3.
    */
    public function getSettlementSchedule(array $filters = []): array
    {
        throw new GatewayException('Settlement schedule not available via API - check dashboard');
    }

    /**
     * Asaas: anticipateReceivables via API v3.
    */
    public function anticipateReceivables(array $transactionIds): PaymentResponse
    {
        // O endpoint processa UMA cobranca; >1 e recusado p/ nao ignorar o resto.
        if (count($transactionIds) !== 1) {
            throw new \InvalidArgumentException('Asaas: antecipe um recebivel por vez.');
        }
        $data = [
            'payment' => $transactionIds[0] ?? null,
        ];

        $response = $this->request('POST', '/anticipations', $data);

        $money = null;
        if (isset($response['value'])) {
            $money = Money::from($response['value'], Currency::BRL);
        }

        return new PaymentResponse(
            success: true,
            transactionId: ($response['id'] ?? throw new GatewayException('Resposta inesperada do Asaas: sem id')),
            status: PaymentStatus::PROCESSING,
            money: $money,
            message: 'Anticipation requested successfully',
            rawResponse: $response
        );
    }
}