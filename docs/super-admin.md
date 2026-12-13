# SuperAdmin-module

De SuperAdmin-module biedt een afgeschermd gedeelte van de applicatie met **eigen gebruikers en form-login**. Alleen SuperAdmin-gebruikers kunnen hierbij; gewone applicatiegebruikers (JWT/User) hebben geen toegang.

## Onderdelen

- **Eigen gebruikers**: entity `SuperAdminUser`, tabel `super_admin_users` (email, password, createdAt). Het
  e-mailadres is de login en het adres voor de 2FA-code per mail (`docs/two-factor.md`).
- **Login**: formulier op `/super-admin/login` (e-mailadres + wachtwoord). Na succesvolle login: session; toegang tot alles onder `/super-admin`.
- **Cron-beheer**: webinterface op `/super-admin/crons` en REST API op `/super-admin/api/crons`. Beide alleen bereikbaar na SuperAdmin-login.

## Configuratie (applicatie)

Voeg in de app in `config/packages/security.yaml` het volgende toe.

### 1. Password hasher voor SuperAdminUser

```yaml
security:
    password_hashers:
        # ... bestaande hashers ...
        VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser: 'auto'
```

### 2. User provider voor SuperAdmin

```yaml
    providers:
        # ... bestaande providers ...
        super_admin_provider:
            entity:
                class: VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser
                property: email
```

### 3. Firewall voor SuperAdmin

```yaml
    firewalls:
        # ... bestaande firewalls (api, public, etc.) ...

        super_admin:
            pattern: ^/super-admin
            provider: super_admin_provider
            form_login:
                login_path: super_admin_login
                check_path: super_admin_login
                enable_csrf: true
            logout:
                path: super_admin_logout
                target: super_admin_login
```

### 4. Access control

```yaml
    access_control:
        # ... bestaande regels ...
        - { path: ^/super-admin/login, roles: PUBLIC_ACCESS }
        - { path: ^/super-admin, roles: ROLE_SUPER_ADMIN }
```

De route `super_admin_login` moet overeenkomen met de login-URL (GET/POST `/super-admin/login`). De bundle levert die route.

## Migratie

Draai de migraties van de bundle zodat de tabel `super_admin_users` wordt aangemaakt:

```bash
php bin/console doctrine:migrations:migrate
```

## Eerste SuperAdmin-gebruiker

Er is geen standaard-gebruiker. Maak minimaal één SuperAdmin-user aan met:

```bash
php bin/console bundle:super-admin:create
```

Het commando vraagt een e-mailadres (moet geldig zijn en mag nog niet bestaan) en een wachtwoord van minimaal 12
tekens.

## E-mailadres wijzigen

```bash
php bin/console bundle:super-admin:change-email <huidige-gebruikersnaam-of-adres> <nieuw-adres>
```

Het commando werkt vóór en na migratie `Version20261211090000` (die `super_admin_users.username` omzet naar `email`):
het gebruikt de kolom die de tabel heeft. Het nieuwe adres moet geldig zijn en mag niet al bij een andere super-admin
horen. Vóór die migratie is dit de manier om een gebruikersnaam die geen e-mailadres is om te zetten; de migratie
stopt anders (zie `docs/two-factor.md`).

## Overzicht URLs

| URL | Toegang |
|-----|--------|
| `/super-admin/login` | Iedereen (loginformulier) |
| `/super-admin/logout` | Ingelogde SuperAdmin (logout) |
| `/super-admin/crons` | SuperAdmin (cron-webinterface) |
| `/super-admin/api/crons` | SuperAdmin (cron REST API) |
