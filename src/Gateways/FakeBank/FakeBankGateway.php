<?php

namespace IsraelNogueira\PaymentHub\Gateways\FakeBank;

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

class FakeBankGateway implements PaymentGatewayInterface
{
    private FakeBankStorage $storage;
    private float $balance = 10000.00;

    /**
     * FakeBank: __construct (simulador em arquivo).
    */
    public function __construct(?string $storagePath = null)
    {
        $this->storage = new FakeBankStorage($storagePath);
    }

    // ==================== PAGAMENTO GENÉRICO ====================

    /**
     * FakeBank: createPayment (simulador em arquivo).
    */
    public function createPayment(array $data): PaymentResponse
    {
        if (isset($data['pixKey']) || ($data['paymentMethod'] ?? null) === 'pix') {
            $request = PixPaymentRequest::create(
                amount: $data['amount'] ?? 0,
                currency: $data['currency'] ?? 'BRL',
                description: $data['description'] ?? null,
                customerName: $data['customerName'] ?? null,
                customerDocument: $data['customerDocument'] ?? null,
                customerEmail: $data['customerEmail'] ?? null,
                expiresInMinutes: $data['expiresInMinutes'] ?? null,
                metadata: $data['metadata'] ?? null
            );
            return $this->createPixPayment($request);
        }

        if (isset($data['dueDate']) && !isset($data['cardNumber']) && !isset($data['cardToken'])) {
            $request = BoletoPaymentRequest::create(
                amount: $data['amount'] ?? 0,
                currency: $data['currency'] ?? 'BRL',
                dueDate: $data['dueDate'] ?? null,
                description: $data['description'] ?? null,
                customerName: $data['customerName'] ?? null,
                customerDocument: $data['customerDocument'] ?? null,
                customerEmail: $data['customerEmail'] ?? null,
                customerAddress: $data['customerAddress'] ?? null
            );
            return $this->createBoleto($request);
        }

        if (isset($data['cardNumber']) || isset($data['cardToken'])) {
            $request = CreditCardPaymentRequest::create(
                amount: $data['amount'] ?? 0,
                currency: $data['currency'] ?? 'BRL',
                cardToken: $data['cardToken'] ?? null,
                cardNumber: $data['cardNumber'] ?? null,
                cardHolderName: $data['cardHolderName'] ?? null,
                cardExpiryMonth: $data['cardExpiryMonth'] ?? null,
                cardExpiryYear: $data['cardExpiryYear'] ?? null,
                cardCvv: $data['cardCvv'] ?? null,
                installments: $data['installments'] ?? 1,
                capture: $data['capture'] ?? true,
                customerName: $data['customerName'] ?? null,
                customerDocument: $data['customerDocument'] ?? null,
                customerEmail: $data['customerEmail'] ?? null,
                billingAddress: $data['billingAddress'] ?? null
            );
            return $this->createCreditCardPayment($request);
        }

        throw new GatewayException('Invalid payment data: unable to determine payment method');
    }

    // ==================== PIX ====================
    /**
     * FakeBank: createPixPayment (simulador em arquivo).
    */
    public function createPixPayment(PixPaymentRequest $request): PaymentResponse
    {
        $transactionId = 'FAKE_PIX_' . bin2hex(random_bytes(8));
        
        $data = [
            'type' => 'pix',
            'status' => 'pending',
            'amount' => $request->money->amount(),
            'currency' => $request->money->currency()->value,
            'customer_name' => $request->customerName,
            'customer_document' => $request->customerDocument?->value(),
            'customer_email' => $request->customerEmail?->value(),
            'description' => $request->description,
            'qr_code' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            'qr_code_text' => '00020126330014BR.GOV.BCB.PIX0111' . $transactionId,
        ];
        
        $this->storage->save('transactions', $transactionId, $data);

        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'pending',
            amount: $request->money->amount(),
            currency: $request->money->currency()->value,
            message: 'PIX payment created successfully',
            rawResponse: $data,
            metadata: $request->metadata
        );
    }

    
    /**
     * FakeBank: getPixQrCode (simulador em arquivo).
    */
    public function getPixQrCode(string $transactionId): string
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        return $transaction['qr_code'] ?? '';
    }

    /**
     * FakeBank: getPixCopyPaste (simulador em arquivo).
    */
    public function getPixCopyPaste(string $transactionId): string
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        return $transaction['qr_code_text'] ?? '';
    }

    // ==================== CARTÃO DE CRÉDITO ====================
    
    /**
     * FakeBank: createCreditCardPayment (simulador em arquivo).
    */
    public function createCreditCardPayment(CreditCardPaymentRequest $request): PaymentResponse
    {
        $transactionId = 'FAKE_CC_' . bin2hex(random_bytes(8));
        
        // Número do cartão (só existe quando não veio via token)
        $cardNumber = $request->cardNumber?->value() ?? '';
        
        $data = [
            'type' => 'credit_card',
            'status' => 'approved',
            'amount' => $request->money->amount(),
            'currency' => $request->money->currency()->value,
            'installments' => $request->installments,
            'card_last4' => substr($cardNumber, -4),
            'card_brand' => $this->detectCardBrand($cardNumber),
            'customer_email' => $request->customerEmail?->value(),
            'description' => $request->description,
        ];
        
        $this->storage->save('transactions', $transactionId, $data);

        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'approved',
            amount: $request->money->amount(),
            currency: $request->money->currency()->value,
            message: 'Credit card payment approved',
            rawResponse: $data,
            metadata: $request->metadata
        );
    }

    /**
     * FakeBank: tokenizeCard (simulador em arquivo).
    */
    public function tokenizeCard(array $cardData): string
    {
        $token = 'FAKE_TOKEN_' . bin2hex(random_bytes(8));
        
        $tokenData = [
            'card_number_last4' => substr($cardData['number'] ?? '', -4),
            'card_brand' => $this->detectCardBrand($cardData['number'] ?? ''),
            'card_holder_name' => $cardData['holder_name'] ?? '',
            'card_expiry_month' => $cardData['expiry_month'] ?? '',
            'card_expiry_year' => $cardData['expiry_year'] ?? '',
            'is_active' => true,
        ];
        
        $this->storage->save('tokens', $token, $tokenData);
        
        return $token;
    }

    /**
     * FakeBank: capturePreAuthorization (simulador em arquivo).
    */
    public function capturePreAuthorization(string $transactionId, ?Money $amount = null): PaymentResponse
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        if (!$transaction) {
            return PaymentResponse::create(
                success: false,
                transactionId: $transactionId,
                status: 'failed',
                message: 'capturePreAuthorization failed: transaction not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('transactions', $transactionId, [
            'status' => 'captured',
            'captured_amount' => $amount?->amount() ?? $transaction['amount']
        ]);
        
        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'captured',
            amount: $amount?->amount() ?? $transaction['amount'] ?? 0.0,
            currency: $amount?->currency()->value ?? 'BRL',
            message: 'Pre-authorization captured',
            rawResponse: ['captured' => true]
        );
    }
    

    /**
     * FakeBank: cancelPreAuthorization (simulador em arquivo).
    */
    public function cancelPreAuthorization(string $transactionId): PaymentResponse
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        if (!$transaction) {
            return PaymentResponse::create(
                success: false,
                transactionId: $transactionId,
                status: 'failed',
                message: 'cancelPreAuthorization failed: transaction not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('transactions', $transactionId, [
            'status' => 'cancelled'
        ]);
        
        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'cancelled',
            amount: null,
            currency: 'BRL',
            message: 'Pre-authorization cancelled',
            rawResponse: ['cancelled' => true]
        );
    }

    // ==================== CARTÃO DE DÉBITO ====================
    
    /**
     * FakeBank: createDebitCardPayment (simulador em arquivo).
    */
    public function createDebitCardPayment(DebitCardPaymentRequest $request): PaymentResponse
    {
        $transactionId = 'FAKE_DC_' . bin2hex(random_bytes(8));

        $cardNumber = $request->cardNumber?->value() ?? '';
        
        $data = [
            'type' => 'debit_card',
            'status' => 'approved',
            'amount' => $request->money->amount(),
            'currency' => $request->money->currency()->value,
            'card_last4' => substr($cardNumber, -4),
            'card_brand' => $this->detectCardBrand($cardNumber),
        ];
        
        $this->storage->save('transactions', $transactionId, $data);
        
        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'approved',
            amount: $request->money->amount(),
            currency: $request->money->currency()->value,
            message: 'Debit card payment approved',
            rawResponse: $data
        );
    }

    // ==================== BOLETO ====================
    
    /**
     * FakeBank: createBoleto (simulador em arquivo).
    */
    public function createBoleto(BoletoPaymentRequest $request): PaymentResponse
    {
        $transactionId = 'FAKE_BOLETO_' . bin2hex(random_bytes(8));
        
        $data = [
            'type' => 'boleto',
            'status' => 'pending',
            'amount' => $request->money->amount(),
            'currency' => $request->money->currency()->value,
            'due_date' => $request->dueDate,
            'customer_name' => $request->customerName,
            'customer_document' => $request->customerDocument?->value(),
            'barcode' => '34191.79001 01043.510047 91020.150008 1 84460000002000',
            'url' => 'https://fakebank.com/boleto/' . $transactionId,
        ];
        
        $this->storage->save('transactions', $transactionId, $data);

        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'pending',
            amount: $request->money->amount(),
            currency: $request->money->currency()->value,
            message: 'Boleto created successfully',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: getBoletoUrl (simulador em arquivo).
    */
    public function getBoletoUrl(string $transactionId): string
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        return $transaction['url'] ?? '';
    }

    /**
     * FakeBank: cancelBoleto (simulador em arquivo).
    */
    public function cancelBoleto(string $transactionId): PaymentResponse
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        
        if ($transaction) {
            $this->storage->update('transactions', $transactionId, [
                'status' => 'cancelled'
            ]);
        }
        
        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'cancelled',
            amount: null,
            currency: 'BRL',
            message: 'Boleto cancelled',
            rawResponse: ['cancelled' => true]
        );
    }

    // ==================== ASSINATURAS/RECORRÊNCIA ====================
    
    /**
     * FakeBank: createSubscription (simulador em arquivo).
    */
    public function createSubscription(SubscriptionRequest $request): SubscriptionResponse
    {
        $subscriptionId = 'FAKE_SUB_' . bin2hex(random_bytes(8));
        
        $data = [
            'amount' => $request->getAmount(),
            'currency' => $request->getCurrency(),
            'interval' => $request->getInterval(),
            'customer_id' => $request->customerId,
            'card_token' => $request->cardToken,
            'status' => 'active',
            'description' => $request->description,
            'trial_days' => $request->trialDays,
            'cycles' => $request->cycles,
        ];
        
        $this->storage->save('subscriptions', $subscriptionId, $data);
        
        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'active',
            message: 'Subscription created',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: cancelSubscription (simulador em arquivo).
    */
    public function cancelSubscription(string $subscriptionId): SubscriptionResponse
    {
        $subscription = $this->storage->get('subscriptions', $subscriptionId);
        if (!$subscription) {
            return new SubscriptionResponse(
                success: false,
                subscriptionId: $subscriptionId,
                status: 'cancelled',
                message: 'Subscription not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('subscriptions', $subscriptionId, [
            'status' => 'cancelled'
        ]);
        
        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'cancelled',
            message: 'Subscription cancelled',
            rawResponse: $subscription
        );
    }

    /**
     * FakeBank: suspendSubscription (simulador em arquivo).
    */
    public function suspendSubscription(string $subscriptionId): SubscriptionResponse
    {
        $subscription = $this->storage->get('subscriptions', $subscriptionId);
        if (!$subscription) {
            return new SubscriptionResponse(
                success: false,
                subscriptionId: $subscriptionId,
                status: 'suspended',
                message: 'Subscription not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('subscriptions', $subscriptionId, [
            'status' => 'suspended'
        ]);
        
        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'suspended',
            message: 'Subscription suspended',
            rawResponse: $subscription
        );
    }

    /**
     * FakeBank: reactivateSubscription (simulador em arquivo).
    */
    public function reactivateSubscription(string $subscriptionId): SubscriptionResponse
    {
        $subscription = $this->storage->get('subscriptions', $subscriptionId);
        if (!$subscription) {
            return new SubscriptionResponse(
                success: false,
                subscriptionId: $subscriptionId,
                status: 'active',
                message: 'Subscription not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('subscriptions', $subscriptionId, [
            'status' => 'active'
        ]);
        
        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'active',
            message: 'Subscription reactivated',
            rawResponse: $subscription
        );
    }

    /**
     * FakeBank: updateSubscription (simulador em arquivo).
    */
    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResponse
    {
        $ok = $this->storage->update('subscriptions', $subscriptionId, $data);

        if (!$ok) {
            return new SubscriptionResponse(
                success: false,
                subscriptionId: $subscriptionId,
                status: 'not_found',
                message: 'Subscription not found',
                rawResponse: []
            );
        }
        
        return new SubscriptionResponse(
            success: true,
            subscriptionId: $subscriptionId,
            status: 'active',
            message: 'Subscription updated',
            rawResponse: $data
        );
    }

    // ==================== TRANSAÇÕES ====================
    
    /**
     * FakeBank: getTransactionStatus (simulador em arquivo).
    */
    public function getTransactionStatus(string $transactionId): TransactionStatusResponse
    {
        $transaction = $this->storage->get('transactions', $transactionId);
        
        return TransactionStatusResponse::create(
            success: $transaction !== null,
            transactionId: $transactionId,
            status: $transaction['status'] ?? 'not_found',
            amount: $transaction['amount'] ?? null,
            currency: $transaction['currency'] ?? 'BRL',
            rawResponse: $transaction ?? []
        );
    }

    /**
     * FakeBank: listTransactions (simulador em arquivo).
    */
    public function listTransactions(array $filters = []): array
    {
        return $this->storage->find('transactions', $filters);
    }

    // ==================== ESTORNOS E CHARGEBACKS ====================
    
    /**
     * FakeBank: refund (simulador em arquivo).
    */
    public function refund(RefundRequest $request): RefundResponse
    {
        $refundId = 'FAKE_REFUND_' . bin2hex(random_bytes(8));
        
        // Busca transação original
        $transaction = $this->storage->get('transactions', $request->transactionId);
        if (!$transaction) {
            return new RefundResponse(
                success: false,
                refundId: '',
                transactionId: $request->transactionId,
                money: Money::zero(),
                status: PaymentStatus::FAILED,
                message: 'Transaction not found',
                rawResponse: []
            );
        }
        
        // Verifica se é estorno parcial
        $isPartialRefund = $request->isPartialRefund();
        
        // Define valor do estorno
        $refundAmount = $isPartialRefund 
            ? $request->getAmount() 
            : ($transaction['amount'] ?? 0.0);
        
        $data = [
            'transaction_id' => $request->transactionId,
            'amount' => $refundAmount,
            'original_amount' => $transaction['amount'] ?? null,
            'refund_type' => $isPartialRefund ? 'partial' : 'full',
            'reason' => $request->reason ?? null,
            'status' => 'refunded',
        ];
        
        $this->storage->save('refunds', $refundId, $data);
        
        return new RefundResponse(
            success: true,
            refundId: $refundId,
            transactionId: $request->transactionId,
            money: Money::from($refundAmount, Currency::BRL),
            status: PaymentStatus::REFUNDED,
            message: $isPartialRefund ? 'Partial refund processed' : 'Full refund processed',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: partialRefund (simulador em arquivo).
    */
    public function partialRefund(string $transactionId, Money $amount): RefundResponse
    {
        $refundId = 'FAKE_REFUND_' . bin2hex(random_bytes(8));
        $transaction = $this->storage->get('transactions', $transactionId);
        $fail = function (string $msg) use ($transactionId, $amount): RefundResponse {
            return new RefundResponse(
                success: false,
                refundId: '',
                transactionId: $transactionId,
                money: $amount,
                status: PaymentStatus::FAILED,
                message: $msg,
                rawResponse: []
            );
        };
        if (!$transaction) {
            return $fail('Transaction not found');
        }
        if ($amount->amount() > ($transaction['amount'] ?? 0)) {
            return $fail('Refund exceeds original amount');
        }
        
        $data = [
            'transaction_id' => $transactionId,
            'amount' => $amount->amount(),
            'status' => 'refunded',
            'type' => 'partial',
        ];
        
        $this->storage->save('refunds', $refundId, $data);
        
        return new RefundResponse(
            success: true,
            refundId: $refundId,
            transactionId: $transactionId,
            money: $amount,
            status: PaymentStatus::REFUNDED,
            message: 'Partial refund processed',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: getChargebacks (simulador em arquivo).
    */
    public function getChargebacks(array $filters = []): array
    {
        return [];
    }

    /**
     * FakeBank: disputeChargeback (simulador em arquivo).
    */
    public function disputeChargeback(string $chargebackId, array $evidence): PaymentResponse
    {
        return PaymentResponse::create(
            success: true,
            transactionId: $chargebackId,
            status: 'under_review',
            amount: null,
            currency: 'BRL',
            message: 'Chargeback dispute submitted',
            rawResponse: $evidence
        );
    }

    // ==================== SPLIT DE PAGAMENTO ====================
    
    /**
     * FakeBank: createSplitPayment (simulador em arquivo).
    */
    public function createSplitPayment(SplitPaymentRequest $request): PaymentResponse
    {
        $transactionId = 'FAKE_SPLIT_' . bin2hex(random_bytes(8));
        
        $data = [
            'type' => 'split_payment',
            'status' => 'approved',
            'amount' => $request->money->amount(),
            'splits' => $request->splits ?? [],
        ];
        
        $this->storage->save('transactions', $transactionId, $data);
        
        return PaymentResponse::create(
            success: true,
            transactionId: $transactionId,
            status: 'approved',
            amount: $request->money->amount(),
            currency: $request->money->currency()->value,
            message: 'Split payment created',
            rawResponse: $data
        );
    }

    // ==================== SUB-CONTAS ====================
    
    /**
     * FakeBank: createSubAccount (simulador em arquivo).
    */
    public function createSubAccount(SubAccountRequest $request): SubAccountResponse
    {
        $subAccountId = 'FAKE_SUB_ACC_' . bin2hex(random_bytes(8));
        
        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'document_number' => $request->documentNumber,
            'status' => 'active',
        ];
        
        $this->storage->save('sub_accounts', $subAccountId, $data);
        
        return new SubAccountResponse(
            success: true,
            subAccountId: $subAccountId,
            status: 'active',
            message: 'Sub-account created',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: updateSubAccount (simulador em arquivo).
    */
    public function updateSubAccount(string $subAccountId, array $data): SubAccountResponse
    {
        $this->storage->update('sub_accounts', $subAccountId, $data);
        
        return new SubAccountResponse(
            success: true,
            subAccountId: $subAccountId,
            status: 'active',
            message: 'Sub-account updated',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: getSubAccount (simulador em arquivo).
    */
    public function getSubAccount(string $subAccountId): SubAccountResponse
    {
        $subAccount = $this->storage->get('sub_accounts', $subAccountId);
        
        return new SubAccountResponse(
            success: $subAccount !== null,
            subAccountId: $subAccountId,
            status: $subAccount['status'] ?? 'not_found',
            message: 'Sub-account retrieved',
            rawResponse: $subAccount ?? []
        );
    }

    /**
     * FakeBank: activateSubAccount (simulador em arquivo).
    */
    public function activateSubAccount(string $subAccountId): SubAccountResponse
    {
        $this->storage->update('sub_accounts', $subAccountId, ['status' => 'active']);
        
        return new SubAccountResponse(
            success: true,
            subAccountId: $subAccountId,
            status: 'active',
            message: 'Sub-account activated',
            rawResponse: []
        );
    }

    /**
     * FakeBank: deactivateSubAccount (simulador em arquivo).
    */
    public function deactivateSubAccount(string $subAccountId): SubAccountResponse
    {
        $this->storage->update('sub_accounts', $subAccountId, ['status' => 'inactive']);
        
        return new SubAccountResponse(
            success: true,
            subAccountId: $subAccountId,
            status: 'inactive',
            message: 'Sub-account deactivated',
            rawResponse: []
        );
    }

    // ==================== WALLETS ====================
    
    /**
     * FakeBank: createWallet (simulador em arquivo).
    */
    public function createWallet(WalletRequest $request): WalletResponse
    {
        $walletId = 'FAKE_WALLET_' . bin2hex(random_bytes(8));
        $data = [
            'customer_id' => $request->customerId ?? null,
            'balance' => 0.0,
            'currency' => $request->currency->value,
        ];
        
        $this->storage->save('wallets', $walletId, $data);
        
        return new WalletResponse(
            success: true,
            walletId: $walletId,
            balance: 0.0,
            currency: $request->currency->value,
            message: 'Wallet created',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: addBalance (simulador em arquivo).
    */
    public function addBalance(string $walletId, Money $amount): WalletResponse
    {
        $wallet = $this->storage->get('wallets', $walletId);
        
        if ($wallet) {
            $newBalance = ($wallet['balance'] ?? 0) + $amount->amount();
            $this->storage->update('wallets', $walletId, ['balance' => $newBalance]);
            
            return new WalletResponse(
                success: true,
                walletId: $walletId,
                balance: $newBalance,
                currency: $wallet['currency'] ?? 'BRL',
                message: 'Balance added',
                rawResponse: []
            );
        }
        
        return new WalletResponse(
            success: false,
            walletId: $walletId,
            balance: 0,
            currency: 'BRL',
            message: 'Wallet not found',
            rawResponse: []
        );
    }

    /**
     * FakeBank: deductBalance (simulador em arquivo).
    */
    public function deductBalance(string $walletId, Money $amount): WalletResponse
    {
        $wallet = $this->storage->get('wallets', $walletId);
        
        if ($wallet) {
            if (($wallet['balance'] ?? 0) < $amount->amount()) {
                return new WalletResponse(
                    success: false,
                    walletId: $walletId,
                    balance: ($wallet['balance'] ?? 0),
                    currency: $wallet['currency'] ?? 'BRL',
                    message: 'Insufficient funds',
                    rawResponse: []
                );
            }
            $newBalance = ($wallet['balance'] ?? 0) - $amount->amount();
            $this->storage->update('wallets', $walletId, ['balance' => $newBalance]);
            
            return new WalletResponse(
                success: true,
                walletId: $walletId,
                balance: $newBalance,
                currency: $wallet['currency'] ?? 'BRL',
                message: 'Balance deducted',
                rawResponse: []
            );
        }
        
        return new WalletResponse(
            success: false,
            walletId: $walletId,
            balance: 0,
            currency: 'BRL',
            message: 'Wallet not found',
            rawResponse: []
        );
    }

    /**
     * FakeBank: getWalletBalance (simulador em arquivo).
    */
    public function getWalletBalance(string $walletId): BalanceResponse
    {
        $wallet = $this->storage->get('wallets', $walletId);
        
        return new BalanceResponse(
            success: $wallet !== null,
            balance: $wallet['balance'] ?? 0,
            availableBalance: $wallet['balance'] ?? 0,
            pendingBalance: 0.0,
            currency: $wallet['currency'] ?? 'BRL',
            rawResponse: $wallet ?? []
        );
    }

    /**
     * FakeBank: transferBetweenWallets (simulador em arquivo).
    */
    public function transferBetweenWallets(string $fromWalletId, string $toWalletId, Money $amount): TransferResponse
    {
        $transferId = 'FAKE_TRANSFER_' . bin2hex(random_bytes(8));
        $from = $this->storage->get('wallets', $fromWalletId);
        $to = $this->storage->get('wallets', $toWalletId);
        if (!$from || !$to) {
            return new TransferResponse(
                success: false,
                transferId: $transferId,
                money: $amount,
                status: PaymentStatus::FAILED,
                message: 'Wallet not found',
                rawResponse: []
            );
        }
        if (($from['balance'] ?? 0) < $amount->amount()) {
            return new TransferResponse(
                success: false,
                transferId: $transferId,
                money: $amount,
                status: PaymentStatus::FAILED,
                message: 'Insufficient funds',
                rawResponse: []
            );
        }
        
        $this->deductBalance($fromWalletId, $amount);
        $this->addBalance($toWalletId, $amount);
        
        $data = [
            'from_wallet_id' => $fromWalletId,
            'to_wallet_id' => $toWalletId,
            'amount' => $amount->amount(),
            'status' => 'completed',
        ];
        
        $this->storage->save('transfers', $transferId, $data);
        
        return new TransferResponse(
            success: true,
            transferId: $transferId,
            money: $amount,
            status: PaymentStatus::fromString('completed'),
            message: 'Transfer completed',
            rawResponse: $data
        );
    }

    // ==================== ESCROW (CUSTÓDIA) ====================
    
    /**
     * FakeBank: holdInEscrow (simulador em arquivo).
    */
    public function holdInEscrow(EscrowRequest $request): EscrowResponse
    {
        $escrowId = 'FAKE_ESCROW_' . bin2hex(random_bytes(8));
        
        $data = [
            'amount' => $request->getAmount(),
            'currency' => $request->getCurrency(),
            'status' => 'held',
        ];
        
        $this->storage->save('escrows', $escrowId, $data);
        
        return new EscrowResponse(
            success: true,
            escrowId: $escrowId,
            amount: $request->getAmount(),
            status: 'held',
            message: 'Amount held in escrow',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: releaseEscrow (simulador em arquivo).
    */
    public function releaseEscrow(string $escrowId): EscrowResponse
    {
        $escrow = $this->storage->get('escrows', $escrowId);
        if (!$escrow) {
            return new EscrowResponse(
                success: false,
                escrowId: $escrowId,
                amount: null,
                status: 'not_found',
                message: 'Escrow not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('escrows', $escrowId, ['status' => 'released']);
        
        return new EscrowResponse(
            success: true,
            escrowId: $escrowId,
            amount: $escrow['amount'] ?? null,
            status: 'released',
            message: 'Escrow released',
            rawResponse: $escrow
        );
    }

    /**
     * FakeBank: partialReleaseEscrow (simulador em arquivo).
    */
    public function partialReleaseEscrow(string $escrowId, Money $amount): EscrowResponse
    {
        $escrow = $this->storage->get('escrows', $escrowId);
        if (!$escrow) {
            return new EscrowResponse(
                success: false,
                escrowId: $escrowId,
                amount: null,
                status: 'not_found',
                message: 'Escrow not found',
                rawResponse: []
            );
        }
        if ($amount->amount() > ($escrow['amount'] ?? 0)) {
            return new EscrowResponse(
                success: false,
                escrowId: $escrowId,
                amount: $escrow['amount'] ?? null,
                status: $escrow['status'] ?? 'held',
                message: 'Release exceeds held amount',
                rawResponse: []
            );
        }
        
        $newAmount = ($escrow['amount'] ?? 0) - $amount->amount();
        $this->storage->update('escrows', $escrowId, [
            'amount' => $newAmount,
            'status' => 'partially_released'
        ]);
        
        return new EscrowResponse(
            success: true,
            escrowId: $escrowId,
            amount: $amount->amount(),
            status: 'partially_released',
            message: 'Escrow partially released',
            rawResponse: []
        );
    }

    /**
     * FakeBank: cancelEscrow (simulador em arquivo).
    */
    public function cancelEscrow(string $escrowId): EscrowResponse
    {
        $escrow = $this->storage->get('escrows', $escrowId);
        if (!$escrow) {
            return new EscrowResponse(
                success: false,
                escrowId: $escrowId,
                amount: null,
                status: 'not_found',
                message: 'Escrow not found',
                rawResponse: []
            );
        }
        
        $this->storage->update('escrows', $escrowId, ['status' => 'cancelled']);
        
        return new EscrowResponse(
            success: true,
            escrowId: $escrowId,
            amount: null,
            status: 'cancelled',
            message: 'Escrow cancelled',
            rawResponse: []
        );
    }

    // ==================== TRANSFERÊNCIAS E SAQUES ====================
    
    /**
     * FakeBank: transfer (simulador em arquivo).
    */
    public function transfer(TransferRequest $request): TransferResponse
    {
        $transferId = 'FAKE_TRANSFER_' . bin2hex(random_bytes(8));
        
        $data = [
            'amount' => $request->money->amount(),
            'recipient_id' => $request->recipientId,
            'status' => 'completed',
        ];
        
        $this->storage->save('transfers', $transferId, $data);
        
        return new TransferResponse(
            success: true,
            transferId: $transferId,
            money: $request->money,
            status: PaymentStatus::fromString('completed'),
            message: 'Transfer completed',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: scheduleTransfer (simulador em arquivo).
    */
    public function scheduleTransfer(TransferRequest $request, string $date): TransferResponse
    {
        $transferId = 'FAKE_TRANSFER_' . bin2hex(random_bytes(8));
        
        $data = [
            'amount' => $request->money->amount(),
            'recipient_id' => $request->recipientId,
            'status' => 'scheduled',
            'scheduled_date' => $date,
        ];
        
        $this->storage->save('transfers', $transferId, $data);
        
        return new TransferResponse(
            success: true,
            transferId: $transferId,
            money: $request->money,
            status: PaymentStatus::fromString('scheduled'),
            message: 'Transfer scheduled',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: cancelScheduledTransfer (simulador em arquivo).
    */
    public function cancelScheduledTransfer(string $transferId): TransferResponse
    {
        $transfer = $this->storage->get('transfers', $transferId);
        
        if ($transfer) {
            $this->storage->update('transfers', $transferId, ['status' => 'cancelled']);
        }
        
        $money = isset($transfer['amount']) 
            ? Money::from($transfer['amount'], Currency::BRL)
            : null;
        
        return new TransferResponse(
            success: true,
            transferId: $transferId,
            money: $money,
            status: PaymentStatus::fromString('cancelled'),
            message: 'Scheduled transfer cancelled',
            rawResponse: []
        );
    }

    // ==================== LINK DE PAGAMENTO ====================
    
    /**
     * FakeBank: createPaymentLink (simulador em arquivo).
    */
    public function createPaymentLink(PaymentLinkRequest $request): PaymentLinkResponse
    {
        $linkId = 'FAKE_LINK_' . bin2hex(random_bytes(8));
        
        $data = [
            'amount' => $request->amount,
            'description' => $request->description ?? null,
            'url' => 'https://fakebank.com/pay/' . $linkId,
            'status' => 'active',
        ];
        
        $this->storage->save('payment_links', $linkId, $data);
        
        return new PaymentLinkResponse(
            success: true,
            linkId: $linkId,
            url: $data['url'],
            status: 'active',
            message: 'Payment link created',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: getPaymentLink (simulador em arquivo).
    */
    public function getPaymentLink(string $linkId): PaymentLinkResponse
    {
        $link = $this->storage->get('payment_links', $linkId);
        
        return new PaymentLinkResponse(
            success: $link !== null,
            linkId: $linkId,
            url: $link['url'] ?? null,
            status: $link['status'] ?? 'not_found',
            message: 'Payment link retrieved',
            rawResponse: $link ?? []
        );
    }

    /**
     * FakeBank: expirePaymentLink (simulador em arquivo).
    */
    public function expirePaymentLink(string $linkId): PaymentLinkResponse
    {
        $link = $this->storage->get('payment_links', $linkId);
        
        if ($link) {
            $this->storage->update('payment_links', $linkId, ['status' => 'expired']);
        }
        
        return new PaymentLinkResponse(
            success: true,
            linkId: $linkId,
            url: null,
            status: 'expired',
            message: 'Payment link expired',
            rawResponse: []
        );
    }

    // ==================== CLIENTES ====================
    
    /**
     * FakeBank: createCustomer (simulador em arquivo).
    */
    public function createCustomer(CustomerRequest $request): CustomerResponse
    {
        $customerId = 'FAKE_CUST_' . bin2hex(random_bytes(8));
        
        $data = [
            'name' => $request->name,
            'email' => $request->email->value(),
            'document' => $request->document?->value(),
            'phone' => $request->phone ?? null,
        ];
        
        $this->storage->save('customers', $customerId, $data);
        
        return new CustomerResponse(
            success: true,
            customerId: $customerId,
            message: 'Customer created',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: updateCustomer (simulador em arquivo).
    */
    public function updateCustomer(string $customerId, array $data): CustomerResponse
    {
        $this->storage->update('customers', $customerId, $data);
        
        return new CustomerResponse(
            success: true,
            customerId: $customerId,
            message: 'Customer updated',
            rawResponse: $data
        );
    }

    /**
     * FakeBank: getCustomer (simulador em arquivo).
    */
    public function getCustomer(string $customerId): CustomerResponse
    {
        $customer = $this->storage->get('customers', $customerId);
        
        return new CustomerResponse(
            success: $customer !== null,
            customerId: $customerId,
            message: 'Customer retrieved',
            rawResponse: $customer ?? []
        );
    }

    /**
     * FakeBank: listCustomers (simulador em arquivo).
    */
    public function listCustomers(array $filters = []): array
    {
        return $this->storage->find('customers', $filters);
    }

    // ==================== ANTIFRAUDE ====================
    
    /**
     * FakeBank: analyzeTransaction (simulador em arquivo).
    */
    public function analyzeTransaction(string $transactionId): array
    {
        return [
            'risk_score' => rand(1, 100),
            'status' => 'approved',
            'recommendation' => 'approve',
        ];
    }

    /**
     * FakeBank: addToBlacklist (simulador em arquivo).
    */
    public function addToBlacklist(string $identifier, string $type): bool
    {
        return true;
    }

    /**
     * FakeBank: removeFromBlacklist (simulador em arquivo).
    */
    public function removeFromBlacklist(string $identifier, string $type): bool
    {
        return true;
    }

    // ==================== WEBHOOKS ====================
    
    /**
     * FakeBank: registerWebhook (simulador em arquivo).
    */
    public function registerWebhook(string $url, array $events): array
    {
        return [
            'webhook_id' => 'FAKE_WEBHOOK_' . bin2hex(random_bytes(8)),
            'url' => $url,
            'events' => $events,
        ];
    }

    /**
     * FakeBank: listWebhooks (simulador em arquivo).
    */
    public function listWebhooks(): array
    {
        return [];
    }

    /**
     * FakeBank: deleteWebhook (simulador em arquivo).
    */
    public function deleteWebhook(string $webhookId): bool
    {
        return true;
    }

    // ==================== SALDO E CONCILIAÇÃO ====================
    
    /**
     * FakeBank: getBalance (simulador em arquivo).
    */
    public function getBalance(): BalanceResponse
    {
        return new BalanceResponse(
            success: true,
            balance: $this->balance,
            availableBalance: $this->balance,
            pendingBalance: 0.0,
            currency: 'BRL',
            rawResponse: []
        );
    }

    /**
     * FakeBank: getSettlementSchedule (simulador em arquivo).
    */
    public function getSettlementSchedule(array $filters = []): array
    {
        return [];
    }

    /**
     * FakeBank: anticipateReceivables (simulador em arquivo).
    */
    public function anticipateReceivables(array $transactionIds): PaymentResponse
    {
        return PaymentResponse::create(
            success: true,
            transactionId: 'FAKE_ANTICIPATION_' . bin2hex(random_bytes(8)),
            status: 'processing',
            amount: null,
            currency: 'BRL',
            message: 'Anticipation requested',
            rawResponse: ['transaction_ids' => $transactionIds]
        );
    }

    // ==================== HELPERS ====================
    
    /**
     * Bandeira por BIN (ordem importa: Elo antes de Visa, bins 4xxx).
     * Utilitario de simulador: nao valida numero, so classifica prefixo.
     */
    private function detectCardBrand(string $cardNumber): string
    {
        $cardNumber = preg_replace('/\D/', '', $cardNumber);
        
        // Elo e Hipercard antes: tem BIN iniciado em 4/6 que a Visa captaria.
        $patterns = [
            'elo' => '/^(4011|4312|4389|4514|4576|5041|5066|5067|6277|6362|6363|6504|6505|6516)/',
            'hipercard' => '/^606282/',
            'amex' => '/^3[47]/',
            'mastercard' => '/^5[1-5]/',
            'visa' => '/^4/',
        ];
        
        foreach ($patterns as $brand => $pattern) {
            if (preg_match($pattern, $cardNumber)) {
                return $brand;
            }
        }
        
        return 'unknown';
    }
}
