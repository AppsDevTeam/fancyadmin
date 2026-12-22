<?php

declare(strict_types=1);

use ADT\FancyAdmin\UI\Components\FormComponents\FormComponents;
use ADT\Forms\DynamicContainer;
use ADT\Forms\StaticContainer;
use ADT\Forms\StaticContainerFactory;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Nette\Bridges\FormsLatte\FormsExtension;
use Nette\Forms\Form;
use Nette\Localization\Translator;
use Tester\Assert;

/**
 * Komponenty formularu (src/UI/Components/FormComponents/formComponents.latte, docs/form-components.md): sekce
 * jako karta s nadpisem .card-title, dlazdice nad RadioListem, prepinac Aktivni a jazykove verze jako zalozky.
 */

require __DIR__ . '/bootstrap.php';

final class FormComponentsTranslator implements Translator
{
	public function translate(string|Stringable $message, mixed ...$parameters): string
	{
		return '[' . $message . ']';
	}
}

/** Pole radku hned pri vytvoreni - StaticContainer je jinak sestavi az po pripojeni k presenteru. */
final class TranslationRowFactory extends StaticContainerFactory
{
	/** @param array<string, string> $locales */
	public function __construct(private readonly array $locales)
	{
		parent::__construct('translations', fn() => null);
	}

	public function create(): StaticContainer
	{
		$row = parent::create();
		$row->addSelect('locale', 'Jazyk', $this->locales);
		$row->addText('name', 'Název');

		return $row;
	}
}

/** @param array<string, mixed> $params */
function renderFormComponents(string $template, array $params = []): string
{
	$file = tempnam(sys_get_temp_dir(), 'formComponents') . '.latte';
	file_put_contents($file, '{import ' . FormComponents::class . "::TEMPLATE}\n" . $template);

	$latte = new Engine();
	$latte->setTempDirectory(null);
	$latte->addExtension(new FormsExtension());
	$latte->addExtension(new TranslatorExtension(new FormComponentsTranslator()));

	try {
		return $latte->renderToString($file, $params);
	} finally {
		unlink($file);
	}
}

test('sekce je karta s hlavickou .card-head, nadpisem .card-title a id pro odkaz', function () {
	$html = renderFormComponents("{embed formSection, title: 'Cena', description: 'Základní cena', id: 'prices'}{block actions}<a>Akce</a>{/block}{block body}<p>{\$text}</p>{/block}{/embed}", ['text' => 'obsah']);

	Assert::contains('<section class="card fa-form-section" id="prices" aria-labelledby="prices-title">', $html);
	Assert::contains('class="card-header card-head fa-form-section__header"', $html);
	Assert::contains('<h3 class="card-title" id="prices-title">Cena</h3>', $html);
	Assert::contains('<p class="fa-form-section__desc">Základní cena</p>', $html);
	Assert::contains('<div class="fa-form-section__actions"><a>Akce</a></div>', $html);
	Assert::contains('<p>obsah</p>', $html);
});

test('sekce bez popisu a akci je nevykresli a titulek escapuje', function () {
	$html = renderFormComponents("{embed formSection, title: '<b>A</b>'}{block body}x{/block}{/embed}");

	Assert::contains('&lt;b&gt;A&lt;/b&gt;', $html);
	Assert::notContains('fa-form-section__desc', $html);
	Assert::notContains('fa-form-section__actions', $html);
});

test('dlazdice jsou skutecna radia s popisky, vybrana hodnota a chyba', function () {
	$form = new Form();
	$control = $form->addRadioList('type', 'Typ', [1 => 'Kurýr', 2 => 'Osobně'])->setDefaultValue(2);
	$control->addError('Vyberte typ');

	$html = renderFormComponents("{include choiceTiles, control: \$control, options: [1 => [icon: 'fa-truck', description: 'Domů']]}", ['control' => $control]);

	Assert::same(2, substr_count($html, 'type="radio"'));
	Assert::contains('for="frm-type-1"', $html);
	Assert::contains('fa-truck', $html);
	Assert::contains('<span class="fa-choice-tile__desc">Domů</span>', $html);
	Assert::match('~<input[^>]*id="frm-type-2"[^>]*checked~', $html);
	Assert::contains('is-invalid', $html);
	Assert::match('~id="snippet-frm-type-errors"[^>]*>\s*<div>Vyberte typ</div>~', $html);
});

test('prepinac mimo formular patri k formulari pres atribut form', function () {
	$form = new Form();
	$control = $form->addCheckbox('isActive')->setDefaultValue(true);

	$html = renderFormComponents("{include statusSwitch, control: \$control, form: 'frm-edit'}", ['control' => $control]);

	Assert::match('~<input[^>]*name="isActive"[^>]*>~', $html);
	Assert::contains('form="frm-edit"', $html);
	Assert::contains('role="switch"', $html);
	Assert::contains('[fcadmin.statusSwitch.on]', $html);
	Assert::contains('[fcadmin.statusSwitch.off]', $html);
});

test('bez kontejneru prekladu se vykresli jen pole vychoziho jazyka', function () {
	$html = renderFormComponents("{embed translations, container: null, defaultLocale: 'cs'}{block default}<i>název</i>{/block}{block fields}překlad{/block}{/embed}");

	Assert::same('<i>název</i>', trim($html));
});

test('jazykove verze: lista .tabs-header, zalozka na jazyk, sablona noveho jazyka a nabidka zbylych', function () {
	$form = new Form();
	$container = new DynamicContainer();
	$form->addComponent($container, 'translations');
	$locales = ['cs' => 'Čeština', 'en' => 'Angličtina', 'de' => 'Němčina', 'fr' => 'Francouzština'];
	$container->setStaticContainerFactory(new TranslationRowFactory($locales));
	$container['1']->setDefaults(['locale' => 'en', 'name' => 'Name']);

	$html = renderFormComponents(
		"{embed translations, container: \$container, defaultLocale: 'cs', locales: \$locales, id: 'langs'}{block default}<i>název</i>{/block}{block fields}{input \$translation[name]}{/block}{/embed}",
		['container' => $container, 'locales' => $locales],
	);

	Assert::contains('<div class="tabs-header fa-translations__bar">', $html);
	Assert::contains('<ul class="nav nav-tabs nav-tabs-sm" role="tablist"', $html);
	Assert::match('~<button[^>]*class="nav-link active"[^>]*data-lang="cs"~', $html);
	Assert::match('~<button[^>]*class="nav-link"[^>]*data-bs-target="#langs-en"[^>]*data-lang="en"~', $html);
	Assert::contains('<i>název</i>', $html);
	Assert::match('~id="langs-en".*value="Name"~s', $html);
	Assert::contains('data-adt-replicator="', $html);
	Assert::contains('id=&quot;langs-__lang__&quot;', $html);
	Assert::match('~data-fa-translations-add-select>\s*<option value="de">Němčina</option>\s*<option value="fr">Francouzština</option>\s*</select>~', $html);
});
