<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\SessionMaxDurationCallback;
use ADT\FancyAdmin\Tests\Fixtures\TestAclRole;
use ADT\FancyAdmin\Tests\Fixtures\TestForeignIdentity;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function identityWithMaxDurations(?int ...$minutes): TestIdentity
{
	$identity = new TestIdentity();

	foreach ($minutes as $_i => $_minutes) {
		$identity->addRole(new TestAclRole('role' . $_i)->setSessionMaxDurationMinutes($_minutes));
	}

	return $identity;
}


test('cizi identita se neresi', function () {
	Assert::null(new SessionMaxDurationCallback()(new TestForeignIdentity()));
});


test('identita bez roli ani bez limitu zadny limit nema', function () {
	Assert::null(new SessionMaxDurationCallback()(new TestIdentity()));
	Assert::null(new SessionMaxDurationCallback()(identityWithMaxDurations(null)));
});


test('limit role plati i bez politiky hesel', function () {
	Assert::same('480 minutes', new SessionMaxDurationCallback()(identityWithMaxDurations(480)));
});


test('z vic roli plati nejkratsi limit a role bez limitu ho nezrusi', function () {
	Assert::same('60 minutes', new SessionMaxDurationCallback()(identityWithMaxDurations(null, 480, 60)));
});


test('nesmyslny pocet minut se ignoruje', function () {
	Assert::null(new SessionMaxDurationCallback()(identityWithMaxDurations(0, -5)));
});
