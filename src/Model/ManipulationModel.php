<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Model;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use LogicException;
use WebChemistry\Emails\Common\PlatformQueryHelper;

trait ManipulationModel
{

	/**
	 * @param array<array<string, string|int>> $values
	 * @param string|non-empty-list<string> $conflictColumns
	 * @param (callable(string $platform): string)|null $onUpdate
	 */
	private function insert(string $table, array $values, string|array $conflictColumns, ?callable $onUpdate = null): void
	{
		if (!$values) {
			return;
		}

		$connection = $this->connectionAccessor->get();
		$platform = $connection->getDatabasePlatform();
		$conflictColumns = is_string($conflictColumns) ? [$conflictColumns] : $conflictColumns;

		[$expression, $columns, $parameters] = $this->buildValuesExpression($values);

		if (PlatformQueryHelper::isSqlite($platform)) {
			$stmt = $connection->prepare(sprintf(
				'INSERT INTO %s (%s) VALUES %s ON CONFLICT(%s) DO %s',
				$table,
				implode(', ', $columns),
				$expression,
				implode(', ', $conflictColumns),
				$onUpdate ? sprintf('UPDATE SET %s', $onUpdate('sqlite')) : 'NOTHING',
			));
		} else if ($platform instanceof AbstractMySQLPlatform) {
			if ($onUpdate) {
				$onUpdateExpression = $onUpdate('mysql');
			} else {
				$onUpdateExpression = sprintf('%s = %s', $conflictColumns[0], $conflictColumns[0]);
			}

			$stmt = $connection->prepare(sprintf(
				'INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s',
				$table,
				implode(', ', $columns),
				$expression,
				$onUpdateExpression,
			));
		} else {
			throw new LogicException('Unsupported platform.');
		}

		foreach ($parameters as $index => $val) {
			$stmt->bindValue($index + 1, $val);
		}

		$stmt->executeStatement();
	}

	/**
	 * Re-keys every row of the source email to the target email. Rows whose key already exists for the
	 * target are dropped instead of overwriting it - the target's own state describes its mailbox best -
	 * and no source row survives, so repeating an interrupted move is safe.
	 *
	 * @param non-empty-list<string> $columns All columns of the table except email.
	 */
	private function moveEmail(string $table, array $columns, string $from, string $to): void
	{
		$connection = $this->connectionAccessor->get();
		$platform = $connection->getDatabasePlatform();

		if (PlatformQueryHelper::isSqlite($platform)) {
			$insert = 'INSERT OR IGNORE';
		} else if ($platform instanceof AbstractMySQLPlatform) {
			$insert = 'INSERT IGNORE';
		} else {
			throw new LogicException('Unsupported platform.');
		}

		$columnList = implode(', ', $columns);

		$connection->executeStatement(
			sprintf(
				'%s INTO %s (email, %s) SELECT ?, %s FROM %s WHERE email = ?',
				$insert,
				$table,
				$columnList,
				$columnList,
				$table,
			),
			[$to, $from],
		);

		$connection->executeStatement(sprintf('DELETE FROM %s WHERE email = ?', $table), [$from]);
	}

	/**
	 * @param array<array<string, string|int>> $rows
	 * @return array{string, list<string>, list<string|int>}
	 */
	private function buildValuesExpression(array $rows): array
	{
		$expression = '';
		$parameters = [];

		$required = [];

		foreach ($rows as $values) {
			if (!$values) {
				throw new LogicException('Values cannot be empty.');
			}

			if (!$required) {
				$required = array_keys($values);
			} else if ($required !== array_keys($values)) {
				throw new LogicException('All rows must have the same keys.');
			}

			$expression .= '(';
			foreach ($values as $value) {
				$parameters[] = $value;
				$expression .= '?, ';
			}
			$expression = substr($expression, 0, -2) . '), ';
		}

		return [substr($expression, 0, -2), $required, $parameters];
	}

}
