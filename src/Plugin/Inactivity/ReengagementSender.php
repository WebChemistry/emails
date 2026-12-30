<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;
use WebChemistry\Emails\Connection\ConnectionAccessor;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\EmailManager;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\Link\SubscribeLinkGenerator;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionCategory;

/**
 * Sends the re-engagement messages of {@see InactivityConfig} that are due. Run it once a day.
 *
 * A recipient always starts with the first message, no matter how long they have been inactive, and the next one
 * keeps its distance from the one really sent: with messages after 14 and 28 days, somebody inactive for 120 days
 * gets the first one now and the second one in 14 days.
 *
 * The messages go straight to the adapter. Unsubscribed and suspended recipients are left out, but plugins do not
 * see them: the last sent plugin would keep dropping them for the recipients who get the most messages.
 */
final readonly class ReengagementSender
{

	public function __construct(
		private ConnectionAccessor $connectionAccessor,
		private EmailManager $manager,
		private MailerAdapter $adapter,
		private SubscribeLinkGenerator $subscribeLinkGenerator,
		private ReengagementMessageFactory $messageFactory,
		private ?ClockInterface $clock = null,
	)
	{
	}

	/**
	 * @param int|null $limit How many messages to send at most; the rest waits for the next run.
	 * @return int How many messages were sent.
	 *
	 * @throws PartialDeliveryException After everybody was tried. The failed ones are due again in the next run.
	 */
	public function send(?int $limit = null): int
	{
		$sent = 0;
		$failures = [];

		foreach ($this->manager->getSections()->getAll() as $section) {
			$config = $section->configCollection->getOrNull(InactivityConfig::class);

			if ($config === null || !$section->isUnsubscribable()) {
				continue;
			}

			$previousDays = 0;

			foreach ($config->reengagements as $reengagement) {
				foreach ($this->findDue($section, $reengagement, $previousDays) as $counter) {
					if ($limit !== null && $sent + count($failures) >= $limit) {
						break 3;
					}

					try {
						$sent += $this->sendTo($counter, $section, $reengagement) ? 1 : 0;
					} catch (MailerException $exception) {
						$failures[$counter['email']] = $exception;
					}
				}

				$previousDays = $reengagement->days;
			}
		}

		if ($failures !== []) {
			throw new PartialDeliveryException($failures);
		}

		return $sent;
	}

	/**
	 * @return list<array{email: string, inactive_since: string, reengagement_days: int|string, reengagement_at: string|null}>
	 */
	private function findDue(Section $section, Reengagement $reengagement, int $previousDays): array
	{
		/** @var list<array{email: string, inactive_since: string, reengagement_days: int|string, reengagement_at: string|null}> */
		return $this->connectionAccessor->get()->createQueryBuilder()
			->select('email', 'inactive_since', 'reengagement_days', 'reengagement_at')
			->from('email_inactivity_counters')
			->where('section = :section')
			->andWhere('reengagement_days >= :previousDays AND reengagement_days < :days')
			->andWhere('inactive_since < :inactiveBefore')
			->andWhere('reengagement_at IS NULL OR reengagement_at < :previousSentBefore')
			->orderBy('inactive_since')
			->setParameter('section', $section->name)
			->setParameter('previousDays', $previousDays)
			->setParameter('days', $reengagement->days)
			->setParameter('inactiveBefore', $this->endOfDayBefore($reengagement->days))
			->setParameter('previousSentBefore', $this->endOfDayBefore($reengagement->days - $previousDays))
			->executeQuery()
			->fetchAllAssociative();
	}

	/**
	 * @param array{email: string, inactive_since: string, reengagement_days: int|string, reengagement_at: string|null} $counter
	 *
	 * @throws MailerException
	 */
	private function sendTo(array $counter, Section $section, Reengagement $reengagement): bool
	{
		$email = $counter['email'];

		if (!$this->canSend($email, $section)) {
			return false;
		}

		$resubscribeLink = $this->subscribeLinkGenerator->resubscribe($email, $section->name);

		if ($resubscribeLink === null) {
			return false;
		}

		$message = $this->messageFactory->create($reengagement, $email, $section, $resubscribeLink);

		// Recorded before sending, so that two overlapping runs do not both write to the same person.
		if ($message === null || !$this->record($counter, $section, $reengagement)) {
			return false;
		}

		try {
			$this->adapter->send([new EmailAccount($email)], $message, [
				Mailer::SectionOption => $section->name,
				Mailer::CategoryOption => SectionCategory::Global,
				Mailer::UnsubscribeGeneratorOption => fn (string $email): ?string => $this->subscribeLinkGenerator->unsubscribe($email, $section->name),
			]);
		} catch (Throwable $exception) {
			$this->takeBack($counter, $section, $reengagement);

			throw $exception;
		}

		return true;
	}

	/**
	 * Somebody who turned off every single category is subscribed to the section only on paper.
	 */
	private function canSend(string $email, Section $section): bool
	{
		if (!$this->manager->canSend($email, $section->name)) {
			return false;
		}

		return !$section->hasCategories()
			|| in_array(true, $this->manager->createSectionSubscriptionMap($section->name, $email)->get(), true);
	}

	/**
	 * @param array{email: string, inactive_since: string, reengagement_days: int|string, reengagement_at: string|null} $counter
	 * @return bool False when the recipient became active or got the message in the meantime.
	 */
	private function record(array $counter, Section $section, Reengagement $reengagement): bool
	{
		return (bool) $this->connectionAccessor->get()->executeStatement(
			'UPDATE email_inactivity_counters SET reengagement_days = ?, reengagement_at = ?'
			. ' WHERE email = ? AND section = ? AND reengagement_days = ? AND inactive_since = ?',
			[
				$reengagement->days,
				$this->now()->format('Y-m-d H:i:s'),
				$counter['email'],
				$section->name,
				$counter['reengagement_days'],
				$counter['inactive_since'],
			],
		);
	}

	/**
	 * @param array{email: string, inactive_since: string, reengagement_days: int|string, reengagement_at: string|null} $counter
	 */
	private function takeBack(array $counter, Section $section, Reengagement $reengagement): void
	{
		$this->connectionAccessor->get()->executeStatement(
			'UPDATE email_inactivity_counters SET reengagement_days = ?, reengagement_at = ? WHERE email = ? AND section = ? AND reengagement_days = ?',
			[$counter['reengagement_days'], $counter['reengagement_at'], $counter['email'], $section->name, $reengagement->days],
		);
	}

	/**
	 * Counts whole days: a daily run a few seconds earlier than the one before would otherwise skip a day.
	 */
	private function endOfDayBefore(int $days): string
	{
		return $this->now()->setTime(0, 0)->modify(sprintf('-%d days', $days - 1))->format('Y-m-d H:i:s');
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock?->now() ?? new DateTimeImmutable();
	}

}
