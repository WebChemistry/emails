<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Common;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use WebChemistry\Emails\Exception\UnsupportedPlatformException;

final class PlatformQueryHelper
{

	/**
	 * DBAL 3 calls the class SqlitePlatform and DBAL 4 SQLitePlatform. PHP takes them for the same name, static
	 * analysis does not, so the name is given as a string.
	 */
	public static function isSqlite(AbstractPlatform $platform): bool
	{
		return is_a($platform, 'Doctrine\DBAL\Platforms\SqlitePlatform');
	}

	/**
	 * @param string[] $columns
	 * @return callable(string $platform): string
	 */
	public static function updateColumns(array $columns): callable
	{
		return static function (string $platform) use ($columns): string {
			if ($platform === 'mysql') {
				return implode(', ', array_map(fn (string $column) => sprintf('%s = VALUES(%s)', $column, $column), $columns));
			}

			if ($platform === 'sqlite') {
				return implode(', ', array_map(fn (string $column) => sprintf('%s = excluded.%s', $column, $column), $columns));
			}

			throw new UnsupportedPlatformException($platform);
		};
	}

}
