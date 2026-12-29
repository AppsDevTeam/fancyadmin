# Integrace adt/fancyadmin do Nette projektu

Tento dokument popisuje krok za krokem, jak integrovat balíček `adt/fancyadmin` do nového Nette 3.x projektu.

---

## Předpoklady

Projekt musí mít nainstalováno:
- PHP >= 8.4
- Nette 3.1+
- Nettrine ORM (`nettrine/orm ^0.10`, `nettrine/dbal ^0.10`)
- Nettrine Migrations (`nettrine/migrations ^0.10`)
- `kdyby/autowired ^3.1`
- `contributte/console ^0.10`
- MySQL 8.0 nebo PostgreSQL
- `adt/background-queue ^6.1` se službou `ADT\BackgroundQueue\BackgroundQueue` a zpracováním úloh (sekce 32)

---

## 1. Composer require

```bash
composer require adt/fancyadmin:^1.0
```

Fancyadmin automaticky stáhne tyto závislosti:
- `adt/doctrine-authenticator` — autentizace přes Doctrine
- `adt/doctrine-components` — BaseEntity, QueryObject, EntityManager
- `adt/doctrine-forms` — formuláře napojené na Doctrine entity
- `adt/nette-forms-components` — rozšířené formulářové prvky
- `adt/datagrid-components` — datagridy
- `adt/files` — správa souborů
- `adt/doctrine-loggable` — audit log
- `contributte/translation` — překlady
- `nette/forms`, `nette/security`, `nette/mail`
- `ublaboo/datagrid`

Doplňkově doporučeno:
```bash
composer require adt/doctrine-components:^3.2 adt/query-object-data-source:^3.0
```

### Přechod na verzi, která neodkazuje na třídy projektu

Knihovna dřív na několika místech počítala s konkrétními třídami projektu pod `App\…`
(`App\Model\Entities\Identity`, `…\Account`, `App\Model\Security\SecurityUser`,
`App\Model\Translator`). Teď pracuje jen se svými rozhraními. Co to znamená pro projekt:

- **`CreatedBy` a `CreatedByInterface`** jsou typované na `ADT\FancyAdmin\Model\Entities\Identity`
  a cíl relace je krátký název `'Identity'` — stejně jako u `UpdatedBy` a `CreatedByNullable`.
  Pokud si projekt v potomkovi `CreatedByInterface` zužuje `setCreatedBy()`/`getCreatedBy()`
  na svou Identity, musí to smazat: PHP zúžený parametr odmítne už při načtení třídy.
  Entita s `CreatedBy` musí ležet ve stejném namespace jako Identity (jako u `UpdatedBy`).
  Schéma databáze se nemění.
- **`AccountFormTrait` už nemá `getEntityClass()`** — knihovna zná jen rozhraní `Account`
  a to se instancovat nedá. Formulář v projektu si ho doplní:
  `protected function getEntityClass(): ?string { return Account::class; }`
- **Menu (`NavbarMenuFactory`, `UserMenuFactory`)** se hledají vedle presenterů modulu podle
  namespace třídy presenteru, ne pod natvrdo zadaným `App\UI\Portal`. Pro obvyklé
  rozložení se nic nemění.
- `CreatedByListenerTrait` a `JsComponents::setTranslateConfig()` berou rozhraní
  (`SecurityUser` z fancyadminu, resp. `TranslatorBagInterface` ze Symfony) — projekt nemusí
  dělat nic.
- **`fancyadmin:generate-missing-acl-resources`** odvozuje modul od segmentu `UI` v namespace
  presenteru (ne od pevného `App\UI\`) a namespace i adresář migrace bere z konfigurace
  Doctrine Migrations (např. `nettrine.migrations: directories`). Bez ní příkaz skončí chybou
  místo zápisu do odhadnutého `App\Migrations`.
- Typové nápovědy `{varType}` v šablonách míří na rozhraní fancyadminu.

### E-mail a login bez ohledu na velikost písmen

MySQL s kolací `*_ci` porovnává e-mail i login bez ohledu na velikost písmen, PostgreSQL ne.
Aby se projekt na PostgreSQL choval stejně:

- `IdentityTrait::setEmail()` ukládá e-mail oříznutý a malými písmeny (`mb_strtolower`).
- `IdentityQueryTrait::byEmail()`, `byEmailNot()`, `byEmailOrPhoneNumber()` a `byUsername()`
  porovnávají `LOWER(sloupec) = LOWER(:hodnota)`; na MySQL zůstává holé `=` (kolace,
  index na sloupci zůstane využitý).
- `fancyadmin:generate-missing-acl-resources` generuje vložení podle platformy: MySQL
  `INSERT IGNORE`, PostgreSQL `INSERT … ON CONFLICT (name) DO NOTHING`.

Existující e-maily s velkými písmeny se najdou i bez úpravy dat. Kdo je chce srovnat, ověří
nejdřív, že nevzniknou duplicity (`SELECT LOWER(TRIM(email)), context, COUNT(*) FROM identity
GROUP BY 1, 2 HAVING COUNT(*) > 1`), a pak je migrací převede
(`UPDATE identity SET email = LOWER(TRIM(email)) WHERE email <> LOWER(TRIM(email))`).
Na PostgreSQL dvě identity lišící se jen velikostí písmen v e-mailu nechá `byEmail()`
spadnout na `NonUniqueResultException` - tam je srovnat potřeba.

---

## 2. BaseEntity

Vytvořte abstraktní BaseEntity, od které budou dědit všechny entity:

```php
// app/Model/Entities/Abstract/BaseEntity.php
<?php

declare(strict_types=1);

namespace App\Model\Entities\Abstract;

use ADT\DoctrineComponents\Entities\Entity;
use ADT\DoctrineComponents\Entities\Traits\Identifier;
use Doctrine\ORM\Mapping\MappedSuperclass;

#[MappedSuperclass]
abstract class BaseEntity implements Entity
{
	use Identifier;
}
```

Trait `Identifier` poskytuje:
- `$id` (int, auto-increment PK)
- `getId(): ?int`
- `isNew(): bool`

---

## 3. Entity

Fancyadmin vyžaduje 9 entit. Každá:
- dědí z `BaseEntity`
- implementuje interface z `ADT\FancyAdmin\Model\Entities`
- používá odpovídající trait, který poskytuje sloupce, vztahy a metody
- přes `@implements` určí entity svých vazeb, aby statická analýza znala metody projektu
  (`Identity<Account, Profile, AclRole>`, `Profile<Identity, Account, AclRole>`, `Account<Profile>`)

### 3.1 Identity (hlavní uživatelská entita)

```php
// app/Model/Entities/Identity.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\IdentityTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

/** @implements \ADT\FancyAdmin\Model\Entities\Identity<Account, Profile, AclRole> */
#[ORM\Entity]
class Identity extends BaseEntity
    implements \ADT\FancyAdmin\Model\Entities\Identity,
               \ADT\DoctrineAuthenticator\OTP\Identity
{
	use IdentityTrait;
}
```

**IdentityTrait poskytuje:**
- Sloupce: `firstName`, `lastName`, `email`, `username`, `password`, `phoneNumber`, `context`, `isActive`, `ssoSub`
- Timestamps: `createdAt`, `updatedAt`, `createdBy`, `updatedBy`
- Vztahy: `profiles` (1:N), `roles` (M:N s AclRole), `selectedAccount` (N:1), `sso` (N:1)

> `ssoSub` drží claim `sub` z SSO, tedy stabilní identifikátor uživatele u poskytovatele
> identity. Používá se k párování při přihlášení — proti e-mailu je odolnější, protože
> e-mail je měnitelný na obou stranách. Sloupec je nullable (uživatel nemusí chodit přes
> SSO) a unikátní. Po přidání entity spusťte migraci.
- Metody: `getFullName()`, `getRoles()`, `isAllowed()`, `isAdmin()`, `getGravatar()`
- Auth metody: `getAuthObjectId()`, `getAuthToken()`, `setAuthToken()`, `setPassword()` (automaticky hashuje)

### 3.2 Account

```php
// app/Model/Entities/Account.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\AccountTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;

/** @implements \ADT\FancyAdmin\Model\Entities\Account<Profile> */
#[ORM\Entity]
class Account extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Account
{
	use AccountTrait;

	public function __construct()
	{
		$this->accounts = new ArrayCollection();
	}
}
```

**AccountTrait poskytuje:** `name`, `parent` (self-ref), `accounts` (sub-accounts), timestamps

### 3.3 Profile

```php
// app/Model/Entities/Profile.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\ProfileTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

/** @implements \ADT\FancyAdmin\Model\Entities\Profile<Identity, Account, AclRole> */
#[ORM\Entity]
class Profile extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Profile
{
	use ProfileTrait;
}
```

**ProfileTrait poskytuje:** `identity` (N:1), `account` (N:1), `roles` (M:N s AclRole), `isActive`, timestamps

ProfileTrait nese i unikátní omezení `(identity, account)` — identita má v jednom účtu nejvýš
jeden profil. Projekt, jehož entita ho dosud neměla, ho v dalším `migrations-diff` dostane
a migrace spadne, pokud v databázi duplicitní profily už jsou. Před nasazením je ověřte:

```sql
SELECT identity_id, account_id, COUNT(*) FROM profile GROUP BY identity_id, account_id HAVING COUNT(*) > 1;
```

### 3.4 AclRole

```php
// app/Model/Entities/AclRole.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\AclRoleTrait;
use ADT\FancyAdmin\Model\Entities\Traits\CreatedByNullableInterface;
use ADT\FancyAdmin\Model\Entities\Traits\UpdatedByInterface;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class AclRole extends BaseEntity
    implements \ADT\FancyAdmin\Model\Entities\AclRole,
               CreatedByNullableInterface,
               UpdatedByInterface
{
	use AclRoleTrait;
}
```

**AclRoleTrait poskytuje:** `name`, `type` (AclRoleTypeEnum), `context`, `isAdmin`, `needsSso` (vynucené SSO, sekce 18), `needs2fa` (vynucené přihlášení klíčem, sekce 19.8), `acls` (1:N), metody `isAllowed()`, `getResources()`, `getRoleId()`

### 3.5 AclResource

```php
// app/Model/Entities/AclResource.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\AclResourceTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class AclResource extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AclResource
{
	use AclResourceTrait;
}
```

**AclResourceTrait poskytuje:** `name` (unique), `title`

### 3.6 Acl (vazba role-resource)

```php
// app/Model/Entities/Acl.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\AclTrait;
use ADT\FancyAdmin\Model\Entities\Traits\CreatedByNullableInterface;
use ADT\FancyAdmin\Model\Entities\Traits\UpdatedByInterface;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Acl extends BaseEntity
    implements \ADT\FancyAdmin\Model\Entities\Acl,
               CreatedByNullableInterface,
               UpdatedByInterface
{
	use AclTrait;
}
```

**AclTrait poskytuje:** `role` (N:1 AclRole), `resource` (N:1 AclResource), `isActive`, timestamps.
Autor je nepovinný (ACL vzniká i bez přihlášeného uživatele - seed, migrace, konzole), `acl.created_by_id` je nullable.

### 3.7 Configuration

```php
// app/Model/Entities/Configuration.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\ConfigurationTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Configuration extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Configuration
{
	use ConfigurationTrait;
}
```

### 3.8 File

```php
// app/Model/Entities/File.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\Files\Entities\FileTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class File extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\File
{
	use FileTrait;
}
```

### 3.9 GridFilter

```php
// app/Model/Entities/GridFilter.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class GridFilter extends BaseEntity
{
	use \ADT\FancyAdmin\Model\Entities\GridFilter;
}
```

---

## 4. ACL Resource Enum

Definujte enum s ACL resources. Fancyadmin vyžaduje minimálně 4:
- customer resource (přístup do zákaznické části)
- backoffice resource (přístup do administrace)
- full data resource (plný přístup k datům)
- personal data resource (změna vlastních osobních údajů na stránce „Můj profil", viz
  sekce 14 „ProfilePresenter")

```php
// app/Model/Entities/Enums/AclResourceNameEnum.php
<?php

declare(strict_types=1);

namespace App\Model\Entities\Enums;

use Nette\Security\Resource;

enum AclResourceNameEnum: string implements Resource
{
	case CUSTOMER_HOME = 'portalCustomer.home';
	case BACKOFFICE_HOME = 'portalBackoffice.home';
	case FULL_DATA = 'portal.fullData';
	case PERSONAL_DATA = 'portal.personalData';

	public function getResourceId(): string
	{
		return $this->value;
	}
}
```

Fancyadmin má svůj vlastní default (`ADT\FancyAdmin\Model\Entities\Enums\AclResourceNameEnum::PROFILE_PERSONAL_DATA`,
`'profile.personalData'`) — pokud projekt používá vlastní enum (jako výše), nakonfigurujte
resource výslovně v `common.neon`, stejně jako u `customerAclResource` / `backofficeAclResource`
/ `fullDataAclResource` (viz sekce 15):

```neon
fancyadmin:
	personalDataAclResource: App\Model\Entities\Enums\AclResourceNameEnum::PERSONAL_DATA
```

### 4.1 Práva presenterů a akcí (`AuthPresenterTrait`)

Presenter s `AuthPresenterTrait` vyžaduje resource `<modul>.<presenter>` (např. `admin.order`).
Akci nebo signál lze místo toho svázat s vlastním resource atributem:

```php
#[SecurityCheckAttribute(AclResourceNameEnum::EXPORTS)]
public function actionExport(): void {}
```

- Atribut se hledá na `action<Akce>()`; akce, která má jen `render<Akce>()`, ho nese na ní.
  Akce bez obou metod atribut nemá a platí resource presenteru.
- Když akce atribut má, resource presenteru se už nekontroluje.
- Signál (`handle<Signál>()`) se svým atributem se kontroluje navíc k akci.
- Atribut jde opakovat - akce pak vyžaduje všechna uvedená práva (např. resource presenteru i jemné právo).
- Atribut na `createComponent<Name>()` omezí komponentu: vytvoří ji (vykreslí i přijme její signál) jen
  uživatel s tím právem.
- Signál komponenty (grid, formulář, vnořená komponenta) ověří atributy celé cesty: `createComponent` metody
  všech komponent k příjemci a `handle<Signál>()` příjemce. Atribut na signálu komponenty platí stejně jako na
  signálu presenteru.
- Panel zprava (`sidePanel`, `…SidePanel` nebo `createComponent` vracející `SidePanelControl`) musí mít na
  `createComponent` metodě atribut s právem, jinak vyhodí `LogicException`: `#[SecurityCheckAttribute]`,
  `#[SecurityCheckSignalAttribute]` (právo signálu, kterým se otevírá) nebo `#[NoSecurityCheckAttribute]`
  (stačí právo stránky). Formulář panelu se odesílá signálem komponenty a bez toho by ho odeslal i ten, kdo
  stránku vidí, ale panel otevřít nesmí. Panely bez atributu najde předem test projektu přes
  `SidePanelSecurity::findUnsecuredPanels()`. Viz [docs/side-panels.md](docs/side-panels.md).

---


### Strop oprávnění delegované správy

Kdo spravuje uživatele, role nebo ACL, nesmí přidělit víc, než sám má (`Model\Security\PrivilegeCeiling`):
administrátorskou roli (`isAdmin`) jen administrátor a **privilegovaná** oprávnění - resources Backoffice
(prefix backoffice resource, např. `portalBackoffice.`) a plná data - jen ten, kdo je má. Platí pro výběr
rolí ve formuláři identity a profilu (změnit jde jen role v mezích volajícího, uživatele s vyššími
oprávněními neupraví vůbec), matici ACL, formulář role (pole `isAdmin` vidí jen administrátor) a přihlášení
za jinou identitu. Oprávnění zákaznické zóny platí jen v rámci účtu a přiděluje je dál každý správce
uživatelů - podpora zakládá zákazníky a přihlašuje se za ně, aniž by jejich oprávnění sama měla.

V zákaznické zóně jméno a telefon sdílené identity mění správce účtu jen tehdy, když identita nemá
vlastní role a všechny profily má v jeho účtech (`ProfileFormTrait::isAllowedToEdit()`). E-mail upravované
identity nejde změnit (přihlašovací identifikátor - jeho změnou by šlo převzít účet přes obnovu hesla).
Výjimkou je superadmin ve formuláři identity v Backoffice (`IdentityFormTrait::canChangeEmail()`): opraví
třeba překlep, nový e-mail nesmí mít jiná identita v kontextu, u identity přihlašované přes SSO se mění
v SSO; nepoužité jednorázové tokeny identity se zneplatní a změna jde do auditu (`email_change`).

## 5. Query třídy

> **Výchozí query (bez kódu v projektu).** Pro každou query z tabulky `FancyAdminExtension::DEFAULT_QUERIES`
> zaregistruje rozšíření výchozí třídu z `ADT\FancyAdmin\Model\Queries\Defaults` (i s továrnou), když projekt
> vlastní továrnu nemá a v `%appDir%/Model/Entities` má právě jednu entitu s odpovídajícím rozhraním. Projekt tak
> píše jen query, které opravdu mění (filtr podle uživatele nebo účtu, výchozí řazení, vlastní metody) - třída
> a továrna podle příkladů níže, vlastní továrna (`search` i `services` v neonu) má vždy přednost. Výchozí query mají prázdný
> filtr podle uživatele i účtu (kromě těch, kde ho definuje trait, např. `AclRoleQueryTrait`). Dvě entity se
> stejným rozhraním jsou chyba při kompilaci kontejneru - pak je potřeba vlastní query.

Fancyadmin vyžaduje QueryObject pattern z `adt/doctrine-components`. Každý query objekt:
- dědí z BaseQuery (rozšiřuje `ADT\DoctrineComponents\QueryObject\QueryObject`)
- implementuje interface z fancyadmin
- používá odpovídající trait z fancyadmin

### 5.1 BaseQuery

```php
// app/Model/Queries/Abstract/BaseQuery.php
<?php

declare(strict_types=1);

namespace App\Model\Queries\Abstract;

use ADT\Components\AjaxSelect\Interfaces\OrByIdFilterInterface;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\FancyAdmin\Model\Queries\Abstract\BaseQueryTrait;

/**
 * @extends QueryObject<TEntity>
 * @template TEntity of object
 */
abstract class BaseQuery extends QueryObject implements OrByIdFilterInterface, \ADT\FancyAdmin\Model\Queries\Abstract\BaseQuery
{
	use BaseQueryTrait;
}
```

### 5.2 Konkrétní Query třídy

Vzor je pro všechny stejný — implementovat interface, použít trait, přidat stub metody:

```php
// app/Model/Queries/IdentityQuery.php
<?php

declare(strict_types=1);

namespace App\Model\Queries;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Queries\IdentityQueryTrait;
use App\Model\Entities\Identity;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends Abstract\BaseQuery<Identity>
 */
class IdentityQuery extends Abstract\BaseQuery
    implements \ADT\FancyAdmin\Model\Queries\IdentityQuery,
               \ADT\DoctrineAuthenticator\OTP\IdentityQuery
{
	use IdentityQueryTrait;

	protected function applySecurityFilter(): void {}
	protected function applyAccountFilter(QueryBuilder $qb, Account $account): void {}
	protected function setDefaultOrder(): void {}
}
```

Stejný vzor pro:
- **AccountQuery** — `use AccountQueryTrait; implements \ADT\FancyAdmin\Model\Queries\AccountQuery`
- **ProfileQuery** — `use ProfileQueryTrait; implements \ADT\FancyAdmin\Model\Queries\ProfileQuery`
- **AclRoleQuery** — `use AclRoleQueryTrait; implements \ADT\FancyAdmin\Model\Queries\AclRoleQuery` (+ `applyAccountFilter`)
- **ConfigurationQuery** — `use ConfigurationQueryTrait; implements \ADT\FancyAdmin\Model\Queries\ConfigurationQuery`
- **GridFilterQuery** — `use \ADT\Datagrid\Model\Queries\GridFilterQueryTrait; implements \ADT\Datagrid\Model\Queries\GridFilterQuery`

### 5.3 DefaultFilters trait

```php
// app/Model/Queries/Filters/DefaultFilters.php
<?php

namespace App\Model\Queries\Filters;

trait DefaultFilters
{
	use \ADT\FancyAdmin\Model\Queries\Filters\DefaultFilters;
}
```

---

## 6. Query Factory interfaces

Každá Query třída potřebuje factory interface pro DI autowiring. Factory interface rozšiřuje fancyadmin factory a upřesňuje return type:

```php
// app/Model/Queries/Factories/IdentityQueryFactory.php
<?php

namespace App\Model\Queries\Factories;

use App\Model\Queries\IdentityQuery;

interface IdentityQueryFactory extends \ADT\FancyAdmin\Model\Queries\Factories\IdentityQueryFactory
{
	public function create(): IdentityQuery;
}
```

Vytvořte factory pro každou query: `AccountQueryFactory`, `AclRoleQueryFactory`, `ConfigurationQueryFactory`, `ProfileQueryFactory`, `GridFilterQueryFactory`.

**Registrace v config:** Query factories se registrují automaticky přes `search` v neon:

```neon
search:
	queries:
		in: %appDir%/Model/Queries
		files:
			- *Factory.php
```

---

## 7. Security — Authenticator

```php
// app/Model/Security/Authenticator.php
<?php

namespace App\Model\Security;

use ADT\DoctrineAuthenticator\OTP\OnetimeTokenAuthenticator;
use ADT\FancyAdmin\Model\Security\AuthenticatorTrait;

class Authenticator extends OnetimeTokenAuthenticator
    implements \ADT\FancyAdmin\Model\Security\Authenticator
{
	use AuthenticatorTrait;
}
```

`OnetimeTokenAuthenticator` rozšiřuje `DoctrineAuthenticator` a přidává OTP podporu. `AuthenticatorTrait` přidává `validateIdentity()` kontrolu ACL.

**Zneplatnění ostatních kódů a odkazů** - jestli použitý jednorázový token (přihlášení odkazem, kód
na e-mail, ověření kontaktu) zneplatní ostatní nepoužité tokeny téhož příjemce, řídí v Nastavení klíč
`onetimeTokens` (JSON `{"invalidateOtherTokens": false}`, zakládá ho migrace balíčku, výchozí vypnuto).
Fancyadmin ho předá `OnetimeTokenService::setInvalidateOtherTokensCallback()` (adt/doctrine-authenticator
≥ 2.19) přes `OnetimeTokenSettings`. Zapnuté zmenšuje prostor pro hádání krátkého kódu, uživatel, který si
odkaz nechal poslat dvakrát, ale po použití jednoho už nepoužije druhý. Projekt bez tabulky `configuration`
ho dá napevno: `fancyadmin: onetimeTokens: [invalidateOtherTokens: true]`.

Právo do portálu (customer nebo backoffice resource) posuzuje `FancyAdmin::canSignIn()` a volá ho
každá cesta do portálu sama — heslo, druhý faktor, passkey i jednorázový token (`?token=`).
Na `validateIdentity()` portál nestojí: projekt, který stejným autentizátorem přihlašuje i jinam
(např. API pokladny s obsluhou bez práva do portálu), si ji přepíše.

Stejnou podmínku `AuthPresenterTrait::checkRequirements()` ověřuje u každého požadavku už přihlášené
session. Uživatel, kterému právo do portálu odebrali až po přihlášení (role profilu změněná
např. na prodavače), se odhlásí s hláškou `noPermission` — jinak by ho každý vstup do portálu vedl
na úvodní stránku, kam už nesmí, a skončil by na chybové stránce 403.

`Identity::getActiveAccounts()` / `getActiveSubaccounts()` vrací jen účty s aktivním profilem —
z nich se nabízí přepínač účtů, vybírá účet po přihlášení a skládá bezpečnostní filtr dotazů
(`DefaultFilters`). `getAccounts()` vrací účty všech profilů, na oprávnění se nepoužívá.

Deaktivovaný profil práva nedává: `Identity::getRoles()` bere role profilu vybraného účtu, jen
když je profil aktivní (platí i pro projekt, který si `getProfile()` přepíše). Deaktivace profilu
tak uživateli přístup k účtu odebere hned, i v už otevřené session.

O tom, jestli profil práva dává, rozhoduje jediná metoda `Identity::isProfileUsable(Profile)` —
výchozí je `$profile->getIsActive()`. Vychází z ní `getRoles()`, `getActiveAccounts()` (a tím
bezpečnostní filtr) i `FancyAdmin::hasAccessToAccount()`. Projekt, který potřebuje něco nechat
doběhnout (např. směnu pokladny přihlášené zařízením po deaktivaci obsluhy), si ji přepíše:

```php
public function isProfileUsable(Profile $profile): bool
{
	// pokladna přihlášená zařízením účtu profilu dokončí směnu, portál se řídí aktivitou
	return $profile->getIsActive()
		|| ($this->getDevice() && $this->getProfileForAccount($this->getDevice()->getAccount()) === $profile);
}
```

Přepis platí pro každé volání `getActiveAccounts()`, tedy i pro kontrolu při přihlášení v projektu:
kdo ho váže na stav session (zařízení), musí při přihlášení kontrolovat aktivitu profilu přímo.
`SelectAccountListener` čte `getIsActive()` napřímo — vybraný účet portálu se řídí skutečnou
aktivitou profilu, přepis na něj záměrně nepůsobí. Testy, které stubují `Identity` jen s
`getActiveAccounts()`, musí stubovat i `isProfileUsable()`.

Bezpečnostní filtr (`:securityAccounts`) a účtový filtr (`:account`) mají v DQL vlastní
parametry. Dřív sdílely `:account` a v dotazu s oběma filtry hodnota účtového filtru přepsala
účty bezpečnostního filtru. Bezpečnostní filtr pouští účty s aktivním profilem včetně všech
podřízených účtů do libovolné hloubky (holding → pobočka → její podúčet).

Na účet smí identita s právem na všechny účty (`fullData`) nebo s aktivním profilem na účtu či
na nadřazeném účtu — `FancyAdmin::hasAccessToAccount()`. Účet z adresy (`/<selectedAccount>/...`
i persistentní parametr) se identitě uloží až po této kontrole, jinak požadavek skončí 403
a vybraný účet zůstane. Odkaz na cizí účet tak uživatele nezamkne. Vybraný účet, na kterém
identita aktivní profil nemá (deaktivovali nebo smazali ho mimo portál), přepne `canSignIn()`
na první účet s aktivním profilem, jinak by se identita už nepřihlásila.

Rozhraní `Authenticator` počítá s adt/doctrine-authenticator ≥ 2.22: `getLoginThrottleStatus($username, $metadata)`,
`unlockAccount()` a `isAccountLocked()` autentizátor projektu dědí z `DoctrineAuthenticator`, nic se nepíše. Nastavení brzdy
přihlašování a zamčení účtu z configu fancyadminu viz sekce 33.

**Poznámka:** Pokud nepotřebujete OTP, můžete rozšiřovat přímo `DoctrineAuthenticator` a implementovat `verifyCredentials()`.

---

## 8. Security — SecurityUser

```php
// app/Model/Security/SecurityUser.php
<?php

namespace App\Model\Security;

use ADT\FancyAdmin\Model\Security\SecurityUserTrait;
use App\Model\Entities\Identity;

/**
 * @method Identity getIdentity()
 */
class SecurityUser extends \ADT\DoctrineAuthenticator\SecurityUser
    implements \ADT\FancyAdmin\Model\Security\SecurityUser
{
	use SecurityUserTrait;
}
```

**Důležité:** Rozšiřuje `ADT\DoctrineAuthenticator\SecurityUser` (ne `Nette\Security\User` přímo), protože ten má kompatibilní (ne-final) `getAuthorizator()`.

Metody rozhraní `SecurityUser` (`isAllowedFullDataAclResource()`, `isMultiTenant()`,
`canSelectAccount()`…) implementuje `SecurityUserTrait`. Vlastní implementace bez traitu
(např. testovací stub) je musí doplnit sama.

---

## 9. Security — Permission

```php
// app/Model/Security/Permission.php
<?php

namespace App\Model\Security;

class Permission extends \ADT\FancyAdmin\Model\Security\Permission
{
}
```

---

## 10. Doctrine — EntityManager

```php
// app/Model/Doctrine/EntityManager.php
<?php

declare(strict_types=1);

namespace App\Model\Doctrine;

class EntityManager extends \ADT\DoctrineComponents\EntityManager
{
}
```

---

## 11. Listeners

Fancyadmin potřebuje 3 event listenery pro automatické nastavování `createdBy`, `account` a `selectedAccount`.

`SelectAccountListener` drží identitě bez práva na všechny účty vybraný účet s aktivním profilem:
když identita účet vybraný nemá, nebo o profil na něm přijde (deaktivace, smazání profilu), vybere
první účet s aktivním profilem, případně žádný. Bez něj by se identita s vybraným účtem bez
aktivního profilu nepřihlásila (`Identity::getRoles()` role deaktivovaného profilu nepočítá).

```php
// app/Model/Listeners/Abstract/BaseListener.php
<?php

declare(strict_types=1);

namespace App\Model\Listeners\Abstract;

abstract class BaseListener extends \ADT\DoctrineComponents\BaseListener
{
}
```

```php
// app/Model/Listeners/CreatedByEntityBaseListener.php
<?php

declare(strict_types=1);

namespace App\Model\Listeners;

use ADT\FancyAdmin\Model\Listeners\CreatedByListenerTrait;
use App\Model\Listeners\Abstract\BaseListener;

class CreatedByEntityBaseListener extends BaseListener
{
	use CreatedByListenerTrait;
}
```

```php
// app/Model/Listeners/AccountFieldBaseListener.php
<?php

declare(strict_types=1);

namespace App\Model\Listeners;

use ADT\FancyAdmin\Model\Listeners\AccountFieldListenerTrait;
use App\Model\Listeners\Abstract\BaseListener;

class AccountFieldBaseListener extends BaseListener
{
	use AccountFieldListenerTrait;
}
```

```php
// app/Model/Listeners/SelectAccountListener.php
<?php

declare(strict_types=1);

namespace App\Model\Listeners;

use ADT\FancyAdmin\Model\Listeners\SelectAccountListenerTrait;
use App\Model\Listeners\Abstract\BaseListener;

class SelectAccountListener extends BaseListener
{
	use SelectAccountListenerTrait;
}
```

**Registrace v config:**
```neon
search:
	listeners:
		in: %appDir%/Model/Listeners
		files:
			- *Listener.php
```

---

## 12. Translator

```php
// app/Model/Translator.php
<?php

declare(strict_types=1);

namespace App\Model;

class Translator extends \Contributte\Translation\Translator
{
}
```

---

## 13. Router

FancyAdminRouter se integruje do RouterFactory:

```php
// app/Core/RouterFactory.php
<?php

declare(strict_types=1);

namespace App\Core;

use ADT\FancyAdmin\Core\FancyAdminRouter;
use ADT\FancyAdmin\Core\SignalCsrfRouteList;
use ADT\Routing\RouteList;

class RouterFactory
{
	public static function create(FancyAdminRouter $fancyAdminRouter): SignalCsrfRouteList
	{
		// Koren musi byt SignalCsrfRouteList, aby CSRF token signalu neskoncil v kazde
		// vygenerovane adrese (viz sekce 14, CSRF ochrana signalu).
		$router = new SignalCsrfRouteList();

		// Fancyadmin routes (Sign:in, Sign:out, portal routes)
		$router[] = $fancyAdminRouter->getRouteList();

		// Web module routes
		$webModule = new RouteList('Web');
		$webModule->addRoute('<presenter>/<action>[/<id>]', [
			'presenter' => 'Home',
			'action' => 'default',
		]);
		$router[] = $webModule;

		return $router;
	}
}
```

### Identifikátory v adresách místo id

Id v adrese prozradí počet záznamů a jde z něj uhodnout sousední. Entita, která má být v adrese jinak, řekne, pod kterým
svým sloupcem - čím ho plnit (číslo zákazníka, slug, název), je na projektu. Entity bez rozhraní, i jednotlivé záznamy
s prázdným sloupcem, mají v adrese dál id.

```php
class Account extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Account, UrlIdentifiable
{
	use AccountTrait;

	#[ORM\Column(length: 10, unique: true)]
	protected string $customerNumber;

	public static function getUrlIdentifierField(): string
	{
		return 'customerNumber';
	}

	public function getCustomerNumber(): string { … }
}
```

- **Účet** (`/<účet>/...` i `?selectedAccount=`) převádějí routy: parametr `selectedAccount` je v kódu dál id a odkazy se
  nemění. Zákaznické routy jsou před backoffice, identifikátor účtu proto nesmí být jméno backoffice presenteru
  (`/users/5`) - u hodnot, které si volí zákazník, je projekt musí zakázat.
- **Ostatní entity**: odkaz skládá `UrlIdentifier::of($entity)`, presenter má `actionDetail(string $id)` a entitu hledá
  `$query->byUrlIdentifier($id)`. Výchozí routy berou v `<id>` jen číslice, pro jiný tvar projekt přidá vlastní:

  ```php
  $fancyAdminRouter->getCustomerRouteList()->addRoute('apps/<id ' . UrlIdentifier::PATTERN . '>/<action>', ['presenter' => 'Apps']);
  ```
- Hodnota jen z písmen, číslic, pomlčky a podtržítka, v databázi unikátní.

---

> **Výchozí formuláře a gridy.** Stejně jako query: pro továrny z `FancyAdminExtension::DEFAULT_COMPONENTS`
> zaregistruje rozšíření výchozí třídu z `…\UI\Components\Forms\Defaults`, resp. `…\Grids\Defaults`, když projekt
> vlastní továrnu nemá a má entitu, na které formulář nebo grid stojí. Výchozí formuláře mají renderer
> s `data-adt-submit-form`, výchozí gridy berou hledaný výraz z adresy jako filtr `search`. Vlastní třída
> projektu (a její továrna v `search` nebo `services` neonu) má přednost - píší se jen ty, které projekt mění. Továrnu musí
> zaregistrovat `services`/`search` nebo rozšíření v `loadConfiguration` - továrnu přidanou až v `beforeCompile`
> jiného rozšíření výchozí třídy nevidí a kontejner skončí na dvou službách téhož typu.
>
> Formulář projektu může dědit z `Defaults\DefaultBaseForm`, resp. grid z `Defaults\DefaultBaseGrid` místo
> vlastních základů. EntityManager je tam `$this->getEntityManager()` (property `$em` vlastního `BaseForm`
> projektu v nich není).

## 14. Portal Presentery

> **Výchozí presentery.** Rozšíření vymění továrnu presenterů za `FancyAdminPresenterFactory`: presenter
> projektu podle mapování (`application: mapping`) má přednost, a když neexistuje, použije se výchozí presenter
> z `ADT\FancyAdmin\UI\Presenters\Defaults` (`FancyAdminExtension::DEFAULT_PRESENTERS`): v `Portal` `Sign` a `Manifest`,
> v modulu z `defaultBackofficeRoute` `Home`, `Accounts`, `Acl`, `AclRoles`, `ChangeLogs`, `Identities`,
> `Profile`, `Sso`, v modulu z `defaultCustomerRoute` `Home`, `Account`, `Profile`, `Profiles`. Ostatní presentery
> (API klíče, AI, Keycloak, tablety, konfigurace, exporty, error presenter) píše projekt jako dosud. Vlastní
> továrna presenterů projektu (jiná třída) výchozí presentery vypne.
>
> Vlastní presenter projektu může dědit z `Defaults\AuthPresenter`, resp. `Defaults\BasePresenter` místo
> vlastních základů. **Menu** (`NavbarMenuFactory`, `UserMenuFactory`) se u výchozích presenterů hledá nejdřív
> v namespace presenterů projektu podle mapování (`App\UI\Portal\Backoffice\Presenters\NavbarMenuFactory`),
> pak se použije výchozí menu balíčku (`Defaults\Backoffice`, `Defaults\Customer`). Projekt s vlastním menu musí
> mít vedle něj i `UserMenuFactory`.
>
> **Úprava celé vrstvy** bez vlastních základních tříd: výchozí formuláře a gridy vznikají v DI, takže na ně
> platí `decorator:` podle jejich základu, např.
>
> ```neon
> decorator:
> 	ADT\FancyAdmin\UI\Components\Forms\Defaults\DefaultBaseForm:
> 		setup:
> 			- setSomething(...)
> ```
>
> Kdo chce změnit všechny formuláře, gridy nebo presentery víc, napíše vlastní základ a vlastní třídy jako dosud.


Fancyadmin poskytuje presenter traity pro portálovou část (admin):

### BasePresenter

```php
// app/UI/Portal/Presenters/BasePresenter.php
<?php

namespace App\UI\Portal\Presenters;

use ADT\FancyAdmin\UI\Presenters\BasePresenterTrait;
use Kdyby\Autowired\AutowireComponentFactories;
use Kdyby\Autowired\AutowireProperties;
use Nette\Application\UI\Presenter;

class BasePresenter extends Presenter
{
	use AutowireComponentFactories;
	use AutowireProperties;
	use BasePresenterTrait {
		BasePresenterTrait::beforeRender as traitBeforeRender;
	}
}
```

### AuthPresenter (abstraktní — base pro všechny presentery vyžadující přihlášení)

```php
// app/UI/Portal/Presenters/AuthPresenter.php
<?php

namespace App\UI\Portal\Presenters;

use ADT\FancyAdmin\UI\Presenters\AuthPresenterTrait;
use App\Model\Security\SecurityUser;

/**
 * @method SecurityUser getUser()
 */
abstract class AuthPresenter extends BasePresenter
    implements \ADT\FancyAdmin\UI\Presenters\AuthPresenter
{
	use AuthPresenterTrait;
}
```

Traity se na přihlášení a práva ptají `getPortalUser()` (služba `ADT\FancyAdmin\Model\Security\SecurityUser`),
ne `getUser()`. Obvykle je to tatáž služba; projekt, kde presenter dostává přes `injectPrimary()` jinou
vrstvu uživatelů (zákazníky webu), tak pořád kontroluje uživatele administrace. Šablona dostane
v `$user` uživatele portálu.

### ProfilePresenter (stránka „Můj profil")

Osobní údaje přihlášeného uživatele, změna hesla, přihlášená zařízení a karta
přihlašovacích klíčů. Presenter **musí existovat v obou portálových modulech**
(`PortalBackoffice` i `PortalCustomer`) — fancyadmin na něj přesměrovává modulově
relativně (`Profile:default`, viz 19.8 a 19.9), takže uživatel zamčený v customer modulu
se na backoffice presenter nedostane.

```php
// app/UI/Portal/Backoffice/Presenters/Profile/ProfilePresenter.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Backoffice\Presenters\Profile;

use ADT\FancyAdmin\UI\Presenters\Profile\ProfilePresenterTrait;
use App\UI\Portal\Presenters\AuthPresenter;

class ProfilePresenter extends AuthPresenter
{
	use ProfilePresenterTrait;
}
```

V `PortalCustomer` pak stojí vedle sebe `Profile` (moje údaje) a `Profiles` (seznam
profilů účtu) — jsou to dva různé presentery.

### AccountPresenter (stránka „Můj účet")

Zákazník si na ní upravuje **vybraný účet** (`selectedAccount`) — tentýž `AccountForm`,
kterým administrátor edituje účty v backoffice (`Accounts`). Presenter patří do
`PortalCustomer` (URL `/<selectedAccount>/account`), v single-tenant projektu vrací 404.
Na rozdíl od Profilu **není z ACL vyjmutý**: přístup má jen role s resourcem
`portalCustomer.account` (doplní `fancyadmin:generate-missing-acl-resources`).

```php
// app/UI/Portal/Customer/Presenters/Account/AccountPresenter.php
namespace App\UI\Portal\Customer\Presenters\Account;

use ADT\FancyAdmin\UI\Presenters\Account\AccountPresenterTrait;
use App\UI\Portal\Presenters\AuthPresenter;

class AccountPresenter extends AuthPresenter
{
	use AccountPresenterTrait;
}
```

Odkaz „Můj účet" do uživatelského menu se zapíná v `UserMenuFactory` modulu přes
`$userMenu->setAddMyAccountMenuItem(true)` a zobrazí se jen tomu, kdo na resource právo má.

Formulář je jeden pro obě stránky, takže co smí měnit jen administrátor (ceny, limity…),
musí `AccountForm` v projektu sám skrýt — fancyadmin o polích projektu neví.

#### ACL na Profilu: presenter je vyjmutý, změna osobních údajů ne

`AuthPresenterTrait::validatePresenterPermission()` vyjímá `Profile` presenter z běžné
presenter-level ACL kontroly úplně (`isProfilePresenter()` → `return;`). Je to záměr, ne
díra: presenter vždy pracuje jen s daty přihlášeného uživatele a bez výjimky by se neadmin
zamknutý na povinné registraci passkey (viz 19.8, `enforcePasskeyLogin()`) dostal do 403
místo na formulář, kde si klíč zaregistruje. Ze stejného důvodu zůstávají bez ACL i změna
hesla, správa passkeys, grid přihlášených zařízení a `handleLogoutAll()`.

Změna osobních údajů (`firstName`/`lastName`/`phoneNumber`, `PersonalDataFormTrait`) je ale
jediná akce na Profilu, kterou chcete moci projektově omezit (typicky: údaje spravuje jen
account manager, běžný uživatel je jen čte). Ta je proto pod samostatným ACL resourcem
`AclResourceNameEnum::PROFILE_PERSONAL_DATA` (`profile.personalData`), kontrolovaným
explicitně (`SecurityUserTrait::isAllowedPersonalData()`) na **obou** vstupech nezávisle na
presenter-level výjimce:
- `ProfilePresenterTrait::handleEditPersonalData()` — otevření formuláře,
- `ProfilePresenterTrait::createComponentPersonalDataSidePanel()` — odeslání formuláře míří
  signálem přímo na komponentu a `handleEditPersonalData()` obchází, takže bez kontroly i tady
  by šel zámek na signálu obejít.

Šablona `default.latte` navíc tlačítko „Upravit osobní údaje“ skrývá přes
`$canEditPersonalData` (nastavuje `actionDefault()`), aby ho neviděl uživatel, který na něj
stejně nemá právo.

Resource je konfigurovatelný stejným způsobem jako `fullDataAclResource` (`personalDataAclResource`
v `common.neon`, viz sekce 4 a 15) a čerstvá instalace bez proběhlé migrace balíčku nepadá —
`isAllowedPersonalData()` neznámý resource v authorizátoru bere jako "zatím nic neomezuje", ne
jako zákaz (viz sekce 16).

> **BC break (přejmenování z `Account`).** Presenter „Můj účet" se jmenoval `Account`
> a kolidoval s entitou `Account` (tenant) i s presenterem `Accounts` (seznam tenantů).
> Při aktualizaci balíčku je potřeba v projektu:
> - přejmenovat `AccountPresenter` → `ProfilePresenter` v obou modulech
>   (`ADT\FancyAdmin\UI\Presenters\Account\AccountPresenterTrait` →
>   `ADT\FancyAdmin\UI\Presenters\Profile\ProfilePresenterTrait`),
> - přepsat vlastní odkazy `Account:default` → `Profile:default`,
> - přejmenovat `UserMenu::setAddMyAccountMenuItem()` → `setAddMyProfileMenuItem()`
>   a `isAddMyAccountMenuItem()` → `isAddMyProfileMenuItem()`,
> - u vlastních překladů přejmenovat `presenters.account.*` (klíče stránky),
>   `passkeys.account.*` → `passkeys.profile.*` a
>   `modules.web.navbar.account.myAccount` → `modules.web.navbar.profile.myProfile`.
>
> Entita `Account`, `AccountQuery`, `AccountGrid`, `AccountForm`, presenter `Accounts`
> ani routovací parametr `selectedAccount` se nemění. URL se mění z `/<id>/account`
> na `/<id>/profile`; migrace nejsou potřeba.

### Menu (`NavbarMenuFactory`, `UserMenuFactory`)

Factory menu modulu (`<modul>\Presenters\NavbarMenuFactory`, `UserMenuFactory`) skládá
`AuthPresenterTrait` přes DI kontejner (`Container::createInstance()`), takže si v konstruktoru
může injectnout služby — přihlášeného uživatele, překladač… Factory bez konstruktoru vznikne
stejně jako dřív přes `new`. Projekt, jehož presentery neleží v namespace `…\Presenters\…`,
přepíše `getMenuFactoryNamespace()` (vrací namespace, ve kterém factory leží).

V rozbaleném bočním menu se položka s podmenu i skupina s nadpisem (`isToggleable()`) rozbalují
kliknutím a stav si pamatuje `localStorage` (`assets/js/sideMenu.js`). Rozbalené podmenu, které
zasahuje pod spodní okraj menu (nízké okno), se po animaci samo doroluje do pohledu; když je
delší než menu, zastaví se s nadpisem nahoře.

Podmenu může mít **naposledy otevřené stránky** a **zavírací podsekce**, obojí je ve výchozím stavu
vypnuté a zapíná se u položky v kódu. `NavbarMenuItem::setRecentItems(3)` ukáže nahoře v podmenu
nadpis „Naposledy otevřené“ s posledními třemi navštívenými podpoložkami (bez stránky, na které
uživatel právě je, jen ty, které smí vidět). `NavbarSubmenu::setCollapsibleHeadings()` udělá
z nadpisů podmenu (`addHeading()`) tlačítka, kterými se podsekce zavře a otevře; podsekce
s otevřenou stránkou je otevřená vždy. Obojí funguje v bočním menu (rozbaleném i v popoveru
sbaleného), v mobilním menu i v menu rychlé lišty a obojí si pamatuje session
(`NavbarMenuState`, sekce `fancyadmin.navbarMenu`): naposledy otevřené zapisuje
`AuthPresenterTrait::beforeRender()`, zavření podsekce posílá `sideMenu.js` signálem
`toggleSubmenuHeading!`. Nadpisy podsekcí, které se v rozbaleném menu jinak skrývají, jsou
s těmito volbami vidět.

```php
$menu->addMenuItem((new NavbarMenuItem())
	->setLabel('Nastavení')
	->setFaIcon('gear')
	->setupSubmenuItems(function (NavbarSubmenu $submenu): void {
		$submenu->setCollapsibleHeadings();
		$submenu->addHeading('Obchod');
		$submenu->addMenuItem((new NavbarSubmenuItem())->setLabel('Obecné')->setLink('Settings:default'));
		// ...
	})
	->setRecentItems(3));
```

Hlavička uživatelského menu ukazuje vedle avataru jméno a e-mail uživatele. Projekt ji může
nahradit vlastními řádky přes `UserMenu::setHeaderLines()`: první řádek je zvýrazněný titulek,
ostatní jsou pod ním. Texty se vypisují tak, jak jsou — překlad udělá factory. `null` (výchozí)
nechá jméno a e-mail.

```php
class UserMenuFactory implements \ADT\FancyAdmin\Model\Menu\UserMenuFactory
{
	public function __construct(
		private readonly SecurityUser $securityUser,
		private readonly Translator $translator,
	) {
	}

	public function create(): UserMenu
	{
		$userMenu = new UserMenu();

		// Uživatel s jediným účtem nemá výběr účtu - ukážeme mu zákaznické číslo
		if (!$this->securityUser->canSelectAccount()) {
			$userMenu->setHeaderLines([
				$this->securityUser->getIdentity()->getFirstName(),
				$this->translator->translate('app.customerNumber'),
				$this->securityUser->getIdentity()->getSelectedAccount()->getCustomerNumber(),
			]);
		}

		return $userMenu;
	}
}
```

Pod položky menu (nad přepínač tmavého režimu) jde přidat výběr - `UserMenu::addSelect()`
s `UserMenuSelect`. V menu u uživatele (boční panel) je to řádek s popiskem a vybranou volbou,
po najetí myší vedle vyjede seznam voleb (aktuální s fajfkou, na dotykovém zařízení ho otevře klik);
volba je odkaz, typicky signál, který hodnotu uloží a přesměruje. V menu rychlé lišty na mobilu je
to select, jehož změna otevře ajaxem odkaz vybrané volby (`userMenuSelect.js`, projekt s vlastním
výběrem modulů JS ho importuje jako `@fancyadmin/js/userMenuSelect`). Popisek prochází překladačem,
popisky voleb ne (názvy záznamů).
Parametr signálu se nesmí jmenovat jako parametr routy (`id`), odkaz by vedl na jinou stránku.

```php
$userMenu->addSelect((new UserMenuSelect())
	->setLabel('Pobočka')
	->setFaIcon('building')
	->setOptions([1 => 'Praha', 2 => 'Brno'])
	->setSelected($currentBranchId)
	// Nic nevybráno = prázdná volba nahoře, jinak by select ukázal první, jako by byla vybraná
	->setPrompt('- vyberte -')
	->setLink('selectBranch!', 'selectedBranchId'));
```

Položka hlavního menu (`NavbarMenuItem`) může mít **štítek u ikony** - `setBadge(true)` = tečka (např.
nepřečtené novinky), `setBadge(3)` = bublina s číslem, `null` / `false` / `0` nic; `Closure` dostane presenter
a vyhodnotí se až při vykreslení. Je vidět v bočním menu (i sbaleném), v menu rychlé lišty i v liště na mobilu.
`setLinkAttributes([...])` přidá odkazu položky další atributy (`['data-legacy-panel' => true]` - projekt
otevře stránku v bočním panelu, `['target' => '_blank']`). Bez nich se položka vykreslí jako dřív.

```php
$menu->addMenuItem((new NavbarMenuItem())
	->setLabel('Novinky')
	->setFaIcon('bullhorn')
	->setLink('News:panel')
	->setBadge(fn() => $this->news->hasUnread($this->user))
	->setLinkAttributes(['data-legacy-panel' => true]));
```

**Položky v liště na mobilu** - vypnutá rychlá lišta je na mobilu navigace: až pět položek hlavního menu
a vpravo tlačítko Menu (`NavbarMenu::MOBILE_BAR_LIMIT`, víc se na 360 px vedle sebe nevejde). Bez nastavení jsou
v ní první viditelné položky s odkazem nebo podmenu v pořadí menu. `setMobileBar()` (= `true`) položku do lišty
připne - jakmile ji má některá položka, jsou v liště jen takové; `setMobileBar(false)` ji z výchozího výběru vynechá.
V okně Menu zůstávají všechny položky, i ty z lišty. Seznam vrací `NavbarMenu::getMobileBarItems()`.

```php
$menu->addMenuItem((new NavbarMenuItem())
	->setLabel('Komunikace')
	->setFaIcon('comments')
	->setLink('Communication:default')
	->setMobileBar(false));
```

Místo ikony Font Awesome může mít položka **vlastní SVG ikonu** - `setSvgIcon()` má přednost před `setFaIcon()`
a platí v bočním menu, v menu rychlé lišty i v liště na mobilu. Stačí data cesty (`d`) obrysové
ikony 24×24: vykreslí se tahem barvy textu (`currentColor`, tloušťka druhým parametrem, výchozí 1,7) se
zaoblenými konci ve velikosti 1em, třída `menu-svg-icon`. Celé `<svg>…</svg>` se vloží, jak je (jen
z kódu projektu, ne od uživatele). Bez `setSvgIcon()` (nebo s `null`) se kreslí `<i class="fa-solid fa-…">`
jako dřív.

```php
$menu->addMenuItem((new NavbarMenuItem())
	->setLabel('Reality')
	->setFaIcon('house')
	->setSvgIcon('M3 11l9-7 9 7M6 9.5V20h12V9.5'));
```

Vzhled bočního menu dál ladí konfigurace (výchozí hodnoty nechávají menu jako dřív):

- `logoMenuCollapsedPath` - malé logo sbaleného menu (např. jen značka); v rozbaleném menu je
  `logoMenuPath`. Bez něj se ve sbaleném menu zmenší `logoMenuPath`.
- `sideMenuToggle: edge` - menu se sbaluje kulatým tlačítkem na pravé hraně u loga (kolečko
  i v `radius: square`, jako avatary a tečky) místo řádku
  „Sbalit“ v patičce (`footer`, výchozí). Barvy a velikost přes `--menu-wide-edge-toggle-bg`,
  `--menu-wide-edge-toggle-hover-bg`, `--menu-wide-edge-toggle-color` a `--menu-wide-edge-toggle-size`.
- `sideMenuToggleIcon: arrows` - tlačítko na hraně má místo šipky Font Awesome (`chevron`, výchozí)
  SVG dvojitou šipku; levá je průhlednější (`--menu-wide-edge-toggle-faded-opacity`, 0.6).
- Linku pod pásem s logem přes celou šířku panelu zapne `--menu-wide-header-divider`, linku nad patičkou
  (uživatel dole) `--menu-wide-footer-divider` (hodnota jako `border`, např. `1px solid #EDF0F5`;
  výchozí žádná).
- Animaci rozbalování podmenu a skupin řídí `--menu-wide-expand-duration` (200ms)
  a `--menu-wide-expand-easing` (ease).
- Sbalení a rozbalení celého menu: šířka panelu `--menu-wide-toggle-duration` (180ms)
  a `--menu-wide-toggle-easing` (ease). Plynulejší průběh jde zapnout dvěma fázemi (výchozí 0s = vypnuto):
  `--menu-wide-toggle-fade-out-duration` - před sbalením nejdřív zmizí nadpisy skupin, panel
  se zúží až potom (bez nadpisů se zúží hned); `--menu-wide-toggle-content-in-duration` a `--menu-wide-toggle-content-in-delay` - obsah
  menu po přepnutí najede zleva. Hodnoty pro sbalené menu se dají nastavit zvlášť
  v `body.menu-wide.menu-collapsed`. Při `prefers-reduced-motion` se náběh obsahu vynechá.

Krátký údaj u uživatele dole v menu (např. aktuální pobočka) nastaví `UserMenu::setButtonNote()` -
v rozbaleném menu je pod jménem a rolí, ve sbaleném pod avatarem jako popisky položek menu.

`SecurityUser::canSelectAccount()` říká, jestli uživatel vidí v layoutu výběr účtu: v multi-tenant
projektu, když má víc účtů (včetně podúčtů) nebo smí do všech účtů (plná data, backoffice).
Layout se podle ní řídí taky, takže se podmínka nerozejde.

### Kam se uživatel vrátí po přihlášení

Nepřihlášený požadavek na AuthPresenter skončí na přihlašovací stránce a cíl se zapamatuje
do cookie `returnPath` (host-only, HttpOnly, SameSite=Lax, 10 minut) — **bez ohledu na
HTTP metodu**.

Platí tedy invariant, že **nepřihlášený požadavek nikdy nesáhne na session**. Nette
backlink (`Presenter::storeRequest()`) by ji naopak založil, takže by šlo `session_storage`
nafouknout requesty zvenčí: nejde ani o POST, na obejití by stačil GET s hlavičkou
`X-Requested-With: XMLHttpRequest`.

Cenou je, že se **POST po přihlášení nezopakuje** — uživatel skončí na cílové stránce
a formulář odešle znovu. Zopakování POSTu ale stejně z velké části nefungovalo: CSRF token
je `token ^ session ID`, takže když je uživatel nepřihlášený kvůli vypršelé session, po
loginu dostane jiné session ID a replay na CSRF spadne.

`RedirectAfterLoginTrait::redirectAfterLogin()` po přihlášení zkusí nejdřív session
backlink, pak cookie, a nakonec spadne na výchozí route. Backlink fancyadmin sám nezakládá,
ale zpracovat ho umí — aplikace si `storeRequest()` může zavolat sama tam, kde opravdu
potřebuje zopakovat POST, a vzít si za to tu expozici na sebe.

Presenter, který z AuthPresenteru nedědí (typicky výdej souboru z odkazu v e-mailu),
si cíl uloží sám:

```php
use ADT\FancyAdmin\DI\Injects\ReturnPathInject;

class DownloadPresenter extends BasePresenter
{
	use ReturnPathInject;

	protected function startup(): void
	{
		parent::startup();

		if (!$this->getUser()->isLoggedIn()) {
			$this->_returnPath->store($this->getHttpRequest()->getUrl());
			$this->redirect(':Portal:Sign:in');
		}
	}
}
```

Cíl v cookie **není svázaný s identitou** (na rozdíl od session backlinku), takže se na
něm nesmí stavět autorizace — cílová akce si musí právo přihlášeného uživatele ověřit sama.

### Akce jen levné věci, data šablony v renderu

Nette u signálu (`?do=…`) volá `action<Akce>()` stránky, pak signál a nakonec `render<View>()`.
Render se ale **nezavolá**, když signál skončí odpovědí (`sendJson()`, soubor) nebo přesměrováním.
Proto:

- **`action*()`** - jen to, co potřebuje každý požadavek včetně signálů: načíst hlavní záznam,
  ověřit k němu přístup (404/403), připravit to, z čeho staví komponenty.
- **`render*()`** - všechno pro šablonu: seznamy, časové osy, číselníky, statistiky.
- **Komponenty a handlery** si data berou samy přes líné gettery (načtou jednou, pak vrací),
  nespoléhají na to, že je akce připravila do vlastnosti.

JSON signál (kalendář, polling, hledání, AI widget) pak zaplatí jen levnou akci. Těžká příprava
šablony v akci by se dělala u každého takového signálu znovu - na kartě záznamu desítky ms.
Signál, který překresluje snippety, render spouští - příprava, kterou jeho snippety nepotřebují,
se v renderu přeskočí (např. `isLazyComponentSignal()`).

### AJAX (Naja, `naja.js`)

Fancyadmin posílá požadavky přes [Naja](https://naja.js.org) a inicializuje ji sám (`naja.initialize()`
po načtení všech modulů, projekt ji znovu inicializovat nesmí). Ajaxem jdou všechny odkazy a formuláře,
nejen ty s třídou `ajax`:

- odkaz bez `target` a `download`, s relativní adresou (ne `http…`, `//…`, `#…`) a bez třídy `noajax`,
- formulář bez `target`, bez třídy `noajax` a s adresou na stejném webu.

Klik i odeslání se zachytávají delegovaně na `document`, takže ajaxem jdou i odkazy vykreslené z JS.
Obsluha, která zavolá `preventDefault()`, má přednost - odkaz ani formulář se pak neodešle.

**Historie:** adresu do adresního řádku zapíše odkaz a formulář odeslaný přes GET. Formulář odeslaný přes
POST a požadavek z kódu adresu nemění, kromě přesměrování. Adresa, která se bez signálu (`do`, `_sec`)
rovná současné, nový záznam historie nepřidá. Návrat zpět načte stránku znovu ajaxem (bez cache snippetů).

**Jiný layout:** každý požadavek nese hlavičku `X-Fancyadmin-Layout` z `body[data-fancyadmin-layout]`
(`primary` = stránka aplikace s menu a rychlou lištou, `plain` = přihlášení a další stránky bez nich).
Když ajax dojde na stránku s jiným layoutem (přihlášení → aplikace, vypršelé přihlášení → přihlášení),
`BasePresenterTrait::beforeRender()` místo snippetů pošle přesměrování na tutéž adresu s `forceRedirect`
a stránka se načte celá - rychlá lišta, push a další části mimo snippet `body` by jinak zůstaly podle
předchozí stránky (po přihlášení chyběla lišta). `forceRedirect: true` v payloadu umí naja.js obecně.

```js
import naja from 'naja';
import { ajax, onBeforeSnippetUpdate, onContentLoaded } from '@fancyadmin/js/naja';
import { queryAll } from '@fancyadmin/js/dom';

// pro document a pak pro každý překreslený snippet (element); queryAll vrátí i snippet sám, když selektoru odpovídá
onContentLoaded((root) => queryAll(root, '[data-chart]').forEach(initChart));

// element snippetu těsně před překreslením
onBeforeSnippetUpdate((snippet) => { /* ... */ });

// GET z kódu: překreslí snippety, nezruší jiný běžící požadavek, adresu nemění
ajax(url, { page: 2 }).then((payload) => { /* ... */ });

// prvek, který požadavek vyvolal (odkaz, formulář nebo jeho tlačítko)
naja.addEventListener('success', (e) => console.log(e.detail.options.element, e.detail.payload));
```

**Dvojí kliknutí** (`submitLock.js`, načítá ho `naja.js`): tlačítko, kterým se formulář odeslal, a odkaz
s běžícím požadavkem dostanou `disabled` / `aria-disabled` (odkaz třídu `.disabled`), bez spinneru,
další klik nic neodešle. Po dokončení požadavku (úspěch i chyba) se vrátí, při přesměrování
ajaxem až po následném požadavku. Formuláře s `data-adt-submit-form` (renderer `BootstrapFormRenderer`)
zamyká stejně komponenta Form z `adt-js-components`. Odeslání bez tlačítka (průběžné hledání a filtry
gridu přes `requestSubmit()`) se nezamyká. Nativní odeslání POST (`noajax`, upload) zamkne tlačítko až
po sestavení dat formuláře; zpět ho vrátí návrat stránky ze zpětné cache, nebo po 30 s, když odpověď byl
soubor ke stažení. Ručně `lockElement(el)` / `unlockElement(el)` z `@fancyadmin/js/submitLock`.

Požadavek, který chybu ohlásí sám, má volbu `ownErrorHandler: true` (např. řazení řádků gridu) -
obecná hláška projektu o selhaném požadavku (posluchač `error`) ji má vynechat.

**Převod projektu z nette.ajax:**

| nette.ajax | Naja |
|---|---|
| `$.nette.ext('live').after(fn)` | `onContentLoaded(fn)` |
| `$.nette.ext('snippets').before(fn)` | `onBeforeSnippetUpdate(fn)` |
| `$.nette.ajax({ url })` | `ajax(url)` |
| `$.nette.ext('x', { before, success, complete })` | `naja.addEventListener('before' / 'success' / 'complete', (e) => …)`, data v `e.detail` |
| `settings.nette.el`, `settings.nette.form` | `e.detail.options.element`, jeho `form` |
| `$(document).on('ajaxComplete', …)` | `naja.addEventListener('complete', …)` |

Projekt odebere z `package.json` `nette.ajax.js` a `adt-nette-ajax`.

### Bez jQuery (od 2.15)

Fancyadmin jQuery nepotřebuje, nemá ho v závislostech a nenastavuje `window.$` ani `window.jQuery`.
Pomocné funkce místo jQuery jsou v `@fancyadmin/js/dom`: `delegate(type, selector, (e, element) => …)` místo
`$(document).on(type, selector, fn)`, `queryAll(root, selector)` místo `$el.find(selector).addBack(selector)`
a `onDomReady(fn)` místo `$(fn)`. Bootstrap 5 posílá nativní události (`show.bs.modal` …), jeho jQuery rozhraní
(`$(el).modal('show')`) bez jQuery není - `Modal.getOrCreateInstance(el).show()` z `bootstrap`.

**Přechod ze starší verze (2.14 a dřív):**

- Projekt, jehož vlastní JS jQuery používá (i jako globální `$` bez importu), si ho přidá do `package.json`
  a vystaví sám, než se načtou jeho jQuery pluginy:

  ```js
  // assets/js/jquery-global.js, importovat v projektu jako první
  import jQuery from 'jquery';
  window.$ = window.jQuery = jQuery;
  ```

- `onContentLoaded()` a `onBeforeSnippetUpdate()` dávají callbacku element (`document`, element snippetu)
  místo jQuery objektu: `$el.find(s)` → `queryAll(root, s)`, `$el[0]` / `$el.get(0)` → `root`.
- Závislé selecty (`data-dependentselectbox`) spouští `app.js` sám přes `initDependentSelectBoxes(root)`
  z `@fancyadmin/js/dependentSelectBox`; jQuery plugin `$(…).dependentSelectBox(options)` už není. Selecty
  s Tom Selectem se po načtení položek synchronizují, bootstrap-select (`selectpicker`) ne.
- Summernote (`@fancyadmin/js/summernote`, pluginy pro soubory a čištění vloženého textu) z fancyadminu
  zmizel, editor je builtin HugeRte z `adt-js-components`, viz [Editor](#editor-hugerte-data-adt-huge-rte).
  Styly `_summernote.scss` zůstávají pro projekt, který si Summernote zavádí sám.
- Pryč jsou i `@regru/jquery-menu-aim` (menu ho už nepoužívalo), `codemirror` a styly jQuery UI datepickeru.
- Proklik řádku gridu (`click-line-detail`, `click-line-detail-no-link`, `…-im-the-link`) teď opravdu otevře
  detail: kliká na odkaz nativně, takže ho převezme Naja. Dřív ho jQuery `.click()` neotevřel.
- `push.js` posílá ID stránky (`X-Fancyadmin-Push-Client`) s každým požadavkem Naja - dřív jen s jQuery
  AJAXem, který fancyadmin 2 už nepoužíval, a stránka proto dostávala push i o vlastních změnách.

### Editor (HugeRte, `data-adt-huge-rte`)

WYSIWYG editor je builtin HugeRte z `adt-js-components` ≥ 3.7 (MIT fork TinyMCE 6, bez jQuery, vše
v balíku), spouští se sám na `textarea[data-adt-huge-rte]` - místo třídy `summernote` je potřeba atribut
(`->setHtmlAttribute('data-adt-huge-rte')`). Nastavení (TinyMCE 6) jde přes `fancyadmin.jsComponentsConfig`
pod klíčem `huge-rte`, pro jedno pole v atributu, viz README `adt-js-components`. Obdoba dřívější lišty Summernote:

```neon
fancyadmin:
	jsComponentsConfig:
		huge-rte:
			toolbar: 'blocks | bold italic underline strikethrough | bullist numlist | link image | nonbreaking | code fullscreen'
			block_formats: 'Paragraph=p; Heading 2=h2; Heading 3=h3'
			# TinyMCE jinak přepisuje adresy na relativní k administraci, na webu by nevedly nikam
			convert_urls: false
			images_upload_url: true
```

`images_upload_url: true` nahradí `AuthPresenterTrait` adresou signálu `editorUpload!` (dřív `summernoteUpload!`):
obrázek vložený, přetažený nebo vybraný v dialogu se uloží jako entita `File` (povolené typy a velikost
`FileUploadRules`) a do obsahu jde jeho adresa. Bez něj zůstane obrázek v obsahu jako `data:` (`pickLocalImage`).
Jiné soubory než obrázky (odkaz na PDF, audio, video), které uměl plugin Summernote, editor nenahrává.

### JS komponenty a Tom Select (`adt-js-components` 3.4)

Builtiny `adt-js-components` (Select = Tom Select, AjaxSelect, Form, Replicator, DateInput, Chart, …) se spouštějí
samy, jakmile se jejich prvek objeví v dokumentu, a knihovny si nesou jako vlastní závislosti - projekt nic
neregistruje, nevolá `init*()` a neinstaluje `select2`, `forms-replicator` ani `nette-forms`. Tom Select
dostane každý `<select>` bez třídy `select-default` (`JsComponents::DEFAULTS`), nastavení jde přes
`fancyadmin.jsComponentsConfig`.

Co se spouští samo, nastavení a přesměrování builtinu, přechod ze Select2 (volby, API, třídy, styly):
[docs/js-components.md](docs/js-components.md).

### JS, které čte URL (`onPageReady()`)

Fancyadmin dělá ajaxem všechny odkazy a URL mění Naja (`pushState` v `success`),
tedy **po** překreslení snippetů a po `onContentLoaded()`. Kód, který čte parametry z URL (otevřít záložku
z `?activeTab`, modal z `?editRecordId`) a běží v `onContentLoaded()`, proto u odkazu bez redirectu dostane
ještě starou adresu. Takový kód se registruje přes `onPageReady()` - běží po načtení stránky
a po každém AJAX požadavku, až když je URL nová:

```js
import { onPageReady } from '@fancyadmin/js/pageReady';

onPageReady(() => {
	const tab = new URLSearchParams(window.location.search).get('activeTab');
	// ...
});
```

Inicializace prvků z nových snippetů (tooltipy, vlastní pluginy) zůstává v `onContentLoaded()` - ta URL nečte.
Builtiny `adt-js-components` (Tom Select, datum) ji nepotřebují, nové prvky najdou samy.

### Push změn do stránek (`Push`, `push.js`)

Kalendář, úkoly nebo chat se mohou o změně dozvědět hned přes Mercure hub místo pollingu.
Bez hubu (`NullPush`, výchozí) stránky pollují jako dřív. Návod v `docs/push.md`.

### Tablety pro vyplnění a podpis formulářů (`TabletService`, `tablet.js`)

Tablet se jednou spáruje QR kódem a pak mu formuláře chodí přes Web Push (VAPID, bez Firebase).
Formulář čeká u serveru a čekací stránka si ho vyzvedne při načtení a po push zprávě, takže
na tablet bez notifikací dorazí po obnovení stránky.
Každé odeslání je žádost o podpis ve vlastní tabulce (evidence), dokument jde na tabletu rovnou
podepsat biometrickým podpisem a uloží se jako podepsaný dokument (`signed_document`).
Správa tabletů (`TabletsPresenterTrait`) a samostatné stránky tabletu (`TabletDevicePresenterTrait`:
čekací stránka, podpis dokumentu) - stejné ve všech projektech, projekt dodá jen logo a odkaz
na zásady zpracování osobních údajů. Návod v `docs/tablets.md`.

### Biometrický podpis (`BiometricSignatureInput`, `biometricSignature.js`)

Podpis prstem nebo perem se záznamem průběhu psaní, potvrzený kódem z SMS nebo personálem na místě,
s důkazním záznamem (otisk SHA-256 do PDF). Logika je v knihovně `adt/biometric-signature`
(volitelná závislost), fancyadmin k ní dává služby (`biometricSignature: enabled`), pole
`$form->addBiometricSignature()`, JS a styly. Návod v `docs/biometric-signature.md`.

### Tlačítko Filtry a lišta nad gridem (`CollapsibleFiltersTrait`)

Řádek filtrů gridu sbalený pod tlačítkem **Filtry**, rozbalený jen při aktivním filtru (výchozí filtr gridu
se nepočítá). Tlačítko, obsah projektu (blok `toolbar`, např. hromadné akce) a ozubené kolo sloupců jsou v jedné
liště. Trait do potomka `DataGrid`, šablona projektu dál dědí z `$originalTemplate`.
Návod v `docs/datagrid-filters.md`.

### Formuláře v modalech až při otevření (`LazyComponentsTrait`)

Stránka s modaly nemusí při každém zobrazení sestavovat jejich formuláře - `LazyComponentsTrait`
a `assets/js/lazyModal.js` je načtou až při prvním otevření modalu. Návod v `docs/lazy-modal.md`.

### Modal (`modal.latte`)

Modal pro `{embed}` - hlavička s ikonou, tělo, patička se „Zavřít“ a hlavním tlačítkem, formulář přes celý modal,
napojení na `LazyComponentsTrait`; styly dávají formulářům v modalu užší dialog a široké hlavní tlačítko.
Návod v `docs/modal.md`.

### Accordion sekcí (`accordion.latte`, `accordion.js`)

Formuláře stránky jako karty pod sebou s jednou otevřenou sekcí (šablony e-mailů, platební metody):
blok `accordionSection` pro `{embed}`, otevření sekce s chybou, zapamatování otevřené sekce, `?section=`
a odznak napojený na zaškrtávátko. Návod v `docs/accordion.md`.

### Komponenty formulářů (`formComponents.latte`)

Bloky pro dlouhé formuláře detailu záznamu: sekce jako karta (`formSection`), výběr typu jako dlaždice (`choiceTiles`),
přepínač Aktivní v hlavičce (`statusSwitch`) a jazykové verze polí jako záložky (`translations`). K nim tabulka
opakovaných řádků, zděděná hodnota v poli, informační box a počet chyb v záložkách stránky.
Návod v `docs/form-components.md`.

### Tooltip (`tooltip.js`, `_tooltip.scss`)

Bootstrapový tooltip přestylovaný do tiché grafitové bubliny (bez barev značky), s nadpisem (`.tooltip-title`)
a klávesovou zkratkou (`kbd`). Stačí `data-bs-toggle="tooltip"` a `data-bs-title`, nic se neinicializuje
(i v ajaxových snippetech). Ukáže se po 400 ms najetí myší nebo fokusu z klávesnice, mezi sousedy hned,
zavře ho i Esc, na dotyku se neukazuje.
Návod v `docs/tooltip.md`.

### Řazení řádků gridu tažením (`sortable.js`)

Grid se `setSortable()` (tabulka i strom) se řadí tažením za úchyt `.handle-sort` bez jQuery UI.
Nic se neinicializuje, řazení je delegované na `document`, takže funguje i v obsahu z AJAXu. Po přesunu
jde ajaxem signál `getSortableHandler()` s `item_id`, `prev_id`, `next_id` (u stromu i `parent_id`).
Návod v `docs/datagrid-sortable.md`.

### Výběr období (`data-adt-daterange`, `dateRange.js`)

Pole s `data-adt-daterange` (filtr `FilterPeriod`, formuláře projektů) má výběr období nad flatpickrem
místo jQuery daterangepickeru, atribut i hodnota pole zůstávají. Návod v `docs/flatpickr.md`.

### Widgety (`WidgetGridControl`, trait `Dashboard`)

Mřížka widgetů - velké číslo (`addStat`), řada dlaždic (`addTiles`), tabulka (`addTable`), graf Chart.js
s barvami tématu (`addChart`, plugin `fancyadminTheme`) a vlastní šablona (`addTemplate`). Je to obyčejná
komponenta bez závislostí: kdekoli v administraci, pod libovolným jménem a ve víc instancích na jedné stránce
(i vnořená v jiné komponentě). Přehled ji dostane přes trait `Dashboard` (komponenta `dashboard`, rozložení
v `configureDashboard()`). Data se načtou až při vykreslení. Widget může mít výběr období (`WidgetPeriod`,
URL + překreslení jen toho widgetu). Návod v `docs/widgets.md`.

### CSRF ochrana signálů

Stavové akce administrace se spouštějí signály (`?do=...`). SameSite cookie ani hlavička
`Sec-Fetch-Site` nejsou plná náhrada tokenu (nález WEB-06), takže `BasePresenterTrait`
přináší `SignalCsrfProtection`: přihlášený uživatel dostane token vázaný na relaci a signál
bez něj skončí na 403. **Projekt nic nezapojuje a nekonfiguruje.**

Co je kolem toho potřeba vědět:

- **Token je jen v adresách signálů.** Stará se o to `SignalCsrfRouteList` — kořenový router
  projektu z něj musí dědit (viz sekce 13). Že na to projekt nezapomněl, hlídá
  `FancyAdminExtension` při kompilaci kontejneru. V ostatních adresách by token nic nechránil
  a jen by se vlekl adresním řádkem, historií prohlížeče, hlavičkou `Referer` a logy serveru.
- **Formuláře ho dostanou skrytým polem**, které do nich doplní `assets/js/signalCsrf.js`
  (je v `app.js`). Týž skript uklízí token i signál z adresního řádku po ajaxu.
- **Formulář s vlastním `addProtection()` je z kontroly vyjmutý** a na JavaScriptu tedy
  nezávisí. `BaseFormTrait` ho přidává sám (`$csrfProtection = true`), ale až po `initForm()`
  a jen formuláři, který se odesílá POSTem a patří přihlášenému uživateli — proč zrovna tak
  je popsané u `BaseFormTrait::registerCsrfProtection()`. Formuláře odesílané GETem (filtry)
  a hromadné akce gridů vlastní token nemají, ty na skriptu závisí vždy.

### Trvalý panel v layoutu

Na rozdíl od flash zprávy panel nezmizí, dokud platí. Hodí se třeba na hlášku „Změny
katalogu se do pokladen odešlou v 14:30" s tlačítkem „Odeslat hned". Layout ho kreslí na každé
stránce přihlášené části portálu (jen v primární šabloně) nad obsahem stránky, pod řádkem
s výběrem účtu nebo odkazem zpět. Je v toku stránky, ne plovoucí: plovoucí panel by bez řádku
s výběrem účtu zakryl tlačítka hlavičky stránky a na mobilu rychlou lištu.

Panel vrací presenter z `getPersistentNotice()`. Výchozí implementace v `BasePresenterTrait`
vrací `null`:

```php
use ADT\FancyAdmin\UI\Presenters\PersistentNotice;

abstract class AuthPresenter extends BasePresenter implements \ADT\FancyAdmin\UI\Presenters\AuthPresenter
{
	use AuthPresenterTrait;

	protected function getPersistentNotice(): ?PersistentNotice
	{
		$scheduledAt = $this->getSelectedAccount()?->getCatalogueUpdateScheduledAt();
		if (!$scheduledAt) {
			return null;
		}

		return new PersistentNotice(
			'app.catalogueUpdate.panel.scheduled',
			['time' => $scheduledAt->format('H:i')],
			link: $this->link('sendCatalogueUpdate!'),
			linkLabel: 'app.catalogueUpdate.panel.sendNow',
			expiresAt: $scheduledAt,
		);
	}
}
```

- **Text a popisek odkazu jsou klíče překladu**, stejně jako u flash zpráv. Text dostane
  parametry `$parameters`. Výsledek se escapuje. Panel s HTML dostanete jen předáním
  `Nette\Utils\Html` místo řetězce, to se nepřekládá ani neescapuje.
- **Odkaz je hotová adresa**, typicky `$this->link('signal!')`. Token CSRF signálu (viz výše)
  se do ní doplní sám. Odkaz bez `linkLabel` vyhodí výjimku. Odkaz se vykreslí jako
  `btn btn-primary btn-sm`, s `ajax: true` dostane navíc třídu `ajax`.
- **Překreslení řeší fancyadmin.** `getPersistentNotice()` se volá při každém vykreslení
  přihlášené části, i ajaxovém, a u ajaxového signálu ještě před ním. Projekt tak
  `redrawControl()` volat nemusí.
  - Ajax, který jinak nic nepřekresluje (navigace), překreslí celé `body` i s panelem.
  - Ajax, který překresluje jen část stránky (přetažený řádek gridu, uložený boční panel),
    překreslí v `BasePresenterTrait::afterRender()` snippet `persistentNotice` jen tehdy,
    když signál panel změnil. Panel před signálem a při vykreslení se porovnává hodnotově
    (text, parametry, odkaz, popisek, `ajax`, `expiresAt`), takže `getPersistentNotice()` může vracet
    pokaždé novou instanci.
  - Nezměněný panel se nepřekresluje schválně. Některé částečné odpovědi nejsou stránka:
    strom gridu vloží každý snippet odpovědi `getChildren` mezi řádky jako položku stromu.
    Panel by se tam objevil jako falešná položka a řazení tažením (`sortable.js`) by ji
    bralo jako položku stromu bez id.
  - Funguje to jen tehdy, když běží `afterRender()` i `processSignal()` z traitu. Projekt,
    který je přepisuje, je musí zavolat.
- **Platnost** (`expiresAt`, nepovinná): okamžik, kdy panel přestane platit. Na otevřené
  stránce panel v ten okamžik zmizí sám, i když se stránka mezitím nepřekreslí – jinak by
  zůstal, dokud ji uživatel neobnoví nebo nepřejde jinam. Šablona ho vypíše jako
  `data-expires-at` (unix čas v ms, nezávislý na časové zóně) a `assets/js/persistentNotice.js`
  panel odstraní. Čas kontroluje po načtení stránky, po každém ajaxu a po návratu na kartu
  (časovač v neaktivní kartě prohlížeč zdržuje). Server o vypršení neví: hodí se tam, kde
  stav k danému času sám skončí (úloha fronty odešle změny), a po dalším vykreslení ho
  `getPersistentNotice()` stejně nevrátí.
- **Signál z odkazu** může po akci při ajaxu překreslit `flashes`, jinak `redirect('this')`.
  Panel se v obou případech obnoví sám.
- **Vzhled** je třída `.persistent-notice` v `assets/scss/_layout.scss`: bílý pruh přes šířku
  obsahu, text vlevo, tlačítko vpravo, barva textu z `--bs-body-color`.

---

## 15. NEON konfigurace

### common.neon — extensions

```neon
extensions:
	autowired: Kdyby\Autowired\DI\AutowiredExtension
	translation: Contributte\Translation\DI\TranslationExtension
	nettrine.dbal: ADT\DoctrineComponents\DI\DbalExtension
	nettrine.orm: Nettrine\ORM\DI\OrmExtension
	doctrineComponents: ADT\DoctrineComponents\DI\DoctrineComponentsExtension
	nettrine.extensions.atlantic18: Nettrine\Extensions\Atlantic18\DI\Atlantic18BehaviorExtension
	queryObjectDataSource: ADT\QueryObjectDataSource\DI\QueryObjectDataSourceExtension
	fancyadmin: ADT\FancyAdmin\DI\FancyAdminExtension
	datagridComponents: ADT\Datagrid\DI\DataGridComponentsExtension
```

**Poznámka:** DBAL extension je `ADT\DoctrineComponents\DI\DbalExtension` (ne `Nettrine\DBAL\DI\DbalExtension`). Tato extension rozšiřuje Nettrine DBAL o další funkce.

`DoctrineComponentsExtension` registruje `TraitIndexListener` - indexy a unikátní omezení deklarované
na traitech fancyadminu (`AuditLogTrait`, `ApiLogTrait`, `ProfileTrait`, `GridColumnSettingTrait`) Doctrine
sama ignoruje a bez něj by je migrations-diff smazal. Projekt, který extension nemá, dostane listener od `FancyAdminExtension`.

### common.neon — search (auto-registrace services)

```neon
search:
	listeners:
		in: %appDir%/Model/Listeners
		files:
			- *Listener.php
	queries:
		in: %appDir%/Model/Queries
		files:
			- *Factory.php
```

### common.neon — fancyadmin

```neon
fancyadmin:
	project: muj-projekt
	projectName: Můj Projekt
	logoPublicPath: logo.svg
	logoBitmapPublicPath: /images/logo.png
	logoMenuPath: /images/logo.png
	# logoMenuCollapsedPath: /images/logo-mark.svg   # malé logo sbaleného menu (volitelné)
	# sideMenuToggle: edge                           # sbalení tlačítkem na hraně menu (výchozí footer)
	# sideMenuToggleIcon: arrows                     # ikona tlačítka na hraně: SVG dvojitá šipka (výchozí chevron)
	loginPageLogoPath: logo.svg
	context: project
	lostPasswordEnabled: true
	adminHostPath: %env.PORTAL_URL%
	hmr: %hmr%
	customerAclResource: App\Model\Entities\Enums\AclResourceNameEnum::CUSTOMER_HOME
	backofficeAclResource: App\Model\Entities\Enums\AclResourceNameEnum::BACKOFFICE_HOME
	fullDataAclResource: App\Model\Entities\Enums\AclResourceNameEnum::FULL_DATA
	locksDir: %locksDir%
	emailBackgroundColor: '#fff'
	radius: default # square | default | round, viz docs/radius.md
	colors:
		backgroundColor: '#f1f7f7'
		dashboardAccentColor: '#9ad0f5'
		primaryColor: '#42b6a4'
		primaryColorDark: '#3fad9c'
		primaryColorDark20: '#3ba494'
		secondaryColor: '#f1f7f7'
		secondaryColorDark: '#e1eeee'
		secondaryColorDarker: '#d2e5e5'
		ternaryColor: '#101D40'
		ternaryTextColor: '#ffffff'
		loginBackground: 'rgb(90, 97, 120)'
		loginBackgroundInput: 'rgb(255, 255, 255, 0.3)'
		loginBackgroundInputFocus: 'rgb(255, 255, 255, 0.4)'
		loginInputTextColor: '#1a1a1a'
		inputBorder: '1px solid #c8c8c8'
		inputFocusBorder: '0'
		inputFocusBackground: '#f0f0f0'
	# Nepovinné - jen barvy, které se v tmavém režimu mají lišit od výchozí palety
	darkColors:
		primaryColor: '#6fd3c3'
		primaryColorDark: '#8adccf'
```

Projekt bez účtů, nebo s databází pro každého zákazníka, přidá `multiTenant: false` — viz
sekce 27 (Single-tenant režim).

Pozadí pole (`--inputBackground`) a rámeček při najetí myší (`--inputHoverBorder`) v `colors`
nejsou, projekt je nastaví v SCSS na `body`. Bez `--inputHoverBorder` se pole při najetí nemění
(Tom Select bere rámeček focusu). Přihlašovací pole jsou bez rámečku, dokud projekt nenastaví
`--loginInputBorder` (případně `--loginInputHoverBorder`, `--loginInputFocusBorder`). Rozbalený seznam Tom Selectu
zavěšený mimo pole (`dropdownParent: 'body'`) přebírá velikost pole přes `@fancyadmin/js/tomSelectDropdownSize`
— `app.js` ho importuje, projekt s vlastním entry pointem ho importuje sám.

`loginPageLogoPath` je cesta pod `www/images/logos/`. Karta přihlášení (layout mimo `$primaryTemplate`) kreslí
nepřihlášenému odkaz „přejít na přihlášení“ všude kromě stránky přihlášení; tu určuje
`BasePresenterTrait::isSignInPage()` (výchozí `:Portal:Sign:in`), projekt s vlastním přihlašovacím
presenterem ji přepíše.

### Tmavý režim

Přepínač „Tmavý režim" je v uživatelském menu (`@userButton.latte`) a jako ikonka vedle tlačítka Sbalit v bočním menu (`@sideMenu.latte`), obsluha obou je `assets/js/themeToggle.js` (atribut `data-fancyadmin-theme-toggle`).
Volba se ukládá do `localStorage` (`fancyadmin-theme`), bez ní se režim řídí systémem (`prefers-color-scheme`).
Inline skript v hlavičce `@layout.latte` nastaví `<html data-bs-theme="dark|light">` ještě před načtením CSS,
takže stránka světlou neproblikne. Projekt s CSP přes hashe (místo nonce) musí doplnit jeho hash do `script-src`.

- Bootstrap 5.3 se podle `data-bs-theme` přebarví sám.
- Plochy, text a rámečky fancyadminu jsou CSS proměnné `--fa-*` (`_variables.scss`), tmavé hodnoty jsou v bloku `:root[data-bs-theme="dark"]`.
- Barvy z `fancyadmin.colors` mají v tmavém režimu výchozí neutrální paletu, vlastní hodnoty jdou nastavit přes `fancyadmin.darkColors` (stejné klíče, vše nepovinné).
- Projektové styly navazují na `:root[data-bs-theme="dark"]` a JS může poslouchat událost `fancyadmin:theme-change` na `document`.

### common.neon — ORM mapping

```neon
nettrine.orm:
	managers:
		default:
			connection: default
			entityManagerDecoratorClass: App\Model\Doctrine\EntityManager
			lazyNativeObjects: true
			mapping:
				entities:
					namespace: App\Model\Entities
					directories:
						- %appDir%/Model/Entities
				doctrineAuthenticator:
					namespace: ADT\DoctrineAuthenticator
					directories:
						- %appDir%/../vendor/adt/doctrine-authenticator/src
```

**Důležité:** Mapování `doctrineAuthenticator` je potřeba, protože `ADT\DoctrineAuthenticator` obsahuje entity (StorageEntity, LoginAttempt, OnetimeToken) s Doctrine atributy.

### common.neon — services

```neon
services:
	router: App\Core\RouterFactory::create
	jsComponents: ADT\Utils\JsComponents
	- App\Model\Security\Permission
	security.user: App\Model\Security\SecurityUser
	security.userStorage: Nette\Bridges\SecurityHttp\CookieStorage
	security.authenticator:
		factory: App\Model\Security\Authenticator(expiration: '14 days')
		setup:
			- setFraudDetection(true)
			- setExpirationCallback(Closure::fromCallable(@ADT\FancyAdmin\Model\Security\SessionExpirationCallback))
	- ADT\DoctrineAuthenticator\OTP\OnetimeTokenService
	- ADT\FancyAdmin\Model\Security\SessionExpirationCallback
```

### common.neon — datagrid

```neon
datagridComponents:
	locksDir: %locksDir%
	downloadLink: Portal:Download:gridExport
```

### common.neon — translation

```neon
translation:
	locales:
		default: cs
		whitelist: [cs, en]
		fallback: [cs]
	dirs:
		- %appDir%/lang
	localeResolvers: []
	loaders:
		yml: Symfony\Component\Translation\Loader\YamlFileLoader
	translatorFactory: App\Model\Translator
```

### common.neon — atlantic18 (Gedmo)

```neon
nettrine.extensions.atlantic18:
	timestampable: true
	softDeleteable: true
```

### common.neon — decorator

```neon
decorator:
	App\Model\Queries\Abstract\BaseQuery:
		setup:
			- setSecurityUser(@App\Model\Security\SecurityUser)
```

### security.neon - CSP

`security.neon` posílá `Content-Security-Policy` se `script-src 'nonce' 'self'` (Nette z `'nonce'` udělá
`'nonce-…'` pro každý request). Skripty ze stejného originu a `{asset}` projdou samy, inline `<script>`
v šablonách projektu musí mít `n:nonce`, jinak je prohlížeč zablokuje. Inline skript poskládaný v PHP
(mimo Latte) si nonce musí vzít z hlavičky sám, viz `PasswordRevealInput` v `adt/nette-forms-components`.

Nonce nepomůže u skriptu, který přijde v AJAX snippetu (má nonce jiného requestu). `BootstrapFormRenderer`
proto při takové CSP inline skript u chyb formulářů vynechá a třídu `is-invalid` nastaví `SubmitForm`
z `adt-js-components` podle atributu `data-adt-errors-for`. Projekt musí volat `AdtJsComponents.initSubmitForm()`.

`style-src` má v `security.neon` zatím `'unsafe-inline'`. Fancyadmin sám atributy `style` nevykresluje a jeho
`<style>` mají `n:nonce` (hlídá `tests/cspInlineStyles.phpt`), projekt ho tedy může nahradit
`style-src: "'self' 'nonce'"`. Prohlížeč pak zahodí každý atribut `style` z HTML (šablony, `innerHTML`,
`setAttribute('style', …)`) i `<style>` bez nonce nebo z AJAX snippetu - v projektu je nahraďte třídou, dynamickou
hodnotu nastavte přes CSSOM (`el.style.…`, `setProperty()`), to CSP neblokuje. Zbývají místa v jiných balíčcích:
komponenty Recaptcha, Map, GLightbox a editor HugeRte z `adt-js-components`.

Vite dev server vkládá CSS jako `<style>` s nonce z `<meta property="csp-nonce">`, který layout fancyadminu
vykresluje - lokálně s HMR tedy stačí do `style-src` přidat adresu dev serveru, `'unsafe-inline'` není potřeba.
Vlastní layout projektu (web mimo administraci) potřebuje stejný `<meta property="csp-nonce" n:nonce>` před `{asset}`.

Zdroje, které projekt potřebuje navíc (HMR dev server, Keycloak, mapy, …), doplň v konfiguraci projektu.

---

## 16. Migrace

Po nastavení vygenerujte migraci:

```bash
php bin/console migrations:diff
php bin/console migrations:migrate
```

Toto vytvoří tabulky: `identity`, `account`, `profile`, `acl_role`, `acl_resource`, `acl`, `configuration`, `file`, `grid_filter`, `storage_entity` (auth sessions), `login_attempt`, `ext_log_entries` (audit log).

Po migraci vytvořte první identitu:

```bash
php bin/console adt:fancyadmin:create-identity
```

### Aktualizace balíčku — migrace v `src/Migrations`

Balíček nese vlastní Doctrine migrace (`ADT\FancyAdmin\Migrations\*`), které se do projektu
zapojí automaticky (nettrine migrations skenuje i vendor namespace) a při `migrations:migrate`
proběhnou spolu s projektovými. Typicky přidávají jen sloupce/tabulky nebo (jako
`Version20260917100000`, ACL resource `profile.personalData`) systémová data — assignment
existujícího ACL resource všem existujícím rolím, aby se upgradem nikomu nic nezměnilo.

Co si musí projekt po `composer update adt/fancyadmin` dodělat sám:
1. `php bin/console migrations:migrate` — spustí i migrace balíčku.
2. `php bin/console fancyadmin:generate-missing-acl-resources` — dogeneruje projektovou
   migraci pro resources z **projektového** `AclResourceNameEnum` (balíčkové enum cases
   generuje `Version20260917100000` rovnou, `GenerateMissingAclResourcesCommand` navíc
   skenuje `src/Model/Entities/Enums` fancyadminu samo, takže by nemělo najít nic k doplnění
   pro nový resource — spusťte pro jistotu, hlavně kvůli vlastním presenterům/enumům).
3. Pokud projekt chce nový resource `profile.personalData` **omezit** (ne jen mít
   nainstalovaný), odebrat ho ručně u vybraných rolí v Backoffice → Role, nebo vlastní
   migrací — balíček ho z BC důvodů přiděluje všem.

Do doby, než migrace proběhne, kód nespadne: `SecurityUserTrait::isAllowedPersonalData()`
neznámý resource v authorizátoru bere jako "zatím nic neomezuje" (viz sekce 14), takže okno
mezi deployem kódu a spuštěnou migrací není výpadek.

---

## 17. Struktura souborů

```
app/
├── Core/
│   └── RouterFactory.php
├── Model/
│   ├── Doctrine/
│   │   └── EntityManager.php
│   ├── Entities/
│   │   ├── Abstract/
│   │   │   └── BaseEntity.php
│   │   ├── Enums/
│   │   │   └── AclResourceNameEnum.php
│   │   ├── Acl.php
│   │   ├── AclResource.php
│   │   ├── AclRole.php
│   │   ├── Account.php
│   │   ├── Configuration.php
│   │   ├── File.php
│   │   ├── GridFilter.php
│   │   ├── Identity.php
│   │   └── Profile.php
│   ├── Listeners/
│   │   ├── Abstract/
│   │   │   └── BaseListener.php
│   │   ├── AccountFieldBaseListener.php
│   │   ├── CreatedByEntityBaseListener.php
│   │   └── SelectAccountListener.php
│   ├── Queries/
│   │   ├── Abstract/
│   │   │   └── BaseQuery.php
│   │   ├── Factories/
│   │   │   ├── AccountQueryFactory.php
│   │   │   ├── AclRoleQueryFactory.php
│   │   │   ├── ConfigurationQueryFactory.php
│   │   │   ├── GridFilterQueryFactory.php
│   │   │   ├── IdentityQueryFactory.php
│   │   │   └── ProfileQueryFactory.php
│   │   ├── Filters/
│   │   │   └── DefaultFilters.php
│   │   ├── AccountQuery.php
│   │   ├── AclRoleQuery.php
│   │   ├── ConfigurationQuery.php
│   │   ├── GridFilterQuery.php
│   │   ├── IdentityQuery.php
│   │   └── ProfileQuery.php
│   ├── Security/
│   │   ├── Authenticator.php
│   │   ├── Permission.php
│   │   └── SecurityUser.php
│   └── Translator.php
└── UI/
    ├── Portal/
    │   ├── Presenters/
    │   │   ├── AuthPresenter.php
    │   │   └── BasePresenter.php
    │   ├── Backoffice/
    │   │   └── Presenters/
    │   │       └── Profile/
    │   │           └── ProfilePresenter.php
    │   └── Customer/
    │       └── Presenters/
    │           └── Profile/
    │               └── ProfilePresenter.php
    └── Web/
        └── Presenters/
            └── BasePresenter.php
```

Presenter `Profile` („Můj profil") musí být v **obou** portálových modulech — redirecty
fancyadminu na něj jsou modulově relativní (viz sekce 14, 19.8 a 19.9).

---

## 18. Keycloak SSO integrace (volitelné)

Fancyadmin podporuje napojení na jeden nebo více Keycloak serverů/realmů pro SSO autentizaci. Integrace je ve výchozím stavu **vypnutá** a aktivuje se přidáním `keycloak` sekce do konfigurace.

> Technický popis integrace (použité OAuth2/OIDC flows, volané endpointy, bezpečnostní mechanismy) — vhodný pro security review nebo externí partnery provozující vlastní Keycloak — je v [docs/keycloak.md](docs/keycloak.md).

### 18.1 Předpoklady

- Keycloak server s nakonfigurovaným realmem
- Klient v Keycloaku s:
  - **Client authentication**: zapnuto (confidential client)
  - **Service accounts roles**: zapnuto (pro Admin API — vyhledávání a správa uživatelů)
  - **Valid redirect URIs** — pouze exact URIs, žádné wildcardy (OAuth 2.1); `nazev-sso` nahraďte názvem SSO instance (sloupec `name` v Sso entitě):
    - `https://admin.muj-projekt.cz/keycloak-auth/callback?instance=nazev-sso`
    - `https://admin.muj-projekt.cz/keycloak-auth/silent-check?instance=nazev-sso`
  - **Valid post logout redirect URIs**: `https://admin.muj-projekt.cz/keycloak-auth/post-log-out`
  - **Web origins**: `https://admin.muj-projekt.cz`
  - **Require PKCE**: zapnuto, **PKCE Method**: `S256` (Settings → Capability config; server pak request bez `code_challenge` odmítne).
- Service account musí mít roli `manage-users` z `realm-management` clienta
- Druhý (public) klient pro frontend keycloak-js adapter — s **Client authentication: vypnuto**, **Require PKCE** + **PKCE Method** `S256` a **Valid redirect URIs**: `https://admin.muj-projekt.cz/keycloak-auth/silent-check-sso`
- Doporučeno: v realmu aktivovat client policies s vestavěnými profily `oauth-2-1-for-confidential-client` a `oauth-2-1-for-public-client` — Keycloak pak požadavky OAuth 2.1 (PKCE, exact URIs, zakázané granty) vynucuje sám
- `guzzlehttp/guzzle` a `firebase/php-jwt` (validace backchannel logout tokenů) nainstalované v projektu:
  ```bash
  composer require guzzlehttp/guzzle:^7.0 firebase/php-jwt:^6.0
  ```

### 18.2 Sso entita

Fancyadmin vyžaduje entitu `Sso`, která uchovává kompletní konfiguraci Keycloak instancí:

```php
// app/Model/Entities/Sso.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\SsoTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Sso extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Sso
{
    use SsoTrait;
}
```

Po vytvoření entity spusťte migraci.

**SsoTrait poskytuje:**

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | string (unique) | Identifikátor instance |
| `realm` | string | Název Keycloak realmu |
| `baseUrl` | string | Interní URL pro API volání (např. `http://keycloak:8080`) |
| `hostUrl` | string | Veřejná URL pro redirect uživatele (např. `https://auth.muj-projekt.cz`) |
| `clientId` | string | Confidential client ID |
| `clientSecret` | string | Client secret - s `fancyadmin.secretKey` se ukládá zašifrovaný (`SecretCipher`), dosavadní nešifrovaná hodnota se zašifruje při dalším uložení instance |
| `frontendClientId` | string | Public client ID pro keycloak-js adapter |
| `defaultRole` | AclRole (nullable) | Role, která se přiřadí novému uživateli při SSO registraci — relace na entitu `AclRole` (v DB sloupec `default_role_id`) |
| `isActive` | bool | Zapojuje se instance do přihlašování? Default `true` (v DB sloupec `is_active`) |

`baseUrl` i `hostUrl` musí být absolutní http(s) URL — formulář odmítne hodnotu bez schématu.
Kam smí mířit se needituje, to je věc administrátora.

#### Proč `isActive`

Vadná konfigurace instance nebo výpadek jejího Keycloaku znemožní přihlášení SSO
uživatelům na ni navázaným. Deaktivace je způsob, jak takovou instanci odstavit, aniž by
se musela smazat: konfigurace i identity na ni navázané zůstanou zachované. Smazat ji
ostatně nejde, dokud na ní visí identity.

Co deaktivace ovlivní:

- **SSO uživatelé navázaní na instanci** (identita se `sso_id` a alespoň jednou rolí
  s `needs_sso`) se chovají jako **běžní uživatelé s heslem**: přihlásí se lokálním heslem,
  lost password i reset hesla z gridu uživatelů pošlou lokální recovery mail a na Profilu
  si mění lokální heslo. `KeycloakManager::getInstanceForIdentity()` pro ně vrátí `null`
  a všechny tyhle cesty propadnou na stejnou větev, kterou používají uživatelé bez SSO.
- **Callback rozpracovaného requestu, odhlášení a backchannel logout fungují dál.** Odhlášení
  si instanci bere přes `getInstanceForIdentity($identity, activeOnly: false)`, takže uživatel
  přihlášený před deaktivací se odhlásí i z Keycloaku a deaktivace ho neuvězní.

Fallback na heslo je záměr: deaktivace je zároveň nouzový režim, kdy se SSO uživatelé
dostanou do aplikace i při výpadku nebo špatné konfiguraci Keycloaku. Kdo lokální heslo
nemá, nastaví si ho přes lost password. Po reaktivaci instance se přihlašování zase řídí
Keycloakem a lokální heslo se ignoruje.

#### Vyzkoušení instance před aktivací

Akce **Vyzkoušet** v SSO gridu ověří konfiguraci, aniž by se instance musela aktivovat.
Běží ve dvou vrstvách, protože každá chytá jinou třídu chyb:

1. **Serverová sonda**: `client_credentials` grant na `baseUrl`. Ověří interní URL, realm,
   Client ID i Client Secret. Nepotřebuje prohlížeč, takže když selže, končí se hned a do
   gridu se rovnou zapíše chyba.
2. **Zkušební průchod**: admin projde reálným silent checkem (`prompt=none`) na `hostUrl`
   přes existující `silent-check` redirect URI. Tenhle krok ověří jen ty případy, kdy
   Keycloak **přesměruje zpět** do aplikace:
   - `code` v odpovědi (admin má v Keycloaku session) i `error=login_required`
     (resp. `interaction_required`) jsou **úspěch**: Keycloak request přijal a zpracoval,
     jen zrovna neběží žádná SSO session. U admina, který v Keycloaku přihlášený není, je to
     očekávaný výsledek.
   - Jiná OAuth chyba (např. `unauthorized_client`, `invalid_scope`) se zobrazí jako
     chybová hláška s kódem chyby. Kód se před zobrazením sanitizuje na `[a-z0-9_.-]`,
     max 64 znaků, aby se do hlášky nedostalo nic, co do parametru vloží Keycloak nebo někdo
     za něj.

Co zkušební průchod **neověří** hláškou: když Keycloak `client_id` nezná, `redirect_uri`
nemá registrované, nebo `hostUrl` není z prohlížeče dosažitelná, Keycloak zpět nepřesměruje.
Admin skončí na chybové stránce Keycloaku (typicky `Invalid parameter: redirect_uri`,
`Client not found`), resp. na síťové chybě prohlížeče, a do aplikace se nevrátí. Právě to,
že se nevrátil do gridu, je v těchto případech výsledek testu.

Výsledek se do gridu dostane přes návratovou URL: `actionSilentCheck` k `backRedirect` ze
session přidá query parametr `ssoTest` (konstanty `Keycloak::SSO_TEST_PARAM`,
`Keycloak::SSO_TEST_OK`, hodnota `ok` nebo kód chyby) a `SsoPresenterTrait::actionDefault`
z něj udělá flash zprávu a URL redirectem vyčistí, aby se hláška při refreshi neopakovala.
Flash zpráva se nepoužívá přímo, protože redirect na absolutní URL by ji do cílové stránky
nepřenesl.

Průchod **nikoho nepřihlásí**: příznak `isTest` se drží v session u jednorázového `state`
(ne v URL, aby nešel podvrhnout) a `actionSilentCheck` podle něj místo autentizace jen
ohlásí výsledek. Přijatý `code` se za token nevymění. Bez toho by se admin mohl přihlásit
cizí identitou, případně by se přes `defaultRole` provisionovala nová.

Používá se existující `silent-check` redirect URI, takže se v Keycloaku **nic nepřidává**.

#### Automatický silent SSO na přihlašovací stránce není

Přihlašovací stránka nepřihlášeného návštěvníka na Keycloak sama nepřesměrovává. SSO
uživatele tam pošle až e-mailové směrování: po zadání e-mailu (AJAX `checkKeycloak`, bez JS
při odeslání formuláře) se podle identity najde její instance. Pokud má uživatel v Keycloaku
aktivní session, vrátí se rovnou přihlášený bez hesla. Při přechodu mezi aplikacemi
ve stejném realmu tedy uživatel zadá v další aplikaci jen e-mail.

Dřívější automatický `prompt=none` check pro všechny aktivní instance byl zrušený:

- přesměrovával přes Keycloak každého nepřihlášeného návštěvníka, i uživatele s heslem,
- při výpadku Keycloaku nikdo neviděl přihlašovací formulář,
- klienty bez cookies (monitoring, boti) posílal do smyčky redirectů.

Endpoint `silent-check` zůstává jen pro zkušební průchod (viz výše) a nikoho nepřihlásí.

### 18.3 NEON konfigurace

V neonu se Keycloak pouze zapíná/vypíná. Veškerá konfigurace instancí je v tabulce `sso`:

```neon
fancyadmin:
    # ... ostatní konfigurace ...
    keycloakEnabled: true
```

Pokud je `keycloakEnabled` nastaveno na `false` (výchozí), vše Keycloak-related je vypnuté a projekt funguje jako dříve.

Pro lokální vývoj se self-signed certifikátem lze vypnout validaci TLS certifikátu Keycloak serveru volbou `keycloakVerifySsl: false`. Na produkci musí zůstat výchozí `true` — přes tento kanál jde výměna authorization code za tokeny včetně client_secret.

### 18.4 Nastavení SSO v databázi

1. **Vytvořte záznamy v tabulce `sso`** s kompletní konfigurací Keycloak instance:

   | id | name | realm | baseUrl | hostUrl | clientId | clientSecret | frontendClientId | default_role_id | is_active |
   |---|---|---|---|---|---|---|---|---|---|
   | 1 | hlavni | muj-realm | http://keycloak:8080 | https://auth.example.cz | app-client | secret123 | app-public | 5 | 1 |

   Kde `default_role_id` je cizí klíč na `acl_role.id` — ID role, která se automaticky přiřadí novému uživateli při prvním SSO přihlášení. Pokud nechcete automatické přiřazení role, nechte `NULL`.

   `is_active` (`TINYINT(1) NOT NULL DEFAULT 1`) říká, zda se instance zapojuje do přihlašování (viz 18.2, „Proč `isActive`"). Novou instanci lze založit s `0`, vyzkoušet ji akcí **Vyzkoušet** a aktivovat až potom.

   **Migrace:** knihovna migraci pro tabulku `sso` nepřináší (v `src/Migrations/` je jen nesouvisející migrace), sloupce vznikají z `SsoTrait` v entitě projektu. Sloupec `is_active` si proto projekt musí do existující tabulky přidat sám, buď vygenerováním migrace z entity, nebo ručně:

   ```sql
   ALTER TABLE sso ADD is_active TINYINT(1) DEFAULT 1 NOT NULL;
   ```

2. **Označte role, které vyžadují SSO**: v tabulce `acl_role` nastavte `needs_sso = 1` u rolí, jejichž uživatelé se mají přihlašovat výhradně přes Keycloak. Sloupec `acl_role.sso_id` neexistuje, role sama na konkrétní instanci navázaná není.

3. **Navažte identity na instanci**: v tabulce `identity` nastavte `sso_id` na `sso.id`. Identita se přihlašuje přes SSO, když má `identity.sso_id` **a zároveň** alespoň jednu roli s `needs_sso = 1` Samotná vazba `sso_id` bez takové role SSO nevynutí a samotná role bez `sso_id` neříká, přes kterou instanci se přihlašovat.

Při zadání emailu na login stránce fancyadmin zjistí SSO instanci z identity (`identity.sso_id` + role s `needs_sso`) a přesměruje na odpovídající Keycloak. Pokud identita takovou vazbu nemá, zobrazí se standardní přihlášení heslem. Pokud vazbu má, ale instance je deaktivovaná, heslem se nepřihlásí a dostane hlášku o dočasné nedostupnosti SSO (viz 18.2).

### 18.5 Presentery

Vytvořte dva presentery pro Keycloak OAuth2 flow:

```php
// app/UI/Portal/Presenters/KeycloakAuth/KeycloakAuthPresenter.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Presenters\KeycloakAuth;

use ADT\FancyAdmin\UI\Presenters\Keycloak\KeycloakAuthPresenterTrait;
use App\UI\Portal\Presenters\BasePresenter;

class KeycloakAuthPresenter extends BasePresenter
{
    use KeycloakAuthPresenterTrait;
}
```

```php
// app/UI/Portal/Presenters/KeycloakLog/KeycloakLogPresenter.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Presenters\KeycloakLog;

use ADT\FancyAdmin\UI\Presenters\Keycloak\KeycloakLogPresenterTrait;
use App\UI\Portal\Presenters\BasePresenter;

class KeycloakLogPresenter extends BasePresenter
{
    use KeycloakLogPresenterTrait;
}
```

### 18.6 JavaScript

V `app.js` projektu přidejte import keycloak adaptéru pro silent SSO check:

```js
import { keycloakLoginSync } from '../path/to/vendor/adt/fancyadmin/assets/js/keycloak';
keycloakLoginSync();
```

Pro keycloak email check na login formuláři importujte modul **eagerly** v `app.js`:

```js
import '../path/to/vendor/adt/fancyadmin/assets/js/signInKeycloak';
```

> **Důležité:** import musí být eager (ne přes `AdtJsComponents.init`, který modul načítá lazy až
> když je formulář na stránce). Modul si při importu naváže delegovaný `change` listener na `document`,
> takže funguje i pro login formulář vložený přes AJAX (např. po odhlášení), aniž by se musel
> reinicializovat. Při lazy načtení by se po AJAX přepnutí na `/sign/in` listener nenavázal.

**Závislost:** Projekt musí mít nainstalovaný npm balíček `keycloak-js`:
```bash
yarn add keycloak-js
```

**CSP:** s `security.neon` volá keycloak-js Keycloak server přes `fetch` (token, refresh), takže jeho URL
musí být v `connect-src` projektu, jinak ho `connect-src 'self'` zablokuje:

```neon
http:
    csp:
        connect-src: "'self' https://auth.muj-projekt.cz"
```

### 18.7 Co se děje automaticky

Po zapnutí Keycloak konfigurace fancyadmin automaticky:

- **Registruje routy** `keycloak-auth/<action>` a `keycloak-log/<action>` v Portal modulu
- **Login formulář** — přidá `data-keycloak-check-url` atribut na email input; po zadání emailu JS zjistí SSO instanci z identity/role a přesměruje na odpovídající Keycloak
- **Logout** — `Sign:out` automaticky odhlásí i z Keycloaku (pokud se uživatel přihlásil přes SSO)
- **Frontend** — do layoutu injektuje `window.__keycloakSettings` pro keycloak-js adapter (silent SSO check, token refresh)
- **Registrace při SSO** — pokud se přes Keycloak přihlásí uživatel, který v aplikaci neexistuje, automaticky se mu vytvoří identita s vazbou na SSO instanci a `defaultRole` (pokud je nakonfigurovaná). Toto chování zajišťuje `autoRegister: true` v interním volání `loginUser()` — lze přepsat rozšířením třídy `Keycloak` (viz 18.11)

### 18.8 Keycloak služba — správa uživatelů

Keycloak instance jsou dostupné přes `KeycloakManager`:

```php
$manager = $this->_fancyAdmin->getKeycloakManager(); // null pokud je Keycloak vypnutý

// Získat konkrétní instanci podle názvu
$keycloak = $manager->getInstance('hlavni');

// Získat instanci podle identity (identity.sso_id + role s needs_sso; deaktivovaná instance vrátí null)
$keycloak = $manager->getInstanceForIdentity($identity);

// Získat instanci, přes kterou je přihlášen aktuální uživatel (ze session)
$keycloak = $manager->getInstanceFromSession();
```

Každá instance poskytuje metody pro správu uživatelů přes Admin API:

```php
// Registrace uživatele v Keycloaku (vrací existujícího pokud už existuje)
$keycloakUser = $keycloak->registerUser($identity, 'heslo', temporaryPassword: false);

// Aktualizace údajů (email, jméno, příjmení)
$keycloakUser = $keycloak->updateUser($identity);

// Deaktivace / aktivace
$keycloak->disableUser($identity);
$keycloak->enableUser($identity);

// Nastavení hesla
$keycloak->setUserPassword($identity, 'noveHeslo', temporary: true);

// Vyhledání uživatele podle emailu
$keycloakUser = $keycloak->findUser('user@example.com');

// Odeslání emailu pro reset hesla přes Keycloak (execute-actions-email)
// Keycloak pošle svůj email s odkazem na formulář; po nastavení hesla KC přesměruje na $redirectUri
$keycloak->sendPasswordResetEmail($identity, redirectUri: 'https://admin.muj-projekt.cz/sign/in');
```

Pro přesměrování přihlášeného uživatele na změnu hesla přímo v Keycloaku (Application-Initiated Action) použijte `getUpdatePasswordUrl()` — Keycloak si sám vyžádá re-autentizaci současným heslem, ohlídá password policy i 2FA a po nastavení nového hesla vrátí uživatele zpět do aplikace:

```php
// URL pro přesměrování na změnu hesla v Keycloaku
$url = $keycloak->getUpdatePasswordUrl(
    backRedirect: 'https://admin.muj-projekt.cz/profil',
    loginHint: $identity->getEmail(),
);
$this->redirectUrl($url);
```

### 18.9 Backchannel logout

Keycloak podporuje backchannel logout — při ukončení session v Keycloaku (odhlášení, expirace, deaktivace uživatele) Keycloak pošle POST request na aplikaci, která invaliduje lokální session uživatele.

#### Nastavení v Keycloaku

V Keycloak admin panelu → **Clients** → váš confidential client → **Settings**:

1. **Backchannel logout URL**:
   ```
   https://admin.muj-projekt.cz/keycloak-auth/backchannel-logout?instance=nazev-sso
   ```
   Kde `nazev-sso` odpovídá hodnotě `name` v tabulce `sso`.

2. **Backchannel logout session required**: **On**

Opakujte pro každou SSO instanci s odpovídajícím `?instance=` parametrem.

#### Co se děje

1. Keycloak pošle POST s `logout_token` (JWT) na backchannel URL
2. Aplikace token zvaliduje podle OIDC Back-Channel Logout spec (podpis proti JWKS realmu, iss, aud, events, replay ochrana) — vyžaduje `firebase/php-jwt`; nevalidní token dostane `400`
3. Z tokenu získá `sub` (Keycloak user ID)
4. Přes Admin API zjistí email uživatele
5. Najde lokální identitu podle emailu
6. Invaliduje všechny její sessions (`Authenticator::clearIdentity`)

Tím je zajištěno, že:
- Uživatel odhlášený z Keycloaku je automaticky odhlášen i z aplikace
- Uživatel deaktivovaný v Keycloaku ztrácí přístup okamžitě (session je ukončena a nové SSO přihlášení selže)

### 18.10 Přidání nové Keycloak instance

Postup pro přidání další SSO instance do existujícího projektu:

1. **DB** — vytvořte nový záznam v tabulce `sso` s kompletní konfigurací (realm, URL, credentials)
2. **DB** — u identit nastavte `identity.sso_id` na novou instanci a u jejich rolí `acl_role.needs_sso = 1`
3. **Keycloak** — v novém clientu nastavte backchannel logout URL (viz 18.9)

Žádná změna PHP kódu, `.env` ani neon konfigurace není potřeba. Instance se vytváří dynamicky z databáze.

### 18.11 Rozšíření chování

Keycloak službu lze rozšířit v projektu — např. pro úpravu logiky vytváření identity při SSO loginu:

```php
class MyKeycloak extends \ADT\FancyAdmin\Model\Security\Keycloak\Keycloak
{
    protected function createIdentity(array $userInfo): Identity
    {
        $identity = parent::createIdentity($userInfo);
        // vlastní logika — přiřazení kontextu, notifikace, atd.
        return $identity;
    }
}
```

Pro použití vlastní třídy je potřeba rozšířit `KeycloakManager::createInstanceFromSso()` v projektu.

---

## 19. Passkeys (WebAuthn)

Fancyadmin podporuje přihlašování přes passkeys (WebAuthn) postavené na knihovně
[lbuchs/webauthn](https://github.com/lbuchs/WebAuthn). Passkeys jsou **opt-in** — zapínají
se configem `passkeyEnabled: true` (default `false`, viz 19.2). Při vypnuté featuře se
nevykresluje tlačítko na login stránce ani karta na stránce Profil a všechny passkey operace
jsou zablokované i server-side (`PasskeyService::assertEnabled()`). Existující klíče
v DB při vypnutí zůstávají — po opětovném zapnutí zase fungují. Ve výchozím stavu je passkey
alternativa k heslu; rolí s flagem `needs2fa` se ale dá přihlášení klíčem **vynutit** a heslo
takové identitě přestane fungovat (viz 19.8). Klíč si může zaregistrovat i identita
navázaná na Keycloak SSO, aby měla 2FA připravené na dobu, kdy jí SSO bude zrušeno.
Uživatel s povinným Keycloak loginem (SSO instance + role s `needsSso`) se ale přes
passkey nepřihlásí: místo přihlášení ho login formulář natvrdo přesměruje na Keycloak.

Při `passkeyEnabled: false` (default) projekt **nemusí mít žádné passkey třídy** —
entitu, query, factory, form, grid ani passkey trait v Identity (sekce 19.3-19.5);
v tabulce `identity` pak není žádný passkey sloupec. Při `passkeyEnabled: true`
jsou povinné; extension to zvaliduje při kompilaci DI kontejneru a chybějící
infrastrukturu ohlásí srozumitelnou chybou.

Co uživatel dostane:

- **Login stránka** — tlačítko „Přihlásit se přihlašovacím klíčem" (usernameless login,
  prohlížeč nabídne uložené discoverable credentials). Tlačítko je jediná cesta —
  passkey se **nenabízí automaticky** v autofillu email pole (conditional mediation
  není zapnutá)
- **Profil** — karta „Přihlašovací klíče": přidání klíče (side panel s povinným názvem),
  smazání, badge pro synchronizované klíče (zálohované u správce passkeys)

### 19.1 Požadavky

- **HTTPS** — WebAuthn funguje jen v secure kontextu (výjimka: `localhost`)
- **rpId = doména admin hostu** — klíče jsou svázané s doménou. Default se odvozuje
  z `adminHostPath`, ale **doporučujeme nastavit `passkeyRpId` explicitně**: jeho pozdější
  změna zneplatní všechny už registrované klíče, takže je to hodnota, kterou chcete mít
  vědomě v konfiguraci, ne odvozenou. Nastavte ji na přesnou doménu adminu, ne na
  nadřazenou domain (širší rpId znamená, že klíč jde použít i na ostatních subdomén).
  Když rpId není známé (`passkeyRpId` prázdné a z `adminHostPath` se nedá odvodit),
  kontejner se nezkompiluje a řekne proč.
- Pokud se doména mění napříč prostředími (staging, migrace), řešte to stabilním DNS
  názvem, ne širším rpId.

### 19.2 NEON konfigurace

```neon
fancyadmin:
    # ... ostatní konfigurace ...
    # Zapnutí passkeys — bez tohoto flagu je celá featura vypnutá (default: false)
    passkeyEnabled: true
    # Relying Party ID — doména; když není nastaveno, odvodí se host z adminHostPath
    passkeyRpId: admin.muj-projekt.cz
    # Relying Party name — zobrazuje se v dialogu autentikátoru; default = projectName
    passkeyRpName: Můj projekt
    # Záchranná cesta při vynuceném 2FA: jednorázový kód na e-mail (default: true, viz 19.9)
    passkeyEmailOtpEnabled: true
    # Zamknout uživatele přihlášeného kódem na Profil, dokud si nepřidá klíč (default: false)
    passkeyEnrollmentRequired: false
```

Povinné je jen `passkeyEnabled` (pro zapnutí), zbytek je volitelný.
`passkeyEmailOtpEnabled` i `passkeyEnrollmentRequired` jsou aktivní jen při
`passkeyEnabled: true`; při vypnutém `passkeyEmailOtpEnabled` platí tvrdá zeď popsaná v 19.8.

### 19.3 Entity — Passkey + rozšíření Identity

Entita Identity musí použít `IdentityPasskeysTrait` a implementovat `HasPasskeys`
(PasskeyService na ten interface spoléhá):

```php
// app/Model/Entities/Identity.php — přidat k existující entitě
use ADT\FancyAdmin\Model\Entities\IdentityPasskeysTrait;
use ADT\FancyAdmin\Model\Entities\Traits\HasPasskeys;

#[ORM\Entity]
class Identity extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Identity, HasPasskeys /* , ... */
{
    use IdentityTrait;
    use IdentityPasskeysTrait;
}
```

```php
// app/Model/Entities/Passkey.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\PasskeyTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Passkey extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\Passkey
{
    use PasskeyTrait;
}
```

**PasskeyTrait poskytuje:**

| Sloupec | Typ | Popis |
|---|---|---|
| `identity` | Identity (FK, ON DELETE CASCADE) | Vlastník klíče |
| `name` | VARCHAR(64) | Uživatelský název klíče |
| `credentialId` | VARBINARY(255), unique | Raw binary credential ID |
| `publicKey` | TEXT | Veřejný klíč (PEM) |
| `signCount` | INT UNSIGNED | Signature counter (detekce klonu) |
| `aaguid` | BINARY(16), nullable | AAGUID autentikátoru |
| `transports` | JSON, nullable | Transports z prohlížeče |
| `backupEligible` / `backupState` | BOOL, nullable | Backup flags (synchronizovaný klíč) |
| `createdAt` | DATETIME | Vytvořeno |
| `lastUsedAt` | DATETIME, nullable | Poslední přihlášení klíčem |

`IdentityPasskeysTrait` přidává do tabulky `identity` nullable sloupec `passkey_user_handle`
(BINARY(32)) — náhodný opaque WebAuthn user handle, generovaný při registraci prvního klíče
(autentikátoru se nikdy neposílá interní ID identity) — a inverzní vazbu `getPasskeys()`.

> Kolekci `passkeys` si nemapujte ručně. `PasskeyTrait` ji sice vyžaduje kvůli `inversedBy`,
> ale ruční kolekce projde i `orm:validate-schema` — a protože entitě pak chybí
> `HasPasskeys` (a s ním `passkeyUserHandle`), registrace klíče spadne za běhu na 500.
> Při `passkeyEnabled: true` to hlídá `FancyAdminExtension` už při kompilaci kontejneru.

### 19.4 Query + factory

```php
// app/Model/Queries/PasskeyQuery.php
<?php

declare(strict_types=1);

namespace App\Model\Queries;

use ADT\FancyAdmin\Model\Entities\Account;
use ADT\FancyAdmin\Model\Queries\PasskeyQueryTrait;
use App\Model\Entities\Passkey;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends Base\BaseQuery<Passkey>
 */
class PasskeyQuery extends Base\BaseQuery implements \ADT\FancyAdmin\Model\Queries\PasskeyQuery
{
    use PasskeyQueryTrait;

    protected function applySecurityFilter(): void {}
    protected function applyAccountFilter(QueryBuilder $qb, Account $account): void {}
}
```

```php
// app/Model/Queries/Factories/PasskeyQueryFactory.php
<?php

namespace App\Model\Queries\Factories;

use App\Model\Queries\PasskeyQuery;

interface PasskeyQueryFactory extends \ADT\FancyAdmin\Model\Queries\Factories\PasskeyQueryFactory
{
    public function create(): PasskeyQuery;
}
```

### 19.5 Form + grid (stránka Profil)

```php
// app/UI/Portal/Components/Forms/Passkey/PasskeyForm.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\Passkey;

use ADT\FancyAdmin\UI\Components\Forms\Passkey\PasskeyFormTrait;
use App\UI\Portal\Components\Forms\Base\BaseForm;

class PasskeyForm extends BaseForm implements \ADT\FancyAdmin\UI\Components\Forms\Passkey\PasskeyForm
{
    use PasskeyFormTrait;
}
```

```php
// app/UI/Portal/Components/Forms/Passkey/PasskeyFormFactory.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\Passkey;

interface PasskeyFormFactory extends \ADT\FancyAdmin\UI\Components\Forms\Passkey\PasskeyFormFactory
{
    public function create(): PasskeyForm;
}
```

```php
// app/UI/Portal/Components/Grids/Passkey/PasskeyGrid.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Grids\Passkey;

use ADT\Datagrid\Component\DataGrid;
use ADT\FancyAdmin\UI\Components\Grids\Passkey\PasskeyGridTrait;
use App\UI\Portal\Components\Grids\Base\BaseGrid;

class PasskeyGrid extends BaseGrid implements \ADT\FancyAdmin\UI\Components\Grids\Passkey\PasskeyGrid
{
    use PasskeyGridTrait {
        initGrid as initGridTrait;
    }

    public function initGrid(DataGrid $grid): void
    {
        parent::initGrid($grid);
        $this->initGridTrait($grid);
    }
}
```

```php
// app/UI/Portal/Components/Grids/Passkey/PasskeyGridFactory.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Grids\Passkey;

interface PasskeyGridFactory extends \ADT\FancyAdmin\UI\Components\Grids\Passkey\PasskeyGridFactory
{
    public function create(): PasskeyGrid;
}
```

Factory interfaces se registrují automaticky přes stávající `search` sekce v neonu
(`*Factory.php` v `Model/Queries` a `UI/Portal/Components`).

### 19.6 Migrace

Knihovna **žádnou migraci nedodává** — schéma vlastní projekt:

```bash
php bin/console migrations:diff
php bin/console migrations:migrate
```

Vytvoří tabulku `passkey` a přidá sloupec `identity.passkey_user_handle`.

### 19.7 Jak to funguje (bezpečnostní poznámky)

- Attestation format `none` (standard pro passkeys), `residentKey: required`
  (discoverable credentials), `userVerification: required`
- Login je usernameless — prázdné `allowCredentials`, klíč se hledá podle credential ID
  z assertion (credential-first lookup); `userHandle` se ověřuje proti
  `identity.passkey_user_handle` přes `hash_equals()`
- Challenge se drží v Nette session, one-shot (po přečtení se maže), expirace 5 minut,
  oddělené klíče pro registraci a login
- Všechny binárky v JSON jsou base64url (`PublicKeyCredential.toJSON()` formát)
- Signature counter se ověřuje (`lbuchs/webauthn` vyhodí chybu při poklesu — možný klon klíče)
- Neaktivní identita a SSO identita se klíčem nepřihlásí; po loginu platí stejný ACL check
  jako u hesla (customer/backoffice resource)
- Ceremony se spouští jen kliknutím na tlačítko — na server nejde žádný request, dokud
  uživatel neklikne, takže anonymní návštěvník login stránky nedostane session cookie
  (challenge se do session zapisuje až v okamžiku ceremony)

### 19.8 Vynucení přihlášení klíčem (2FA)

ACL role má flag **`needs2fa`** („Vyžaduje 2FA" ve formuláři role). Identita, která má
alespoň jednu roli s tímto flagem, se smí přihlásit **výhradně přihlašovacím klíčem** —
heslo jí login formulář odmítne s hláškou `fcadmin.passkeys.errors.passwordDisabled`
(kontrola běží až za `authenticate()`, aby se hláška nedala použít na enumeraci účtů).
Při zapnutém `passkeyEmailOtpEnabled` (default) se místo té hlášky nabídne druhý krok
s jednorázovým kódem na e-mail — viz 19.9.

Požadavek se vyhodnocuje přes **všechny role identity**: její vlastní i role všech jejích
profilů. Uživatel s více profily tedy 2FA neobejde přepnutím účtu.

**Precedence SSO > 2FA > heslo.** Identita s rolí `needsSso` a přiřazenou (aktivní) SSO
instancí se dál řeší Keycloakem a `needs2fa` se u ní ignoruje — autoritou je poskytovatel
identity, kde se druhý faktor nastavuje. Jakmile SSO odpadne (zrušená vazba nebo
deaktivovaná instance), `needs2fa` se aktivuje.

**Bootstrap okno.** Dokud uživatel žádný klíč nemá, dostane se dovnitř i bez něj — jinak by
se k registraci prvního klíče nedostal. Při zapnutém `passkeyEmailOtpEnabled` (default) po
něm systém kromě hesla chce i jednorázový kód z e-mailu (19.9); při vypnutém mu stačí heslo.
Aplikace ho pak pustí jen na stránku **Profil**:
`AuthPresenterTrait::startup()` ho odjinud přesměruje na `Profile:default` s hláškou
`fcadmin.passkeys.messages.enrollmentRequired` a stránka mu nad kartou s klíči vysvětlí,
proč je tam zamčený — pokud je zapnuté `passkeyEnrollmentRequired` (19.9), jinak se dostane
kamkoliv. Po registraci prvního klíče je heslo pro něj mrtvé. Při vypnutém
`passkeyEmailOtpEnabled` je to **vědomé omezení**: v bootstrap okně pak stojí bezpečnost
účtu jen na heslu, takže flag zapínejte společně s rozumnou politikou hesel a u existujících
uživatelů ideálně až po tom, co si klíč zaregistrují.

**Stránka Profil je vyjmutá z generického presenter ACL checku**
(`AuthPresenterTrait::validatePresenterPermission()`), protože ukazuje vždy jen data
přihlášeného uživatele — a hlavně proto, že resource `portalBackoffice.profile` /
`portalCustomer.profile` projekty typicky nemají a neadmin by místo registrace klíče
skončil ve 403. Presenter `Profile` proto **musí existovat v obou modulech**
(`PortalBackoffice` i `PortalCustomer`) — redirect v `enforcePasskeyLogin()` je modulově
relativní, takže uživatel zamčený v customer modulu se na backoffice presenter nedostane.
V `PortalCustomer` tak stojí vedle sebe `Profile` (moje údaje přihlášeného uživatele)
a `Profiles` (seznam profilů účtu); jsou to dva různé presentery a je to v pořádku.

**Precedence kontrol při každém requestu.** `AuthPresenterTrait::enforcePasskeyLogin()` je
vyhodnocuje v tomhle pořadí a na pořadí záleží:

1. session vzniklá jednorázovým kódem (`otpSession`, 19.9) — druhým faktorem prošla, takže
   se nechává naživu; na `Profile` ji drží jen `passkeyEnrollmentRequired`,
2. stará heslová session identity, která klíč už má — odhlásí,
3. bootstrap okno (identita klíč vyžaduje, ale žádný nemá) — pustí jen na `Profile`.

Bez první položky by session z jednorázového kódu spadla do druhé kontroly (je to session
bez passkey markeru) a uživatele by rovnou odhlásila — proto se z první větve vrací vždycky,
bez ohledu na `passkeyEnrollmentRequired`.

**Už přihlášená heslová session.** Session se při přihlášení klíčem (a po registraci klíče
v bootstrap okně) označí server-side markerem. Identita, která klíč vyžaduje a už ho má,
se v session bez markeru odhlásí s hláškou
`fcadmin.passkeys.errors.passwordSessionRevoked` — zapnutí flagu tedy zneplatní i běžící
heslové session. Stejně skončí i každá jiná cesta k přihlášení, která není klíč: obnova
hesla přes e-mail i jednorázový přihlašovací odkaz (`?token=`, tedy i „Přihlásit se jako"
u takové identity) končí odhlášením, jakmile identita klíč má. Je to záměr — jinak by se
klíč dal obejít.

**Poslední klíč nelze smazat.** Identita s `needs2fa` by se tím downgradovala na heslo,
takže smazání posledního klíče odmítne `PasskeyGridTrait::handleDeletePasskey()`
(`fcadmin.passkeys.errors.lastKeyRequired`) — tlačítko je navíc v gridu skryté.

**Při `passkeyEnabled: false` je flag zcela inertní** — nikoho neblokuje (jinak by jeden
config vyřadil všechny adminy) a checkbox se ve formuláři role ani nezobrazí (stejně jako
`needsSso` při vypnutém Keycloaku).

Sloupec `acl_role.needs2fa` (NOT NULL, default 0) vlastní jako celé schéma projekt, takže
po aktualizaci balíčku spusťte:

```bash
php bin/console migrations:diff
php bin/console migrations:migrate
```

### 19.9 Přihlášení jednorázovým kódem (fallback)

Samotné 19.8 má nepříjemný důsledek: uživatel s `needs2fa`, který si sedne k novému
zařízení bez klíče (nový notebook, rozbitý telefon, klíč nesynchronizovaný přes správce
hesel), se do aplikace nedostane vůbec a musí volat adminovi. Fallback to řeší tak, že ho
pustí dovnitř a zároveň ho donutí si tam klíč přidat.

**Kdy se druhý krok zobrazí.** Jen když je současně splněné všechno z toho:
`passkeyEnabled: true`, `passkeyEmailOtpEnabled: true` (default), identita má roli
s `needs2fa`, není to uživatel s povinným SSO loginem (`isPasskeyRequired()` u něj vrací
`false`) a **právě zadal správné heslo**. Místo hlášky `passwordDisabled` ho login formulář
přesměruje na `:Portal:Sign:twoFactor` (`/sign/two-factor`). Ten má dvě obrazovky:

**Výběr způsobu ověření**

1. tlačítko **Přihlásit se přihlašovacím klíčem** (stejná WebAuthn ceremony jako na login
   stránce) — jen pokud identita nějaký klíč má,
2. tlačítko **Přihlásit se jednorázovým heslem z e-mailu** — odešle kód a překlopí na druhou
   obrazovku.

**Zadání kódu**

Uživateli se ukáže, na jakou adresu kód odešel, pod tím odkaz na opětovné odeslání (aktivní
až po minutě, do té doby se místo něj zobrazuje zbývající čas), pole pro kód a přihlašovací
tlačítko. Odkazem dole se dá vrátit zpátky na výběr způsobu; už odeslaný kód zůstává platný.
Kód má 6 znaků, platí 10 minut a je jednorázový.

Stav „kód odeslán" drží timestamp v session, který zároveň hlídá prodlevu mezi odesláními.
Zaniká spolu s čekajícím stavem (10 minut) nebo návratem na výběr metody.

**Platí i pro identitu, která ještě žádný klíč nemá.** Bootstrap okno z 19.8 tím nezaniká,
ale dostane se do něj až přes heslo **i** kód z e-mailu. Je to silnější než chování bez
fallbacku, kde takovému uživateli stačilo samotné heslo.

**Zámek na Profilu (`passkeyEnrollmentRequired`, default `false`).** Session z jednorázového
kódu se označí markerem `otpSession`. Při `passkeyEnrollmentRequired: true` je uživatel
přihlášený, ale **zamčený na stránce Profil** — odjinud ho `enforcePasskeyLogin()` vrátí zpět
s hláškou a nad kartou klíčů se mu vysvětlí proč; zámek povolí až registrace klíče
(`handlePasskeyRegisterVerify()` marker zahodí a session označí jako passkey session).
Ve výchozím stavu (`false`) žádný zámek není a e-mailový kód je plnohodnotný druhý faktor.
Marker se nastavuje tak jako tak — bez něj by session z kódu spadla do kontroly „stará
heslová session" a uživatele s klíčem by rovnou odhlásila.

> **Poctivě: tohle 2FA oslabuje.** Kdo ovládne mailovou schránku uživatele **a zná jeho
> heslo**, dostane se dovnitř bez klíče — z „něco vím + něco mám" se stává „něco vím +
> jiné něco vím". S `passkeyEnrollmentRequired: false` (default) navíc nic uživatele netlačí
> k phishing-rezistentnímu faktoru: klíč zůstane nepovinný napořád a tenhle stav je trvalý,
> ne přechodný. Zapnutí zámku to jen zmírňuje (útočník po sobě zanechá zaregistrovaný klíč,
> který je vidět na Profilu, a oběť dostane e-mail s kódem, o který nežádala — proto v něm
> stojí výzva ke změně hesla). Pro prostředí, kde má 2FA držet i proti kompromitovanému
> mailboxu, fallback **vypněte** (`passkeyEmailOtpEnabled: false`) a řešte ztracené klíče
> procesně přes administrátora.

**Proč se kód neověřuje přes `Authenticator::authenticate()`.**
`OnetimeTokenAuthenticator::verifyCredentials()` bere druhý argument jako heslo *nebo* OTP
token — pokud heslo nesedí, zkusí ho ještě dohledat mezi jednorázovými tokeny. Kdyby druhý
krok volal `authenticate()`, stačilo by do pole pro kód napsat znovu heslo a druhý faktor
by se obešel. Kód se proto ověřuje napřímo přes `OnetimeTokenService::findToken()`
(`markAsUsed: false`) a navíc se kontroluje, že token patří právě té identitě, která na
druhý faktor čeká (`objectClass` + `objectId`). `usedAt` doplní až `onLoggedIn` hook
v `ADT\DoctrineAuthenticator\OTP\SecurityUser` — kód se tedy spotřebuje jen při skutečném
přihlášení.

**Proč se token ukládá s `identifier` (e-mailem).** `findToken()` s `identifier === null`
má v dotazu podmínku `ot.identifier IS NULL`. Token uložený s identifikátorem tudíž nejde
použít jako `?token=` v URL, což je cesta, kterou zpracovává
`AuthPresenterTrait::startup()`. Bez toho by byl každý odeslaný šestiznakový kód zároveň
brute-forcovatelným přihlašovacím odkazem.

**Další zábrany.**

- Čekající stav v session drží **jen ID identity** s expirací 10 minut a vzniká výhradně
  po úspěšném ověření hesla. Není v něm nic, co by samo o sobě k přihlášení stačilo.
- Přímý přístup na `/sign/two-factor` bez čekajícího stavu (i po jeho expiraci) končí
  redirectem na `:Portal:Sign:in`.
- Pět neúspěšně zadaných kódů čekající stav zruší a vrátí uživatele na přihlášení.
- Mezi dvěma odesláními kódu musí uběhnout minuta; dřívější pokus skončí hláškou
  `fcadmin.passkeys.errors.resendTooSoon`.
- Odesílání kódů kryje navíc limit tokenů na IP (`OnetimeTokenService`: 5 **nepoužitých**
  tokenů za 15 minut); jeho vyčerpání skončí hláškou
  `fcadmin.passkeys.errors.tooManyCodeRequests`, ne pětistovkou. Úspěšné přihlášení token
  označí za použitý, takže do limitu se počítají jen kódy, které nikdo nedotáhl — za NATem
  se sdílenou IP to ale stojí za ověření.
- Před ověřením kódu se znovu kontroluje `isPasskeyRequired()` a `isActive` — role se mezi
  zadáním hesla a kódu mohly změnit.
- Session vzniklá kódem **nedostane** passkey marker (`markPasskeySession()`), naopak se
  případný zděděný marker z dřívějšího přihlášení klíčem ve stejném prohlížeči zahodí.
- Marker `otpSession` platí jen pro tu jednu session: odhlášení session nemaže, takže každá
  přihlašovací cesta (heslo, klíč, odkaz `?token=`) na začátku volá
  `PasskeyService::clearTwoFactorSession()`. Bez toho by ho zdědil i další uživatel,
  který se ve stejném prohlížeči přihlásí po něm.

**Co musí dodat projekt.** Formulář druhého kroku (analogicky k `SignInForm` z 19.5),
jinak `Sign:twoFactor` skončí `RuntimeException` s odkazem sem:

```php
// app/UI/Portal/Components/Forms/TwoFactor/TwoFactorForm.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\TwoFactor;

use ADT\FancyAdmin\UI\Components\Forms\TwoFactor\TwoFactorFormTrait;
use App\UI\Portal\Components\Forms\Base\BaseForm;

class TwoFactorForm extends BaseForm implements \ADT\FancyAdmin\UI\Components\Forms\TwoFactor\TwoFactorForm
{
    use TwoFactorFormTrait;
}
```

```php
// app/UI/Portal/Components/Forms/TwoFactor/TwoFactorFormFactory.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\TwoFactor;

interface TwoFactorFormFactory extends \ADT\FancyAdmin\UI\Components\Forms\TwoFactor\TwoFactorFormFactory
{
    public function create(): TwoFactorForm;
}
```

Presenter `Profile` musí existovat v **obou** modulech (viz 19.8) — redirect na zámek je
modulově relativní. Žádná migrace potřeba není, tabulku `onetime_token` má projekt už kvůli
obnově hesla. Na straně JS taky nic: druhý krok vykresluje stejný blok `section-passkey`
s týmiž data atributy jako login stránka a komponenta `Forms/SignIn/index.js` má listener
delegovaný na `document`.

> **BC break — `Mailer`.** Interface `ADT\FancyAdmin\Model\Mailer\Mailer` má novou metodu
> `sendTwoFactorCodeMail(Identity $identity, int $tokenLifetimeMinutes): void`. Projekty
> postavené na `MailerTrait` (což je standard) nemusí dělat nic — implementaci i šablonu
> `twoFactorCode.latte` dodává trait. Projekt s vlastní implementací interface si metodu
> musí doplnit. Vlastní šablona mailu se jako u ostatních přebije souborem
> `twoFactorCode.latte` ve vlastním `templates/` adresáři.

> **BC break — `Mailer` a `checkLimit`.** Metody `sendAccountCreationEmail`,
> `sendPasswordRecoveryMail` a `sendTwoFactorCodeMail` mají v interface poslední parametr
> `bool $checkLimit = true` (false = bez limitu počtu jednorázových tokenů). Fancyadmin ho
> předává pojmenovaně (reset hesla z gridu, `IdentityProfileFormTrait`), takže vlastní
> implementace bez něj padala na `Unknown named parameter $checkLimit`. `MailerTrait` ho má,
> projekt s vlastní implementací si ho musí doplnit do signatury a předat do `saveToken()`.

---

## 20. API klíče (volitelné)

Správa API klíčů pro server-to-server přístup do aplikace. Featura je **opt-in** — pokud
projekt glue třídy nevytvoří, nic se nikde nezobrazuje a v databázi žádná tabulka nevzniká;
fancyadmin sám na `ApiKey` nikde nespoléhá.

Co uživatel dostane: stránku s gridem klíčů (název, otisk klíče, oprávnění, účet) a side panelem pro
vytvoření a editaci. Oprávnění (scopes) se zobrazí jen projektu, který si je nadefinuje (20.7). Klíč se generuje při vytvoření záznamu (32 alfanumerických znaků) a
zobrazí se **jednou** ve flash zprávě — v databázi je uložený jen jeho SHA-256 otisk
(sloupec `key`), takže z databáze klíč zpětně nezískáte. Editací názvu se klíč nemění,
kompromitovaný klíč se řeší smazáním a vytvořením nového.

### 20.1 Entita

```php
// app/Model/Entities/ApiKey.php
<?php

declare(strict_types=1);

namespace App\Model\Entities;

use ADT\FancyAdmin\Model\Entities\ApiKeyTrait;
use App\Model\Entities\Abstract\BaseEntity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ApiKey extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\ApiKey
{
    use ApiKeyTrait;
}
```

**ApiKeyTrait poskytuje:**

| Sloupec | Typ | Popis |
|---|---|---|
| `name` | VARCHAR(255) | Název klíče |
| `key` | VARCHAR(255), unique, nullable | SHA-256 otisk klíče |
| `account` | Account (FK, nullable) | Účet, kterému klíč patří (null = globální klíč) |
| `scopes` | JSON, nullable | Hodnoty oprávnění klíče (20.7), null = žádná |

Projekt si může přidat vlastní sloupce a traity (`IsActive`, `CreatedAt`, `CreatedBy`, …)
— trait mapuje jen tato pole. Díky poli `account` platí obvyklá pravidla fancyadminu:
`AccountFieldListener` doplní při persistu vybraný účet a `applySecurityFilter` /
`applyAccountFilter` omezí grid na účty přihlášené identity.

### 20.2 Query + factory

```php
// app/Model/Queries/ApiKeyQuery.php
<?php

declare(strict_types=1);

namespace App\Model\Queries;

use ADT\FancyAdmin\Model\Queries\ApiKeyQueryTrait;
use App\Model\Entities\ApiKey;
use App\Model\Queries\Filters\DefaultFilters;

/**
 * @extends Abstract\BaseQuery<ApiKey>
 */
class ApiKeyQuery extends Abstract\BaseQuery implements \ADT\FancyAdmin\Model\Queries\ApiKeyQuery
{
    use DefaultFilters;
    use ApiKeyQueryTrait;

    protected function getPrimaryEntityAlias(): ?string
    {
        return 'e';
    }
}
```

```php
// app/Model/Queries/Factories/ApiKeyQueryFactory.php
<?php

namespace App\Model\Queries\Factories;

use App\Model\Queries\ApiKeyQuery;

interface ApiKeyQueryFactory extends \ADT\FancyAdmin\Model\Queries\Factories\ApiKeyQueryFactory
{
    public function create(): ApiKeyQuery;
}
```

### 20.3 Form + grid

```php
// app/UI/Portal/Components/Forms/ApiKey/ApiKeyForm.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\ApiKey;

use ADT\FancyAdmin\UI\Components\Forms\ApiKey\ApiKeyFormTrait;
use App\UI\Portal\Components\Forms\Base\BaseForm;

class ApiKeyForm extends BaseForm implements \ADT\FancyAdmin\UI\Components\Forms\ApiKey\ApiKeyForm
{
    use ApiKeyFormTrait;
}
```

```php
// app/UI/Portal/Components/Forms/ApiKey/ApiKeyFormFactory.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Forms\ApiKey;

interface ApiKeyFormFactory extends \ADT\FancyAdmin\UI\Components\Forms\ApiKey\ApiKeyFormFactory
{
    public function create(): ApiKeyForm;
}
```

```php
// app/UI/Portal/Components/Grids/ApiKey/ApiKeyGrid.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Grids\ApiKey;

use ADT\FancyAdmin\UI\Components\Grids\ApiKey\ApiKeyGridTrait;
use App\UI\Portal\Components\Grids\Base\BaseGrid;

class ApiKeyGrid extends BaseGrid implements \ADT\FancyAdmin\UI\Components\Grids\ApiKey\ApiKeyGrid
{
    use ApiKeyGridTrait;
}
```

```php
// app/UI/Portal/Components/Grids/ApiKey/ApiKeyGridFactory.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Components\Grids\ApiKey;

interface ApiKeyGridFactory extends \ADT\FancyAdmin\UI\Components\Grids\ApiKey\ApiKeyGridFactory
{
    public function create(): ApiKeyGrid;
}
```

Sloupec s účtem se v gridu zobrazuje jen identitám s právem na `fullData` resource,
ostatní vidí jen klíče svého účtu.

Když má projekt na entitě vlastní sloupce, přepíše `initForm()` a zavolá
`addApiKeyFields()` (pole klíče bez submitu), aby submit zůstal poslední:

```php
public function initForm(Form $form): void
{
    $this->addApiKeyFields($form);

    $form->addCheckbox('isAdmin', 'app.forms.apiKey.labels.isAdmin');

    $form->addSubmit('submit', 'app.forms.apiKey.labels.submit');
}
```

Grid se rozšiřuje obvyklým aliasem traitu (`ApiKeyGridTrait::initGrid as traitInitGrid`).

### 20.4 Presenter

```php
// app/UI/Portal/Backoffice/Presenters/ApiKeys/ApiKeysPresenter.php
<?php

declare(strict_types=1);

namespace App\UI\Portal\Backoffice\Presenters\ApiKeys;

use ADT\FancyAdmin\UI\Presenters\ApiKeys\ApiKeysPresenterTrait;
use App\UI\Portal\Presenters\AuthPresenter;

class ApiKeysPresenter extends AuthPresenter
{
    use ApiKeysPresenterTrait;
}
```

Stejný presenter lze vytvořit i v zákaznické části (`Customer`), pak si každý účet spravuje
vlastní klíče. Nezapomeňte na ACL resource (`portalBackoffice.apiKeys`, resp.
`portalCustomer.apiKeys`) a položku v `NavbarMenuFactory`.

### 20.5 Migrace

Knihovna žádnou migraci nedodává — schéma vlastní projekt:

```bash
php bin/console migrations:diff
php bin/console migrations:migrate
```

Vytvoří tabulku `api_key`.

> **Upgrade na verzi se scopes:** `ApiKeyTrait` má nový sloupec `scopes` (JSON, nullable), projekt
> s API klíči si vygeneruje migraci, i když oprávnění nepoužívá. Rozhraní `ApiKey` má nové metody
> `getScopes()`, `setScopes()` a `hasScope()`; entita s `ApiKeyTrait` je má, vlastní implementace
> bez traitu je musí doplnit.

### 20.6 Ověření klíče

Klíč přijatý v požadavku se ověřuje přes query object, hashování řeší `ApiKeyQueryTrait`:

```php
$apiKey = $this->apiKeyQueryFactory->create()
    ->disableSecurityFilter()
    ->disableAccountFilter()
    ->byRawKey($rawKeyZHlavicky)
    ->fetchOneOrNull();
```

Hash se dá spočítat i přímo — `ADT\FancyAdmin\Model\Security\ApiKeyHasher::hash($rawKey)`,
generování nového klíče `ApiKeyHasher::generateRawKey()`.

Pokud projekt migruje ze starších klíčů uložených jiným způsobem (např. `password_hash`
ve vlastním sloupci `hash`), může si sloupec `hash` v entitě nechat a při prvním úspěšném
ověření dopsat do `key` hodnotu `ApiKeyHasher::hash($rawKey)` — od té chvíle stačí
`byRawKey()` a starý sloupec lze časem zrušit.

### 20.7 Oprávnění (scopes)

Projekt nadefinuje oprávnění klíčů jako enum s řetězcovými hodnotami, který implementuje
`ADT\FancyAdmin\Model\Security\ApiKeyScope`, a zaregistruje ho v neonu. Formulář klíče pak
nabídne zaškrtávátka oprávnění a grid sloupec *Oprávnění*. Bez enumu se nic z toho nezobrazí.

```php
// app/Model/Enums/ApiKeyScopeEnum.php
<?php

declare(strict_types=1);

namespace App\Model\Enums;

use ADT\FancyAdmin\Model\Security\ApiKeyScope;

enum ApiKeyScopeEnum: string implements ApiKeyScope
{
    case OrdersRead = 'orders.read';
    case CatalogWrite = 'catalog.write';

    public function getLabel(): string
    {
        return 'app.apiKeys.scopes.' . $this->value;
    }
}
```

```neon
fancyadmin:
    apiKeys:
        scopeEnum: App\Model\Enums\ApiKeyScopeEnum
```

- Hodnota (`orders.read`) se ukládá do sloupce `scopes`, po nasazení ji neměňte - klíče by o oprávnění
  přišly. Pořadí v enumu je pořadí ve formuláři i v gridu.
- Odebraný případ enumu klíč otevřít nezablokuje: formulář uloženou hodnotu, kterou enum nezná, nezobrazí
  a při uložení ji zahodí, grid ji vynechá.
- Enum, který neexistuje, neimplementuje `ApiKeyScope` nebo nemá řetězcové hodnoty, shodí sestavení
  kontejneru.
- Změna oprávnění jde do historie změn i do auditní stopy včetně hodnot (`#[AuditedValue]`).

Kontrolu na akcích API dělá trait z 20.8. Kde je potřeba jinde, stačí `hasScope()`:

```php
if (!$apiKey->hasScope(ApiKeyScopeEnum::CatalogWrite)) {
    $this->error('Klíč nemá oprávnění catalog.write.', IResponse::S403_Forbidden);
}
```

Seznam oprávnění se dá číst i jinde (třeba do dokumentace API) přes službu
`ADT\FancyAdmin\Model\Security\ApiKeyScopes` (`getCases()`, `getItems()`, `getLabels()`).

### 20.8 Presenter API s ověřením klíče

Trait `ADT\FancyAdmin\UI\Presenters\Api\ApiKeyAuthentication` pustí do presenteru jen platný API klíč
a vynutí oprávnění z atributu `#[RequiresApiScope]`. Potřebuje cestu API v konfiguraci:

```neon
fancyadmin:
    apiKeys:
        pathPrefix: /api/      # cesta od kořene webu, klíč se pro ni ověří už před routingem
        header: X-Api-Key      # výchozí
```

```php
use ADT\FancyAdmin\Model\Security\RequiresApiScope;
use ADT\FancyAdmin\UI\Presenters\Api\ApiKeyAuthentication;
use App\Model\Enums\ApiKeyScopeEnum;
use Nette\Application\UI\Presenter;

class ProductsPresenter extends Presenter
{
    use ApiKeyAuthentication;

    public function actionDefault(): void
    {
        // stačí platný klíč, bez dalšího oprávnění
    }

    #[RequiresApiScope(ApiKeyScopeEnum::CatalogWrite)]
    public function actionCreate(): void
    {
        $apiKey = $this->getApiKey();
    }
}
```

- Bez klíče nebo s neznámým klíčem je **401** s hlavičkou `WWW-Authenticate`, klíč bez oprávnění
  dostane **403**, obojí jako JSON `{"error": "..."}` dřív, než se zavolá `startup()`, resp. akce.
- Atribut jde dát na třídu, na `action*`, `render*` i `handle*`. Uvedená oprávnění musí mít klíč
  všechna, i když je atributů víc. Atribut na třídě platí i pro potomky (společný `BaseApiPresenter`).
  Atribut na metodě ale **zmizí, když ji potomek přepíše** - přepsaná metoda ho musí uvést znovu.
- `getApiKey()` vrací vždy ověřený klíč, před `checkRequirements()` vyhodí `LogicException`.
- Presenter s traitem mimo `pathPrefix` (nebo bez něj) skončí `LogicException` - jinak by routing
  převáděl entity z URL bez účtu klíče.
- Klíč hledá služba `ADT\FancyAdmin\Model\Security\ApiKeyAuthenticator` (`byRawKey()` s vypnutým
  security i account filtrem). Další podmínky (aktivní klíč, razítko posledního použití) = její potomek
  s přepsanou `findApiKey()`, zaregistrovaný v `services` pod jménem `fancyadmin.apiKeyAuthenticator`.
- Jiný tvar chyby = přepsat `denyApiRequest()` v presenteru.

**Data jen účtu klíče.** `ApiKeyAuthenticator` ověří klíč v `Application::$onStartup`, tedy ještě před
routingem, a předá ho do `SecurityUser` (`setApiKey()`). Výchozí filtr účtu query objektů
(`BaseQueryTrait::init()`) pak omezí **všechny dotazy požadavku** na účet klíče - i ty, které presenter
nevytváří sám (převod ID z URL v routingu, služby, validátory). Filtruje stejné `applyAccountFilter()`
jako v administraci, v single-tenant režimu nic. **Globální klíč** (`account` = null) vidí data **všech
účtů** - zakládejte ho jen pro integrace, které je opravdu potřebují. Bez platného klíče skončí routa
s entitou v URL už v routingu jako 404, ne 401 - presenter se k odpovědi nedostane.

Filtr účtu stojí na query objektech, takže ho **neobejdou jen dotazy přes ně**. Mimo něj zůstává (stejně
jako v administraci): `EntityManager::find()` a repozitáře, vlastní DQL a SQL, načtení přes vazbu entity
(`$order->getCustomer()`) a query s explicitním `disableAccountFilter()`. V API tak data načítejte
query objekty a vazbu na jinou entitu ověřte, pokud může vést do cizího účtu.

Security filtr ale píše projekt a ten obvykle bez přihlášeného uživatele nevrátí nic. S API klíčem ho
musí pustit, omezení dat pak nese filtr účtu:

```php
public function applySecurityFilter(): void
{
    $this->addFilter(function (QueryBuilder $qb) {
        if ($this->getSecurityUser()->getApiKey()) {
            return;
        }

        if (!$this->getSecurityUser()->isLoggedIn()) {
            $qb->andWhere('e.id IS NULL');
            return;
        }

        // ... omezení podle přihlášeného uživatele
    }, BaseQuery::SECURITY_FILTER);
}
```

Jednotlivý dotaz jde omezit i explicitně, bez úpravy security filtru:
`$this->restrictToApiKeyAccount($query)` vypne security filtr a nastaví účet klíče
(`BaseQuery::forAccount()`).

**Presenter s `AuthPresenterTrait`.** API presenter z něj nedědí: trait vyžaduje přihlášení
a nepřihlášeného přesměruje na přihlašovací stránku. Když jsou oba traity v jedné třídě, oba definují
`checkRequirements()` a PHP skončí konfliktem - vybere se verze API klíčů:

```php
use AuthPresenterTrait, ApiKeyAuthentication {
    ApiKeyAuthentication::checkRequirements insteadof AuthPresenterTrait;
}
```

> **Upgrade:** rozhraní `BaseQuery` má novou metodu `forAccount()` a `SecurityUser` nové metody
> `setApiKey()` a `getApiKey()`. Třídy s `BaseQueryTrait`, resp. `SecurityUserTrait` je mají, vlastní
> implementace bez traitu je musí doplnit.

---

## 21. Auditní stopa změn entit (volitelné)

`audit_log` je jeden append-only stream bezpečnostních událostí (přihlášení, zamítnutý
přístup, zásahy správce do cizí identity, export, výdej souboru). Změny entit do něj neputují samy — `change_log`
z `adt/doctrine-loggable` je provozní historie a je hustá, auditní stopa se naproti tomu
dlouhodobě archivuje a čte ji auditor.

Navěšení stačí jedno (pořadí rozšíření zná projekt, proto se to nedělá automaticky):

```neon
doctrineLoggable:
	onLogEntry:
		- [@fancyAdmin.changeLogAuditSubscriber, logEntry]
```

Tím se rovnou auditují **entity fancyadminu** — poznají se podle rozhraní, které
implementují, takže projekt k tomu nemusí sahat do entit:

| Rozhraní | `action` |
|---|---|
| `Identity`, `Passkey`, `ApiKey`, `Sso` | `identity_change` |
| `Acl`, `AclRole`, `AclResource` | `acl_change` |
| `Account`, `Profile` | `account_change` |
| `Configuration` | `configuration_change` |

Osa je doména, ne entita: detekční pravidla se pak klíčují na jednu hodnotu místo výčtu
tříd a přibytí další entity do domény nic nerozbije.

### Založení a smazání

Do auditu jde, co zapíše `change_log` — úpravy a smazání vždy, **založení jen u entit
s `#[LoggableEntity(logCreate: true)]`**. Rozhraní fancyadminu z tabulky výš (kromě
`AclResource`) ho nesou sama a doctrine-loggable ho čte i z rozhraní, takže založení
identity, role nebo API klíče se do auditu dostane bez zásahu do entit projektu.
Obyčejné `#[LoggableEntity]` na třídě entity to nevypne — atributy se sčítají.

U vlastních entit s `#[Audited]` dá projekt `logCreate: true` sám, pokud chce v auditu
i jejich založení.

Záznam pak nese `change` = `create`/`edit`/`delete` a u založení v `values` počáteční
hodnoty jako změnu z `null`.

### Entity projektu

Ty fancyadmin nezná, takže se vybírají **jmenovitě**, atributem (ten zároveň přebíjí
výchozí akci, kdyby projektu doménové dělení nesedělo):

```php
use ADT\FancyAdmin\Model\Attributes\Audited;
use ADT\FancyAdmin\Model\Attributes\AuditedValue;
use ADT\DoctrineLoggable\Attributes as ADA;

#[ORM\Entity]
#[ADA\LoggableEntity]
#[Audited(action: 'identity_change')]
class Identity
{
	#[ORM\Column]
	#[ADA\LoggableProperty]
	#[AuditedValue]
	protected ?string $email = null;

	// bez #[AuditedValue]: v auditu zůstane jen název změněné vlastnosti
	#[ORM\Column]
	#[ADA\LoggableProperty]
	protected ?string $phoneNumber = null;
}
```

**`action`** se prvním nasazením zafixuje — `audit_log` je append-only a zpětně ji
přejmenovat nejde, aniž by starým záznamům přestal rozumět dotaz nad novými.

**`#[AuditedValue]`** rozhoduje, u kterých vlastností se přenese i stará a nová hodnota.
Auditní stopa žije déle než provozní data, takže co do ní jednou spadne, zůstane tam
i po smazání účtu — hodnoty se proto vybírají jmenovitě (role, stav účtu, příznak
zaplacení). Celý payload stejně prochází `SensitiveDataSanitizer`, tedy stejnou
sanitizací jako ostatní logy.

### Co fancyadmin označuje sám

Traity fancyadminu nesou `#[AuditedValue]` na vlastnostech, které vypovídají o identitě
a oprávněních — `IdentityTrait` (email, username, roles, sso, ssoSub, anonymizedAt,
anonymizedBy, isActive), `AclRoleTrait` (name, acls, isAdmin, needsSso, needs2fa,
sessionExpirationMinutes, sessionMaxDurationMinutes), `AclTrait`, `SsoTrait`, `ProfileTrait`, `PasskeyTrait`.
Jméno, příjmení, telefon a detaily heslové politiky zůstávají jen v change_logu.
`ConfigurationTrait` hodnotu do auditu nepouští vůbec — do sloupce se vejde cokoliv
včetně tajemství a která konfigurace se změnila, řekne identifikace záznamu.

Hash hesla je zvláštní případ: `IdentityTrait` ho loguje jako
`#[LoggableProperty(withValue: false)]`, tedy **bez hodnoty**. S hodnotou by change_log držel
historii hashů včetně dávno neplatných hesel a při úniku dumpu by to byl materiál na offline
lámání; bez atributu by se naopak změna hesla nezalogovala vůbec.

Záznam nese `payload.changeLogId` a stejnou hodnotu v `correlation_id`, takže z auditu
vede cesta na detail v `change_logu`. Jedna entita má v rámci requestu jeden řádek
`change_logu`, který každý další flush doplní — takový záznam se do auditu zapíše znovu,
celý, s `payload.supersedesPrevious`.

---

### Zamítnutý přístup

```neon
fancyadmin:
	auditAccessDenied: true
```

Zapíše do `audit_log` akci `access` s výsledkem `failure` a v `payload` adresu a důvod:

- 403 z ACL presenterů i neplatný CSRF token signálu (`Application::$onError`, navěsí extension),
- neplatný CSRF token formuláře (`BaseFormTrait`, v `payload.form` cesta formuláře).

404 ani interní chyby se nezapisují, boti a staré odkazy by audit zaplavili. Zamítnutí, které se
navenek maskuje jako 404 (cizí objekt, API), ohlásí projekt sám:

```php
$this->accessDeniedSubscriber->denied('cizi objekt', ['objectClass' => Device::class, 'objectId' => (string) $id]);
```

Zapisuje se vlastním spojením, takže záznam přežije rollback transakce, ve které k zamítnutí došlo.

---

### Zásahy správce do cizí identity

```neon
fancyadmin:
	auditAdminActions: true
```

Přihlášení za jinou identitu ani odeslání odkazu na heslo na identitě nic nezmění, change_log je
tedy nezachytí. S tímhle přepínačem jdou do `audit_log` samy; aktérem je správce, cílová identita
je v `payload` (`targetId`, `targetLabel`, `targetEmail`):

| `action` | Kdy | `payload` navíc |
|---|---|---|
| `impersonation` | „Přihlásit se jako" (`SignInAsIdentity`) vydal přihlašovací odkaz | `linkExpiresAt` (UTC) |
| `email_change` | superadmin změnil e-mail identity ve formuláři identity | `previousEmail` (nový je v `targetEmail`) |
| `password_reset` | správce poslal odkaz na nastavení hesla - akce „Nové heslo" v gridu (`source: reset_action`) nebo uložení identity bez hesla (`source: identity_form`) | `method` (`email_link`, `sso` = reset e-mailem z Keycloaku), `source`, u `failure` `reason` |

Správce se při „Přihlásit se jako" neodhlašuje, odkaz otevře v anonymním okně a cílová identita
se tam přihlásí běžně - v auditu je pak jako `login` (`$onAuthEvent`) do 15 minut po
záznamu `impersonation`. Návrat k původní identitě proto žádný není. Odkaz ani token se do
auditu nezapisují. Heslo, které si pak uživatel odkazem nastaví, je změna identity
(`identity_change`), stejně jako změna hesla v profilu - tu dělá uživatel sám, takže
`password_reset` nevzniká.

Zapisuje se vlastním spojením - odkaz už odešel, záznam musí přežít případný rollback.

---

### Události AI asistenta

Mimo změny entit zapisuje fancyadmin do `audit_log` i kontrolu osobních údajů ve zprávě pro
AI (jen při zapnuté pseudonymizaci, viz 30.9):

| `action` | `outcome` | `payload` |
|---|---|---|
| `ai_pii_check` | `success` - zpráva odešla | `conversation_id`, `qwen` (text kontroloval LLM detektor, ne jen regulární výrazy), `findings` (počty nahrazených údajů podle druhu kotvy) |
| `ai_pii_check` | `failure` - povinná kontrola neproběhla, zpráva neodešla | `conversation_id`, `reason: pii_check_unavailable` |

Hodnoty osobních údajů se do auditu nikdy nezapisují.

## 22. Retence logů (volitelné)

Logovací tabulky rostou donekonečna, dokud je někdo nemaže. Jak dlouho se co drží, je
slib vůči zákazníkovi i regulátorovi, takže to patří na jedno místo — do konfigurace:

```neon
fancyAdmin:
	purge:
		- {entity: App\Model\Entities\RequestLogBody, retention: '1 month'}
		- {entity: App\Model\Entities\RequestLog, retention: '6 months'}
		- {entity: App\Model\Entities\ApiLog, retention: '6 months'}
```

Maže `fancyadmin:purge-logs`, typicky z nočního cronu. Bere `--dry-run` (jen spočítá,
co by smazal) a `--batch-size`.

Každá entita musí mít `createdAt` — maže se podle času vzniku řádku, ne podle obchodních
časů jako „kdy nastala chyba na zařízení". Ty se totiž mohou od vzniku záznamu lišit
a řádek by zmizel dřív, než mu doběhne jeho doba. **Na `created_at` patří index**, jinak
každé mazání projede celou tabulku.

Maže se přes DBAL po dávkách s pauzou; jedno velké `DELETE` nad milionovou tabulkou drží
zámky a utíká s ním replika. Rozbitá položka (překlep v názvu entity) shodí jen svůj řádek
výpisu a příkaz skončí chybou — ostatní tabulky se domažou, aby databáze nerostla všude.

**Pořadí v seznamu rozhoduje**, mazání jde odshora dolů. Záleží na něm tam, kde jsou
tabulky svázané cizím klíčem: `request_log_body` visí na `request_log` s `ON DELETE
CASCADE` a má kratší retenci, takže musí jít první — jinak by ho nejdřív odmazala kaskáda
podle retence rodiče.

`audit_log` sem **nepatří**. Auditní stopu odváží a maže mover (`adt/log-mover`), až když ji má bezpečně
v dlouhodobém úložišti; smazat ji podle času by znamenalo ztratit záznamy, které nikde
jinde ještě nejsou.

---

## 23. Odvoz logů do odděleného úložiště (volitelné)

Odvoz logů do odděleného úložiště (dřív `fancyAdmin: logMover`, `fancyadmin:move-logs`
a `fancyadmin:print-log-schema`) je samostatný balíček
[adt/log-mover](https://github.com/AppsDevTeam/log-mover) — návod, konfigurace i to, proč
je to celé takhle, jsou v jeho README.

Přechod z fancyadminu 1.x:

```neon
extensions:
	logMover: ADT\LogMover\DI\LogMoverExtension

# dřív fancyAdmin: logMover:
logMover:
	target: @nettrine.dbal.connections.logdb.connection
	tables:
		- {entity: App\Model\Entities\AuditLog, hot: '3 months', retention: '13 months', readable: false}
```

| fancyadmin 1.x | adt/log-mover |
|---|---|
| `fancyAdmin: logMover: connection` | `logMover: target` |
| `ADT\FancyAdmin\Model\Log\LogMover` | `ADT\LogMover\LogMover` |
| `fancyadmin:move-logs` | `log-mover:move` |
| `fancyadmin:print-log-schema` | `log-mover:print-schema` |

Stejně tak request logger (`ADT\FancyAdmin\Model\RequestLogger` a entity
`RequestLog`/`RequestLogBody` s traity) je v
[adt/request-logger](https://github.com/AppsDevTeam/request-logger) — stačí vyměnit
namespace `ADT\FancyAdmin\Model` za `ADT\RequestLogger` a doplnit `SecurityUser`
projektu o `implements \ADT\RequestLogger\SecurityUser`.

### Časová zóna

**Logy se ukládají v UTC**, cílový sloupec je `TIMESTAMPTZ` a `adt/log-mover` posílá hodnotu
s výslovným `+00:00`. Záznam zapsaný v zóně projektu by v cíli skončil posunutý o její
offset - a poznalo by se to až tím, že řádky z různých tabulek jdou v přehledu proti sobě.

`ApiLogger`, `AuditLogger`, `RequestLogger` z `adt/request-logger` i auth log v
`adt/doctrine-authenticator` UTC píšou samy. Logovací entity projektu na to mají traity - **ne** obvyklý `CreatedAt`
s Gedmo Timestampable, ten bere čas v zóně aplikace:

```php
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]   // bez toho se razítko nezavolá
class DeviceLog extends BaseEntity
{
	use \ADT\FancyAdmin\Model\Entities\Traits\CreatedAtUtc;
	use \ADT\FancyAdmin\Model\Entities\Traits\UpdatedAtUtc;
}
```

**Administrace to i tak ukazuje v čase projektu** - převádí se to při čtení, na spojení
(middleware je v `adt/doctrine-components`, dřív `ADT\FancyAdmin\Model\Doctrine\SessionTimeZoneMiddleware`):

```neon
nettrine.dbal:
	connections:
		logdb:
			middlewares:
				timeZone: ADT\DoctrineComponents\Middleware\SessionTimeZoneMiddleware(%timeZone%)
```

Záměrně na spojení, ne v gridech: část jich chodí odsud (Change log, Přihlašování) a o zóně
projektu nic neví. Převod navíc dělá databáze, takže přechod mezi letním a zimním časem sedí
ke každému záznamu zvlášť. Uložené hodnoty to nemění, jen to, v čem se čtou.

---

## 24. Přihlašování v administraci (volitelné)

Sekce **Přihlašování** ukazuje v Backoffice, kdo se kdy odkud přihlásil — pro podporu
a diagnostiku. Zdrojem je tabulka `auth_log` z `adt/doctrine-authenticator`.

**Není to auditní stopa.** Ta má být mimo aplikaci právě proto, aby ji nepřepsal nikdo, kdo
se do administrace dostane; tady jde o provozní pohled a co je vidět odsud, není důkaz. Mít
obojí je záměr — dvě kopie téže události s jinou retencí a jiným okruhem čtenářů. Jen ať to
odpovídá tomu, co o přístupu k logům tvrdí politika projektu.

Zapíná se v knihovně:

```neon
security.authenticator:
	setup:
		- setAuthLog(true)
```

Projekt si dodá query (entitu `AuthLog` mapuje knihovna sama) a presenter:

```php
class AuthLogQuery extends BaseQuery implements \ADT\FancyAdmin\Model\Queries\AuthLogQuery
{
	use AuthLogQueryTrait;

	// auth_log je globální systémová tabulka bez vazby na account,
	// sekce je proto jen v Backoffice přes vlastní ACL resource
	protected function applySecurityFilter(): void {}
	protected function applyAccountFilter(QueryBuilder $qb, Account $account): void {}
}

class AuthLogsPresenter extends BasePresenter
{
	use AuthLogsPresenterTrait;
}
```

Plus `AuthLogQueryFactory`, `AuthLogGrid` + `AuthLogGridFactory` (stejným vzorem jako
ostatní gridy) a položka v menu přes `addAuthLogsItem()`.

Retenci si řídí projekt — tabulka patří do `purge` (viz sekce 22), ne do moveru: odvézt ji
do odděleného úložiště by znamenalo, že v administraci nebude vidět, což je přesně to, kvůli
čemu je tady.

### Razítko posledního přihlášení

`Identity::$lastLoginAt` drží čas posledního úspěšného přihlášení. Typicky ho chce
bezpečnostní politika zákazníka, která ukládá blokovat účty nepoužité N dní — z logů se to
sice dá vyčíst taky, ale jen do jejich retence a ne jedním dotazem nad účty.

Nic se nezapíná — rozšíření si subscriber zaregistruje a navěsí na autentikátor samo.
Projekt si jen **vygeneruje migraci**, která sloupec přidá; dokud ji nespustí, rozbité to
má stejně, protože `last_login_at` je součást `IdentityTrait` a Doctrine ho vybírá v každém
dotazu na identitu.

Razítkuje se z autentizační události, ne z přihlašovacích míst: cest dovnitř má projekt víc
(administrace, mobilní aplikace, odkaz s jednorázovým tokenem, SSO) a každá by na to musela
myslet zvlášť. Posouvá ho jen **úspěšné** přihlášení — neúspěšný pokus by jinak dělal
z opuštěného účtu používaný. Zapisuje se přes DBAL, aby razítko neprotáhlo `flush()` cizí
rozdělané změny visící v entity manageru.

Auditní stopu přihlašování **nenahrazuje**: ta drží každou událost zvlášť v `audit_log`,
tohle je poslední hodnota určená k filtrování nad seznamem účtů.

Projekt si k tomu vygeneruje migraci. Existující účty zůstanou s `NULL` — doplňovat razítko
zpětně z logů nemá smysl, jejich retence je kratší než život účtu a u starších účtů by z toho
vyšlo prázdné razítko vypadající jako „nikdy se nepřihlásil".

---

## Shrnutí

| Krok | Co | Proč |
|---|---|---|
| BaseEntity | Abstraktní třída s Identifier trait | Sdílený základ pro všechny entity |
| 9 entit | Identity, Account, Profile, AclRole, AclResource, Acl, Configuration, File, GridFilter | Fancyadmin vyžaduje všechny pro funkční ACL, auth, grid filtry, konfiguraci |
| AclResourceNameEnum | Enum implementující Nette\Security\Resource | Definice ACL resources pro fancyadmin config |
| BaseQuery + 6 Query tříd | QueryObject pattern s fancyadmin traits | Fancyadmin interně používá query factories pro přístup k datům |
| 6 QueryFactory interfaces | Rozšiřují fancyadmin factory interfaces | DI autowiring pro query třídy |
| Authenticator | Rozšiřuje OnetimeTokenAuthenticator | Autentizace přes Doctrine (email + heslo, OTP) |
| SecurityUser | Rozšiřuje ADT\DoctrineAuthenticator\SecurityUser | Session management, isAllowed(), isAdmin() |
| Permission | Rozšiřuje fancyadmin Permission | ACL authorizátor |
| EntityManager | Rozšiřuje ADT\DoctrineComponents\EntityManager | Rozšířený EntityManager s helper metodami |
| 3 Listeners | CreatedBy, AccountField, SelectAccount | Automatické nastavování created_by, account polí při persistu |
| Translator | Rozšiřuje Contributte\Translation\Translator | Překlady |
| RouterFactory | Integruje FancyAdminRouter | Sign routes, portal routes |
| Portal presentery | BasePresenter + AuthPresenter s fancyadmin traits | Admin layout, auth check, side panel |
| Passkey glue třídy | Entita Passkey, PasskeyQuery + factory, PasskeyForm + factory, PasskeyGrid + factory | Přihlašování přes passkeys (WebAuthn) — viz sekce 19 |
| ApiKey glue třídy | Entita ApiKey, ApiKeyQuery + factory, ApiKeyForm + factory, ApiKeyGrid + factory, ApiKeysPresenter | Správa API klíčů pro server-to-server přístup — viz sekce 20 |

---

## 24. Log volání cizích rozhraní (volitelné)

Opak `request_log`: ten drží, co přišlo zvenčí, `api_log` to, co aplikace sama poslala ven —
odeslaný požadavek, přijatou odpověď, stavový kód, dobu zpracování a případnou chybu spojení.

```php
#[ORM\Entity]
#[ORM\Index(fields: ['type'])] // indexy createdAt a accountId nese trait
class ApiLog extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\ApiLog
{
	use \ADT\FancyAdmin\Model\Entities\ApiLogTrait;

	// `type` je na projektu: každá aplikace volá jiná rozhraní a chce je mít otypovaná
	#[ORM\Column(enumType: ApiLogTypeEnum::class)]
	protected ApiLogTypeEnum $type;

	// vlastní sloupce projektu, např. vazba na doklad, kvůli kterému se volalo
	#[ORM\Column(nullable: true)]
	protected ?int $documentId = null;
}
```

```neon
services:
	- ADT\FancyAdmin\Model\ApiLogger(@nettrine.dbal.connections.default.connection::getParams())
```

```php
$this->apiLogger->log(
	type: ApiLogTypeEnum::SUBMISSION->value,
	environment: 'playground',
	endpointUrl: $url,
	request: $xml,
	response: $response?->body,
	httpStatusCode: $response?->statusCode,
	durationMs: $durationMs,
	accountId: $account?->getId(),
	errorMessage: $error,
	extraValues: ['document_id' => $document?->getId()],   // systémové sloupce nepřepíšou
);
```

**Vlastní spojení, ne to od EntityManageru.** Volání ven typicky probíhá uvnitř otevřené ORM
transakce a ta se může rozpadnout právě kvůli tomu, co protistrana odpověděla — na sdíleném
spojení by se rollbackem ztratil přesně ten záznam, kvůli kterému se loguje. Zápis přes DBAL
(ne přes entitu) navíc nesahá na rozpracovaný flush. Selhání zápisu se polyká: log nesmí
shodit operaci, o které vypovídá.

Obsah prochází `SensitiveDataSanitizer` — do cizího rozhraní i zpátky můžou téct údaje, které
se do logu uložit nesmí.

---

## 25. Další tlačítka na přihlašovací stránce (volitelné)

Tlačítko pro přihlášení jinou cestou (např. externí SSO) se nepřidává vlastní šablonou
přihlašovací stránky, ale přepsáním `getSignInButtons()` v projektovém `SignInForm`.
Tlačítka se vykreslí pod formulář (za přihlášení klíčem) se stejnými mezerami:

```php
class SignInForm extends BaseForm implements \ADT\FancyAdmin\UI\Components\Forms\SignIn\SignInForm
{
	use SignInFormTrait;

	#[Autowire]
	protected Config $config;

	protected function getSignInButtons(): array
	{
		if (!$this->config->getTmobileSsoEnabled()) {
			return [];
		}

		return [new SignInButton('app.tmobileSso.loginButton', ':Portal:TmobileSsoAuth:in')];
	}
}
```

`SignInButton` bere překladový klíč popisku, cíl odkazu (pro `plink`), volitelně parametry
odkazu a třídy ikonky. Podmínku, kdy se tlačítko ukáže, drží projekt v kódu - typicky jen
když existuje routa, na kterou odkaz vede.

Vzhled přihlašovací stránky jde doladit CSS proměnnými bez přepisování stylů:

| Proměnná | Výchozí | Význam |
|---|---|---|
| `--loginLogoWidth` | `226px` | šířka loga nad formulářem (na mobilu max. 156px) |
| `--loginLostPasswordAlign` | `end` | zarovnání odkazu na zapomenuté heslo pod heslem |

## 26. Spodní lišta ve vyjíždějícím panelu

Formulář v side panelu má tlačítko na konci, takže u delších formulářů odjelo pod přehyb
a uživatel k němu musel odrolovat. `sidePanel.js` proto z konce formuláře složí lištu
`.side-panel-actions` a CSS ji přilepí na spodní hranu panelu (`position: sticky`). Děje
se to automaticky, šablona ani formulář nic přidávat nemusí. Panel bez formuláře (vlastní
obsah přes blok `body`) zůstává beze změny - pravidla visí na `:has(.side-panel-actions)`.

Lišta sedí u spodní hrany i u krátkého formuláře: panel se přepne na flex sloupec,
formulář se natáhne přes jeho výšku a lišta se odsune dolů (`margin-top: auto`).

### Rozložení

Lišta je flex se `space-between`: přepínač vlevo, hlavní akce vpravo. Bez přepínače
zůstane v liště jen tlačítko. Projekt si rozložení přenastaví na
`.side-panel-template-container .side-panel-actions` (vendor selektor má dvě třídy,
slabší by neprošel). Barvy i rozměry tlačítka jdou z `.btn` a tokenů - lišta si žádné
vlastní nedrží.

### Stav záznamu v liště

Do lišty se vedle tlačítka vezme i zaškrtávátko `isActive`, pokud stojí **hned nad
tlačítkem**; v liště se kreslí jako přepínač. Jinde ve formuláři se nechává být, tam patří
ke kontextu okolních polí. Pokud ho tedy chcete mít v liště, vypište ho v šabloně těsně
před tlačítko:

```latte
{formPair $form['isActive']}
{input $form['submit'], class => 'btn btn-primary'}
```

Formulář se kvůli tomu nemění - je to jen přeskládání a nastylování toho, co už renderer
vypsal. Odesílaná data i název pole zůstávají stejné.

### Překreslení části formuláře

Formulář v panelu, který po změně pole překreslí svou část (`$this->redrawControl('items')` v `onClick`
skrytého tlačítka), nic dalšího nepotřebuje. Snippet panelu v layoutu je prázdný a plní se jen payloadem,
snippet uvnitř panelu by se tedy do stránky nedostal - `SidePanelControl` proto při ajaxovém požadavku,
kdy je cokoli uvnitř něj neplatné, pošle celý panel (`redrawWhenInvalid()` na `Presenter::$onRender`).

### Fokus na první pole

Po vysunutí panelu dostane kurzor první pole formuláře (`focusFirstField()` z
`assets/js/formFocus.js`), takže se dá hned psát. Totéž udělá `lazyModal.js` po zobrazení
modalu (u líného až po načtení obsahu). Přednost má pole s atributem `autofocus`
(`->setHtmlAttribute('autofocus')`), pak pole s chybou (`.is-invalid`). Přeskočí se skrytá,
zakázaná a jen pro čtení pole, zaškrtávátka, přepínače a výběr souboru. Tom Select ani kalendář
flatpickru se při tom nerozbalí, jen se do pole postaví kurzor. Formulář ve vlastní šabloně panelu
(`setBodyTemplate()`) fokus nedostane a na dotykovém zařízení (bez `pointer: fine`) se nedělá
vůbec, aby nevyjela klávesnice.

Kdy se to má dít, určuje formulář metodou `getAutofocus()` z `BaseFormTrait`: `FormAutofocus::Always`
(výchozí), `NewOnly` (jen nový záznam, při úpravě ne) nebo `Never`. Výchozí chování projektu se
přepíše v jeho předkovi formulářů, výjimka v konkrétním formuláři:

```php
protected function getAutofocus(): FormAutofocus
{
	return FormAutofocus::NewOnly;
}
```

Formulář bez fokusu nese `data-fa-autofocus="off"` a fokus dostane sám panel nebo modal, takže TAB
začne uvnitř. Pole s atributem `autofocus` a pole s chybou mají přednost i tak. Za nový se považuje
formulář bez uložené entity (`getEntity()` vrací `null`, nová entita se předává jako callback).

Klávesa TAB z otevřeného panelu ani modalu nevyjde ven (na stránku za pozadím, do lišty
prohlížeče): z posledního prvku skočí na první, Shift+TAB obráceně (`keepTabInside()`).
Neviditelné prvky v pořadí nejsou, křížek pro vymazání Tom Selectu vyřazuje adt-js-components
(≥ 3.5.1).

Esc v poli formuláře (`input`, `select`, `textarea`, editor) panel ani modal nezavře, jen dá
fokus na samotný panel nebo modal (`leaveFieldOnEscape()`), takže další TAB začne zase uvnitř.
Až další Esc zavře horní panel (u rozepsaného formuláře s potvrzením jako křížek) nebo modal.
Esc, který si vezme jiný prvek a zavolá `preventDefault()` (rozbalený Tom Select, kalendář
flatpickru, rozbalovací menu, okno rychlé lišty), formulář nechá být; vlastní prvek s Esc
v panelu dělá totéž. Panel poslouchá na `window`, modal na `.modal-dialog` (Bootstrap zavírá
modal posluchačem přímo na `.modal`). Panel s otevřeným modalem na Esc nereaguje.

---

## 27. Single-tenant režim (volitelné)

Fancyadmin ve výchozím stavu počítá s více účty (tenanty) v jedné databázi: data se oddělují
podle účtu, uživatel si účet vybírá v navigaci a zákaznický portál stojí na vybraném účtu
v URL (`<selectedAccount>/...`). Projekt, který účty nemá nebo má databázi pro každého
zákazníka, to vypne:

```neon
fancyadmin:
	multiTenant: false
```

| Oblast | Více tenantů (výchozí) | Single-tenant |
|---|---|---|
| Security filtr dotazů (`DefaultFilters`) | uživatel bez `fullDataAclResource` vidí jen data svých účtů (join na `account`) | bez omezení podle účtu, zůstává jen pojistka „nepřihlášený nevidí nic" — entity vazbu na účet mít nemusí |
| Účtový filtr (`BaseQuery::ACCOUNT_FILTER`) | filtruje podle vybraného účtu | nefiltruje, ani když identitě vybraný účet v databázi zůstal |
| Výběr účtu | formulář v navigaci, `SelectAccountListener`, parametr `selectedAccount` v routě | formulář se nevykreslí (ručně odeslaný signál jen přesměruje na `defaultBackofficeRoute`), listener ani routa účet nenastaví, `AuthPresenter` identitě vybraný účet vynuluje |
| Přihlášení (`FancyAdmin::canSignIn()`) | stačí customer nebo backoffice resource; session, které obojí odebrali až po přihlášení, se odhlásí | jen backoffice resource; session, které právo do backoffice odebrali až po přihlášení, se odhlásí |
| Formulář identity | role identity + profily (role v rámci účtu) | jen role identity (povinné), profily se nenabízí |
| Gridy | sloupec účtů u identit, sloupec účtu u API klíčů | bez těchto sloupců |

Oddělení tenantů v single-tenant režimu drží databáze, přístup k sekcím ACL.

Poznámky:

- Entity a třídy kolem účtů (`Account`, `Profile`, `SelectAccountForm`, …) projekt dodává dál —
  fancyadmin je potřebuje k sestavení, jen se nepoužívají.
- Přepnutí existujícího projektu nepotřebuje migraci: účet, který identitám zůstal vybraný
  z dřívějška, dotazy ignorují a `AuthPresenter` ho při dalším požadavku vynuluje. Profily
  v databázi zůstanou, jen se nepoužívají.
- Přepínač čtou `FancyAdmin::isMultiTenant()` a `SecurityUser::isMultiTenant()` (query objekty
  znají jen `SecurityUser`). Do `SecurityUser` ho nastavuje `FancyAdminExtension` přes
  `setMultiTenant()`; `SecurityUser` sestavený mimo DI (testy, konzole) se chová jako dřív,
  tedy jako více tenantů. Vlastní implementace rozhraní `SecurityUser` bez `SecurityUserTrait`
  musí `isMultiTenant()` doplnit.

## 28. PCI DSS 4.0

Knihovna sama o sobě „PCI DSS compliant“ být nemůže — shodu posuzuje auditor u celého
prostředí (aplikace, infrastruktura, procesy), ne u balíčku. fancyadmin dodává stavební
kameny pro část požadavků; většinu z nich je potřeba v projektu **zapnout a nastavit**,
výchozí hodnoty PCI nesplňují. Níže je, co je v knihovně, co musí udělat projekt a kde
knihovna mezeru má.

### Co musí projekt nastavit

| Požadavek | Co dodává fancyadmin | Co musí udělat projekt |
|---|---|---|
| **8.2.1** jedinečná identita | `Identity`, `ssoSub` je unikátní | Unikátní index na `email`/`username` (trait ho nemá), žádné sdílené účty (organizačně) |
| **8.2.6** neaktivní účty do 90 dní | `Identity::$lastLoginAt` (sekce 24, razítko posledního přihlášení) | Cron, který účty bez přihlášení 90 dní deaktivuje (`isActive = false`) — knihovna nic nevypíná |
| **8.2.8** odhlášení po 15 min nečinnosti | Klouzavá expirace session, `AclRole::$sessionExpirationMinutes` | Výchozí `expiration` authenticatoru na `'15 minutes'`, **nebo** `sessionExpirationMinutes = 15` na rolích — pozor, to platí jen u role se zapnutou heslovou politikou (`passwordPolicyEnabled`), jinak se tiše ignoruje |
| (nad rámec) absolutní délka přihlášení | `AclRole::$sessionMaxDurationMinutes` přes `setAbsoluteExpirationCallback()` z adt/doctrine-authenticator — od přihlášení, aktivita ji neprodlužuje; z více rolí platí nejkratší, nezávisí na heslové politice | Nepovinné: vyplnit na rolích, kde má přihlášení skončit nejpozději po N minutách |
| **8.3.4** zamčení po max. 10 pokusech na ≥ 30 min | `fancyadmin: loginProtection` (sekce 33) nad `setLoginAttemptProtection()` z adt/doctrine-authenticator; zapamatované zařízení, e-mail o zamčení, odemčení novým heslem a správcem | Zapnout (výchozí je vypnuto) s `maxAccountAttempts` ≤ 10 a oknem aspoň `'-30 minutes'`, viz níže mezery |
| **8.3.6** heslo min. 12 znaků, písmena i číslice | `PasswordPolicy` na roli (délka, třídy znaků), `BreachedPasswordChecker` | Na všech rolích zapnout `passwordPolicyEnabled`, `passwordMinLength = 12`, vyžadovat číslici a písmeno (výchozí minimum je 8) |
| **8.4.1 / 8.4.2** MFA pro administraci | `needs2fa` (passkey, sekce 19.8), `needsSso` (Keycloak, sekce 18) | `passkeyEnabled: true` a `needs2fa` na všech rolích s přístupem do backoffice; zvážit `passkeyEmailOtpEnabled: false` (kód na e-mail 2FA oslabuje, sekce 19.9) a `passkeyEnrollmentRequired: true`. U SSO je MFA na straně Keycloaku |
| **8.6.x** systémové účty (API klíče) | Hashované klíče (SHA-256), zobrazené jen jednou (sekce 20) | Rotace (smazat a založit nový) — expiraci ani evidenci použití knihovna nemá |
| **10.2.1.2 / 10.2.1.5** akce adminů, změny účtů | `ChangeLogAuditSubscriber` → `audit_log` (založení, změna, smazání identit, rolí, oprávnění, účtů, konfigurace); `auditAdminActions` (přihlášení za jinou identitu, odkaz na heslo poslaný správcem, změna e-mailu superadminem, sekce 21) | Navěsit subscriber ze sekce 21 a zapnout `auditAdminActions`; vlastní entity označit `#[Audited]` a `#[LoggableEntity(logCreate: true)]` |
| **10.2.1.4** neúspěšné pokusy o přístup | `auditAccessDenied` (403, neplatný CSRF token, sekce 21); doctrine-authenticator jen ohlašuje `$onAuthEvent` | Zapnout `auditAccessDenied`, vlastní subscriber `$onAuthEvent` → `AuditLogger::log()` (přihlášení, odhlášení, neúspěch, blokace), zamítnutí maskovaná jako 404 hlásit přes `AccessDeniedSubscriber::denied()` |
| **10.2.1.1** přístup k datům držitelů karet | — | Audit exportů a výdejů souborů (adt/exporter jen ohlašuje `onExport`/`onDownload`) a čtení citlivých dat dle projektu |
| **10.2.1.3** přístup k auditním logům | `audit_log` se v administraci nezobrazuje | Řízení a logování přístupu k DB a centrálnímu úložišti auditu (infrastruktura) |
| **10.2.2** obsah záznamu | `audit_log`: kdo, co, kdy (UTC), výsledek, IP, User-Agent, dotčený objekt | — |
| **10.3 / 10.5.1** ochrana, 12 měsíců retence, 3 měsíce po ruce | adt/log-mover (sekce 23): zápis jen INSERT, mazání jen retencí | Odvoz `audit_log` do odděleného úložiště, `hot: '3 months'`, `retention` ≥ 12 měsíců; `audit_log` **nedávat** do `purge` (sekce 22) |
| **3.4.1 / 3.5.1** PAN v logech | `SensitiveDataSanitizer` (adt/log-sanitizer) maskuje čísla karet v auditu i v `api_log` | Zaregistrovat vlastní sanitizer s `onCardNumberDetected()` — jinak se nález zamaskuje, ale nikdo se o něm nedozví |
| **6.2.4** běžné útoky (XSS, CSRF, clickjacking) | `security.neon` (CSP, hlavičky, cookies), CSRF signálů (sekce 14) | Includovat `security.neon` (sekce 15) |
| **10.6** synchronizace času | Logy fancyadminu zapisují v UTC | NTP na serverech |

### Kde knihovna mezeru má

Tyhle požadavky fancyadmin nepokrývá vůbec a projekt je musí doplnit sám, nebo je
vědomě vést jako odchylku:

- **8.3.4 skutečné zamčení** — throttling je klouzavé okno, ne zámek na pevnou dobu: přihlášení se
  pustí, jakmile z okna vypadne nejstarší z pokusů. Při pokusech rychle za sebou to je skoro celé
  okno, při pokusech rozložených do celého okna méně než 30 minut. Z adresy, ze které se uživatel
  v posledních 30 dnech úspěšně přihlásil, se limit násobí (výchozí ×4) a z ní ani ze zapamatovaného
  zařízení zámek účtu neplatí (sekce 33).
- **8.3.5** změna hesla při prvním přihlášení — místo toho se heslo nastavuje jednorázovým
  odkazem (platnost 72 h), administrátor ho nikdy nezná.
- **8.3.7** zákaz posledních 4 hesel — historie hesel se nedrží.
- **8.3.9** změna hesla každých 90 dní (u přihlášení jen heslem) — expirace hesla není;
  splnit se dá jen MFA (8.4).
- **10.2.1.6** spuštění a zastavení auditního logování se nezaznamenává.
- `BreachedPasswordChecker` **propouští** heslo, když HaveIBeenPwned do 500 ms neodpoví.

## 29. Rychlá lišta (volitelné)

Plovoucí lišta dole uprostřed backoffice: hledání (Ctrl/⌘ K, „/") a ikony AI asistent, Notifikace,
Úkoly, Chat, každá otevírá panel. Od šířky `md` je panel **sloupec vpravo** přes celou výšku
(`--quickbar-column-width`, 440 px) a stránka se o něj zúží - `.container-main`, lišta i otevřený
boční panel záznamu se posunou, nic se nepřekrývá a se stránkou jde dál pracovat (zavírá křížek,
Esc, tlačítko v liště a u nepřipnutého panelu i klik na stránku vedle něj). Třídu `body.quickbar-column-open` přepíná
`quickbar.js` a po animaci pošle `resize` (kalendář, grafy). Šířku sloupce mění táhlo na jeho levém
okraji (`[data-quickbar-resizer]`): tažení myší, šipky ←/→ na zaměřeném táhle, dvojklik vrátí 440 px.
Šířka je jedna pro všechny panely a pamatuje si ji `localStorage` prohlížeče
(`fancyadmin-quickbar-column-width`). Meze drží jen `clamp()` v `_quickbar.scss` (320 px, stránce
zůstane aspoň 400 px); JS nastaví `--quickbar-column-user` na `body`. Na mobilu je panel nad lištou
s překryvem. Šablona `src/UI/Presenters/@quickbar.latte` (layout ji
vloží sám), styly `assets/scss/_quickbar.scss` (součást `app.scss`), chování `assets/js/quickbar.js`.
Otevřený panel (kromě hledání) zůstane otevřený i na další stránce (i bez ajaxu) a po obnovení (F5) -
AI i s otevřenou konverzací a režimem celé plochy, bez přesunu kurzoru do panelu. Stav drží
`sessionStorage` záložky (ukládá se při `pagehide`), zavřený panel zůstane zavřený.
**Připnutí** - připínáček v hlavičce panelu (`[data-quickbar-column-pin]`, jen od `md`, kde je panel sloupec)
nechá sloupec otevřený i po kliku na stránku vedle něj a po kliku na odkaz v panelu: výsledek hledání,
notifikaci nebo odkaz ve zprávě chatu. Nepřipnutý panel klik na stránku zavře; klik do lišty, na hlášku,
do modalu nebo do rozbaleného seznamu či kalendáře vloženého do `body` (Tom Select, flatpickr) ne. Hledání tak zůstane i s dotazem a výsledky a dá se procházet výsledek po výsledku
(šipky a Enter). Připnutí platí pro všechny panely a pamatuje si ho `localStorage`
(`fancyadmin-quickbar-pinned`); připnuté hledání se obnoví i na stránce bez ajaxu a po F5. Křížek,
Esc a tlačítko v liště zavřou i připnutý panel.

**Zapnutí a položky** — řádek `quickbar` v tabulce `configuration` (Nastavení), zakládá ho
migrace `Version20261026120000` (klíč `ai` doplní `Version20261027120000`). Výchozí je vypnutá:

```json
{"enabled": false, "search": true, "ai": true, "todo": true, "notifications": true, "chat": true}
```

Čte ho `QuickbarSettings::getItems()`; `BasePresenterTrait::getQuickbarItems()` jde v projektu přepsat
(např. položky podle oprávnění). Ikony jsou v pořadí AI, Notifikace, Úkoly, Chat, hledání vždy vlevo.

**Vypnutá lišta na mobilu** - vykreslí se i tak, ale jen pod 576 px jako navigace (třída `quickbar--nav`): až pět
položek hlavního menu (výběr viz *Položky v liště na mobilu* v kapitole o menu) a vpravo tlačítko **Menu**.
Pilulka má šířku podle počtu tlačítek (bez položek je samotné Menu u pravého okraje), aktuální stránka má podbarvení (`.quickbar-nav-item--current`). Položka
s odkazem stránku otevře, položka s podmenu otevře nad lištou okno s podpoložkami (panel `nav-<index v menu>`,
stejné jako rozbalení v okně Menu). Na širší obrazovce se nekreslí vůbec. Nahradila spodní mobilní menu
s ikonami a popisky (`@mobileMenu.latte`) i dřívější klíč `mobileMenu` (jen tlačítko Menu), ten se už nečte.
Projekt, který přepisoval `BasePresenterTrait::isQuickbarMobileMenu()` nebo vkládal `@mobileMenu.latte`, je odebere;
styly navázané na `.quickbar--menu-only` nebo `.bottom-mobile-menu` převede na `.quickbar--nav`.
Projekt bez tabulky `configuration` dodá vlastní `QuickbarSettings` s přepsaným `getValues()` (pole jako JSON výše).
JS lišty (`@fancyadmin/js/quickbar`) si projekt importuje sám - bez něj na mobilu nejde otevřít Menu.

Lišta je mimo snippet `body`, ajaxový přechod ji nepřekreslí. Zvýraznění aktuální stránky v ní (snippety
`quickbarMenu`, `quickbarNav`, `quickbarNavPanels`) posílá `afterRender()` přes `{snippetArea quickbar}`
v layoutu - snippet ve vložené šabloně bez ní Nette při ajaxu nepošle.

**Hledání z klávesnice** — kurzor zůstává v poli hledání, výsledky se vybírají šipkami ↑ ↓ (na konci
seznamu se zastaví) a Enter vybraný otevře stejně jako klik. Vybraný řádek má podklad
`--quickbar-selected` a vpravo klávesu ↵ (`.quickbar-item--selected`, `.quickbar-item-enter`). Místo pro ni
má každý řádek, u nevybraných je průhledná, takže text ani badge při změně výběru neodskočí; na mobilu
(pod `sm`) je skrytá. Najetí myší výsledek vybere taky, takže je označený vždy jen jeden. Každé nové hledání vybere první výsledek.
Enter stisknutý dřív, než dorazí výsledky dopsaného textu, počká na ně a otevře první z nich (ne výsledek
předchozího hledání). Pole je `role="combobox"`, výsledky `role="listbox"` a vybraný řádek ohlašuje
`aria-activedescendant`.

**AI asistent** se v liště ukáže jen se zapnutým `fancyadmin.ai` (sekce 30), právem k AI presenteru
(`<modul>.ai`) a v multi-tenant režimu s plnými daty. Panel hostí widget adt-ai-chat: lišta si při prvním
otevření načte jeho konfiguraci ze signálu `AiPresenterTrait::handleAiQuickbar()` (presenter hledá jako
`Ai:default`, jinde přepsat `BasePresenterTrait::getQuickbarAiUrl()`), otevře poslední konverzaci
a nedávné konverzace bere z `urls.conversations` widgetu. Projekt musí importovat `@fancyadmin/js/aiChat`
(sekce 30), jinak zůstane panel prázdný. Během načítání panel ukáže „Načítám AI asistenta…“, požadavky
mají limit 15 s; když načtení selže (výpadek sítě, uspaný počítač), panel napíše, že AI není dostupná,
a načte se znovu při dalším otevření nebo sám po návratu sítě (událost `online`).

**Stránka za lištou** — lišta je v layoutu mimo snippet `body`, ajaxový přechod na jinou stránku ji
nepřekreslí: otevřený panel, konverzace AI i rozepsaný text zůstanou. Zvýraznění aktuální položky
v okně Menu má vlastní snippet `quickbarMenu`. Když AI otevře stránku (výsledek nástroje
`{type: navigate, url}` z adt/ai-chat, událost `ai-chat:navigate`) nebo uživatel klikne v odpovědi
na odkaz do aplikace, lišta ji načte ajaxem za panelem (jako klik na odkaz, se zápisem do historie).
Odpověď, která dorazí do zavřeného panelu, stránku nemění.

**Diktování a zkratka AI** — pevná zkratka **Ctrl+Alt+Shift+A** otevře AI s kurzorem v poli
zprávy a konverzací na konci (i u už otevřeného panelu). Posílá ji desktopová aplikace **ADTalk**
(repozitář `adt/adtalk`, zatím prototyp pro macOS: podržená Fn → přepis lokálním Whisperem →
text do pole a odeslání). Projekt s vlastními zkratkami volá totéž přes
`import { openQuickbarAi } from '@fancyadmin/js/quickbar'`. Zpráva odeslaná do 15 s po
zkratce (ADTalk ji pošle znovu těsně před napsáním přepisu) jde s `routeConversation` (událost `ai-chat:before-send` z adt/ai-chat 1.8): uživatel ji
nemířil do konkrétní konverzace, a když projekt registruje `ADT\AiChat\ConversationRouter`
(služba v DI, autowiring), server rozhodne, jestli navazuje na otevřenou konverzaci, nebo začne
novou - widget pak ukáže tu novou. Bez routeru zůstane v otevřené. Zkratka **Ctrl+Alt+Shift+N**
(povel „nový chat“ v ADTalk) otevře AI s prázdnou novou konverzací.

**Předčítání odpovědí** — tlačítko s reproduktorem v hlavičce AI panelu (`quickbarSpeech.js`,
zapnutí si pamatuje prohlížeč v `localStorage`). Zapnuté pošle každou novou odpověď (událost
`ai-chat:reply` widgetu z adt/ai-chat 1.6) - jen text, bez tabulek, grafů, kódu a tlačítek -
desktopové aplikaci **ADTalk** na `http://127.0.0.1:41730`. Ta ji přečte lokálně vlastním hlasem
(Piper, Kasandra), na každém systému stejně; data, časy a částky převede na slova sama. Hlasy
prohlížeče se nepoužívají (na každém OS jiné, Chrome nabízí i síťové). Proto `connect-src` v CSP
(`config/security.neon`) povoluje `http://127.0.0.1:41730` - projekt, který `connect-src` přepisuje,
ho musí uvést taky. Když ADTalk neběží, zapnuté tlačítko ukáže přeškrtnutý reproduktor. Během
čtení je z tlačítka Zastavit, čtení ukončí i Esc a zkratka diktování (nový povel).

**JS** — importovat modul (`app.js` fancyadminu ho importuje sám) a předat mu zdroj dat; bez něj jsou panely prázdné:

```js
import { setQuickbarSource } from '@fancyadmin/js/quickbar';

setQuickbarSource({
	search: (query) => fetch(...).then((r) => r.json()),   // [{ label, items: [...] }]
	notifications: { list, read, readAll },
	todos: { list, add, setDone },
	chats: { list, messages, send, read },
});
```

Zdroj se netýká AI, to má vlastní backend. Tvar dat je popsaný v hlavičce `quickbar.js`. Metody můžou vracet hodnotu i Promise, chybějící
metoda se bere jako prázdný výsledek.

**Položky menu v hledání** — nad výsledky zdroje lišta sama přidá skupinu *Menu*: položky a podpoložky
bočního menu (`@sideMenu.latte`, jen ty, které se uživateli vykreslily) podle názvu, bez ohledu na velikost
písmen a diakritiku; podpoložka se najde i podle nadřazené položky, ta je u ní jako `meta` a dává jí ikonu.
Nejvýš 6 položek, první je vybraná, takže Enter rovnou přejde na stránku. Projekt nic nenastavuje.

**Notifikace** — položka z `notifications.list()` s `href` je odkaz: klik ji označí jako přečtenou
(`read(id)`), naviguje (ajaxem) a lištu zavře; bez `href` ji klik jen přečte.

**Úkoly** — úkol z `todos.list()` s `href` má název jako odkaz na detail (naviguje a lištu zavře),
hotový ho označí jen zaškrtávátko (`setDone(id, done)`); bez `href` zaškrtne úkol klik kamkoli na řádek.

**Chat** — panel otevře seznam konverzací (nepřečtené nahoře, jinak pořadí zdroje = od nejnovější
zprávy), klik otevře vlákno, šipka zpět nebo Esc vrací do seznamu. Nadpis *Chat* s připínáčkem
a křížkem zůstává i v otevřené konverzaci, pod ním je její hlavička (šipka zpět, protějšek, plus). Řádek bere `preview`, `time`
a `kind` (`colleague` / `group` = barva avataru) z `chats.list()`; položka s `contact: true` (kolega bez
konverzace) se ukáže jen při hledání. Zpráva z `chats.messages()` může mít `link: { text, href }`:
první výskyt `text` ve zprávě je odkaz (např. jméno pacienta na jeho kartu), klik naviguje a lištu zavře.
Otevřený seznam nebo vlákno
obnoví projekt voláním `refreshQuickbarChat()` (polling, push); zavřený chat ho ignoruje.

**Chat - téma, plus a výběr zpráv (volitelné)** — co zdroj neumí, lišta neukáže:

- `chats.messages()` může místo pole vrátit `{ messages, topic }`. `topic: { label, href? }` je téma
  konverzace (např. řešený pacient) v pruhu nad polem zprávy, s `chats.clearTopic(chatId)` v něm
  je tlačítko *Ukončit*. Zpráva navíc nese `id` a `tag: { text, href? }` - souvislá řada zpráv se
  stejným štítkem je jeden blok (linka vlevo, podbarvení, štítek nahoře), takže je vidět, kde téma
  začíná a končí; štítek s `href` je odkaz (na mobilu lištu zavře).
- `chats.menu(chatId) → [{ id, icon, label, meta? }]` ukáže svislé tři tečky vpravo v hlavičce konverzace
  (u protějšku), klik pod nimi otevře nabídku (šipky, Esc). Položka volá `chats.menuAction(chatId, id)`, po jejím dokončení lišta
  zprávy načte znovu (téma se mohlo změnit).
- Probíhající věc mimo lištu (třeba hovor) ukáže projekt přes `setQuickbarChatBar(element)` z `@fancyadmin/js/quickbar`:
  prvek se vloží pod nadpis panelu Chat (v seznamu i v otevřené konverzaci) a lišta ho nepřekresluje, takže jeho
  posluchače zůstanou; `null` ho odebere. `setQuickbarIndicator('chat', { icon, label, tone?, onClick? })` přidá vedle tlačítka
  Chatu v liště samostatné tlačítko (`tone: 'success'` zeleně), vidět i se zavřeným panelem; klik zavolá `onClick`,
  bez něj otevře panel; `null` ho odebere.
  `openQuickbarChat(chatId)` otevře panel Chat rovnou v konverzaci. Klik do prvku s atributem `data-quickbar-keep-open`
  (plovoucí okno projektu, např. hovor) otevřený nepřipnutý panel nezavře.
- `chats.messages()` může vrátit i `actions: [{ id, icon, label }]` - ikonová tlačítka v hlavičce konverzace
  vedle tří teček (např. *Zavolat*), `label` je popisek pro čtečku a `title`. Klik volá `chats.menuAction(chatId, id)`
  stejně jako položka nabídky; ve vlákně odpovědí a při výběru zpráv tlačítka nejsou.
- `chats.selectionActions(chatId) → [{ id, icon?, label }]` přidá do nabídky *Vybrat zprávy*: zprávy
  s `id` jdou klikem (i mezerou) vybrat, místo pole zprávy je lišta s počtem, akcemi (první je
  hlavní) a *Zrušit*. Akce volá `chats.selectionAction(chatId, id, messageIds)`; vrácené `false`
  = uživatel si to rozmyslel a výběr zůstane, jinak se výběr ukončí a zprávy načtou znovu.
- `pickInQuickbar({ title, placeholder?, hint?, minLength?, suggestions?, search })` (export `quickbar.js`)
  ukáže přes vlákno výběr položky s hledáním: bez textu `suggestions` (pole nebo Promise, nadpis
  *Návrhy*), od `minLength` znaků (2) výsledky `search(query)` s prodlevou jako hledání v liště.
  Bez návrhů je pod polem `hint` (co psát). Položka `{ id, label, meta?, initials? }`, šipky a Enter
  vybírají, Esc a křížek zavřou; Enter stisknutý před příchodem výsledků počká na první z nich.
  Vrací Promise s vybranou položkou, nebo `null`. Hodí se pro akce nabídky a výběru zpráv.

**Chat - kanály, vlákna, připnuté zprávy, připomenutí a přílohy (volitelné)** - zase jen to, co zdroj umí:

- Konverzace z `chats.list()` s `kind: 'channel'` má avatar „#“, s `private: true` zámek (v seznamu i v hlavičce).
- `chats.createChannel({ name, private, memberIds })` → chat přidá pod hledání *Nový kanál*: formulář s názvem,
  zaškrtávátkem *Soukromý* a výběrem členů s hledáním z `chats.colleagues() → [{ id, name, initials? }]`
  (`memberIds` = jejich `id`). Vrácený chat lišta zařadí do seznamu a otevře.
- `chats.browseChannels() → [{ id, name, private, members, joined }]` přidá *Procházet kanály*: u kanálu bez
  `joined` je *Připojit* (`chats.joinChannel(id)` → chat, lišta ho otevře), u připojeného *Otevřít*
  (`id` kanálu = `id` konverzace v `chats.list()`). Šipka zpět a Esc vrací do seznamu.
- `chats.messages()` může vrátit i `pinned: [{ id, text, author?, time? }]` - sbalený pruh *Připnuté (n)* nad
  zprávami, rozbalená položka zprávu posune do středu a krátce zvýrazní.
- `chats.messages()` může vrátit i `members: [{ id, name, initials?, me?, admin? }]` - u konverzace s `kind` `channel`
  nebo `group` je v hlavičce pod názvem počet členů (*Kanál · 6 členů*), klik pod hlavičkou rozbalí jejich
  seznam s avatary (`me` = za jménem *(vy)*, `admin` = štítek *správce*). U přímé konverzace dvou lidí se nic neukazuje.
- Správa členů: `chats.messages()` vrátí `canManageMembers: true` a zdroj má `addMembers(chatId)`
  a `removeMember(chatId, memberId)`. V rozbaleném seznamu je pak nahoře *Přidat člena* (výběr kolegů si zdroj
  udělá sám, např. přes `pickInQuickbar()`) a u ostatních členů (ne u `me`) křížek *Odebrat z konverzace*,
  který se nejdřív zeptá (*Odebrat* / *Zrušit*). `memberId` dostane zdroj ve stejném typu, v jakém ho poslal.
  Po akci (i po chybě, hlášku dává zdroj) lišta načte zprávy znovu. Kdo smí členy měnit, rozhoduje zdroj
  (a server), bez `canManageMembers` je seznam jen pro čtení.
- Odchod: zdroj s `leave(chatId)` dá křížek i k `me` (bez ohledu na `canManageMembers`), s popiskem *Opustit kanál*
  a potvrzením *Opustit* / *Zrušit*. Po odchodu se lišta vrátí do seznamu konverzací; po chybě načte zprávy znovu.
- Konverzace z `chats.list()` s `muted: true` je ztlumená: za názvem má přeškrtnutý zvonek (v seznamu i v hlavičce)
  a počet nepřečtených šedě místo červeně. `chats.messages()` může vrátit `muted` (boolean), který přepíše
  položku seznamu, takže hlavička změnu ukáže hned. Ztlumit a zrušit ztlumení dává zdroj do `chats.menu()`.
- Zpráva může mít `author` (jméno nad bublinou cizí zprávy), `system: true` (šedý text uprostřed, bez akcí),
  `attachments: [{ name, url, size?, image? }]` (obrázek jako náhled, jinak soubor s velikostí - `size`
  v bajtech, nebo hotový text; obojí otevírá nová záložka) a `pinned` (špendlík u času).
- Akce zprávy (zpráva s `id`) jsou pod třemi tečkami vedle bubliny (svisle na jejím středu, ne u jména a času), které se ukážou po najetí (u spodních zpráv se nabídka otevře nahoru): *Odpovědět ve vlákně* se `chats.thread`, *Připnout* /
  *Odepnout* se `chats.pin` u zprávy s `canPin` (`pin(chatId, messageId, pinned)`, pak lišta zprávy načte znovu)
  a *Připomenout později* se `chats.remind(chatId, messageId, when) → { label }`; `when` je `'20m'`, `'1h'`,
  `'tomorrow'` nebo vlastní čas v ISO 8601 (UTC, `toISOString()`), `label` se u zprávy na 4 s ukáže jako potvrzení.
- `chats.thread(chatId, messageId) → { parent, replies }` - pod zprávou s `replyCount` je souhrn (iniciály
  z `replyAuthors`, počet, `lastReplyTime`), klik otevře vlákno místo konverzace (nahoře zpráva, pod ní
  odpovědi, šipka zpět a Esc vrací). Odpověď jde přes `chats.send(chatId, text, { parentId })`.
  `refreshQuickbarChat()` obnoví i otevřené vlákno.
- `chats.attachments = true` přidá sponku k poli zprávy: vybrané soubory jsou čipy nad polem (jdou odebrat)
  a odejdou jako `File` objekty v `chats.send(chatId, text, { files })` - text může být prázdný. Během
  odesílání jsou sponka a odeslání zakázané, soubory zmizí až po úspěchu.
- `send` dostane třetí argument jen ve vlákně nebo s přílohami, jinak je volání stejné jako dřív.
- Sledovaná vlákna: `chats.threadsUnread() → počet` (nové odpovědi ve vláknech, která uživatel sleduje) se přičte
  k počtu u Chatu a ukáže se u tlačítka *Vlákna* vedle *Nového kanálu* nad seznamem konverzací (v seznamu jsou jen konverzace) (jen se `chats.threads`).
  `chats.threads() → [{ chatId, chatName, kind?, private?, messageId, text, author?, time?, replyCount, unread,
  lastReplyTime?, lastReply?: { author, text } }]` (od nejnovější odpovědi) je seznam za tímto řádkem: konverzace,
  zpráva vlákna, poslední odpověď a počet; vlákno s `unread` je tučné s počtem. Klik otevře konverzaci rovnou
  ve vlákně, šipka zpět vede do konverzace, Esc ze seznamu do konverzací. `refreshQuickbarChat()` obnoví i seznam vláken.
- Zpráva s `newReplies` (počet nových odpovědí) má souhrn vlákna zvýrazněný s tečkou a textem *N nová odpověď /
  nové odpovědi / nových odpovědí*. `chats.messages()` může vrátit `threadsWithNews: [messageId, …]` - pruh
  *Nové odpovědi ve vláknech* nad zprávami, klik otevře první z nich.
- `chats.thread()` může vrátit `following` - se `chats.follow(chatId, messageId, following)` je v hlavičce vlákna
  *Sledovat* / *Přestat sledovat*. Načtení vlákna ho má na serveru označit přečtené, po zavření vlákna lišta
  načte zprávy znovu (zvýraznění zmizí) a obnoví `threadsUnread`.
- Připomenout později: se `chats.reminders` je vedle *Vláken* tlačítko *Připomenout později* s neutrálním počtem
  `chats.remindersCount() → počet` (k počtu u Chatu se nepřičítá, připomínka se v čas ozve sama; obnoví se i po
  `remind()`). `chats.reminders() → [{ id, chatId, chatName, kind?, private?, messageId, parentId?, text, author?,
  at, due }]` (podle času; `at` je hotový popisek času, `due` = čas už nastal a položka je zvýrazněná) je seznam
  za řádkem. Klik otevře konverzaci a zvýrazní zprávu, s `parentId` rovnou vlákno se zvýrazněnou odpovědí;
  tlačítko *Hotovo* volá `chats.reminderDone(id)` a seznam i počet načte znovu.

**AI na celou plochu** — tlačítko v hlavičce roztáhne okno od bočního menu k okraji
(`--side-panel-width`), vlevo seznam konverzací po dnech, vpravo konverzace v bublině.
Zmenšit nebo Esc vrátí malé okno.

**AI – nepřečtené odpovědi** — odpověď, která dorazí, když uživatel konverzaci nevidí (okno zavřené,
přehled nedávných), lišta označí a ukáže počet na tlačítku AI. Drží je v `sessionStorage`; trvale je
může dodat backend polem `unread` u konverzace (stejně jako náhled `preview`).

**Mobil** (pod 576 px, zlom `sm`) — boční menu je skryté. Navigaci nahrazuje tlačítko **Menu** vpravo v liště
(vlevo bývá úvodní stránka): okno `@quickbarMenu.latte` má položky bočního menu (podmenu se rozbaluje, otevřené
je jen jedno, podpoložky kreslí `@quickbarSubmenu.latte`) a pod čarou uživatele s Můj profil, Tmavý režim a Odhlásit se.
V liště 46 px vysoké je šest ikonových tlačítek 52 × 36 px bez rámečků (Hledat, AI, Notifikace, Úkoly, Chat, Menu), otevřené má podbarvení;
pod 400 px je lišta přes celou šířku a tlačítka se dělí rovným dílem. Hledání lištu roztáhne na pole, okna jsou 16 px
od krajů, AI na celou plochu na mobilu není.

**Místo pod lištou** - `.container-main` má dole rezervu, aby lišta nepřekryla konec stránky; flash zprávy jsou nad lištou,
vodorovná lišta gridu (`.table-bottom-scroll`) pod ní u spodní hrany okna. S bočním menu scrolluje `.container-main` a sticky `bottom`
se měří od jeho rezervy, proto ji odečítá; bez bočního menu scrolluje celá stránka a rezerva se neodečítá. Lišta má barvy
`--fa-text-faint` (pod myší `--fa-text-muted`) na `--fa-border`, ve Firefoxu přes `scrollbar-color`.

**Linky panelů** pod hlavičkou a nad patičkou se ukážou, jen když je obsah posunutý pod hlavičku
nebo pod patičkou ještě pokračuje (třídy `quickbar-panel--scrolled` / `--more`, jako boční panel).

**Barvy** — proměnné `--quickbar-*` na `body` (výchozí z `--fa-*` a `--primaryColor`), projekt
může přemapovat na své tokeny. Texty jsou v `fcadmin.layout.quickbar.*`.

## 30. AI asistent (volitelné)

Chat nad daty projektu postavený na [adt/ai-chat](https://github.com/AppsDevTeam/ai-chat)
(Anthropic Managed Agents). Uživatel se ptá v přirozeném jazyce, AI si sama píše `SELECT`y
nad **anonymizovanou kopií schématu** (pohledy z [adt/doctrine-anonymization](https://github.com/AppsDevTeam/doctrine-anonymization))
a odpovídá textem, tabulkou, grafem nebo CSV exportem. Fancyadmin dodává grid konverzací,
konverzaci v bočním panelu, napojení na ACL a překlady; tah AI běží ve workeru `adt/background-queue`.

> ⚠️ **Více tenantů:** AI čte celé anonymizované schéma, účty nerozlišuje. V režimu
> `multiTenant: true` ji proto `AiPresenterTrait` pustí jen uživateli s `fullDataAclResource`,
> ostatní dostanou 403.

### 30.1 Entity

Konverzace, zprávy a mapování agentů na schéma. Traity nesou mapování i anonymizační atributy:

```php
// app/Model/Entities/AiConversation.php
#[ORM\Entity]
#[ORM\Table(name: 'ai_conversation')]
class AiConversation extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiConversation
{
	use \ADT\FancyAdmin\Model\Entities\AiConversationTrait;
}

// app/Model/Entities/AiMessage.php
#[ORM\Entity]
#[ORM\Table(name: 'ai_message')]
class AiMessage extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiMessage
{
	use \ADT\FancyAdmin\Model\Entities\AiMessageTrait;
}

// app/Model/Entities/AiAgent.php
#[ORM\Entity]
#[ORM\Table(name: 'ai_agent')]
class AiAgent extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiAgent
{
	use \ADT\FancyAdmin\Model\Entities\AiAgentTrait;
}
```

Rozhraní `AiConversation` atd. záměrně nerozšiřují `ADT\DoctrineComponents\Entities\Entity`
(nesedí signatura `getId()`) — `Entity` přinese `BaseEntity` projektu. Migraci vygenerujte
přes `migrations-diff`.

### 30.2 Query, grid, presenter

```php
// app/Model/Queries/AiConversationQuery.php
class AiConversationQuery extends BaseQuery implements \ADT\FancyAdmin\Model\Queries\AiConversationQuery
{
	use \ADT\FancyAdmin\Model\Queries\AiConversationQueryTrait;
}

// app/UI/.../Grids/AiConversationGrid.php
class AiConversationGrid extends BaseGrid implements \ADT\FancyAdmin\UI\Components\Grids\AiConversation\AiConversationGrid
{
	use BaseGridTrait;
	use \ADT\FancyAdmin\UI\Components\Grids\AiConversation\AiConversationGridTrait;
}

// app/UI/PortalBackoffice/Presenters/Ai/AiPresenter.php
class AiPresenter extends AuthPresenter
{
	use \ADT\FancyAdmin\UI\Presenters\Ai\AiPresenterTrait;
}
```

```neon
services:
	aiConversationQueryFactory:
		implement: App\Model\Queries\Factories\AiConversationQueryFactory   # extends fancyadminovou factory
		factory: App\Model\Queries\AiConversationQuery
		setup:
			- setSecurityUser(@security.user)
	aiConversationGridFactory:
		implement: ADT\FancyAdmin\UI\Components\Grids\AiConversation\AiConversationGridFactory
		factory: App\UI\Components\Grids\AiConversationGrid
```

Položka menu a ACL resource `portalBackoffice.ai` (presenter), volitelně
`portalBackoffice.ai.viewOthers` (`AclResourceNameEnum::BACKOFFICE_AI_VIEW_OTHERS`) — kdo ho má,
vidí v gridu konverzace všech uživatelů, cizí si otevře a může do nich i **psát** (navázat na
analýzu kolegy). U každé zprávy se ukládá odesílatel (`AiMessageTrait::$sender`), widget ho
ukazuje nad zprávou kolegy (jméno z `formatAiSender()`, výchozí `getFullName()`). Hodnotit
a mazat jde vždy jen vlastní konverzace. Konverzace se mažou měkce (`deleted`).

Odkaz na konverzaci je stránka AI s parametrem gridu (`?aiConversationGrid-id=ID`, stejná adresa
zůstane v adresním řádku po otevření konverzace z gridu): stránka po načtení konverzaci otevře
v bočním panelu (signál `aiOpen!`), pokud ji příjemce smí vidět. V rychlé liště ho dá tlačítko
Kopírovat odkaz. Widget do URL stránky nic nepíše - lišta je na každé stránce a parametr by se
přidával k cizím adresám. Staré odkazy s `?conversation=ID` fungují dál.

**Kontext stránky** (adt/ai-chat 1.6): widget posílá se zprávou cestu stránky (`page`), na které
uživatel píše (rychlá lišta je na každé stránce). Presenter ji v `getAiPageContext(string $page): ?string`
převede na poznámku pro AI - typicky otevřený záznam, aby „tento pacient" nebo jeho jméno
mířilo na něj. AI ji dostane za zprávou jen v tomto tahu, do přepisu konverzace nejde. `page`
je z prohlížeče: práva ověřit, záznam uvést kotvou subjektu (kontext se nepseudonymizuje):

```php
protected function getAiPageContext(string $page): ?string
{
	if (!preg_match('~^/client/(\d+)~', $page, $m) || !$this->getUser()->isAllowed('portalBackoffice.client')) {
		return null;
	}

	return sprintf('[Poznámka systému: uživatel má otevřenou kartu klienta [KLIENT #%d].]', $m[1]);
}
```

### 30.3 Konfigurace

```neon
fancyadmin:
	ai:
		enabled: true
		apiKey: %env.ANTHROPIC_API_KEY%
		model: claude-sonnet-5-5          # výchozí
		conversationClass: App\Model\Entities\AiConversation
		messageClass: App\Model\Entities\AiMessage
		agentClass: App\Model\Entities\AiAgent
		readOnlyConnection:
			user: %env.DB_ANON_USER%
			password: %env.DB_ANON_PASSWORD%
			# dbname: výchozí <databáze>_anon, host/port: výchozí z aplikačního spojení
		# systemPromptPath: %appDir%/ai/system-prompt.md   # výchozí šablona z adt/ai-chat
		# chat: [rateLimitPerMinute: 20, attachments: [maxCount: 5, maxBytes: 10485760]]
		# piiLabels: texty místo odstraněných osobních údajů (výchozí česky)
		# logger: @monolog.logger   # PSR logger pro chyby tahů; výchozí Tracy přes PSR adaptér
		# pseudonymization: osobní údaje z textu uživatele do AI neodejdou (30.9)

backgroundQueue:
	callbacks:
		aiChatProcessMessage: [@fancyadmin.ai.chatService, processQueuedMessage]
```

Prefix služeb je název rozšíření v `extensions:` projektu (zde `fancyadmin`). `apiKey` není
povinný: bez klíče se aplikace sestaví a volání API skončí chybou autorizace ve widgetu.

**Klíč pro každou instanci zvlášť.** Místo pevného `apiKey` jde předat službu
implementující `ADT\AiChat\Client\ApiKeyProvider` - klient se jí ptá při každém requestu,
takže změna klíče platí hned, bez restartu:

```neon
fancyadmin:
	secretKey: %env.CONFIGURATION_SECRET_KEY%
	ai:
		apiKey: %env.ANTHROPIC_API_KEY%            # záložní klíč serveru
		apiKeyProvider: @App\Model\Ai\ClinicApiKeyProvider
```

Typicky klíč čte z konfigurace typu `secret` (viz 30.8) a když není vyplněný, vrátí
záložní `apiKey`. Agenti, prostředí, sessions a soubory Managed Agents patří workspace
klíče - po změně klíče je potřeba agenta zajistit znovu (`AgentProvisioner::ensureProvisioned()`
po smazání mapování v `agentClass`) a staré konverzace pod novým klíčem nepokračují.

Rozšíření registruje klienta Managed Agents, `ChatService`, `ChatEndpoint`, příkaz
`fancyadmin:ai:provision-agent` a ostatní služby adt/ai-chat. Anonymizační služby
(`AnonymizationPolicy`, `ReadOnlyQueryExecutor`, …) a příkaz `anonymization:generate-views`
přidá jen tehdy, když si je projekt neregistruje sám.

Logger se `ChatService` a `ChatEndpoint` předává explicitně (`ai.logger`), ne autowiringem:
první `LoggerInterface` v kontejneru bývá SQL logger Doctrine, který na běžný `error()` spadne.

**Výběr modelu a hodnocení (adt/ai-chat 0.8–0.10).** S `ai.chat.modelSelection` si uživatel
vybere model a úroveň přemýšlení. Volba se uloží ke každé zprávě (`model`, `effort`)
a pošle se jako override agenta při založení session; konverzace běží na volbě své poslední
zprávy. Od 0.9 jde přepnout i uprostřed konverzace: přepnutí založí novou session a model
dostane přepis dosavadní konverzace. Bez `modelSelection` konverzace běží na modelu agenta
(`ai.model`).

```neon
fancyadmin:
	ai:
		chat:
			modelSelection:
				models:
					claude-sonnet-5-5: [label: Sonnet 5.5, contextWindowTokens: 1000000]
					claude-opus-5-5: [label: Opus 5.5, contextWindowTokens: 1000000]
				efforts: [medium, high, max]      # výchozí
				defaultModel: claude-sonnet-5-5   # výchozí první z models
				defaultEffort: high
```

Vlastník může dokončenou konverzaci ohodnotit palcem nahoru nebo dolů a připsat komentář
(signál `aiRate!`, sloupce `rating`, `rating_comment`, `rated`). Grid konverzací ukazuje
model (poslední zprávy) i hodnocení, komentář je v tooltipu ikony. Entita konverzace
(`ConversationTrait`) má od 0.8 nové sloupce `rating`, `rating_comment` a `rated`.
Projekt proto potřebuje migraci (`migrations:diff`) a znovu vygenerované anonymizované
pohledy.

**Aktualizace na fancyadmin s adt/ai-chat 0.9.** Entita zprávy má tři nové sloupce: `model`,
`effort` (z `MessageTrait`) a `sender_id` (FK na identitu, `ON DELETE SET NULL`). Vygenerujte
migraci (`migrations:diff`) a doplňte do ní naplnění dosavadních zpráv:

```sql
UPDATE ai_message m JOIN ai_conversation c ON c.id = m.conversation_id
	SET m.model = c.model, m.effort = c.effort;
UPDATE ai_message m JOIN ai_conversation c ON c.id = m.conversation_id
	SET m.sender_id = c.identity_id
	WHERE m.author = 'user';
```

(názvy tabulek a sloupců upravte podle entit projektu). Frontend přebuildujte s novou verzí
widgetu (30.5). Konverzace z doby před 0.8 (bez modelu) dostanou při další zprávě novou
session s přepisem.

**Aktualizace na fancyadmin s adt/ai-chat 0.10.** Model a přemýšlení jsou jen u zpráv,
entita konverzace sloupce `model` a `effort` ztratila. Vygenerujte migraci
(`migrations:diff`, smaže je) a doplňte do ní naplnění zpráv bez modelu - běžely na modelu
agenta (`ai.model`), jinak by se konverzace při další zprávě zbytečně přepnula na novou session:

```sql
UPDATE ai_message SET model = 'claude-sonnet-4-6', effort = 'high' WHERE model IS NULL;
```

Pokud projekt už běží na 0.9, je bezpečnější před smazáním sloupců převzít volbu konverzace
(`UPDATE ai_message m JOIN ai_conversation c ON c.id = m.conversation_id SET m.model = c.model,
m.effort = c.effort WHERE m.model IS NULL AND c.model IS NOT NULL`). Poté znovu vygenerujte
anonymizované pohledy a přebuildujte frontend s widgetem v0.10.0.

**Zastavení odpovědi a subagenti (adt/ai-chat 0.11).** Rozepsanou odpověď jde zastavit
tlačítkem Stop (signál `aiCancel!`): worker agenta přeruší, uloží, co stihl, jako přerušenou
odpověď a konverzace pokračuje ve stejné session. Tah už nekončí po pevném počtu dotazů,
ale po nečinnosti (`idleTimeoutSeconds`, výchozí 300 s) nebo po stropu (`maxTurnSeconds`,
výchozí hodina). Se `subagents: true` smí agent delegovat nezávislé části dotazu na své
kopie; widget je ukazuje živě pod vstupem a v odpovědi jako sbalené karty s jejich tabulkami
a grafy. Subagenti stojí víc tokenů.

```neon
fancyadmin:
	ai:
		subagents: true
		turn:                         # parametry AiChatOptions
			idleTimeoutSeconds: 300
			maxTurnSeconds: 3600
			maxToolCalls: 25          # na vlákno (hlavní agent i každý subagent)
```

**Aktualizace na fancyadmin s adt/ai-chat 0.11.** Entita konverzace má nové sloupce
`turn_activity`, `turn_progress`, `turn_cancelled`, entita zprávy `interrupted`. Vygenerujte
migraci (`migrations:diff`), znovu vygenerujte anonymizované pohledy a přebuildujte frontend
s widgetem v0.11.0. `ai.chat.pendingTurnSeconds` se počítá od poslední aktivity workeru -
nechte ho nad `ai.turn.idleTimeoutSeconds`.

**Aktualizace na adt/ai-chat 1.0.** Bez migrace. Tlačítko stažení souboru ze serveru má
vlastní popisek `fcadmin.aiChat.label.download` („Stáhnout"; `exportCsv` zůstává u CSV
tabulky) - projekty, které kvůli tomu přepisovaly `labels.exportCsv`, to můžou smazat.
Projektové nástroje jde psát jako `ADT\AiChat\Tool\Tool` / `ExportTool` a skládat
`CompositeToolExecutor` (soubor ke stažení pak vyřídí `handleAiExport` sám) a tah ve
workeru pustit pod autorem zprávy přes `ChatService::setUserScope()` - viz README
adt/ai-chat. Widget přebuildujte z v1.0.0.

**adt/ai-chat 1.1 - tokeny MCP z knihovny.** Bez migrace (sloupce zůstávají). Ověření tokenu
dělá `McpTokenAuthenticator` z adt/ai-chat (služba `fancyadmin.ai.mcpTokenAuthenticator`),
pravidla vlastníka `AiMcpTokenPolicy` (služba `fancyadmin.ai.mcpTokenPolicy` - přepsáním jde
např. v `runAs()` vlastníka bezstavově přihlásit, když nástroje potřebují přihlášeného
uživatele). `AiMcpTokenTrait` používá `McpTokenTrait`, rozhraní `AiMcpToken` rozšiřuje
`McpToken`. Vlastní API projektu pro jiné AI může ověřovat stejné tokeny přes
`McpTokenAuthenticator::authenticate()` (`McpTokenException` s 401/403).

### 30.4 Anonymizované schéma a read-only uživatel

1. Osobní údaje v entitách projektu označte `#[Anonymize(AnonymizationType::…)]` (traity
   fancyadminu už označené jsou). Neoznačený sloupec AI čte, jak je; `SECRET` a `BANK_ACCOUNT`
   se anonymizují vždy.
2. Vygenerujte pohledy: `php bin/console anonymization:generate-views` (po každé migraci).
3. Založte DB uživatele **jen se `SELECT` na `<databáze>_anon`** — read-only spojení není
   hranice samo o sobě, hranicí jsou práva uživatele:

```sql
CREATE USER 'app_anon'@'%' IDENTIFIED BY '…';
GRANT SELECT ON `app_anon`.* TO 'app_anon'@'%';
```

   Účet umí založit i příkaz: `anonymization:generate-views --grant-user=app_anon --grant-password=…`
   (potřebuje DB uživatele s právem `CREATE USER`/`GRANT`, typicky přes `--host`/`--db-user`).
4. Agenta Managed Agents není potřeba zakládat — první konverzace bez agenta ho založí
   a po změně systémového promptu nebo nástrojů (nový release) ho aktualizuje (otisk
   `fingerprint` na entitě agenta, bez změny se API nevolá). Deploy tak nepotřebuje klíč
   API a chybný klíč jedné instance shodí jen její chat. Ručně (ověření klíče, vynucená
   aktualizace): `php bin/console fancyadmin:ai:provision-agent`. Od adt/ai-chat 0.7 má
   entita agenta sloupec `fingerprint` — projekt potřebuje migraci.

**Tabulky bez pohledu.** Některé tabulky nejde maskovat po sloupcích a v anonymizovaném
schématu nemají co dělat. Rozšíření je proto předá `AnonymizationPolicy` jako vyřazené
(`FancyAdminExtension::AI_DEFAULT_EXCLUDED_ENTITIES`) - pohled nevznikne a existující se při
generování smaže:

| Entita | Proč |
|---|---|
| `ChangeLog` (adt/doctrine-loggable) | JSON se starými i novými hodnotami všech logovaných entit, jména pacientů nevyjímaje |
| `StorageEntity`, `OnetimeToken` (adt/doctrine-authenticator) | čitelný token session / reset hesla = převzetí účtu |
| `AuthLog`, `LoginAttempt` | IP adresy a přihlašovací jména |
| `ai.mcp.tokenClass` | otisky tokenů MCP |

Další entity přidá `ai.excludedEntities: [App\Model\Entities\Něco]`. Když si projekt
registruje `AnonymizationPolicy` sám, musí seznam předat sám.

### 30.5 Frontend

```bash
yarn add adt-ai-chat@github:AppsDevTeam/ai-chat#v1.0.0 marked dompurify chart.js
```

```js
// entry point projektu (např. portal.js) - za app.js FancyAdminu
import '@fancyadmin/js/aiChat';
```

`aiChat.js` připojí widget na boční panel AiPresenteru (i když přijde ajaxem) a po založení
konverzace obnoví grid. Konfiguraci widgetu jde rozšířit přepsáním
`AiPresenterTrait::getAiChatConfig()`, velikost panelu `getAiSidePanelSize()`.

### 30.6 Boční panel bez formuláře

Konverzace využívá `SidePanelControl::setBodyTemplate($file, $params)` — panel vykreslí blok
`body` šablony místo formuláře. Kořenový element bloku musí mít třídu `side-panel-body`
(podle ní se panel otevře), atribut `data-fancyadmin-side-panel-no-dirty` vypne dotaz
„Opravdu zavřít bez uložení?".

### 30.7 MCP server (volitelné)

Stejná anonymizovaná data jako chat jde zpřístupnit i jiným AI agentům — Claude Code, Claude
Desktop a dalším MCP klientům — přes [Model Context Protocol](https://modelcontextprotocol.io).
Jádro (`ADT\AiChat\Mcp\McpServer`, Streamable HTTP bez session) je v adt/ai-chat, fancyadmin
dodává osobní tokeny, jejich správu a endpoint. Klient dostane jen nástroje
`get_database_schema` a `execute_sql` (stejný `ToolHandler`, stejný read-only účet a limit
řádků); každý řetězec výsledku projde `PiiResponseFilter`.

Token patří uživateli a klient pracuje s jeho právy: endpoint (`AiMcpEndpoint`) pustí jen
aktivní identitu, která se smí přihlásit do portálu (`FancyAdmin::canSignIn()`), má resource
`portalBackoffice.ai.mcp` (`AclResourceNameEnum::BACKOFFICE_AI_MCP`) a v režimu
`multiTenant: true` i `fullDataAclResource`. Práva se čtou z rolí identity
(`Identity::isAllowed()`), bez session. V databázi je jen SHA-256 otisk tokenu (`SECRET`),
čitelný token se ukáže jednou po vytvoření.

```php
// app/Model/Entities/AiMcpToken.php
#[ORM\Entity]
#[ORM\Table(name: 'ai_mcp_token')]
class AiMcpToken extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiMcpToken
{
	use \ADT\FancyAdmin\Model\Entities\AiMcpTokenTrait;
}

// query, grid, formulář - jako u ostatních entit
class AiMcpTokenQuery extends BaseQuery implements \ADT\FancyAdmin\Model\Queries\AiMcpTokenQuery
{
	use \ADT\FancyAdmin\Model\Queries\AiMcpTokenQueryTrait;
}
class AiMcpTokenGrid extends BaseGrid implements \ADT\FancyAdmin\UI\Components\Grids\AiMcpToken\AiMcpTokenGrid
{
	use BaseGridTrait;
	use \ADT\FancyAdmin\UI\Components\Grids\AiMcpToken\AiMcpTokenGridTrait;
}
class AiMcpTokenForm extends BaseForm implements \ADT\FancyAdmin\UI\Components\Forms\AiMcpToken\AiMcpTokenForm
{
	use \ADT\FancyAdmin\UI\Components\Forms\AiMcpToken\AiMcpTokenFormTrait;
}

// správa vlastních tokenů (backoffice, za přihlášením)
class AiMcpTokensPresenter extends AuthPresenter
{
	use \ADT\FancyAdmin\UI\Presenters\AiMcpTokens\AiMcpTokensPresenterTrait;

	protected function getAiMcpEndpointUrl(): string
	{
		return $this->link('//:Api:Mcp:default');
	}
}

// endpoint - holý IPresenter, NE AuthPresenter (ten by klienta bez cookie přesměroval na přihlášení)
final class McpPresenter implements \Nette\Application\IPresenter
{
	use \ADT\FancyAdmin\UI\Presenters\Ai\AiMcpPresenterTrait;
}
```

```neon
fancyadmin:
	ai:
		mcp:
			enabled: true
			tokenClass: App\Model\Entities\AiMcpToken
			# serverName: výchozí project
			# instructions: text pro model klienta; výchozí McpServer::DEFAULT_INSTRUCTIONS

services:
	aiMcpTokenQueryFactory:
		implement: App\Model\Queries\Factories\AiMcpTokenQueryFactory   # extends fancyadminovou factory
		factory: App\Model\Queries\AiMcpTokenQuery
		setup:
			- setSecurityUser(@security.user)
	aiMcpTokenGridFactory:
		implement: ADT\FancyAdmin\UI\Components\Grids\AiMcpToken\AiMcpTokenGridFactory
		factory: App\UI\Components\Grids\AiMcpTokenGrid
	aiMcpTokenFormFactory:
		implement: ADT\FancyAdmin\UI\Components\Forms\AiMcpToken\AiMcpTokenFormFactory
		factory: App\UI\Components\Forms\AiMcpTokenForm
```

Routa na endpoint (`$router->addRoute('mcp', 'Api:Mcp:default')`) musí být mimo přihlášení
a CSRF. ACL: resource presenteru správy tokenů + `portalBackoffice.ai.mcp`; kdo má jen první,
dostane 403 (token by stejně nefungoval). Migraci vygenerujte přes `migrations-diff` a pak
přegenerujte anonymizované pohledy.

Na stránku správy tokenů vede tlačítko „Připojit jiné AI (MCP)" v hlavičce AI asistenta —
zobrazí se, když AI presenter vrátí odkaz a uživatel má `portalBackoffice.ai.mcp`:

```php
class AiPresenter extends AuthPresenter
{
	use AiPresenterTrait;

	protected function getAiMcpTokensLink(): ?string
	{
		return $this->link('AiMcpTokens:default');
	}
}
```

Stránka správy tokenů ukazuje adresu MCP serveru a návody v záložkách Claude, ChatGPT a Gemini, vždy pro
aplikaci (web, desktop - jen s `mcpOAuth`, token do nich zadat nejde) a pro příkazovou řádku (Claude Code,
Codex CLI, Antigravity CLI a Gemini CLI; přihlášením s `mcpOAuth`, jinak tokenem). Úvodní text popisuje MCP
AI asistenta - presenter s vlastním MCP serverem ho přepíše v `getAiMcpIntro()` (klíč překladu).

Připojení klienta z Claude Code:

```bash
claude mcp add --transport http <project> https://<host>/mcp --header "Authorization: Bearer <token>"
```

Každé volání nástroje se zaloguje (`ai.logger`, info) s `identityId` a `mcpTokenId`.
Smazání tokenu v gridu ho okamžitě zneplatní.

#### MCP přes OAuth (volitelné)

Konektor claude.ai, Claude Desktop ani další klienti bez vlastní hlavičky token Bearer poslat
neumí. S `mcpOAuth` jim stačí adresa MCP endpointu: endpoint vrátí 401 s odkazem na metadata,
klient se sám zaregistruje, pošle uživatele na souhlasnou stránku administrace (nepřihlášeného
přes přihlášení), uživatel ho povolí a klient dostane token, který si sám obnovuje. Protokol
(OAuth 2.1 pro MCP: RFC 9728, RFC 8414, RFC 7591, PKCE S256, rotace refresh tokenů) je
`OAuthServer` z adt/ai-chat; fancyadmin dodává entity, souhlas a routy. Nezávisí na
`ai.enabled` - jde použít i s vlastním MCP serverem projektu.

```neon
fancyadmin:
	mcpOAuth:
		enabled: true
		resource: Web:Mcp:default     # cíl odkazu na MCP endpoint (nebo absolutní URL)
		# policy: App\Model\McpPolicy  # McpTokenPolicy; výchozí s ai.mcp pravidla AI asistenta, jinak každý přihlášený
		# accessTokenTtl: 3600, refreshTokenTtl: 7776000 (90 dní)
```

Entity projektu (vygenerovat migraci):

```php
#[ORM\Entity]
class AiMcpOAuthClient extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiMcpOAuthClient
{
	use AiMcpOAuthClientTrait;
}

#[ORM\Entity]
class AiMcpOAuthCode extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiMcpOAuthCode
{
	use AiMcpOAuthCodeTrait;
}

// token: navíc AiMcpOAuthToken a AiMcpOAuthTokenTrait (klient a refresh token)
#[ORM\Entity]
class AiMcpToken extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiMcpOAuthToken
{
	use AiMcpTokenTrait;
	use AiMcpOAuthTokenTrait;
}
```

Routy přidá router fancyadminu sám (`getRouteList()`): `/.well-known/oauth-protected-resource[/…]`
a `/.well-known/oauth-authorization-server` na kořeni domény administrace (i když administrace běží
pod cestou), `<administrace>/oauth/authorize` (souhlas, výchozí presenter `Portal:AiMcpAuthorize`
s kartou přihlášení) a `<administrace>/oauth/token|register` (holý presenter `Portal:AiMcpOAuth`).
MCP endpoint musí odpovídat 401 s odkazem na metadata - `AiMcpEndpoint` AI asistenta to dělá
sám, vlastní endpoint projektu vrátí `AiMcpOAuth::unauthorized()`. Připojení je obyčejný řádek
v gridu MCP tokenů (název = jméno klienta, platnost = do kdy jde obnovit); smazání klienta odpojí.
Chyby klienta nebo neregistrovanou adresu pro návrat souhlasná stránka jen ukáže, nepřesměruje.
CSP `form-action` musí přesměrování na klienta po odeslání souhlasu povolit (nebo chybět).

Připojení v claude.ai: Nastavení → Konektory → *Add custom connector*, adresa `https://<host>/mcp`.
V Claude Code: `claude mcp add --transport http <project> https://<host>/mcp` (bez hlavičky,
přihlásí se přes `/mcp` v sezení).

### 30.8 Tajné hodnoty v konfiguraci

Konfigurace typu `secret` (`ConfigurationTypeEnum::TYPE_SECRET`) je pro API klíče a hesla,
která si zadává sám uživatel v Nastavení (např. Anthropic klíč kliniky). Hodnota se ukládá
zašifrovaná přes `SecretCipher` (libsodium secretbox) klíčem `fancyadmin.secretKey`, který
v DB není - DB, zálohy, `change_log` ani pohledy `_anon` ji tedy čitelnou nemají.

- formulář hodnotu nikdy nezobrazí; prázdné pole = ponechat, zaškrtávátko smaže uloženou,
- grid ukazuje jen „nastaveno“ / „—“,
- bez `secretKey` formulář uložení odmítne, `decrypt()` vyhodí výjimku,
- výměna `secretKey` = staré hodnoty nejdou přečíst, je potřeba je zadat znovu.

```php
$value = $configuration->getValue();
$apiKey = SecretCipher::isEncrypted($value) ? $secretCipher->decrypt($value) : null;
```

### 30.9 Pseudonymizace vstupu (volitelné)

Pohledy `_anon` chrání data v databázi, ne to, co uživatel napíše do chatu („Pošli SMS Janě
Novákové, RČ 4848518484"). Pseudonymizace (adt/ai-chat `Pseudonymizer`, README ai-chat
„Input pseudonymization") nahradí osobní údaje v textu kotvami dřív, než text odejde do AI:

- údaj, který patří právě jednomu subjektu (pacient, klient…) → `[PACIENT #123]` - ID není
  osobní údaj, AI ho rovnou použije v SQL i nástrojích,
- ostatní → `[OSOBA_1]`, `[EMAIL_1]`, `[ADRESA_1]`…; hodnota zůstane jen u nás (entita kotev),
  stejná hodnota má v konverzaci stejnou kotvu.

Odpověď AI se uloží se skutečnými údaji, AI má jen kotvy. Nad odpovědí widget ukáže sbalený
blok „Osobní údaje jsme před AI skryli - zobrazit, co AI dostala" s textem, jak ho AI dostala.

Údaje hledají regulární výrazy (RČ, e-mail, telefon, účet, IBAN), LLM detektor (qwen na naší
infrastruktuře - jména v jakémkoli pádě, adresy, data narození, doklady…) a resolver projektu.

```neon
fancyadmin:
	ai:
		pseudonymization:
			enabled: true
			required: true                  # bez kontroly detektorem text do AI neodejde (výchozí)
			pseudonymClass: App\Model\Entities\AiPseudonym
			resolver: @App\Model\Ai\PatientPiiResolver   # nebo třída; volitelný
			subjectAnchor: '[PACIENT #%%s]'  # %s = ID subjektu, v neonu jako %%s
			labels:                         # druh údaje => název kotvy; výchozí česky (AI_PSEUDONYMIZATION_LABELS)
				name: OSOBA
				birth_number: RČ
				email: EMAIL
				# insurance_number, file_number, phone, address, birth_date, bank_account, document_number, other
			# note: poznámka pro AI, co kotvy znamenají (%%1$s = ukázková kotva subjektu); výchozí česky (AI_PSEUDONYMIZATION_NOTE)
			# candidatesNote: řádek pro AI u kotvy, kterou může být víc subjektů (resolver s PiiSubjectCandidates z adt/ai-chat 1.3), %%1$s = kotva, %%2$s = kotvy kandidátů; výchozí česky
			detector:                       # OpenAI-kompatibilní API, POST {url}/v1/chat/completions
				url: %env.AI_URL%
				model: %env.AI_MODEL%
				apiKey: %env.AI_API_KEY%        # hlavička X-Api-Key
				authUser: %env.AI_AUTH_USER%    # volitelně basic auth
				authPassword: %env.AI_AUTH_PASSWORD%
				# timeout: 20
				# systemPrompt: prompt detektoru; výchozí anglický z adt/ai-chat
```

**Entita kotev.** Unikátní index Doctrine z traitu nepřečte, patří na entitu:

```php
#[ORM\Entity]
#[ORM\Table(name: 'ai_pseudonym')]
#[ORM\UniqueConstraint(name: 'uniq_ai_pseudonym_anchor', columns: ['conversation_id', 'anchor'])]
class AiPseudonym extends BaseEntity implements \ADT\FancyAdmin\Model\Entities\AiPseudonym
{
	use \ADT\FancyAdmin\Model\Entities\AiPseudonymTrait;   // anchor VARCHAR(40), value TEXT
}
```

Entitu fancyadmin sám vyřadí z anonymizovaného schématu (30.4) - hodnoty kotev AI nesmí
vidět ani v `_anon`.

**Resolver** (`ADT\AiChat\Pseudonymization\PiiSubjectResolver`) zná subjekty projektu:
`resolve()` vrátí ID jediného subjektu podle údaje (e-mail, RČ, jméno v 1. pádě…), jinak null;
`isReadable()` nechá čitelné např. jméno zaměstnance, které neodpovídá žádnému subjektu;
`findInText()` přidá nálezy z vlastních dat (jména ze skloňování); `label()` vrátí, co uživatel
uvidí místo kotvy subjektu (celé jméno). Příklad dohledání podle e-mailu:

```php
public function resolve(PiiFinding $finding): int|string|null
{
	if ($finding->kind !== PiiFinding::EMAIL) {
		return null;
	}
	$ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM patient WHERE LOWER(email) = LOWER(?) LIMIT 2', [$finding->text]);

	return count($ids) === 1 ? (int) $ids[0] : null;
}
```

Bez resolveru dostane každý údaj obecnou kotvu.

**Povinná kontrola.** S `required: true` zprávu zastaví nenastavený detektor (bez `url`),
jeho výpadek i odpověď bez JSON: do AI nejde nic, nezaloží se žádná kotva a konverzace dostane
chybovou odpověď (`fcadmin.aiChat.error.piiCheckUnavailable`). Kombinace `required: true`
bez `url` je platná - asistent pak na každou zprávu odpoví chybou, dokud detektor nebude
nastavený. Lokálně a v CI, kde detektor není, dejte `required: false`: zbydou regulární výrazy
a resolver. Do logu nejde text uživatele ani odpověď detektoru.

**Audit.** Každá zpráva zapíše do `audit_log` akci `ai_pii_check` (viz 21, Události AI
asistenta) - jen počty nahrazených údajů podle druhu, nikdy hodnoty.

**Přílohy** se nahrávají do Anthropic Files API už ve webovém requestu a pseudonymizace na ně
nedosáhne. Při zapnuté pseudonymizaci jsou proto ve výchozím stavu vypnuté
(`ai.chat.attachments.maxCount: 0`, widget tlačítko příloh schová); výslovné nastavení
projektu má přednost.

**Migrace** (adt/ai-chat 0.8): sloupec `ai_message.sent_content` (`LONGTEXT NULL`; mapuje ho
`AiMessageTrait` vždy, plní se jen při pseudonymizaci) a tabulka entity kotev. Vygenerujte přes
`migrations-diff`.

### 30.10 Nástroje chatu a otevření stránky (`open_page`)

**Nástroje chatu skládá fancyadmin sám** (`fancyadmin.ai.toolExecutor` = `CompositeToolExecutor`):
vestavěné nástroje adt/ai-chat (`fancyadmin.ai.toolHandler`, SQL nad `_anon`, tabulka, graf, CSV)
a **všechny služby typu `ADT\AiChat\Tool\Tool`** - projektový nástroj stačí zaregistrovat jako
službu. ChatService i provisioning agenta ho dostanou autowiringem `ToolExecutor`, agent se po
nasazení aktualizuje sám. `toolHandler` se neautowiruje (MCP server ho dostává jménem a nabízí
dál jen schéma a SQL).

**`open_page`** (`Model\AiChat\Page\OpenPageTool`) otevře uživateli stránku administrace - načte
se za otevřeným chatem (výsledek `{type: navigate}` z adt/ai-chat, rychlá lišta ji natáhne
ajaxem). AI dostane v popisu nástroje seznam stránek a vybírá z výčtu, cestu si vymyslet nemůže:

- **stránky z menu** - položky a podpoložky `NavbarMenuFactory` s odkazem, název je odkaz
  (`CashBook:default`), popisek z menu („Pokladna › Pokladní kniha"). Práva stejně jako v menu
  (ACL resource položky, jinak odvozený z presenteru, a `setCondition()`). Menu se vyhodnocuje
  mimo požadavek (worker fronty), **podmínka položky proto dostane místo presenteru `null`** -
  podmínky, které na presenter sahají, musí `null` snést;
- **stránky záznamů** - služby projektu implementující `Model\AiChat\Page\AiPage`: `getName()`
  (`client`), `getDescription()` (pro AI: co je `id`), `resolve(int $id): ?AiPageTarget` (cíl
  v modulu backoffice, parametry, popisek tlačítka - u osoby kotva `[KLIENT #12]`, ne jméno;
  null = záznam neexistuje nebo ho uživatel nevidí). Právo na presenter cíle
  (`<modul>.<presenter>`) kontroluje nástroj.

Kontrola práv v nástroji je kvůli srozumitelné odpovědi AI - stránka si práva při načtení
kontroluje sama. Konfigurace:

```neon
fancyadmin:
	ai:
		pages:
			menuFactory: App\UI\PortalBackoffice\Presenters\NavbarMenuFactory   # bez něj jen stránky záznamů
			module: PortalBackoffice    # výchozí z defaultBackofficeRoute
```

**Aktualizace.** Projekt, který si skládal vlastní `ToolExecutor` (toolHandler bez autowiringu
+ vlastní kompozit), ho smaže a své nástroje nechá jako služby typu `Tool` - jinak budou
autowirovaní kandidáti na `ToolExecutor` dva. `NavbarMenuItem::isVisible()` /
`NavbarSubmenuItem::isVisible()` berou presenter jako `?Component`.

### 30.11 Skilly, služby jen pro AI, sůl pohledů a log volání API

Co projekt přidává k AI, patří do konfigurace - podtřída `FancyAdminExtension` kvůli tomu
není potřeba:

```neon
fancyadmin:
	ai:
		# skilly (adt/ai-chat): SkillProvider projektu, nástroje list_skills / get_skill přidá fancyadmin
		skillProvider: App\Model\Ai\AiSkillProvider(@nettrine.orm.managers.shared.entityManager)
		# služby, které mají smysl jen se zapnutým AI - stejný zápis jako sekce services
		services:
			- App\Model\Ai\Pages\PatientAiPage           # stránka záznamu pro open_page
			- App\Model\Ai\Api\AiEndpointRegistry         # ToolProvider: nástroje z endpointů API
			- App\Model\Ai\AiChatWorker
		# tajná sůl hashů v pohledech _anon (anonymization:generate-views); prázdná příkaz zastaví
		anonymizationSalt: %env.ANONYMIZATION_SALT_SECRET%
```

Nástroje chatu jsou všechny služby typu `ADT\AiChat\Tool\Tool` a nástroje služeb
`ADT\AiChat\Tool\ToolProvider` (sada nástrojů vzniklá za běhu, např. z endpointů API).

**Log volání API** bez podtříd klientů - v neonu přes `decorator`:

```neon
decorator:
	ADT\AiChat\Client\GuzzleManagedAgentsClient:
		setup:
			- addMiddleware(@App\ApiCallLogger::createMiddleware(anthropic), apiLog)
	ADT\AiChat\Pseudonymization\OpenAiCompatiblePiiDetector:
		setup:
			- addMiddleware(@App\ApiCallLogger::createMiddleware(pii), apiLog)
	ADT\FancyAdmin\Model\WebPush\WebPushSender:
		setup:
			- '$onCall[]' = @App\ApiCallLogger::createListener(webPush)
```

`WebPushSender::$onCall` dostane adresu odběru, HTTP kód (null = spojení selhalo), tělo
odpovědi, chybu a začátek volání (`hrtime(true)`).

ACL resource v konfiguraci (`customerAclResource` …) jde zapsat jako případ enumu projektu
(`App\Model\Entities\Enums\AclResourceNameEnum::CUSTOMER_HOME`). Služba `jsComponents`
fancyadminu se autowiruje jen na vlastní třídu, takže nekoliduje se službou `ADT\Utils\JsComponents`
projektu.

## 31. Font Awesome

Fancyadmin používá **Font Awesome 7 Free** (`@fortawesome/fontawesome-free`, styly *solid*
a *regular*) - není potřeba žádný token ani placená licence. Regular má ve Free jen zlomek
ikon, takže ikony z projektu (menu, rychlá lišta, akce a řazení gridu) se kreslí jako
*solid* a regular je jen tam, kde ho Free má. Projekt, který bunduluje
assety fancyadminu ze zdrojáků přes vlastní Vite, si balíček nainstaluje sám:

```bash
yarn add @fortawesome/fontawesome-free@^7.3.1
```

a zajistí zkopírování webfontů tak, aby ležely na `../webfonts` relativně k výslednému
CSS (stejně jako to dělá `vite.config.mjs` fancyadminu). Cestu k fontům jde přenastavit
proměnnou `$fa-font-path` (má `!default`) při `@use` souboru `_fontawesome.scss`; jméno
zůstalo z verze 6, fancyadmin ji předá proměnné `$font-path` Font Awesome 7.

Co přinesla verze 7 (proti 6):

- **Ikony mají pevnou šířku** (`1.25em`, dřív jen s `fa-fw`), takže ikony pod sebou
  v menu a seznamech lícují samy. Přirozenou šířku glyfu vrátí třída `fa-width-auto`.
- Písmo se jmenuje `Font Awesome 7 Free`. Ikona kreslená v SCSS přes `::before`
  s `content: "\f…"` bere písmo z `var(--fa-family-classic, "Font Awesome 7 Free")`
  (vlastní vlastnost Font Awesome, projekt s Pro ji přepne na svoje písmo). Starší
  `--fa-style-family-classic` je v 7 jen kvůli zpětné kompatibilitě, nepoužívat.
- Ikona dostane kódový bod z vlastnosti `--fa` (`content: var(--fa)`), nastavit ji jde
  i ve vlastním CSS (`.moje-ikona { --fa: "\f00d"; }` na prvku s `fa-solid`).
- Z Free zmizely jen `fa-vector-square` a třídy `fa-sr-only` (místo nich `visually-hidden`
  Bootstrapu); `user-large`, `headphones-simple` a `handshake-simple` jsou teď jen
  aliasy `user`, `headphones` a `handshake`.

### Placené styly (sharp apod.) v projektu

Kódové body ikon jsou napříč styly Font Awesome stejné a prohlížeč stahuje jen fonty,
na které se CSS reálně odkazuje. Projekt s licencí Pro proto může **všechny** ikony
fancyadminu (včetně těch napevno v šablonách, např. `fa-solid fa-xmark`, i ikon kreslených
v SCSS) přepnout na jiný styl pár pravidly - bez zásahu do šablon:

```bash
yarn add @fortawesome/fontawesome-pro@^7
```

```scss
// za importem SCSS fancyadminu
@use '@fortawesome/fontawesome-pro/scss/variables' with ($font-path: '../webfonts');
@use '@fortawesome/fontawesome-pro/scss/sharp-solid';

:root {
	--fa-family-classic: 'Font Awesome 7 Sharp';
}

.fa-solid {
	font-family: 'Font Awesome 7 Sharp';
}
```

Free webfont se pak vůbec nestáhne (jeho `@font-face` zůstane v CSS nevyužitá). Pro
styly s jinou tloušťkou (light, thin…) je potřeba přepsat i tloušťku - obrysový
vzhled všech ikon dá např. Pro *regular* s `.fa-solid { font-family: 'Font Awesome 7 Pro'; --fa-style: 400; }`
(Font Awesome 7 bere `font-weight` z vlastnosti `--fa-style`). Pozor jen
na to, že Pro balíček vyžaduje token pro registr `npm.fontawesome.com` v `.yarnrc.yml`
projektu. Projekt s licencí Pro 6 může zůstat na ní: fancyadmin kreslí třídy a kódové
body z Free 7, písmo Pro 6 se přepne stejně (`'Font Awesome 6 Pro'`, modul Pro 6 se
nastavuje ještě přes `$fa-font-path`); ikony přidané až v 7 v něm ale nejsou.

## Vývoj fancyadminu: testy

- **PHP** (Nette Tester, `tests/*.phpt`): `composer test`.
- **JS** (vitest + jsdom, `tests/js/*.test.js`): `bin/yarn test` (Node z `NODE_VERSION` v `.env`).
  Testy načtou skutečnou Naja a skripty z `assets/js` a odpovědi serveru
  simulují přes `window.fetch`. jsdom nemá layout, takže co závisí na rozměrech (scroll),
  si test emuluje sám. Chování v opravdovém prohlížeči pokrývají akceptační testy projektů
  (např. `AjaxNavigationCest` v adt-dent).
- **CI**: obojí pouští GitHub Actions (`.github/workflows/tests.yml`) u každého pull requestu a po pushi
  do `main`, PHP na 8.4 i 8.5.

---

## 32. E-maily přes frontu

Fronta adt/background-queue je povinná: bez služby `ADT\BackgroundQueue\BackgroundQueue` se kontejner
nesestaví. `MailerTrait::send()` zprávu neodešle v requestu, ale zařadí - výpadek nebo pomalost transportu
request nezdrží ani neshodí a neodeslanou zprávu fronta zkusí znovu. Rozšíření samo:

- zaregistruje callback fronty `sendEmail` (`Mailer::QUEUE_CALLBACK`) na `processSend()` mailer služby,
  která zprávu odešle hned (From, Reply-To, `singleRecipient`), s `clearParametersOnFinish` - zpráva nese
  odkazy na nastavení hesla a kódy,
- přidá `Nette\Mail\Message` a `Nette\Mail\MimePart` do `allowedParameterClasses` fronty (jiné třídy
  z parametrů jobu nevyrobí),
- mailer službě nastaví frontu (`setBackgroundQueue()`),
- zaregistruje callback `sendPasswordRecovery` zapomenutého hesla (sekce 34).

Projekt, který má callback `sendEmail` v `backgroundQueue.callbacks` sám (vlastní `send()` a `processSend()`
Maileru), si odesílání řídí dál sám.

Kdo úlohy zpracovává, volí projekt (README adt/background-queue):

| Zpracování | Prodleva | Kdy |
|---|---|---|
| konzumer nad databází (`Broker\Dbal`) | hned (PostgreSQL), krátký interval (MySQL) | výchozí volba, žádná další služba |
| konzumer nad RabbitMQ (`Broker\PhpAmqpLib`) | hned | projekt, který RabbitMQ má nebo má hodně úloh |
| jen cron `background-queue:process` | až minuta, úloha založená jinou úlohou další běh | bez konzumeru; přihlašovací kódy a obnova hesla na něj čekají |

Cron běží i s konzumerem - vrací do oběhu zaseknuté a ztracené úlohy.

---

## 33. Brzda přihlašování a zamčení účtu (volitelné)

Neúspěšné pokusy o přihlášení počítá a brzdí adt/doctrine-authenticator (≥ 2.22, v jeho README sekce
„Login attempt throttling“). Fancyadmin ho umí nastavit z configu a doplní, co knihovna sama nemá:
cookie zapamatovaného zařízení v přihlašovacím formuláři, e-mail majiteli zamčeného účtu, odemčení
nastavením nového hesla a odblokování ve správě uživatelů.

```neon
fancyadmin:
	loginProtection:
		maxAttempts: 5            # na dvojici (IP, účet)
		window: '-30 minutes'
		maxAccountAttempts: 10    # na účet ze všech adres = zámek účtu
		maxSprayedAccounts: 20
		trustedMultiplier: 4
		trustedPeriod: '-30 days'
		trustedDevice: true
		notifyOnLock: true
```

| Klíč | Výchozí | Co dělá |
|---|---|---|
| `maxAttempts` | `null` | Neúspěšné pokusy na dvojici (IP, účet) v okně. `null` = fancyadmin brzdu autentizátoru nenastavuje a nic dalšího z této sekce neplatí — projekt ji nemá, nebo si `setLoginAttemptProtection()` volá v neonu sám. |
| `window` | `'-30 minutes'` | Klouzavé okno, čas do minulosti pro `DateTimeImmutable::modify()`. |
| `maxAccountAttempts` | `null` (= 2 × `maxAttempts`) | Pokusy na účet ze všech adres dohromady — rotace adres útočníkovi nedá nový rozpočet. Dosažení limitu je **zamčení účtu**: knihovna jednou vyvolá `$onAccountLocked` a zapíše `account_locked` do auth logu. |
| `maxSprayedAccounts` | `null` (vypnuto) | Různé účty, na kterých jedna adresa v okně selhala, navíc k účtům, které se z ní úspěšně přihlašují (password spraying). |
| `trustedMultiplier` | `4` | Násobek limitu (IP, účet) pro adresu, ze které se účet v `trustedPeriod` přihlásil. |
| `trustedPeriod` | `'-30 days'` | Jak dlouho si knihovna pamatuje adresu a zařízení úspěšného přihlášení; zároveň životnost cookie zařízení. |
| `trustedDevice` | `true` | Cookie zapamatovaného zařízení (níže). |
| `notifyOnLock` | `true` | E-mail majiteli zamčeného účtu s odkazem na nové heslo (níže). |

Doporučené hodnoty jsou v ukázce: zámek účtu nejpozději po 10 pokusech s oknem 30 minut odpovídá
PCI DSS 4.0 8.3.4 (s výhradou klouzavého okna, sekce 28) a ASVS 6.3.1. `maxSprayedAccounts` stačí
zapnout tam, kde se přihlašuje hodně účtů z jedné sdílené adresy (provozovna, kancelář) — rozpočet
takové adresy roste s počtem účtů, které se z ní úspěšně přihlašují.

Rozšíření přidá `setLoginAttemptProtection()` do setupu autentizátoru až v `beforeCompile()`, tedy za
setup z neonu projektu. Projekt, který brzdu nastavoval sám, své volání z neonu odebere — platila by
hodnota z configu fancyadminu.

**Migrace:** adt/doctrine-authenticator 2.22 přidává do tabulky `login_attempt` sloupce `device`
(zařízení úspěšného přihlášení) a `lockKey` (unikátní, zamčení účtu se díky němu ohlásí jen jednou).
Projekt si po aktualizaci vygeneruje migraci (`migrations:diff`) a spustí ji před nasazením.

### Zapamatované zařízení (`trustedDevice`)

Zámek účtu ze všech adres by jinak dovolil komukoli, kdo zná e-mail, zamknout majitele i na jeho
vlastním počítači (cílený DoS, ASVS 6.1.1 „prevent malicious account lockout“). Proto:

- Prohlížeč, ze kterého se účet už heslem přihlásil, nese cookie `fancyadmin_device` s náhodnou
  hodnotou (256 bitů). Přihlašovací formulář ji pošle do `authenticate()` i do `getLoginThrottleStatus()`
  jako `$metadata['trustedDevice']` a knihovna takovému zařízení zámek účtu nepočítá — platí pro něj
  jen limit (IP, účet). Útočník cookie nemá a neuhodne ji.
- Do metadat jde jen **SHA-256 hash** hodnoty z cookie: knihovna metadata přihlášení ukládá k session
  a do auth logu, a hodnota z cookie by z nich šla použít k obejití brzdy. Samotná hodnota se nikam
  nezapisuje ani neloguje.
- Cookie je `HttpOnly`, `Secure`, `SameSite=Lax`, jen pro host (bez domény) a žije `trustedPeriod`. Nastaví
  se (nebo obnoví se stejnou hodnotou) po každém ověření hesla, i když po něm následuje druhý faktor —
  knihovna si zařízení zapamatovala už v `authenticate()`. Hodnota, která nevypadá jako naše, se nahradí
  novou.
- Totéž dělá knihovna s adresou: ze známé adresy zámek účtu neplatí a limit (IP, účet) se násobí
  `trustedMultiplier`.

Přihlášení klíčem (passkey) a jednorázovým odkazem neověřuje heslo, zařízení si proto nezapamatuje.
Zámek účtu se na ně ale nevztahuje — klíč je pro zamčeného majitele další cesta dovnitř.

### E-mail o zamčení (`notifyOnLock`)

`AccountLockedNotifier` visí na `$onAccountLocked` autentizátoru. Najde identitu přes
`Authenticator::findIdentity()` (s kontextem přihlášení) a aktivní identitě s e-mailem pošle
`Mailer::sendAccountLockedMail()` (šablona `accountLocked.latte`, překlady `fcadmin.mailer.accountLocked`):
přihlášení je dočasně zablokované po opakovaných pokusech z neznámého zařízení, na známých zařízeních
se přihlásí dál, pokud to nebyl on, nemusí nic dělat, a účet odemkne hned nastavením nového hesla.
Odkaz je jednorázový token na `:Portal:Sign:newPassword` s platností `OnetimeToken::PASSWORD_RECOVERY_VALID_FOR`.

- Na neexistující nebo neaktivní účet a na účet, který se přihlašuje přes Keycloak, se nic neposílá
  a přihlašovací odpověď je stejná. Identita s SSO vazbou, která se přihlašuje heslem (deaktivovaná
  instance, žádná role s `needsSso`), e-mail dostane.
- Token se zakládá bez limitu na IP — požadavek, ve kterém k zamčení dojde, je útočníkův.
- Chyba při odeslání jde do logu (Tracy) a přihlášení neshodí.
- E-mail se odesílá přes frontu (sekce 32), mimo request, ve kterém se účet zamkl.
- Projekt s vlastní implementací `Mailer` bez `MailerTrait` metodu `sendAccountLockedMail()` doplní.
  Text e-mailu přepíše vlastní šablonou `accountLocked.latte` v adresáři `templates/` vedle maileru projektu.

### Odemčení novým heslem a správcem

- `NewPasswordFormTrait` (odkaz z e-mailu o zamčení, zapomenuté heslo, odkaz od správce)
  a `ChangePasswordFormTrait` po uložení hesla volají `unlockAccount()` — knihovna smaže neúspěšné
  pokusy účtu ze všech adres (značky známých adres a zařízení zůstanou) a zapíše `account_unlocked`
  do auth logu. Majitel schránky se tak dostane dovnitř hned, i z nového zařízení; útočník bez
  schránky ne. Volá se i bez `loginProtection`.
- Správa uživatelů (`IdentityGridTrait`, trait `UnlockAccount`) má s `loginProtection` sloupec
  „Přihlášení“ se štítkem Zablokované (`isAccountLocked()`, jeden dotaz na řádek) a u zamčené identity
  akci Odblokovat. Oprávnění je stejné jako u akce Nové heslo — kdo smí do presenteru správy uživatelů.
  Se zapnutým `auditAdminActions` jde odblokování do `audit_log` jako `account_unlock` (sekce 21).

Trvalý zámek žádný není: všechny čítače jsou klouzavá okna a úspěšné přihlášení smaže neúspěšné
pokusy účtu.

---

## 34. Zapomenuté heslo

Formulář (`LostPasswordFormTrait`) na každý e-mail odpoví stejně: „Pokud u nás máte účet, poslali jsme vám
e-mail s dalším postupem.“ Co přijde, rozhoduje `PasswordRecovery`:

| Účet | E-mail |
|---|---|
| s přístupem do aplikace | odkaz na nové heslo s dobou platnosti (`passwordRecovery.latte`) |
| bez přístupu (neaktivní, bez role nebo účtu) | vysvětlení bez odkazu (`noAccess.latte`, `sendNoAccessMail()`) |
| spravovaný Keycloakem | e-mail z Keycloaku |
| neexistuje | nic |

O přístupu rozhoduje `AuthenticatorTrait::canSignInWithToken()`, tedy stejná kontrola (`isIdentityActive()`
a `validateIdentity()` projektu) jako po kliknutí na odkaz. Autentizátor bez tohoto traitu pošle odkaz vždy.

Požadavek účet nehledá, jen zařadí úlohu `sendPasswordRecovery` - doba odpovědi tak neprozradí, jestli účet
existuje (ASVS 6.3.8). Úloha nese e-mail, IP, jazyk a adresu požadavku; konzumer z nich obnoví jazyk, odkazy
(`Mailer::setLinkReferenceUrl()`) a limit tokenů na IP. Projekt, který frontu zpracovává jen cronem, pošle e-mail
až po dvou bězích - nejdřív úloha, pak samotná zpráva.

Žádostí je nejvýš 5 na e-mail a 20 na IP za 15 minut, počítají se i na neexistující účty. Nad limit formulář
odpoví stejně, jen se nic neodešle.

Projekt s vlastní implementací `Mailer` bez `MailerTrait` doplní metody `sendNoAccessMail()`
a `setLinkReferenceUrl()`. Vlastní šablona `passwordRecovery.latte` dostává dobu platnosti v `$validHours`.

## 35. Fotky (volitelné)

`fancyadmin.images.enabled`: fotka se nahraje v originální kvalitě (HEIC na JPEG, nad `maxEdge` zmenšená, otočení
z EXIF do pixelů) a web i administrace ukazují jen její WebP náhledy pro místa z `fancyadmin.images.places`, 1× a 2×
(`<img src={$file|thumbnail:team} srcset={$file|thumbnailSrcset:team} style={$file|thumbnailFocus}>`). Náhled vznikne
po uložení ve formuláři (`ImageFieldsTrait`, místa z `#[Thumbnails]` u vlastnosti entity, galerie přes frontu), při
prvním požadavku (presenter `Portal:Thumbnail`, routa projektu) nebo příkazem `fancyadmin:images:warm`; se smazaným
souborem zmizí i jeho náhledy. Varianty šířek pro srcset s `w` a API (`images.widths`, `Thumbnails::widthSrcset()`,
rozměry fotky `dimensions()`), bod ořezu (`FileImageFocusTrait`), sloupec gridu (`ImageColumn`), obrázky z editoru,
úložiště (disk, S3) a přechod z vlastního řešení: [docs/images.md](docs/images.md). Potřebuje `ext-imagick`.
