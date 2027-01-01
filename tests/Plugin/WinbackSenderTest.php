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
use WebChemistry\Emails\EmailAccount;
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
use WebChemistry\Emails\Plugin\Inactivity\DefaultWinbackMessageFactory;
use WebChemistry\Emails\Plugin\Inactivity\InactivityConfig;
use WebChemistry\Emails\Plugin\Inactivity\Winback;
use WebChemistry\Emails\Plugin\Inactivity\WinbackMessageFactory;
use WebChemistry\Emails\Plugin\Inactivity\WinbackSender;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\Section\SectionCategory;

final class WinbackSenderTest extends TestCase
{

	use EmailManagerEnvironment;

	private InMemoryAdapter $adapter;

	private WinbackSender $sender;

	protected function setUp(): void
	{
		$this->sections->add(new SectionBlueprint('news', ['daily', 'weekly'], unsubscribeAllCategories: false, configs: [
			new InactivityConfig(3, [
				new Winback(0, 'Notice', '<a href="{resubscribeLink}">Turn on</a>', 'Turn on: {resubscribeLink}'),
				new Winback(14, 'Reminder', 'Body'),
				new Winback(28, 'Last', 'Body'),
			]),
		]));

		$this->adapter = new InMemoryAdapter();
		$this->sender = $this->createSender($this->adapter);
	}

	public function testRecipientOverTheLimitIsUnsubscribedAndToldSo(): void
	{
		$mailer = new ManagedMailer($this->adapter, $this->manager);
		$message = new HtmlMessage('Body', 'News', new EmailAccount('sender@example.com'));

		for ($i = 1; $i <= 3; $i++) {
			$mailer->send([$this->firstEmailAccount], $message, 'news');
			$this->assertSame(0, $this->sender->send());
		}

		$mailer->send([$this->firstEmailAccount], $message, 'news');
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news'));
		$this->assertSame(1, $this->sender->send());

		$mailer->send([$this->firstEmailAccount], $message, 'news');
		$this->assertSame(['News', 'News', 'News', 'News', 'Notice'], $this->getSubjects());
	}

	public function testSeriesFollowsTheUnsubscription(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');

		$this->assertSame(['0' => 'Notice', '14' => 'Reminder', '28' => 'Last'], $this->runDaily(from: 0, to: 200));
	}

	public function testRecipientUnsubscribedLongAgoGetsTheSeriesFromTheStartAndWithItsGaps(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');

		$this->assertSame(['120' => 'Notice', '134' => 'Reminder', '148' => 'Last'], $this->runDaily(from: 120, to: 300));
	}

	public function testLateWinbackPostponesTheNextOne(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->assertSame(['0' => 'Notice'], $this->runDaily(from: 0, to: 0));

		$this->assertSame(['20' => 'Reminder', '34' => 'Last'], $this->runDaily(from: 20, to: 100));
	}

	public function testRunEarlierInTheDayDoesNotSkipADay(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->moveTo(0, '10:00:30');
		$this->assertSame(1, $this->sender->send());

		$this->moveTo(13, '23:59:59');
		$this->assertSame(0, $this->sender->send());

		$this->moveTo(14, '00:00:00');
		$this->assertSame(1, $this->sender->send());
	}

	public function testLinkEndsTheSeriesAndTheNextOneStartsAgain(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->assertSame(['0' => 'Notice'], $this->runDaily(from: 0, to: 5));

		$this->clickResubscribeLink($this->firstEmail);
		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news'));
		$this->assertSame([], $this->runDaily(from: 6, to: 40));

		$this->moveTo(40);
		$this->manager->inactive($this->firstEmail, 'news');
		$this->assertSame(['40' => 'Notice', '54' => 'Reminder', '68' => 'Last'], $this->runDaily(from: 40, to: 100));
	}

	public function testOpenIsNotConsent(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->sender->send();

		$this->manager->emailOpened($this->firstEmail, 'news');

		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news'));
		$this->assertSame(['14' => 'Reminder'], $this->runDaily(from: 1, to: 14));
	}

	public function testOwnDecisionEndsTheSeries(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->sender->send();

		$this->manager->unsubscribe($this->firstEmail, 'news');

		$this->assertSame([], $this->runDaily(from: 1, to: 50));
	}

	public function testWritesOnlyToThoseUnsubscribedForInactivity(): void
	{
		$this->manager->unsubscribe('left@example.com', 'news');
		$this->manager->unsubscribe('category@example.com', 'news', 'daily');
		$this->manager->inactive(['suspended@example.com', 'inactive@example.com'], 'news');
		$this->manager->hardBounce('suspended@example.com');

		$this->assertSame(1, $this->sender->send());
		$this->assertSame(['inactive@example.com'], $this->getRecipients());
	}

	public function testMessage(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->sender->send();

		$sent = $this->adapter->getSent()[0];
		$message = $sent->message;

		$this->assertInstanceOf(HtmlMessage::class, $message);
		$this->assertSame($this->firstEmail, $sent->getEmail());
		$this->assertSame('sender@example.com', $message->getSender()->email);

		$link = substr((string) $message->getText(), strlen('Turn on: '));

		$this->assertSame(['Notice', sprintf('<a href="%s">Turn on</a>', $link)], [$message->getSubject(), $message->getBody()]);
		$this->assertEquals(new DecodedResubscribeValue($this->firstEmail, 'news', SectionCategory::Global, []), $this->unsubscribeLinkGenerator->load($link));

		$this->assertSame('news', $sent->options[Mailer::SectionOption]);
		$this->assertEquals(
			new DecodedUnsubscribeValue($this->firstEmail, 'news', SectionCategory::Global, []),
			$this->unsubscribeLinkGenerator->load($sent->options[Mailer::UnsubscribeGeneratorOption]($this->firstEmail)),
		);
	}

	public function testLinkIsEscapedInHtml(): void
	{
		$message = (new DefaultWinbackMessageFactory(new EmailAccount('sender@example.com')))->create(
			new Winback(14, 'Subject', '{resubscribeLink}', '{resubscribeLink}'),
			$this->firstEmail,
			$this->sections->getSection('news'),
			'https://example.com/?a=1&r=2',
		);

		$this->assertSame(['https://example.com/?a=1&amp;r=2', 'https://example.com/?a=1&r=2'], [$message->getBody(), $message->getText()]);
	}

	public function testLinkKeepsTurnedOffCategories(): void
	{
		$this->manager->unsubscribe($this->firstEmail, 'news', 'weekly');
		$this->manager->inactive($this->firstEmail, 'news');
		$this->assertFalse($this->manager->canSend($this->firstEmail, 'news', 'daily'));

		$this->clickResubscribeLink($this->firstEmail);
		// Another click, when there is nothing to return to anymore, changes nothing either.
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

	public function testLimitLeavesTheRestForTheNextRun(): void
	{
		$this->manager->inactive(['a@example.com', 'b@example.com', 'c@example.com'], 'news');

		$this->assertSame([2, 1, 0], [$this->sender->send(2), $this->sender->send(2), $this->sender->send(2)]);
		$this->assertEqualsCanonicalizing(['a@example.com', 'b@example.com', 'c@example.com'], $this->getRecipients());
	}

	public function testLimitPrefersTheMostRecentAndCountsFailures(): void
	{
		$this->manager->inactive('old@example.com', 'news');
		$this->moveTo(100);
		$this->manager->inactive('recent@example.com', 'news');

		try {
			$this->createSender($this->createAdapterFailingOnce('recent@example.com'))->send(1);
			$this->fail('The failure was not reported.');
		} catch (PartialDeliveryException) {
			$this->assertSame([], $this->getRecipients());
		}

		$this->sender->send(1);
		$this->assertSame(['recent@example.com'], $this->getRecipients());
	}

	public function testSectionsAreIndependent(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [new Winback(5, 'Tips', 'Body')])]));
		$this->sections->add(new SectionBlueprint('plain', configs: [new InactivityConfig(60)]));
		$this->manager->inactive($this->firstEmail, 'news');
		$this->manager->inactive([$this->firstEmail, $this->secondEmail], 'tips');
		$this->manager->inactive($this->thirdEmail, 'plain');
		$this->manager->inactive($this->thirdEmail, 'section');

		$this->assertSame(['0' => 'Notice', '5' => 'Tips', '14' => 'Reminder', '28' => 'Last'], $this->runDaily(from: 0, to: 50, email: $this->firstEmail));
		$this->assertSame([$this->firstEmail, $this->secondEmail], array_values(array_unique($this->getRecipients())));
		$this->assertCount(5, $this->adapter->getSent());
	}

	public function testChangedConfigurationContinuesFromTheDaysSent(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->moveTo(10);
		$this->connection->executeStatement("UPDATE email_subscriptions SET winback_days = 10, winback_at = '2026-01-11 10:00:00'");

		$this->assertSame(['14' => 'Reminder', '28' => 'Last'], $this->runDaily(from: 10, to: 50));
	}

	public function testWinbackSentByMailgun(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');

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
		$this->assertSame(1, preg_match('/ name="v:section"\r\n(?:[^\r]+\r\n)*\r\n"news"\r\n/', $client->bodies[0]));
		$this->assertSame(1, preg_match('/<a href="([^"]+)">Turn on/', $client->bodies[0], $matches));

		$this->manager->processDecodedSubscribeValue($this->unsubscribeLinkGenerator->load(html_entity_decode($matches[1])));

		$this->assertTrue($this->manager->canSend($this->firstEmail, 'news'));
	}

	public function testFailedWinbackIsDueAgainAndDoesNotStopTheOthers(): void
	{
		$this->manager->inactive([$this->firstEmail, $this->secondEmail], 'news');
		// Late enough for the second winback, which must not go instead of the failed first one.
		$this->moveTo(120);

		try {
			$this->createSender($this->createAdapterFailingOnce($this->firstEmail))->send();
			$this->fail('The failure was not reported.');
		} catch (PartialDeliveryException $exception) {
			$this->assertSame([$this->firstEmail], array_keys($exception->failures));
		}

		$this->assertSame([$this->secondEmail], $this->getRecipients());

		$this->moveTo(121);
		$this->assertSame(1, $this->sender->send());
		$this->assertSame([$this->secondEmail, $this->firstEmail], $this->getRecipients());
		$this->assertSame(['Notice', 'Notice'], $this->getSubjects());

		$this->assertSame(['135' => 'Reminder', '149' => 'Last'], $this->runDaily(from: 122, to: 200, email: $this->firstEmail));
	}

	public function testFailedReminderKeepsTheDateOfTheNotice(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->sender->send();
		$this->moveTo(14);

		try {
			$this->createSender($this->createAdapterFailingOnce($this->firstEmail))->send();
			$this->fail('The failure was not reported.');
		} catch (PartialDeliveryException) {
			$this->assertSame(['15' => 'Reminder'], $this->runDaily(from: 15, to: 15));
		}
	}

	public function testRecipientWhoReturnsDuringTheRunGetsNothing(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(function (string $email): Message {
			$this->clickResubscribeLink($email);

			return new HtmlMessage('Body', 'Subject', new EmailAccount('sender@example.com'));
		}));

		$this->assertSame(0, $sender->send());
		$this->assertSame([], $this->adapter->getSent());
	}

	public function testRecipientWhoLeavesDuringTheRunGetsNothing(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(function (string $email): Message {
			$this->manager->unsubscribe($email, 'news');

			return new HtmlMessage('Body', 'Subject', new EmailAccount('sender@example.com'));
		}));

		$this->assertSame(0, $sender->send());
		$this->assertSame([], $this->adapter->getSent());
	}

	#[TestWith([0, 'Notice'])]
	#[TestWith([14, 'Reminder'])]
	public function testOverlappingRunsSendOnce(int $day, string $subject): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->runDaily(from: 0, to: $day - 1);
		$this->moveTo($day);
		$alreadySent = count($this->adapter->getSent());

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(function (): Message {
			$this->sender->send();

			return new HtmlMessage('Body', 'Overlapping', new EmailAccount('sender@example.com'));
		}));

		$this->assertSame(0, $sender->send());
		$this->assertSame([$subject], array_slice($this->getSubjects(), $alreadySent));
	}

	public function testApplicationBuildsMessagesByDays(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [0, 14])]));
		$this->manager->inactive([$this->firstEmail, $this->secondEmail], 'tips');

		$sender = $this->createSender($this->adapter, $this->createMessageFactory(
			fn (string $email, Winback $winback, Section $section): ?Message => $email === $this->firstEmail
				? new HtmlMessage('Body', sprintf('%s %d', $section->name, $winback->days), new EmailAccount('sender@example.com'))
				: null,
		));

		$sender->send();
		$this->moveTo(14);
		$sender->send();

		$this->assertSame(['tips 0', 'tips 14'], $this->getSubjects());
		$this->assertSame([$this->firstEmail, $this->firstEmail], $this->getRecipients());
	}

	public function testMissingSubjectIsReportedAndRecordsNothing(): void
	{
		$this->sections->add(new SectionBlueprint('tips', configs: [new InactivityConfig(60, [0])]));
		$this->manager->inactive($this->firstEmail, 'tips');

		try {
			$this->sender->send();
			$this->fail('The missing subject was not reported.');
		} catch (LogicException $exception) {
			$this->assertStringContainsString('after 0 days in section tips', $exception->getMessage());
		}

		$this->assertNull($this->connection->fetchOne('SELECT winback_days FROM email_subscriptions'));
	}

	public function testMoveCarriesTheSeries(): void
	{
		$this->manager->inactive($this->firstEmail, 'news');
		$this->sender->send();

		$this->manager->move($this->firstEmail, $this->secondEmail);

		$this->assertSame(['14' => 'Reminder', '28' => 'Last'], $this->runDaily(from: 1, to: 50, email: $this->secondEmail));
	}

	/**
	 * @param int[] $winbacks
	 */
	#[TestWith([[14, 0]])]
	#[TestWith([[14, 14]])]
	#[TestWith([[0, 0]])]
	#[TestWith([[-1]])]
	public function testRefusesDaysOutOfOrder(array $winbacks): void
	{
		$this->expectException(InvalidArgumentException::class);

		new InactivityConfig(60, $winbacks);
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
					$this->assertArrayNotHasKey($day, $subjects, 'Two winbacks in a day.');
					$subjects[$day] = $sent->message->getSubject();
				}
			}
		}

		return $subjects;
	}

	private function moveTo(int $day, string $time = '10:00:00'): void
	{
		$this->subscriptionClock->modify((new DateTimeImmutable('2026-01-01'))->modify(sprintf('+%d days', $day))->format('Y-m-d') . ' ' . $time);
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

	private function createSender(MailerAdapter $adapter, ?WinbackMessageFactory $messageFactory = null): WinbackSender
	{
		return new WinbackSender(
			$this->connectionAccessor,
			$this->sections,
			$this->suspensionModel,
			$adapter,
			$this->unsubscribeLinkGenerator,
			$messageFactory ?? new DefaultWinbackMessageFactory(new EmailAccount('sender@example.com')),
			$this->subscriptionClock,
		);
	}

	/**
	 * @param Closure(string, Winback, Section): ?Message $create
	 */
	private function createMessageFactory(Closure $create): WinbackMessageFactory
	{
		return new class ($create) implements WinbackMessageFactory {

			public function __construct(private Closure $create)
			{
			}

			public function create(Winback $winback, string $email, Section $section, string $resubscribeLink): ?Message
			{
				return ($this->create)($email, $winback, $section);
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
