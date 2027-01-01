<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\Fixture\Attestation;

use Nubit\AdminBundle\Auth\Attestation\AttestationVerdict;
use Nubit\AdminBundle\Auth\Attestation\DeviceAttestationVerifierInterface;

/** Stands in for the verifier: a statement is genuine when it is the word `genuine`. */
final class ScriptedAttestationVerifier implements DeviceAttestationVerifierInterface
{
    #[\Override]
    public function verify(string $platform, string $statement, string $nonce): AttestationVerdict
    {
        return 'genuine' === $statement ? AttestationVerdict::trusted() : AttestationVerdict::refused('not genuine');
    }
}
