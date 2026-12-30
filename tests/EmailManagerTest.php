<?php declare(strict_types = 1);

namespace Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\TestWith;
use WebChemistry\Emails\Event\EmailMovedEvent;
use WebChemistry\Emails\Event\EmailResubscribedEvent;
use WebChemistry\Emails\Event\EmailSuspendedEvent;
use WebChemistry\Emails\Event\EmailUnsubscribedEvent;
use WebChemistry\Emails\Event\InactiveEmailsEvent;
use WebChemistry\Emails\Link\DecodedResubscribeValue;
use WebChemistry\Emails\Link\DecodedUnsubscribeValue;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\StringEmailRegistry;
use WebChemistry\Emails\Type\SuspensionType;
use WebChemistry\Emails\Type\UnsubscribeType;

final class EmailManagerTest extends TestCase
{

	use EmailManagerEnvironment;

	public function testSuccessfulUnsubscribe(): void
	{
		$link = $this->unsubscribeLinkGenerator->unsubscribe($this->firstEmail, 'notifications');

		$this->assertNotNull($link);

		$this->manager->processDecodedSubscribeValue($this->unsubscribeLinkGenerator->load($link));

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
	}

	public function testSuccessfulResubscribe(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$link = $this->unsubscribeLinkGenerator->resubscribe($this->firstEmail, 'notifications');

		$this->assertNotNull($link);

		$this->manager->processDecodedSubscribeValue($this->unsubscribeLinkGenerator->load($link));

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
	}

	public function testUnsuccessfulUnsubscribe(): void
	{
		$link = $this->unsubscribeLinkGenerator->unsubscribe($this->firstEmail, 'notifications');

		$this->assertNotNull($link);

		$this->manager->processDecodedSubscribeValue($this->unsubscribeLinkGenerator->load(substr($link, 0, -1)));

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
	}

	public function testUnsubscribeBecauseOfInactivity(): void
	{
		$called = false;
		$this->dispatcher->addListener(InactiveEmailsEvent::class, function () use (&$called): void {
			$called = true;
		});

		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'notifications');
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'notifications');
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'notifications');

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->assertTrue($called);
		$this->assertSame(
			UnsubscribeType::Inactivity,
			$this->subscriptionModel->getInfo($this->firstEmail, $this->sections->getSection('notifications'))->getReason(),
		);
	}

	public function testInactive(): void
	{
		$this->manager->inactive($this->firstEmail, 'notifications');
		$this->manager->inactive($this->firstEmail, 'notifications');

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testSpamComplaint(): void
	{
		$this->manager->spamComplaint($this->firstEmail);

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testSoftBounce(): void
	{
		$this->manager->softBounce($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testHardBounce(): void
	{
		$this->manager->hardBounce($this->firstEmail);

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->sendingIsForbidden($this->firstEmail, Section::Essential);
	}

	public function testEmailOpened(): void
	{
		$this->simulateSent($this->firstEmail, 'notifications');

		$this->assertSame(1, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('notifications')));

		$this->manager->emailOpened($this->firstEmail, 'notifications');

		$this->assertSame(0, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('notifications')));
	}

	public function testFilterFromSuspension(): void
	{
		$this->manager->hardBounce($this->firstEmail);

		$this->manager->beforeEmailSent($registry = new StringEmailRegistry([$this->firstEmail]), 'notifications');

		$this->assertCount(0, $registry->getEmails());
	}

	public function testFilterFromUnsubscribe(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testReset(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');

		$this->manager->softBounce($this->firstEmail);
		$this->manager->hardBounce($this->firstEmail);

		$this->manager->reset($this->firstEmail);

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
		$this->assertSame(0, $this->softBounceModel->getBounceCount($this->firstEmail));
	}

	public function testForget(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$this->manager->hardBounce($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);

		$this->assertSame(1, $this->softBounceModel->getBounceCount($this->firstEmail));

		$this->manager->forget($this->firstEmail);

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
		$this->assertSame(0, $this->softBounceModel->getBounceCount($this->firstEmail));
	}

	public function testForgetAcceptsListOfEmails(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$this->manager->hardBounce($this->secondEmail);

		$this->manager->forget([$this->firstEmail, $this->secondEmail]);

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
		$this->sendingIsAllowed($this->secondEmail, Section::Essential);
	}

	public function testMoveCarriesStateToNewAddress(): void
	{
		$this->simulateSent($this->firstEmail, 'notifications');
		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$this->manager->softBounce($this->firstEmail);

		$this->manager->move($this->firstEmail, $this->secondEmail);

		$this->sendingIsForbidden($this->secondEmail, 'notifications');
		$this->sendingIsAllowed($this->firstEmail, 'notifications');

		$this->assertSame(1, $this->softBounceModel->getBounceCount($this->secondEmail));
		$this->assertSame(0, $this->softBounceModel->getBounceCount($this->firstEmail));

		$this->assertSame(1, $this->inactivityPlugin->getCount($this->secondEmail, $this->sections->getSection('notifications')));
		$this->assertSame(0, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('notifications')));
	}

	public function testMoveCarriesSuspensionToNewAddress(): void
	{
		$this->manager->hardBounce($this->firstEmail);

		$this->manager->move($this->firstEmail, $this->secondEmail);

		$this->sendingIsForbidden($this->secondEmail, Section::Essential);
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testMoveKeepsStateTheNewAddressAlreadyHas(): void
	{
		$this->manager->softBounce($this->firstEmail);
		$this->manager->softBounce($this->secondEmail);
		$this->manager->softBounce($this->secondEmail);

		$this->manager->move($this->firstEmail, $this->secondEmail);

		// The new address's own counter describes its mailbox best, so the moved one must not overwrite it.
		$this->assertSame(2, $this->softBounceModel->getBounceCount($this->secondEmail));
		$this->assertSame(0, $this->softBounceModel->getBounceCount($this->firstEmail));
	}

	public function testMoveToTheSameAddressIsNoOp(): void
	{
		$called = false;
		$this->dispatcher->addListener(EmailMovedEvent::class, function () use (&$called): void {
			$called = true;
		});

		$this->manager->softBounce($this->firstEmail);

		$this->manager->move($this->firstEmail, $this->firstEmail);

		$this->assertFalse($called);
		$this->assertSame(1, $this->softBounceModel->getBounceCount($this->firstEmail));
	}

	private function simulateSent(array|string $emails, string $section, string $category = SectionCategory::Global): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		$this->manager->beforeEmailSent($registry = new StringEmailRegistry($emails), $section, $category);
		$this->manager->afterEmailSent($registry, $section, $category);
	}

	private function sendingIsAllowed(string $email, string $section, string $category = SectionCategory::Global): void
	{
		$this->assertTrue($this->manager->canSend($email, $section, $category));

		$this->manager->beforeEmailSent($registry = new StringEmailRegistry([$email]), $section, $category);

		$this->assertCount(1, $registry->getEmails());
	}

	private function sendingIsForbidden(string $email, string $section, string $category = SectionCategory::Global): void
	{
		$this->assertFalse($this->manager->canSend($email, $section, $category));

		$this->manager->beforeEmailSent($registry = new StringEmailRegistry([$email]), $section, $category);

		$this->assertCount(0, $registry->getEmails());
	}

	#[TestWith(['dropped', SectionCategory::Global])]
	#[TestWith(['notifications', 'dropped'])]
	public function testLinkToWhatIsNotConfiguredAnymoreIsIgnored(string $section, string $category): void
	{
		$events = $this->recordEvents(EmailResubscribedEvent::class);

		$this->manager->processDecodedSubscribeValue(new DecodedUnsubscribeValue($this->firstEmail, $section, $category));
		$this->manager->processDecodedSubscribeValue(new DecodedResubscribeValue($this->firstEmail, $section, $category));

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
		$this->assertCount(0, $events);
	}

	public function testResubscribeToCategoryDoesNotUndoUnsubscribeFromTheSection(): void
	{
		$this->simulateSent($this->firstEmail, 'notifications');
		$events = $this->recordEvents(EmailResubscribedEvent::class);

		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$this->manager->resubscribe($this->firstEmail, 'notifications', 'article');

		$this->assertFalse($this->manager->canSend($this->firstEmail, 'notifications', 'article'));
		$this->assertCount(0, $events);
		$this->assertSame(1, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('notifications')));

		$this->manager->resubscribe($this->firstEmail, 'notifications');

		$this->assertTrue($this->manager->canSend($this->firstEmail, 'notifications', 'article'));
		$this->assertCount(1, $events);
	}

	public function testInactiveDoesNothingWhereNobodyCanUnsubscribe(): void
	{
		$events = $this->recordEvents(InactiveEmailsEvent::class);

		$this->manager->inactive($this->firstEmail, Section::Essential);

		$this->assertCount(0, $events);
		$this->sendingIsAllowed($this->firstEmail, Section::Essential);
	}

	public function testOnlySoftBouncesInARowSuspend(): void
	{
		$this->manager->softBounce($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);
		$this->manager->emailDelivered($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);
		$this->manager->softBounce($this->firstEmail);
		$this->manager->emailOpened([$this->firstEmail], 'notifications');
		$this->manager->softBounce($this->firstEmail);

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
		$this->assertSame(1, $this->softBounceModel->getBounceCount($this->firstEmail));
	}

	public function testDeliveryDoesNotLiftSuspension(): void
	{
		$this->manager->hardBounce($this->firstEmail);
		$this->manager->emailDelivered($this->firstEmail);

		$this->sendingIsForbidden($this->firstEmail, 'notifications');
	}

	public function testReturnThroughTheMapStartsWithCleanInactivityCounter(): void
	{
		$section = $this->sections->getSection('notifications');
		$map = $this->manager->createSectionSubscriptionMap('notifications', $this->firstEmail);

		$this->simulateSent($this->firstEmail, 'notifications');
		$this->simulateSent($this->firstEmail, 'notifications');
		$map->set([]);

		$this->assertSame(2, $this->inactivityPlugin->getCount($this->firstEmail, $section));

		$map->set(['article' => true, 'comment' => true, 'mention' => true]);

		$this->assertSame(0, $this->inactivityPlugin->getCount($this->firstEmail, $section));

		$this->simulateSent($this->firstEmail, 'notifications');

		$this->sendingIsAllowed($this->firstEmail, 'notifications');
	}

	public function testMapDispatchesWhatChanged(): void
	{
		$unsubscribed = $this->recordEvents(EmailUnsubscribedEvent::class);
		$resubscribed = $this->recordEvents(EmailResubscribedEvent::class);
		$section = $this->sections->getSection('notifications');
		$map = $this->manager->createSectionSubscriptionMap('notifications', $this->firstEmail);

		$map->set(['article' => true]);
		$this->assertSame([0, 0], [count($unsubscribed), count($resubscribed)]);

		$map->set(['article' => false, 'comment' => false]);
		$this->assertEquals([
			new EmailUnsubscribedEvent([$this->firstEmail], $section->getCategory('article')),
			new EmailUnsubscribedEvent([$this->firstEmail], $section->getCategory('comment')),
		], $unsubscribed->exchangeArray([]));
		$this->assertCount(0, $resubscribed);

		$map->set(['article' => true, 'mention' => false]);
		$this->assertEquals(
			[new EmailUnsubscribedEvent([$this->firstEmail], $section->getCategory('mention'))],
			$unsubscribed->exchangeArray([]),
		);
		$this->assertEquals([new EmailResubscribedEvent($this->firstEmail, $section)], $resubscribed->exchangeArray([]));

		$map->set(['article' => false]);
		$this->assertEquals(
			[new EmailUnsubscribedEvent([$this->firstEmail], $section->getGlobalCategory())],
			$unsubscribed->exchangeArray([]),
		);

		$map->set([]);
		$this->assertSame([0, 0], [count($unsubscribed), count($resubscribed)]);
	}

	public function testMapOfSectionWithoutCategoriesDispatchesWhatChanged(): void
	{
		$this->sections->add(new SectionBlueprint('news'));
		$unsubscribed = $this->recordEvents(EmailUnsubscribedEvent::class);
		$resubscribed = $this->recordEvents(EmailResubscribedEvent::class);
		$map = $this->manager->createSectionSubscriptionMap('news', $this->firstEmail);

		$map->set([SectionCategory::Global => false]);
		$this->assertSame([1, 0], [count($unsubscribed), count($resubscribed)]);
		$this->sendingIsForbidden($this->firstEmail, 'news');

		$map->set([SectionCategory::Global => true]);
		$this->assertSame([1, 1], [count($unsubscribed), count($resubscribed)]);
		$this->sendingIsAllowed($this->firstEmail, 'news');
	}

	public function testUnsubscribeDispatchesEvent(): void
	{
		$events = $this->recordEvents(EmailUnsubscribedEvent::class);

		$this->manager->unsubscribe([$this->firstEmail, $this->secondEmail], 'notifications', 'article');
		$this->manager->unsubscribe([], 'notifications');
		$this->manager->unsubscribe($this->firstEmail, Section::Essential);
		$this->manager->inactive($this->firstEmail, 'notifications');

		$this->assertEquals([
			new EmailUnsubscribedEvent([$this->firstEmail, $this->secondEmail], $this->sections->getCategory('notifications', 'article')),
		], $events->getArrayCopy());
	}

	public function testSuspensionSaysItsReason(): void
	{
		$events = $this->recordEvents(EmailSuspendedEvent::class);

		$this->manager->hardBounce($this->firstEmail);
		$this->manager->spamComplaint([$this->firstEmail, $this->secondEmail]);
		$this->manager->softBounce($this->thirdEmail);
		$this->manager->softBounce($this->thirdEmail);
		$this->manager->softBounce($this->thirdEmail);

		$this->assertEquals([
			new EmailSuspendedEvent([$this->firstEmail], SuspensionType::HardBounce),
			new EmailSuspendedEvent([$this->firstEmail, $this->secondEmail], SuspensionType::SpamComplaint),
			new EmailSuspendedEvent([$this->thirdEmail], SuspensionType::SoftBounce),
		], $events->getArrayCopy());
	}

	/**
	 * @param class-string $className
	 * @return ArrayObject<int, object> Filled as the events come.
	 */
	private function recordEvents(string $className): ArrayObject
	{
		$events = new ArrayObject();

		$this->dispatcher->addListener($className, static function (object $event) use ($events): void {
			$events->append($event);
		});

		return $events;
	}

}
