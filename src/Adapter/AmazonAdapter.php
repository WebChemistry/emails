<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Adapter;

use Aws\Credentials\Credentials;
use Aws\SesV2\SesV2Client;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;
use WebChemistry\Emails\EmailAttachment;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\Exception\PartialDeliveryException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Message;

final readonly class AmazonAdapter extends AbstractAdapter
{

	private SesV2Client $client;

	/**
	 * @param SesV2Client|null $client Used instead of a client built from the other arguments.
	 */
	public function __construct(
		#[SensitiveParameter]
		string $region,
		#[SensitiveParameter]
		?string $accessKey = null,
		#[SensitiveParameter]
		?string $secretKey = null,
		#[SensitiveParameter]
		?string $token = null,
		?SesV2Client $client = null,
	)
	{
		$options = [
			'region' => $region,
		];

		if ($accessKey !== null || $secretKey !== null) {
			if (!$accessKey || !$secretKey) {
				throw new InvalidArgumentException('Access Key and Secret Key must be both set or both null.');
			}

			$options['credentials'] = new Credentials($accessKey, $secretKey, $token);
		}

		$this->client = $client ?? new SesV2Client($options);
	}

	/**
	 * Sends a separate message to each recipient, so nobody sees the addresses of the others. A failure does not
	 * stop the rest; when only some recipients fail, the exception says which.
	 *
	 * @throws MailerException
	 */
	public function send(array $recipients, Message $message, array $options = []): void
	{
		if (!$message instanceof HtmlMessage) {
			throw new InvalidArgumentException(sprintf('Message must be instance of %s.', HtmlMessage::class));
		}

		$replyTo = $message->getReplyTo();
		$text = $message->getText();
		$generator = $options[Mailer::UnsubscribeGeneratorOption] ?? null;

		$content = [
			'Subject' => [
				'Charset' => 'UTF-8',
				'Data' => $message->getSubject(),
			],
			'Body' => [
				'Html' => [
					'Charset' => 'UTF-8',
					'Data' => $message->getBody(),
				],
				...($text !== null ? ['Text' => ['Charset' => 'UTF-8', 'Data' => $text]] : []),
			],
			...$this->createAttachments($message->getAttachments()),
		];

		$failures = [];
		$sentCount = 0;

		foreach ($recipients as $recipient) {
			try {
				$this->client->sendEmail([
					'Destination' => [
						'ToAddresses' => [$recipient->email],
					],
					'FromEmailAddress' => $message->getSender()->toAsciiString(),
					...($replyTo !== null ? ['ReplyToAddresses' => [$replyTo->toAsciiString()]] : []),
					'Content' => [
						'Simple' => [
							...$content,
							...$this->createUnsubscribeHeaders($generator ? $generator($recipient->email) : null),
						],
					],
				]);

				$sentCount++;
			} catch (Throwable $exception) {
				$failures[$recipient->email] = new MailerException($exception->getMessage(), previous: $exception);
			}
		}

		if ($failures === []) {
			return;
		}

		// Nobody got the message, so there is nothing partial about it and the original error says it best.
		if ($sentCount === 0) {
			throw array_first($failures);
		}

		throw new PartialDeliveryException($failures);
	}

	/**
	 * @return array{Headers?: list<array{Name: string, Value: string}>}
	 */
	private function createUnsubscribeHeaders(?string $link): array
	{
		if ($link === null) {
			return [];
		}

		return [
			'Headers' => [
				['Name' => 'List-Unsubscribe-Post', 'Value' => 'List-Unsubscribe=One-Click'],
				['Name' => 'List-Unsubscribe', 'Value' => sprintf('<%s>', $link)],
			],
		];
	}

	/**
	 * Needs aws/aws-sdk-php 3.342.20 or newer; an older one drops the attachments without a word, which is why
	 * composer.json declares a conflict with it.
	 *
	 * @param list<EmailAttachment> $attachments
	 * @return array{Attachments?: list<array{FileName: string, RawContent: string, ContentType: string, ContentDisposition: 'ATTACHMENT', ContentTransferEncoding: 'BASE64'}>}
	 */
	private function createAttachments(array $attachments): array
	{
		if ($attachments === []) {
			return [];
		}

		return [
			'Attachments' => array_map(static fn (EmailAttachment $attachment): array => [
				'FileName' => $attachment->fileName,
				'RawContent' => $attachment->content,
				'ContentType' => $attachment->contentType,
				'ContentDisposition' => 'ATTACHMENT',
				'ContentTransferEncoding' => 'BASE64',
			], $attachments),
		];
	}

}
