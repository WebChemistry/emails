<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Adapter;

use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\EmailAccountWithFields;
use WebChemistry\Emails\Exception\HttpClientException;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\OperationType;
use WebChemistry\Emails\SubscriberEmailAccount;

final readonly class MailerliteAdapter extends AbstractAdapter
{

	/** @deprecated  */
	public const Autoresponders = 'autoresponders';
	/** @deprecated  */
	public const Resubscribe = 'resubscribe';

	private HttpClientInterface $client;

	public function __construct(
		#[SensitiveParameter]
		private string $secret,
		?HttpClientInterface $client = null,
	)
	{
		$this->client = $client ?? HttpClient::create();
	}

	/**
	 * Several accounts go in batches of 50. A failure does not stop the rest; when only some accounts fail, the
	 * exception says which.
	 *
	 * @throws MailerException
	 */
	public function operate(
		array $accounts,
		array $groups = [],
		OperationType $type = OperationType::Insert,
		array $options = [],
	): void
	{
		if (count($accounts) === 1) {
			$this->sendApiRequest('POST', '/api/subscribers', $this->accountToArray(array_first($accounts), $groups));

			return;
		}

		$failures = [];
		$failedCount = 0;

		// MailerLite API supports max 50 requests per batch
		foreach (array_chunk($accounts, 50) as $chunk) {
			foreach ($this->saveBatch($chunk, $groups) as $index => $exception) {
				$failures[$chunk[$index]->email] = $exception;
				$failedCount++;
			}
		}

		if ($failures === []) {
			return;
		}

		// Nobody was saved, so there is nothing partial about it and the original error says it best.
		if ($failedCount === count($accounts)) {
			throw array_first($failures);
		}

		throw new PartialDeliveryException($failures);
	}

	/**
	 * MailerLite answers a batch with 200 even when it refuses some of its requests; how each of them ended is
	 * only in the body, in the order they were sent.
	 *
	 * @param list<EmailAccount> $accounts
	 * @param string[] $groups
	 * @return array<int, MailerException> Failures by the index of the account.
	 */
	private function saveBatch(array $accounts, array $groups): array
	{
		try {
			$content = $this->sendApiRequest('POST', '/api/batch', [
				'requests' => array_map(fn (EmailAccount $account): array => [
					'method' => 'POST',
					'path' => '/api/subscribers',
					'body' => $this->accountToArray($account, $groups),
				], $accounts),
			]);
		} catch (MailerException $exception) {
			return array_map(static fn (): MailerException => $exception, $accounts);
		}

		$payload = json_decode($content, true);
		$responses = is_array($payload) && is_array($payload['responses'] ?? null) ? $payload['responses'] : [];
		$failures = [];

		foreach (array_keys($accounts) as $index) {
			$response = $responses[$index] ?? null;
			$code = is_array($response) ? $response['code'] ?? null : null;

			if (is_int($code) && $code >= 400) {
				$failures[$index] = new MailerException(
					sprintf('HTTP request failed with status code %d and content: %s', $code, json_encode($response['body'] ?? null)),
				);
			}
		}

		return $failures;
	}

	/**
	 * @param string[] $groups
	 * @return mixed[]
	 */
	private function accountToArray(EmailAccount $account, array $groups = []): array
	{
		$values = [
			'email' => $account->email,
		];

		if ($account->name !== null && $account->name !== '') {
			$values['name'] = $account->name;
		}

		if ($account instanceof EmailAccountWithFields) {
			if ($account->fields !== []) {
				$values['fields'] = $account->fields;
			}

		} else if ($account instanceof SubscriberEmailAccount) {
			if ($account->fields !== []) {
				$values['fields'] = $account->fields;
			}

			if ($account->options !== []) {
				$values = array_merge($values, $account->options);
			}
		}

		if ($groups) {
			$values['groups'] = $groups;
		}

		return $values;
	}

	/**
	 * @param mixed[] $body
	 *
	 * @throws MailerException
	 */
	private function sendApiRequest(string $method, string $path, array $body = []): string
	{
		$options = [
			'headers' => [
				'Authorization' => sprintf('Bearer %s', $this->secret),
			],
		];

		if ($body) {
			$options['json'] = $body;
		}

		try {
			return $this->client->request($method, 'https://connect.mailerlite.com' . $path, $options)
				->getContent(); // throws an exception if the response is not successful
		} catch (HttpExceptionInterface $exception) {
			throw new HttpClientException($exception->getResponse());
		} catch (TransportExceptionInterface $exception) {
			throw new MailerException($exception->getMessage(), previous: $exception);
		}
	}

}
