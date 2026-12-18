<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\DependencyInjection;

use DateMalformedStringException;
use DateTimeImmutable;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    private const array TWO_FACTOR_METHODS = ['totp', 'email'];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('project_template');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
            ->scalarNode('mailer_sender')
            ->defaultValue('noreply@example.com')
            ->info('Default sender email address for the mailer service')
            ->end()
            ->arrayNode('payment')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('api_base_url')
                        ->defaultValue('%env(PAYMENT_API_BASE_URL)%')
                        ->info('Base URL of the central payment-api (e.g. http://app.payment-api.localhost:4243)')
                    ->end()
                    ->scalarNode('api_token')
                        ->defaultValue('%env(PAYMENT_API_TOKEN)%')
                        ->info('JWT token used to authenticate against the payment-api')
                    ->end()
                    ->scalarNode('webhook_secret')
                        ->defaultValue('%env(PAYMENT_WEBHOOK_SECRET)%')
                        ->info('Shared secret validated in X-Webhook-Secret header on incoming webhooks')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('shopify')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('api_version')
                        ->defaultValue('2026-01')
                        ->info('Shopify Admin API version used for REST and GraphQL calls')
                    ->end()
                ->end()
            ->end()
            ->scalarNode('encryption_secret')
                ->defaultValue('%env(APP_SECRET)%')
                ->info('Secret used to encrypt stored third-party credentials at rest (defaults to APP_SECRET)')
            ->end()
            ->arrayNode('queue')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('max_cron_output_bytes')
                        ->defaultValue(1048576)
                        ->min(1024)
                        ->info('Most cron output kept in queue_job_logs; beyond it the start is left out')
                    ->end()
                    ->integerNode('cron_timeout_seconds')
                        ->defaultValue(3600)
                        ->min(0)
                        ->info('Longest a cron command may run before it is stopped and the run fails; 0 for no limit')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('feature_flags')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('audiences')
                        ->info('Who a flag can be switched for. Key: a-z, then up to 19 of a-z, 0-9, _; never changed.')
                        ->useAttributeAsKey('key')
                        ->normalizeKeys(false)
                        ->arrayPrototype()
                            ->children()
                                ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                                ->booleanNode('guest')->defaultFalse()->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue(self::hasInvalidAudienceKey(...))
                            ->thenInvalid('An audience key is a-z, then up to 19 of a-z, 0-9 and _: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(self::hasMoreThanOneGuestAudience(...))
                            ->thenInvalid('At most one audience has guest: true: %s')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('two_factor')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('issuer')
                        ->defaultValue('App')
                        ->info('Issuer name shown in the authenticator app for TOTP two-factor entries')
                    ->end()
                    ->arrayNode('methods')
                        ->info('The two-factor methods an account can set up: totp, email or both.')
                        ->performNoDeepMerging()
                        ->requiresAtLeastOneElement()
                        ->defaultValue(self::TWO_FACTOR_METHODS)
                        ->enumPrototype()
                            ->values(self::TWO_FACTOR_METHODS)
                        ->end()
                    ->end()
                    ->arrayNode('user_types')
                        ->info('Kinds of user and their two-factor mode. Key: a-z, then up to 19 of a-z, 0-9, _.')
                        ->useAttributeAsKey('key')
                        ->normalizeKeys(false)
                        ->defaultValue(['default' => ['mode' => 'optional']])
                        ->arrayPrototype()
                            ->children()
                                ->enumNode('mode')
                                    ->values(['off', 'optional', 'required'])
                                    ->isRequired()
                                ->end()
                                ->arrayNode('methods')
                                    ->info('The methods of this user type instead of two_factor.methods; empty: those.')
                                    ->performNoDeepMerging()
                                    ->requiresAtLeastOneElement()
                                    ->enumPrototype()
                                        ->values(self::TWO_FACTOR_METHODS)
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue(self::hasInvalidAudienceKey(...))
                            ->thenInvalid('A user type key is a-z, then up to 19 of a-z, 0-9 and _: %s')
                        ->end()
                    ->end()
                    ->arrayNode('email_code')
                        ->addDefaultsIfNotSet()
                        ->children()
                            // At most 9: a backup code is 10 hex characters, and a 10-digit one must not pass for a
                            // mail code.
                            ->integerNode('length')->defaultValue(6)->min(6)->max(9)->end()
                            ->integerNode('valid_minutes')->defaultValue(10)->min(1)->end()
                            ->integerNode('max_attempts')->defaultValue(5)->min(1)->end()
                            ->integerNode('resend_after_seconds')->defaultValue(60)->min(0)->end()
                            ->integerNode('max_per_hour')->defaultValue(5)->min(1)->end()
                            ->scalarNode('password_reset_url')
                                ->info('Linked from the login code mail of a user who did not sign in; null: no link.')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('super_admin_password_reset_url')
                                ->info('As password_reset_url, for a super admin; null: no link for a super admin.')
                                ->defaultNull()
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('verify_limit')
                        ->info('Attempts at a second factor: per account and IP at login, else per account.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode('limit')->defaultValue(5)->min(1)->end()
                            ->scalarNode('interval')
                                ->defaultValue('5 minutes')
                                ->validate()
                                    ->ifTrue(self::isInvalidInterval(...))
                                    ->thenInvalid('The interval is a time span such as "5 minutes": %s')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('verify_limit_per_account')
                        ->info('Attempts at a second factor at login per account, of all addresses together.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode('limit')->defaultValue(30)->min(1)->end()
                            ->scalarNode('interval')
                                ->defaultValue('1 hour')
                                ->validate()
                                    ->ifTrue(self::isInvalidInterval(...))
                                    ->thenInvalid('The interval is a time span such as "1 hour": %s')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * @param mixed $interval The interval as configured.
     *
     * @return bool Whether the interval is not a time span of at least a second, as the rate limiter reads it.
     */
    private static function isInvalidInterval(mixed $interval): bool
    {
        if (!is_string($interval) || $interval === '') {
            return true;
        }

        $start = new DateTimeImmutable('@0');

        try {
            $end = $start->modify(sprintf('+%s', $interval));
        } catch (DateMalformedStringException) {
            return true;
        }

        return $end->getTimestamp() <= $start->getTimestamp();
    }

    /**
     * @param array<array-key, mixed> $audiences The audiences, by key.
     *
     * @return bool Whether a key does not start with a-z or is not at most 20 characters of a-z, 0-9 and _ (the
     *              length of its column). The leading letter keeps PHP from turning a key such as 2026 into an int.
     */
    private static function hasInvalidAudienceKey(array $audiences): bool
    {
        foreach (array_keys($audiences) as $key) {
            if (preg_match('/^[a-z][a-z0-9_]{0,19}$/', (string) $key) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $audiences The audiences, by key.
     *
     * @return bool Whether more than one audience is the audience of a visitor without login.
     */
    private static function hasMoreThanOneGuestAudience(array $audiences): bool
    {
        $guestAudiences = array_filter(
            $audiences,
            self::isGuestAudience(...),
        );

        return count($guestAudiences) > 1;
    }

    /**
     * @param mixed $audience The settings of one audience.
     *
     * @return bool
     */
    private static function isGuestAudience(mixed $audience): bool
    {
        return is_array($audience) && ($audience['guest'] ?? false) === true;
    }
}
