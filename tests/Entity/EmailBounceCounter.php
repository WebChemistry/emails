<?php declare(strict_types = 1);

namespace Tests\Entity;

use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Table;
use WebChemistry\Emails\Entity\EmailBounceCounterEntity;

#[Entity]
#[Table(name: self::TableName)]
class EmailBounceCounter
{

	use EmailBounceCounterEntity;

}
