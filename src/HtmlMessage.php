<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

use NoDiscard;

final readonly class HtmlMessage implements Message
{

	/**
	 * @param list<EmailAttachment> $attachments
	 * @param string|null $text The same content as plain text, sent along with the html for clients that prefer it.
	 */
	public function __construct(
		private string $body,
		private string $subject,
		private EmailAccount $sender,
		private ?EmailAccount $replyTo = null,
		private array $attachments = [],
		private ?string $text = null,
	)
	{
	}

	public function getBody(): string
	{
		return $this->body;
	}

	/**
	 * The plain text version of the body; null when the message is sent as html only.
	 */
	public function getText(): ?string
	{
		return $this->text;
	}

	public function getSubject(): string
	{
		return $this->subject;
	}

	public function getSender(): EmailAccount
	{
		return $this->sender;
	}

	/**
	 * Where a reply goes instead of the sender, e.g. the person a message to the team is about.
	 */
	public function getReplyTo(): ?EmailAccount
	{
		return $this->replyTo;
	}

	/**
	 * The files sent with the message, in the order they were added.
	 *
	 * @return list<EmailAttachment>
	 */
	public function getAttachments(): array
	{
		return $this->attachments;
	}

	/**
	 * The same message answered to another address; generated templates build their messages without one.
	 */
	#[NoDiscard('the message itself does not change')]
	public function withReplyTo(EmailAccount $replyTo): self
	{
		return clone($this, ['replyTo' => $replyTo]);
	}

	/**
	 * The same message with a plain text version sent along with the html one.
	 */
	#[NoDiscard('the message itself does not change')]
	public function withText(string $text): self
	{
		return clone($this, ['text' => $text]);
	}

	/**
	 * The same message with one more file after the ones it already carries.
	 */
	#[NoDiscard('the message itself does not change')]
	public function withAttachment(EmailAttachment $attachment): self
	{
		return clone($this, ['attachments' => [...$this->attachments, $attachment]]);
	}

}
