<?php

/**
 * Unit tests for the redactors' failure mode: a regex that errors never lets the text through.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Redaction
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/run-audit-log/tasks.md#1-redaction
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Redaction;

use OCA\Hermiq\Service\Redaction\AssignmentRedactor;
use OCA\Hermiq\Service\Redaction\CredentialRedactor;
use OCA\Hermiq\Service\Redaction\PhoneRedactor;
use OCA\Hermiq\Service\Redaction\TokenMasker;
use OCA\Hermiq\Service\Redaction\VendorKeyRedactor;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * When the regex engine gives up, the redactors answer a marker, not the raw text and not null.
 *
 * @covers \OCA\Hermiq\Service\Redaction\PhoneRedactor
 * @covers \OCA\Hermiq\Service\Redaction\CredentialRedactor
 * @covers \OCA\Hermiq\Service\Redaction\VendorKeyRedactor
 * @covers \OCA\Hermiq\Service\Redaction\AssignmentRedactor
 *
 * Each test runs in its own process: PHP caches a compiled pattern, so a
 * pattern another test already compiled with the JIT ignores the
 * backtrack limit set here, and the redactor would never fail.
 *
 * @spec openspec/changes/run-audit-log/tasks.md#1-redaction
 */
#[RunTestsInSeparateProcesses]
class RedactorFailClosedTest extends TestCase {

	private const MARKER = '[REDACTED: the text could not be scanned]';

	/**
	 * The PCRE settings before the test, so one test cannot leak a tiny limit into the next.
	 *
	 * @var array<string, string|false>
	 */
	private array $saved = [];

	/**
	 * Make the regex engine fail on any non-trivial match.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->saved = ['pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'), 'pcre.jit' => ini_get('pcre.jit')];
		ini_set('pcre.jit', '0');
		ini_set('pcre.backtrack_limit', '2');
	}//end setUp()

	/**
	 * Put the PCRE settings back.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->saved as $name => $value) {
			ini_set($name, (string)$value);
		}
	}//end tearDown()

	/**
	 * A phone redaction that errors answers the marker.
	 *
	 * @return void
	 */
	public function testAPhoneRegexFailureAnswersTheMarker(): void {
		$text = 'call +31612345678 or +31687654321 about the invoice';
		$this->assertSame(expected: self::MARKER, actual: (new PhoneRedactor())->redact(text: $text));
	}//end testAPhoneRegexFailureAnswersTheMarker()

	/**
	 * A vendor key redaction that errors never answers the raw key.
	 *
	 * @return void
	 */
	public function testAVendorKeyRegexFailureHidesTheKey(): void {
		$text = 'key sk-' . 'ABCDEF1234567890abcdef and AKIA' . 'ABCDEFGHIJKLMNOP end';
		$out  = (new VendorKeyRedactor(masker: new TokenMasker()))->redact(text: $text, fileRead: false);
		$this->assertSame(expected: self::MARKER, actual: $out);
	}//end testAVendorKeyRegexFailureHidesTheKey()

	/**
	 * An assignment redaction that errors never answers the raw value.
	 *
	 * @return void
	 */
	public function testAnAssignmentRegexFailureHidesTheValue(): void {
		$text = 'OPENAI_API_KEY=' . 'sk1234567890abcdefgh' . "\nGITHUB_TOKEN=" . 'abcdefghijklmnopqrstuv';
		$out  = (new AssignmentRedactor(masker: new TokenMasker()))->redact(text: $text);
		$this->assertStringNotContainsString(needle: 'sk1234567890abcdefgh', haystack: $out);
	}//end testAnAssignmentRegexFailureHidesTheValue()

	/**
	 * A private key redaction that errors answers the marker.
	 *
	 * @return void
	 */
	public function testAPrivateKeyRegexFailureAnswersTheMarker(): void {
		$key  = "-----BEGIN RSA PRIVATE KEY-----\n" . str_repeat('MIIEowIBAAKCAQEA', 20) . "\n-----END RSA PRIVATE KEY-----";
		$out  = (new CredentialRedactor(masker: new TokenMasker()))->redact(text: $key, codeFile: false);
		$this->assertStringNotContainsString(needle: 'MIIEowIBAAKCAQEA', haystack: $out);
	}//end testAPrivateKeyRegexFailureAnswersTheMarker()
}//end class
