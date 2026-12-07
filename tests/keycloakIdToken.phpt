<?php

declare(strict_types=1);

use ADT\FancyAdmin\Model\Security\Keycloak\Keycloak;
use ADT\FancyAdmin\Tests\Fixtures\KeycloakFactory;
use ADT\FancyAdmin\Tests\Fixtures\TestSession;
use Firebase\JWT\JWT;
use Nette\Caching\Cache;
use Nette\Caching\Storages\MemoryStorage;
use Tester\Assert;

/**
 * Ověření id_tokenu (nález SEC-007): podpis proti JWKS realmu, iss, aud/azp, exp a nonce.
 * Dřív se při výpadku userinfo použil payload id_tokenu bez jakékoli kontroly - přijal i alg none.
 */

require __DIR__ . '/bootstrap.php';


function rsaKey(): OpenSSLAsymmetricKey
{
	return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
}

function b64url(string $data): string
{
	return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function keycloakWithKey(OpenSSLAsymmetricKey $key): Keycloak
{
	$keycloak = KeycloakFactory::create(new TestSession());
	$details = openssl_pkey_get_details($key);
	$cache = new Cache(new MemoryStorage(), 'keycloak-jwks');
	$cache->save('jwks:default', ['keys' => [[
		'kid' => 'k1', 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
		'n' => b64url($details['rsa']['n']), 'e' => b64url($details['rsa']['e']),
	]]]);
	new ReflectionProperty(Keycloak::class, 'jwksCache')->setValue($keycloak, $cache);

	return $keycloak;
}

function claims(array $override = []): array
{
	return $override + [
		'iss' => KeycloakFactory::HOST_URL . '/realms/' . KeycloakFactory::REALM,
		'aud' => KeycloakFactory::CLIENT_ID,
		'sub' => 'sub-jan',
		'email' => 'jan@example.com',
		'nonce' => 'nonce-1',
		'iat' => time(),
		'exp' => time() + 300,
	];
}

function sign(OpenSSLAsymmetricKey $key, array $claims): string
{
	openssl_pkey_export($key, $pem);

	return JWT::encode($claims, $pem, 'RS256', 'k1');
}

function verify(Keycloak $keycloak, string $token, ?string $nonce = 'nonce-1'): ?array
{
	return new ReflectionMethod($keycloak, 'verifyIdToken')->invoke($keycloak, $token, $nonce);
}


// Neplatný podpis smaže JWKS z cache (rotace klíčů v Keycloaku) a další ověření by je stahovalo
// přes HTTP - každý test má proto vlastní instanci
$key = rsaKey();


test('platny token projde a vrati claims', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::same('sub-jan', verify($keycloak, sign($key, claims()))['sub']);
});


test('token podepsany jinym klicem neprojde', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::null(verify($keycloak, sign(rsaKey(), claims())));
});


test('nepodepsany token (alg none) neprojde', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	$token = b64url('{"alg":"none","typ":"JWT"}') . '.' . b64url(json_encode(claims())) . '.';

	Assert::null(verify($keycloak, $token));
});


test('cizi issuer, audience a azp neprojdou', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::null(verify($keycloak, sign($key, claims(['iss' => 'https://evil.example/realms/' . KeycloakFactory::REALM]))));
	Assert::null(verify($keycloak, sign($key, claims(['aud' => 'jiny-klient']))));
	Assert::null(verify($keycloak, sign($key, claims(['aud' => [KeycloakFactory::CLIENT_ID, 'jiny-klient'], 'azp' => 'jiny-klient']))));
	Assert::notNull(verify($keycloak, sign($key, claims(['aud' => [KeycloakFactory::CLIENT_ID, 'jiny-klient'], 'azp' => KeycloakFactory::CLIENT_ID]))));
});


test('interni issuer (baseUrl) projde', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::notNull(verify($keycloak, sign($key, claims(['iss' => 'https://internal.example.com/realms/' . KeycloakFactory::REALM]))));
});


test('prosly token neprojde, drobny posun hodin ano', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::null(verify($keycloak, sign($key, claims(['exp' => time() - 120]))));
	Assert::notNull(verify($keycloak, sign($key, claims(['iat' => time() + 30]))));
});


test('nonce musi odpovidat autorizacnimu requestu', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	Assert::null(verify($keycloak, sign($key, claims(['nonce' => 'nonce-z-jineho-prihlaseni']))));
	Assert::null(verify($keycloak, sign($key, array_diff_key(claims(), ['nonce' => true]))));
	// refresh token nonce neoveruje
	Assert::notNull(verify($keycloak, sign($key, claims(['nonce' => 'cokoli'])), null));
});


test('leeway knihovny se po overeni vrati', function () use ($key) {
	$keycloak = keycloakWithKey($key);
	JWT::$leeway = 0;
	verify($keycloak, sign($key, claims()));

	Assert::same(0, JWT::$leeway);
});
