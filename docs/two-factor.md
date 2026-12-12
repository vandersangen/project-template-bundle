# Tweestapsverificatie (2FA)

Een gebruiker (`User`) of super-admin (`SuperAdminUser`) heeft hoogstens één methode: een authenticator-app (TOTP) of een
code per mail. De methode staat in `two_factor_methods` (bevestigd of nog in opzet), de verstuurde mailcodes staan als
gehashte waarden in `two_factor_codes`. Backup-codes (8 stuks, eenmalig getoond) horen bij beide methoden.

## Modus per gebruikerstype

Een project kent gebruikerstypen en geeft elk een modus (`project_template.two_factor`):

```yaml
project_template:
    two_factor:
        issuer: 'Mijn App'            # naam in de authenticator-app (standaard 'App')
        user_types:                   # sleutel: a-z, daarna hoogstens 19 van a-z, 0-9, _
            default: { mode: optional }
            member: { mode: required }
        email_code:
            length: 6                 # 6 tot en met 9 cijfers
            valid_minutes: 10
            max_attempts: 5           # pogingen per code
            resend_after_seconds: 60  # minimale tijd na een code die nog bruikbaar is
            max_per_hour: 5           # codes per account per uur, ook gebruikte en verlopen
```

Zonder config bestaat er één type `default` met modus `optional`; de `email_code`-waarden hierboven zijn de standaard.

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
| 403 | Instellen bij modus `off`. |
| 409 | Al ingeschakeld; `/api/auth/2fa/resend` of `/api/profile/2fa/email/code` voor een account zonder mailmethode. |
| 422 | Mailmethode voor een account zonder mailadres. |
| 429 | Nieuwe code te snel na de vorige of uurlimiet bereikt (met `Retry-After` en `retryAfter`). |
| 503 | De mail met de code kon niet worden verstuurd (niet bij `/api/auth/login`, zie hieronder). |

### Gedrag bij inloggen

- Binnen `resend_after_seconds` na een eerdere code die nog bruikbaar is (niet gebruikt, niet verlopen, pogingen
  niet op) stuurt een nieuwe login geen nieuwe code: het antwoord heeft `codeSent: false` (de eerdere code of een
  backup-code werkt nog). Is de eerdere code niet meer bruikbaar, dan gaat er meteen een nieuwe. Hetzelfde bij het uurlimiet: de login geeft dan de
  challenge met `codeSent: false`, geen 429. Ook als de mail niet weg kan (geen 503) of het account geen mailadres
  heeft (geen 422) gaat de login door met `codeSent: false`: een backup-code werkt, en `/api/auth/2fa/resend` kan het
  later opnieuw proberen. `codeSent` staat alleen bij de mailmethode.
- De limieten worden gelezen en de nieuwe code opgeslagen in één transactie met een lock op de rij van het account
  (`users` of `super_admin_users`); gelijktijdige verzoeken komen dus niet samen langs de limieten. De mail gaat pas na
  de commit weg.
- Een backup-code wordt verbruikt met een voorwaardelijke `UPDATE` (alleen als de opgeslagen codes nog dezelfde zijn);
  van gelijktijdige verzoeken met dezelfde backup-code slaagt er dus maar één.
- Een backup-code wordt onderscheiden van een methodecode op vorm: precies `length` cijfers is een methodecode, al het
  andere een backup-code. Daarom is `length` hoogstens 9: een backup-code is 10 hexadecimale tekens en kan uit tien
  cijfers bestaan.
- Een gebruiker zonder mailadres kan de mailmethode niet instellen (422).

## Een project met een eigen login

Een project dat `AuthController` niet gebruikt, roept `TwoFactorLoginService` aan en geeft zelf het token uit:

1. Na een geldig wachtwoord: `startAfterPassword($subject)` geeft een `TwoFactorLoginStep` (`COMPLETE`,
   `CODE_REQUIRED` of `SETUP_REQUIRED`).
2. `completeWithCode($challenge, $code)` geeft het `TwoFactorSubject` terug, of `null`; geef dan het eigen token uit.
3. Verder: `resendCode()`, `sendLoginCodeByMail()`, `startSetupWithChallenge()` en `confirmSetupWithChallenge()`.

Geef de methodes met een challenge (`completeWithCode`, `resendCode`, `startSetupWithChallenge`,
`confirmSetupWithChallenge`) als laatste argument het `TwoFactorOwnerType` mee dat de eigen login aanmeldt. Een
challenge van een ander type wordt dan geweigerd vóór er iets gebeurt: er gaat geen code op en er wordt geen methode
bevestigd. De routes van `AuthController` geven `TwoFactorOwnerType::USER` mee; een challenge van een super-admin
krijgt daar 401.

## Super-admins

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
php bin/console bundle:two-factor:reset super-admin rick
```

Dit verwijdert de methode (bevestigd of niet) en alle codes. Onbekend account: exit 1. Vanuit code: `TwoFactorResetService::resetTwoFactorOf()`.
Een super-admin zonder `email` kan alleen TOTP gebruiken.

## Migratie `Version20261211090000`

- Gebruikers met `totp_enabled = 1` en een secret gaan als bevestigde TOTP-methode mee naar `two_factor_methods` (zelfde
  versleutelde secret en backup-hashes).
- Een niet bevestigde opzet (`totp_pending_secret`) vervalt.
- Gebruikers met `totp_enabled = 1` maar zonder secret verliezen de vlag.
- Daarna verdwijnen de `users.totp_*`-kolommen; `super_admin_users` krijgt een optionele `email`.
- `down()` zet de kolommen terug en kopieert alleen bevestigde TOTP van gebruikers; mailmethoden, methoden van
  super-admins en alle codes gaan verloren.
