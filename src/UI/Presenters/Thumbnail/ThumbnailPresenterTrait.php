<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\Thumbnail;

use ADT\FancyAdmin\Model\Images\Thumbnails;
use ImagickException;
use Nette\Application\BadRequestException;
use Nette\Application\Request;
use Nette\Application\Response;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\Responses\RedirectResponse;
use Nette\DI\Attributes\Inject;
use Nette\Http\IRequest;
use Nette\Http\IResponse;

/**
 * Náhled fotky, který ještě není v úložišti (Thumbnails::url() ho jen poskládá): vyrobí ho a pošle. Další požadavky
 * na stejnou adresu obslouží rovnou web server z úložiště (u úložiště na disku), k aplikaci dojdou jen chybějící.
 * Holý presenter - bez session, CSRF a přihlášení (náhledy veřejných fotek). Jméno náhledu = parametr `name` routy,
 * vyrobí se jen pro rozměry míst z konfigurace a jen k existujícímu originálu, jinak 404.
 */
trait ThumbnailPresenterTrait
{
	#[Inject]
	public Thumbnails $thumbnails;


	public function run(Request $request): Response
	{
		$name = (string) $request->getParameter('name');
		try {
			if (!$this->thumbnails->create($name)) {
				throw new BadRequestException('Náhled ' . $name . ' není náhled některého místa, nebo k němu chybí originál.', IResponse::S404_NotFound);
			}
		} catch (ImagickException $e) {
			// fotka, kterou ImageMagick nepřečte (chybu zalogoval Thumbnails::create()) - prohlížeč ji ukázat může
			$original = $this->thumbnails->getOriginalUrl($name);
			if ($original === null) {
				throw new BadRequestException('', IResponse::S404_NotFound, $e);
			}
			return new RedirectResponse($original, IResponse::S302_Found);
		}

		$storage = $this->thumbnails->getThumbnailStorage();
		$size = $storage->getSize($name);
		return new CallbackResponse(static function (IRequest $httpRequest, IResponse $httpResponse) use ($storage, $name, $size): void {
			$httpResponse->setContentType('image/webp');
			$httpResponse->setHeader('Cache-Control', 'public, max-age=31536000, immutable');
			$httpResponse->setHeader('X-Content-Type-Options', 'nosniff');
			if ($size !== null) {
				$httpResponse->setHeader('Content-Length', (string) $size);
			}
			if ($httpRequest->getMethod() === 'HEAD') {
				return;
			}
			$stream = $storage->read($name);
			try {
				fpassthru($stream);
			} finally {
				fclose($stream);
			}
		});
	}
}
