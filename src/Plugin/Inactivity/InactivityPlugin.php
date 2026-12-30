<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use WebChemistry\Emails\Connection\ConnectionAccessor;
use WebChemistry\Emails\Event\AfterEmailSentEvent;
use WebChemistry\Emails\Event\EmailForgottenEvent;
use WebChemistry\Emails\Event\EmailMovedEvent;
use WebChemistry\Emails\Event\EmailOpenedEvent;
use WebChemistry\Emails\Event\EmailResetEvent;
use WebChemistry\Emails\Event\EmailResubscribedEvent;
use WebChemistry\Emails\Event\EmailSuspendedEvent;
use WebChemistry\Emails\Event\EmailUnsubscribedEvent;
use WebChemistry\Emails\Model\ManipulationModel;
use WebChemistry\Emails\Section\Section;

final class InactivityPlugin implements EventSubscriberInterface
{

	use ManipulationModel;

	public function __construct(
		private ConnectionAccessor $connectionAccessor,
		private ?ClockInterface $clock = null,
	)
	{
	}

	public static function getSubscribedEvents(): array
	{
		return [
			AfterEmailSentEvent::class => 'afterEmailSent',
			EmailOpenedEvent::class => 'emailOpened',
			EmailResubscribedEvent::class => 'emailResubscribed',
			EmailUnsubscribedEvent::class => 'emailUnsubscribed',
			EmailSuspendedEvent::class => 'emailSuspended',
			EmailResetEvent::class => 'emailReset',
			EmailForgottenEvent::class => 'emailForgotten',
			EmailMovedEvent::class => 'emailMoved',
		];
	}

	public function afterEmailSent(AfterEmailSentEvent $event): void
	{
		$config = $event->category->section->configCollection->getOrNull(InactivityConfig::class);

		if ($config === null) {
			return;
		}

		$unsubscribed = $this->incrementCounter($event->registry->getEmails(), $event->category->section, $config->limit);

		$event->emailManager->inactive($unsubscribed, $event->category->section->name);
	}

	public function emailOpened(EmailOpenedEvent $event): void
	{
		$this->resetCounter($event->emails, $event->section);
	}

	public function emailResubscribed(EmailResubscribedEvent $event): void
	{
		$this->resetCounter($event->email, $event->section);
	}

	/**
	 * Whoever changes their subscription reads the messages, even when they leave only one category.
	 */
	public function emailUnsubscribed(EmailUnsubscribedEvent $event): void
	{
		$this->resetCounter($event->emails, $event->category->section);
	}

	public function emailSuspended(EmailSuspendedEvent $event): void
	{
		$this->resetAllCounterSections($event->emails);
	}

	public function emailReset(EmailResetEvent $event): void
	{
		$this->resetAllCounterSections($event->emails);
	}

	public function emailForgotten(EmailForgottenEvent $event): void
	{
		$this->resetAllCounterSections($event->emails);
	}

	public function emailMoved(EmailMovedEvent $event): void
	{
		$this->moveEmail('email_inactivity_counters', ['section', 'counter', 'inactive_since', 'reengagement_days', 'reengagement_at'], $event->from, $event->to);
	}

	/**
	 * @param string|string[] $emails
	 * @return string[]
	 */
	public function incrementCounter(string|array $emails, Section $section, int $limit): array
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		if (!$emails) {
			return [];
		}

		$now = $this->now()->format('Y-m-d H:i:s');

		$this->insert(
			'email_inactivity_counters',
			array_map(fn (string $email) => [
				'email' => $email,
				'section' => $section->name,
				'counter' => 1,
				'inactive_since' => $now,
			], $emails),
			['email', 'section'],
			// Counters from before the column existed start with the next message.
			fn (string $platform) => sprintf(
				'counter = counter + 1, inactive_since = COALESCE(inactive_since, %s)',
				$platform === 'mysql' ? 'VALUES(inactive_since)' : 'excluded.inactive_since',
			),
		);

		$this->resetCounter($inactiveEmails = $this->getInactiveEmails($section, $limit), $section);

		return $inactiveEmails;
	}

	public function getCount(string $email, Section $section): int
	{
		return (int) $this->connectionAccessor->get()->fetchOne(
			'SELECT counter FROM email_inactivity_counters WHERE email = ? AND section = ?',
			[$email, $section->name],
		);
	}

	/**
	 * @param string|string[] $emails
	 */
	public function resetAllCounterSections(string|array $emails): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		if (!$emails) {
			return;
		}

		$this->connectionAccessor->get()->createQueryBuilder()
			->delete('email_inactivity_counters')
			->where('email IN(?)')
			->setParameter(0, $emails, ArrayParameterType::STRING)
			->executeStatement();
	}

	/**
	 * @param string|string[] $emails
	 */
	public function resetCounter(string|array $emails, Section $section): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		if (!$emails) {
			return;
		}

		$this->connectionAccessor->get()->createQueryBuilder()
			->delete('email_inactivity_counters')
			->where('email IN(?)')
			->andWhere('section = ?')
			->setParameter(0, $emails, ArrayParameterType::STRING)
			->setParameter(1, $section->name)
			->executeStatement();
	}

	/**
	 * @return string[]
	 */
	private function getInactiveEmails(Section $section, int $limit): array
	{
		$connection = $this->connectionAccessor->get();

		$qb = $connection->createQueryBuilder()
			->select('email')
			->from('email_inactivity_counters')
			->where('counter > :counter')
			->andWhere('section = :section')
			->setParameter('counter', $limit)
			->setParameter('section', $section->name);

		$config = $section->configCollection->getOrNull(InactivityConfig::class);
		$lastReengagement = array_last($config->reengagements ?? []);

		if ($config !== null && $lastReengagement !== null) {
			$qb->andWhere('reengagement_days >= :lastReengagementDays AND reengagement_at <= :lastReengagementSentAt')
				->setParameter('lastReengagementDays', $lastReengagement->days)
				->setParameter('lastReengagementSentAt', $this->now()->modify(sprintf('-%d days', $config->graceDays))->format('Y-m-d H:i:s'));
		}

		$result = $qb->executeQuery();

		$emails = [];

		while (($row = $result->fetchOne()) !== false) {
			$emails[] = $row;
		}

		return $emails;
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock?->now() ?? new DateTimeImmutable();
	}

}
