<?php declare(strict_types = 1);

namespace Tests\Adapter;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\MailerliteAdapter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\HttpClientException;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\NotSupportedException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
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

		(new MailerliteAdapter('secret', new MockHttpClient($responses)))->operate($this->createAccounts(51));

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

	public function testReportsAccountsRefusedInsideABatch(): void
	{
		$client = new MockHttpClient(new MockResponse(<<<'JSON'
			{
				"total": 2,
				"successful": 1,
				"failed": 1,
				"responses": [
					{"code": 200, "body": {"data": {"id": "1"}}},
					{"code": 422, "body": {"message": "The email must be a valid email address."}}
				]
			}
			JSON));

		try {
			(new MailerliteAdapter('secret', $client))->operate([3 => $this->firstEmailAccount, 5 => $this->secondEmailAccount]);

			$this->fail('The refused account must be reported.');
		} catch (PartialDeliveryException $exception) {
			$this->assertSame([$this->secondEmail], array_keys($exception->failures));
			$this->assertStringContainsString('status code 422', $exception->getMessage());
			$this->assertStringContainsString('The email must be a valid email address.', $exception->getMessage());
		}
	}

	public function testFailedBatchDoesNotStopTheRest(): void
	{
		$client = new MockHttpClient([
			new MockResponse('{}'),
			new MockResponse('{"message":"You\'re being rate limited on import creation."}', ['http_code' => 429]),
			new MockResponse('{}'),
		]);

		try {
			(new MailerliteAdapter('secret', $client))->operate($this->createAccounts(101));

			$this->fail('The failed batch must be reported.');
		} catch (PartialDeliveryException $exception) {
			$this->assertSame(
				array_map(static fn (EmailAccount $account): string => $account->email, array_slice($this->createAccounts(101), 50, 50)),
				array_keys($exception->failures),
			);
			$this->assertInstanceOf(HttpClientException::class, $exception->getPrevious());
			$this->assertSame(429, $exception->getPrevious()->getStatusCode());
		}

		$this->assertSame(3, $client->getRequestsCount());
	}

	#[TestWith([1])]
	#[TestWith([2])]
	public function testReportsUnreachableProvider(int $accountCount): void
	{
		$client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));

		$this->expectException(MailerException::class);
		$this->expectExceptionMessage('Connection refused');

		(new MailerliteAdapter('secret', $client))->operate($this->createAccounts($accountCount));
	}

	public function testDoesNotSend(): void
	{
		$this->expectException(NotSupportedException::class);

		(new MailerliteAdapter('secret', new MockHttpClient([])))->send([$this->firstEmailAccount], new TemplateMessage('welcome'));
	}

	/**
	 * @return list<EmailAccount>
	 */
	private function createAccounts(int $count): array
	{
		return array_map(
			static fn (int $number): EmailAccount => new EmailAccount(sprintf('recipient%d@example.com', $number)),
			range(1, $count),
		);
	}

}
