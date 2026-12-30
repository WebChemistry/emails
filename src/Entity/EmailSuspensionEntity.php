<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Id;
use WebChemistry\Emails\Type\SuspensionType;

trait EmailSuspensionEntity // @phpstan-ignore trait.unused
{

	public const string TableName = 'email_suspensions';

	#[Id]
	#[Column(type: 'string', length: 255)]
	public private(set) string $email;

	#[Id]
	#[Column(type: 'string', length: 14, enumType: SuspensionType::class)]
	public private(set) SuspensionType $type;

	#[Column(name: 'created_at', type: 'datetime_immutable')]
	public private(set) DateTimeImmutable $createdAt;

	public function __construct(string $email, SuspensionType $type)
	{
		$this->email = $email;
		$this->type = $type;
		$this->createdAt = new DateTimeImmutable();
	}

}
