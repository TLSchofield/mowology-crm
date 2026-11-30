<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Tests for FcmService's pure logic — isConfigured() and the private
 * error-code/base64url helpers (via reflection, no I/O involved). send()
 * itself makes real curl/OAuth2 calls — same hand-rolled house style as
 * ApnsService — and isn't mocked here; there's no credentialed environment
 * to exercise it against in CI.
 */
class FcmServiceTest extends TestCase
{
    public function testIsConfiguredFalseWithoutSecrets(): void
    {
        // Neither FCM_SERVICE_ACCOUNT_JSON nor FCM_PROJECT_ID is defined in
        // the test environment (secrets.php is never loaded here, per
        // Cardinal Rule #2) — isConfigured() must fail closed, not throw.
        $this->assertFalse(FcmService::isConfigured());
    }

    public function testExtractFcmErrorCodeFindsUnregistered(): void
    {
        $decoded = [
            'error' => [
                'code'    => 404,
                'status'  => 'NOT_FOUND',
                'details' => [
                    [
                        '@type'     => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                        'errorCode' => 'UNREGISTERED',
                    ],
                ],
            ],
        ];

        $this->assertSame('UNREGISTERED', $this->invokePrivate('extractFcmErrorCode', [$decoded]));
    }

    public function testExtractFcmErrorCodeReturnsNullWhenAbsent(): void
    {
        $this->assertNull($this->invokePrivate('extractFcmErrorCode', [['error' => ['message' => 'oops']]]));
        $this->assertNull($this->invokePrivate('extractFcmErrorCode', [null]));
    }

    public function testBase64urlHasNoPaddingOrUnsafeChars(): void
    {
        $encoded = $this->invokePrivate('base64url', ["\xFF\xEE\xDD any \x00 bytes"]);
        $this->assertStringNotContainsString('=', $encoded);
        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
    }

    public function testNormalMessageKeepsTheNotificationBlockAndFace(): void
    {
        $m = FcmService::buildMessage('tok', 'Sam [Sales]', 'Linda opened QUO-1', ['head' => 'sam', 'image_url' => 'https://x.test/sam.jpg', 'quote_id' => 5])['message'];
        $this->assertSame(['title' => 'Sam [Sales]', 'body' => 'Linda opened QUO-1', 'image' => 'https://x.test/sam.jpg'], $m['notification']);
        $this->assertSame('5', $m['data']['quote_id']);
        $this->assertArrayNotHasKey('lock_title', $m['data']);   // the Mowology crew app's message is exactly as before
    }

    public function testDataOnlyMessageCarriesPrivateLockScreenFieldsAndNoNotificationBlock(): void
    {
        $m = FcmService::buildMessage('tok', 'Sam [Sales]', 'Linda Park opened QUO-1 ($4,200.00)', ['open' => 'team', 'quote_id' => 5, 'image_url' => 'https://x.test/sam.jpg'], ['data_only' => true])['message'];
        $this->assertArrayNotHasKey('notification', $m);
        $this->assertSame('high', $m['android']['priority']);
        $this->assertSame('Sam [Sales]', $m['data']['title']);
        $this->assertSame('sam', $m['data']['head']);                       // inferred from the title for the app's channel
        $this->assertSame('Sam', $m['data']['lock_title']);
        $this->assertSame('A quote needs you', $m['data']['lock_body']);
        $this->assertStringNotContainsString('Linda', $m['data']['lock_title'] . $m['data']['lock_body']);
        $this->assertStringNotContainsString('4,200', $m['data']['lock_title'] . $m['data']['lock_body']);
        foreach ($m['data'] as $v) $this->assertIsString($v);               // FCM v1: every data value a string
    }

    public function testDataOnlyWithNoRecognisableHeadStillHasAGenericLockLine(): void
    {
        $m = FcmService::buildMessage('tok', 'Heads up', 'Linda owes 300', [], ['data_only' => true])['message'];
        $this->assertSame('Something needs you', $m['data']['lock_body']);
        $this->assertSame('Linda owes 300', $m['data']['body']);
    }

    /**
     * @param mixed[] $args
     * @return mixed
     */
    private function invokePrivate(string $method, array $args)
    {
        $ref = new ReflectionMethod(FcmService::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs(null, $args);
    }
}
