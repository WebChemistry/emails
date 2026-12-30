<?php declare(strict_types = 1);

namespace Tests\Entity;

use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Table;
use WebChemistry\Emails\Plugin\LastSent\EmailLastSentEntity;

#[Entity]
#[Table(name: self::TableName)]
class EmailLastSent
{

	use EmailLastSentEntity;

}
