# Changelog

Alle noemenswaardige wijzigingen per release. Consumers pinnen `^1.0`; elke tag bereikt
alle consumers bij hun eerstvolgende `composer update`.

## [Unreleased]

Dit wordt **1.0.0** (nog niet getagd): een nieuwe major-versie, omdat de punten onder "Breaking" werk vragen in elk
project. Zet in de eigen `composer.json` `vandersangen/project-template-bundle` op `^1.0`; met `^0.9` komt deze versie
niet mee.

- **Tweestapsverificatie: een code per mail, een modus per gebruikerstype en verplichte setup (`docs/two-factor.md`).**
  Naast een authenticator-app kan een gebruiker of super-admin een code per mail gebruiken. Per gebruikerstype staat
  2FA `off`, `optional` of `required` (config `project_template.two_factor`, standaard één type `default` met
  `optional`). Welke methodes ingesteld kunnen worden zegt `two_factor.methods` (standaard `totp` en `email`), per
  gebruikerstype te vervangen met `user_types.<type>.methods`. Een resolver (`TwoFactorUserTypeResolverInterface`) zegt
  bij welk type een account hoort, een renderer (`TwoFactorCodeMailRendererInterface`) maakt de mail. Nieuw:
  `MailService::sendNow()`, de routes `/api/auth/2fa/{resend,setup,setup/confirm}`,
  `/api/profile/2fa/email/{setup,enable,code}`, `POST /api/super-admin/two-factor/reset`
  (`{ownerType: user|super_admin, identifier}`: een super-admin zet de 2FA van een ander account uit, niet die van
  zichzelf), `POST /api/profile/2fa/confirm/start` en `/api/profile/2fa/confirm` met `TwoFactorConfirmationService`
  (een actie bevestigen met de tweede factor: een eenmalig bewijs van 5 minuten, te controleren met
  `assertConfirmed()`; een gemailde code geldt alleen voor de actie uit `confirm/start`), en
  `bundle:super-admin:change-email <huidig> <nieuw>`. `/api/profile/2fa/email/code` mailt een code met het eigen doel
  `disable` (`TwoFactorSetupService::sendDisableCode()`); een inlogcode zet 2FA niet uit. Elk doel heeft een eigen
  onderwerp. Alleen de inlogcodemail zegt "Was jij dit niet? Verander dan je wachtwoord: …", met een link als
  `two_factor.email_code.password_reset_url` (en voor super-admins `super_admin_password_reset_url`) is ingesteld. De
  2FA-gegevens staan in `two_factor_method_types` (uit master data, `cid` `totp`/`email`), `two_factor_user_settings`,
  `two_factor_backup_codes`, `two_factor_codes` en `two_factor_used_confirmations`.
  - **Breaking, lees dit vóór het updaten:**
    - **Versie:** pin `^1.0` in plaats van `^0.9` (zie boven).
    - **Nieuwe vereiste dependencies:** `symfony/clock` (`^7.4 || ^8.0`), `symfony/rate-limiter` (`7.4.*`) en
      `symfony/lock` (`7.4.*`), in `composer.json`; die komen bij elke consumer mee bij `composer update`. Met
      symfony/lock zet FrameworkBundle `framework.lock` aan (standaard een lock per server); een project met meerdere
      servers of pods stelt een gedeelde lock-store in (`framework.lock: redis://…` of `doctrine://default`), want de
      pogingenteller van `verify_limit` telt onder die lock.
    - **Super-admins loggen in met een e-mailadres.** `super_admin_users.username` heet `email`;
      `SuperAdminUser::getUsername()`/`setUsername()` en `SuperAdminUserRepository::findByUsername()` zijn vervangen
      door `getEmail()`/`setEmail()` en `findByEmail()`. `bundle:super-admin:create` vraagt een e-mailadres (de optie
      `--email` is weg), en het formulier van `/super-admin/login` vraagt een e-mailadres. Stappen per project:
      1. Update de bundle, maar migreer nog niet.
      2. Zet per super-admin wiens gebruikersnaam geen e-mailadres is:
         `bin/console bundle:super-admin:change-email <gebruikersnaam> <e-mailadres>`. Het commando werkt vóór en na
         de migratie. Doe je dat niet, dan stopt de migratie met een lijst van die super-admins (id en
         gebruikersnaam) en wijzigt niets.
      3. Migreer.
      4. Zet in de eigen `security.yaml` bij de provider van `SuperAdminUser` `property: email` in plaats van
         `property: username`, en laat een eigen superbeheer-login (zoals die van RENCO) op het e-mailadres inloggen.
    - **Bestaande backup-codes vervallen.** Ze stonden als bcrypt-hashes in `users.totp_backup_codes` en zijn niet om
      te zetten naar de keyed hashes van `two_factor_backup_codes`. Gebruikers met TOTP houden hun app, maar hebben
      geen backup-codes meer tot ze 2FA uit- en weer aanzetten; meld dat aan je gebruikers.
    - **De 2FA-gegevens staan niet meer op `User`.** De acht TOTP-methodes zijn weg: `isTotpEnabled`,
      `setTotpEnabled`, `getTotpSecret`, `setTotpSecret`, `getTotpPendingSecret`, `setTotpPendingSecret`,
      `getTotpBackupCodes`, `setTotpBackupCodes`. De kolommen `users.totp_*` zijn weg; de instelling staat in
      `two_factor_user_settings` (`TwoFactorUserSettingRepository::findSettingOf()`), de soort methode via een FK in
      `two_factor_method_types`, de backup-codes in `two_factor_backup_codes`.
    - `TotpService::generateBackupCodes()` en `consumeBackupCode()` zijn weg; backup-codes gaan via
      `TwoFactorBackupCodeService` (`replaceBackupCodesOf()`, `useBackupCode()`).
    - **Pogingen begrensd: `POST /api/auth/2fa/verify` en `POST /api/profile/2fa/disable` kunnen `429` geven** (net als
      het nieuwe `POST /api/profile/2fa/confirm`), met `Retry-After` en `{error: 'Too many attempts, try again later',
      retryAfter}`: standaard na 5 pogingen in 5 minuten, TOTP-, mail- en backup-codes samen, en dan ook met de goede
      code (`two_factor.verify_limit`). Bij inloggen telt dat per account en IP-adres (IPv6 per /64), zodat een
      aanvaller met het wachtwoord de eigenaar op een ander adres niet buitensluit, en daarnaast per account van alle
      adressen samen (`two_factor.verify_limit_per_account`, standaard 30 per uur); stel `framework.trusted_proxies`
      goed in, zodat `X-Forwarded-For` het adres niet vervalst. Ingelogd (`disable`, `confirm`) telt per account.
      `AuthService::verifyTwoFactor()` kreeg daarvoor een optioneel derde argument `$clientIp`. Een frontend die daar
      alleen 400/401 verwacht, moet 429 tonen. Een eigen login vangt `TooManyTwoFactorAttemptsException`
      (`retryAfterSeconds`) af. De tellingen staan in `cache.app`.
    - **Een TOTP-code werkt één keer**, ook binnen zijn tijdvenster: de tijdstap van de laatst geaccepteerde code staat
      in `two_factor_user_settings.last_totp_step` en wordt met één voorwaardelijke `UPDATE` geclaimd; een code van
      die stap of een eerdere wordt daarna geweigerd (inloggen, `disable`, `confirm` en het bevestigen van het
      instellen). Voorheen werkte de code waarmee iemand inlogde ook voor `disable`. Een frontend of een end-to-end-test
      die meteen na het inloggen nog een TOTP-code vraagt, wacht op de volgende code in de app. Nieuw:
      `TotpService::findTimeStepOfCode()` en `TwoFactorUserSettingRepository::claimTotpTimeStepOnce()`; `TotpService`
      kreeg een optionele `ClockInterface` (standaard de systeemklok). `TotpService::verifyCode()` blijft, maar houdt
      geen gebruik bij en is deprecated (zie onder).
    - **Welke methodes een account kan instellen, bepaalt de config** (`two_factor.methods`, standaard beide, en per
      gebruikerstype `user_types.<type>.methods`). Instellen van een methode die niet mag, geeft 403 (`This two-factor
      method is not available for this account`, `TwoFactorMethodNotAllowedException`) op `/api/auth/2fa/setup`,
      `/api/profile/2fa/setup` en `/api/profile/2fa/email/setup`; login en register bieden alleen toegestane methodes
      aan. Een al bevestigde methode die niet meer is toegestaan, blijft werken bij inloggen en `disable`, maar kan
      niet opnieuw ingesteld worden. Instellen bij modus `off` geeft ook 403.
    - **Nieuwe config-sleutels** onder `project_template.two_factor`, alle met een standaard (`docs/two-factor.md`):
      `methods`, `user_types.<type>.mode` (verplicht per type) en `user_types.<type>.methods`,
      `verify_limit.limit` en `verify_limit.interval`, `verify_limit_per_account.limit` en `.interval`, en
      `email_code.length`, `valid_minutes`, `max_attempts`, `resend_after_seconds`, `max_per_hour`,
      `password_reset_url` en `super_admin_password_reset_url`. Een foute
      waarde (een lege lijst `methods`, een onbekende methode, een ongeldige sleutel van een gebruikerstype, een
      `interval` dat geen tijdsduur is) laat het bouwen van de container falen. Zonder config blijft alles werken met
      één type `default` op `optional`.
    - `TwoFactorChallengeService::mint(subject, purpose)` en `resolve(challenge, purpose)` vervangen `mint(int)` en
      `resolveUserId()`; de constructor vraagt een `ClockInterface`.
    - De binding van `$issuer` is van `TwoFactorController` naar het nieuwe `TwoFactorSetupService` verhuisd.
      `AuthService`, `TwoFactorController`, `MailService`, `SendMailMessageHandler` en `JwtRefreshListener` kregen
      andere constructor-argumenten; dat raakt alleen code die ze met de hand aanmaakt.
    - `POST /api/auth/register` geeft voor een gebruikerstype met modus `required` geen token maar `201
      {twoFactorSetupRequired, challenge, methods}`.
    - `GET /api/profile/2fa/status` geeft naast `enabled` nu ook `method` (`totp`, `email` of `null`).
    - Maak `/api/auth/2fa/resend`, `/api/auth/2fa/setup` en `/api/auth/2fa/setup/confirm` publiek in de eigen
      `security.yaml`, zoals `/api/auth/2fa/verify` (zie `tests/App/config/packages/security.yaml`).
    - **Resetten gaat via superbeheer, niet via een commando:** `POST /api/super-admin/two-factor/reset`
      (`SuperAdminTwoFactorController`, `ROLE_SUPER_ADMIN`; 204, 400, 403 voor de eigen 2FA, 404 voor een onbekend
      account). Die route vraagt, net als de andere routes onder `/api/super-admin`, een stateless firewall van het
      project op `^/api/super-admin`. Een project dat de controllers van de bundle per bestand importeert, importeert
      `src/Auth/Controller/SuperAdminTwoFactorController.php`. Vanuit code: `TwoFactorResetService::resetTwoFactorOf()`.
    - Alleen voor wie al op een eerdere stand van deze 2FA-wijziging bouwde (niet uitgebracht in 0.9, zoals de eigen
      login van RENCO):
      - Het commando `bundle:two-factor:reset` is weg; gebruik de route hierboven.
      - `TwoFactorLoginService::completeWithCode()`, `resendCode()`, `startSetupWithChallenge()` en
        `confirmSetupWithChallenge()` vragen het `TwoFactorOwnerType` verplicht als laatste argument; er is geen
        standaard meer die beide soorten challenge accepteert. `completeWithCode()` (en
        `TwoFactorSetupService::verifySecondFactor()`/`disable()`) gooien `TooManyTwoFactorAttemptsException` als de
        pogingen op zijn.
      - `TwoFactorSetupService::verifySecondFactor()` vraagt als vierde argument het `TwoFactorPurpose` dat een
        mailcode moet hebben (`LOGIN` bij inloggen en `disable`, `CONFIRM_ACTION` bij een actie).
      - `TwoFactorCodeMailRendererInterface::render()` krijgt het doel als tweede argument
        (`render(subject, purpose, code, validMinutes)`); een eigen renderer past de signatuur aan.
      - `TwoFactorMethod`/`TwoFactorMethodRepository` heten `TwoFactorUserSetting`/`TwoFactorUserSettingRepository`
        (tabel `two_factor_user_settings`), en `TwoFactorSetupService::findConfirmedMethodOf()` heet
        `findConfirmedSettingOf()`.
      - `MailEmailFactory::createEmail()` heet `emailForStoredMail()`.
  - **Migratie `Version20261211090000`:** stopt vooraf als een super-admin een gebruikersnaam heeft die geen geldig
    e-mailadres is (zie hierboven). Maakt de vijf `two_factor_*`-tabellen en zet `totp` en `email` in
    `two_factor_method_types`. Bevestigde TOTP van gebruikers gaat mee naar `two_factor_user_settings`, zonder
    backup-codes; een niet bevestigde opzet (`totp_pending_secret`) vervalt; wie `totp_enabled = 1` had zonder secret
    verliest de vlag. `down()` bewaart alleen bevestigde TOTP van gebruikers, zonder backup-codes; mailmethoden,
    instellingen van super-admins, backup-codes, mailcodes en gebruikte bevestigingen gaan verloren.
  - Modus `off`: inloggen is klaar na het wachtwoord, ook bij een opgeslagen methode. Een type op `off` zetten schakelt
    2FA van bestaande gebruikers stilzwijgend uit.
  - Elke login met de mailmethode stuurt een nieuwe code, ook vlak na een eerdere (`resend_after_seconds` geldt niet
    voor de login, wel voor `resend`); de nieuwe code maakt de vorige onbruikbaar. Na het uurlimiet `max_per_hour`,
    zonder mailadres of met een mail die niet weg kan, gaat er geen code en geeft de login de challenge met
    `codeSent: false` (een backup-code of later `resend` werkt nog).
  - Modus `required` zonder methode die ingesteld kan worden (alleen `email` en geen adres): login en register geven
    `409 {error: 'No two-factor method is available for this account'}` (`NoTwoFactorMethodAvailableException`) in
    plaats van een setup-stap met een lege lijst; register maakt de gebruiker dan niet aan.
  - Mislukt een transactie van de 2FA (register, het bevestigen van een instelling, het opslaan van een mailcode), dan
    wordt hij teruggedraaid en de `EntityManager` gesloten, zodat een latere flush niets half schrijft. Een weigering
    van een limiet voor mailcodes (te snel, uurlimiet) laat hem open: daar is nog niets opgeslagen.
  - Een gebruikerstype dat de resolver geeft maar dat niet in de config staat blijft een 500
    (`UnknownTwoFactorUserTypeException`, een configfout), maar `register` maakt de gebruiker dan niet aan.
  - 2FA voor super-admins kan alleen via de services: de form-login `/super-admin/login` van de bundle dwingt de modus
    niet af. Een project dat super-admins op `required` zet, importeert die login niet maar gebruikt een eigen login
    met `TwoFactorLoginService` (`docs/two-factor.md`).
  - Modus `required`: een account zonder bevestigde methode (na uitzetten of reset) krijgt van `JwtRefreshListener` geen
    nieuw `X-Auth-Token` meer; het lopende token loopt af en de volgende login vraagt eerst een methode.
- **Deprecated:** `TotpService::verifyCode()` (verdwijnt in 2.0). Een code die ermee gecontroleerd is, kan opnieuw
  gebruikt worden: de methode claimt de tijdstap niet. Gebruik `TotpService::findTimeStepOfCode()` en claim de stap met
  `TwoFactorUserSettingRepository::claimTotpTimeStepOnce()`, of laat `TwoFactorSetupService::verifySecondFactor()` de
  tweede factor controleren. De bundle roept `verifyCode()` zelf niet meer aan.

## [0.9.1] - 2026-11-12

- **Cron: een cron in een andere tijdzone dan UTC draait weer op tijd.** `CronScheduleResolver::getNextRunAt()` gaf de
  volgende run terug in de tijdzone van de cron. Doctrine slaat `crons.next_run_at` op als kloktijd zonder zone, en
  `CronRepository::findDue()` vergelijkt die met nu in de standaardtijdzone van PHP. Een cron in `Europe/Amsterdam` liep
  daardoor 1 uur (winter) of 2 uur (zomer) achter; `*/5 * * * *` draaide ongeveer eens per uur. De berekening blijft in
  de tijdzone van de cron (`0 3 * * *` blijft over de zomertijd heen 03:00 daar); het resultaat komt terug in de
  standaardtijdzone, en `Cron::setNextRunAt()` zet elke andere tijdzone daar ook naar om. Een `next_run_at` die al is opgeslagen blijft staan tot de eerstvolgende run; daarna klopt hij.

## [0.9.0] - 2026-10-22

- **Nieuwe module FeatureFlag: flags uit master data, een schakelaar per doelgroep.** Een project zet delen van de
  applicatie per doelgroep aan of uit, per omgeving (`docs/feature-flags.md`).
  - De flags zijn de entity `FeatureFlag` (tabel `feature_flags`: `cid`, `name`, `description`) en komen uit master data
    (`bundle:master-data:load`). Of een flag aan staat per doelgroep staat in `feature_flag_audiences` (flag,
    doelgroep-key, `is_on`, `updated_at`, `updated_by`); alleen `FeatureFlagService::switchFlag()` schrijft daarin.
    Geen regel is uit; een onbekende flag of doelgroep is uit.
  - De doelgroepen staan in `project_template.feature_flags.audiences` (key: begint met een letter, hoogstens 20 tekens
    `a-z0-9_`; `label` verplicht; hoogstens één `guest: true`). Een foute config laat het bouwen van de container falen.
  - Een resolver van het project (`FeatureFlagAudienceResolverInterface`) zegt bij welke doelgroepen een ingelogde
    gebruiker hoort; een bezoeker zonder login krijgt de gastdoelgroep. De resolver is verplicht zodra er doelgroepen
    zijn (`RequireFeatureFlagAudienceResolverPass`).
  - `FeatureFlagService`: `isOn($cid)`, `isOnFor($cid, $audience)` (cron en queue), `listCidsOn()`, `switchFlag()`. Bij
    meer doelgroepen staat een flag aan zodra hij voor één ervan aan staat. `#[RequiresFeatureFlag('cid')]` geeft 404
    zolang de flag uit staat, vóór `#[IsGranted]`.
  - Endpoints: `GET /api/feature-flags` (ook voor gasten; het project opent het pad), `GET
    /api/super-admin/feature-flags` en `PUT /api/super-admin/feature-flags/{cid}/audiences/{audience}` met
    `{"on": bool}`. Het project beschermt `GET /api/feature-flags` zelf; de superbeheer-routes vragen `ROLE_SUPER_ADMIN`.
  - Alle standen zijn één item in `cache.app` (`project_template_feature_flag_states`), die pas na het vastleggen van
    een wijziging wordt gewist. Een omzetting binnen de eigen buitenste transactie van het project wist de gedeelde
    cache bij de eerstvolgende flush buiten een transactie, uiterlijk als het request, commando of bericht eindigt
    (terminate, worker-events, reset); een langlopend commando ziet tot dan de oude standen (of tot het vangnet van een
    uur), en een gelijktijdige herlaadactie kan zelden de oude stand opnieuw opslaan. In een cron of handler telt `isOn`
    als gast: gebruik daar `isOnFor`. Gelijktijdig omzetten reserveert de rij met `INSERT ... ON DUPLICATE KEY UPDATE
    id = id`, zonder deadlock. De superbeheer-routes vragen een eigen stateless firewall op `^/api/super-admin` (zie
    docs).
  - **Let op, migratie:** `Version20261019120000` maakt `feature_flags` en `feature_flag_audiences` aan in de database
    van elke consumer. Een eigen tabel met een van die namen moet weg zijn vóór deze migratie draait, en een migratie van het project kan dat niet doen: de migraties van de bundle draaien alfabetisch eerder dan die van het project. Alleen lokaal: verwijder eigen migratie en entity in dezelfde commit als de bundle-update, drop de tabel met de hand (`dbal:run-sql`) en verwijder de rij uit `doctrine_migration_versions`. In een gedeelde omgeving: hernoem of verwijder de tabel daar met de hand vóór het uitrollen (standen zo nodig met de hand overzetten). Zie docs.
  - **Zonder config** komen er twee lege tabellen bij en geeft elke controle `false`. `GET /api/feature-flags` geeft
    `{"featureFlags": []}`, de superbeheer-lijst de flags uit master data zonder doelgroepen en een `PUT` 404. Een
    resolver is dan niet nodig.
  - **Eis bij gebruik:** één gedeelde `cache.app` (bijvoorbeeld Redis) voor alle api- en worker-processen; de standen
    verlopen als vangnet na een uur.
- **Master data: `cid` opslaan en als terugvaloptie zoeken.** `MasterDataHydrator` slaat de `cid` op wanneer de entity
  `setCid()` heeft. Een bestaande entity wordt eerst gezocht op de opgegeven `uniqueFields`, zoals voorheen; vindt dat
  niets (of zijn er geen), dan wordt op `cid` alleen gezocht als het item een `cid` heeft en de entity een `cid`-veld.
  De gevonden regel krijgt de `cid` opgeslagen. Entities zonder `cid`-veld veranderen niet.
- **Cron-uitvoer live in `queue_job_logs`.** `RunCronMessageHandler` gooide de uitvoer van het commando weg (alleen
  bij een fout kwam de error-output in de exception); `stdout` bleef daardoor altijd leeg. De uitvoer (stdout en
  stderr, zoals ze kwamen) gaat nu ongeveer elke seconde naar de eigen log-regel van het bericht, ook als het
  commando daarna een tijd stil is, en blijft na afloop staan. Boven `project_template.queue.max_cron_output_bytes`
  (standaard 1 MB, minimaal 1024) valt het begin weg, zodat het eind (de uitkomst) altijd blijft.
  - `ProcessRunnerInterface::run()` kreeg een optionele `$onOutput`-callback. Zonder callback verandert er niets.
  - Nieuw `Queue\QueueJobLogContext`: de log-regel van het bericht dat nu afgehandeld wordt, zodat een handler
    naar zijn eigen regel kan schrijven. De middleware houdt hem bij; wat de handler erin zet blijft staan en wat
    hij echo't komt erachter.
  - `RunCronMessage` kreeg een optioneel `runId`. Het komt in `message_data`, zodat een met de hand gestarte run
    terug te vinden en live te volgen is.
- **Oude regels in `queue_job_logs` opruimen.** Nu er cron-uitvoer in staat, groeit de tabel bij elke run en niets
  ruimde hem op. Nieuw: `QueueJobLogRepository::removeStartedBefore()` en het commando
  `bundle:queue:remove-old-logs --days=30`. Het draait niet vanzelf: plan het als cron, of ruim op in de eigen
  opschoning van het project.
- **Nieuwe status `queued` in `queue_job_logs`.** De middleware draait ook bij het dispatchen en schreef dan een
  regel `completed`, terwijl er alleen iets op de wachtrij was gezet. Zo'n regel heet nu `queued` (zonder
  `completed_at`); de worker schrijft bij het afhandelen zijn eigen regel, zoals altijd. Wie `completed` telde, telt
  voortaan alleen echt afgehandelde berichten.
- **Cron loopt door bij een logfout.** Lukte het wegschrijven van de uitvoer naar `queue_job_logs` niet (bijvoorbeeld
  een verbroken databaseverbinding), dan stopte de lus in `ProcessRunner` met een exception, terwijl het commando
  doorliep. Nu wordt de fout gelogd (`warning`) en blijft de lus controleren of het proces nog draait; na afloop
  beslist de exitcode zoals altijd en worden `lastRunAt` en `nextRunAt` gezet.
- **Cron-uitvoer begrensd in het geheugen.** `ProcessRunner` houdt nu hooguit twee keer
  `project_template.queue.max_cron_output_bytes` aan uitvoer vast in plaats van alles. Het afkappen (met de
  melding "… (start left out)") is van `RunCronMessageHandler` naar `ProcessRunner` verhuisd; `RunCronMessageHandler`
  kreeg een `LoggerInterface`. Symfony's `Process` houdt zelf nog een kopie bij (`php://temp`), dat verandert niet.
- **Minder vaak wegschrijven bij veel uitvoer.** Elke keer wordt alle uitvoer tot dan toe weggeschreven; dat
  gebeurt nu, naar de grootte van wat wordt weggeschreven, elke seconde tot 64 kB, elke 5 seconden tot 256 kB en daarboven elke 15 seconden.

## [0.8.15] — 2026-09-22

- **`bundle:database:copy` struikelt niet meer over foreign keys.** De tabellen worden gekopieerd in
  de volgorde die MySQL teruggeeft — alfabetisch — en die staat volledig los van de
  foreign-key-afhankelijkheden. Verwijst een tabel naar een tabel die verderop in de lijst staat, dan
  faalt het `CREATE TABLE` met `SQLSTATE[HY000]: General error: 1824 Failed to open the referenced
  table '...'`; de `INSERT ... SELECT` per tabel heeft hetzelfde probleem. `FOREIGN_KEY_CHECKS` gaat
  nu uit voor de duur van de kopie en wordt in een `finally` weer aangezet. Schema's waarvan de FK's
  toevallig alleen naar alfabetisch eerdere tabellen wezen werkten al; een genormaliseerd model was
  niet te kopiëren (RENCO: `accounts` → `customers` → `sales_points` is in geen enkele alfabetische
  volgorde op te lossen).

## [0.8.14] — 2026-07-21

- **Bijlagen in `BrandedEmailMailer::send()`.** Nieuwe optionele `$attachments`-parameter die
  wordt doorgegeven aan `MailService::createAndSend()`. Nodig om mail mét bestand — zoals de
  factuur-PDF — door de gebrande route te sturen in plaats van er een losse, ongebrande mail
  van te maken. Achterwaarts compatibel: zonder de parameter verandert er niets.
- **Vier nieuwe template-keys** met NL default subject/body, zodat álle uitgaande post door
  dezelfde branded shell gaat en per tool bewerkbaar is in het E-mail-templates-admin:
  - `invoice` — factuurmail (referentie, factuurdatum, bedrag; PDF als bijlage)
  - `subscription_upcoming_charge` — aankondiging van een aanstaande incasso
  - `webhook_forward_failure` — operationele melding: webhook definitief niet afgeleverd
  - `daily_sync_summary` — operationele melding: dagelijkse sync-samenvatting

## [0.8.13] — 2026-07-21

- **Kwitantie-template-key** `payment_received` toegevoegd aan `EmailTemplateKey` met NL default
  subject/body (referentie/datum/omschrijving/bedrag). Bedoeld voor de branded betalingsbevestiging
  die payment-api op elke geïncasseerde betaling naar de klant stuurt; verschijnt automatisch in het
  E-mail-templates-admin naast de bestaande lifecycle-keys.

## [0.8.12] — 2026-07-14

- **Pluggable auth-mail-sender.** Nieuw `Auth\Mail\AuthMailSenderInterface` +
  `DefaultAuthMailSender` (huidig gedrag: render + verstuur lokaal). `AuthService` verstuurt
  welkom/wachtwoord-reset/reset-bevestiging nu via die interface, zodat een consumerend project
  z'n systeemmails kan omleiden (bijv. naar een centrale branded mail-service) door de interface
  te aliassen naar een eigen implementatie. Backward compatible: zonder override verandert er niets.
- **Auth-template-keys** toegevoegd aan `EmailTemplateKey` (`welcome`, `password_reset`,
  `password_reset_confirmation`) met NL default subject/body — zo verschijnen ze in het branded
  mailsysteem en het E-mail-templates-admin, naast de bestaande subscription-keys.

## [0.8.11] — 2026-07-14

- **Optionele tweestapsverificatie (TOTP)**, opt-in per gebruiker. Nieuw op de `User`-entity:
  `totpEnabled` + versleutelde `totpSecret`/`totpPendingSecret` en gehashte `totpBackupCodes`
  (migratie `Version20260713120000`, schema-defensief). `TotpService` (secret + otpauth-URI +
  code-verificatie met ±1 tijdvenster, RFC-160-bit secret, herstelcodes) en
  `TwoFactorChallengeService` (kortlevend, tamper-proof challenge via `CredentialEncryptor`).
- Login is nu tweestaps voor 2FA-accounts: `AuthService::login()` geeft bij ingeschakelde 2FA
  een `{ twoFactorRequired, challenge }` i.p.v. een token; `POST /api/auth/2fa/verify`
  (publiek) wisselt challenge + code (TOTP óf eenmalige herstelcode) in voor de echte JWT.
  Gedrag zonder 2FA is ongewijzigd.
- Enrollment-endpoints (JWT-vereist): `POST /api/profile/2fa/setup|enable|disable`,
  `GET /api/profile/2fa/status`. `enable` bevestigt met een geldige code en levert eenmalig
  8 herstelcodes; `disable` vereist een geldige code.
- Nieuwe config `project_template.two_factor.issuer` (default `App`) voor de naam in de
  authenticator-app. Dependency: `spomky-labs/otphp ^11.2`.
- **Consumers moeten `^/api/auth/2fa/verify` publiek maken** in hun `security.yaml`
  (public firewall + `access_control`), zoals in de test-app-referentieconfig.

## [0.8.10] — 2026-07-11

- Nieuw `Mail`-onderdeel voor per-tool abonnement-lifecycle-mails: `EmailTemplate`-entity
  (per `ownerKey` + `templateKey`), `EmailTemplateService` (render + gebrande shell +
  `{{ placeholders }}`, met tool-logo in de header en bedrijfslogo/legal-signatuur —
  naam, adres, KvK/BTW/IBAN — uit de `InvoiceTemplate`) en `BrandedEmailMailer`
  (branding-resolutie + per-tool afzender, achter `enabled`-override). NL-default subjects
  en teksten per lifecycle-status. Migratie: `email_templates` (`Version20260711000000`).

## [0.8.9] — 2026-07-10

- `PaymentApiClient::updateSubscriptionCustomer()` + `PaymentService::updateSubscriptionCustomer()`:
  klantgegevens (factuuradres) van een bestaand abonnement bijwerken via
  `PATCH /api/v1/subscriptions/{id}/customer` — voor backfill en profielwijzigingen.
- `PaymentApiClient::getInvoices()` / `getInvoicePdf()` +
  `PaymentService::getInvoicesForTenant()` / `getInvoicePdfForTenant()`: facturen van een
  tenant ophalen en de PDF downloaden (tool- en gebruiker-gescoped door de payment-api).

## [0.8.8] — 2026-07-10

- **Shopify-module v1**: store koppelen via custom-app-credentials (Admin API-token), geen
  OAuth nodig. Endpoints `POST/GET/DELETE /api/shopify/connection` + `/verify`; credentials
  versleuteld at rest via nieuwe `Shared\Service\CredentialEncryptor`
  (`project_template.encryption_secret`, default `APP_SECRET`). Migratie: `shopify_connections`.
- **Schema-verzoeningsmigratie** `Version20260710000000`: repareert databases die de
  op 9 juni in-place bewerkte migraties al hadden uitgevoerd (tenants/invoice_templates
  adresvelden, invoices `pdf_path` → `pdf_content`). No-op op up-to-date databases.
- Fix: phpcs-overtredingen in de Shopify-module.
- Dev: xdebug/pcov via `php-extension-installer` (PECL-kanaal opgeheven).

## [0.8.7] — 2026-07-10

- `PaymentService::createSubscription()` / `PaymentApiClient::createSubscription()` accepteren
  een optioneel `customer`-object (naam, bedrijfsnaam, e-mail, BTW/KvK, adres) dat naar de
  payment-api wordt doorgestuurd en op gegenereerde facturen belandt.

## [0.8.6] — eerder

- Invoice-module v1 (nummering, BTW, PDF via Gotenberg, templates), mail-attachments,
  payment/subscription-client, cron- en queue-modules. (Historie vóór dit changelog niet
  retroactief uitgewerkt.)
