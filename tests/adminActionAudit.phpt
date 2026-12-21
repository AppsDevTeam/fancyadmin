<?php

declare(strict_types=1);

use ADT\DoctrineAuthenticator\OTP\OnetimeTokenService;
use ADT\FancyAdmin\Model\Audit\AdminActionAudit;
use ADT\FancyAdmin\Tests\Fixtures\TestAdminActionAudit;
use ADT\FancyAdmin\Tests\Fixtures\TestEntityManager;
use ADT\FancyAdmin\Tests\Fixtures\TestIdentity;
use ADT\FancyAdmin\UI\Components\Grids\Traits\SignInAsIdentity\SignInAsIdentity;
use Nette\Application\AbortException;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Tester\Assert;

/**
 * Zásahy správce do cizí identity v audit_log - přihlášení za ni a odeslání odkazu na heslo.
 *
 * Na identitě se při nich nic nezmění, change_log je tedy nezachytí. Aktérem je správce,
 * cílová identita je v payloadu - jinak by v auditu bylo jen přihlášení cílové identity
 * a nikdo by nevěděl, že ji tam poslal správce.
 */

require __DIR__ . '/bootstrap.php';


function admin(): TestIdentity
{
	return new TestIdentity()->setId(1)->setFirstName('Ada')->setLastName('Admin')->setEmail('ada@example.com');
}

function target(): TestIdentity
{
	return new TestIdentity()->setId(42)->setFirstName('Jan')->setLastName('Novák')->setEmail('jan@example.com');
}


final class SignInAsPresenter extends Presenter
{
	public function link(string $destination, $args = []): string
	{
		return 'https://admin.example.com/?token=' . $args['token'];
	}

	public function sendPayload(): void
	{
		throw new AbortException();
	}
}

final class SignInAsHost extends Control
{
	use SignInAsIdentity;

	public function __construct(AdminActionAudit $audit, public readonly SignInAsPresenter $presenter = new SignInAsPresenter())
	{
		$this->_adminActionAudit = $audit;
		$this->_onetimeTokenService = new OnetimeTokenService(new TestEntityManager());
	}

	public function getPresenter(bool $throw = true): ?Presenter
	{
		return $this->presenter;
	}

	public function signInAs(TestIdentity $identity): void
	{
		$this->createSignAsIdentityLink($identity);
	}
}


test('prihlaseni za jinou identitu zapise spravce jako aktera a cilovou identitu do payloadu', function () {
	$host = new SignInAsHost(TestAdminActionAudit::create(admin: admin()));

	$inserts = TestAdminActionAudit::inserts(fn() => Assert::exception(fn() => $host->signInAs(target()), AbortException::class));

	Assert::count(1, $inserts);
	$data = $inserts[0]['data'];
	Assert::same('impersonation', $data['action']);
	Assert::same('success', $data['outcome']);
	Assert::same('1', $data['createdById']);
	Assert::same('Ada Admin', $data['createdByLabel']);
	Assert::same('10.0.0.1', $data['sourceIp']);
	Assert::same(['targetId', 'targetLabel', 'targetEmail', 'linkExpiresAt'], array_keys($data['payload']));
	Assert::same(['42', 'Jan Novák', 'jan@example.com'], array_slice(array_values($data['payload']), 0, 3));
	Assert::match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$~', $data['payload']['linkExpiresAt']);

	// Přihlašovací odkaz do auditu nesmí - platí 15 minut a přihlásí kohokoli, kdo ho z auditu přečte
	$token = substr($host->presenter->payload->signAsIdentityLink, strlen('https://admin.example.com/?token='));
	Assert::notSame('', $token);
	Assert::notContains($token, json_encode($data));
});


test('odkaz na heslo poslany spravcem', function () {
	$audit = TestAdminActionAudit::create(admin: admin());

	$inserts = TestAdminActionAudit::inserts(function () use ($audit) {
		$audit->passwordReset(target(), AdminActionAudit::METHOD_EMAIL_LINK, AdminActionAudit::SOURCE_RESET_ACTION);
		$audit->passwordReset(target(), AdminActionAudit::METHOD_SSO, AdminActionAudit::SOURCE_RESET_ACTION, failureReason: 'not_found');
	});

	Assert::same(['password_reset', 'password_reset'], array_column(array_column($inserts, 'data'), 'action'));
	Assert::same(['success', 'failure'], array_column(array_column($inserts, 'data'), 'outcome'));
	Assert::same('1', $inserts[0]['data']['createdById']);
	Assert::same(
		['targetId' => '42', 'targetLabel' => 'Jan Novák', 'targetEmail' => 'jan@example.com', 'method' => 'email_link', 'source' => 'reset_action'],
		$inserts[0]['data']['payload'],
	);
	Assert::same(
		['targetId' => '42', 'targetLabel' => 'Jan Novák', 'targetEmail' => 'jan@example.com', 'method' => 'sso', 'source' => 'reset_action', 'reason' => 'not_found'],
		$inserts[1]['data']['payload'],
	);
});


test('odblokovani uctu spravcem', function () {
	$audit = TestAdminActionAudit::create(admin: admin());

	$inserts = TestAdminActionAudit::inserts(fn() => $audit->accountUnlock(target()));

	Assert::count(1, $inserts);
	Assert::same('account_unlock', $inserts[0]['data']['action']);
	Assert::same('success', $inserts[0]['data']['outcome']);
	Assert::same('1', $inserts[0]['data']['createdById']);
	Assert::same(
		['targetId' => '42', 'targetLabel' => 'Jan Novák', 'targetEmail' => 'jan@example.com'],
		$inserts[0]['data']['payload'],
	);
});


test('identita bez jmena ma v payloadu jako popisek e-mail', function () {
	$audit = TestAdminActionAudit::create(admin: admin());
	$inserts = TestAdminActionAudit::inserts(fn() => $audit->passwordReset(
		new TestIdentity()->setId(7)->setEmail('bez.jmena@example.com'),
		AdminActionAudit::METHOD_EMAIL_LINK,
		AdminActionAudit::SOURCE_IDENTITY_FORM,
	));

	Assert::same('bez.jmena@example.com', $inserts[0]['data']['payload']['targetLabel']);
});


test('vypnuty audit nezapisuje nic a projektu bez entity AuditLog nevadi', function () {
	$audit = TestAdminActionAudit::create(enabled: false, admin: admin(), withAuditEntity: false);

	Assert::same([], TestAdminActionAudit::inserts(function () use ($audit) {
		$audit->impersonation(target(), new DateTimeImmutable('+15 minutes'));
		$audit->passwordReset(target(), AdminActionAudit::METHOD_EMAIL_LINK, AdminActionAudit::SOURCE_RESET_ACTION);
		$audit->accountUnlock(target());
	}));

	$host = new SignInAsHost($audit);
	Assert::exception(fn() => $host->signInAs(target()), AbortException::class);
});
