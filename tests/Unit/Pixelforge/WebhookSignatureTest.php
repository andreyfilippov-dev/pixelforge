<?php

namespace Tests\Unit\Pixelforge;

use App\Services\Pixelforge\WebhookSignature;
use Tests\TestCase;

class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test';

    public function test_valid_signature_is_accepted(): void
    {
        $payload = '{"id":"evt_1"}';

        $this->assertTrue(WebhookSignature::verify($payload, WebhookSignature::sign($payload, self::SECRET), self::SECRET));
    }

    public function test_signature_matches_the_documented_algorithm(): void
    {
        $payload = '{"id":"evt_1"}';
        $header = 't=1762265009,v1='.hash_hmac('sha256', '1762265009.'.$payload, self::SECRET);

        $this->assertTrue(WebhookSignature::verify($payload, $header, self::SECRET, now: 1762265009 + 10));
    }

    public function test_tampered_body_wrong_secret_and_garbage_are_rejected(): void
    {
        $header = WebhookSignature::sign('{"id":"evt_1"}', self::SECRET);

        $this->assertFalse(WebhookSignature::verify('{"id":"evt_2"}', $header, self::SECRET));
        $this->assertFalse(WebhookSignature::verify('{"id":"evt_1"}', $header, 'whsec_other'));
        $this->assertFalse(WebhookSignature::verify('{}', null, self::SECRET));
        $this->assertFalse(WebhookSignature::verify('{}', 'garbage', self::SECRET));
        $this->assertFalse(WebhookSignature::verify('{"id":"evt_1"}', $header, ''));
    }

    public function test_old_timestamps_are_rejected(): void
    {
        $header = WebhookSignature::sign('{}', self::SECRET, time() - 301);

        $this->assertFalse(WebhookSignature::verify('{}', $header, self::SECRET));
    }
}
