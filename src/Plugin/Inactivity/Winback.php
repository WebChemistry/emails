<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use InvalidArgumentException;

/**
 * One message of the series for a recipient who was unsubscribed for inactivity.
 */
final readonly class Winback
{

	/**
	 * @param int $days Days since the recipient was unsubscribed. 0 is for the message that tells them so.
	 * @param string|null $subject Leave the subject and the body out when the application has a {@see WinbackMessageFactory} of its own.
	 * @param string|null $body Html, may contain {@see DefaultWinbackMessageFactory::ResubscribeLinkPlaceholder}.
	 * @param string|null $text Plain text version of the body, may contain the same placeholder.
	 */
	public function __construct(
		public int $days,
		public ?string $subject = null,
		public ?string $body = null,
		public ?string $text = null,
	)
	{
		if ($days < 0) {
			throw new InvalidArgumentException(sprintf('A winback cannot be sent before the recipient is unsubscribed, %d days given.', $days));
		}
	}

}
