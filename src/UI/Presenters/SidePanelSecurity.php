<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters;

use ADT\FancyAdmin\UI\Components\Controls\SidePanel\SidePanelControl;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Panel zprava bez atributu s právem spadne až při otevření (AuthPresenterTrait::createComponent()).
 * findUnsecuredPanels() ho najde předem, v testu projektu - viz docs/side-panels.md.
 */
final class SidePanelSecurity
{
	private const string METHOD_PREFIX = 'createComponent';

	/**
	 * @param iterable<class-string> $classes presentery projektu, bez AuthPresenterTrait se přeskočí
	 * @return list<string> `Třída::createComponent<X>()` panelů bez atributu
	 */
	public static function findUnsecuredPanels(iterable $classes): array
	{
		$unsecured = [];
		foreach ($classes as $class) {
			if (!self::usesAuthPresenterTrait($class)) {
				continue;
			}

			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				$name = lcfirst(substr($method->getName(), strlen(self::METHOD_PREFIX)));
				if (
					str_starts_with($method->getName(), self::METHOD_PREFIX)
					&& $name !== ''
					&& self::isSidePanel($name, $method)
					&& !self::hasSecurityAttribute($method)
				) {
					$unsecured[] = $class . '::' . $method->getName() . '()';
				}
			}
		}

		return $unsecured;
	}

	/** @internal */
	public static function isSidePanel(string $name, ReflectionMethod $method): bool
	{
		$type = $method->getReturnType();

		return $name === 'sidePanel'
			|| str_ends_with($name, 'SidePanel')
			|| ($type instanceof ReflectionNamedType && is_a($type->getName(), SidePanelControl::class, true));
	}

	/** @internal */
	public static function hasSecurityAttribute(ReflectionMethod $method): bool
	{
		return $method->getAttributes(SecurityCheckAttribute::class)
			|| $method->getAttributes(SecurityCheckSignalAttribute::class)
			|| $method->getAttributes(NoSecurityCheckAttribute::class);
	}

	/** @param class-string $class */
	private static function usesAuthPresenterTrait(string $class): bool
	{
		for ($current = $class; $current !== false; $current = get_parent_class($current)) {
			if (in_array(AuthPresenterTrait::class, class_uses($current), true)) {
				return true;
			}
		}

		return false;
	}
}
