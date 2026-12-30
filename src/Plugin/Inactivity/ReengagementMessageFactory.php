<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use WebChemistry\Emails\Message;
use WebChemistry\Emails\Section\Section;

/**
 * Implement it to build the re-engagement messages from templates or in the language of the recipient.
 */
interface ReengagementMessageFactory
{

	/**
	 * @param string $resubscribeLink Keeps the recipient subscribed, also when they click only after they were unsubscribed.
	 * @return Message|null Null leaves the recipient out; they are asked about again in the next run.
	 */
	public function create(Reengagement $reengagement, string $email, Section $section, string $resubscribeLink): ?Message;

}
