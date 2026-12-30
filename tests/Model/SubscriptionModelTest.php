<?php declare(strict_types = 1);

namespace Tests\Model;

use InvalidArgumentException;
use Tests\DatabaseEnvironment;
use Tests\SectionEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Model\SubscriptionModel;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\Type\UnsubscribeType;

final class SubscriptionModelTest extends TestCase
{

	use DatabaseEnvironment;
	use SectionEnvironment;

	private SubscriptionModel $model;

	protected function setUp(): void
	{
		$this->model = new SubscriptionModel($this->connectionAccessor);
	}

	public function testInitialState(): void
	{
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getEssentialCategory()));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertSame([
			'article' => true,
			'comment' => true,
			'mention' => true,
		], $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getCategoriesAsMapOfBooleans());
	}

	public function testUnsubscribeEssential(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getEssentialCategory());

		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getEssentialCategory()));
		$this->assertEmpty($this->databaseSnapshot());
	}

	public function testUnsubscribeNotification(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'comment')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getEssentialCategory()));

		$this->assertSame([
			'article' => false,
			'comment' => true,
			'mention' => true,
		], $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getCategoriesAsMapOfBooleans());

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'article',
			],
		], $this->databaseSnapshot());
	}

	public function testUnsubscribeGlobal(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications'));

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'comment')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'mention')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications')));

		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('section')));
		$this->assertSame(UnsubscribeType::User, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason());
		$this->assertSame(UnsubscribeType::User, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason('article'));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => SectionCategory::Global,
			]
		], $this->databaseSnapshot());
	}

	public function testResubscribeGlobal(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'comment'));

		$this->model->resubscribe($this->firstEmail, $this->sections->getCategory('notifications'));

		$this->assertSame([], $this->databaseSnapshot());
	}

	public function testResubscribeOneCategory(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'comment'));

		$this->model->resubscribe($this->firstEmail, $this->sections->getCategory('notifications', 'comment'));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'article',
			],
		], $this->databaseSnapshot());
	}

	public function testUnsubscribeOneThenUnsubscribeGlobal(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications'));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => SectionCategory::Global,
			]
		], $this->databaseSnapshot());
	}

	public function testUnsubscribeOneThenUnsubscribeGlobalWithInactivityType(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::Inactivity, $this->sections->getCategory('notifications'));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'article',
			],
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::Inactivity->value,
				'category' => SectionCategory::Global,
			],
		], $this->databaseSnapshot('type', 'DESC'));
	}

	public function testUpgrade(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::Inactivity, $this->sections->getCategory('notifications', 'article'));

		$this->assertSame(UnsubscribeType::Inactivity, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason('article'));

		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));

		$this->assertSame(UnsubscribeType::User, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason('article'));
	}

	public function testDowngrade(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));

		$this->assertSame(UnsubscribeType::User, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason('article'));

		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::Inactivity, $this->sections->getCategory('notifications', 'article'));

		$this->assertSame(UnsubscribeType::User, $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason('article'));
	}

	public function testUpdateSomeByArrayOfBooleans(): void
	{
		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $this->sections->getSection('notifications'), [
			'article' => false,
			'comment' => true,
			'mention' => false,
		]);

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'comment')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'mention')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications')));

		$this->assertSame([
			'article' => false,
			'comment' => true,
			'mention' => false,
		], $this->model->getSectionArrayOfBooleans($this->firstEmail, $this->sections->getSection('notifications')));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'article',
			],
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'mention',
			],
		], $this->databaseSnapshot());
	}

	public function testUpdateAllByArrayOfBooleans(): void
	{
		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $this->sections->getSection('notifications'), [
			'article' => false,
			'comment' => false,
			'mention' => false,
		]);

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'comment')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'mention')));
		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications')));

		$this->assertSame([
			'article' => false,
			'comment' => false,
			'mention' => false,
		], $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getCategoriesAsMapOfBooleans());

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => SectionCategory::Global,
			]
		], $this->databaseSnapshot());
	}

	public function testUpdateNoneByArrayOfBooleans(): void
	{
		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $this->sections->getSection('notifications'), [
			'article' => true,
			'comment' => true,
			'mention' => true,
		]);

		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'article')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'comment')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications', 'mention')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $this->sections->getCategory('notifications')));

		$this->assertSame([
			'article' => true,
			'comment' => true,
			'mention' => true,
		], $this->model->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getCategoriesAsMapOfBooleans());
	}

	/**
	 * @return array{ email: string, section: string, type: string, category: string }[]
	 */
	private function databaseSnapshot(?string $sort = null, string $order = 'ASC'): array
	{
		$qb = $this->connection->createQueryBuilder()
			->select('email, section, type, category')
			->from('email_subscriptions');

		if ($sort) {
			$qb->orderBy($sort, $order);
		} else {
			$qb->orderBy('created_at', 'ASC');
		}

		return $qb->executeQuery()->fetchAllAssociative();
	}

	public function testPartialMapKeepsTheMissingCategories(): void
	{
		$section = $this->sections->getSection('notifications');

		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, ['article' => false]);

		$this->assertSame(
			['article' => false, 'comment' => true, 'mention' => true],
			$this->model->getSectionArrayOfBooleans($this->firstEmail, $section),
		);

		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, ['comment' => false]);

		$this->assertSame(
			['article' => false, 'comment' => false, 'mention' => true],
			$this->model->getSectionArrayOfBooleans($this->firstEmail, $section),
		);
	}

	public function testPartialMapAfterUnsubscribeFromTheWholeSection(): void
	{
		$section = $this->sections->getSection('notifications');

		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $section->getGlobalCategory());
		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, ['article' => true]);

		$this->assertSame(
			['article' => true, 'comment' => false, 'mention' => false],
			$this->model->getSectionArrayOfBooleans($this->firstEmail, $section),
		);
	}

	public function testEmptyMapUnsubscribesFromTheWholeSection(): void
	{
		$section = $this->sections->getSection('notifications');

		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, []);

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $section->getGlobalCategory()));
	}

	public function testMapWithUnknownCategoryChangesNothing(): void
	{
		$section = $this->sections->getSection('notifications');

		try {
			$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, ['article' => false, 'articel' => false]);

			$this->fail('A category that does not exist must be reported.');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('Category articel does not exist in section notifications.', $exception->getMessage());
		}

		$this->assertSame([], $this->databaseSnapshot());
	}

	public function testMapWithNumericCategories(): void
	{
		$section = new Section('years', ['2025', '2026']);

		$this->model->updateSectionByArrayOfBooleans($this->firstEmail, $section, ['2025' => false]);

		$this->assertFalse($this->model->isSubscribed($this->firstEmail, $section->getCategory('2025')));
		$this->assertTrue($this->model->isSubscribed($this->firstEmail, $section->getCategory('2026')));
	}

	public function testInactivityKeepsTheTimeOfTheUserDecision(): void
	{
		$category = $this->sections->getCategory('notifications', 'article');

		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $category);
		$this->connection->executeStatement("UPDATE email_subscriptions SET created_at = '2020-01-01 12:00:00'");
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::Inactivity, $category);

		$this->assertSame(
			['2020-01-01 12:00:00'],
			$this->connection->fetchFirstColumn('SELECT created_at FROM email_subscriptions'),
		);
	}

	public function testUserDecisionReplacesInactivityOfTheSection(): void
	{
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::Inactivity, $this->sections->getCategory('notifications'));
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $this->sections->getCategory('notifications', 'article'));

		$this->assertSame([
			[
				'email' => $this->firstEmail,
				'section' => 'notifications',
				'type' => UnsubscribeType::User->value,
				'category' => 'article',
			],
		], $this->databaseSnapshot());
	}

	public function testUnsubscribeTouchesNobodyElse(): void
	{
		$category = $this->sections->getCategory('notifications', 'article');

		$this->model->unsubscribe($this->secondEmail, UnsubscribeType::User, $category);
		$this->model->unsubscribe($this->firstEmail, UnsubscribeType::User, $category->section->getGlobalCategory());

		$this->assertFalse($this->model->isSubscribed($this->secondEmail, $category));
		$this->assertTrue($this->model->isSubscribed($this->secondEmail, $category->section->getCategory('comment')));
	}

}
