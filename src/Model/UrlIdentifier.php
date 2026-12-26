<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\FancyAdmin\Model\Entities\UrlIdentifiable;

final class UrlIdentifier
{
	public const string PATTERN = '[A-Za-z0-9_-]+';

	/** Čím se entita uvádí v adrese - zpátky ji najde BaseQueryTrait::byUrlIdentifier() */
	public static function of(Entity $entity): string
	{
		$identifier = $entity instanceof UrlIdentifiable
			? (string) $entity->{'get' . ucfirst($entity::getUrlIdentifierField())}()
			: '';

		return $identifier !== '' ? $identifier : (string) $entity->getId();
	}
}
