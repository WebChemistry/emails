<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

interface EmailRegistry
{

	public function isEmpty(): bool;

	/**
	 * @return string[]
	 */
	public function getEmails(): array;

	/**
	 * Removes every occurrence of the email, whatever its letter case: a database may match addresses
	 * case-insensitively and return the stored spelling instead of the one in the registry.
	 */
	public function remove(string $email): void;

	/**
	 * @return string[]
	 */
	public function getRemoved(): array;

}
