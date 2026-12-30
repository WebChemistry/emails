<?php declare(strict_types = 1);

namespace Tests\Mailer;

use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\EmailManagerEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\AbstractAdapter;
use WebChemistry\Emails\Adapter\InMemoryAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Mailer\ManagedMailer;
use WebChemistry\Emails\Message;
use WebChemistry\Emails\OperationType;
use WebChemistry\Emails\Section\Section;

final class ManagedMailerTest extends TestCase
{

	use EmailManagerEnvironment;

	private InMemoryAdapter $adapter;

	protected function setUp(): void
	{
		$this->adapter = new InMemoryAdapter();
	}

	public function testSendsUnderTheSectionAndCountsTheMessage(): void
	{
		$this->createMailer()->send([$this->firstEmailAccount], $this->createMessage(), 'notifications', 'article');

		$sent = $this->adapter->getSent();

		$this->assertCount(1, $sent);
		$this->assertSame($this->firstEmail, $sent[0]->getEmail());
		$this->assertSame('notifications', $sent[0]->options[Mailer::SectionOption]);
		$this->assertSame('article', $sent[0]->options[Mailer::CategoryOption]);
		$this->assertSame(1, $this->countInactivity($this->firstEmail));
	}

	public function testSkipsUnsubscribedAndSuspendedRecipients(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');
		$this->manager->hardBounce($this->secondEmail);

		$this->createMailer()->send(
			[$this->firstEmailAccount, $this->secondEmailAccount, $this->thirdEmailAccount],
			$this->createMessage(),
			'notifications',
		);

		$this->assertSame([$this->thirdEmail], $this->getSentEmails());
		$this->assertSame(0, $this->countInactivity($this->firstEmail));
	}

	public function testDoesNotCallTheAdapterWhenNobodyIsLeft(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');

		$adapter = $this->createMock(AbstractAdapter::class);
		$adapter->expects($this->never())->method('send');

		(new ManagedMailer($adapter, $this->manager))->send([$this->firstEmailAccount], $this->createMessage(), 'notifications');
	}

	public function testRecipientListedTwiceIsSkippedTwice(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');

		$this->createMailer()->send(
			[$this->firstEmailAccount, new EmailAccount($this->firstEmail, 'Again'), $this->secondEmailAccount],
			$this->createMessage(),
			'notifications',
		);

		$this->assertSame([$this->secondEmail], $this->getSentEmails());
	}

	public function testMailerAgreesWithCanSendOnLetterCase(): void
	{
		$email = 'Jan@Example.com';

		$this->manager->unsubscribe('jan@example.com', 'notifications');
		$this->createMailer()->send([new EmailAccount($email)], $this->createMessage(), 'notifications');

		// Whether the two spellings are one address is up to the collation of the database: they are for MySQL
		// and are not for SQLite. The mailer must never send where canSend() says no.
		$this->assertSame($this->manager->canSend($email, 'notifications') ? [$email] : [], $this->getSentEmails());
	}

	public function testPassesRecipientsAsAListAfterFiltering(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'notifications');

		$adapter = $this->createMock(AbstractAdapter::class);
		$adapter->expects($this->once())->method('send')->with([$this->secondEmailAccount]);

		(new ManagedMailer($adapter, $this->manager))->send(
			[$this->firstEmailAccount, $this->secondEmailAccount],
			$this->createMessage(),
			'notifications',
		);
	}

	public function testOffersUnsubscribeLinkOnlyWhereItWorks(): void
	{
		$mailer = new ManagedMailer($this->adapter, $this->manager, $this->unsubscribeLinkGenerator);

		$mailer->send([$this->firstEmailAccount], $this->createMessage(), 'notifications', 'article');
		$mailer->send([$this->firstEmailAccount], $this->createMessage(), Section::Essential);

		[$notification, $essential] = $this->adapter->getSent();
		$link = $notification->options[Mailer::UnsubscribeGeneratorOption]($this->firstEmail);

		$this->manager->processDecodedSubscribeValue($this->unsubscribeLinkGenerator->load($link));

		$this->assertFalse($this->manager->canSend($this->firstEmail, 'notifications', 'article'));
		$this->assertTrue($this->manager->canSend($this->firstEmail, 'notifications', 'comment'));
		$this->assertArrayNotHasKey(Mailer::UnsubscribeGeneratorOption, $essential->options);
	}

	public function testCountsTheMessageOnlyForThoseWhoGotIt(): void
	{
		$exception = new PartialDeliveryException([$this->firstEmail => new MailerException('Refused.')]);

		try {
			$this->createFailingMailer($exception)->send(
				[$this->firstEmailAccount, $this->secondEmailAccount],
				$this->createMessage(),
				'notifications',
			);

			$this->fail('The failure must be reported.');
		} catch (PartialDeliveryException $caught) {
			$this->assertSame($exception, $caught);
		}

		$this->assertSame(0, $this->countInactivity($this->firstEmail));
		$this->assertSame(1, $this->countInactivity($this->secondEmail));
	}

	public function testDoesNotCountTheMessageWhenSendingFails(): void
	{
		try {
			$this->createFailingMailer(new RuntimeException('Down.'))->send([$this->firstEmailAccount], $this->createMessage(), 'notifications');

			$this->fail('The failure must be reported.');
		} catch (RuntimeException $exception) {
			$this->assertSame('Down.', $exception->getMessage());
		}

		$this->assertSame(0, $this->countInactivity($this->firstEmail));
	}

	#[TestWith([OperationType::Insert])]
	#[TestWith([OperationType::Update])]
	public function testOperatePassesEverythingToTheAdapter(OperationType $type): void
	{
		$adapter = $this->createMock(AbstractAdapter::class);
		$adapter->expects($this->once())->method('operate')->with([$this->firstEmailAccount], ['group'], $type, ['key' => 'value']);

		(new ManagedMailer($adapter, $this->manager))->operate([$this->firstEmailAccount], ['group'], $type, ['key' => 'value']);
	}

	private function createMailer(): ManagedMailer
	{
		return new ManagedMailer($this->adapter, $this->manager);
	}

	private function createFailingMailer(RuntimeException $exception): ManagedMailer
	{
		return new ManagedMailer(new readonly class ($exception) extends AbstractAdapter {

			public function __construct(
				private RuntimeException $exception,
			)
			{
			}

			public function send(array $recipients, Message $message, array $options = []): void
			{
				throw $this->exception;
			}

		}, $this->manager);
	}

	private function createMessage(): HtmlMessage
	{
		return new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com'));
	}

	private function countInactivity(string $email): int
	{
		return $this->inactivityPlugin->getCount($email, $this->sections->getSection('notifications'));
	}

	/**
	 * @return list<string>
	 */
	private function getSentEmails(): array
	{
		return array_map(static fn ($sent): string => $sent->getEmail(), array_values($this->adapter->getSent()));
	}

}
