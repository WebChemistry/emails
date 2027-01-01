<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use InvalidArgumentException;

/**
 * Unsubscribes a recipient who got more than $limit messages of the section in a row without opening any or
 * clicking in any.
 *
 * Enable it only when something reports opens to {@see \WebChemistry\Emails\EmailManager::emailOpened()}. The
 * library does so for Mailgun webhooks; without a feed like that every recipient looks inactive.
 */
final readonly class InactivityConfig
{

	/** @var list<Winback> */
	public array $winbacks;

	/**
	 * @param array<int|Winback> $winbacks Messages for those who were unsubscribed, from the earliest one. They are sent
	 * by {@see WinbackSender}. A number of days stands for one whose message is built by the application.
	 */
	public function __construct(
		public int $limit,
		array $winbacks = [],
	)
	{
		$normalized = [];
		$previousDays = null;

		foreach ($winbacks as $winback) {
			$winback = is_int($winback) ? new Winback($winback) : $winback;

			if ($previousDays !== null && $winback->days <= $previousDays) {
				throw new InvalidArgumentException(sprintf(
					'Winbacks must go from the earliest one, %d days cannot follow %d days.',
					$winback->days,
					$previousDays,
				));
			}

			$normalized[] = $winback;
			$previousDays = $winback->days;
		}

		$this->winbacks = $normalized;
	}

}
