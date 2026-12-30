<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Exception;

/**
 * Some recipients got the message, or some accounts were saved, and some were not. Thrown after everyone was
 * tried, so that a retry can go only to the addresses in $failures.
 */
final class PartialDeliveryException extends MailerException
{

	/**
	 * @param non-empty-array<string, MailerException> $failures What went wrong, by the email address.
	 */
	public function __construct(
		public readonly array $failures,
	)
	{
		$first = array_first($failures);

		parent::__construct(
			sprintf('Failed for %d email address(es), the first error was: %s', count($failures), $first->getMessage()),
			previous: $first,
		);
	}

}
