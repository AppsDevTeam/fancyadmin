<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Forms\Image;

use ADT\FancyAdmin\DI\Injects\ImageUploadInject;
use ADT\FancyAdmin\DI\Injects\ThumbnailsInject;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Entities\Traits\HasImageFocus;
use ADT\FancyAdmin\Model\Images\Attributes\Thumbnails as ThumbnailsAttribute;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use Nette\Forms\Container;
use Nette\Forms\Controls\UploadControl;
use Nette\Http\FileUpload;
use Nette\Utils\ArrayHash;
use Nette\Utils\Html;
use ReflectionProperty;
use Stringable;

/**
 * Fotka ve formuláři administrace (images.enabled, docs/images.md): nahrání v originální kvalitě (ImageUpload),
 * náhled uložené fotky, odebrání volitelné fotky a výběr bodu ořezu. Pro formulář projektu, který používá BaseFormTrait
 * (překladač $_translator):
 *
 *     $this->addImage($form, 'photo', $person->getPhoto(), 'app.forms.person.photo', focus: ['team', 'profile']);
 *     ...
 *     $this->saveImages($person, $values, 'photo');   // v processForm() před flush
 *
 * Ovládací prvky mají jména `<vlastnost>Upload`, `<vlastnost>Remove`, `<vlastnost>FocusX` a `<vlastnost>FocusY` -
 * doctrine-forms je na entitu nenamapuje, zápis dělá saveImages().
 */
trait ImageFieldsTrait
{
	use ImageUploadInject;
	use ThumbnailsInject;

	protected const string IMAGE_UPLOAD = 'Upload';
	protected const string IMAGE_REMOVE = 'Remove';
	protected const string IMAGE_FOCUS_X = 'FocusX';
	protected const string IMAGE_FOCUS_Y = 'FocusY';


	/**
	 * Nahrávací pole fotky do vlastnosti typu File. U uložené fotky ukáže náhled; povinná je jen, dokud chybí, volitelná
	 * dostane zaškrtávátko pro odstranění.
	 *
	 * $focus = místa (fancyadmin.images.places), kde web fotku ořízne: místo náhledu celá fotka, klik vybere bod, který
	 * má zůstat vidět (soubor s HasImageFocus), vedle náhledy ořezu pro každé místo.
	 *
	 * @param list<string> $focus
	 */
	protected function addImage(Container $container, string $property, ?File $current, string|Stringable $label, bool $required = false, ?string $description = null, array $focus = [], bool $svg = false): UploadControl
	{
		$upload = $this->_imageUpload->addRules($container->addUpload($property . self::IMAGE_UPLOAD, $label), $svg);

		$content = Html::el();
		if ($focus !== []) {
			$content->addHtml($this->imageFocusPicker($container, $property, $upload, $current, $focus));
		} elseif ($current !== null) {
			$content->addHtml($this->imagePreview($current));
		}
		$content->addHtml(Html::el('small', ['class' => 'form-text text-muted d-block'])
			->setText($description !== null
				? $this->_translator->translate($description)
				// %size% dosazuje formulář - ne každý překladač parametry umí
				: str_replace('%size%', (string) (int) round($this->_imageUpload->getMaxFileSize() / 1024 / 1024), (string) $this->_translator->translate('fcadmin.images.descriptions.upload'))));
		$upload->setOption('description', $content);

		if ($current === null) {
			if ($required) {
				$upload->setRequired('fcadmin.images.errors.required');
			}
		} elseif (!$required) {
			$container->addCheckbox($property . self::IMAGE_REMOVE, 'fcadmin.images.labels.remove');
		}
		return $upload;
	}


	/**
	 * Zapíše fotky z addImage(): nahraná nahradí současnou (starou smaže orphanRemoval vazby), zaškrtnuté odstranění
	 * volitelnou vynuluje, bod ořezu patří fotce, která po zápisu zůstala (u nově vybrané ho JS vynuluje). Náhledy pro
	 * místa z #[Thumbnails] vlastnosti a pro náhled v administraci vzniknou po flush (s async fronta).
	 *
	 * @param iterable<string, mixed>|ArrayHash<mixed> $values hodnoty kontejneru s ovládacími prvky
	 */
	protected function saveImages(object $entity, iterable $values, string ...$properties): void
	{
		$values = $values instanceof ArrayHash ? (array) $values : iterator_to_array($values);
		foreach ($properties as $property) {
			$setter = 'set' . ucfirst($property);
			$upload = $values[$property . self::IMAGE_UPLOAD] ?? null;
			$uploaded = $upload instanceof FileUpload && $upload->isOk();
			if ($uploaded) {
				$entity->$setter($this->_imageUpload->createFile($upload));
			} elseif (!empty($values[$property . self::IMAGE_REMOVE])) {
				$entity->$setter(null);
			}

			$file = $entity->{'get' . ucfirst($property)}();
			if (!$file instanceof File) {
				continue;
			}
			if ($file instanceof HasImageFocus && array_key_exists($property . self::IMAGE_FOCUS_X, $values)) {
				$file->setFocus(self::imagePercent($values[$property . self::IMAGE_FOCUS_X]), self::imagePercent($values[$property . self::IMAGE_FOCUS_Y] ?? null));
			}

			// náhledy jen nové fotce - u uložené vzniknou při prvním požadavku nebo příkazem fancyadmin:images:warm
			if ($uploaded) {
				$attribute = ((new ReflectionProperty($entity, $property))->getAttributes(ThumbnailsAttribute::class)[0] ?? null)?->newInstance();
				$places = [...($attribute->places ?? []), ImagePlaces::PREVIEW];
				if (array_key_exists($property . self::IMAGE_FOCUS_X, $values)) {
					$places[] = ImagePlaces::FOCUS;
				}
				$this->_thumbnails->schedule($file, $places, $attribute->async ?? false);
			}
		}
	}


	/** Náhled uložené fotky; bod ořezu přes data atribut a JS - atribut style by CSP administrace zahodila */
	protected function imagePreview(File $file): Html
	{
		$place = $this->_thumbnails->getPlaces()->get(ImagePlaces::PREVIEW);
		return Html::el('img', [
			'src' => $this->_thumbnails->url($file, ImagePlaces::PREVIEW),
			'srcset' => $this->_thumbnails->srcset($file, ImagePlaces::PREVIEW),
			'width' => $place->width,
			'height' => $place->height,
			'alt' => '',
			'class' => 'fa-image-preview',
			'data-adt-fancyadmin-image' => true,
			'data-fa-object-position' => $this->_thumbnails->objectPosition($file),
		]);
	}


	/**
	 * Celá fotka s bodem a náhledy ořezu. Bez uložené fotky je skrytý, JS ho ukáže po výběru souboru.
	 *
	 * @param list<string> $places
	 */
	private function imageFocusPicker(Container $container, string $property, UploadControl $upload, ?File $current, array $places): Html
	{
		$focus = $current instanceof HasImageFocus ? $current : null;
		$x = $container->addHidden($property . self::IMAGE_FOCUS_X, $focus?->getFocusX());
		$y = $container->addHidden($property . self::IMAGE_FOCUS_Y, $focus?->getFocusY());
		// celá fotka bez ořezu (místo focus), ne originál - ten má až tisíce px
		$src = $current !== null ? $this->_thumbnails->url($current, ImagePlaces::FOCUS) : null;

		$picker = Html::el('div', [
			'class' => 'fa-image-focus',
			'data-adt-fancyadmin-image' => true,
			'data-fa-image-focus' => true,
			'data-focus-upload' => $upload->getHtmlName(),
			'data-focus-x' => $x->getHtmlName(),
			'data-focus-y' => $y->getHtmlName(),
			'hidden' => $src === null,
		]);
		$body = $picker->create('div', ['class' => 'fa-image-focus__body']);
		$body->create('div', ['class' => 'fa-image-focus__source', 'data-focus-area' => true])
			->addHtml(Html::el('img', ['src' => $src, 'alt' => '', 'draggable' => 'false']))
			->addHtml(Html::el('span', ['class' => 'fa-image-focus__marker']));

		$crops = $body->create('div', ['class' => 'fa-image-focus__crops']);
		foreach ($places as $name) {
			$place = $this->_thumbnails->getPlaces()->get($name);
			$crop = $crops->create('figure', ['class' => 'fa-image-focus__crop']);
			$crop->create('div', ['class' => 'fa-image-focus__frame', 'data-fa-aspect-ratio' => $place->width . ' / ' . $place->height])
				->create('img', ['src' => $src, 'alt' => '']);
			$crop->create('figcaption')->setText($place->label !== null ? $this->_translator->translate($place->label) : $place->name);
		}

		$picker->create('small', ['class' => 'form-text text-muted d-block'])
			->setText($this->_translator->translate('fcadmin.images.descriptions.focus'));
		$picker->create('button', ['type' => 'button', 'class' => 'btn btn-sm btn-outline-secondary mt-2', 'data-focus-reset' => true])
			->setText($this->_translator->translate('fcadmin.images.labels.focusReset'));
		return $picker;
	}


	/** Souřadnice bodu ze skrytého pole: celé procento 0-100, cokoli jiného = bez bodu */
	private static function imagePercent(mixed $value): ?int
	{
		return is_numeric($value) ? max(0, min(100, (int) round((float) $value))) : null;
	}
}
