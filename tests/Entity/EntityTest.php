<?php declare(strict_types = 1);

namespace Tests\Entity;

use Symfony\Component\Clock\MockClock;
use Tests\EmailManagerEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Plugin\LastSent\LastSentConfig;
use WebChemistry\Emails\Plugin\LastSent\LastSentPlugin;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\StringEmailRegistry;
use WebChemistry\Emails\Type\SuspensionType;
use WebChemistry\Emails\Type\UnsubscribeType;

final class EntityTest extends TestCase
{

	use EmailManagerEnvironment;

	public function testReadsSubscription(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications', 'article');

		$subscription = $this->findOnly(EmailSubscription::class);

		$this->assertSame(
			[$this->firstEmail, 'notifications', 'article', UnsubscribeType::User],
			[$subscription->email, $subscription->section, $subscription->category, $subscription->type],
		);
	}

	public function testReadsSuspension(): void
	{
		$this->manager->spamComplaint($this->firstEmail);

		$suspension = $this->findOnly(EmailSuspension::class);

		$this->assertSame([$this->firstEmail, SuspensionType::SpamComplaint], [$suspension->email, $suspension->type]);
	}

	public function testReadsBounceCounter(): void
	{
		$this->manager->softBounce($this->firstEmail);

		$counter = $this->findOnly(EmailBounceCounter::class);

		$this->assertSame([$this->firstEmail, 1], [$counter->email, $counter->counter]);
	}

	public function testReadsInactivityCounter(): void
	{
		$section = $this->sections->getSection('notifications');

		$this->inactivityPlugin->incrementCounter($this->firstEmail, $section, 2);

		$counter = $this->findOnly(EmailInactivityCounter::class);

		$this->assertSame([$this->firstEmail, $section->name, 1], [$counter->email, $counter->section, $counter->counter]);
		$this->assertSame('2026-01-01 10:00:00', $counter->inactiveSince?->format('Y-m-d H:i:s'));
		$this->assertSame([0, null], [$counter->reengagementDays, $counter->reengagementAt]);
	}

	public function testReadsLastSent(): void
	{
		$this->dispatcher->addSubscriber(new LastSentPlugin($this->connectionAccessor, new MockClock('2021-01-01 12:00:00')));
		$this->sections->add(new SectionBlueprint('news', configs: [new LastSentConfig('8 hours')]));

		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'news');

		$lastSent = $this->findOnly(EmailLastSent::class);

		$this->assertSame(
			[$this->firstEmail, 'news', '2021-01-01 12:00:00'],
			[$lastSent->email, $lastSent->section, $lastSent->sentAt->format('Y-m-d H:i:s')],
		);
	}

	public function testWritesEntities(): void
	{
		$entityManager = EntitySchema::createEntityManager($this->connection);

		$entityManager->persist(new EmailSubscription($this->firstEmail, 'notifications', 'article', UnsubscribeType::User));
		$entityManager->persist(new EmailLastSent($this->firstEmail, 'notifications'));
		$entityManager->persist(new EmailSuspension($this->secondEmail, SuspensionType::SpamComplaint));
		$entityManager->flush();

		$this->assertFalse($this->manager->canSend($this->firstEmail, 'notifications', 'article'));
		$this->assertTrue($this->manager->canSend($this->firstEmail, 'notifications', 'comment'));
		$this->assertFalse($this->manager->canSend($this->secondEmail, 'notifications'));
		$this->assertSame('notifications', $this->findOnly(EmailLastSent::class)->section);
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
