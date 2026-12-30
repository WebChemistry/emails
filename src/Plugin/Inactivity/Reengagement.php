<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use InvalidArgumentException;

/**
 * One message of the series that asks an inactive recipient whether they still want to be written to.
 */
final readonly class Reengagement
{

	/**
	 * @param int $days Days of inactivity after which the message is due.
	 * @param string|null $subject Leave the subject and the body out when the application has a {@see ReengagementMessageFactory} of its own.
	 * @param string|null $body Html, may contain {@see DefaultReengagementMessageFactory::ResubscribeLinkPlaceholder}.
	 * @param string|null $text Plain text version of the body, may contain the same placeholder.
	 */
	public function __construct(
		public int $days,
		public ?string $subject = null,
		public ?string $body = null,
		public ?string $text = null,
	)
	{
		if ($days < 1) {
			throw new InvalidArgumentException(sprintf('A re-engagement message must wait at least 1 day, %d given.', $days));
		}
	}

}
