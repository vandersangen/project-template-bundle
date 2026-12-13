# Tweestapsverificatie (2FA)

Een gebruiker (`User`) of super-admin (`SuperAdminUser`) heeft hoogstens één methode: een authenticator-app (TOTP) of een
code per mail.

| Tabel | Entity | Inhoud |
|-------|--------|--------|
| `two_factor_method_types` | `TwoFactorMethodType` | De soorten methode: `cid` `totp` en `email`, met een `name`. |
| `two_factor_user_settings` | `TwoFactorUserSetting` | De instelling van een account (bevestigd of nog in opzet): welke methode (FK naar `two_factor_method_types`), bij TOTP het versleutelde secret en de tijdstap van de laatst geaccepteerde TOTP-code (`last_totp_step`). |
| `two_factor_backup_codes` | `TwoFactorBackupCode` | De backup-codes van een instelling, één rij per code (`code_hash`, `used_at`). Weg met de instelling (`ON DELETE CASCADE`). |
| `two_factor_codes` | `TwoFactorCode` | De verstuurde mailcodes, als gehashte waarden; een code voor een actie met een keyed hash van die actie (`context_hash`). |
| `two_factor_used_confirmations` | `TwoFactorUsedConfirmation` | De nonces van geaccepteerde bewijzen van een bevestigde actie, tot ze verlopen (zie Een actie bevestigen). |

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

### Een TOTP-code werkt één keer

Een TOTP-code wordt maar één keer geaccepteerd, ook binnen zijn tijdvenster: bij inloggen, `disable`, `confirm` en het
bevestigen van het instellen (`enable`, `setup/confirm`). `TotpService::findTimeStepOfCode()` geeft de tijdstap van de
code (de huidige periode van 30 s, of de periode ervoor of erna); daarna claimt
`TwoFactorUserSettingRepository::claimTotpTimeStepOnce()` die stap met
`UPDATE two_factor_user_settings SET last_totp_step = :step WHERE id = :id AND (last_totp_step IS NULL OR
last_totp_step < :step)`. 0 rijen is ongeldig: de code, of een van een eerdere stap, is al gebruikt, en van
gelijktijdige verzoeken met dezelfde code slaagt er maar één. Zo werkt de code waarmee iemand net inlogde niet ook voor
`disable` of `confirm`; wie meteen daarna nog een code nodig heeft, wacht op de volgende code in de app. Net als bij de
backup-codes wordt de entity niet gewijzigd, zodat een latere flush niets terugschrijft. `TotpService::verifyCode()`
bestaat nog, maar houdt geen gebruik bij.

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
        verify_limit:                 # pogingen op een tweede factor (login: per account en IP)
            limit: 5
            interval: '5 minutes'
        verify_limit_per_account:     # pogingen bij inloggen per account, alle adressen samen
            limit: 30
            interval: '1 hour'
        email_code:
            length: 6                 # 6 tot en met 9 cijfers
            valid_minutes: 10
            max_attempts: 5           # pogingen per code
            resend_after_seconds: 60  # minimale tijd na een code die nog bruikbaar is (niet bij inloggen)
            max_per_hour: 5           # codes per account per uur, ook gebruikte en verlopen
            password_reset_url: 'https://mijnapp.nl/wachtwoord-vergeten'          # link in de inlogcodemail; standaard null
            super_admin_password_reset_url: 'https://mijnapp.nl/beheer/wachtwoord' # idem voor super-admins; standaard null
```

Zonder config bestaat er één type `default` met modus `optional`, met beide methodes; de `email_code`-,
`verify_limit`- en `verify_limit_per_account`-waarden hierboven zijn de standaard.

| Modus | Inloggen | Instellen |
|-------|----------|-----------|
| `off` | Altijd klaar na het wachtwoord, ook als er een methode is opgeslagen. | Geweigerd (403). |
| `optional` | Vraagt een code als er een bevestigde methode is. | Vrijwillig, via `/api/profile/2fa/*`. |
| `required` | Zonder bevestigde methode eerst verplicht instellen (`twoFactorSetupRequired`). | Verplicht bij inloggen en registreren. |

Een type op `off` zetten schakelt 2FA van bestaande gebruikers stilzwijgend uit: hun methode blijft staan maar telt niet.

Bij modus `required` geeft `JwtRefreshListener` geen nieuw token (`X-Auth-Token`) aan een account zonder bevestigde
methode, bijvoorbeeld na `disable` of een reset door een super-admin. Het lopende token wordt niet ingetrokken maar loopt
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
- Let op bij `required`: een type met alleen `email` en een account zonder mailadres heeft geen methode om in te
  stellen. Login en register geven dan `409 {error: 'No two-factor method is available for this account'}`
  (`NoTwoFactorMethodAvailableException` uit `TwoFactorLoginService::startAfterPassword()`; een eigen login vangt die
  af), en register maakt de gebruiker niet aan. Het account kan pas inloggen als het een adres heeft of het type een
  andere methode toestaat.

## Pogingen: `verify_limit`

Elke poging op een tweede factor telt (`TwoFactorAttemptLimiterService`, symfony/rate-limiter, sliding window): een
TOTP-code, een mailcode en een backup-code. Standaard 5 per 5 minuten. Daarna geeft elke poging, ook met de goede
code, `429` met `Retry-After` en `{error: 'Too many attempts, try again later', retryAfter}`; de code wordt dan niet
bekeken en een backup-code gaat niet op.

- **Inloggen** (`/api/auth/2fa/verify`) neemt een poging van twee tellers, en wordt geweigerd als één van beide op is:
  - `verify_limit` per account **en IP-adres** van de client (`Request::getClientIp()`; een IPv6-adres telt per
    /64-prefix). Wie het wachtwoord kent en codes raadt, gebruikt alleen de pogingen van zijn eigen adres op; de
    eigenaar logt vanaf een ander adres gewoon in.
  - `verify_limit_per_account` (standaard 30 per uur) per account, van alle adressen samen, zodat een aanvaller met
    veel adressen niet onbeperkt kan raden. Een adres dat al geweigerd wordt, neemt niets meer van het account. Is
    deze teller op, dan logt ook de eigenaar tot het eind van het venster niet in met een code (ook niet met een
    backup-code): kies de waarde daarom ruim boven wat een mens intypt, maar ver onder wat raden oplevert.
  - Een goede code zet beide op nul (die van dat adres en die van het account).
  - **Stel `framework.trusted_proxies` (en `trusted_headers`) goed in.** Achter een proxy of load balancer is zonder
    die instelling elk verzoek het adres van de proxy, en telt alles samen per account. Vertrouw omgekeerd nooit
    `X-Forwarded-For` van iedereen (bv. `trusted_proxies: '0.0.0.0/0'` zonder dat alleen de proxy de app bereikt):
    dan kiest een aanvaller per verzoek zelf een nieuw adres en houdt alleen `verify_limit_per_account` hem tegen.
- **Ingelogd** (`/api/profile/2fa/disable` en `/api/profile/2fa/confirm`) telt per account, samen; de pogingen van een
  login tellen daar niet mee.

De telling is niet per challenge: opnieuw inloggen geeft geen nieuwe pogingen. Ingelogd zet een goede code de telling
van het account op nul. Een challenge die niet klopt telt niet (die is getekend).
Bevestigen van het instellen (`setup/confirm`, `enable`) telt niet mee: de mailcode heeft daar zijn eigen
`max_attempts`, en een TOTP-code raden bij het instellen levert niets op.

De tellingen staan in de applicatiecache (`cache.app`); met Redis delen alle servers ze. Een telling wordt gelezen en
geschreven onder een lock (symfony/lock, de `lock.factory` van het project uit `framework.lock`), zodat gelijktijdige
verzoeken niet samen over de grens gaan. Standaard is dat een lock op deze server (`semaphore` of `flock`). **Een
project met meerdere servers of pods stelt een gedeelde lock-store in**, anders geldt de lock per server:

```yaml
framework:
    lock: '%env(LOCK_DSN)%'   # bv. redis://redis:6379 of de DBAL-verbinding (doctrine://default)
```

Zonder `lock.factory` (lock uitgezet) neemt de bundle een lock op een lokaal bestand.

## De resolver

`TwoFactorUserTypeResolverInterface::resolveUserTypeOf(TwoFactorSubject)` zegt bij welk type een account hoort. De
standaard (`DefaultTwoFactorUserTypeResolver`) geeft `default` aan iedereen. Een project met meer typen maakt een eigen
implementatie en zet die als alias in `services.yaml`. Een sleutel die niet in de config staat geeft
`UnknownTwoFactorUserTypeException`.

## De mail met de code

De mail komt uit `TwoFactorCodeMailRendererInterface::render(subject, purpose, code, validMinutes)`. De bundle levert
`DefaultTwoFactorCodeMailRenderer`; een project met eigen tekst of huisstijl zet de interface als alias naar de eigen
renderer. `purpose` zegt waar de code voor is (`TwoFactorPurpose`: `LOGIN`, `SETUP`, `CONFIRM_ACTION` of `DISABLE`).

Alleen bij een inlogcode (`LOGIN`) staat in de standaardmail: "Was jij dit niet? Verander dan je wachtwoord: er is
geprobeerd in te loggen op je account." "Verander dan je wachtwoord" linkt naar `email_code.password_reset_url`, en
voor een super-admin naar `email_code.super_admin_password_reset_url`. Zonder URL staat dezelfde zin er zonder link;
een super-admin zonder eigen URL krijgt nooit de link voor gebruikers (die pagina werkt niet voor hem). Het onderwerp
(en de kop) hangt af van het doel: "Je inlogcode", "Je code om tweestapsverificatie in te stellen", "Je
bevestigingscode" (een actie) en "Je code om tweestapsverificatie uit te zetten". De renderer wordt ook aangeroepen met
een masker (`••••••`) in plaats van de code: dat is de tekst die in de `mails`-tabel komt. Toon de code dus alleen waar
hij is meegegeven en zet hem nooit in het onderwerp.

De mail gaat via `MailService::sendNow()`: direct, niet via de queue, omdat een code die minuten wacht niets meer
waard is. `sendNow()` verstuurt via de transports zelf (`mailer.transports`), niet via `MailerInterface`; ook een
project dat `Symfony\Component\Mailer\Messenger\SendEmailMessage` naar een async transport routeert, zet de code dus
niet in `messenger_messages`, en een mail die niet weg kan geeft meteen een 503 (bij inloggen niet: zie hieronder). De
code staat nergens leesbaar: niet in een log, niet in `mails`, niet in de queue. Een ongeldig adres slaat geen mail op (en geeft net als een transportfout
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
`email/code`, `disable`, en `confirm/start` en `confirm` (een actie bevestigen, zie hieronder). Uitzetten vraagt een
geldige code of backup-code. `POST /api/profile/2fa/email/code` mailt de code die een ingelogde gebruiker met de
mailmethode daarvoor nodig heeft: een code met doel `disable` (`TwoFactorSetupService::sendDisableCode()`, onderwerp
"Je code om tweestapsverificatie uit te zetten"), zonder de regel over een inlogpoging. Een inlogcode zet 2FA niet
uit, en een code om uit te zetten logt niet in. `status` geeft `{enabled, method}`.

Foutantwoorden:

| Status | Wanneer |
|--------|---------|
| 400 | Verplicht veld ontbreekt; onbekende `method`; ongeldige `action`; `setup/confirm` of profiel-`enable` zonder gestart instellen; verkeerde code bij profiel-`enable`, `email/enable`, `disable` of `confirm`. Op `/api/super-admin/two-factor/reset`: `ownerType` of `identifier` ontbreekt of klopt niet. |
| 401 | Ongeldige of verlopen challenge (ook van de verkeerde soort of van een super-admin op deze routes); verkeerde code bij `/api/auth/2fa/verify` en `/api/auth/2fa/setup/confirm`; geen geldig token op `/api/profile/2fa/*`. |
| 403 | Instellen bij modus `off`, of van een methode die het project of het gebruikerstype niet toestaat; een super-admin die zijn eigen 2FA wil resetten. |
| 404 | `/api/super-admin/two-factor/reset` voor een onbekend account. |
| 409 | Login of register bij modus `required` zonder methode die ingesteld kan worden (`No two-factor method is available for this account`); al ingeschakeld; `/api/auth/2fa/resend` of `/api/profile/2fa/email/code` voor een account zonder mailmethode; `confirm/start` of `confirm` zonder bevestigde methode (`Two-factor authentication is not enabled`). |
| 422 | Mailmethode voor een account zonder mailadres. |
| 429 | Nieuwe code te snel na de vorige of uurlimiet bereikt; te veel pogingen op `/api/auth/2fa/verify`, `/api/profile/2fa/disable` of `/api/profile/2fa/confirm` (`verify_limit`). Altijd met `Retry-After` en `retryAfter`. |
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
- Een TOTP-code werkt één keer (zie Een TOTP-code werkt één keer): de code die het instellen bevestigde, logt niet in,
  en de code die inlogde, zet 2FA niet uit en bevestigt geen actie.
- Een backup-code wordt onderscheiden van een methodecode op vorm: precies `length` cijfers is een methodecode, al het
  andere een backup-code. Daarom is `length` hoogstens 9: een backup-code is 10 hexadecimale tekens en kan uit tien
  cijfers bestaan.
- Een gebruiker zonder mailadres kan de mailmethode niet instellen (422).

## Een project met een eigen login

Een project dat `AuthController` niet gebruikt, roept `TwoFactorLoginService` aan en geeft zelf het token uit:

1. Na een geldig wachtwoord: `startAfterPassword($subject)` geeft een `TwoFactorLoginStep` (`COMPLETE`,
   `CODE_REQUIRED` of `SETUP_REQUIRED`).
2. `completeWithCode($challenge, $code, $ownerType, $clientIp)` geeft het `TwoFactorSubject` terug, of `null`; geef
   dan het eigen token uit. Geef als `$clientIp` `$request->getClientIp()` mee: de pogingen tellen dan per account en
   adres (met `null` per account, en dan kan één adres de eigenaar buitensluiten). Bij te veel pogingen gooit hij
   `TooManyTwoFactorAttemptsException` (`retryAfterSeconds`): geef 429.
3. Verder: `resendCode()`, `startSetupWithChallenge()` en `confirmSetupWithChallenge()`. Een code om uit te zetten
   mailt `TwoFactorSetupService::sendDisableCode()`.

De methodes met een challenge (`completeWithCode`, `resendCode`, `startSetupWithChallenge`,
`confirmSetupWithChallenge`) vragen als laatste argument **verplicht** het `TwoFactorOwnerType` dat de eigen login
aanmeldt; er is geen standaard die beide soorten accepteert. Een challenge van een ander type wordt geweigerd vóór er
iets gebeurt: er gaat geen code op en er wordt geen methode bevestigd. De routes van `AuthController` geven `TwoFactorOwnerType::USER` mee; een challenge van een super-admin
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

## Een actie bevestigen

Een project dat een gevoelige actie (account verwijderen, adres wijzigen) achter de tweede factor wil zetten, laat de
gebruiker die eerst bevestigen (`TwoFactorConfirmationService`, doel `TwoFactorPurpose::CONFIRM_ACTION`):

1. `POST /api/profile/2fa/confirm/start` `{action}`: bij de mailmethode gaat er een code met doel `confirm_action`
   (met de wachttijd en het uurlimiet van `email_code`); bij TOTP wordt niets verstuurd. Antwoord `{method}` (`totp`
   of `email`), zodat de frontend weet welke code hij vraagt.
2. `POST /api/profile/2fa/confirm` `{action, code}`: een TOTP-code die nog niet gebruikt is (dus niet de code waarmee
   net is ingelogd), de gemailde code of een ongebruikte backup-code (die dan op is). Telt mee voor `verify_limit`
   (429). Antwoord `{confirmationToken}`.
3. De eigen route van het project krijgt het token mee en roept vlak voor de actie
   `TwoFactorConfirmationService::assertConfirmed($subject, $action, $token)` aan; die gooit
   `TwoFactorActionNotConfirmedException` (geef bijvoorbeeld 403) als het bewijs niet klopt.

`action` is de naam die het project kiest: een kleine letter, daarna hoogstens 63 van a-z, 0-9, `.`, `-` en `_`
(anders 400 `A valid action is required`). Zonder bevestigde methode geven beide routes 409. Een mailcode voor een
actie werkt niet om in te loggen, en een inlogcode niet voor een actie.

Een gemailde code geldt alleen voor de actie uit `confirm/start`: bij de code staat een keyed hash van die actie
(`two_factor_codes.context_hash`, `CredentialEncryptor::keyedHash()` met context `two_factor_code_context`). Met een
andere `action` geeft `confirm` dezelfde 400 `Invalid code` als bij een verkeerde code, en het telt als poging (op de
code en voor `verify_limit`). De mail noemt de actie niet: de naam is een interne naam van het project.

Het bewijs is versleuteld met `CredentialEncryptor` (dus niet te vervalsen) en bevat het soort account, het id, de
actie, een vervaltijd van 5 minuten en een nonce. `assertConfirmed()` accepteert het één keer, alleen voor dat account
en die actie: de nonce gaat in `two_factor_used_confirmations`, waarvan de unieke index er van gelijktijdige verzoeken
maar één doorlaat. Verlopen nonces worden bij elke controle opgeruimd; de tabel bevat geen persoonsgegevens. Een
eigen tabel in plaats van `two_factor_codes`, omdat een bewijs geen code met pogingen is en een `INSERT` op een unieke
index zonder lock één keer accepteren garandeert.

Vanuit code met een eigen login (ook super-admins): `start()`, `confirm()` en `assertConfirmed()` met het
`TwoFactorSubject`. Gooit `InvalidTwoFactorActionException`, `TwoFactorNotEnabledException`,
`InvalidTwoFactorCodeException` of `TooManyTwoFactorAttemptsException`.

## Resetten

Een account dat zijn tweede factor kwijt is, zet een super-admin uit via
`POST /api/super-admin/two-factor/reset` `{ownerType, identifier}` (`SuperAdminTwoFactorController`,
`ROLE_SUPER_ADMIN`). `ownerType` is `user` of `super_admin` (de waarden van `TwoFactorOwnerType`), `identifier` het
e-mailadres. Dit verwijdert de instelling (bevestigd of niet) met haar backup-codes en alle mailcodes; antwoord 204.
Onbekend account: 404. Een super-admin kan zijn **eigen** 2FA hier niet resetten (403): een gestolen sessie mag de
tweede factor van die super-admin niet uitzetten; een andere super-admin doet het.

Net als de andere routes onder `/api/super-admin` heeft de route een stateless firewall van het project op
`^/api/super-admin` nodig, vóór die op `^/api`, waarvan de gebruiker `ROLE_SUPER_ADMIN` heeft (zie
`docs/feature-flags.md`). Een project dat de routes van de bundle per bestand importeert, importeert
`src/Auth/Controller/SuperAdminTwoFactorController.php`.

Het commando `bundle:two-factor:reset` bestaat niet meer. Vanuit code: `TwoFactorResetService::resetTwoFactorOf()`.

## Migratie `Version20261211090000`

- **Stopt eerst** als een super-admin een `username` heeft die geen geldig e-mailadres is: de melding noemt id en
  gebruikersnaam van elk. Er is dan nog niets gewijzigd. Zet elk om met
  `bin/console bundle:super-admin:change-email <gebruikersnaam> <e-mailadres>` en migreer opnieuw.
- Maakt `two_factor_method_types` (met `totp` en `email`), `two_factor_user_settings` (met `last_totp_step`, zie Een
  TOTP-code werkt één keer), `two_factor_backup_codes`, `two_factor_codes` (met `context_hash`) en
  `two_factor_used_confirmations`.
- Gebruikers met `totp_enabled = 1` en een secret gaan als bevestigde TOTP-instelling mee naar
  `two_factor_user_settings` (zelfde versleutelde secret).
- Hun backup-codes gaan **niet** mee: dat waren bcrypt-hashes, die niet naar een keyed hash om te zetten zijn. Ze
  vervallen; een gebruiker die er nieuwe wil, zet 2FA uit en weer aan.
- Een niet bevestigde opzet (`totp_pending_secret`) vervalt; gebruikers met `totp_enabled = 1` maar zonder secret
  verliezen de vlag.
- Daarna verdwijnen de `users.totp_*`-kolommen, en wordt `super_admin_users.username` hernoemd naar `email` (de unieke
  index heet dan `uniq_super_admin_users_email`).
- `down()` zet de kolommen terug en kopieert alleen bevestigde TOTP van gebruikers, zonder backup-codes; mailmethoden,
  instellingen van super-admins, alle backup-codes, alle mailcodes en de gebruikte bevestigingen gaan verloren. `email` heet weer `username` en
  houdt het adres.
