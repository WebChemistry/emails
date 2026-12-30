<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Model;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;
use WebChemistry\Emails\Common\PlatformQueryHelper;
use WebChemistry\Emails\Connection\ConnectionAccessor;
use WebChemistry\Emails\Event\BeforeEmailSentEvent;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\Subscription\SubscriptionInfo;
use WebChemistry\Emails\Type\UnsubscribeType;

final readonly class SubscriptionModel
{

	use ManipulationModel;

	public function __construct(
		private ConnectionAccessor $connectionAccessor,
	)
	{
	}

	/**
	 * Sets the subscription of the given categories; a category missing in the map keeps its current state.
	 * An empty map stands for a form with every box unchecked and unsubscribes from the whole section.
	 *
	 * @param array<string, bool> $values
	 */
	public function updateSectionByArrayOfBooleans(string $email, Section $section, array $values): void
	{
		foreach (array_keys($values) as $category) {
			if (!$section->hasCategory((string) $category)) {
				throw new InvalidArgumentException(sprintf('Category %s does not exist in section %s.', $category, $section->name));
			}
		}

		if ($values !== [] && !isset($values[SectionCategory::Global]) && $section->hasCategories()) {
			$values += $this->getSectionArrayOfBooleans($email, $section);
		}

		$unsetAll = $this->arrayAll($values, fn (bool $v): bool => !$v);

		if (!$unsetAll) {
			// PHP turns a numeric category name used as a key into an integer.
			$categoriesToUnsubscribe = array_map(strval(...), array_keys(array_filter($values, fn (bool $v): bool => !$v)));
		} else {
			$categoriesToUnsubscribe = [SectionCategory::Global];
		}

		$this->_unsubscribe([$email], UnsubscribeType::User, $section, $categoriesToUnsubscribe);
		$this->deleteExcept([$email], $section, $categoriesToUnsubscribe);
	}

	/**
	 * @return array<string, bool>
	 */
	public function getSectionArrayOfBooleans(string $email, Section $section): array
	{
		return $this->getInfo($email, $section)->getCategoriesAsMapOfBooleans();
	}

	public function move(string $from, string $to): void
	{
		$this->moveEmail('email_subscriptions', ['section', 'category', 'type', 'created_at'], $from, $to);
	}

	/**
	 * @param string|string[] $emails
	 */
	public function reset(string|array $emails, ?Section $section = null): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		$qb = $this->connectionAccessor->get()->createQueryBuilder()
			->delete('email_subscriptions')
			->where('email IN(:emails)')
			->setParameter('emails', $emails, ArrayParameterType::STRING);

		if ($section) {
			$qb->andWhere('section = :section')
				->setParameter('section', $section->name);
		}

		$qb->executeStatement();
	}

	/**
	 * @param string[] $emails
	 * @return iterable<string>
	 */
	private function getUnsubscribedEmails(array $emails, SectionCategory $category): iterable
	{
		$qb = $this->connectionAccessor->get()->createQueryBuilder()
			->select('email')
			->from('email_subscriptions')
			->where('email IN(:emails)');

		$this->addSectionCondition($qb, $category);

		$results = $qb->setParameter('emails', $emails, ArrayParameterType::STRING)
			->executeQuery();

		while (($result = $results->fetchAssociative()) !== false) {
			yield $result['email'];
		}
	}

	public function isSubscribed(string $email, SectionCategory $category): bool
	{
		if (!$category->isUnsubscribable()) {
			return true;
		}

		$qb = $this->connectionAccessor->get()->createQueryBuilder()
			->select('1')
			->from('email_subscriptions')
			->where('email = :email')
			->setParameter('email', $email);

		$this->addSectionCondition($qb, $category);

		return !$qb->executeQuery()->fetchOne();
	}

	public function getInfo(string $email, Section $section): SubscriptionInfo
	{
		/** @var array{ section: string, category: string, type: string, created_at: string }[] $results */
		$results = $this->connectionAccessor->get()->createQueryBuilder()
			->select('section, category, type, created_at')
			->from('email_subscriptions')
			->where('email = :email')
			->andWhere('section = :section')
			->setParameter('section', $section->name)
			->setParameter('email', $email)
			->executeQuery()->fetchAllAssociative();

		return SubscriptionInfo::fromResults($results, $section);
	}

	public function resubscribe(string $email, SectionCategory $category): void
	{
		$this->recordActivity($email, $category->section);

		if ($category->isGlobal()) {
			$this->reset($email, $category->section);
		} else {
			$this->connectionAccessor->get()->createQueryBuilder()
				->delete('email_subscriptions')
				->where('email = :email AND section = :section AND category = :category')
				->setParameter('email', $email)
				->setParameter('section', $category->section->name)
				->setParameter('category', $category->name)
				->executeStatement();
		}
	}

	/**
	 * @param string|string[] $emails
	 */
	public function unsubscribe(string|array $emails, UnsubscribeType $type, SectionCategory $category): void
	{
		if (!$category->isUnsubscribable()) {
			return;
		}

		$emails = is_string($emails) ? [$emails] : $emails;

		$this->_unsubscribe($emails, $type, $category->section, [$category->name]);

		if ($category->isGlobal() && $type === UnsubscribeType::User) {
			$this->deleteExcept($emails, $category->section, [$category->name]);
		} else {
			$this->deleteExcept($emails, $category->section, [$category->name], UnsubscribeType::Inactivity);
		}
	}

	/**
	 * Deletes what a new unsubscription replaces. Always called after the new rows are written: a failure in
	 * between then leaves the recipient unsubscribed from more than they asked for, never from less.
	 *
	 * @param string[] $emails
	 * @param string[] $keptCategories
	 */
	private function deleteExcept(array $emails, Section $section, array $keptCategories, ?UnsubscribeType $type = null): void
	{
		$qb = $this->connectionAccessor->get()->createQueryBuilder()
			->delete('email_subscriptions')
			->where('email IN(:emails) AND section = :section')
			->setParameter('emails', $emails, ArrayParameterType::STRING)
			->setParameter('section', $section->name);

		if ($keptCategories !== []) {
			$qb->andWhere('category NOT IN(:categories)')
				->setParameter('categories', $keptCategories, ArrayParameterType::STRING);
		}

		if ($type !== null) {
			$qb->andWhere('type = :type')
				->setParameter('type', $type->value);
		}

		$qb->executeStatement();
	}

	/**
	 * @param string[] $emails
	 * @param string[] $categories
	 */
	private function _unsubscribe(array $emails, UnsubscribeType $type, Section $section, array $categories): void
	{
		if (!$section->isUnsubscribable()) {
			return;
		}

		$values = [];
		$createdAt = date('Y-m-d H:i:s');

		foreach ($emails as $email) {
			foreach ($categories as $category) {
				$values[] = [
					'email' => $email,
					'type' => $type->value,
					'section' => $section->name,
					'category' => $category,
					'created_at' => $createdAt,
				];
			}
		}

		// The user's own decision outranks inactivity: it replaces whatever is there and is never touched by it.
		$fn = $type === UnsubscribeType::User ? PlatformQueryHelper::updateColumns(['type', 'created_at']) : null;

		$this->insert('email_subscriptions', $values, ['email', 'section', 'category'], $fn);
	}

	private function addSectionCondition(QueryBuilder $qb, SectionCategory $category): QueryBuilder
	{
		$categories = [$category->name];

		if (!$category->isGlobal()) {
			$categories[] = $category::Global;
		}

		$qb->andWhere('section = :section AND category IN(:categories)')
			->setParameter('section', $category->section->name)
			->setParameter('categories', $categories, ArrayParameterType::STRING);

		return $qb;
	}

	/**
	 * @param string|string[] $email
	 */
	public function recordActivity(string|array $email, Section $section): void
	{
		$emails = is_string($email) ? [$email] : $email;

		$this->connectionAccessor->get()->createQueryBuilder()
			->delete('email_subscriptions')
			->where('email IN(:emails) AND section = :section AND type = :type')
			->setParameter('emails', $emails, ArrayParameterType::STRING)
			->setParameter('section', $section->name)
			->setParameter('type', UnsubscribeType::Inactivity->value)
			->executeStatement();
	}

	public function beforeEmailSent(BeforeEmailSentEvent $event): void
	{
		if ($event->registry->isEmpty()) {
			return;
		}

		foreach ($this->getUnsubscribedEmails($event->registry->getEmails(), $event->category) as $email) {
			$event->registry->remove($email);
		}
	}

	/**
	 * @template TValue
	 * @param TValue[] $value
	 * @param callable(TValue $value): bool $fn
	 */
	private function arrayAll(array $value, callable $fn): bool
	{
		foreach ($value as $v) {
			if (!$fn($v)) {
				return false;
			}
		}

		return true;
	}

}
