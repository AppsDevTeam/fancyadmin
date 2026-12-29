<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Components\Grids\Traits;

use ADT\Datagrid\Component\DataGrid;
use ADT\FancyAdmin\DI\Injects\ThumbnailsInject;
use ADT\FancyAdmin\Model\Entities\File;
use ADT\FancyAdmin\Model\Images\ImagePlaces;
use Nette\Utils\Html;
use Contributte\Datagrid\Column\ColumnText;

/** Sloupec s náhledem fotky (images.enabled, docs/images.md) - místo preview v poloviční velikosti, 1× a 2×, s bodem ořezu */
trait ImageColumn
{
	use ThumbnailsInject;

	/**
	 * @template T of object
	 * @param callable(T): ?File $file fotka řádku
	 */
	protected function addColumnImage(DataGrid $grid, string $key, string $label, callable $file, string $place = ImagePlaces::PREVIEW): ColumnText
	{
		$size = $this->_thumbnails->getPlaces()->get($place);
		return $grid->addColumnText($key, $label)
			->setRenderer(
				/** @param T $row */
				function ($row) use ($file, $place, $size): Html|string {
					$image = $file($row);
					if (!$image instanceof File) {
						return '';
					}
					// v buňce poloviční velikost místa (náhled 2× pak stačí i na displeji s vyšším rozlišením); bod ořezu
					// přes data atribut a JS - atribut style by CSP administrace zahodila
					return Html::el('img', [
						'src' => $this->_thumbnails->url($image, $place),
						'srcset' => $this->_thumbnails->srcset($image, $place),
						'width' => (int) round($size->width / 2),
						'height' => (int) round($size->height / 2),
						'alt' => '',
						'loading' => 'lazy',
						'class' => 'fa-image-cell',
						'data-adt-fancyadmin-image' => true,
						'data-fa-object-position' => $this->_thumbnails->objectPosition($image),
					]);
				},
			);
	}
}
