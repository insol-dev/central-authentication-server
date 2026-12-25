<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Services\SignatureClient;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;

class SignatureTest extends TestCase
{
    public function test_nothing_is_signed_without_a_secret()
    {
        // The third is the default of versions up to 1.0.5, known to everybody.
        foreach ([null, '', 'default-signature-secret'] as $secret) {
            $this->configure(['cas-client.signature_secret' => $secret]);

            $this->assertArrayNotHasKey('x-signature', $this->headersOfARequest());
        }
    }

    public function test_the_configuration_brings_no_secret_of_its_own()
    {
        $config = require __DIR__ . '/../config/cas-client.php';

        $this->assertNull($config['signature_secret']);
        $this->assertNull($config['client_secret']);
    }

    public function test_requests_are_signed_with_the_configured_secret()
    {
        $this->configure(['cas-client.signature_secret' => 'my-own-secret']);
        $token = $this->server()->issueToken();
        $headers = $this->headersOfARequest($token);

        $body = json_encode([
            'token' => $token,
            'client_id' => StubCasServer::CLIENT_ID,
            'client_secret' => StubCasServer::CLIENT_SECRET,
        ]);
        $signed = 'POST|/api/sso/validate|' . $body . '|' . $headers['x-timestamp'] . '|' . StubCasServer::CLIENT_ID;

        $this->assertSame('sha256=' . hash_hmac('sha256', $signed, 'my-own-secret'), $headers['x-signature']);
    }

    public function test_signing_can_be_switched_off()
    {
        $this->configure(['cas-client.signature_secret' => 'my-own-secret', 'cas-client.enable_signature_validation' => false]);

        $this->assertArrayNotHasKey('x-signature', $this->headersOfARequest());
    }

    private function headersOfARequest(?string $token = null): array
    {
        $this->assertNotNull(CasClient::validateToken($token ?: $this->server()->issueToken()));
        $requests = $this->server()->requests('/api/sso/validate');

        return end($requests)['headers'];
    }

    public function test_the_signature_client_says_that_it_does_not_work()
    {
        $calls = [
            'generateRequestSignature' => ['POST', '/api/sso/validate', '{}'],
            'validateRequestSignature' => ['POST', '/api/sso/validate', '{}', 'signature', time()],
            'makeSignedRequest' => ['POST', '/api/sso/validate', []],
            'verifyWebhookSignature' => ['{}', 'signature'],
            'createResponseHeaders' => ['{}'],
            'validateSSOToken' => ['a.b.c'],
            'validateSSOTokenWithSignature' => [[], 'signature'],
            'generateTokenSignature' => [[]],
        ];

        foreach ($calls as $method => $arguments) {
            try {
                app('cas-signature-client')->$method(...$arguments);
                $this->fail($method . '() did not throw.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('CasClient::validateToken()', $e->getMessage(), $method);
            }
        }

        $this->assertStringContainsString('@deprecated', (string) (new \ReflectionClass(SignatureClient::class))->getDocComment());
    }
}
