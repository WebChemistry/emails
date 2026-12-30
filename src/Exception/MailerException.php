<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Exception;

use RuntimeException;

/**
 * The provider refused a message or an account, or could not be reached. Every adapter reports such a failure
 * with this exception or a more specific one; the original error is in getPrevious().
 */
class MailerException extends RuntimeException
{

}
