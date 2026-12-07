<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Tablet\TabletSignAuditLog;
use ADT\FancyAdmin\Model\Tablet\TabletSignAuditRenderer;
use ADT\FancyAdmin\Tests\Fixtures\TestHttpResponse;
use ADT\FancyAdmin\Tests\Fixtures\TestTranslator;
use Tester\Assert;

/**
 * Inline styly vs. CSP se style-src bez 'unsafe-inline'.
 *
 * Projekt, ktery z style-src 'unsafe-inline' vyhodi, ma v nem 'nonce'. Prohlizec pak zahodi kazdy
 * atribut style z HTML (nonce na atribut nejde dat) i <style> bez nonce - pruh widgetu, barvy
 * nebo rozlozeni tise zmizi. CSSOM (el.style.foo, setProperty) CSP neblokuje.
 *
 * E-mailove sablony (Model/Mailer/templates) inline styly potrebuji a CSP prohlizece se jich netyka.
 */

require __DIR__ . '/bootstrap.php';


const SRC_DIR = __DIR__ . '/../src';
const JS_DIR = __DIR__ . '/../assets/js';
const MAIL_TEMPLATES = '/Model/Mailer/templates/';

/** @return array<string, string> relativni cesta => obsah */
function sources(string $dir, string $extension): array
{
	$dir = (string) realpath($dir);
	$files = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
		if ($file->isFile() && $file->getExtension() === $extension && !str_contains($file->getPathname(), MAIL_TEMPLATES)) {
			$files[substr($file->getPathname(), strlen(dirname($dir)) + 1)] = (string) file_get_contents($file->getPathname());
		}
	}

	ksort($files);

	return $files;
}

/** @return list<string> nalezy "soubor: shoda" */
function matches(array $sources, string $pattern): array
{
	$found = [];
	foreach ($sources as $path => $source) {
		preg_match_all($pattern, $source, $m);
		foreach ($m[0] as $match) {
			$found[] = $path . ': ' . $match;
		}
	}

	return $found;
}

function stripLatteComments(string $source): string
{
	return (string) preg_replace('~\{\*.*?\*\}~s', '', $source);
}

const STYLE_ATTRIBUTE = '~\sstyle\s*=\s*\\\\?["\']~i';


test('sablony balicku nemaji atribut style', function () {
	$latte = array_map(stripLatteComments(...), sources(SRC_DIR, 'latte'));

	Assert::same([], matches($latte, STYLE_ATTRIBUTE));
	Assert::same([], matches($latte, '~n:attr\s*=\s*"[^"]*\bstyle\s*:~'));
});


test('kazdy <style> v sablonach balicku ma n:nonce', function () {
	$latte = array_map(stripLatteComments(...), sources(SRC_DIR, 'latte'));

	Assert::same([], matches($latte, '~<style\b(?![^>]*\sn:nonce\b)[^>]*>~i'));
});


test('PHP kod balicku nesklada atribut style', function () {
	$php = sources(SRC_DIR, 'php');

	Assert::same([], matches($php, STYLE_ATTRIBUTE));
	Assert::same([], matches($php, '~[\'"]style[\'"]\s*(,|=>)|->(set)?style\(~i'));
	// <style> v PHP si nonce bere z hlavicky sam, viz test nize
	Assert::same(['src/Model/Tablet/TabletSignAuditRenderer.php'], array_keys(array_filter($php, fn(string $source) => str_contains($source, '<style'))));
});


test('JS balicku nezapisuje atribut style ani <style>', function () {
	$js = sources(JS_DIR, 'js') + sources(SRC_DIR, 'js');

	Assert::same([], matches($js, STYLE_ATTRIBUTE));
	Assert::same([], matches($js, '~(setAttribute|\.attr)\(\s*[\'"]style[\'"]|createElement\(\s*[\'"]style[\'"]|<style\b~i'));
});


test('auditni stopa podpisu na tabletu da <style> nonce z CSP odpovedi', function () {
	$log = TabletSignAuditLog::fromJson(json_encode([
		'format' => TabletSignAuditLog::FORMAT,
		'envelope' => ['id' => 'E1', 'title' => 'Smlouva', 'timezone' => 'Europe/Prague', 'requestedAt' => '2026-12-01T10:00:00+01:00', 'openedAt' => null, 'completedAt' => '2026-12-01T10:05:00+01:00'],
		'documents' => [],
		'signers' => [],
	]));

	Assert::contains('<style>', new TabletSignAuditRenderer(new TestTranslator())->render($log));

	$httpResponse = new TestHttpResponse();
	$httpResponse->setHeader('Content-Security-Policy', "script-src 'nonce-q1w2e3r4T5Y6u7i8O9p0+/==' 'self'; style-src 'self' 'nonce-q1w2e3r4T5Y6u7i8O9p0+/=='");

	Assert::contains('<style nonce="q1w2e3r4T5Y6u7i8O9p0+/==">', new TabletSignAuditRenderer(new TestTranslator(), $httpResponse)->render($log));
});


test('vzory poznaji atribut style', function () {
	Assert::same(['a:  style="'], matches(['a' => 'x = \'<i style="color: red">\''], STYLE_ATTRIBUTE));
	Assert::same(['a:  style=\\"'], matches(['a' => '"<i style=\\"color: red\\">"'], STYLE_ATTRIBUTE));
	Assert::same(['a: <style>'], matches(['a' => '<style>a{}</style><style n:nonce>b{}</style>'], '~<style\b(?![^>]*\sn:nonce\b)[^>]*>~i'));
	Assert::same([], matches(['a' => '<i class="list-unstyled" data-title-style="caps">'], STYLE_ATTRIBUTE));
	Assert::same('<p></p>', stripLatteComments('<p>{* <span style="x"> *}</p>'));
});
