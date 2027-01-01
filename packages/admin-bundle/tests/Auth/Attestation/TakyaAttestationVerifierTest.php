<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth\Attestation;

use Nubit\AdminBundle\Auth\Attestation\TakyaAttestationVerifier;
use PHPUnit\Framework\TestCase;

/**
 * The verifier against a stand-in for the `takya` binary: a script that writes down how it was called and answers
 * what the test tells it to. What the real CLI concludes about a real chain is its own suite's business; what can
 * go wrong here is the call, and what is made of the answer.
 */
final class TakyaAttestationVerifierTest extends TestCase
{
    private const string CHAIN = "-----BEGIN CERTIFICATE-----\nMIIBleaf\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nMIIBroot\n-----END CERTIFICATE-----\n";
    private const string NONCE = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nubit-takya-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testATrustedChainIsTrustedAndTheAppIsNamedToTheVerifier(): void
    {
        $verifier = $this->verifier('{"valid": true, "findings": []}', 0, revocationList: '/etc/takya/status.json');

        $verdict = $verifier->verify('android', self::CHAIN, self::NONCE);

        self::assertTrue($verdict->trusted);
        $arguments = $this->arguments();
        self::assertSame('verify-attestation', $arguments[0]);
        self::assertSame(self::NONCE, $arguments[array_search('--challenge', $arguments, true) + 1]);
        self::assertContains('--challenge-hex', $arguments);
        self::assertContains('--json', $arguments);
        self::assertSame('tee', $arguments[array_search('--min-security-level', $arguments, true) + 1]);
        self::assertSame('com.example.app', $arguments[array_search('--expected-package', $arguments, true) + 1]);
        self::assertSame('ab12', $arguments[array_search('--expected-cert-sha256', $arguments, true) + 1]);
        self::assertSame('/etc/takya/status.json', $arguments[array_search('--revocation-list', $arguments, true) + 1]);
        self::assertNotContains('--allow-unlocked', $arguments);
        self::assertNotContains('--allow-any-app', $arguments);
        self::assertNotContains('--report-only', $arguments);

        // The chain reached it as a file, and the file is gone.
        self::assertSame(self::CHAIN, file_get_contents($this->directory . '/chain'));
        self::assertFileDoesNotExist($arguments[array_search('--chain', $arguments, true) + 1]);
    }

    public function testWhatTheVerifierFindsIsWhyItIsRefused(): void
    {
        $verifier = $this->verifier('{"valid": false, "findings": ["challenge mismatch", "bootloader unlocked"]}', 1);

        $verdict = $verifier->verify('android', self::CHAIN, self::NONCE);

        self::assertFalse($verdict->trusted);
        self::assertSame(['challenge mismatch', 'bootloader unlocked'], $verdict->findings);
    }

    public function testAnExitCodeAndAReportThatDisagreeAreARefusal(): void
    {
        self::assertFalse($this->verifier('{"valid": true}', 1)->verify('android', self::CHAIN, self::NONCE)->trusted);
        self::assertFalse($this->verifier('{"valid": false}', 0)->verify('android', self::CHAIN, self::NONCE)->trusted);
        self::assertFalse($this->verifier('OK', 0)->verify('android', self::CHAIN, self::NONCE)->trusted);
        self::assertFalse($this->verifier('', 0)->verify('android', self::CHAIN, self::NONCE)->trusted);
    }

    public function testAVerifierThatCannotRunRefuses(): void
    {
        $missing = new TakyaAttestationVerifier(['com.example.app'], ['ab12'], $this->directory . '/no-such-binary');

        $verdict = $missing->verify('android', self::CHAIN, self::NONCE);

        self::assertFalse($verdict->trusted);
    }

    public function testWhatIsNotAChainNeverReachesTheVerifier(): void
    {
        $verifier = $this->verifier('{"valid": true}', 0);

        foreach ([
            'not a chain',
            "--allow-any-app\n" . self::CHAIN,
            self::CHAIN . 'trailing text',
            str_repeat(self::CHAIN, 11),
            "-----BEGIN PRIVATE KEY-----\nMIIB\n-----END PRIVATE KEY-----\n",
        ] as $statement) {
            self::assertFalse($verifier->verify('android', $statement, self::NONCE)->trusted);
        }
        self::assertFalse($verifier->verify('ios', self::CHAIN, self::NONCE)->trusted);

        self::assertFileDoesNotExist($this->directory . '/arguments');
    }

    private function verifier(string $output, int $exitCode, ?string $revocationList = null): TakyaAttestationVerifier
    {
        $binary = $this->directory . '/takya';
        file_put_contents($binary, sprintf(<<<'SH'
            #!/bin/sh
            printf '%%s\n' "$@" > %1$s/arguments
            while [ $# -gt 0 ]; do
              if [ "$1" = "--chain" ]; then cat "$2" > %1$s/chain; fi
              shift
            done
            cat <<'REPORT'
            %2$s
            REPORT
            exit %3$d
            SH, escapeshellarg($this->directory), $output, $exitCode));
        chmod($binary, 0o755);

        return new TakyaAttestationVerifier(['com.example.app'], ['ab12'], $binary, 'tee', $revocationList);
    }

    /** @return list<string> */
    private function arguments(): array
    {
        return explode("\n", trim((string) file_get_contents($this->directory . '/arguments')));
    }
}
