<?php declare(strict_types = 1);

namespace Tests\Adapter;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Mailgun\Exception as MailgunException;
use Mailgun\HttpClient\HttpClientConfigurator;
use Mailgun\Mailgun;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\MailgunAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\EmailAttachment;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\TemplateMessage;

final class MailgunAdapterTest extends TestCase implements ClientInterface
{

	/** @var list<RequestInterface> None of them leaves the process. */
	private array $requests = [];

	private int $statusCode = 200;

	public function sendRequest(RequestInterface $request): ResponseInterface
	{
		$this->requests[] = $request;

		return new Response($this->statusCode, ['Content-Type' => 'application/json'], '{"id":"<id@example.com>","message":"Queued"}');
	}

	public function testSendsTheMessage(): void
	{
		$message = $this->createMessage()->withReplyTo(new EmailAccount('reply@example.com', 'Reply'));

		$this->createAdapter()->send([$this->firstEmailAccount, $this->secondEmailAccount], $message);

		$this->assertCount(1, $this->requests);
		$this->assertStringEndsWith('/v3/mg.example.com/messages', $this->requests[0]->getUri()->getPath());

		$fields = $this->readFields(0);

		$this->assertSame(['"Sender" <sender@example.com>'], $fields['from']);
		$this->assertSame(['"Reply" <reply@example.com>'], $fields['h:reply-to']);
		$this->assertSame(['Subject'], $fields['subject']);
		$this->assertSame(['<p>Content</p>'], $fields['html']);
		$this->assertSame([$this->firstEmail, $this->secondEmail], $fields['to']);
		$this->assertArrayNotHasKey('text', $fields);
		$this->assertArrayNotHasKey('h:List-Unsubscribe', $fields);
		$this->assertArrayNotHasKey('v:section', $fields);
	}

	public function testSendsTheSectionQuotedAsTheSdkEncodesIt(): void
	{
		$this->createAdapter()->send([$this->firstEmailAccount], $this->createMessage(), [Mailer::SectionOption => 'news']);

		$this->assertSame(['"news"'], $this->readFields(0)['v:section']);
	}

	public function testSendsTextAlongWithHtml(): void
	{
		$this->createAdapter()->send([$this->firstEmailAccount], $this->createMessage()->withText('Příliš žluťoučký'));

		$fields = $this->readFields(0);

		$this->assertSame([['<p>Content</p>'], ['Příliš žluťoučký']], [$fields['html'], $fields['text']]);
	}

	public function testSendsAttachments(): void
	{
		$message = $this->createMessage()
			->withAttachment(new EmailAttachment('faktura č. 1.pdf', 'pdf-bytes', 'application/pdf'))
			->withAttachment(new EmailAttachment('2026/12.pdf', 'other-bytes', 'application/pdf'));

		$this->createAdapter()->send([$this->firstEmailAccount], $message);

		$body = (string) $this->requests[0]->getBody();

		$this->assertSame(['pdf-bytes', 'other-bytes'], $this->readFields(0)['attachment']);
		$this->assertStringContainsString('filename="faktura č. 1.pdf"', $body);
		$this->assertStringContainsString('filename="2026-12.pdf"', $body);
	}

	public function testEveryBatchCarriesTheUnsubscribeHeadersAndAttachments(): void
	{
		$recipients = array_map(
			static fn (int $number): EmailAccount => new EmailAccount(sprintf('recipient%d@example.com', $number)),
			range(1, 1001),
		);

		$this->createAdapter()->send(
			$recipients,
			$this->createMessage()->withAttachment(new EmailAttachment('notes.txt', 'bytes', 'text/plain')),
			[Mailer::UnsubscribeGeneratorOption => static fn (string $email): string => sprintf('https://example.com/?u=%s', $email)],
		);

		$this->assertCount(2, $this->requests);

		foreach ([1000, 1] as $batch => $recipientCount) {
			$fields = $this->readFields($batch);

			$this->assertCount($recipientCount, $fields['to']);
			$this->assertSame(['<%recipient.unsubscribe_link%>'], $fields['h:List-Unsubscribe']);
			$this->assertSame(['List-Unsubscribe=One-Click'], $fields['h:List-Unsubscribe-Post']);
			$this->assertSame(['bytes'], $fields['attachment']);

			/** @var array<string, array<string, string>> $variables */
			$variables = json_decode($fields['recipient-variables'][0], true, flags: JSON_THROW_ON_ERROR);

			foreach ($fields['to'] as $email) {
				$this->assertSame(sprintf('https://example.com/?u=%s', $email), $variables[$email]['unsubscribe_link']);
			}
		}
	}

	#[TestWith([401])]
	#[TestWith([500])]
	public function testReportsErrorAsDocumented(int $statusCode): void
	{
		$this->statusCode = $statusCode;

		try {
			$this->createAdapter()->send([$this->firstEmailAccount], $this->createMessage());

			$this->fail('The error must be reported.');
		} catch (MailerException $exception) {
			$this->assertInstanceOf(MailgunException::class, $exception->getPrevious());
		}
	}

	public function testRejectsOtherThanHtmlMessage(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(HtmlMessage::class);

		$this->createAdapter()->send([$this->firstEmailAccount], new TemplateMessage('welcome'));
	}

	private function createMessage(): HtmlMessage
	{
		return new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com', 'Sender'));
	}

	private function createAdapter(): MailgunAdapter
	{
		$configurator = (new HttpClientConfigurator())->setApiKey('key')->setHttpClient($this);

		return new MailgunAdapter('key', 'mg.example.com', client: new Mailgun($configurator));
	}

	/**
	 * The values of the multipart fields of a request by their name.
	 *
	 * @return array<string, list<string>>
	 */
	private function readFields(int $index): array
	{
		$request = $this->requests[$index];

		$this->assertSame(1, preg_match('/boundary="?([^";]+)/', $request->getHeaderLine('Content-Type'), $matches));

		$fields = [];

		foreach (explode(sprintf('--%s', $matches[1]), (string) $request->getBody()) as $part) {
			if (preg_match('/^\r\n(.*?)\r\n\r\n(.*)\r\n$/s', $part, $partMatches) === 1 && preg_match('/ name="([^"]+)"/', $partMatches[1], $nameMatches) === 1) {
				$fields[$nameMatches[1]][] = $partMatches[2];
			}
		}

		return $fields;
	}

}
