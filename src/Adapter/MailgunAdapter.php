<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Adapter;

use InvalidArgumentException;
use Mailgun\Exception as MailgunException;
use Mailgun\Mailgun;
use Psr\Http\Client\ClientExceptionInterface;
use SensitiveParameter;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\Exception\MailerException;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Message;

final readonly class MailgunAdapter extends AbstractAdapter
{

	/** Custom variable carrying the section, read back by {@see MailgunWebhookProcessor}. */
	public const string SectionVariable = 'section';

	private Mailgun $client;

	/**
	 * @param Mailgun|null $client Used instead of a client built from the API key and the endpoint.
	 */
	public function __construct(
		#[SensitiveParameter]
		string $apiKey,
		private string $domain,
		?string $endpoint = null,
		?Mailgun $client = null,
	)
	{
		$this->client = $client ?? ($endpoint ? Mailgun::create($apiKey, $endpoint) : Mailgun::create($apiKey));
	}

	public function send(array $recipients, Message $message, array $options = []): void
	{
		if (!$message instanceof HtmlMessage) {
			throw new InvalidArgumentException(sprintf('Message must be instance of %s.', HtmlMessage::class));
		}

		try {
			$this->sendBatches($recipients, $message, $options);
		} catch (MailgunException | ClientExceptionInterface $exception) {
			throw new MailerException($exception->getMessage(), previous: $exception);
		}
	}

	/**
	 * @param EmailAccount[] $recipients
	 * @param mixed[] $options
	 *
	 * @throws MailgunException
	 * @throws ClientExceptionInterface
	 */
	private function sendBatches(array $recipients, HtmlMessage $message, array $options): void
	{
		$sender = $message->getSender();

		$builder = $this->client->messages()->getBatchMessage($this->domain);

		$builder->setFromAddress($sender->email, array_filter(['full_name' => $sender->name]));

		$replyTo = $message->getReplyTo();

		if ($replyTo !== null) {
			$builder->setReplyToAddress($replyTo->email, array_filter(['full_name' => $replyTo->name]));
		}

		$builder->setSubject($message->getSubject());
		$builder->setHtmlBody($message->getBody());

		$text = $message->getText();

		if ($text !== null) {
			$builder->setTextBody($text);
		}

		// The SDK takes no content type for an attachment; its multipart builder guesses one from the file name's extension.
		foreach ($message->getAttachments() as $attachment) {
			// It also cuts the name at the last slash, so "2026/12.pdf" would arrive as "12.pdf".
			$builder->addStringAttachment($attachment->content, str_replace('/', '-', $attachment->fileName));
		}

		$builder->setOpenTracking(true);

		// Mailgun echoes custom data back on every event as user-variables, which is the only way the
		// webhook can tell which section an open or an unsubscribe belongs to. Without it every event has
		// to be attributed to one hardcoded section, and the recipient state of the others drifts.
		$section = $options[Mailer::SectionOption] ?? null;

		if (is_string($section) && $section !== '') {
			$builder->addCustomData(self::SectionVariable, $section);
		}

		$generator = $options[Mailer::UnsubscribeGeneratorOption] ?? null;

		// Before the recipients: the builder sends a full batch while they are being added, and a header set
		// afterwards would reach only the last batch.
		if ($generator) {
			$builder->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
			$builder->addCustomHeader('List-Unsubscribe', '<%recipient.unsubscribe_link%>');
		}

		foreach ($recipients as $recipient) {
			$variables = [];

			if ($recipient->name) {
				$variables['full_name'] = $recipient->name;
			}

			if ($generator) {
				$variables['unsubscribe_link'] = $generator($recipient->email);
			}

			$builder->addToRecipient($recipient->email, $variables);
		}

		$builder->finalize();
	}

}
