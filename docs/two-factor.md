# Tweestapsverificatie (2FA)

Een gebruiker (`User`) of super-admin (`SuperAdminUser`) heeft hoogstens één methode: een authenticator-app (TOTP) of een
code per mail.

| Tabel | Entity | Inhoud |
|-------|--------|--------|
| `two_factor_method_types` | `TwoFactorMethodType` | De soorten methode: `cid` `totp` en `email`, met een `name`. |
| `two_factor_user_settings` | `TwoFactorUserSetting` | De instelling van een account (bevestigd of nog in opzet): welke methode (FK naar `two_factor_method_types`) en bij TOTP het versleutelde secret. |
| `two_factor_backup_codes` | `TwoFactorBackupCode` | De backup-codes van een instelling, één rij per code (`code_hash`, `used_at`). Weg met de instelling (`ON DELETE CASCADE`). |
| `two_factor_codes` | `TwoFactorCode` | De verstuurde mailcodes, als gehashte waarden. |

De soorten komen uit de master data van de module Auth (`src/Auth/.config/master_data/default.php`,
`bundle:master-data:load`) en worden op `cid` gematcht; de migratie zet ze er ook in, zodat ze er na het migreren al
staan. Het enum `Auth\Enum\TwoFactorMethodType` blijft de bron van de cids en is wat de services en de API gebruiken;
`TwoFactorUserSetting::getMethod()` geeft het enum, `getMethodType()` de rij. Opzoeken:
`TwoFactorUserSettingRepository::findSettingOf()`, `TwoFactorSetupService::findConfirmedSettingOf()`.

### Backup-codes

Bij het bevestigen van een methode krijgt het account 8 backup-codes (`xxxxx-xxxxx`, 10 hexadecimale tekens), eenmalig
getoond. Opgeslagen wordt alleen een keyed hash (`CredentialEncryptor::keyedHash()`, context `two_factor_backup_code`),
geen bcrypt. Een code controleren is één query op de hash; verbruiken is
`UPDATE two_factor_backup_codes SET used_at = :now WHERE id = :id AND used_at IS NULL`: 0 rijen is ongeldig, dus van
gelijktijdige verzoeken met dezelfde code slaagt er maar één. Er wordt geen entity geladen of gewijzigd, zodat een latere
flush niets terugschrijft. Hoofdletters, spaties en streepjes in de invoer tellen niet. Nieuwe codes maken
(`TwoFactorBackupCodeService::replaceBackupCodesOf()`) vervangt alle codes, gebruikt of niet.

## Modus per gebruikerstype

Een project kent gebruikerstypen en geeft elk een modus (`project_template.two_factor`):

```yaml
project_template:
    two_factor:
        issuer: 'Mijn App'            # naam in de authenticator-app (standaard 'App')
        methods: [totp, email]        # wat ingesteld kan worden; standaard beide, minstens één
        user_types:                   # sleutel: a-z, daarna hoogstens 19 van a-z, 0-9, _
            default: { mode: optional }
            member: { mode: required, methods: [email] }   # methods: optioneel, in plaats van die hierboven
        verify_limit:                 # pogingen op een tweede factor per account
            limit: 5
            interval: '5 minutes'
        email_code:
            length: 6                 # 6 tot en met 9 cijfers
            valid_minutes: 10
            max_attempts: 5           # pogingen per code
            resend_after_seconds: 60  # minimale tijd na een code die nog bruikbaar is (niet bij inloggen)
            max_per_hour: 5           # codes per account per uur, ook gebruikte en verlopen
```

Zonder config bestaat er één type `default` met modus `optional`, met beide methodes; de `email_code`- en
`verify_limit`-waarden hierboven zijn de standaard.

| Modus | Inloggen | Instellen |
|-------|----------|-----------|
| `off` | Altijd klaar na het wachtwoord, ook als er een methode is opgeslagen. | Geweigerd (403). |
| `optional` | Vraagt een code als er een bevestigde methode is. | Vrijwillig, via `/api/profile/2fa/*`. |
| `required` | Zonder bevestigde methode eerst verplicht instellen (`twoFactorSetupRequired`). | Verplicht bij inloggen en registreren. |

Een type op `off` zetten schakelt 2FA van bestaande gebruikers stilzwijgend uit: hun methode blijft staan maar telt niet.

Bij modus `required` geeft `JwtRefreshListener` geen nieuw token (`X-Auth-Token`) aan een account zonder bevestigde
methode, bijvoorbeeld na `disable` of `bundle:two-factor:reset`. Het lopende token wordt niet ingetrokken maar loopt
gewoon af; de volgende login vraagt eerst een methode in te stellen. Een gebruikerstype dat niet in de config staat
krijgt ook geen nieuw token.

## Methodes per project en per gebruikerstype

`methods` zegt welke methodes een account kan instellen: `totp`, `email` of beide (standaard). Een gebruikerstype kan
met een eigen `methods` die lijst vervangen; zonder (of leeg) geldt die van het project. Een lege lijst in de config
geeft een fout bij het bouwen van de container. Vragen: `TwoFactorPolicyService::methodsFor()` en `allowsMethodFor()`.

- Instellen van een methode die niet mag, geeft `TwoFactorMethodNotAllowedException`: 403 op `/api/auth/2fa/setup`,
  `/api/profile/2fa/setup` en `/api/profile/2fa/email/setup` (`This two-factor method is not available for this
  account`). Die controle komt vóór "al ingeschakeld".
- `methods` in het antwoord van login en register (`twoFactorSetupRequired`) noemt alleen de toegestane methodes; de
  mailmethode alleen als het account een mailadres heeft.
- **Een methode die al bevestigd was en daarna uit de config gaat, blijft werken bij inloggen** (en bij `disable`); hij
  kan alleen niet opnieuw ingesteld worden. Wie hem kwijt wil, zet 2FA uit of laat hem resetten; daarna kiest het
  account een toegestane methode.
- Let op bij `required`: een type met alleen `email` en een account zonder mailadres krijgt `methods: []` en kan niet
  inloggen.

## Pogingen: `verify_limit`

Elke poging op een tweede factor telt per account (`TwoFactorAttemptLimiterService`, symfony/rate-limiter, sliding
window): een TOTP-code, een mailcode en een backup-code, op `/api/auth/2fa/verify` en `/api/profile/2fa/disable` samen
(en straks bij het bevestigen van een actie). Standaard 5 per 5 minuten. Daarna geeft elke poging, ook met de goede
code, `429` met `Retry-After` en `{error: 'Too many attempts, try again later', retryAfter}`; de code wordt dan niet
bekeken en een backup-code gaat niet op. De telling is per account, niet per challenge: opnieuw inloggen geeft geen
nieuwe pogingen. Een goede code zet de telling op nul. Een challenge die niet klopt telt niet (die is getekend).
Bevestigen van het instellen (`setup/confirm`, `enable`) telt niet mee: de mailcode heeft daar zijn eigen
`max_attempts`, en een TOTP-code raden bij het instellen levert niets op.

De tellingen staan in de applicatiecache (`cache.app`); met Redis delen alle servers ze. Zonder lock kunnen gelijktijdige
verzoeken samen iets over de grens gaan.

## De resolver

`TwoFactorUserTypeResolverInterface::resolveUserTypeOf(TwoFactorSubject)` zegt bij welk type een account hoort. De
standaard (`DefaultTwoFactorUserTypeResolver`) geeft `default` aan iedereen. Een project met meer typen maakt een eigen
implementatie en zet die als alias in `services.yaml`. Een sleutel die niet in de config staat geeft
`UnknownTwoFactorUserTypeException`.

## De mail met de code

De mail komt uit `TwoFactorCodeMailRendererInterface::render(subject, code, validMinutes)`. De bundle levert
`DefaultTwoFactorCodeMailRenderer`; een project met eigen tekst of huisstijl zet de interface als alias naar de eigen
renderer. De renderer wordt ook aangeroepen met een masker (`••••••`) in plaats van de code: dat is de tekst die in de
`mails`-tabel komt. Toon de code dus alleen waar hij is meegegeven en zet hem nooit in het onderwerp.

De mail gaat via `MailService::sendNow()`: direct, niet via de queue, omdat een code die minuten wacht niets meer
waard is. `sendNow()` verstuurt via de transports zelf (`mailer.transports`), niet via `MailerInterface`; ook een
project dat `Symfony\Component\Mailer\Messenger\SendEmailMessage` naar een async transport routeert, zet de code dus
niet in `messenger_messages`, en een mail die niet weg kan geeft meteen een 503 (bij inloggen niet: zie hieronder). De code staat nergens leesbaar: niet
in een log, niet in `mails`, niet in de queue. Een ongeldig adres slaat geen mail op (en geeft net als een transportfout
`TwoFactorCodeNotSentException`); elke andere fout bij het versturen zet de mail op `failed`, nooit blijft er een op
`pending` staan.

## Routes

Challenges zijn getekende, kortlevende tokens (300 s voor inloggen, 900 s voor instellen).

Publiek (de consumer maakt ze open in de eigen `security.yaml`; zie `tests/App/config/packages/security.yaml`):

| Route | Doel |
|-------|------|
| `POST /api/auth/login` | Wachtwoord. Antwoord: `{token, user}`, of `{twoFactorRequired, method, challenge[, codeSent]}`, of `{twoFactorSetupRequired, challenge, methods}`. |
| `POST /api/auth/register` | Als login. Bij modus `required` geen token maar `201 {twoFactorSetupRequired, challenge, methods}`. |
| `POST /api/auth/2fa/verify` | `{challenge, code}`: een TOTP-code, een mailcode of een backup-code. Antwoord als een geslaagde login. |
| `POST /api/auth/2fa/resend` | `{challenge}` van een login: stuurt een nieuwe mailcode (204). Een setup-challenge wordt geweigerd (401). |
| `POST /api/auth/2fa/setup` | `{challenge, method: totp\|email}`: start het instellen. TOTP geeft `{method, secret, otpauthUri}`, mail `{method}`. Een nieuwe setup-code per mail vraag je door deze route opnieuw aan te roepen. |
| `POST /api/auth/2fa/setup/confirm` | `{challenge, code}`: bevestigt en rondt de login af; antwoord `{token, user, backupCodes}`. |

`/api/auth/2fa/resend`, `/api/auth/2fa/setup` en `/api/auth/2fa/setup/confirm` moeten net als `/api/auth/2fa/verify`
publiek zijn; anders blokkeert de firewall ze.

Met JWT (`/api/profile/2fa/...`): `status`, `setup` en `enable` (TOTP), `email/setup` en `email/enable` (mail),
`email/code` en `disable`. Uitzetten vraagt een geldige code of backup-code. `POST /api/profile/2fa/email/code` mailt
de inlogcode die een ingelogde gebruiker met de mailmethode daarvoor nodig heeft. `status` geeft
`{enabled, method}`.

Foutantwoorden:

| Status | Wanneer |
|--------|---------|
| 400 | Verplicht veld ontbreekt; onbekende `method`; `setup/confirm` of profiel-`enable` zonder gestart instellen; verkeerde code bij profiel-`enable`, `email/enable` of `disable`. |
| 401 | Ongeldige of verlopen challenge (ook van de verkeerde soort of van een super-admin op deze routes); verkeerde code bij `/api/auth/2fa/verify` en `/api/auth/2fa/setup/confirm`; geen geldig token op `/api/profile/2fa/*`. |
| 403 | Instellen bij modus `off`, of van een methode die het project of het gebruikerstype niet toestaat. |
| 409 | Al ingeschakeld; `/api/auth/2fa/resend` of `/api/profile/2fa/email/code` voor een account zonder mailmethode. |
| 422 | Mailmethode voor een account zonder mailadres. |
| 429 | Nieuwe code te snel na de vorige of uurlimiet bereikt; te veel pogingen op `/api/auth/2fa/verify` of `/api/profile/2fa/disable` (`verify_limit`). Altijd met `Retry-After` en `retryAfter`. |
| 503 | De mail met de code kon niet worden verstuurd (niet bij `/api/auth/login`, zie hieronder). |

### Gedrag bij inloggen

- Elke login stuurt een nieuwe code, ook vlak na een eerdere: `resend_after_seconds` geldt niet voor de login zelf
  (`EmailTwoFactorCodeService::sendCodeAtOnce()`). De nieuwe code maakt de vorige onbruikbaar. `/api/auth/2fa/resend`
  en `/api/profile/2fa/email/code` houden de wachttijd (`sendCode()`).
- Het uurlimiet `max_per_hour` blijft gelden: is het bereikt, dan geeft de login de challenge met `codeSent: false`,
  geen 429, en werkt alleen een backup-code (de vorige code bleef geldig als die nog bruikbaar was). Ook als de mail
  niet weg kan (geen 503) of het account geen mailadres heeft (geen 422) gaat de login door met `codeSent: false`: een
  backup-code werkt, en `/api/auth/2fa/resend` kan het later opnieuw proberen. `codeSent` staat alleen bij de
  mailmethode.
- De limieten worden gelezen en de nieuwe code opgeslagen in één transactie met een lock op de rij van het account
  (`users` of `super_admin_users`); gelijktijdige verzoeken komen dus niet samen langs de limieten. De mail gaat pas na
  de commit weg.
- Een backup-code wordt verbruikt met een voorwaardelijke `UPDATE … WHERE used_at IS NULL` (zie Backup-codes); van
  gelijktijdige verzoeken met dezelfde backup-code slaagt er dus maar één.
- Een backup-code wordt onderscheiden van een methodecode op vorm: precies `length` cijfers is een methodecode, al het
  andere een backup-code. Daarom is `length` hoogstens 9: een backup-code is 10 hexadecimale tekens en kan uit tien
  cijfers bestaan.
- Een gebruiker zonder mailadres kan de mailmethode niet instellen (422).

## Een project met een eigen login

Een project dat `AuthController` niet gebruikt, roept `TwoFactorLoginService` aan en geeft zelf het token uit:

1. Na een geldig wachtwoord: `startAfterPassword($subject)` geeft een `TwoFactorLoginStep` (`COMPLETE`,
   `CODE_REQUIRED` of `SETUP_REQUIRED`).
2. `completeWithCode($challenge, $code, $ownerType)` geeft het `TwoFactorSubject` terug, of `null`; geef dan het eigen
   token uit. Bij te veel pogingen gooit hij `TooManyTwoFactorAttemptsException` (`retryAfterSeconds`): geef 429.
3. Verder: `resendCode()`, `sendLoginCodeByMail()`, `startSetupWithChallenge()` en `confirmSetupWithChallenge()`.

De methodes met een challenge (`completeWithCode`, `resendCode`, `startSetupWithChallenge`,
`confirmSetupWithChallenge`) vragen als laatste argument **verplicht** het `TwoFactorOwnerType` dat de eigen login
aanmeldt; er is geen standaard die beide soorten accepteert. Een challenge van een ander type wordt geweigerd vóór er
iets gebeurt: er gaat geen code op en er wordt geen methode
bevestigd. De routes van `AuthController` geven `TwoFactorOwnerType::USER` mee; een challenge van een super-admin
krijgt daar 401.

## Super-admins

Een super-admin logt in met zijn e-mailadres (`super_admin_users.email`, voorheen `username`); dat adres is ook het
adres voor de code per mail (`getTwoFactorEmail()`). `bundle:super-admin:create` vraagt een e-mailadres;
`bundle:super-admin:change-email <huidig> <nieuw>` wijzigt het, ook vóór de migratie (`docs/super-admin.md`).

2FA voor super-admins gaat alleen via de services (`TwoFactorLoginService`, `TwoFactorSetupService`). De form-login
van de bundle, `/super-admin/login` (`SuperAdminLoginController`), dwingt de modus niet af: een super-admin komt daar
binnen met alleen een wachtwoord, ook bij `required`. Een project dat super-admins op `required` zet, mag die login dus
niet importeren; het bouwt een eigen login die na het wachtwoord `TwoFactorLoginService::startAfterPassword()` aanroept
en de challenge-methodes met `TwoFactorOwnerType::SUPER_ADMIN` (zie hierboven). De routes onder `/api/auth/2fa/*`
zijn alleen voor gebruikers.

## Resetten

Een account dat zijn tweede factor kwijt is, gaat uit met:

```bash
php bin/console bundle:two-factor:reset user jan@example.com
php bin/console bundle:two-factor:reset super-admin rick@example.com
```

Dit verwijdert de instelling (bevestigd of niet) met haar backup-codes en alle mailcodes. Onbekend account: exit 1.
Vanuit code: `TwoFactorResetService::resetTwoFactorOf()`.

## Migratie `Version20261211090000`

- **Stopt eerst** als een super-admin een `username` heeft die geen geldig e-mailadres is: de melding noemt id en
  gebruikersnaam van elk. Er is dan nog niets gewijzigd. Zet elk om met
  `bin/console bundle:super-admin:change-email <gebruikersnaam> <e-mailadres>` en migreer opnieuw.
- Maakt `two_factor_method_types` (met `totp` en `email`), `two_factor_user_settings`, `two_factor_backup_codes` en
  `two_factor_codes`.
- Gebruikers met `totp_enabled = 1` en een secret gaan als bevestigde TOTP-instelling mee naar
  `two_factor_user_settings` (zelfde versleutelde secret).
- Hun backup-codes gaan **niet** mee: dat waren bcrypt-hashes, die niet naar een keyed hash om te zetten zijn. Ze
  vervallen; een gebruiker die er nieuwe wil, zet 2FA uit en weer aan.
- Een niet bevestigde opzet (`totp_pending_secret`) vervalt; gebruikers met `totp_enabled = 1` maar zonder secret
  verliezen de vlag.
- Daarna verdwijnen de `users.totp_*`-kolommen, en wordt `super_admin_users.username` hernoemd naar `email` (de unieke
  index heet dan `uniq_super_admin_users_email`).
- `down()` zet de kolommen terug en kopieert alleen bevestigde TOTP van gebruikers, zonder backup-codes; mailmethoden,
  instellingen van super-admins, alle backup-codes en alle mailcodes gaan verloren. `email` heet weer `username` en
  houdt het adres.
