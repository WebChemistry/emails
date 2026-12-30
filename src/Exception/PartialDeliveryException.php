<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Exception;

use RuntimeException;
use Throwable;

/**
 * Some recipients got the message and some did not. Thrown by adapters that send to each recipient separately,
 * after they tried everyone, so that a retry can go only to the addresses in $failures.
 */
final class PartialDeliveryException extends RuntimeException
{

	/**
	 * @param non-empty-array<string, Throwable> $failures What went wrong, by the recipient's email address.
	 */
	public function __construct(
		public readonly array $failures,
	)
	{
		$first = $failures[array_key_first($failures)];

		parent::__construct(
			sprintf('Sending failed for %d recipient(s), the first error was: %s', count($failures), $first->getMessage()),
			previous: $first,
		);
	}

}
