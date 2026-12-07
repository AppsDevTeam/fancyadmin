<?php

namespace ADT\FancyAdmin\UI\Presenters\Manifest;

use ADT\FancyAdmin\DI\Injects\FancyAdminInject;
use JetBrains\PhpStorm\NoReturn;
use Nette\Application\Responses\TextResponse;
use Nette\Utils\Json;

/**
 * Web manifest administrace: nazev a ikona aplikace pridane na plochu / domovskou
 * obrazovku. Odvozuje se z konfigurace projektu (projectName, appIconsDir), takze novy
 * projekt nemusi nic upravovat.
 */
trait ManifestPresenterTrait
{
	use FancyAdminInject;

	#[NoReturn]
	public function actionDefault(): void
	{
		$this->getHttpResponse()->setContentType('application/manifest+json', 'utf-8');
		$this->sendResponse(new TextResponse(Json::encode($this->_fancyAdmin->createWebManifest(), pretty: true)));
	}
}
