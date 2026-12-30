<?php

declare(strict_types=1);

use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use ADT\FancyAdmin\UI\Presenters\PersistentNotice;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Nette\Utils\Html;
use Tester\Assert;

/**
 * Trvaly panel v layoutu portalu (PersistentNotice, @persistentNotice.latte) a jeho prekresleni po ajaxu.
 */

require __DIR__ . '/bootstrap.php';


const NOTICE_TEMPLATE = __DIR__ . '/../src/UI/Presenters/@persistentNotice.latte';


final class NoticeTranslator implements Translator
{
	public function translate(string|Stringable $message, mixed ...$parameters): string
	{
		$params = $parameters[0] ?? [];

		return '[' . $message . ']' . ($params ? ' ' . json_encode($params) : '');
	}
}


/**
 * Presenter s BasePresenterTrait bez DI. Signal a vykresleni volaji tytez metody traitu jako
 * processSignal() a beforeRender(), jen bez zbytku zivotniho cyklu presenteru.
 */
final class NoticePresenter extends Presenter
{
	use BasePresenterTrait {
		getPersistentNotices as getDefaultPersistentNotices;
	}

	public ?PersistentNotice $notice = null;

	/** @var list<PersistentNotice> */
	public array $moreNotices = [];

	public function setPrimaryTemplate(bool $primaryTemplate): void
	{
		$this->primaryTemplate = $primaryTemplate;
	}

	/** Ajaxovy signal, ktery muze panel zmenit. */
	public function ajaxSignal(callable $handler): void
	{
		$this->rememberPersistentNoticesBeforeSignal();
		$handler($this);
	}

	public function renderPage(): void
	{
		$this->loadRenderedPersistentNotices();
		$this->afterRender();
	}

	protected function getPersistentNotice(): ?PersistentNotice
	{
		return $this->notice;
	}

	protected function getPersistentNotices(): array
	{
		return [...$this->getDefaultPersistentNotices(), ...$this->moreNotices];
	}

	/** Bez DI neni HTTP pozadavek ani sablona; prekresleni hlasek v afterRender() se tu netestuje. */
	public function isAjax(): bool
	{
		return false;
	}
}


function renderNotice(PersistentNotice ...$notices): string
{
	$latte = new Engine();
	$latte->setTempDirectory(null);
	$latte->addExtension(new TranslatorExtension(new NoticeTranslator()));

	return trim($latte->renderToString(NOTICE_TEMPLATE, ['persistentNotices' => $notices]));
}


test('bez panelu se nic nevykresli', function () {
	Assert::same('', renderNotice());
});


test('text se prelozi s parametry a escapuje', function () {
	$html = renderNotice(new PersistentNotice('app.notice.<b>', ['time' => '14:30']));

	Assert::contains('class="persistent-notice"', $html);
	// Latte od 3.1.10 neescapuje `{` v textu, závorka se proto porovnává bez ohledu na verzi
	Assert::true((bool) preg_match('~<span class="persistent-notice-text">\[app\.notice\.&lt;b&gt;\] (\{|&#123;)"time":"14:30"}</span>~', $html));
	Assert::notContains('<b>', $html);
	Assert::notContains('<a', $html);
});


test('HTML z Nette\Utils\Html se nepreklada ani neescapuje', function () {
	$html = renderNotice(new PersistentNotice(Html::el('strong')->setText('Pozor')));

	Assert::contains('<strong>Pozor</strong>', $html);
	Assert::notContains('[', $html);
});


test('odkaz ma prelozeny popisek a tridu ajax jen na pozadani', function () {
	$html = renderNotice(new PersistentNotice('app.notice', link: '/portal?do=send&_sec=abc', linkLabel: 'app.sendNow'));

	Assert::contains('<a href="/portal?do=send&amp;_sec=abc" class="btn btn-primary btn-sm">[app.sendNow]</a>', $html);

	$html = renderNotice(new PersistentNotice('app.notice', link: '/portal?do=send', linkLabel: 'app.sendNow', ajax: true));

	Assert::contains('class="btn btn-primary btn-sm ajax"', $html);
});


test('odkaz javascript: Latte do href nepusti', function () {
	$html = renderNotice(new PersistentNotice('app.notice', link: 'javascript:alert(1)', linkLabel: 'app.sendNow'));

	Assert::notContains('javascript:', $html);
});


test('platnost se vykresli jako unix cas v ms, bez ni atribut chybi', function () {
	$html = renderNotice(new PersistentNotice('app.notice', expiresAt: new DateTimeImmutable('2026-11-11 14:30:00 UTC')));

	Assert::contains('data-expires-at="' . (1794407400 * 1000) . '"', $html);
	Assert::notContains('data-expires-at', renderNotice(new PersistentNotice('app.notice')));
});


test('panely se stejnou platnosti se rovnaji, s jinou ne', function () {
	$at = new DateTimeImmutable('2026-11-11 14:30:00');

	Assert::true(new PersistentNotice('app.notice', expiresAt: $at) == new PersistentNotice('app.notice', expiresAt: new DateTimeImmutable('2026-11-11 14:30:00')));
	Assert::false(new PersistentNotice('app.notice', expiresAt: $at) == new PersistentNotice('app.notice', expiresAt: $at->modify('+1 minute')));
	Assert::false(new PersistentNotice('app.notice', expiresAt: $at) == new PersistentNotice('app.notice'));
});


test('vic panelu se kresli pod sebou v danem poradi, kazdy s vlastnim odkazem a platnosti', function () {
	$html = renderNotice(
		new PersistentNotice('app.first', link: '/portal/fix', linkLabel: 'app.fix'),
		new PersistentNotice('app.second', expiresAt: new DateTimeImmutable('2026-11-11 14:30:00 UTC')),
	);

	Assert::same(2, substr_count($html, 'class="persistent-notice"'));
	Assert::match('~\[app\.first].*\[app\.fix].*data-expires-at=.*\[app\.second]~s', $html);
	Assert::same(1, substr_count($html, 'data-expires-at'));
});


test('typ panelu prida tridu', function () {
	Assert::contains('class="persistent-notice persistent-notice--danger"', renderNotice(new PersistentNotice('app.notice', type: PersistentNotice::TYPE_DANGER)));
});


test('signal, ktery zmeni jen jeden z panelu, je prekresli', function () {
	$presenter = new NoticePresenter();
	$presenter->setPrimaryTemplate(true);
	$presenter->notice = new PersistentNotice('app.first');
	$presenter->moreNotices = [new PersistentNotice('app.second')];

	$presenter->ajaxSignal(function (NoticePresenter $presenter) {
		$presenter->moreNotices = [];
		$presenter->redrawControl('flashes');
	});
	$presenter->renderPage();

	Assert::true($presenter->isControlInvalid('persistentNotice'));
});


test('odkaz bez popisku nejde', function () {
	Assert::exception(
		fn() => new PersistentNotice('app.notice', link: '/portal?do=send'),
		InvalidArgumentException::class,
	);
});


test('layout kresli panel ve snippetu jen v primarni sablone', function () {
	$layout = file_get_contents(__DIR__ . '/../src/UI/Presenters/@layout.latte');

	Assert::match('~\{if \$primaryTemplate\}.*\{snippet persistentNotice\}\s*\{include @persistentNotice\.latte\}\s*\{/snippet\}.*\{else\}~s', $layout);
});


test('navigace ajaxem bez prekresleni prekresli cele body i s panelem', function () {
	$presenter = new NoticePresenter();
	$presenter->setPrimaryTemplate(true);
	$presenter->notice = new PersistentNotice('app.notice');

	$presenter->renderPage();

	Assert::true($presenter->isControlInvalid('body'));
	Assert::false($presenter->isControlInvalid('persistentNotice'));
});


test('signal, ktery panel zalozi, ho prekresli i pri castecnem prekresleni', function () {
	$presenter = new NoticePresenter();
	$presenter->setPrimaryTemplate(true);

	$presenter->ajaxSignal(function (NoticePresenter $presenter) {
		$presenter->notice = new PersistentNotice('app.notice', ['time' => '14:30']);
		$presenter->redrawControl('flashes');
	});
	$presenter->renderPage();

	Assert::true($presenter->isControlInvalid('persistentNotice'));
	Assert::false($presenter->isControlInvalid('body'));
});


test('signal, ktery panel zrusi nebo zmeni, ho prekresli', function () {
	foreach ([null, new PersistentNotice('app.notice', ['time' => '15:00']), new PersistentNotice('app.notice', ['time' => '14:30'], ajax: true)] as $after) {
		$presenter = new NoticePresenter();
		$presenter->setPrimaryTemplate(true);
		$presenter->notice = new PersistentNotice('app.notice', ['time' => '14:30']);

		$presenter->ajaxSignal(function (NoticePresenter $presenter) use ($after) {
			$presenter->notice = $after;
			$presenter->redrawControl('flashes');
		});
		$presenter->renderPage();

		Assert::true($presenter->isControlInvalid('persistentNotice'));
	}
});


/**
 * Rozbaleni vetve stromu gridu (getChildren) vlozi kazdy snippet odpovedi mezi radky jako polozku
 * stromu. Panel, ktery se nezmenil, v odpovedi byt nesmi.
 */
test('castecne prekresleni bez zmeny panelu panel neprekresli', function () {
	$presenter = new NoticePresenter();
	$presenter->setPrimaryTemplate(true);
	$presenter->notice = new PersistentNotice('app.notice', ['time' => '14:30'], link: '/portal?do=send&_sec=abc', linkLabel: 'app.sendNow');

	$presenter->ajaxSignal(function (NoticePresenter $presenter) {
		// getPersistentNotice() vraci pokazde novou instanci se stejnymi hodnotami
		$presenter->notice = new PersistentNotice('app.notice', ['time' => '14:30'], link: '/portal?do=send&_sec=abc', linkLabel: 'app.sendNow');
		$presenter->redrawControl('items');
	});
	$presenter->renderPage();

	Assert::false($presenter->isControlInvalid('persistentNotice'));
	Assert::false($presenter->isControlInvalid('body'));
});


test('castecne prekresleni bez signalu panel neprekresli', function () {
	$presenter = new NoticePresenter();
	$presenter->setPrimaryTemplate(true);
	$presenter->notice = new PersistentNotice('app.notice');
	$presenter->redrawControl('flashes');

	$presenter->renderPage();

	Assert::false($presenter->isControlInvalid('persistentNotice'));
});


test('mimo prihlasenou cast se panel neprekresluje', function () {
	$presenter = new NoticePresenter();

	$presenter->ajaxSignal(function (NoticePresenter $presenter) {
		$presenter->notice = new PersistentNotice('app.notice');
		$presenter->redrawControl('flashes');
	});
	$presenter->renderPage();

	Assert::false($presenter->isControlInvalid('persistentNotice'));
});


test('panel pred signalem si pamatuje processSignal() traitu a CSRF kontrola zustava', function () {
	$method = new ReflectionMethod(NoticePresenter::class, 'processSignal');

	Assert::contains('rememberPersistentNoticesBeforeSignal', implode('', array_slice(
		file($method->getFileName()),
		$method->getStartLine() - 1,
		$method->getEndLine() - $method->getStartLine() + 1,
	)));
	Assert::true(method_exists(NoticePresenter::class, 'signalCsrfProcessSignal'));
});


test('rychla lista se prekresluje jen v primarni sablone - stranky bez ni (prihlaseni) nemaji uzivatele ani menu', function () {
	$plain = new NoticePresenter();
	$plain->renderPage();
	Assert::true($plain->isControlInvalid('body'));
	foreach (['quickbar', 'quickbarMenu', 'quickbarNav', 'quickbarNavPanels'] as $snippet) {
		Assert::false($plain->isControlInvalid($snippet), $snippet);
	}

	$primary = new NoticePresenter();
	$primary->setPrimaryTemplate(true);
	$primary->renderPage();
	foreach (['quickbar', 'quickbarMenu', 'quickbarNav', 'quickbarNavPanels'] as $snippet) {
		Assert::true($primary->isControlInvalid($snippet), $snippet);
	}
});
