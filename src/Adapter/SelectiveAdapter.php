<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Adapter;

use InvalidArgumentException;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Message;
use WebChemistry\Emails\OperationType;

final readonly class SelectiveAdapter implements MailerAdapter
{

	public const OptionKey = 'section';

	private MailerAdapter $defaultMailer;

	/**
	 * @param array<string, MailerAdapter> $mailers
	 */
	public function __construct(
		private array $mailers,
	)
	{
		$this->defaultMailer = $this->mailers['default'] ?? throw new InvalidArgumentException('Default mailer not found.');
	}

	public function send(array $recipients, Message $message, array $options = []): void
	{
		$this->select($options)->send($recipients, $message, $options);
	}

	public function operate(
		array $accounts,
		array $groups = [],
		OperationType $type = OperationType::Insert,
		array $options = [],
	): void
	{
		$this->select($options)->operate($accounts, $groups, $type, $options);
	}

	/**
	 * The adapter named explicitly, else the one named after the section the mailer sends under, else the default.
	 *
	 * @param mixed[] $options
	 */
	private function select(array $options): MailerAdapter
	{
		$name = $options[self::OptionKey] ?? null;

		if ($name !== null) {
			return $this->mailers[$name] ?? throw new InvalidArgumentException(
				sprintf('Mailer %s not found, possible mailers: %s', $name, implode(', ', array_keys($this->mailers))),
			);
		}

		$section = $options[Mailer::SectionOption] ?? null;

		return is_string($section) ? $this->mailers[$section] ?? $this->defaultMailer : $this->defaultMailer;
	}

}
