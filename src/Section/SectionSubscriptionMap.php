<?php declare(strict_types = 1);

namespace WebChemistry\Emails\Section;

interface SectionSubscriptionMap
{

	/**
	 * @return array<string, bool>
	 */
	public function get(): array;

	/**
	 * Sets the subscription of the given categories; a category missing in the map keeps its current state.
	 * An empty map unsubscribes from the whole section. Dispatches an event for what really changed.
	 *
	 * @param array<string, bool> $values
	 */
	public function set(array $values): void;

}
