<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Validator;

use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnexpectedValueException;

final readonly class NinjaMailerTesterValidator implements EmailValidator
{

	private RetryableHttpClient $client;

	public function __construct(
		#[SensitiveParameter]
		private string $secret,
		?HttpClientInterface $client = null,
		int $retryDelayMs = 1000,
	)
	{
		$this->client = new RetryableHttpClient(
			$client ?? HttpClient::create(),
			new GenericRetryStrategy(delayMs: $retryDelayMs, multiplier: 1.0, jitter: 0.0),
		);
	}

	/**
	 * @param mixed[] $options
	 */
	public function validate(string $email, array $options = []): ValidationResult
	{
		return $this->send($email);
	}

	private function send(string $email): ValidationResult
	{
		// Passed as a query, not pasted into the url: a plus in the address would otherwise arrive as a space.
		$response = $this->client->request('GET', 'https://happy.mailtester.ninja/ninja', [
			'query' => [
				'email' => $email,
				'key' => $this->secret,
			],
		]);
		$payload = $response->toArray();
		$message = $payload['message'] ?? null;

		if (!is_string($message)) {
			throw new UnexpectedValueException('The mail tester response contains no message.');
		}

		$ok = in_array($message, ['Accepted', 'Catch-All', 'Limited', 'MX Error', 'Timeout'], true);

		return new ValidationResult($ok, $message, self::class);
	}

}
