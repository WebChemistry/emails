<?php declare(strict_types = 1);

namespace Tests\Bridge\Symfony;

use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry as DoctrineManagerRegistry;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Tests\ManagerRegistry;
use Tests\TestCase;
use WebChemistry\Emails\Adapter\InMemoryAdapter;
use WebChemistry\Emails\Bridge\Symfony\EmailsBundle;
use WebChemistry\Emails\Confirmation\ConfirmationManager;
use WebChemistry\Emails\EmailManager;
use WebChemistry\Emails\Link\SubscribeLinkGenerator;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Plugin\Inactivity\InactivityConfig;
use WebChemistry\Emails\Plugin\Inactivity\Reengagement;
use WebChemistry\Emails\Validator\EmailValidator;
use WebChemistry\Emails\Validator\ValidationResult;

final class EmailsBundleTest extends TestCase
{

	public function testRegistersServices(): void
	{
		$container = $this->createContainer([
			'encoder' => ['secret' => 'secret'],
			'adapter' => ['transactional' => 'app.adapter'],
		]);

		$this->assertInstanceOf(Mailer::class, $container->get(Mailer::class));
		$this->assertInstanceOf(InMemoryAdapter::class, $container->get(MailerAdapter::class));
		$this->assertInstanceOf(ConfirmationManager::class, $container->get(ConfirmationManager::class));
		$this->assertFalse($container->has(SubscribeLinkGenerator::class));
	}

	public function testConfiguresSections(): void
	{
		$sections = $this->getManager($this->createContainer([
			'sections' => [
				'news' => [
					'categories' => ['daily'],
					'configs' => [['class' => InactivityConfig::class, 'arguments' => [5]]],
				],
				'alerts' => ['unsubscribable' => false, 'unsubscribe_all_categories' => false],
			],
		]))->getSections();

		$news = $sections->getSection('news');
		$alerts = $sections->getSection('alerts');

		$this->assertSame(['daily'], array_keys($news->getCategories()));
		$this->assertSame([true, true], [$news->isUnsubscribable(), $news->unsubscribeAllCategories]);
		$this->assertSame([false, false], [$alerts->isUnsubscribable(), $alerts->unsubscribeAllCategories]);
		$this->assertEquals(new InactivityConfig(5), $news->configCollection->getOrNull(InactivityConfig::class));
	}

	public function testConfiguresReengagements(): void
	{
		$sections = $this->getManager($this->createContainer([
			'sections' => [
				'days' => ['configs' => [['class' => InactivityConfig::class, 'arguments' => [60, [14, 28]]]]],
				'messages' => [
					'configs' => [
						[
							'class' => InactivityConfig::class,
							'arguments' => [
								'$limit' => 60,
								'$graceDays' => 7,
								'$reengagements' => [
									['class' => Reengagement::class, 'arguments' => [14, 'First', '<p>First</p>']],
									['class' => Reengagement::class, 'arguments' => ['$days' => 28, '$subject' => 'Second', '$body' => '<p>Second</p>', '$text' => 'Second']],
								],
							],
						],
					],
				],
			],
		]))->getSections();

		$this->assertEquals(
			new InactivityConfig(60, [new Reengagement(14), new Reengagement(28)]),
			$sections->getSection('days')->configCollection->getOrNull(InactivityConfig::class),
		);
		$this->assertEquals(
			new InactivityConfig(60, [new Reengagement(14, 'First', '<p>First</p>'), new Reengagement(28, 'Second', '<p>Second</p>', 'Second')], 7),
			$sections->getSection('messages')->configCollection->getOrNull(InactivityConfig::class),
		);
	}

	public function testBaseUrlTurnsOnUnsubscribeLinks(): void
	{
		$container = $this->createContainer([
			'encoder' => ['secret' => 'secret'],
			'subscription' => ['base_url' => 'https://example.com/emails'],
			'sections' => ['news' => []],
		]);

		$generator = $container->get(SubscribeLinkGenerator::class);

		$this->assertInstanceOf(SubscribeLinkGenerator::class, $generator);
		$this->assertStringStartsWith('https://example.com/emails?u=', (string) $generator->unsubscribe($this->firstEmail, 'news'));
	}

	public function testBaseUrlNeedsSecret(): void
	{
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('emails.encoder.secret is required');

		$this->createContainer(['subscription' => ['base_url' => 'https://example.com/emails']]);
	}

	#[TestWith(['garbage', false])]
	#[TestWith(['test@example.com', true])]
	#[TestWith(['blocked@example.com', false])]
	public function testValidatesPatternBeforeTheValidatorsOfTheApplication(string $email, bool $expected): void
	{
		$container = $this->createContainer([]);
		$validator = $container->get(EmailValidator::class);

		$this->assertInstanceOf(EmailValidator::class, $validator);
		$this->assertSame($expected, $validator->validate($email)->ok);
	}

	private function getManager(ContainerBuilder $container): EmailManager
	{
		$manager = $container->get(EmailManager::class);

		$this->assertInstanceOf(EmailManager::class, $manager);

		return $manager;
	}

	/**
	 * @param mixed[] $config
	 */
	private function createContainer(array $config): ContainerBuilder
	{
		$applicationValidator = new class implements EmailValidator {

			public function validate(string $email, array $options = []): ValidationResult
			{
				if (!str_contains($email, '@')) {
					throw new LogicException('Only what looks like an address may get here.');
				}

				return new ValidationResult(!str_starts_with($email, 'blocked@'), 'blocked', self::class);
			}

		};

		$container = new ContainerBuilder();
		$container->setParameter('kernel.environment', 'test');
		$container->setParameter('kernel.build_dir', sys_get_temp_dir());
		$container->setParameter('kernel.debug', false);
		$container->register(DoctrineManagerRegistry::class)->setSynthetic(true);
		$container->register('app.adapter', InMemoryAdapter::class);
		$container->register('app.validator', $applicationValidator::class)->setSynthetic(true)->setPublic(true)->addTag('emails.email_validator');

		$bundle = new EmailsBundle();
		$bundle->build($container);

		$extension = $bundle->getContainerExtension();
		$this->assertNotNull($extension);

		$container->registerExtension($extension);
		$container->loadFromExtension($extension->getAlias(), $config);
		$container->addCompilerPass(new class implements CompilerPassInterface {

			public function process(ContainerBuilder $container): void
			{
				foreach ($container->getAliases() as $alias) {
					$alias->setPublic(true);
				}
			}

		});
		$container->compile();

		$container->set(DoctrineManagerRegistry::class, new ManagerRegistry(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])));
		$container->set('app.validator', $applicationValidator);

		return $container;
	}

}
