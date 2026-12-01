<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Core;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\FancyAdmin\Model\FancyAdmin;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery;
use ADT\FancyAdmin\Model\Queries\Factories\AccountQueryFactory;
use ADT\FancyAdmin\Model\Security\SecurityUser;
use ADT\Routing\RouteList;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;
use Nette\Routing\Route as RouteAlias;

class FancyAdminRouter
{
	private ?FancyAdminCustomerRouteList $customerRouteList = null;
	private ?FancyAdminRouteList $backofficeRouteList = null;
	private ?FancyAdminRouteList $portalRouteList = null;
	private ?RouteList $routeList = null;

	public function __construct(
		protected FancyAdmin $administration,
		protected SecurityUser $securityUser,
		protected EntityManagerInterface $em,
		protected AccountQueryFactory $accountQueryFactory,
	) {}

	public function getCustomerRouteList(): FancyAdminCustomerRouteList
	{
		if ($this->customerRouteList === null) {
			$this->customerRouteList = new FancyAdminCustomerRouteList(
				'PortalCustomer',
				$this->administration,
				$this->securityUser,
				$this->em,
				$this->accountQueryFactory
			);

			$this->customerRouteList->addRoute('<presenter>/<id \d+>', [
				'presenter' => 'Home',
				'action' => 'detail',
			]);

			$this->customerRouteList->addRoute('<presenter>[/<id \d+>][/<action>]', [
				'presenter' => 'Home',
				'action' => 'default',
			]);
		}

		return $this->customerRouteList;
	}

	public function getBackofficeRouteList(): FancyAdminRouteList
	{
		if ($this->backofficeRouteList === null) {
			$this->backofficeRouteList = new FancyAdminRouteList(
				'PortalBackoffice',
				$this->administration,
				$this->securityUser,
				$this->em,
				$this->accountQueryFactory
			);

			$this->backofficeRouteList->addRoute('<presenter>/<id \d+>', [
				'presenter' => 'Home',
				'action' => 'detail',
			]);

			$this->backofficeRouteList->addRoute('<presenter>[/<id \d+>][/<action>]', [
				'presenter' => 'Home',
				'action' => 'default',
			]);
		}

		return $this->backofficeRouteList;
	}

	/**
	 * Vrátí route list pro Keycloak auth/logout.
	 * Tyto routy musí být zaregistrovány PŘED FancyAdmin catch-all routami.
	 * Vrací null pokud Keycloak není zapnutý.
	 */
	public function getKeycloakRouteList(): ?RouteList
	{
		if (!$this->administration->isKeycloakEnabled()) {
			return null;
		}

		$adminHost = $this->getBackofficeRouteList()->getAdminHost();
		$keycloakRoutes = new RouteList('Portal');
		$keycloakRoutes->addRoute($adminHost . '/keycloak-auth/<action>', [
			'presenter' => 'KeycloakAuth',
		]);
		$keycloakRoutes->addRoute($adminHost . '/keycloak-log/<action>', [
			'presenter' => 'KeycloakLog',
		]);

		return $keycloakRoutes;
	}

	public function getPortalRouteList(): FancyAdminRouteList
	{
		if ($this->portalRouteList === null) {
			$this->portalRouteList = new FancyAdminRouteList(
				'Portal',
				$this->administration,
				$this->securityUser,
				$this->em,
				$this->accountQueryFactory
			);

			// Verejny (bez prihlaseni) - prohlizec si manifest stahuje bez cookies
			$this->portalRouteList->addRoute('manifest.webmanifest', [
				'presenter' => 'Manifest',
				'action' => 'default',
			]);

			$this->portalRouteList->addRoute('sign/in', [
				'presenter' => 'Sign',
				'action' => 'in',
			]);

			$this->portalRouteList->addRoute('sign/out', [
				'presenter' => 'Sign',
				'action' => 'out',
			]);

			$this->portalRouteList->addRoute('sign/two-factor', [
				'presenter' => 'Sign',
				'action' => 'twoFactor',
			]);

			$this->portalRouteList->addRoute('sign/new-password', [
				'presenter' => 'Sign',
				'action' => 'newPassword',
			]);

			$this->portalRouteList->addRoute('sign/password-set', [
				'presenter' => 'Sign',
				'action' => 'passwordSet',
			]);

			if ($this->administration->isLostPasswordEnabled()) {
				$this->portalRouteList->addRoute('sign/lost-password', [
					'presenter' => 'Sign',
					'action' => 'lostPassword',
				]);
			}

			if ($this->administration->isMcpOAuthEnabled()) {
				$this->portalRouteList->addRoute('oauth/authorize', [
					'presenter' => 'AiMcpAuthorize',
					'action' => 'default',
				]);
				$this->portalRouteList->addRoute('oauth/<action token|register>', [
					'presenter' => 'AiMcpOAuth',
				]);
			}

			if ($this->administration->isKeycloakEnabled()) {
				$this->portalRouteList->addRoute('keycloak-auth/<action>', [
					'presenter' => 'KeycloakAuth',
				]);
				$this->portalRouteList->addRoute('keycloak-log/<action>', [
					'presenter' => 'KeycloakLog',
				]);
			}
		}

		return $this->portalRouteList;
	}

	/**
	 * Metadata OAuth MCP klientů (RFC 9728, RFC 8414) - vždy na kořeni domény administrace, i když
	 * administrace sama běží pod cestou (`example.com/admin`). Cesta za well-known (`/mcp`) je cesta
	 * MCP endpointu, metadata jsou pro všechny stejná.
	 */
	public function getMcpOAuthWellKnownRouteList(): ?RouteList
	{
		if (!$this->administration->isMcpOAuthEnabled()) {
			return null;
		}

		$origin = preg_match('~^(https://[^/]+)~', $this->getPortalRouteList()->getAdminHost(), $m) ? $m[1] : '';
		$routes = new RouteList('Portal');
		$routes->addRoute($origin . '/.well-known/oauth-protected-resource[/<path .+>]', [
			'presenter' => 'AiMcpOAuth',
			'action' => 'resource',
		]);
		$routes->addRoute($origin . '/.well-known/oauth-authorization-server[/<path .+>]', [
			'presenter' => 'AiMcpOAuth',
			'action' => 'server',
		]);

		return $routes;
	}

	/**
	 * Vrátí kombinovaný route list (portal + customer + backoffice).
	 */
	public function getRouteList(): RouteList
	{
		if ($this->routeList === null) {
			$this->routeList = new RouteList();
			if ($wellKnown = $this->getMcpOAuthWellKnownRouteList()) {
				$this->routeList->add($wellKnown);
			}
			$this->routeList->add($this->getPortalRouteList());
			// Single-tenant nemá zákaznický portál (stojí na vybraném účtu v URL)
			if ($this->administration->isMultiTenant()) {
				$this->routeList->add($this->getCustomerRouteList());
			}
			$this->routeList->add($this->getBackofficeRouteList());
		}

		return $this->routeList;
	}

	public function createFilterByQueryObject(BaseQuery $query): array
	{
		return [
			RouteAlias::FilterIn => function ($entity) use ($query) {
				if ($entity = $query->byId($entity)->fetchOneOrNull()) {
					return $entity;
				}

				throw new BadRequestException(httpCode: IResponse::S404_NotFound);
			},
			RouteAlias::FilterOut => fn(Entity $entity) => $entity->getId()
		];
	}
}
