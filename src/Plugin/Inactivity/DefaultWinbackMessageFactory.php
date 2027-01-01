<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use LogicException;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Section\Section;

/**
 * Sends the subject and the body from the configuration, the same to everybody.
 */
final readonly class DefaultWinbackMessageFactory implements WinbackMessageFactory
{

	public const string ResubscribeLinkPlaceholder = '{resubscribeLink}';

	public function __construct(
		private EmailAccount $sender,
	)
	{
	}

	public function create(Winback $winback, string $email, Section $section, string $resubscribeLink): HtmlMessage
	{
		if ($winback->subject === null || $winback->body === null) {
			throw new LogicException(sprintf(
				'The winback after %d days in section %s has no subject or no body. Set both, or use a %s of your own.',
				$winback->days,
				$section->name,
				WinbackMessageFactory::class,
			));
		}

		return new HtmlMessage(
			str_replace(self::ResubscribeLinkPlaceholder, htmlspecialchars($resubscribeLink), $winback->body),
			$winback->subject,
			$this->sender,
			text: $winback->text === null ? null : str_replace(self::ResubscribeLinkPlaceholder, $resubscribeLink, $winback->text),
		);
	}

}
