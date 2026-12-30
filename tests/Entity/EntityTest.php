<?php declare(strict_types = 1);

namespace Tests\Entity;

use Tests\EmailManagerEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Type\SuspensionType;
use WebChemistry\Emails\Type\UnsubscribeType;

final class EntityTest extends TestCase
{

	use EmailManagerEnvironment;

	public function testReadsSubscription(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications', 'article');

		$subscription = $this->findOnly(EmailSubscription::class);

		$this->assertSame($this->firstEmail, $subscription->getEmail());
		$this->assertSame(UnsubscribeType::User, $subscription->getType());
	}

	public function testReadsSuspension(): void
	{
		$this->manager->spamComplaint($this->firstEmail);

		$suspension = $this->findOnly(EmailSuspension::class);

		$this->assertSame($this->firstEmail, $suspension->getEmail());
		$this->assertSame(SuspensionType::SpamComplaint, $suspension->getType());
	}

	public function testReadsBounceCounter(): void
	{
		$this->manager->softBounce($this->firstEmail);

		$this->assertSame(1, $this->findOnly(EmailBounceCounter::class)->getCounter());
	}

	public function testReadsInactivityCounter(): void
	{
		$section = $this->sections->getSection('notifications');

		$this->inactivityPlugin->incrementCounter($this->firstEmail, $section, 2);

		$counter = $this->findOnly(EmailInactivityCounter::class);

		$this->assertSame([$section->name, 1], [$counter->getSection(), $counter->getCounter()]);
	}

	/**
	 * @template T of object
	 * @param class-string<T> $className
	 * @return T
	 */
	private function findOnly(string $className): object
	{
		$entities = EntitySchema::createEntityManager($this->connection)->getRepository($className)->findAll();

		$this->assertCount(1, $entities);

		return $entities[0];
	}

}
