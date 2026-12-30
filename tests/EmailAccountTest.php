<?php declare(strict_types = 1);

namespace Tests;

use PHPUnit\Framework\Attributes\TestWith;
use WebChemistry\Emails\EmailAccount;

final class EmailAccountTest extends TestCase
{

	public function testToStringWithoutName(): void
	{
		$account = new EmailAccount('test@example.com');

		$this->assertSame('test@example.com', $account->toString());
	}

	public function testToStringWithEmptyName(): void
	{
		$account = new EmailAccount('test@example.com', '');

		$this->assertSame('test@example.com', $account->toString());
	}

	public function testToStringWithName(): void
	{
		$account = new EmailAccount('test@example.com', 'John Doe');

		$this->assertSame('John Doe <test@example.com>', $account->toString());
	}

	#[TestWith(['Novák, Jan', '"Novák, Jan" <test@example.com>'])]
	#[TestWith(['Jan "Honza" Novák', '"Jan \"Honza\" Novák" <test@example.com>'])]
	#[TestWith(['Back\\slash', '"Back\\\\slash" <test@example.com>'])]
	#[TestWith(['Jiří Novák', 'Jiří Novák <test@example.com>'])]
	#[TestWith(["Jan\r\nBcc: other", '"Jan Bcc: other" <test@example.com>'])]
	#[TestWith([" \n ", 'test@example.com'])]
	public function testToStringKeepsTheNameInOnePiece(string $name, string $expected): void
	{
		$this->assertSame($expected, (new EmailAccount('test@example.com', $name))->toString());
	}

	#[TestWith([null, 'test@example.com'])]
	#[TestWith(['John Doe', 'John Doe <test@example.com>'])]
	#[TestWith(['Doe, John', '"Doe, John" <test@example.com>'])]
	#[TestWith(['Jiří', '=?UTF-8?B?SmnFmcOt?= <test@example.com>'])]
	public function testToAsciiString(?string $name, string $expected): void
	{
		$this->assertSame($expected, (new EmailAccount('test@example.com', $name))->toAsciiString());
	}

	public function testToAsciiStringSplitsLongNameIntoValidWords(): void
	{
		$name = str_repeat('Příliš žluťoučký kůň ', 6) . 'konec';
		$words = explode(' ', substr((new EmailAccount('test@example.com', $name))->toAsciiString(), 0, -strlen(' <test@example.com>')));

		$this->assertGreaterThan(1, count($words));

		foreach ($words as $word) {
			$this->assertLessThanOrEqual(75, strlen($word));
			$this->assertTrue(mb_check_encoding(base64_decode(substr($word, 10, -2), true), 'UTF-8'));
		}

		$this->assertSame($name, iconv_mime_decode(implode(' ', $words), 0, 'UTF-8'));
	}

}
