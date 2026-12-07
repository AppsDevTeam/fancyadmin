<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\OTP\OnetimeToken;
use ADT\FancyAdmin\Model\Security\OnetimeTokenSettings;
use Tester\Assert;

/**
 * Nastavení jednorázových kódů a odkazů (OnetimeTokenSettings): callback zneplatnění ostatních tokenů příjemce.
 */

require __DIR__ . '/bootstrap.php';

/** @param array<string, mixed> $values */
function onetimeTokenSettings(array $values): OnetimeTokenSettings
{
	return new class ($values) extends OnetimeTokenSettings {
		/** @param array<string, mixed> $values */
		public function __construct(private readonly array $configured)
		{
		}

		protected function getValues(): array
		{
			return $this->configured;
		}
	};
}

$token = (new ReflectionClass(OnetimeToken::class))->newInstanceWithoutConstructor();

test('bez nastaveni se ostatni tokeny nezneplatnuji', function () use ($token) {
	Assert::false(onetimeTokenSettings([])($token));
});

test('zapnute nastaveni zneplatnuje, neplatna hodnota bere vychozi', function () use ($token) {
	Assert::true(onetimeTokenSettings(['invalidateOtherTokens' => true])($token));
	Assert::false(onetimeTokenSettings(['invalidateOtherTokens' => 'ano'])($token));
});

test('pevne nastaveni z konfigurace databazi necte', function () use ($token) {
	Assert::true((new OnetimeTokenSettings(fixedValues: ['invalidateOtherTokens' => true]))($token));
	Assert::false((new OnetimeTokenSettings())($token));
});
