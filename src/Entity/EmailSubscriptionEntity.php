<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Id;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Type\UnsubscribeType;

trait EmailSubscriptionEntity // @phpstan-ignore trait.unused
{

	public const string TableName = 'email_subscriptions';

	#[Id]
	#[Column(type: 'string', length: 255)]
	public private(set) string $email;

	#[Id]
	#[Column(type: 'string', length: Section::MaxLength)]
	public private(set) string $section;

	#[Id]
	#[Column(type: 'string', length: Section::MaxLength)]
	public private(set) string $category;

	/** Not a part of the key: a recipient is unsubscribed from a category at most once, whatever the reason. */
	#[Column(type: 'string', length: 10, enumType: UnsubscribeType::class)]
	public private(set) UnsubscribeType $type;

	#[Column(name: 'created_at', type: 'datetime_immutable')]
	public private(set) DateTimeImmutable $createdAt;

	public function __construct(string $email, string $section, string $category, UnsubscribeType $type)
	{
		$this->email = $email;
		$this->section = $section;
		$this->category = $category;
		$this->type = $type;
		$this->createdAt = new DateTimeImmutable();
	}

}
