<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

/**
 * Entita, která je v adrese pod hodnotou svého sloupce (číslo zákazníka, slug, název) místo id. Čím sloupec plnit, je
 * na projektu; hodnota musí být unikátní a jen z písmen, číslic, pomlčky a podtržítka. S prázdným sloupcem zůstává
 * v adrese id. Vlastnost potřebuje getter get<Sloupec>().
 */
interface UrlIdentifiable
{
	public static function getUrlIdentifierField(): string;
}
