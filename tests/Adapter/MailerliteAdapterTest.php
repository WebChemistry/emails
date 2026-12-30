<?php declare(strict_types = 1);

namespace Tests\Adapter;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\MailerliteAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\HttpClientException;
use WebChemistry\Emails\Exception\NotSupportedException;
use WebChemistry\Emails\SubscriberEmailAccount;
use WebChemistry\Emails\TemplateMessage;

final class MailerliteAdapterTest extends TestCase
{

	public function testDoesNothingWithoutAccounts(): void
	{
		$client = new MockHttpClient([]);

		(new MailerliteAdapter('secret', $client))->operate([]);

		$this->assertSame(0, $client->getRequestsCount());
	}

	public function testSendsSingleAccount(): void
	{
		$response = new MockResponse('{}');
		$account = new SubscriberEmailAccount('jan@example.com', 'Jan', ['age' => 30], ['status' => 'active']);

		(new MailerliteAdapter('secret', new MockHttpClient($response)))->operate([$account], ['group']);

		$this->assertSame('https://connect.mailerlite.com/api/subscribers', $response->getRequestUrl());
		$this->assertContains('Authorization: Bearer secret', $response->getRequestOptions()['headers']);
		$this->assertJsonStringEqualsJsonString(
			'{"email": "jan@example.com", "name": "Jan", "fields": {"age": 30}, "status": "active", "groups": ["group"]}',
			$response->getRequestOptions()['body'],
		);
	}

	public function testSplitsAccountsIntoBatchesOfFifty(): void
	{
		$responses = [new MockResponse('{}'), new MockResponse('{}')];
		$accounts = array_map(
			static fn (int $number): EmailAccount => new EmailAccount(sprintf('recipient%d@example.com', $number)),
			range(1, 51),
		);

		(new MailerliteAdapter('secret', new MockHttpClient($responses)))->operate($accounts);

		$batchSizes = [];

		foreach ($responses as $response) {
			$this->assertSame('https://connect.mailerlite.com/api/batch', $response->getRequestUrl());

			/** @var array{requests: list<mixed>} $body */
			$body = json_decode($response->getRequestOptions()['body'], true, flags: JSON_THROW_ON_ERROR);
			$batchSizes[] = count($body['requests']);
		}

		$this->assertSame([50, 1], $batchSizes);
	}

	#[TestWith([1, 422])]
	#[TestWith([1, 500])]
	#[TestWith([2, 422])]
	#[TestWith([2, 500])]
	public function testReportsHttpErrorAsDocumented(int $accountCount, int $statusCode): void
	{
		$client = new MockHttpClient(new MockResponse('{}', ['http_code' => $statusCode]));

		$this->expectException(HttpClientException::class);

		(new MailerliteAdapter('secret', $client))->operate(array_fill(0, $accountCount, $this->firstEmailAccount));
	}

	public function testDoesNotSend(): void
	{
		$this->expectException(NotSupportedException::class);

		(new MailerliteAdapter('secret', new MockHttpClient([])))->send([$this->firstEmailAccount], new TemplateMessage('welcome'));
	}

}
