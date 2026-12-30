<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Id;
use WebChemistry\Emails\Section\Section;

/**
 * Backs the email_inactivity_counters table managed by the inactivity plugin.
 *
 * @see \WebChemistry\Emails\Plugin\Inactivity\InactivityPlugin
 */
trait EmailInactivityCounterEntity // @phpstan-ignore trait.unused
{

	public const string TableName = 'email_inactivity_counters';

	#[Id]
	#[Column(type: 'string', length: 255)]
	public private(set) string $email;

	#[Id]
	#[Column(type: 'string', length: Section::MaxLength)]
	public private(set) string $section;

	#[Column(type: 'integer', options: ['default' => '0'])]
	public private(set) int $counter = 0;

	/** Time of the first message in a row that was not opened; null when it is older than the column. */
	#[Column(name: 'inactive_since', type: 'datetime_immutable', nullable: true)]
	public private(set) ?DateTimeImmutable $inactiveSince = null;

	/** Days of the last re-engagement message sent, 0 when there was none. */
	#[Column(name: 'reengagement_days', type: 'integer', options: ['default' => '0'])]
	public private(set) int $reengagementDays = 0;

	#[Column(name: 'reengagement_at', type: 'datetime_immutable', nullable: true)]
	public private(set) ?DateTimeImmutable $reengagementAt = null;

	public function __construct(string $email, string $section)
	{
		$this->email = $email;
		$this->section = $section;
	}

	public function increment(): void
	{
		$this->counter++;
		$this->inactiveSince ??= new DateTimeImmutable();
	}

}
