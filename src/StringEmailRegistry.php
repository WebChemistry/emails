<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

final class StringEmailRegistry implements EmailRegistry
{

	/** @var array<string, list<array-key>>|null Keys of the emails by their lowercased form. */
	private ?array $index = null;

	/** @var string[] */
	private array $removed = [];

	/**
	 * @param string[] $emails
	 */
	public function __construct(
		private array $emails,
	)
	{
	}

	public function isEmpty(): bool
	{
		return !$this->emails;
	}

	/**
	 * @return string[]
	 */
	public function getEmails(): array
	{
		return $this->emails;
	}

	public function remove(string $email): void
	{
		$index = $this->getIndex();
		$lowercasedEmail = mb_strtolower($email);

		foreach ($index[$lowercasedEmail] ?? [] as $key) {
			$this->removed[] = $this->emails[$key];

			unset($this->emails[$key]);
		}

		unset($this->index[$lowercasedEmail]);
	}

	/**
	 * @return array<string, list<array-key>>
	 */
	private function getIndex(): array
	{
		if ($this->index === null) {
			$index = [];

			foreach ($this->emails as $key => $email) {
				$index[mb_strtolower($email)][] = $key;
			}

			$this->index = $index;
		}

		return $this->index;
	}

	/**
	 * @return string[]
	 */
	public function getRemoved(): array
	{
		return $this->removed;
	}

}
