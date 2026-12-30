<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

readonly class EmailAccount
{

	/** How many bytes of text fit into one encoded word, which must not exceed 75 characters. */
	private const int EncodedWordBytes = 45;

	public function __construct(
		public string $email,
		public ?string $name = null,
	)
	{
	}

	/**
	 * The address in the "Name <email>" form, with the name quoted when it contains a character that has
	 * a meaning in an address, such as a comma.
	 */
	public function toString(): string
	{
		$name = $this->getSingleLineName();

		if ($name === '') {
			return $this->email;
		}

		return sprintf('%s <%s>', $this->quote($name), $this->email);
	}

	/**
	 * The same form for places that take only ASCII; a name with other characters is written as MIME encoded words.
	 */
	public function toAsciiString(): string
	{
		$name = $this->getSingleLineName();

		if ($name === '' || preg_match('/[^\x20-\x7E]/', $name) !== 1) {
			return $this->toString();
		}

		$words = [];

		for ($offset = 0; $offset < strlen($name); $offset += strlen($chunk)) {
			$chunk = mb_strcut($name, $offset, self::EncodedWordBytes, 'UTF-8');

			if ($chunk === '') {
				break;
			}

			$words[] = sprintf('=?UTF-8?B?%s?=', base64_encode($chunk));
		}

		return sprintf('%s <%s>', implode(' ', $words), $this->email);
	}

	/**
	 * A line break would start a header of its own.
	 */
	private function getSingleLineName(): string
	{
		return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $this->name ?? ''));
	}

	private function quote(string $name): string
	{
		if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name) !== 1) {
			return $name;
		}

		return sprintf('"%s"', addcslashes($name, '"\\'));
	}

}
