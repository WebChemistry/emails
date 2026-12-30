<?php declare(strict_types = 1);

namespace Tests\Mailer;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use WebChemistry\Emails\EmailAccount;
use WebChemistry\Emails\HtmlMessage;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Mailer\CompoundMailer;
use WebChemistry\Emails\Mailer\SelectiveMailer;
use WebChemistry\Emails\OperationType;

final class MailerRoutingTest extends TestCase
{

	public function testCompoundMailerSendsThroughTheTransactionalOne(): void
	{
		$message = $this->createMessage();
		$transactional = $this->createMock(Mailer::class);
		$transactional->expects($this->once())->method('send')->with([$this->firstEmailAccount], $message, 'news', 'daily', ['key' => 'value']);
		$marketing = $this->createMock(Mailer::class);
		$marketing->expects($this->never())->method('send');

		(new CompoundMailer($transactional, $marketing))->send([$this->firstEmailAccount], $message, 'news', 'daily', ['key' => 'value']);
	}

	public function testCompoundMailerOperatesThroughTheMarketingOne(): void
	{
		$transactional = $this->createMock(Mailer::class);
		$transactional->expects($this->never())->method('operate');
		$marketing = $this->createMock(Mailer::class);
		$marketing->expects($this->once())->method('operate')->with([$this->firstEmailAccount], ['group'], OperationType::Update, ['key' => 'value']);

		(new CompoundMailer($transactional, $marketing))->operate([$this->firstEmailAccount], ['group'], OperationType::Update, ['key' => 'value']);
	}

	/**
	 * @return iterable<string, array{string, mixed[], string}>
	 */
	public static function provideSelections(): iterable
	{
		yield 'section without a mailer' => ['other', [], 'default'];
		yield 'section with a mailer' => ['news', [], 'news'];
		yield 'option wins over the section' => ['news', [SelectiveMailer::OptionKey => 'alerts'], 'alerts'];
	}

	/**
	 * @param mixed[] $options
	 */
	#[DataProvider('provideSelections')]
	public function testSelectiveMailerSends(string $section, array $options, string $expected): void
	{
		$this->createSelectiveMailer('send', $expected)->send([$this->firstEmailAccount], $this->createMessage(), $section, options: $options);
	}

	public function testSelectiveMailerOperates(): void
	{
		$this->createSelectiveMailer('operate', 'default')->operate([$this->firstEmailAccount]);
		$this->createSelectiveMailer('operate', 'news')->operate([$this->firstEmailAccount], options: [SelectiveMailer::OptionKey => 'news']);
	}

	public function testSelectiveMailerRejectsUnknownMailer(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Mailer unknown not found, possible mailers: default');

		(new SelectiveMailer(['default' => $this->createStub(Mailer::class)]))->operate([], options: [SelectiveMailer::OptionKey => 'unknown']);
	}

	public function testSelectiveMailerNeedsDefault(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Default mailer not found.');

		new SelectiveMailer(['news' => $this->createStub(Mailer::class)]);
	}

	private function createSelectiveMailer(string $method, string $expected): SelectiveMailer
	{
		$mailers = [];

		foreach (['default', 'news', 'alerts'] as $name) {
			$mailers[$name] = $this->createMock(Mailer::class);
			$mailers[$name]->expects($name === $expected ? $this->once() : $this->never())->method($method);
		}

		return new SelectiveMailer($mailers);
	}

	private function createMessage(): HtmlMessage
	{
		return new HtmlMessage('<p>Content</p>', 'Subject', new EmailAccount('sender@example.com'));
	}

}
