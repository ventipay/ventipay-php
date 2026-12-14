<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use PHPUnit\Framework\Attributes\RequiresPhp;
use VentiPay\VentiPay;
use VentiPay\VentiPayError;
use VentiPay\VentiPaySignatureVerificationError;
use VentiPay\WebhookEvent;
use VentiPay\Webhooks;

final class WebhooksTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const NOW = 1_795_700_000;

    // What a delivery carries: the event's id, type and mode, and the object it is about.
    private const BODY = '{"id":"evt_1","type":"checkout.paid","live":true,"data":{"id":"chk_1","note":"Café ñandú","metadata":{}}}';

    /** Signed the way the API does it: HMAC-SHA256 of "<t>.<body>", hex. */
    private static function sign(string $body, string $secret = self::SECRET, int $timestamp = self::NOW): string
    {
        return "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    public function testADeliverySignedWithTheEndpointSecretGivesItsEvent(): void
    {
        $event = Webhooks::constructEvent(self::BODY, self::sign(self::BODY), self::SECRET, now: self::NOW);

        self::assertInstanceOf(WebhookEvent::class, $event);
        self::assertSame('evt_1', $event->id);
        self::assertSame('checkout.paid', $event->type);
        self::assertTrue($event->live);
        self::assertSame(['id' => 'chk_1', 'note' => 'Café ñandú', 'metadata' => []], $event->data);
        self::assertSame(self::BODY, json_encode($event, JSON_UNESCAPED_UNICODE));
    }

    public function testTheHeaderMayArriveAsAOneItemList(): void
    {
        self::assertSame('evt_1', Webhooks::constructEvent(self::BODY, [self::sign(self::BODY)], self::SECRET, now: self::NOW)->id);
    }

    public function testAChangedBodyAnotherSecretOrAMadeUpSignatureIsRefused(): void
    {
        $signed = self::sign(self::BODY);
        $refused = [
            [str_replace('chk_1', 'chk_2', self::BODY), $signed, self::SECRET],
            [self::BODY, self::sign(self::BODY, 'whsec_other'), self::SECRET],
            [self::BODY, $signed, 'whsec_other'],
            [self::BODY, 't=' . self::NOW . ',v1=' . str_repeat('0', 64), self::SECRET],
            [self::BODY, 't=' . self::NOW . ',v1=not-hex', self::SECRET],
            [self::BODY, 't=' . self::NOW . ',v1=ñ', self::SECRET],
            // The same signature under another timestamp does not verify: the timestamp is signed too.
            [self::BODY, str_replace('t=' . self::NOW, 't=' . (self::NOW + 1), $signed), self::SECRET],
            [self::BODY . "\n", $signed, self::SECRET],
        ];
        foreach ($refused as [$payload, $header, $secret]) {
            $this->caught(
                VentiPaySignatureVerificationError::class,
                static fn() => Webhooks::constructEvent($payload, $header, $secret, now: self::NOW),
                'does not match',
            );
        }
    }

    public function testADeliveryOlderThanTheToleranceIsRefusedUnlessTheCheckIsTurnedOff(): void
    {
        $header = self::sign(self::BODY, self::SECRET, self::NOW - 301);

        $this->caught(
            VentiPaySignatureVerificationError::class,
            static fn() => Webhooks::verifySignature(self::BODY, $header, self::SECRET, now: self::NOW),
            'outside the tolerance',
        );
        Webhooks::verifySignature(self::BODY, $header, self::SECRET, now: self::NOW, tolerance: 600);
        Webhooks::verifySignature(self::BODY, $header, self::SECRET, now: self::NOW, tolerance: 0);
        Webhooks::verifySignature(self::BODY, self::sign(self::BODY, self::SECRET, self::NOW - 299), self::SECRET, now: self::NOW);
        // The tolerance itself is still inside it, and a clock that runs ahead is given the same margin as one that runs behind.
        Webhooks::verifySignature(self::BODY, self::sign(self::BODY, self::SECRET, self::NOW - 300), self::SECRET, now: self::NOW);
        Webhooks::verifySignature(self::BODY, self::sign(self::BODY, self::SECRET, self::NOW + 300), self::SECRET, now: self::NOW);
        $this->caught(
            VentiPaySignatureVerificationError::class,
            static fn() => Webhooks::verifySignature(self::BODY, self::sign(self::BODY, self::SECRET, self::NOW + 301), self::SECRET, now: self::NOW),
        );
        // The method that returns the event checks the age the same way.
        $this->caught(
            VentiPaySignatureVerificationError::class,
            static fn() => Webhooks::constructEvent(self::BODY, $header, self::SECRET, now: self::NOW),
            'outside the tolerance',
        );
        Webhooks::constructEvent(self::BODY, $header, self::SECRET, tolerance: 600, now: self::NOW);
        // Without a time given, the clock is the one read.
        Webhooks::verifySignature(self::BODY, Webhooks::generateTestHeader(self::BODY, self::SECRET), self::SECRET);
        $this->caught(
            VentiPaySignatureVerificationError::class,
            static fn() => Webhooks::verifySignature(self::BODY, self::sign(self::BODY), self::SECRET),
            'outside the tolerance',
        );
    }

    public function testOnlyAToleranceOf0TurnsTheAgeCheckOffANegativeOneOrOneThatIsNotANumberIsAMistake(): void
    {
        $header = self::sign(self::BODY, self::SECRET, self::NOW - 99_999);

        foreach ([-1, NAN, -0.5] as $tolerance) {
            $caught = $this->caught(
                VentiPayError::class,
                static fn() => Webhooks::verifySignature(self::BODY, $header, self::SECRET, $tolerance, self::NOW),
                'tolerance must be',
            );
            self::assertNotInstanceOf(VentiPaySignatureVerificationError::class, $caught);
        }
    }

    public function testAMissingOrMalformedHeaderAndAMissingSecretEachSayWhatIsWrong(): void
    {
        $mistakes = [
            [null, self::SECRET, 'header is missing'],
            ['', self::SECRET, 'header is missing'],
            [[], self::SECRET, 'header is missing'],
            ['v1=abc', self::SECRET, 'malformed'],
            ['t=' . self::NOW, self::SECRET, 'malformed'],
            ['t=-' . self::NOW . ',v1=abc', self::SECRET, 'malformed'],
            ['t=١٢٣,v1=' . str_repeat('0', 64), self::SECRET, 'malformed'],
            [self::sign(self::BODY), '', 'secret is required'],
        ];
        foreach ($mistakes as [$header, $secret, $message]) {
            $this->caught(
                VentiPaySignatureVerificationError::class,
                static fn() => Webhooks::verifySignature(self::BODY, $header, $secret, now: self::NOW),
                $message,
            );
        }
    }

    public function testAnyOfSeveralSignaturesInTheHeaderMayMatchAsDuringASecretRotation(): void
    {
        [$timestamp, $current] = explode(',', self::sign(self::BODY));
        $other = 'v1=' . str_repeat('a', 64);

        Webhooks::verifySignature(self::BODY, "{$timestamp},{$other},{$current}", self::SECRET, now: self::NOW);
        Webhooks::verifySignature(self::BODY, " {$timestamp} , {$other} , {$current} ", self::SECRET, now: self::NOW);
        Webhooks::verifySignature(self::BODY, 'v1=' . strtoupper(substr($current, 3)) . ",{$timestamp}", self::SECRET, now: self::NOW);
        $this->addToAssertionCount(3);

        // Several signatures and none of them the one: having many does not make a header good.
        foreach (['verifySignature', 'constructEvent'] as $helper) {
            $this->caught(
                VentiPaySignatureVerificationError::class,
                static fn() => Webhooks::{$helper}(self::BODY, "{$timestamp},{$other},v1=" . str_repeat('b', 64), self::SECRET, now: self::NOW),
            );
        }
    }

    public function testGenerateTestHeaderSignsTheWayVentiDoesAndTheClientExposesTheSameHelpers(): void
    {
        self::assertSame(self::sign(self::BODY), Webhooks::generateTestHeader(self::BODY, self::SECRET, self::NOW));

        $venti = new VentiPay('key_test');
        $header = $venti->webhooks->generateTestHeader(self::BODY, self::SECRET);
        self::assertSame('evt_1', $venti->webhooks->constructEvent(self::BODY, $header, self::SECRET)->id);
        $venti->webhooks->verifySignature(self::BODY, $header, self::SECRET);
    }

    public function testASignedBodyThatIsNotAnEventIsAnErrorNotAnEventWithNothingInIt(): void
    {
        foreach (['[]', '"evt_1"', 'not json', ''] as $body) {
            $this->caught(
                VentiPayError::class,
                static fn() => Webhooks::constructEvent($body, self::sign($body), self::SECRET, now: self::NOW),
                'is not the JSON of an event',
            );
        }
    }

    // PHP 8.1 has no way to keep an argument out of a trace: there it is the server's settings that do.
    #[RequiresPhp('>= 8.2.0')]
    public function testTheSecretIsNotInTheTraceOfAFailedVerification(): void
    {
        /** @phpstan-ignore argument.type (the mistake that makes PHP itself refuse the call, with its arguments in the trace) */
        $trace = self::traceOf(static fn() => Webhooks::generateTestHeader(self::BODY, 'whsec_live_secret_value', 'not-a-time'));
        self::assertStringContainsString('not-a-time', $trace);
        self::assertStringNotContainsString('whsec_live_secret_value', $trace);

        foreach (['constructEvent', 'verifySignature'] as $helper) {
            $trace = self::traceOf(static fn() => Webhooks::{$helper}(self::BODY, 't=1,v1=00', 'whsec_live_secret_value'));

            // The trace does hold the arguments PHP is not told to keep out.
            self::assertStringContainsString('t=1,v1=00', $trace);
            self::assertStringNotContainsString('whsec_live_secret_value', $trace);
        }
    }
}
