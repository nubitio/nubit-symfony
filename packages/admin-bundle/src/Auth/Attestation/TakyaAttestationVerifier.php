<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Verifies an Android Key Attestation certificate chain with `takya verify-attestation`.
 *
 * The CLI checks the chain up to Google's hardware roots, that the challenge
 * in it is the nonce, that the key lives where `minSecurityLevel` says, the
 * boot state, and — what ties the phone to *this* app — that the package and
 * its signing certificate are the expected ones. This class only hands it the
 * statement and reads the verdict: the binary has to be installed on the server.
 *
 * A verifier that cannot run refuses. "Could not check" is not "checked".
 */
final readonly class TakyaAttestationVerifier implements DeviceAttestationVerifierInterface
{
    private const string CHAIN = '/\A(?:\s*-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----\s*){1,10}\z/';
    private const int MAX_STATEMENT_BYTES = 65_536;

    /**
     * @param non-empty-list<string> $packages          the app's package names
     * @param non-empty-list<string> $certificateSha256 SHA-256 of the certificates the app is signed with, in hex
     */
    public function __construct(
        private array $packages,
        private array $certificateSha256,
        private string $binary = 'takya',
        private string $minSecurityLevel = 'tee',
        private ?string $revocationList = null,
        private bool $allowUnlocked = false,
        private float $timeoutSeconds = 10.0,
    ) {}

    #[\Override]
    public function verify(string $platform, string $statement, string $nonce): AttestationVerdict
    {
        if ('android' !== $platform) {
            return AttestationVerdict::refused(sprintf('no verifier for platform "%s"', $platform));
        }
        if (\strlen($statement) > self::MAX_STATEMENT_BYTES || 1 !== preg_match(self::CHAIN, $statement)) {
            return AttestationVerdict::refused('the statement is not a PEM certificate chain');
        }

        $chain = tempnam(sys_get_temp_dir(), 'nubit-attestation-');
        if (false === $chain) {
            return AttestationVerdict::refused('the verifier could not run');
        }

        try {
            file_put_contents($chain, $statement);

            $command = [
                $this->binary,
                'verify-attestation',
                '--chain',
                $chain,
                '--challenge',
                $nonce,
                '--challenge-hex',
                '--min-security-level',
                $this->minSecurityLevel,
                '--json',
            ];
            foreach ($this->packages as $package) {
                array_push($command, '--expected-package', $package);
            }
            foreach ($this->certificateSha256 as $digest) {
                array_push($command, '--expected-cert-sha256', $digest);
            }
            if (null !== $this->revocationList) {
                array_push($command, '--revocation-list', $this->revocationList);
            }
            if ($this->allowUnlocked) {
                $command[] = '--allow-unlocked';
            }

            $process = new Process($command, timeout: $this->timeoutSeconds);
            try {
                $exitCode = $process->run();
            } catch (ExceptionInterface) {
                return AttestationVerdict::refused('the verifier could not run');
            }

            $report = json_decode($process->getOutput(), true);
            $findings = [];
            if (\is_array($report) && \is_array($report['findings'] ?? null)) {
                $findings = array_values(array_filter($report['findings'], is_string(...)));
            }

            // Both have to agree: an exit code alone would trust a binary that is not takya, and a report alone
            // would trust one that printed it and then failed.
            if (0 === $exitCode && \is_array($report) && true === ($report['valid'] ?? null)) {
                return AttestationVerdict::trusted();
            }

            return new AttestationVerdict(false, [] === $findings ? ['the verifier refused the statement'] : $findings);
        } finally {
            if (is_file($chain)) {
                unlink($chain);
            }
        }
    }
}
