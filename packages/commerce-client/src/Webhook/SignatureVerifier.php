<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

/**
 * The ERP's webhook signature (its WebhookSigner): `Nb-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>">` with
 * the endpoint's secret. A timestamp more than five minutes away from now is refused, so a captured call cannot be
 * replayed later.
 */
final class SignatureVerifier
{
    public const string HEADER = 'Nb-Signature';
    public const int TOLERANCE = 300;

    /** Why the call is refused, or null when the signature is good. */
    public static function refusal(
        #[\SensitiveParameter]
        string $secret,
        string $body,
        string $header,
        int $now,
    ): ?string {
        if ('' === $secret) {
            return 'the webhook secret is not set';
        }
        $parts = self::parse($header);
        $timestamp = $parts['t'] ?? '';
        if (!ctype_digit($timestamp)) {
            return 'missing timestamp';
        }
        if (abs($now - (int) $timestamp) > self::TOLERANCE) {
            return 'timestamp outside the tolerance (clock skew or replay)';
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return hash_equals($expected, $parts['v1'] ?? '') ? null : 'signature mismatch (different webhook secret?)';
    }

    /** The header a valid call carries; for tests and for products that relay an event. */
    public static function sign(#[\SensitiveParameter] string $secret, string $body, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** @return array<string, string> */
    private static function parse(string $header): array
    {
        $parts = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (2 === \count($pair)) {
                $parts[$pair[0]] = $pair[1];
            }
        }

        return $parts;
    }
}
