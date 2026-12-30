<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Exception;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The provider answered with an error status.
 */
final class HttpClientException extends MailerException
{

	public function __construct(
		private ResponseInterface $response,
	)
	{
		parent::__construct(sprintf(
			'HTTP request failed with status code %d and content: %s',
			$response->getStatusCode(),
			$response->getContent(false),
		));
	}

	public function getStatusCode(): int
	{
		return $this->response->getStatusCode();
	}

	public function getJsonContent(): mixed
	{
		$headers = $this->response->getHeaders(false);
		$contentTypes = $headers['content-type'] ?? [];

		foreach ($contentTypes as $contentType) {
			if (str_contains($contentType, 'application/json')) {
				return $this->response->toArray(false);
			}
		}

		return null;
	}

}
