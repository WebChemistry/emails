<?php declare(strict_types = 1);

namespace Tests\Bridge\Nette;

use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry as DoctrineManagerRegistry;
use LogicException;
use Nette\Application\LinkGenerator;
use Nette\Application\Routers\RouteList;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\Definitions\Statement;
use Nette\Http\UrlScript;
use Tests\ManagerRegistry;
use Tests\TestCase;
use WebChemistry\Emails\Bridge\Nette\EmailsExtension;
use WebChemistry\Emails\Confirmation\ConfirmationManager;
use WebChemistry\Emails\EmailManager;
use WebChemistry\Emails\Link\DecodedUnsubscribeValue;
use WebChemistry\Emails\Link\SubscribeLinkGenerator;
use WebChemistry\Emails\Plugin\Inactivity\InactivityConfig;
use WebChemistry\Emails\Plugin\Inactivity\Reengagement;

final class EmailsExtensionTest extends TestCase
{

	public function testConfiguresSections(): void
	{
		$sections = $this->createContainer([
			'sections' => [
				['name' => 'news', 'categories' => ['daily'], 'configs' => [new Statement(InactivityConfig::class, [5])]],
				['name' => 'alerts', 'unsubscribable' => false, 'unsubscribeAllCategories' => false],
			],
		])->getByType(EmailManager::class)->getSections();

		$news = $sections->getSection('news');
		$alerts = $sections->getSection('alerts');

		$this->assertSame(['daily'], array_keys($news->getCategories()));
		$this->assertSame([true, true], [$news->isUnsubscribable(), $news->unsubscribeAllCategories]);
		$this->assertSame([false, false], [$alerts->isUnsubscribable(), $alerts->unsubscribeAllCategories]);
		$this->assertEquals(new InactivityConfig(5), $news->configCollection->getOrNull(InactivityConfig::class));
	}

	public function testConfiguresReengagements(): void
	{
		$sections = $this->createContainer([
			'sections' => [
				[
					'name' => 'news',
					'configs' => [
						new Statement(InactivityConfig::class, [60, [14, new Statement(Reengagement::class, [28, 'Second', '<p>Second</p>'])]]),
					],
				],
			],
		])->getByType(EmailManager::class)->getSections();

		$this->assertEquals(
			new InactivityConfig(60, [new Reengagement(14), new Reengagement(28, 'Second', '<p>Second</p>')]),
			$sections->getSection('news')->configCollection->getOrNull(InactivityConfig::class),
		);
	}

	public function testSubscriptionIsOptional(): void
	{
		$container = $this->createContainer(['encoder' => ['secret' => 'secret']]);

		$this->assertInstanceOf(ConfirmationManager::class, $container->getByType(ConfirmationManager::class));
		$this->assertNull($container->getByType(SubscribeLinkGenerator::class, false));
	}

	public function testDestinationTurnsOnUnsubscribeLinks(): void
	{
		$generator = $this->createContainer([
			'encoder' => ['secret' => 'secret'],
			'subscription' => ['destination' => 'Emails:default'],
			'sections' => [['name' => 'news']],
		])->getByType(SubscribeLinkGenerator::class);

		$link = $generator->unsubscribe($this->firstEmail, 'news');

		$this->assertIsString($link);
		$this->assertStringStartsWith('https://example.com/emails', $link);
		$this->assertEquals(new DecodedUnsubscribeValue($this->firstEmail, 'news'), $generator->load($link));
	}

	public function testDestinationNeedsSecret(): void
	{
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('emails > encoder > secret is required');

		$this->createContainer(['subscription' => ['destination' => 'Emails:default']]);
	}

	/**
	 * @param mixed[] $config
	 */
	private function createContainer(array $config): Container
	{
		$className = sprintf('EmailsExtensionContainer%s', bin2hex(random_bytes(8)));

		$compiler = new Compiler();
		$compiler->setClassName($className);
		$compiler->addExtension('emails', new EmailsExtension());
		$compiler->addConfig([
			'services' => [
				'registry' => ['type' => DoctrineManagerRegistry::class, 'imported' => true],
				'router' => [
					'create' => RouteList::class,
					'setup' => [new Statement('addRoute', ['emails', 'Emails:default'])],
				],
				'linkGenerator' => new Statement(LinkGenerator::class, ['@router', new Statement(UrlScript::class, ['https://example.com/'])]),
			],
			'emails' => $config,
		]);

		// The way Nette loads a compiled container, without a file in between.
		eval($compiler->compile());

		$container = new $className();
		$this->assertInstanceOf(Container::class, $container);

		$container->addService('registry', new ManagerRegistry(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])));

		return $container;
	}

}
