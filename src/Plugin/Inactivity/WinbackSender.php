<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;
use WebChemistry\Emails\Connection\ConnectionAccessor;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\Link\SubscribeLinkGenerator;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Model\SuspensionModel;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\Section\Sections;
use WebChemistry\Emails\Type\UnsubscribeType;

/**
 * Sends the winbacks of {@see InactivityConfig} to recipients who were unsubscribed for inactivity. Run it at least
 * once a day.
 *
 * Everybody starts with the first winback, no matter how long ago they were unsubscribed, and the next one keeps its
 * distance from the one really sent: with winbacks after 0 and 14 days, somebody unsubscribed 120 days ago gets the
 * first one now and the second one in 14 days. The series ends when they subscribe again or unsubscribe themselves.
 *
 * The messages go straight to the adapter, a mailer would drop them because the recipients are unsubscribed.
 *
 * @phpstan-type SubscriptionRow array{email: string, created_at: string, winback_days: int|string|null, winback_at: string|null}
 */
final readonly class WinbackSender
{

	public function __construct(
		private ConnectionAccessor $connectionAccessor,
		private Sections $sections,
		private SuspensionModel $suspensionModel,
		private MailerAdapter $adapter,
		private SubscribeLinkGenerator $subscribeLinkGenerator,
		private WinbackMessageFactory $messageFactory,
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

		foreach ($this->sections->getAll() as $section) {
			$winbacks = $section->configCollection->getOrNull(InactivityConfig::class)->winbacks ?? [];

			foreach ($this->findUnfinished($section, $winbacks) as $subscription) {
				$winback = $this->findDue($winbacks, $subscription);

				if ($winback === null) {
					continue;
				}

				if ($limit !== null && $sent + count($failures) >= $limit) {
					break 2;
				}

				try {
					$sent += $this->sendTo($subscription, $section, $winback) ? 1 : 0;
				} catch (MailerException $exception) {
					$failures[$subscription['email']] = $exception;
				}
			}
		}

		if ($failures !== []) {
			throw new PartialDeliveryException($failures);
		}

		return $sent;
	}

	/**
	 * The most recently unsubscribed go first, so that a backlog does not delay the news for the others.
	 *
	 * @param list<Winback> $winbacks
	 * @return list<SubscriptionRow>
	 */
	private function findUnfinished(Section $section, array $winbacks): array
	{
		$lastWinback = array_last($winbacks);

		if ($lastWinback === null) {
			return [];
		}

		/** @var list<SubscriptionRow> */
		return $this->connectionAccessor->get()->createQueryBuilder()
			->select('email', 'created_at', 'winback_days', 'winback_at')
			->from('email_subscriptions')
			->where('section = :section AND category = :category AND type = :type')
			->andWhere('winback_days IS NULL OR winback_days < :lastDays')
			->orderBy('created_at', 'DESC')
			->setParameter('section', $section->name)
			->setParameter('category', SectionCategory::Global)
			->setParameter('type', UnsubscribeType::Inactivity->value)
			->setParameter('lastDays', $lastWinback->days)
			->executeQuery()
			->fetchAllAssociative();
	}

	/**
	 * @param list<Winback> $winbacks
	 * @param SubscriptionRow $subscription
	 */
	private function findDue(array $winbacks, array $subscription): ?Winback
	{
		$previousDays = $subscription['winback_days'] === null ? null : (int) $subscription['winback_days'];
		$next = array_find($winbacks, static fn (Winback $winback): bool => $previousDays === null || $winback->days > $previousDays);

		if ($next === null || !$this->havePassed($next->days, $subscription['created_at'])) {
			return null;
		}

		if ($previousDays !== null && $subscription['winback_at'] !== null && !$this->havePassed($next->days - $previousDays, $subscription['winback_at'])) {
			return null;
		}

		return $next;
	}

	/**
	 * Counts whole days: a daily run a few seconds earlier than the one before would otherwise skip a day.
	 */
	private function havePassed(int $days, string $since): bool
	{
		return (new DateTimeImmutable($since))->modify(sprintf('+%d days', $days))->format('Y-m-d') <= $this->now()->format('Y-m-d');
	}

	/**
	 * @param SubscriptionRow $subscription
	 *
	 * @throws MailerException
	 */
	private function sendTo(array $subscription, Section $section, Winback $winback): bool
	{
		$email = $subscription['email'];

		if ($this->suspensionModel->isSuspended($email, $section)) {
			return false;
		}

		$resubscribeLink = $this->subscribeLinkGenerator->resubscribe($email, $section->name);

		if ($resubscribeLink === null) {
			return false;
		}

		$message = $this->messageFactory->create($winback, $email, $section, $resubscribeLink);

		// Recorded before sending, so that two overlapping runs do not both write to the same person.
		if ($message === null || !$this->record($subscription, $section, $winback)) {
			return false;
		}

		try {
			$this->adapter->send([new EmailAccount($email)], $message, [
				Mailer::SectionOption => $section->name,
				Mailer::CategoryOption => SectionCategory::Global,
				Mailer::UnsubscribeGeneratorOption => fn (string $email): ?string => $this->subscribeLinkGenerator->unsubscribe($email, $section->name),
			]);
		} catch (Throwable $exception) {
			$this->takeBack($subscription, $section, $winback);

			throw $exception;
		}

		return true;
	}

	/**
	 * @param SubscriptionRow $subscription
	 * @return bool False when the recipient returned, left for good or got the winback in the meantime.
	 */
	private function record(array $subscription, Section $section, Winback $winback): bool
	{
		$previousDays = $subscription['winback_days'];

		return (bool) $this->connectionAccessor->get()->executeStatement(
			'UPDATE email_subscriptions SET winback_days = ?, winback_at = ?'
			. ' WHERE email = ? AND section = ? AND category = ? AND type = ? AND created_at = ?'
			. ($previousDays === null ? ' AND winback_days IS NULL' : ' AND winback_days = ?'),
			[
				$winback->days,
				$this->now()->format('Y-m-d H:i:s'),
				$subscription['email'],
				$section->name,
				SectionCategory::Global,
				UnsubscribeType::Inactivity->value,
				$subscription['created_at'],
				...($previousDays === null ? [] : [$previousDays]),
			],
		);
	}

	/**
	 * @param SubscriptionRow $subscription
	 */
	private function takeBack(array $subscription, Section $section, Winback $winback): void
	{
		$this->connectionAccessor->get()->executeStatement(
			'UPDATE email_subscriptions SET winback_days = ?, winback_at = ? WHERE email = ? AND section = ? AND category = ? AND winback_days = ?',
			[
				$subscription['winback_days'],
				$subscription['winback_at'],
				$subscription['email'],
				$section->name,
				SectionCategory::Global,
				$winback->days,
			],
		);
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock?->now() ?? new DateTimeImmutable();
	}

}
