<?php declare(strict_types = 1);

namespace Tests;

use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\EmailAccountRegistry;

final class EmailAccountRegistryTest extends TestCase
{

	public function testRemove(): void
	{
		$registry = new EmailAccountRegistry([$this->firstEmailAccount, $this->secondEmailAccount]);

		$registry->remove($this->firstEmail);

		$this->assertSame([$this->secondEmailAccount], array_values($registry->getAccounts()));
		$this->assertSame([$this->firstEmail], $registry->getRemoved());
	}

	public function testRemovesEveryAccountOfTheEmailWhateverTheLetterCase(): void
	{
		$registry = new EmailAccountRegistry([
			new EmailAccount('Jan@Example.com', 'Jan'),
			$this->secondEmailAccount,
			new EmailAccount('jan@example.com'),
		]);

		$registry->remove('jan@example.com');

		$this->assertSame([$this->secondEmailAccount], array_values($registry->getAccounts()));
		$this->assertSame(['Jan@Example.com', 'jan@example.com'], $registry->getRemoved());
	}

	public function testRemoveUnknownEmailIsNoop(): void
	{
		$registry = new EmailAccountRegistry([$this->firstEmailAccount]);

		$registry->remove($this->secondEmail);

		$this->assertFalse($registry->isEmpty());
		$this->assertSame([], $registry->getRemoved());
	}

}
