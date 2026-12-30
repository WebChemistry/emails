<?php declare(strict_types = 1);

namespace Tests\Confirmation;

use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use WebChemistry\Emails\Common\Encoder;
use WebChemistry\Emails\Common\EncodeType;
use WebChemistry\Emails\Confirmation\DecodedConfirmationValue;
use WebChemistry\Emails\Confirmation\DefaultConfirmationManager;
use WebChemistry\Emails\Link\BaseUrlSubscribeLinkGenerator;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\Section\Sections;

final class ConfirmationManagerTest extends TestCase
{

	private const LegacySecret = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
	private const LegacyCode = 'v1.e.e375dc931337eb09eea61edf725710bbcdb49e1717c6534fd706a4c927f00288ekZLYjRJMlBYVzQvS25kaDhxcEhnT2xZMWJPaGpxVjZZWmRNM3N2ZUpLTT0.RbJ2lZDd7PobWP_5YiNv3Q';
	private const LegacyCodeWithArguments = 'v1.e.23e08c9bac3d67c0e9fedfb5489298c7b96c6f0c64912e3b3024a4a1e598272bTTFRV1psbnRqMjBrMk5Tc284aTBpUGIxb2ZFekx0aHZFSkpNWGI2Z1d3dz0.RndWL0lpM2c0NEpKMCtxN3pWNjl4QT09..Y1ZOZ3ozOGx3bUlSaVRnU0R6ZlUvQT09.-WiYYvRtiv9-yHrqFYpg4Q';

	private string $secret;

	private DefaultConfirmationManager $manager;

	protected function setUp(): void
	{
		$this->secret = openssl_random_pseudo_bytes(32);
		$this->manager = new DefaultConfirmationManager(new Encoder($this->secret));
	}

	public function testConfirmationCode(): void
	{
		$this->assertSame($this->firstEmail, $this->manager->verify($this->manager->getConfirmationCode($this->firstEmail)));
	}

	public function testInvalidConfirmationCode(): void
	{
		$this->assertNull($this->manager->verify(substr($this->manager->getConfirmationCode($this->firstEmail), 0, -1)));
	}

	public function testDecodeWithoutArguments(): void
	{
		$decoded = $this->manager->decode($this->manager->getConfirmationCode($this->firstEmail));

		$this->assertEquals(new DecodedConfirmationValue($this->firstEmail), $decoded);
	}

	public function testDecodeCarriesArguments(): void
	{
		$code = $this->manager->getConfirmationCode($this->firstEmail, '/creators/@jane?tab=posts', null, 'sign-up');

		$this->assertEquals(
			new DecodedConfirmationValue($this->firstEmail, ['/creators/@jane?tab=posts', null, 'sign-up']),
			$this->manager->decode($code),
		);
	}

	public function testVerifyIgnoresArguments(): void
	{
		$this->assertSame(
			$this->firstEmail,
			$this->manager->verify($this->manager->getConfirmationCode($this->firstEmail, '/creators/@jane')),
		);
	}

	public function testArgumentsAreNotReadableFromTheCode(): void
	{
		$returnPath = '/creators/@jane';
		$code = $this->manager->getConfirmationCode($this->firstEmail, $returnPath);

		$this->assertStringNotContainsString($returnPath, $code);
		$this->assertStringNotContainsString(rtrim(strtr(base64_encode($returnPath), '+/', '-_'), '='), $code);
	}

	public function testTrailingNullArgumentsKeepTheArgumentlessFormat(): void
	{
		$plain = $this->manager->getConfirmationCode($this->firstEmail);
		$withNulls = $this->manager->getConfirmationCode($this->firstEmail, null, null);

		$this->assertSame(substr_count($plain, '.'), substr_count($withNulls, '.'));
		$this->assertEquals(new DecodedConfirmationValue($this->firstEmail), $this->manager->decode($withNulls));
	}

	/**
	 * @param list<string|null> $arguments
	 */
	#[TestWith([self::LegacyCode, []])]
	#[TestWith([self::LegacyCodeWithArguments, ['/creators/@jane', null, 'sign-up']])]
	public function testDecodesCodeIssuedBeforeV2(string $legacyCode, array $arguments): void
	{
		// Codes taken from the previous version; links like these may still sit in an inbox.
		$manager = new DefaultConfirmationManager(new Encoder(self::LegacySecret));

		$this->assertEquals(new DecodedConfirmationValue($this->firstEmail, $arguments), $manager->decode($legacyCode));
		$this->assertSame($this->firstEmail, $manager->verify($legacyCode));
	}

	#[TestWith([EncodeType::Salt])]
	#[TestWith([EncodeType::Encrypted])]
	public function testUnsubscribeLinkIsNotAConfirmationCode(EncodeType $type): void
	{
		$sections = new Sections();
		$sections->add(new SectionBlueprint('newsletter'));
		$encoder = new Encoder($this->secret, $type);
		$link = (new BaseUrlSubscribeLinkGenerator('https://example.com', $sections, $encoder))->unsubscribe($this->firstEmail, 'newsletter');

		$this->assertIsString($link);
		$this->assertNull((new DefaultConfirmationManager($encoder))->verify(substr($link, strlen('https://example.com?u='))));
	}

	public function testCodeForgedFromALegacyUnsubscribeLinkIsRejected(): void
	{
		// The link was issued for victim@example.com.evil.test, whose owner cut the address out of it. The
		// signature of v1 still matches, so the type of the token is what gives it away.
		$salt = 'evil.test.newsletter.0123456789';
		$encodeSegment = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
		$signature = hash_hmac('sha256', sprintf('s.victim@example.com.%s', $salt), $this->secret);
		$forged = sprintf('v1.s.%s%s.%s', $signature, $encodeSegment('victim@example.com'), $encodeSegment($salt));

		$this->assertSame(['victim@example.com'], (new Encoder($this->secret))->decode($forged));
		$this->assertNull($this->manager->verify($forged));
	}

	public function testTamperedArgumentIsRejected(): void
	{
		$code = $this->manager->getConfirmationCode($this->firstEmail, '/creators/@jane');
		$parts = explode('.', $code);

		// Segments: version, type, hash + email, the argument, iv.
		$argument = $parts[3];
		$parts[3] = ($argument[0] === 'A' ? 'B' : 'A') . substr($argument, 1);

		$this->assertNull($this->manager->decode(implode('.', $parts)));
		$this->assertNull($this->manager->verify(implode('.', $parts)));
	}

	public function testDroppedArgumentIsRejected(): void
	{
		$code = $this->manager->getConfirmationCode($this->firstEmail, '/creators/@jane');
		$parts = explode('.', $code);
		unset($parts[3]);

		$this->assertNull($this->manager->decode(implode('.', $parts)));
	}

	public function testCodeFromAnotherSecretIsRejected(): void
	{
		$other = new DefaultConfirmationManager(new Encoder(openssl_random_pseudo_bytes(32)));

		$this->assertNull($other->decode($this->manager->getConfirmationCode($this->firstEmail, '/creators/@jane')));
		$this->assertNull($other->verify($this->manager->getConfirmationCode($this->firstEmail)));
	}

	public function testMalformedCodeIsRejected(): void
	{
		$this->assertNull($this->manager->decode(''));
		$this->assertNull($this->manager->decode('v1.encrypted'));
		$this->assertNull($this->manager->decode('not a code at all'));
	}

}
