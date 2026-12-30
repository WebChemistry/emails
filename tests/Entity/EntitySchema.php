<?php declare(strict_types = 1);

namespace Tests\Entity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Creates the tables an application gets from the entity traits, so the tests run against the real mapping
 * instead of a hand-written copy of it.
 */
final class EntitySchema
{

	private const Entities = [
		EmailBounceCounter::class,
		EmailInactivityCounter::class,
		EmailLastSent::class,
		EmailSubscription::class,
		EmailSuspension::class,
	];

	public static function recreate(Connection $connection): void
	{
		$entityManager = self::createEntityManager($connection);
		$metadata = array_map($entityManager->getClassMetadata(...), self::Entities);

		foreach ($metadata as $classMetadata) {
			$connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s', $classMetadata->getTableName()));
		}

		foreach ((new SchemaTool($entityManager))->getCreateSchemaSql($metadata) as $sql) {
			$connection->executeStatement($sql);
		}
	}

	/**
	 * Keeps the default naming strategy on purpose: the columns must be named right without an underscore one.
	 */
	public static function createEntityManager(Connection $connection): EntityManagerInterface
	{
		$configuration = new Configuration();
		$configuration->setMetadataDriverImpl(new AttributeDriver([__DIR__]));
		$configuration->setProxyDir(sys_get_temp_dir());
		$configuration->setProxyNamespace('Tests\Proxy');

		return new EntityManager($connection, $configuration);
	}

}
