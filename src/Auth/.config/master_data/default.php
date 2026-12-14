<?php

declare(strict_types=1);

use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType as TwoFactorMethodTypeCid;

/**
 * Auth module - the two-factor method types, loaded in every environment by bundle:master-data:load.
 *
 * A type is matched on its cid, so loading again updates its name. Migration Version20261211090000 inserts the same
 * rows, so the types exist as soon as the database is migrated.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
return [
    'twoFactorMethodTypes' => [
        [
            'class' => TwoFactorMethodType::class,
            'cid' => TwoFactorMethodTypeCid::TOTP->value,
            'name' => 'Authenticator-app',
        ],
        [
            'class' => TwoFactorMethodType::class,
            'cid' => TwoFactorMethodTypeCid::EMAIL->value,
            'name' => 'Code per mail',
        ],
    ],
];
