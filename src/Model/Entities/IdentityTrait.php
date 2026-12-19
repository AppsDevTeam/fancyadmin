<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model\Entities;

use ADT\DoctrineAnonymization\AnonymizationType;
use ADT\DoctrineAnonymization\Attributes\Anonymize;
use ADT\DoctrineAnonymization\Attributes\Description;
use ADT\FancyAdmin\Model\Entities\Traits\CreatedAt;
use ADT\FancyAdmin\Model\Entities\Traits\CreatedByNullable;
use ADT\FancyAdmin\Model\Entities\Traits\IsActive;
use ADT\FancyAdmin\Model\Entities\Traits\UpdatedAt;
use ADT\FancyAdmin\Model\Entities\Traits\UpdatedBy;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping\InverseJoinColumn;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToMany;
use ADT\DoctrineLoggable\Attributes\LoggableProperty;
use ADT\FancyAdmin\Model\Attributes\AuditedValue;
use Nette\Security\Passwords;
use Nette\Security\Resource;

trait IdentityTrait
{
	use CreatedAt;
	use UpdatedAt;
	use CreatedByNullable;
	use UpdatedBy;
	use IsActive;
	use \ADT\DoctrineAuthenticator\OTP\IdentityTrait;

	abstract public function getId();

	#[ORM\Column(nullable: true)]
	#[LoggableProperty]
	#[Anonymize(AnonymizationType::FIRST_NAME)]
	#[Description('First name of the user.')]
	protected ?string $firstName = null;

	#[ORM\Column(nullable: true)]
	#[LoggableProperty]
	#[Anonymize(AnonymizationType::LAST_NAME)]
	#[Description('Last name of the user.')]
	protected ?string $lastName = null;

	#[ORM\Column(nullable:true)]
	#[LoggableProperty]
	#[AuditedValue]
	#[Anonymize(AnonymizationType::EMAIL)]
	#[Description('E-mail of the user, also used to sign in.')]
	protected ?string $email = null;

	#[ORM\Column(nullable: true)]
	#[LoggableProperty]
	#[AuditedValue]
	#[Anonymize(AnonymizationType::FREE_TEXT)]
	#[Description('Login name of the user (often an e-mail).')]
	protected ?string $username = null;

	#[ORM\Column(nullable: true)]
	#[LoggableProperty]
	protected ?string $context = null;

	#[ORM\Column(nullable:true)]
	#[LoggableProperty]
	#[Anonymize(AnonymizationType::PHONE)]
	#[Description('Phone number of the user.')]
	protected ?string $phoneNumber = null;

	/**
	 * Loguje se ZMENA, ne hodnota. S hodnotou by change_log drzel historii hashu
	 * vcetne davno neplatnych hesel - pri uniku dumpu material na offline lamani.
	 * Atribut ale vynechat nejde: pak by se zmena hesla nezalogovala vubec a prave
	 * ta je ta informace, o kterou jde.
	 */
	#[ORM\Column(nullable: true)]
	#[LoggableProperty(withValue: false)]
	#[Anonymize(AnonymizationType::SECRET)]
	#[Description('Password hash.')]
	protected ?string $password = null;

	#[ORM\OneToMany(targetEntity: 'Profile', mappedBy: 'identity', cascade: ["persist", "remove"], orphanRemoval: true)]
	protected Collection $profiles;

	#[ORM\ManyToOne(targetEntity: 'Account')]
	#[JoinColumn(nullable: true)]
	protected ?Account $selectedAccount = null;

	#[ORM\ManyToOne(targetEntity: 'Sso')]
	#[JoinColumn(nullable: true)]
	#[LoggableProperty]
	#[AuditedValue]
	protected ?Sso $sso = null;

	/**
	 * Hodnota claimu `sub` z SSO — stabilní identifikátor uživatele u poskytovatele identity.
	 *
	 * Slouží k párování při přihlášení. Proti e-mailu je odolnější: e-mail je měnitelný na
	 * obou stranách a jakmile se rozejdou, uživatel ztratí přístup.
	 *
	 * Nullable, protože uživatel nemusí přes SSO chodit vůbec. Unikátní záměrně globálně,
	 * ne jen v rámci jedné SSO instance — dohledání podle `sub` se tím obejde bez filtru na
	 * instanci a případná kolize mezi dvěma poskytovateli skončí hlasitě na constraintu,
	 * místo aby tiše přihlásila k cizímu účtu.
	 */
	#[ORM\Column(unique: true, nullable: true)]
	#[LoggableProperty]
	#[AuditedValue]
	#[Anonymize(AnonymizationType::SECRET)]
	#[Description('Subject (user id) of the identity in the external SSO provider.')]
	protected ?string $ssoSub = null;

	#[ManyToMany(targetEntity: 'AclRole')]
	#[JoinColumn(onDelete: "CASCADE")]
	#[InverseJoinColumn(onDelete: "RESTRICT")]
	#[LoggableProperty]
	#[AuditedValue]
	protected Collection $roles;

	#[ORM\Column(nullable: true)]
	#[LoggableProperty]
	#[AuditedValue]
	protected ?DateTimeImmutable $anonymizedAt = null;

	#[ORM\ManyToOne(targetEntity: 'Identity')]
	#[JoinColumn(nullable: true)]
	#[LoggableProperty]
	#[AuditedValue]
	protected ?Identity $anonymizedBy = null;

	/**
	 * Posledni uspesne prihlaseni. Razitkuje ho LastLoginSubscriber z autentizacni
	 * udalosti, ne prihlasovaci kod - cest dovnitr ma projekt vic (administrace,
	 * mobilni aplikace, odkaz s jednorazovym tokenem, SSO) a kazda by na to musela
	 * myslet zvlast.
	 *
	 * Je to podklad pro revizi neaktivnich uctu. Auditni stopu prihlasovani
	 * nenahrazuje - ta drzi kazdou udalost zvlast v audit_log, tohle je posledni.
	 *
	 * Zamerne bez #[LoggableProperty] a #[AuditedValue]: razitko se meni pri kazdem
	 * prihlaseni a do historie zmen ani do auditu nepatri, ten uz tu udalost ma.
	 */
	#[ORM\Column(nullable: true)]
	protected ?DateTimeImmutable $lastLoginAt = null;

	protected string $authToken;

	public function __construct()
	{
		$this->profiles = new ArrayCollection();
		$this->roles = new ArrayCollection();
	}

	public function getPassword(): ?string
	{
		return $this->password;
	}

	public function setPassword(?string $password): static
	{
		if ($password) {
			$this->password = new Passwords()->hash($password);			
		}
		return $this;
	}

	public function getFirstName(): ?string
	{
		return $this->firstName;
	}

	public function setFirstName(?string $firstName): static
	{
		$this->firstName = $firstName;
		return $this;
	}

	public function getLastName(): ?string
	{
		return $this->lastName;
	}

	public function setLastName(?string $lastName): static
	{
		$this->lastName = $lastName;
		return $this;
	}

	public function getEmail(): ?string
	{
		return $this->email;
	}

	/**
	 * Uklada se oriznuty a malymi pismeny - prihlaseni a hledani podle e-mailu velikost pismen
	 * ignoruje i na databazi, ktera ji jinak rozlisuje (PostgreSQL).
	 */
	public function setEmail(?string $email): static
	{
		$this->email = $email === null ? null : mb_strtolower(trim($email));
		return $this;
	}

	public function getSsoSub(): ?string
	{
		return $this->ssoSub;
	}

	public function setSsoSub(?string $ssoSub): static
	{
		$this->ssoSub = $ssoSub;
		return $this;
	}

	public function getPhoneNumber(): ?string
	{
		return $this->phoneNumber;
	}

	public function setPhoneNumber(?string $phoneNumber): static
	{
		$this->phoneNumber = $phoneNumber;
		return $this;
	}

	public function getFullName(): string
	{
		$fullName = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));
		return $fullName !== '' ? $fullName : ($this->username ?? '');
	}

	public function getAuthObjectId(): string
	{
		return (string) $this->getId();
	}

	public function getAuthToken(): string
	{
		return $this->authToken;
	}

	public function setAuthToken(string $token): void
	{
		$this->authToken = $token;
	}

	public function isAllowed(string|Resource $aclResource): bool
	{
		return array_any($this->getRoles(), fn(AclRole $_role) => $_role->getIsAdmin() || $_role->isAllowed($aclResource));
	}

	public function isAdmin(): bool
	{
		return array_any($this->getRoles(), fn(AclRole $role) => $role->getIsAdmin());
	}

	public function getAuthMetadata(): array
	{
		return [];
	}

	public function setAuthMetadata(array $metadata): void
	{
	}

	public function getProfiles(): array
	{
		return $this->profiles->toArray();
	}

	public function getContext(): ?string
	{
		return $this->context;
	}

	public function setContext(?string $context): static
	{
		$this->context = $context;
		return $this;
	}

	public function addProfile(Profile $profile): static
	{
		if ($this->profiles->contains($profile)) {
			return $this;
		}
		$this->profiles->add($profile);
		$profile->setIdentity($this);
		return $this;
	}

	public function getUsername(): ?string
	{
		return $this->username;
	}

	public function setUsername(?string $username): static
	{
		$this->username = $username;
		return $this;
	}

	public function getSelectedAccount(): ?Account
	{
		return $this->selectedAccount;
	}

	public function setSelectedAccount(?Account $selectedAccount): static
	{
		$this->selectedAccount = $selectedAccount;
		return $this;
	}

	public function getSso(): ?Sso
	{
		return $this->sso;
	}

	public function setSso(?Sso $sso): static
	{
		$this->sso = $sso;
		return $this;
	}

	public function getProfile(): ?Profile
	{
		return $this->getProfileForAccount($this->getSelectedAccount());
	}

	/**
	 * Profil k uctu, pripadne k nadrazenemu uctu - majitel holdingu ma profil jen na nem.
	 */
	public function getProfileForAccount(?Account $account): ?Profile
	{
		foreach ($this->getProfiles() as $_profile) {
			if ($_profile->getAccount() === $account) {
				return $_profile;
			}
		}
		if ($account?->getParent()) {
			foreach ($this->getProfiles() as $_profile) {
				if ($_profile->getAccount() === $account->getParent()) {
					return $_profile;
				}
			}
		}
		return null;
	}

	public function getGravatar(string $d = 'mp'): string
	{
		return 'https://www.gravatar.com/avatar/' . hash("sha256", strtolower(trim($this->getEmail()))) . '?s=90&d=' . urlencode($d);
	}

	public function getAccounts(): array
	{
		$accounts = [];
		foreach ($this->getProfiles() as $_profile) {
			$accounts[] = $_profile->getAccount();
		}
		return $accounts;
	}

	public function getSubaccounts(): array
	{
		$subaccounts = [];
		foreach ($this->getAccounts() as $_account) {
			$subaccounts = array_merge($subaccounts, $_account->getSubaccounts());
		}
		return $subaccounts;
	}

	/**
	 * Ucty, ke kterym ma identita aktivni profil. Na rozdil od getAccounts(), ktera vraci
	 * ucty ze vsech profilu - i tech, ve kterych byl uzivatel deaktivovan.
	 */
	public function getActiveAccounts(): array
	{
		$accounts = [];
		foreach ($this->getProfiles() as $_profile) {
			if ($this->isProfileUsable($_profile)) {
				$accounts[] = $_profile->getAccount();
			}
		}
		return $accounts;
	}

	/**
	 * Dava profil prava a pristup k uctu? Vychozi: jen aktivni profil - deaktivace plati hned.
	 *
	 * Jedine misto, ze ktereho vychazi getRoles(), getActiveAccounts() (a tim bezpecnostni filtr)
	 * i FancyAdmin::hasAccessToAccount(). Projekt, ktery potrebuje nechat neco dobehnout (napr.
	 * smenu pokladny prihlasene zarizenim), si metodu prepise - nemusi prepisovat vsechna mista.
	 */
	public function isProfileUsable(Profile $profile): bool
	{
		return $profile->getIsActive();
	}

	/**
	 * Subucty uctu s aktivnim profilem - majitel holdingu ma profil jen na nadrazenem uctu.
	 */
	public function getActiveSubaccounts(): array
	{
		$subaccounts = [];
		foreach ($this->getActiveAccounts() as $_account) {
			$subaccounts = array_merge($subaccounts, $_account->getSubaccounts());
		}
		return $subaccounts;
	}

	/**
	 * Role identity a jejiho profilu na vybranem uctu - jen aktivniho profilu. Deaktivovany
	 * profil prava nedava: jinak by stacilo vybrat ucet v adrese (/<ucet>/...) a ACL
	 * i FancyAdmin::canSignIn() by uzivatele pustily na ucet, ze ktereho byl vyrazen.
	 *
	 * Profil se bere z getProfile(), ktery si projekt muze prepsat (napr. profil podle
	 * prihlaseneho zarizeni) - kontrola aktivity plati i pro nej.
	 */
	public function getRoles(): array
	{
		$profile = $this->getProfile();

		return array_merge($this->roles->toArray(), $profile && $this->isProfileUsable($profile) ? $profile->getRoles() : []);
	}

	public function getOwnRoles(): array
	{
		return $this->roles->toArray();
	}

	/**
	 * Role ze všech profilů, ne jen z aktuálního jako getRoles().
	 */
	public function getRoleNames(): string
	{
		$roles = [];
		foreach ($this->getProfiles() as $profile) {
			foreach ($profile->getRoles() as $role) {
				$roles[$role->getId()] = $role->getName();
			}
		}
		foreach ($this->roles as $role) {
			$roles[$role->getId()] = $role->getName();
		}
		return implode(', ', $roles);
	}

	public function getAccountNames(): string
	{
		return implode(', ', array_map(fn(Account $account) => $account->getName(), $this->getAccounts()));
	}

	public function addRole(AclRole $role): static
	{
		if ($this->roles->contains($role)) {
			return $this;
		}
		$this->roles->add($role);
		return $this;
	}

	public function getLastLoginAt(): ?DateTimeImmutable
	{
		return $this->lastLoginAt;
	}

	public function setLastLoginAt(?DateTimeImmutable $lastLoginAt): static
	{
		$this->lastLoginAt = $lastLoginAt;
		return $this;
	}

	public function getAnonymizedAt(): ?DateTimeImmutable
	{
		return $this->anonymizedAt;
	}

	public function setAnonymizedAt(?DateTimeImmutable $anonymizedAt): static
	{
		$this->anonymizedAt = $anonymizedAt;
		return $this;
	}

	public function getAnonymizedBy(): ?Identity
	{
		return $this->anonymizedBy;
	}

	public function setAnonymizedBy(?Identity $anonymizedBy): static
	{
		$this->anonymizedBy = $anonymizedBy;
		return $this;
	}

	public function getIdentity(): Identity
	{
		return $this;
	}

}
