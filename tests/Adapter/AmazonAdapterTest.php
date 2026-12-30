<?php declare(strict_types = 1);

namespace Tests\Adapter;

use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\AmazonAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\EmailAttachment;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\TemplateMessage;

final class AmazonAdapterTest extends TestCase
{

	/** @var list<array<string, mixed>> Bodies of the requests the adapter made; none of them leaves the process. */
	private array $requests = [];

	/** @var list<string> Addresses SES refuses. */
	private array $refusedEmails = [];

	public function testSendsEachRecipientASeparateMessage(): void
	{
		// Keyed the way a registry leaves them after a recipient was filtered out.
		$this->createAdapter()->send([1 => $this->firstEmailAccount, 3 => $this->secondEmailAccount], $this->createMessage());

		$this->assertSame(
			[['ToAddresses' => [$this->firstEmail]], ['ToAddresses' => [$this->secondEmail]]],
			array_column($this->requests, 'Destination'),
		);
	}

	public function testSendsTheMessage(): void
	{
		$message = $this->createMessage()->withReplyTo(new EmailAccount('reply@example.com', 'Reply'));

		$this->createAdapter()->send([$this->firstEmailAccount], $message);

		$this->assertSame([
			[
				'FromEmailAddress' => 'Sender <sender@example.com>',
				'Destination' => ['ToAddresses' => [$this->firstEmail]],
				'ReplyToAddresses' => ['Reply <reply@example.com>'],
				'Content' => [
					'Simple' => [
						'Subject' => ['Data' => 'Subject', 'Charset' => 'UTF-8'],
						'Body' => ['Html' => ['Data' => '<p>Content</p>', 'Charset' => 'UTF-8']],
					],
				],
			],
		], $this->sortKeys($this->requests));
	}

	public function testEncodesNamesSesWouldRefuse(): void
	{
		$message = new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com', 'Novák, Jiří'));

		$this->createAdapter()->send([$this->firstEmailAccount], $message);

		$this->assertSame('=?UTF-8?B?Tm92w6FrLCBKacWZw60=?= <sender@example.com>', $this->requests[0]['FromEmailAddress']);
	}

	public function testSendsAnUnsubscribeLinkOfEachRecipient(): void
	{
		$this->createAdapter()->send([$this->firstEmailAccount, $this->secondEmailAccount], $this->createMessage(), [
			Mailer::UnsubscribeGeneratorOption => static fn (string $email): string => sprintf('https://example.com/?u=%s', $email),
		]);

		$headers = array_map(
			static fn (array $request): array => array_column($request['Content']['Simple']['Headers'], 'Value', 'Name'),
			$this->requests,
		);

		$this->assertSame([
			[
				'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
				'List-Unsubscribe' => '<https://example.com/?u=test@example.com>',
			],
			[
				'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
				'List-Unsubscribe' => '<https://example.com/?u=test2@example.com>',
			],
		], $headers);
	}

	public function testSendsTextAlongWithHtml(): void
	{
		$this->createAdapter()->send([$this->firstEmailAccount], $this->createMessage()->withText('Příliš žluťoučký'));

		$this->assertEquals([
			'Html' => ['Data' => '<p>Content</p>', 'Charset' => 'UTF-8'],
			'Text' => ['Data' => 'Příliš žluťoučký', 'Charset' => 'UTF-8'],
		], $this->requests[0]['Content']['Simple']['Body']);
	}

	public function testSendsAttachments(): void
	{
		$message = $this->createMessage()->withAttachment(new EmailAttachment('notes.txt', "text\0bytes", 'text/plain'));

		$this->createAdapter()->send([$this->firstEmailAccount], $message);

		$this->assertEquals([
			[
				'FileName' => 'notes.txt',
				'RawContent' => base64_encode("text\0bytes"),
				'ContentType' => 'text/plain',
				'ContentDisposition' => 'ATTACHMENT',
				'ContentTransferEncoding' => 'BASE64',
			],
		], $this->requests[0]['Content']['Simple']['Attachments']);
	}

	public function testOneRefusedRecipientDoesNotStopTheRest(): void
	{
		$this->refusedEmails = [$this->firstEmail];

		try {
			$this->createAdapter()->send([$this->firstEmailAccount, $this->secondEmailAccount], $this->createMessage());

			$this->fail('The failure must be reported.');
		} catch (PartialDeliveryException $exception) {
			$this->assertSame([$this->firstEmail], array_keys($exception->failures));
			$this->assertInstanceOf(AwsException::class, $exception->failures[$this->firstEmail]->getPrevious());
		}

		$this->assertCount(2, $this->requests);
	}

	public function testReportsTheOriginalErrorWhenNobodyGotTheMessage(): void
	{
		$this->refusedEmails = [$this->firstEmail, $this->secondEmail];

		try {
			$this->createAdapter()->send([$this->firstEmailAccount, $this->secondEmailAccount], $this->createMessage());

			$this->fail('The failure must be reported.');
		} catch (MailerException $exception) {
			$this->assertNotInstanceOf(PartialDeliveryException::class, $exception);
			$this->assertInstanceOf(AwsException::class, $exception->getPrevious());
		}
	}

	public function testRejectsOtherThanHtmlMessage(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(HtmlMessage::class);

		$this->createAdapter()->send([$this->firstEmailAccount], new TemplateMessage('welcome'));
	}

	public function testRejectsIncompleteCredentials(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Access Key and Secret Key must be both set or both null.');

		new AmazonAdapter('eu-central-1', 'access-key');
	}

	private function createMessage(): HtmlMessage
	{
		return new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com', 'Sender'));
	}

	private function createAdapter(): AmazonAdapter
	{
		return new AmazonAdapter('eu-central-1', client: new SesV2Client([
			'region' => 'eu-central-1',
			'credentials' => new Credentials('access-key', 'secret-key'),
			'retries' => 0,
			'http_handler' => $this->respond(...),
		]));
	}

	private function respond(RequestInterface $request): PromiseInterface
	{
		/** @var array<string, mixed> $body */
		$body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

		$this->requests[] = $body;

		if (in_array($body['Destination']['ToAddresses'][0], $this->refusedEmails, true)) {
			return Create::rejectionFor([
				'response' => new Response(400, ['x-amzn-errortype' => 'MessageRejected'], '{"message":"Refused."}'),
				'exception' => new \Exception('Refused.'),
				'connection_error' => false,
			]);
		}

		return Create::promiseFor(new Response(200, [], '{"MessageId":"id"}'));
	}

	/**
	 * @param mixed[] $values
	 * @return mixed[]
	 */
	private function sortKeys(array $values): array
	{
		// The SDK writes the members in the order of its own model, which is none of the adapter's business.
		$order = ['FromEmailAddress', 'Destination', 'ReplyToAddresses', 'Content', 'Simple', 'Subject', 'Body', 'Html', 'Data', 'Charset'];

		if (!array_is_list($values)) {
			uksort($values, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));
		}

		return array_map(fn (mixed $value): mixed => is_array($value) ? $this->sortKeys($value) : $value, $values);
	}

}
