<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\FormComponents;

/**
 * Komponenty formulářů (docs/form-components.md) - jen šablony, chování nesou assets/js/translations.js,
 * assets/js/rowEditor.js a assets/js/tabErrors.js. Do šablony formuláře se importují
 * `{import ADT\FancyAdmin\UI\Components\FormComponents\FormComponents::TEMPLATE}`.
 */
final class FormComponents
{
	public const TEMPLATE = __DIR__ . '/formComponents.latte';
}
