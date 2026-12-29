# Fotky: nahrání v originále a WebP náhledy podle míst

Volitelný modul (`fancyadmin.images.enabled`). Fotka se nahraje v originální kvalitě a web i administrace ukazují jen
její WebP náhledy - pro každé místo, kde je fotka vidět, ve dvou velikostech (1× a 2× pro displeje s vyšším
rozlišením). Bez zapnutí modul nic nezaregistruje a projekt se nezmění.

| Část | Co dělá |
|---|---|
| `Model\Images\ImageUpload` | nahraná fotka: HEIC na JPEG, delší strana nad `maxEdge` se zmenší, orientace z EXIF se otočí do pixelů, jinak beze změny; i obrázky z editoru HugeRte |
| `Model\Images\Thumbnails` | adresa náhledu (filtry `thumbnail`, `thumbnailSrcset`, `thumbnailFocus`, `thumbnailWidths`), varianty šířek, rozměry fotky, výroba, mazání |
| `Model\Images\ImagePlaces` | místa z konfigurace (+ `preview` a `focus` pro administraci) a šířky variant |
| `#[Thumbnails]` | u vlastnosti entity: pro která místa náhledy vyrobit po uložení a hromadně |
| `FileImageFocusTrait` | bod ořezu na souborové entitě (sloupce `focus_x`, `focus_y`) |
| `UI\Components\Forms\Image\ImageFieldsTrait` | pole fotky ve formuláři: nahrání, náhled, odebrání, výběr bodu ořezu |
| `UI\Components\Grids\Traits\ImageColumn` | sloupec gridu s náhledem |
| presenter `Portal:Thumbnail` | náhled, který ještě není v úložišti, vyrobí při prvním požadavku |
| `fancyadmin:images:warm`, `fancyadmin:images:cleanup` | hromadná výroba náhledů, úklid náhledů |

## Kdy náhledy vznikají

Šablona jen poskládá adresu - na úložiště (disk, S3) při vykreslení stránky nesahá. Náhled vznikne:

1. hned po uložení fotky ve formuláři (`ImageFieldsTrait::saveImages()`, místa z `#[Thumbnails]` + náhled
   administrace), u vlastnosti s `async: true` ve frontě,
2. při prvním požadavku na jeho adresu, když ještě není (presenter `Portal:Thumbnail`) - třeba po změně rozměrů
   místa nebo u fotky nahrané jinudy,
3. hromadně příkazem `fancyadmin:images:warm`.

Náhled se vyrobí jen pro rozměry některého místa v hustotě 1× nebo 2× a jen k existujícímu originálu - adresa se tak
nedá zneužít k výrobě libovolných velikostí. Souběžné požadavky na tentýž náhled ho vyrobí jednou. Fotka, kterou
ImageMagick nepřečte, přesměruje na originál; chyba se zaloguje a hodinu se výroba znovu nezkouší.

## Zapnutí

ImageMagick (`ext-imagick`) zpracovává fotky i vyrábí náhledy, úložiště je z adt/files ≥ 7.0. Projekt na receptech
adt/recipes dostane rozšíření do PHP image tím, že ho uvede v `composer.json` (`"ext-imagick": "*"`).

```neon
fancyadmin:
	images:
		enabled: true
		# místo => [šířka, výška, způsob, popisek] - největší velikost v CSS px ze všech šířek obrazovky
		places:
			team: [345, 345]                         # cover (výchozí): pokryje místo, ořez dělá CSS
			profile: [550, 300, cover, 'Medailonek']  # popisek se ukáže u náhledu ořezu
			logo: [145, 65, fit]                     # fit: vejde se celé
		# volitelné:
		widths: [480, 800, 1200, 1600, 2560]  # varianty šířek pro srcset s `w` (API, sizes), výchozí [] = bez nich
		thumbnailStorage: null    # služba ADT\Files\Storage\Storage, null = %wwwDir%/data/thumbnails (/data/thumbnails)
		originalStorage: null     # null = veřejné úložiště adt/files FileListener
		quality: 82               # WebP
		maxEdge: 4000             # delší strana uložené fotky
		maxPixels: 100000000
		maxFileSize: 47185920     # 45 MB, nejvýš upload_max_filesize PHP
		tempDir: null             # null = %tempDir%/fancyadmin-images
```

Rozšíření při chybějícím `imagick`, úložišti adt/files nebo chybném místě kontejner nesestaví.

Náhled se jen zmenšuje (nikdy nezvětšuje) a má stejný poměr stran jako originál - `cover` ho zmenší tak, aby místo
pokryl, `fit` tak, aby se do něj vešel celý. Ořez a bod ořezu dělá CSS (`object-fit: cover`, `object-position`).
Otočení z EXIF se použije i u fotek uložených beze změny, CMYK se převede do sRGB, barevný profil RGB (fotky z iPhonu
v Display P3) zůstane, ostatní metadata (EXIF včetně GPS) ne, z animace se vezme první snímek. Kodér ImageMagicku se
volí podle přípony originálu, ne podle obsahu - SVG uložené jako `.png` se nevykreslí.

## Routa

Presenter `Portal:Thumbnail` je ve výchozích presenterech, projekt jen přidá routu - na webu i v administraci, kde se
fotky ukazují. Maska musí odpovídat adrese úložiště náhledů:

```php
$router->addRoute('data/thumbnails/<name .+>', 'Portal:Thumbnail:default');
```

Existující náhled pošle web server rovnou z úložiště, k aplikaci dojdou jen chybějící. Proto výchozí úložiště leží pod
`www/data/` - nginx receptů adt/recipes tam chybějící soubor předá do `index.php` (`location ^~ /data/`), obecná
statika (`location ~* \.[a-z0-9]+$`) by odpověděla 404 bez aplikace. Na serverech je `www/data` sdílené (GlusterFS),
náhled vyrobený na jednom serveru vidí i druhý. adt/files `files:delete-orphans` náhledy nesmaže, procházejí jen
datové adresáře (`www/data/files`).

Úložiště náhledů nesmí ležet v úložišti originálů (adt/files s datovým adresářem `www/data` místo `www/data/files`):
náhled náhledu by byl platná adresa a `files:delete-orphans` by náhledy smazal. `Thumbnails` to při vytvoření ohlásí
výjimkou - projekt pak nastaví `thumbnailStorage` jinam. Instance aplikace s vlastním datovým adresářem originálů
(jeden kód pro víc klientů, datový adresář podle klienta) potřebuje i vlastní úložiště náhledů: `fancyadmin:images:cleanup`
jedné instance by jinak smazal náhledy ostatních, jejich originály nevidí.

Jiné úložiště (S3): `thumbnailStorage` dostane službu úložiště, routa jeho adresu a web server musí chybějící soubor
předat aplikaci:

```neon
services:
	files.thumbnails: ADT\Files\Storage\S3Storage::create(%s3.endpoint%, %s3.key%, %s3.secret%, %s3.bucket%, prefix: thumbnails, url: /thumbnails)
fancyadmin:
	images:
		thumbnailStorage: @files.thumbnails
```

Originál z úložiště bez cesty na disku (S3) se pro výrobu náhledu stáhne do `tempDir` a pak smaže.

## Entity

```php
use ADT\FancyAdmin\Model\Entities\FileImageFocusTrait;
use ADT\FancyAdmin\Model\Entities\Traits\HasImageFocus;

#[ORM\Entity]
class File extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\File, HasImageFocus
{
	use FileTrait;
	use FileImageFocusTrait;   // bod ořezu - jen když ho projekt chce
}
```

`FileImageFocusTrait` přidává nullable sloupce `focus_x` a `focus_y` (% od levého horního rohu), migraci vygeneruje
projekt (`migrations:diff`). Projekt, který bod ořezu už má pod stejnými jmény (`focusX`, `focusY`), migraci
nepotřebuje.

U vlastnosti s fotkou místa, kde ji web ukazuje:

```php
use ADT\FancyAdmin\Model\Images\Attributes\Thumbnails;

#[ORM\OneToOne(targetEntity: File::class, cascade: ['persist'], orphanRemoval: true)]
#[Thumbnails(['team', 'profile'])]
protected ?File $photo = null;

#[ORM\OneToOne(targetEntity: File::class, cascade: ['persist'], orphanRemoval: true)]
#[Thumbnails(['gallery'], async: true)]   // galerie s mnoha fotkami - náhledy vyrobí fronta
protected ?File $image = null;
```

Soukromé a archivované soubory náhledy nemají (byly by veřejné) - adresa vede na originál jako bez modulu. Náhledy
souboru, který se archivoval nebo zneveřejnil později, smaže `fancyadmin:images:cleanup` (jejich originál ve veřejném
úložišti už není).

## Šablony

```latte
<img src={$person->getPhoto()|thumbnail:team} srcset={$person->getPhoto()|thumbnailSrcset:team}
	style={$person->getPhoto()|thumbnailFocus} width="345" height="345" alt="">
```

- `thumbnail` - adresa náhledu 1× (s třetím argumentem hustota), fotka bez náhledu (SVG, PDF) jako originál, bez
  fotky prázdný řetězec,
- `thumbnailSrcset` - „<1×> 1x, <2×> 2x“, u fotky bez náhledu `null` (Latte atribut vynechá),
- `thumbnailFocus` - `object-position: X% Y%` z bodu ořezu, bez bodu `null`.

Stránka s CSP `style-src` bez `'unsafe-inline'` atribut `style` zahodí: hodnotu `Thumbnails::objectPosition()`
(„30% 70%“) dát do data atributu a nastavit přes CSSOM (`el.style.objectPosition`) - tak to dělá administrace.

## Varianty šířek (srcset s `w`, API)

Místo pevného rozměru určí velikost zobrazení web atributem `sizes` - typicky jiný web, kterému administrace posílá
obsah přes API. Fotka má varianty v šířkách z `widths`: každou užší, než je fotka, a k nim fotku v plné šířce (nejvýš
nejširší varianta). Výška podle poměru stran, nic se nezvětšuje, bez ořezu. Originál WebP v plné šířce se použije, jak
je (nová WebP by byla často větší). SVG, GIF (animace) a PDF varianty nemají.

```php
// API: adresy pro jiný web, rozměry pro atributy width a height
[$width, $height] = $thumbnails->dimensions($file) ?? [null, null];
$srcset = $thumbnails->widthSrcset($file, 'https://admin.example.com');   // „https://…_480w_jpg.webp 480w, …“, null = bez variant
$variants = $thumbnails->widthVariants($file);                           // [480 => '/data/thumbnails/…_480w_jpg.webp', …]
```

```latte
<img src={$file->getUrl()} srcset={$file|thumbnailWidths} sizes="(min-width: 992px) 50vw, 100vw" alt="">
```

- Adresy vrací hned, varianta vznikne při prvním požadavku (presenter `Portal:Thumbnail`, stejná routa jako náhledy
  míst), po uložení (místo `widths` v `#[Thumbnails]`) nebo `fancyadmin:images:warm --place=widths`.
- `dimensions()` vrací rozměry po otočení z EXIF, u SVG z `viewBox`. Měří se jednou (bez dekódování fotky) a drží
  v cache aplikace (`Nette\Caching\Storage`) podle jména souboru; soubor, který nejde přečíst, se zkusí znovu za hodinu.
- Jména: `<originál>_<šířka>w_<přípona>.webp`, fotka v plné šířce `<originál>_full_<přípona>.webp`. Vzniknou jen šířky
  z konfigurace; po jejich změně staré uklidí `fancyadmin:images:cleanup --exec`.

```php
#[Thumbnails(['card', ImagePlaces::WIDTHS])]   // náhled místa card a varianty šířek hned po uložení
protected ?File $image = null;
```

## Formulář

```php
use ADT\FancyAdmin\UI\Components\Forms\Image\ImageFieldsTrait;

class PersonForm extends BaseForm
{
	use ImageFieldsTrait;

	protected function initForm(Form $form): void
	{
		// $person = upravovaná entita (null u nové)
		$this->addImage($form, 'photo', $person?->getPhoto(), 'app.forms.person.photo', focus: ['team', 'profile']);
	}

	protected function processForm(Person $person, ArrayHash $values): void
	{
		$this->saveImages($person, $values, 'photo');
		// flush - náhledy vzniknou po něm (ThumbnailListener)
	}
}
```

- `addImage($container, $property, $current, $label, required:, description:, focus:, svg:)` - nahrávací pole
  `<vlastnost>Upload` s pravidly (`ImageUpload::addRules()`: obrázek nebo HEIC podle obsahu, `maxFileSize`,
  `maxPixels`), náhled uložené fotky (místo `preview`), u volitelné zaškrtávátko `<vlastnost>Remove`. S `focus`
  místo náhledu celá fotka (místo `focus`), klik vybere bod ořezu (skrytá pole `<vlastnost>FocusX/Y`) a vedle jsou
  náhledy ořezu pro každé místo. Nově vybraný soubor se ukáže hned, bod se vynuluje. `svg: true` povolí SVG (logo).
- `saveImages($entity, $values, ...$properties)` - nahraná fotka nahradí současnou (starou smaže `orphanRemoval`),
  zaškrtnuté odebrání vynuluje, bod ořezu zapíše fotce, která zůstala. Nové fotce naplánuje náhledy.

Trait potřebuje překladač formuláře (`BaseFormTrait`). Výběr bodu ořezu je JS komponenta fancyadminu (`app.js`,
atribut `data-adt-fancyadmin-image`), styly v `app.scss`. Bod ořezu a poměry stran nastavuje přes CSSOM - atribut
`style` by CSP administrace zahodila.

## Grid

```php
use ADT\FancyAdmin\UI\Components\Grids\Traits\ImageColumn;

$this->addColumnImage($grid, 'photo', 'app.grids.person.photo', fn(Person $person) => $person->getPhoto());
```

Náhled místa (výchozí `preview`) v poloviční velikosti, 2× pro displeje s vyšším rozlišením, s bodem ořezu.

## Editor

Obrázky nahrané editorem HugeRte (`images_upload_url: true`, README 14, `AuthPresenterTrait::handleEditorUpload()`) projdou při zapnutém modulu stejným
zpracováním jako fotka z formuláře (otočení z EXIF, zmenšení nad `maxEdge`, bez metadat) a stejným limitem `maxPixels`.
HEIC editor nepřijímá.

## Příkazy

- `fancyadmin:images:warm [--place=…] [--dry-run]` - náhledy všech fotek ve vlastnostech s `#[Thumbnails]`, hotové
  přeskočí (`--place=widths` = varianty šířek). Po nasazení nových rozměrů míst nebo po jednorázovém importu fotek.
- `fancyadmin:images:cleanup [--exec] [--min-age=86400]` - smaže náhledy bez originálu a náhledy rozměrů nebo šířek,
  které už konfigurace nemá. Bez `--exec` jen vypíše, soubory s jiným jménem než náhled nechá.

## Přechod z vlastního řešení projektu

1. Rozměry z šablon do `places` (jméno místa místo čísel), `#[Thumbnails]` k vlastnostem s fotkou.
2. Vlastní filtry (`photo`, `focus` …) nahradit `thumbnail`, `thumbnailSrcset`, `thumbnailFocus`; vlastní zpracování
   nahrání a mazání náhledů odebrat.
3. Routa `Portal:Thumbnail`, případně úložiště náhledů (`thumbnailStorage`).
4. Po nasazení `fancyadmin:images:warm`. Náhledy pod starými jmény pak smaže `fancyadmin:images:cleanup --exec`, ve
   výchozím úložišti (`www/data/thumbnails`), jinak je projekt uklidí sám.
