<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use WebChemistry\Emails\Message;
use WebChemistry\Emails\Section\Section;

/**
 * Implement it to build the winbacks from templates or in the language of the recipient.
 */
interface WinbackMessageFactory
{

	/**
	 * @param string $resubscribeLink Subscribes the recipient again.
	 * @return Message|null Null leaves the recipient out; they are asked about again in the next run.
	 */
	public function create(Winback $winback, string $email, Section $section, string $resubscribeLink): ?Message;

}
