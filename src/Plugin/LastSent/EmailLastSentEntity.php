<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\LastSent;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Id;
use WebChemistry\Emails\Section\Section;

trait EmailLastSentEntity // @phpstan-ignore trait.unused
{

	public const TableName = 'email_last_sent';

	#[Id]
	#[Column(type: 'string', length: 255)]
	public private(set) string $email;

	#[Id]
	#[Column(type: 'string', length: Section::MaxLength)]
	public private(set) string $section;

	#[Column(name: 'sent_at', type: 'datetime_immutable')]
	public private(set) DateTimeImmutable $sentAt;

	public function __construct(string $email, string $section)
	{
		$this->email = $email;
		$this->section = $section;
		$this->sentAt = new DateTimeImmutable();
	}

}
