# Panely zprava na presenteru (SidePanels)

`SidePanelControl` je panel vysouvaný zprava s formulářem. Grid si ho bere přes trait `SidePanel` (jeden panel na
komponentu). Presenter s víc panely nad jedním seznamem (malé formuláře bez vlastní editační stránky) použije
`ADT\FancyAdmin\UI\Presenters\SidePanels`:

```php
use SidePanels;

protected function getSidePanels(): array
{
	return [
		'country' => new SidePanelDefinition(
			find: fn(?int $id) => $this->findOrNew($this->countryQueryFactory->create(), $id, Country::class),
			form: fn(Country $country) => $this->countryFormFactory->create()->setEntity($country),
			allowNew: false,
		),
	];
}

#[SecurityCheckSignalAttribute('editCountry', newSignal: 'sidePanelNew')]
public function createComponentCountrySidePanel(): SidePanelControl
{
	return $this->createSidePanel('country');
}

public function handleEditCountry(int $id): void
{
	$this->openSidePanel('country', $id);
}
```

- Grid úprav vrací v `allowEdit()` `new EditParams('editCountry!')`, tlačítko Nový odkazuje signál `sidePanelNew!`
  s parametrem `panel` (jen panel s `allowNew`).
- Odeslaný formulář nese upravovaný záznam v `editId` (SidePanelControl ho dá do action formuláře). Bez `editId` se
  zakládá nový záznam, proto panel bez `allowNew` odmítne signál i takový POST 404, stejně jako `editId` menší než 1.
- Nadpis panelu je `label` z definice, jinak `getName()` záznamu (`Identifier::__toString()` vrací ID).
- Velikost: `size: SidePanelSize::Large` pro široké formuláře.
- Signály běží na akci seznamu, práva hlídá ona.
- Spodní lištu panelu skládá `sidePanel.js` z konce formuláře: všechna tlačítka za posledním polem a přepínač
  `isActive` těsně nad nimi. Hlavní tlačítko (poslední bez `btn-danger` / `btn-outline-danger`) je vpravo, mazání
  a podobné akce s `btn-danger` / `btn-outline-danger` vlevo, takže nezáleží na tom, v jakém pořadí je formulář
  přidá. V DOM je hlavní tlačítko vždy první, Enter v poli proto ukládá a nemaže. Tlačítko mezi poli (načtení souboru, vyhledání) v liště není a zůstává u svých polí.

## Práva panelu

Formulář panelu se odesílá signálem komponenty (`<x>SidePanel-form-submit`) a Nette u něj ověří jen právo akce,
ne `#[SecurityCheckAttribute]` signálu presenteru, kterým se panel otevírá. Proto musí mít každý panel (komponenta
`sidePanel`, `…SidePanel` nebo `createComponent` vracející `SidePanelControl`) na své `createComponent` metodě
jeden z atributů, jinak `AuthPresenterTrait` vyhodí `LogicException`:

- `#[SecurityCheckSignalAttribute('editCountry', newSignal: 'sidePanelNew')]` - panel má právo signálu, kterým se
  otevírá. Při signálu do panelu ověří atributy `handleEditCountry()`, bez `editId` (nový záznam)
  `handleSidePanelNew()`. Bez `newSignal` platí pro nový záznam stejný signál. Signál, který neexistuje, panel
  neotevře, a tak je odeslání formuláře 403. Výchozí panel traitu `SidePanel` ho má s `edit` / `new`.
- `#[SecurityCheckAttribute(AclResourceNameEnum::TASKS)]` - vlastní právo; komponentu vytvoří jen uživatel s ním.
- `#[NoSecurityCheckAttribute]` - panel nepotřebuje víc než právo stránky, případně si ho ověří sám.

Panel bez atributu spadne až při otevření. Test projektu ho najde předem (presentery bez `AuthPresenterTrait`
přeskočí):

```php
$presenters = array_map($container->getServiceType(...), $container->findByType(Presenter::class));
Assert::same([], SidePanelSecurity::findUnsecuredPanels($presenters));
```

`#[SecurityCheckSignalAttribute]` přebírá jen atributy signálu. Kontrolu, kterou otevírací signál dělá v těle
(`if (!...) throw new ForbiddenRequestException`), musí panel zopakovat sám - v `createComponent` metodě nebo
v `getForm()` traitu `SidePanel`, které se volají i při odeslání formuláře.

Nový záznam od úpravy rozlišuje `editId` z adresy formuláře. `getEntity()` u traitu `SidePanel` proto bez `editId`
nesmí vracet uložený záznam - formulář by ho upravil s právem nového záznamu.
