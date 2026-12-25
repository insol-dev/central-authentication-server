<?php

namespace CasSystem\LaravelClient\Services;

/**
 * @deprecated Every method throws. One System does not check the signatures
 *             that this class made, and most of its methods never worked. Use
 *             CasClient::validateToken() to validate a token.
 */
class SignatureClient
{
    /**
     * Generate signature for outgoing requests to CAS server
     */
    public function generateRequestSignature(
        string $method,
        string $path,
        string $body,
        ?int $timestamp = null
    ): array {
        throw $this->unusable();
    }

    /**
     * Validate incoming request signature from CAS server
     */
    public function validateRequestSignature(
        string $method,
        string $path,
        string $body,
        string $signature,
        int $timestamp
    ): bool {
        throw $this->unusable();
    }

    /**
     * Make signed HTTP request to CAS server
     */
    public function makeSignedRequest(
        string $method,
        string $endpoint,
        array $data = []
    ): array {
        throw $this->unusable();
    }

    /**
     * Validate webhook signature from CAS server
     */
    public function verifyWebhookSignature(
        string $payload,
        string $signature
    ): bool {
        throw $this->unusable();
    }

    /**
     * Create signature validation headers for response to CAS server
     */
    public function createResponseHeaders(string $body): array
    {
        throw $this->unusable();
    }

    /**
     * Validate incoming SSO token with signature verification
     */
    public function validateSSOToken(string $token, ?string $signature = null): array
    {
        throw $this->unusable();
    }

    /**
     * Validate SSO token with signature
     */
    public function validateSSOTokenWithSignature(array $tokenData, string $signature): bool
    {
        throw $this->unusable();
    }

    /**
     * Generate signature for SSO tokens
     */
    public function generateTokenSignature(array $tokenData): string
    {
        throw $this->unusable();
    }

    private function unusable(): \RuntimeException
    {
        return new \RuntimeException(
            'SignatureClient does not work with One System and is deprecated.'
            . ' Use CasClient::validateToken() to validate a token.'
        );
    }
}
