<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Bridge\Symfony;

use LogicException;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use WebChemistry\Emails\Adapter\CompoundAdapter;
use WebChemistry\Emails\Adapter\NeverAdapter;
use WebChemistry\Emails\Bridge\Symfony\DependencyInjection\EmailsProfilerPass;
use WebChemistry\Emails\Cleanup\PeriodicCleaner;
use WebChemistry\Emails\Command\GenerateSecretCommand;
use WebChemistry\Emails\Common\Encoder;
use WebChemistry\Emails\Confirmation\ConfirmationManager;
use WebChemistry\Emails\Confirmation\DefaultConfirmationManager;
use WebChemistry\Emails\Connection\ConnectionAccessor;
use WebChemistry\Emails\Connection\DefaultConnectionAccessor;
use WebChemistry\Emails\DefaultEmailManager;
use WebChemistry\Emails\EmailManager;
use WebChemistry\Emails\Link\BaseUrlSubscribeLinkGenerator;
use WebChemistry\Emails\Link\SubscribeLinkGenerator;
use WebChemistry\Emails\Mailer;
use WebChemistry\Emails\Mailer\ManagedMailer;
use WebChemistry\Emails\MailerAdapter;
use WebChemistry\Emails\Model\SoftBounceModel;
use WebChemistry\Emails\Model\SubscriptionModel;
use WebChemistry\Emails\Model\SuspensionModel;
use WebChemistry\Emails\Section\SectionBlueprint;
use WebChemistry\Emails\Section\Sections;
use WebChemistry\Emails\Validator\CompoundEmailValidator;
use WebChemistry\Emails\Validator\EmailValidator;
use WebChemistry\Emails\Validator\PatternEmailValidator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class EmailsBundle extends AbstractBundle
{

	public function build(ContainerBuilder $container): void
	{
		parent::build($container);

		$container->addCompilerPass(new EmailsProfilerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);
	}

	public function getPath(): string
	{
		return __DIR__;
	}

	public function configure(DefinitionConfigurator $definition): void
	{
		$definition->rootNode()
			->children()
				->arrayNode('encoder')
					->children()
						->scalarNode('secret')->defaultNull()->end()
					->end()
				->end()
				->arrayNode('soft_bounce')
					->addDefaultsIfNotSet()
					->children()
						->integerNode('limit')->defaultValue(3)->end()
					->end()
				->end()
				->scalarNode('connection')->defaultNull()->end()
				->arrayNode('subscription')
					->addDefaultsIfNotSet()
					->children()
						->scalarNode('base_url')
							->info('The page unsubscribe and resubscribe links lead to. Without it no List-Unsubscribe header is sent, unless the application registers its own SubscribeLinkGenerator.')
							->defaultNull()
						->end()
					->end()
				->end()
				->arrayNode('adapter')
					->addDefaultsIfNotSet()
					->children()
						->scalarNode('transactional')->defaultNull()->end()
						->scalarNode('marketing')->defaultNull()->end()
					->end()
				->end()
				->arrayNode('sections')
					->useAttributeAsKey('name')
					->validate()
						->ifTrue(static function (array $sections): bool {
							foreach (array_keys($sections) as $name) {
								if (is_int($name) || is_numeric($name)) {
									return true;
								}
							}

							return false;
						})
						->thenInvalid('Section names must be non-numeric strings, "%s" given. Use a keyed map (sections: { notifications: ... }), not a list with a "-" bullet.')
					->end()
					->arrayPrototype()
						->children()
							->arrayNode('categories')
								->scalarPrototype()->end()
								->defaultValue([])
							->end()
							->booleanNode('unsubscribable')->defaultTrue()->end()
							->booleanNode('unsubscribe_all_categories')
								->info('Whether a link from a message of one category unsubscribes from the whole section.')
								->defaultTrue()
							->end()
							->arrayNode('configs')
								->arrayPrototype()
									->children()
										->scalarNode('class')->isRequired()->end()
										->arrayNode('arguments')
											->info('An item with a class of its own, { class: ..., arguments: [...] }, becomes an object.')
											->variablePrototype()->end()
											->defaultValue([])
										->end()
									->end()
								->end()
								->defaultValue([])
							->end()
						->end()
					->end()
				->end()
			->end()
		;
	}

	/**
	 * @param mixed[] $config
	 */
	public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		$services = $container->services();

		$services->set(Sections::class);

		$services->set(SoftBounceModel::class)
			->args([
				'$bounceLimit' => $config['soft_bounce']['limit'],
			])
			->autowire();

		$services->set(SubscriptionModel::class)
			->autowire();

		$services->set(SuspensionModel::class)
			->autowire();

		$services->set(ConnectionAccessor::class, DefaultConnectionAccessor::class)
			->args([
				'$connectionName' => $config['connection'],
			])
			->autowire();

		$services->set(DefaultEmailManager::class)
			->args([
				'$cleaners' => tagged_iterator('emails.periodic_cleaner'),
			])
			->autowire();

		$services->alias(EmailManager::class, DefaultEmailManager::class);

		$this->registerSections($config['sections'], $builder);
		$this->registerAdapter($config['adapter'], $container);
		$this->registerValidator($container);
		$this->registerMailer($container);

		if (($config['encoder']['secret'] ?? null) !== null) {
			$services->set(Encoder::class)
				->args([
					'$secret' => $config['encoder']['secret'],
				]);

			$services->set(DefaultConfirmationManager::class)
				->autowire();

			$services->alias(ConfirmationManager::class, DefaultConfirmationManager::class);
		}

		if ($config['subscription']['base_url'] !== null) {
			if (($config['encoder']['secret'] ?? null) === null) {
				throw new LogicException('emails.encoder.secret is required for emails.subscription.base_url, the links are signed with it.');
			}

			$services->set(BaseUrlSubscribeLinkGenerator::class)
				->args([
					'$baseUrl' => $config['subscription']['base_url'],
				])
				->autowire();

			$services->alias(SubscribeLinkGenerator::class, BaseUrlSubscribeLinkGenerator::class);
		}

		$services->set(GenerateSecretCommand::class)
			->tag('console.command');

		$builder->registerForAutoconfiguration(PeriodicCleaner::class)
			->addTag('emails.periodic_cleaner');

		$builder->registerForAutoconfiguration(EmailValidator::class)
			->addTag('emails.email_validator');
	}

	/**
	 * @param array{transactional: non-empty-string|null, marketing: non-empty-string|null} $adapterConfig
	 */
	private function registerAdapter(array $adapterConfig, ContainerConfigurator $container): void
	{
		$services = $container->services();

		$transactional = $adapterConfig['transactional'];
		$marketing = $adapterConfig['marketing'];

		if ($transactional !== null && $marketing !== null) {
			$services->set(CompoundAdapter::class)
				->args([
					'$transactional' => new Reference($transactional),
					'$marketing' => new Reference($marketing),
				]);

			$services->alias(MailerAdapter::class, CompoundAdapter::class);

			return;
		}

		if ($transactional !== null) {
			$services->alias(MailerAdapter::class, $transactional);

			return;
		}

		if ($marketing !== null) {
			$services->alias(MailerAdapter::class, $marketing);

			return;
		}

		$services->set(NeverAdapter::class);
		$services->alias(MailerAdapter::class, NeverAdapter::class);
	}

	private function registerValidator(ContainerConfigurator $container): void
	{
		// Goes first, so the validators of the application get only what looks like an address, and an application
		// without any still does not accept everything.
		$container->services()
			->set(PatternEmailValidator::class)
			->tag('emails.email_validator', ['priority' => 1000]);

		$container->services()
			->set(CompoundEmailValidator::class)
			->args([
				'$validators' => tagged_iterator('emails.email_validator'),
			]);

		$container->services()
			->alias(EmailValidator::class, CompoundEmailValidator::class);
	}

	private function registerMailer(ContainerConfigurator $container): void
	{
		$container->services()
			->set(ManagedMailer::class)
			->autowire();

		$container->services()
			->alias(Mailer::class, ManagedMailer::class);
	}

	/**
	 * @param array<non-empty-string, array{categories: list<string>, unsubscribable: bool, unsubscribe_all_categories: bool, configs: list<array{class: class-string, arguments: mixed[]}>}> $sections
	 */
	private function registerSections(array $sections, ContainerBuilder $builder): void
	{
		$sectionsDefinition = $builder->getDefinition(Sections::class);

		foreach ($sections as $name => $section) {
			$configs = [];

			foreach ($section['configs'] as $configItem) {
				$configs[] = new Definition($configItem['class'], $this->createArguments($configItem['arguments']));
			}

			$blueprint = new Definition(SectionBlueprint::class, [
				'$name' => $name,
				'$categories' => $section['categories'],
				'$unsubscribable' => $section['unsubscribable'],
				'$unsubscribeAllCategories' => $section['unsubscribe_all_categories'],
				'$configs' => $configs,
			]);

			$sectionsDefinition->addMethodCall('add', [$blueprint]);
		}
	}

	/**
	 * @param mixed[] $arguments
	 * @return mixed[]
	 */
	private function createArguments(array $arguments): array
	{
		foreach ($arguments as $key => $argument) {
			if (!is_array($argument)) {
				continue;
			}

			$nested = $argument['arguments'] ?? [];

			$arguments[$key] = is_string($argument['class'] ?? null) && is_array($nested)
				? new Definition($argument['class'], $this->createArguments($nested))
				: $this->createArguments($argument);
		}

		return $arguments;
	}

}
