<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

final class EmailAccountRegistry implements EmailRegistry
{

	/** @var array<string, list<array-key>>|null Keys of the accounts by their lowercased email. */
	private ?array $index = null;

	/** @var string[] */
	private array $removed = [];

	/**
	 * @param EmailAccount[] $accounts
	 */
	public function __construct(
		private array $accounts,
	)
	{
	}

	public function isEmpty(): bool
	{
		return !$this->accounts;
	}

	/**
	 * @return string[]
	 */
	public function getEmails(): array
	{
		return array_map(fn (EmailAccount $account) => $account->email, $this->accounts);
	}

	/**
	 * @return EmailAccount[]
	 */
	public function getAccounts(): array
	{
		return $this->accounts;
	}

	public function remove(string $email): void
	{
		$index = $this->getIndex();
		$lowercasedEmail = mb_strtolower($email);

		foreach ($index[$lowercasedEmail] ?? [] as $key) {
			$this->removed[] = $this->accounts[$key]->email;

			unset($this->accounts[$key]);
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

			foreach ($this->accounts as $key => $account) {
				$index[mb_strtolower($account->email)][] = $key;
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
