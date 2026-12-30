<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Event;

use WebChemistry\Emails\Type\SuspensionType;

final readonly class EmailSuspendedEvent
{

	/**
	 * @param string[] $emails
	 */
	public function __construct(
		public array $emails,
		public SuspensionType $type,
	)
	{
	}

}
