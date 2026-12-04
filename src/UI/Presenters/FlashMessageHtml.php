<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters;

use Nette\HtmlStringable;
use Nette\Localization\Translator;
use Nette\Utils\Html;
use Stringable;

/**
 * Flash zprava se vypisuje jako HTML (@layout.latte), aby preklady mohly obsahovat znacky (<br>, <code> u noveho
 * tokenu). HTML ale smi pochazet jen z prekladu: parametry prekladu se escapuji a zprava, ktera neni klicem prekladu
 * (text sestaveny v kodu se jmenem zaznamu, errorMsg z URL prihlaseni), se vypise jako text - jinak to bylo
 * reflektovane i ulozene XSS. Parametr z Nette\Utils\Html projde beze zmeny jako u PersistentNotice.
 */
final class FlashMessageHtml
{
	/**
	 * @param array<string, mixed> $parameters
	 */
	public static function create(Translator $translator, string $message, array $parameters = []): Html
	{
		$escaped = array_map(
			fn(mixed $value): mixed => is_string($value) || ($value instanceof Stringable && !$value instanceof HtmlStringable)
				? htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8')
				: $value,
			$parameters
		);
		$translated = (string) $translator->translate($message, $escaped);

		return $translated === $message
			? Html::el()->setText($message)
			: Html::el()->setHtml($translated);
	}
}
