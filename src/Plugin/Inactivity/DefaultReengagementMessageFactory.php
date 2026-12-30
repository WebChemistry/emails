<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Plugin\Inactivity;

use LogicException;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Section\Section;

/**
 * Sends the subject and the body from the configuration, the same to everybody.
 */
final readonly class DefaultReengagementMessageFactory implements ReengagementMessageFactory
{

	public const string ResubscribeLinkPlaceholder = '{resubscribeLink}';

	public function __construct(
		private EmailAccount $sender,
	)
	{
	}

	public function create(Reengagement $reengagement, string $email, Section $section, string $resubscribeLink): HtmlMessage
	{
		if ($reengagement->subject === null || $reengagement->body === null) {
			throw new LogicException(sprintf(
				'The re-engagement message after %d days in section %s has no subject or no body. Set both, or use a %s of your own.',
				$reengagement->days,
				$section->name,
				ReengagementMessageFactory::class,
			));
		}

		return new HtmlMessage(
			str_replace(self::ResubscribeLinkPlaceholder, htmlspecialchars($resubscribeLink), $reengagement->body),
			$reengagement->subject,
			$this->sender,
			text: $reengagement->text === null ? null : str_replace(self::ResubscribeLinkPlaceholder, $resubscribeLink, $reengagement->text),
		);
	}

}
