<?php

declare(strict_types=1);

namespace IsraelNogueira\PaymentHub\Webhooks\Signatures;

class AsaasAccessTokenValidator implements SignatureValidatorInterface
{
    /**
     * Valida notificacao Asaas pelo header asaas-access-token.
     *
     * O Asaas NAO assina o payload: compara-se o header com o authToken
     * gerado no cadastro do webhook (32-255 chars, sem espacos, nunca a API key).
     * Passe o header como $signature e o token salvo como $secret.
     */
    public function validate(string $rawBody, string $signature, string $secret): bool
    {
        if ($signature === '' || $secret === '') {
            return false;
        }

        return hash_equals($secret, $signature);
    }
}
