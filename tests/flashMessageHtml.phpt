<?php

declare(strict_types=1);

use ADT\FancyAdmin\UI\Presenters\FlashMessageHtml;
use Nette\Localization\Translator;
use Nette\Utils\Html;
use Tester\Assert;

/**
 * FlashMessageHtml - flash zprava se vypisuje jako HTML, HTML ale smi prijit jen z prekladu.
 */

require __DIR__ . '/bootstrap.php';

/**
 * Preklad jako Contributte: chybejici klic vrati beze zmeny, parametry %name% dosadi.
 */
$translator = new class implements Translator {
	private const array MESSAGES = [
		'fcadmin.token.created' => 'Token byl vytvořen:<br><code>%token%</code>',
		'fcadmin.sso.testFailed' => 'Test SSO selhal: %error%',
	];

	public function translate(string|Stringable $message, mixed ...$parameters): string|Stringable
	{
		$message = (string) $message;
		$replace = [];
		foreach ($parameters[0] ?? [] as $name => $value) {
			$replace['%' . $name . '%'] = (string) $value;
		}
		return strtr(self::MESSAGES[$message] ?? $message, $replace);
	}
};


test('HTML z prekladu zustane, parametr se escapuje', function () use ($translator) {
	$html = (string) FlashMessageHtml::create($translator, 'fcadmin.token.created', ['token' => 'abc<script>']);
	Assert::same('Token byl vytvořen:<br><code>abc&lt;script&gt;</code>', $html);
});


test('parametr z chyby IdP (?ssoTest=) se escapuje', function () use ($translator) {
	$html = (string) FlashMessageHtml::create($translator, 'fcadmin.sso.testFailed', ['error' => '<img src=x onerror=alert(1)>']);
	Assert::same('Test SSO selhal: &lt;img src=x onerror=alert(1)&gt;', $html);
});


test('zprava, ktera neni klicem prekladu (errorMsg z URL), je text', function () use ($translator) {
	$html = (string) FlashMessageHtml::create($translator, '<script>alert(1)</script>');
	Assert::same('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
});


test('text sestaveny v kodu se jmenem zaznamu je text', function () use ($translator) {
	$html = (string) FlashMessageHtml::create($translator, sprintf('Zařízení %s bylo smazáno.', '<b>x</b>'));
	Assert::same('Zařízení &lt;b&gt;x&lt;/b&gt; bylo smazáno.', $html);
});


test('parametr z Nette\Utils\Html projde beze zmeny, cislo zustane cislem', function () use ($translator) {
	$html = (string) FlashMessageHtml::create($translator, 'fcadmin.token.created', ['token' => Html::el('b')->setText('x')]);
	Assert::same('Token byl vytvořen:<br><code><b>x</b></code>', $html);
	Assert::same('Test SSO selhal: 3', (string) FlashMessageHtml::create($translator, 'fcadmin.sso.testFailed', ['error' => 3]));
});


test('flash z prekladu s HTML dostane klic, ne hotovy text (jinak by se znacky vypsaly jako text)', function () {
	$translations = Symfony\Component\Yaml\Yaml::parseFile(__DIR__ . '/../src/lang/fcadmin.cs.yml');
	$offending = [];
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS));
	foreach ($files as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}
		preg_match_all('#flashMessage\w*\(\s*\$this->(?:getTranslator\(\)|_translator)->translate\(\s*\'fcadmin\.([\w.]+)\'#', file_get_contents((string) $file), $matches);
		foreach ($matches[1] as $key) {
			$translation = array_reduce(explode('.', $key), fn($node, $part) => is_array($node) ? ($node[$part] ?? null) : null, $translations);
			if (is_string($translation) && str_contains($translation, '<')) {
				$offending[] = basename((string) $file) . ': fcadmin.' . $key;
			}
		}
	}
	Assert::same([], $offending);
});
