<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Section;

use Psr\EventDispatcher\EventDispatcherInterface;
use WebChemistry\Emails\Event\EmailResubscribedEvent;
use WebChemistry\Emails\Event\EmailUnsubscribedEvent;
use WebChemistry\Emails\Model\SubscriptionModel;

final class DefaultSectionSubscriptionMap implements SectionSubscriptionMap
{

	public function __construct(
		private SubscriptionModel $subscriptionModel,
		private Section $section,
		private string $email,
		private ?EventDispatcherInterface $dispatcher = null,
	)
	{
	}

	public function get(): array
	{
		return $this->subscriptionModel->getSectionArrayOfBooleans($this->email, $this->section);
	}

	public function set(array $values): void
	{
		$before = $this->getState();

		$this->subscriptionModel->updateSectionByArrayOfBooleans($this->email, $this->section, $values);

		$this->dispatchChanges($before, $this->getState());
	}

	/**
	 * @return array<string, bool>
	 */
	private function getState(): array
	{
		if (!$this->section->hasCategories()) {
			return [
				SectionCategory::Global => $this->subscriptionModel->isSubscribed($this->email, $this->section->getGlobalCategory()),
			];
		}

		return $this->get();
	}

	/**
	 * @param array<string, bool> $before
	 * @param array<string, bool> $after
	 */
	private function dispatchChanges(array $before, array $after): void
	{
		if ($this->dispatcher === null) {
			return;
		}

		$unsubscribed = array_keys(array_diff_assoc(array_filter($before), $after));

		// Leaving the last category is leaving the whole section, and it is stored that way.
		if ($unsubscribed !== [] && !in_array(true, $after, true)) {
			$unsubscribed = [SectionCategory::Global];
		}

		foreach ($unsubscribed as $category) {
			// PHP turns a numeric category name used as a key into an integer.
			$this->dispatcher->dispatch(new EmailUnsubscribedEvent([$this->email], $this->section->getCategory((string) $category)));
		}

		if (array_diff_assoc(array_filter($after), $before) !== []) {
			$this->dispatcher->dispatch(new EmailResubscribedEvent($this->email, $this->section));
		}
	}

}
