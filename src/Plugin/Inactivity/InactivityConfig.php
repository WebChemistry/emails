<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

/**
 * Unsubscribes a recipient who got more than $limit messages of the section in a row without opening any.
 *
 * Enable it only when something reports opens to {@see \WebChemistry\Emails\EmailManager::emailOpened()}. The
 * library does so for Mailgun webhooks; without a feed like that every recipient looks inactive.
 */
final readonly class InactivityConfig
{

	public function __construct(
		public int $limit,
	)
	{
	}

}
