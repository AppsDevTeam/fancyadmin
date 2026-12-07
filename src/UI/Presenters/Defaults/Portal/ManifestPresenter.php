<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\UI\Presenters\Defaults\Portal;

use ADT\FancyAdmin\UI\Presenters\Manifest\ManifestPresenterTrait;
use Kdyby\Autowired\AutowireProperties;
use Nette\Application\UI\Presenter;

final class ManifestPresenter extends Presenter
{
	use AutowireProperties;
	use ManifestPresenterTrait;
}
