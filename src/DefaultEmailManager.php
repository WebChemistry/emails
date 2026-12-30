<?php declare(strict_types = 1);

namespace WebChemistry\Emails;

use Psr\EventDispatcher\EventDispatcherInterface;
use WebChemistry\Emails\Cleanup\PeriodicCleaner;
use WebChemistry\Emails\Event\AfterEmailSentEvent;
use WebChemistry\Emails\Event\BeforeEmailSentEvent;
use WebChemistry\Emails\Event\EmailForgottenEvent;
use WebChemistry\Emails\Event\EmailMovedEvent;
use WebChemistry\Emails\Event\EmailOpenedEvent;
use WebChemistry\Emails\Event\EmailResetEvent;
use WebChemistry\Emails\Event\EmailResubscribedEvent;
use WebChemistry\Emails\Event\EmailSuspendedEvent;
use WebChemistry\Emails\Event\EmailUnsubscribedEvent;
use WebChemistry\Emails\Event\InactiveEmailsEvent;
use WebChemistry\Emails\Link\DecodedResubscribeValue;
use WebChemistry\Emails\Link\DecodedUnsubscribeValue;
use WebChemistry\Emails\Model\SoftBounceModel;
use WebChemistry\Emails\Model\SubscriptionModel;
use WebChemistry\Emails\Model\SuspensionModel;
use WebChemistry\Emails\Section\DefaultSectionSubscriptionMap;
use WebChemistry\Emails\Section\SectionCategory;
use WebChemistry\Emails\Section\Sections;
use WebChemistry\Emails\Section\SectionSubscriptionMap;
use WebChemistry\Emails\Type\SuspensionType;
use WebChemistry\Emails\Type\UnsubscribeType;

final readonly class DefaultEmailManager implements EmailManager
{

	/**
	 * @param iterable<PeriodicCleaner> $cleaners
	 */
	public function __construct(
		private Sections $sections,
		private SoftBounceModel $softBounceModel,
		private SubscriptionModel $subscriptionModel,
		private SuspensionModel $suspensionModel,
		private ?EventDispatcherInterface $dispatcher = null,
		private iterable $cleaners = [],
	)
	{
	}

	public function getSections(): Sections
	{
		return $this->sections;
	}

	/**
	 * @param string[]|string $emails
	 */
	public function hardBounce(array|string $emails): void
	{
		$this->suspend($emails, SuspensionType::HardBounce);
	}

	/**
	 * @param string[]|string $emails
	 */
	public function unsubscribe(array|string $emails, string $section, string $category = SectionCategory::Global): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		$category = $this->sections->getCategory($section, $category);

		if (!$emails || !$category->isUnsubscribable()) {
			return;
		}

		foreach ($emails as $email) {
			$this->subscriptionModel->unsubscribe($email, UnsubscribeType::User, $category);
		}

		$this->dispatcher?->dispatch(new EmailUnsubscribedEvent($emails, $category));
	}

	public function createSectionSubscriptionMap(string $section, string $email): SectionSubscriptionMap
	{
		return new DefaultSectionSubscriptionMap($this->subscriptionModel, $this->sections->getSection($section), $email, $this->dispatcher);
	}

	public function processDecodedSubscribeValue(DecodedUnsubscribeValue|DecodedResubscribeValue|null $value): void
	{
		if ($value === null) {
			return;
		}

		// A link lives in the inbox longer than the configuration: nothing is sent under a section or a category
		// that no longer exists, so there is nothing to change either.
		if (!$this->sections->has($value->section) || !$this->sections->getSection($value->section)->hasCategory($value->category)) {
			return;
		}

		if ($value instanceof DecodedUnsubscribeValue) {
			$this->unsubscribe([$value->email], $value->section, $value->category);

			return;
		}

		$section = $this->sections->getSection($value->section);

		// Only somebody who left the whole section returns to all of it. For the others the link confirms their
		// interest and must not turn on the categories they turned off.
		if ($value->category === SectionCategory::Global && $this->subscriptionModel->getInfo($value->email, $section)->getReason() !== UnsubscribeType::User) {
			$this->subscriptionModel->recordActivity($value->email, $section);

			$this->dispatcher?->dispatch(new EmailResubscribedEvent($value->email, $section));

			return;
		}

		$this->resubscribe($value->email, $value->section, $value->category);
	}

	public function resubscribe(string $email, string $section, string $category = SectionCategory::Global): void
	{
		$category = $this->sections->getCategory($section, $category);

		$this->subscriptionModel->resubscribe($email, $category);

		// A single category stays unsubscribed as long as the whole section is; nobody has returned then.
		if (!$this->subscriptionModel->isSubscribed($email, $category)) {
			return;
		}

		$this->dispatcher?->dispatch(new EmailResubscribedEvent($email, $category->section));
	}

	public function softBounce(string $email): void
	{
		$unsubscribed = $this->softBounceModel->incrementBounce($email);

		if ($unsubscribed) {
			$this->suspend($unsubscribed, SuspensionType::SoftBounce);
		}
	}

	/**
	 * @param string[]|string $emails
	 */
	public function spamComplaint(array|string $emails): void
	{
		$this->suspend($emails, SuspensionType::SpamComplaint);
	}

	/**
	 * @param string[]|string $emails
	 */
	public function emailOpened(array|string $emails, string $section): void
	{
		$section = $this->sections->getSection($section);

		$this->softBounceModel->resetBounce($emails);

		$this->dispatcher?->dispatch(new EmailOpenedEvent(is_string($emails) ? [$emails] : $emails, $section));
	}

	/**
	 * @param string[]|string $emails
	 */
	public function emailDelivered(array|string $emails): void
	{
		$this->softBounceModel->resetBounce($emails);
	}

	/**
	 * @param string[]|string $emails
	 */
	public function inactive(array|string $emails, string $section): void
	{
		$emails = is_string($emails) ? [$emails] : $emails;

		if (!$emails) {
			return;
		}

		$section = $this->sections->getSection($section);

		if (!$section->isUnsubscribable()) {
			return;
		}

		$this->subscriptionModel->unsubscribe(
			$emails,
			UnsubscribeType::Inactivity,
			$section->getGlobalCategory(),
		);

		$this->dispatcher?->dispatch(new InactiveEmailsEvent($emails, $section));
	}

	public function beforeEmailSent(EmailRegistry $registry, string $section, string $category = SectionCategory::Global): void
	{
		$event = new BeforeEmailSentEvent($this, $registry, $this->sections->getCategory($section, $category));

		$this->suspensionModel->beforeEmailSent($event);
		$this->subscriptionModel->beforeEmailSent($event);

		$this->dispatcher?->dispatch($event);
	}

	public function afterEmailSent(EmailRegistry $registry, string $section, string $category = SectionCategory::Global): void
	{
		$event = new AfterEmailSentEvent($this, $registry, $this->sections->getCategory($section, $category));

		$this->dispatcher?->dispatch($event);
	}

	public function canSend(string $email, string $section, string $category = SectionCategory::Global): bool
	{
		$category = $this->sections->getCategory($section, $category);

		return !$this->suspensionModel->isSuspended($email, $category->section) && $this->subscriptionModel->isSubscribed($email, $category);
	}

	/**
	 * @param string[]|string $emails
	 */
	public function reset(array|string $emails): void
	{
		$this->softBounceModel->resetBounce($emails);

		$this->subscriptionModel->reset($emails);
		$this->suspensionModel->reset($emails);

		$this->dispatcher?->dispatch(new EmailResetEvent(is_string($emails) ? [$emails] : $emails));
	}

	/**
	 * @param string[]|string $emails
	 */
	public function forget(array|string $emails): void
	{
		$this->softBounceModel->resetBounce($emails);

		$this->subscriptionModel->reset($emails);
		$this->suspensionModel->reset($emails);

		$this->dispatcher?->dispatch(new EmailForgottenEvent(is_string($emails) ? [$emails] : $emails));
	}

	public function move(string $from, string $to): void
	{
		if ($from === $to) {
			return;
		}

		$this->softBounceModel->move($from, $to);
		$this->subscriptionModel->move($from, $to);
		$this->suspensionModel->move($from, $to);

		$this->dispatcher?->dispatch(new EmailMovedEvent($from, $to));
	}

	/**
	 * @param string[]|string $emails
	 */
	private function suspend(array|string $emails, SuspensionType $type): void
	{
		$this->suspensionModel->suspend($emails, $type);
		$this->softBounceModel->resetBounce($emails);

		$this->dispatcher?->dispatch(new EmailSuspendedEvent(is_string($emails) ? [$emails] : $emails, $type));
	}

	public function cleanup(): void
	{
		foreach ($this->cleaners as $cleaner) {
			$cleaner->cleanup($this->getSections());
		}
	}

}
