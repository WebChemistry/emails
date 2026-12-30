<?php declare(strict_types = 1);

namespace Tests\Plugin;

use Closure;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use LogicException;
use Mailgun\HttpClient\HttpClientConfigurator;
use Mailgun\Mailgun;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\EmailManagerEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\InMemory\InMemorySentEmail;
use WebChemistry\Emails\Adapter\InMemoryAdapter;
use WebChemistry\Emails\Adapter\MailgunAdapter;
use WebChemistry\Emails\Adapter\Webhook\MailgunWebhookProcessor;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Event\InactiveEmailsEvent;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Link\DecodedResubscribeValue;
use WebChemistry\Emails\Link\DecodedUnsubscribeValue;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Mailer\ManagedMailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Message;
use WebChemistry\Emails\OperationType;
use WebChemistry\Emails\Plugin\Inactivity\DefaultReengagementMessageFactory;
use WebChemistry\Emails\Plugin\Inactivity\InactivityConfig;
use WebChemistry\Emails\Plugin\Inactivity\Reengagement;
use WebChemistry\Emails\Plugin\Inactivity\ReengagementMessageFactory;
use WebChemistry\Emails\Plugin\Inactivity\ReengagementSender;
use WebChemistry\Emails\Plugin\LastSent\LastSentConfig;
use WebChemistry\Emails\Plugin\LastSent\LastSentPlugin;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\StringEmailRegistry;
use WebChemistry\Emails\Webhook\WebhookRequest;
use WebChemistry\Emails\Webhook\WebhookResult;

final class ReengagementSenderTest extends TestCase
{

	use EmailManagerEnvironment;

	private InMemoryAdapter $adapter;

	private ReengagementSender $sender;

	protected function setUp(): void
	{
		$this->sections->add(new SectionBlueprint('news', ['daily', 'weekly'], unsubscribeAllCategories: false, configs: [
			new InactivityConfig(3, [
				new Reengagement(14, 'First', '<a href="{resubscribeLink}">Stay</a>', 'Stay: {resubscribeLink}'),
				new Reengagement(28, 'Second', 'Last call'),
			], graceDays: 7),
			new LastSentConfig('8 hours'),
		]));

		$this->adapter = new InMemoryAdapter();
		$this->sender = $this->createSender($this->adapter);
	}

	public function testRecipientInactiveForLongGetsTheSeriesFromTheStartAndWithItsGaps(): void
	{
		$this->receiveNews($this->firstEmail);

		$this->assertSame(['120' => 'First', '134' => 'Second'], $this->runDaily(from: 120, to: 200));
	}

	public function testSeriesFollowsTheDaysOfInactivity(): void
	{
		$this->receiveNews($this->firstEmail);

		$this->assertSame(['14' => 'First', '28' => 'Second'], $this->runDaily(from: 0, to: 100));
	}

	public function testLateReengagementPostponesTheNextOne(): void
	{
		$this->receiveNews($this->firstEmail);

		$this->assertSame(['20' => 'First', '34' => 'Second'], $this->runDaily(from: 20, to: 100));
	}

	public function testRunEarlierInTheDayDoesNotSkipADay(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->moveTo(14, '10:00:30');
		$this->assertSame(1, $this->sender->send());

		$this->moveTo(27, '23:59:59');
		$this->assertSame(0, $this->sender->send());

		$this->moveTo(28, '09:59:00');
		$this->assertSame(1, $this->sender->send());
	}

	public function testActivityEndsTheSeriesAndTheNextOneStartsAgain(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->assertSame(['14' => 'First'], $this->runDaily(from: 0, to: 15));

		$this->manager->emailOpened($this->firstEmail, 'news');
		$this->assertSame([], $this->runDaily(from: 16, to: 40));

		$this->moveTo(40);
		$this->receiveNews($this->firstEmail);
		$this->assertSame(['54' => 'First', '68' => 'Second'], $this->runDaily(from: 40, to: 100));
	}

	public function testLaterMessagesDoNotProlongInactivity(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->moveTo(13);
		$this->receiveNews($this->firstEmail);

		$this->assertSame(['14' => 'First'], $this->runDaily(from: 13, to: 14));
	}

	public function testCounterFromBeforeTheUpgradeStartsWithTheNextMessage(): void
	{
		$this->connection->insert('email_inactivity_counters', ['email' => $this->firstEmail, 'section' => 'news', 'counter' => 2]);
		$this->assertSame([], $this->runDaily(from: 0, to: 50));

		$this->moveTo(50);
		$this->receiveNews($this->firstEmail);

		$this->assertSame(['64' => 'First', '78' => 'Second'], $this->runDaily(from: 50, to: 100));
	}

	public function testMessage(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->moveTo(14);
		$this->sender->send();

		$sent = $this->adapter->getSent()[0];
		$message = $sent->message;
		$this->assertInstanceOf(HtmlMessage::class, $message);
		$this->assertSame($this->firstEmail, $sent->getEmail());
		$this->assertSame('sender@example.com', $message->getSender()->email);

		$link = substr((string) $message->getText(), strlen('Stay: '));

		$this->assertSame(['First', sprintf('<a href="%s">Stay</a>', $link)], [$message->getSubject(), $message->getBody()]);
		$this->assertEquals(new DecodedResubscribeValue($this->firstEmail, 'news', SectionCategory::Global, []), $this->unsubscribeLinkGenerator->load($link));

		// The section lets the webhook count an open of the message, the generator adds the unsubscribe header.
		$this->assertSame('news', $sent->options[Mailer::SectionOption]);
		$this->assertEquals(
			new DecodedUnsubscribeValue($this->firstEmail, 'news', SectionCategory::Global, []),
			$this->unsubscribeLinkGenerator->load($sent->options[Mailer::UnsubscribeGeneratorOption]($this->firstEmail)),
		);
	}

	public function testLinkEscapesForHtml(): void
	{
		$message = (new DefaultReengagementMessageFactory(new EmailAccount('sender@example.com')))->create(
			new Reengagement(14, 'Subject', '{resubscribeLink}', '{resubscribeLink}'),
			$this->firstEmail,
			$this->sections->getSection('news'),
			'https://example.com/?a=1&r=2',
		);

		$this->assertSame(['https://example.com/?a=1&amp;r=2', 'https://example.com/?a=1&r=2'], [$message->getBody(), $message->getText()]);
	}

	public function testLinkConfirmsInterestAndKeepsTurnedOffCategories(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'news', 'weekly');
		$this->receiveNews($this->firstEmail);

		$this->clickResubscribeLink($this->firstEmail);

		$this->assertSame([], $this->runDaily(from: 0, to: 50));
		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news', 'daily'));
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news', 'weekly'));
	}

	public function testLinkBringsBackWhoWasUnsubscribedForInactivity(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'news', 'weekly');
		$this->manager->inactive($this->firstEmail, 'news');
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news', 'daily'));

		$this->clickResubscribeLink($this->firstEmail);

		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news', 'daily'));
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news', 'weekly'));
	}

	public function testLinkBringsBackWhoLeftTheSection(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'news');

		$this->clickResubscribeLink($this->firstEmail);

		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news', 'weekly'));
	}

	public function testLeavesOutWhoDoesNotWantOrCannotGetMessages(): void
	{
		$emails = ['left@example.com', 'categories@example.com', 'suspended@example.com', 'subscribed@example.com'];

		// Written after the counters, as if it had happened before the plugin learned to react to it.
		$this->receiveNews($emails);
		$counters = $this->connection->fetchAllAssociative('SELECT * FROM email_inactivity_counters');
		$this->manager->unsubscribe('left@example.com', 'news');
		$this->manager->unsubscribe('categories@example.com', 'news', 'daily');
		$this->manager->unsubscribe('categories@example.com', 'news', 'weekly');
		$this->manager->hardBounce('suspended@example.com');
		$this->connection->executeStatement('DELETE FROM email_inactivity_counters');

		foreach ($counters as $counter) {
			$this->connection->insert('email_inactivity_counters', $counter);
		}

		$this->moveTo(14);

		$this->assertSame(1, $this->sender->send());
		$this->assertSame(['subscribed@example.com'], $this->getRecipients());
	}

	public function testChangeOfSubscriptionIsActivity(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->manager->unsubscribe($this->firstEmail, 'news', 'weekly');

		$this->assertSame([], $this->runDaily(from: 0, to: 50));
	}

	public function testRecentMessageDoesNotStopReengagement(): void
	{
		$this->dispatcher->addSubscriber(new LastSentPlugin($this->connectionAccessor, $this->inactivityClock));
		$mailer = new ManagedMailer($this->adapter, $this->manager);
		$message = new HtmlMessage('Body', 'News', new EmailAccount('sender@example.com'));

		$mailer->send([$this->firstEmailAccount], $message, 'news');
		$this->moveTo(14);
		$mailer->send([$this->firstEmailAccount], $message, 'news');
		$mailer->send([$this->firstEmailAccount], $message, 'news');
		$this->sender->send();

		$this->assertSame(['News', 'News', 'First'], $this->getSubjects());
		$this->assertSame(2, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('news')));
	}

	public function testLimitLeavesTheRestForTheNextRun(): void
	{
		$this->receiveNews(['a@example.com', 'b@example.com', 'c@example.com']);
		$this->moveTo(14);

		$this->assertSame([2, 1, 0], [$this->sender->send(2), $this->sender->send(2), $this->sender->send(2)]);
		$this->assertEqualsCanonicalizing(['a@example.com', 'b@example.com', 'c@example.com'], $this->getRecipients());
	}

	public function testLimitPrefersTheLongestInactiveAndCountsFailures(): void
	{
		$this->moveTo(1);
		$this->receiveNews('a@example.com');
		$this->moveTo(0);
		$this->receiveNews('b@example.com');
		$this->moveTo(20);

		try {
			$this->createSender($this->createAdapterFailingOnce('b@example.com'))->send(1);
			$this->fail('The failure was not reported.');
		} catch (PartialDeliveryException) {
			$this->assertSame([], $this->getRecipients());
		}

		$this->sender->send(1);
		$this->assertSame(['b@example.com'], $this->getRecipients());
	}

	public function testSectionsAreIndependent(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [new Reengagement(5, 'Tips', 'Body')])]));
		$this->sections->add(new SectionBlueprint('plain', configs: [new InactivityConfig(60)]));
		$this->receiveNews($this->firstEmail);
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail, $this->secondEmail]), 'tips');
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->thirdEmail]), 'plain');

		$this->assertSame(['5' => 'Tips', '14' => 'First'], $this->runDaily(from: 0, to: 20, email: $this->firstEmail));
		$this->assertSame(['28' => 'Second'], $this->runDaily(from: 21, to: 50, email: $this->firstEmail));
		$this->assertSame([$this->firstEmail, $this->secondEmail], array_values(array_unique($this->getRecipients())));
	}

	public function testSectionNobodyCanLeaveHasNoReengagements(): void
	{
		$this->sections->add(new SectionBlueprint('invoices', unsubscribable: false, configs: [new InactivityConfig(60, [new Reengagement(5, 'Invoices', 'Body')])]));
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'invoices');

		$this->assertSame([], $this->runDaily(from: 0, to: 20));
	}

	public function testClickInReengagementSentByMailgunEndsItsSeriesOnly(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [new Reengagement(100, 'Tips', 'Body')])]));
		$this->receiveNews($this->firstEmail);
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'tips');
		$this->moveTo(14);

		$client = new class implements ClientInterface {

			/** @var string[] */
			public array $bodies = [];

			public function sendRequest(RequestInterface $request): ResponseInterface
			{
				$this->bodies[] = (string) $request->getBody();

				return new Response(200, ['Content-Type' => 'application/json'], '{"id": "id", "message": "Queued"}');
			}

		};
		$configurator = (new HttpClientConfigurator())->setApiKey('key')->setHttpClient($client);

		$this->assertSame(1, $this->createSender(new MailgunAdapter('key', 'mg.example.com', client: new Mailgun($configurator)))->send());
		$this->assertCount(1, $client->bodies);
		$this->assertStringContainsString('List-Unsubscribe', $client->bodies[0]);
		$this->assertSame(1, preg_match('/ name="v:section"\r\n(?:[^\r]+\r\n)*\r\n(.*?)\r\n/', $client->bodies[0], $matches));

		$result = (new MailgunWebhookProcessor('secret'))->process($this->manager, new WebhookRequest('POST', json_encode([
			'signature' => ['token' => 'token', 'timestamp' => '1', 'signature' => hash_hmac('sha256', '1token', 'secret')],
			'event-data' => ['event' => 'clicked', 'recipient' => $this->firstEmail, 'user-variables' => ['section' => $matches[1]]],
		], JSON_THROW_ON_ERROR)), 'tips');

		$this->assertSame(WebhookResult::Success, $result);
		$this->assertSame(0, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('news')));
		$this->assertSame(1, $this->inactivityPlugin->getCount($this->firstEmail, $this->sections->getSection('tips')));
	}

	public function testFailedReengagementIsDueAgainAndDoesNotStopTheOthers(): void
	{
		$this->receiveNews([$this->firstEmail, $this->secondEmail]);
		// Late enough for the second message, which must not go instead of the failed first one.
		$this->moveTo(120);
		$failingSender = $this->createSender($this->createAdapterFailingOnce($this->firstEmail));

		try {
			$failingSender->send();
			$this->fail('The failure was not reported.');
		} catch (PartialDeliveryException $exception) {
			$this->assertSame([$this->firstEmail], array_keys($exception->failures));
		}

		$this->assertSame([$this->secondEmail], $this->getRecipients());

		$this->assertSame(1, $this->sender->send());
		$this->assertSame([$this->secondEmail, $this->firstEmail], $this->getRecipients());

		$this->assertSame(['First', 'First'], $this->getSubjects());
		$this->assertSame(['134' => 'Second'], $this->runDaily(from: 121, to: 200, email: $this->firstEmail));
	}

	public function testRecipientActiveDuringTheRunGetsNothing(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->moveTo(14);

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(function (string $email): Message {
			$this->manager->emailOpened($email, 'news');
			$this->receiveNews($email);

			return new HtmlMessage('Body', 'Subject', new EmailAccount('sender@example.com'));
		}));

		$this->assertSame(0, $sender->send());
		$this->assertSame([], $this->adapter->getSent());
	}

	public function testOverlappingRunsSendOnce(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->moveTo(14);

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(function (): Message {
			$this->sender->send();

			return new HtmlMessage('Body', 'Overlapping', new EmailAccount('sender@example.com'));
		}));

		$this->assertSame(0, $sender->send());
		$this->assertSame(['First'], $this->getSubjects());
	}

	public function testApplicationBuildsMessagesByDays(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [14, 28])]));
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail, $this->secondEmail]), 'tips');

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(
			fn (string $email, Reengagement $reengagement, Section $section): ?Message => $email === $this->firstEmail
				? new HtmlMessage('Body', sprintf('%s %d', $section->name, $reengagement->days), new EmailAccount('sender@example.com'))
				: null,
		));

		$this->moveTo(14);
		$sender->send();
		$this->moveTo(28);
		$sender->send();

		$this->assertSame(['tips 14', 'tips 28'], $this->getSubjects());
		$this->assertSame([$this->firstEmail, $this->firstEmail], $this->getRecipients());
	}

	public function testMissingSubjectIsReportedAndRecordsNothing(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [14])]));
		$this->manager->afterEmailSent(new StringEmailRegistry([$this->firstEmail]), 'tips');
		$this->moveTo(14);

		try {
			$this->sender->send();
			$this->fail('The missing subject was not reported.');
		} catch (LogicException $exception) {
			$this->assertStringContainsString('after 14 days in section tips', $exception->getMessage());
		}

		$this->assertSame(0, (int) $this->connection->fetchOne('SELECT reengagement_days FROM email_inactivity_counters'));
	}

	public function testNobodyIsUnsubscribedBeforeTheLastReengagementAndItsGracePeriod(): void
	{
		$unsubscribedOn = null;
		$this->dispatcher->addListener(InactiveEmailsEvent::class, function () use (&$unsubscribedOn): void {
			$unsubscribedOn ??= $this->getDay();
		});

		for ($day = 0; $day <= 60 && $unsubscribedOn === null; $day++) {
			$this->moveTo($day);
			$this->receiveNews($this->firstEmail);
			$this->sender->send();
		}

		$this->assertSame(['First', 'Second'], $this->getSubjects());
		$this->assertSame(28 + 7, $unsubscribedOn);
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news'));
	}

	public function testReengagementsAloneDoNotUnsubscribe(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->runDaily(from: 0, to: 100);

		$this->moveTo(101);
		$this->receiveNews($this->firstEmail);

		// Two unread messages are still within the limit of three.
		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news'));
	}

	public function testMoveCarriesTheSeries(): void
	{
		$this->receiveNews($this->firstEmail);
		$this->runDaily(from: 0, to: 14);

		$this->manager->move($this->firstEmail, $this->secondEmail);

		$this->assertSame(['28' => 'Second'], $this->runDaily(from: 15, to: 50, email: $this->secondEmail));
	}

	/**
	 * @param int[] $reengagements
	 */
	#[TestWith([[28, 14]])]
	#[TestWith([[14, 14]])]
	#[TestWith([[0]])]
	#[TestWith([[-1]])]
	public function testRefusesDaysOutOfOrder(array $reengagements): void
	{
		$this->expectException(InvalidArgumentException::class);

		new InactivityConfig(60, $reengagements);
	}

	/**
	 * @return array<int, string> Subjects of the sent messages by the day.
	 */
	private function runDaily(int $from, int $to, ?string $email = null): array
	{
		$subjects = [];

		for ($day = $from; $day <= $to; $day++) {
			$this->moveTo($day);

			$alreadySent = count($this->adapter->getSent());
			$this->sender->send();

			foreach (array_slice($this->adapter->getSent(), $alreadySent) as $sent) {
				if ($email === null || $sent->getEmail() === $email) {
					$this->assertArrayNotHasKey($day, $subjects, 'Two reengagements in a day.');
					$subjects[$day] = $sent->message->getSubject();
				}
			}
		}

		return $subjects;
	}

	private function moveTo(int $day, string $time = '10:00:00'): void
	{
		$this->inactivityClock->modify((new DateTimeImmutable('2026-01-01'))->modify(sprintf('+%d days', $day))->format('Y-m-d') . ' ' . $time);
	}

	private function getDay(): int
	{
		return (int) (new DateTimeImmutable('2026-01-01 10:00:00'))->diff($this->inactivityClock->now())->days;
	}

	/**
	 * @param string|string[] $emails
	 */
	private function receiveNews(string|array $emails): void
	{
		$this->manager->afterEmailSent(new StringEmailRegistry((array) $emails), 'news');
	}

	private function clickResubscribeLink(string $email): void
	{
		$this->manager->processDecodedSubscribeValue(
			$this->unsubscribeLinkGenerator->load((string) $this->unsubscribeLinkGenerator->resubscribe($email, 'news')),
		);
	}

	/**
	 * @return string[]
	 */
	private function getRecipients(): array
	{
		return array_map(fn (InMemorySentEmail $sent): string => $sent->getEmail(), $this->adapter->getSent());
	}

	/**
	 * @return array<string|null>
	 */
	private function getSubjects(): array
	{
		return array_map(fn (InMemorySentEmail $sent): ?string => $sent->message->getSubject(), $this->adapter->getSent());
	}

	private function createSender(MailerAdapter $adapter, ?ReengagementMessageFactory $messageFactory = null): ReengagementSender
	{
		return new ReengagementSender(
			$this->connectionAccessor,
			$this->manager,
			$adapter,
			$this->unsubscribeLinkGenerator,
			$messageFactory ?? new DefaultReengagementMessageFactory(new EmailAccount('sender@example.com')),
			$this->inactivityClock,
		);
	}

	/**
	 * @param Closure(string, Reengagement, Section): ?Message $create
	 */
	private function createMessageFactory(Closure $create): ReengagementMessageFactory
	{
		return new class ($create) implements ReengagementMessageFactory {

			public function __construct(private Closure $create)
			{
			}

			public function create(Reengagement $reengagement, string $email, Section $section, string $resubscribeLink): ?Message
			{
				return ($this->create)($email, $reengagement, $section);
			}

		};
	}

	private function createAdapterFailingOnce(string $failingEmail): MailerAdapter
	{
		return new class ($this->adapter, $failingEmail) implements MailerAdapter {

			public function __construct(private MailerAdapter $adapter, private ?string $failingEmail)
			{
			}

			public function send(array $recipients, Message $message, array $options = []): void
			{
				if (array_first($recipients)?->email === $this->failingEmail) {
					$this->failingEmail = null;

					throw new MailerException('Refused.');
				}

				$this->adapter->send($recipients, $message, $options);
			}

			public function operate(array $accounts, array $groups = [], OperationType $type = OperationType::Insert, array $options = []): void
			{
			}

		};
	}

}
