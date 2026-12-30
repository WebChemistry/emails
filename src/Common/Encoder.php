<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Common;

use LogicException;
use SensitiveParameter;

/**
 * Turns values into a signed token and back. The signature covers the type, the purpose and the encoded
 * segments exactly as they travel, so a token cannot be cut into different values or used for another purpose.
 */
final class Encoder
{

	private const Version = 'v2';
	/** Signed the plain values joined by dots, which any value containing a dot makes ambiguous. */
	private const LegacyVersion = 'v1';
	private const RequiredParts = 3;
	private const SignatureLength = 64;
	private const Cipher = 'aes-256-cbc';

	/**
	 * @param string $purpose What the tokens are for; a token issued for one purpose does not decode for another.
	 */
	public function __construct(
		#[SensitiveParameter]
		private string $secret,
		private EncodeType $type = EncodeType::Salt,
		private string $purpose = '',
	)
	{
		// The purpose is joined with the segments by dots when signing, so it must not contain one.
		if (preg_match('/^[a-z0-9_-]*$/D', $purpose) !== 1) {
			throw new LogicException('Purpose may contain only lowercase letters, digits, dashes and underscores.');
		}
	}

	public static function fromBase64(#[SensitiveParameter] string $secret, EncodeType $type = EncodeType::Salt): self
	{
		$decoded = base64_decode($secret, true);

		if ($decoded === false) {
			throw new LogicException('Invalid secret.');
		}

		return new self($decoded, $type);
	}

	public function withType(EncodeType $type): self
	{
		return new self($this->secret, $type, $this->purpose);
	}

	public function withPurpose(string $purpose): self
	{
		return new self($this->secret, $this->type, $purpose);
	}

	/**
	 * @return non-empty-string
	 */
	public function encode(string $value, ?string ...$arguments): string
	{
		// Trailing nulls carry nothing, so they go before the salt or iv joins the arguments - after it they
		// would never be the last element and every omitted optional argument would add an empty segment.
		while (count($arguments) > 0 && end($arguments) === null) {
			array_pop($arguments);
		}

		$iv = $this->type === EncodeType::Encrypted ? openssl_random_pseudo_bytes($this->getIvLength()) : '';
		$segments = [];

		foreach ([$value, ...array_values($arguments)] as $argument) {
			$segments[] = $this->encodeValue($argument, $iv);
		}

		if ($this->type === EncodeType::Salt) {
			$segments[] = $this->encodeValue(bin2hex(random_bytes(10)), '');
		} else if ($this->type === EncodeType::Encrypted) {
			$segments[] = $this->encodeValue($iv, '');
		}

		return sprintf('%s.%s.%s%s', self::Version, $this->type->value, $this->sign($segments), implode('.', $segments));
	}

	/**
	 * The values the token was issued with, or null when it is malformed, tampered with, signed with a different
	 * secret or issued for a different type or purpose.
	 *
	 * @param bool $acceptLegacy Whether to accept tokens issued before v2. Those carry no purpose and their
	 * signature does not fix where one value ends and the next one starts, so refuse them wherever a forged
	 * token would do harm.
	 * @return non-empty-list<string|null>|null
	 */
	public function decode(string $hash, bool $acceptLegacy = true): ?array
	{
		$parts = explode('.', $hash);

		if (count($parts) < self::RequiredParts) {
			return null;
		}

		$isLegacy = $parts[0] === self::LegacyVersion;

		if ($parts[0] !== self::Version && !($isLegacy && $acceptLegacy)) {
			return null;
		}

		// The type comes from the encoder, never from the token: otherwise a plain unsubscribe token would pass
		// where only an encrypted confirmation code may.
		if ($parts[1] !== $this->type->value) {
			return null;
		}

		$signature = substr($parts[2], 0, self::SignatureLength);
		$segments = [substr($parts[2], self::SignatureLength), ...array_slice($parts, self::RequiredParts)];

		if (!$isLegacy && !hash_equals($this->sign($segments), $signature)) {
			return null;
		}

		$values = $this->decodeSegments($segments);

		if ($values === null) {
			return null;
		}

		if ($isLegacy && !hash_equals($this->signLegacy($values), $signature)) {
			return null;
		}

		// The salt or the iv.
		if ($this->type !== EncodeType::Basic) {
			array_pop($values);
		}

		return $values === [] ? null : $values;
	}

	/**
	 * @param non-empty-list<string> $segments
	 * @return non-empty-list<string|null>|null
	 */
	private function decodeSegments(array $segments): ?array
	{
		$iv = '';

		if ($this->type === EncodeType::Encrypted) {
			if (count($segments) < 2) {
				return null;
			}

			$iv = $this->decodeValue(array_pop($segments), '');

			// A corrupted iv segment is bad input like any other; openssl would only warn and truncate it.
			if ($iv === null || strlen($iv) !== $this->getIvLength()) {
				return null;
			}
		}

		$values = [];

		foreach ($segments as $segment) {
			$values[] = $this->decodeValue($segment, $iv);
		}

		if (($values[0] ?? null) === null) {
			return null;
		}

		if ($iv !== '') {
			$values[] = $iv;
		}

		return $values;
	}

	private function encodeValue(?string $val, string $iv): string
	{
		if ($val === null) {
			return '';
		}

		if ($iv !== '') {
			$val = openssl_encrypt($val, self::Cipher, $this->secret, 0, $iv);

			if ($val === false) {
				throw new LogicException('Encryption failed.');
			}
		}

		return rtrim(strtr(base64_encode($val), '+/', '-_'), '=');
	}

	private function decodeValue(string $val, string $iv): ?string
	{
		if ($val === '') {
			return null;
		}

		$decoded = base64_decode(strtr($val, '-_', '+/'), true);

		if ($decoded === false) {
			return null;
		}

		if ($iv !== '') {
			$decoded = openssl_decrypt($decoded, self::Cipher, $this->secret, 0, $iv);

			// A tampered segment or a token from another secret does not decrypt (the padding no longer
			// checks out); that is bad input to reject, like a failed signature, not a fault in the encoder.
			if ($decoded === false) {
				return null;
			}
		}

		return $decoded;
	}

	/**
	 * @param list<string> $segments Encoded segments; base64url has no dot, so the joined text has one reading.
	 */
	private function sign(array $segments): string
	{
		return hash_hmac('sha256', implode('.', [self::Version, $this->type->value, $this->purpose, ...$segments]), $this->secret);
	}

	/**
	 * @param list<string|null> $values
	 */
	private function signLegacy(array $values): string
	{
		return hash_hmac('sha256', implode('.', [$this->type->value, ...$values]), $this->secret);
	}

	private function getIvLength(): int
	{
		/** @var int|false $length */
		$length = openssl_cipher_iv_length(self::Cipher);

		if ($length === false) {
			throw new LogicException('Invalid cipher.');
		}

		return $length;
	}

}
