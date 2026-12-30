<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Event;

use WebChemistry\Emails\Section\SectionCategory;

/**
 * The recipients unsubscribed themselves, from the whole section when the category is global. An unsubscription
 * for inactivity has {@see InactiveEmailsEvent}.
 */
final readonly class EmailUnsubscribedEvent
{

	/**
	 * @param string[] $emails
	 */
	public function __construct(
		public array $emails,
		public SectionCategory $category,
	)
	{
	}

}
