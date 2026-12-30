<?php declare(strict_types = 1);

namespace Tests\Adapter;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\ElasticEmailAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\HttpClientException;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\SubscriberEmailAccount;
use WebChemistry\Emails\TemplateMessage;

final class ElasticEmailAdapterTest extends TestCase
{

	public function testSendsTheMessage(): void
	{
		$response = new MockResponse('{}');

		$this->createAdapter($response)->send(
			// Keyed the way a registry leaves them after a recipient was filtered out.
			[1 => $this->firstEmailAccount, 3 => new SubscriberEmailAccount('jan@example.com', 'Jan', ['age' => 30])],
			$this->createMessage(),
			['channel' => 'news'],
		);

		$this->assertSame('POST', $response->getRequestMethod());
		$this->assertSame('https://api.elasticemail.com/v4/emails', $response->getRequestUrl());
		$this->assertContains('X-ElasticEmail-ApiKey: secret', $response->getRequestOptions()['headers']);
		$this->assertJsonStringEqualsJsonString(
			<<<'JSON'
			{
				"Recipients": [
					{"Email": "test@example.com"},
					{"Email": "jan@example.com", "Fields": {"age": 30, "name": "Jan"}}
				],
				"Content": {"From": "Sender <sender@example.com>", "TemplateName": "welcome", "Subject": "Subject"},
				"Options": {"ChannelName": "news"}
			}
			JSON,
			$response->getRequestOptions()['body'],
		);
	}

	#[TestWith([400])]
	#[TestWith([500])]
	public function testReportsHttpErrorAsDocumented(int $statusCode): void
	{
		$adapter = $this->createAdapter(new MockResponse('{"Error":"Refused"}', ['http_code' => $statusCode]));

		try {
			$adapter->send([$this->firstEmailAccount], $this->createMessage());

			$this->fail('The error must be reported.');
		} catch (HttpClientException $exception) {
			$this->assertSame($statusCode, $exception->getStatusCode());
			$this->assertStringContainsString('Refused', $exception->getMessage());
		}
	}

	public function testReportsUnreachableProvider(): void
	{
		$this->expectException(MailerException::class);
		$this->expectExceptionMessage('Connection refused');

		$this->createAdapter(new MockResponse('', ['error' => 'Connection refused']))->send([$this->firstEmailAccount], $this->createMessage());
	}

	public function testRejectsMessageWithoutSender(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Sender is required.');

		$this->createAdapter(new MockResponse())->send([$this->firstEmailAccount], new TemplateMessage('welcome'));
	}

	public function testRejectsOtherThanTemplateMessage(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(TemplateMessage::class);

		$this->createAdapter(new MockResponse())->send(
			[$this->firstEmailAccount],
			new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com')),
		);
	}

	private function createMessage(): TemplateMessage
	{
		return new TemplateMessage('welcome', 'Subject', new EmailAccount('sender@example.com', 'Sender'));
	}

	private function createAdapter(MockResponse $response): ElasticEmailAdapter
	{
		return new ElasticEmailAdapter('secret', new MockHttpClient($response));
	}

}
