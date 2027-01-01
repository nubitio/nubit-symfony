<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

/**
 * Decides whether a statement proves that a sign-in comes from the real app on a real phone.
 *
 * The bundle ships one for Android Key Attestation, run through the `takya`
 * CLI. Alias your own for another platform or another verifier.
 */
interface DeviceAttestationVerifierInterface
{
    /**
     * @param string $platform  `android` or `ios`, as the app declared it
     * @param string $statement what the phone produced for the nonce
     * @param string $nonce     the single-use value this server issued, already checked to be one of its own
     */
    public function verify(string $platform, string $statement, string $nonce): AttestationVerdict;
}
