<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use InvalidArgumentException;

/**
 * Unsubscribes a recipient who got more than $limit messages of the section in a row without opening any or
 * clicking in any. With re-engagement messages, only after all of them were sent and did not help either.
 *
 * Enable it only when something reports opens to {@see \WebChemistry\Emails\EmailManager::emailOpened()}. The
 * library does so for Mailgun webhooks; without a feed like that every recipient looks inactive.
 */
final readonly class InactivityConfig
{

	/** @var list<Reengagement> */
	public array $reengagements;

	/**
	 * @param array<int|Reengagement> $reengagements Sent by {@see ReengagementSender}, from the earliest one. A number of days stands
	 * for one whose message is built by the application.
	 * @param int $graceDays How many days a recipient has to react to the last re-engagement message.
	 */
	public function __construct(
		public int $limit,
		array $reengagements = [],
		public int $graceDays = 14,
	)
	{
		$normalized = [];
		$previousDays = 0;

		foreach ($reengagements as $reengagement) {
			$reengagement = is_int($reengagement) ? new Reengagement($reengagement) : $reengagement;

			if ($reengagement->days <= $previousDays) {
				throw new InvalidArgumentException(sprintf(
					'Re-engagement messages must go from the earliest one, %d days cannot follow %d days.',
					$reengagement->days,
					$previousDays,
				));
			}

			$normalized[] = $reengagement;
			$previousDays = $reengagement->days;
		}

		$this->reengagements = $normalized;
	}

}
