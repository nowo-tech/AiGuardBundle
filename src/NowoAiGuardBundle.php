<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle;

use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AiGuardZonePass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AuditSinkPass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\ChallengeRequirementsPass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\RuntimeSettingsPass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\SharedRangesSecretPass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\UiRequirementsPass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function array_key_exists;
use function array_key_first;
use function is_array;
use function is_dir;
use function is_string;

/**
 * AI traffic guard for Symfony: recognises AI crawlers and fetchers from a reviewed catalog, verifies their claims
 * against the IP ranges their operators publish (spoofed claims are caught), and applies per-zone policy (allow, log,
 * block) in `observe` mode first. No database query and no network call on the request path; decisions are written
 * after the response, minimised (keyed hash of the IP prefix, no raw address).
 *
 * 0.1 ships scope 1 (AI crawlers), the policy model, the catalog sync and the decision storage; 0.2 adds the admin
 * pages (`ui.enabled`), runtime policy, the `challenge` action (proof-of-work interstitial, opt-in per zone) and
 * appeals (`appeals.enabled`); then browser agents (0.3), API / MCP clients (0.4) and the text scorer (0.5).
 *
 * @author Héctor Franco Aceituno
 * @copyright 2026 Nowo.tech
 */
final class NowoAiGuardBundle extends AbstractBundle
{
    /** Configuration root and service / parameter prefix. */
    public const ALIAS = 'nowo_ai_guard';

    /** Translation domain. */
    public const TRANSLATION_DOMAIN = 'NowoAiGuardBundle';

    /** Twig namespace of the templates (REQ-TWIG-002): `@NowoAiGuardBundle/...`, overrides in `templates/bundles/NowoAiGuardBundle/`. */
    public const TWIG_NAMESPACE = 'NowoAiGuardBundle';

    /** Doctrine mapping name. */
    public const MAPPING_NAME = 'NowoAiGuardBundle';

    protected string $extensionAlias = self::ALIAS;

    /**
     * The bundle's resources live in `src/Resources`.
     */
    public function getPath(): string
    {
        return __DIR__;
    }

    /**
     * Adds the `#[AiGuardZone]` pass and the admin-page requirements.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new AiGuardZonePass());
        $container->addCompilerPass(new UiRequirementsPass());
        $container->addCompilerPass(new RuntimeSettingsPass());
        $container->addCompilerPass(new AuditSinkPass());
        $container->addCompilerPass(new ChallengeRequirementsPass());
        $container->addCompilerPass(new SharedRangesSecretPass());
    }

    /**
     * The strict configuration tree.
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        ConfigurationTree::define($definition->rootNode());
    }

    /**
     * Registers the Twig namespace and the read-only mapping of the bundle tables (XML by default, attributes on
     * request) on the configured entity manager, so schema tools, migrations and a host's drift gate see them.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('twig')) {
            $paths   = [];
            $project = $builder->hasParameter('kernel.project_dir') ? $builder->getParameter('kernel.project_dir') : null;
            if (is_string($project) && is_dir($project . '/templates/bundles/' . self::TWIG_NAMESPACE)) {
                $paths[$project . '/templates/bundles/' . self::TWIG_NAMESPACE] = self::TWIG_NAMESPACE;
            }
            $paths[__DIR__ . '/Resources/views'] = self::TWIG_NAMESPACE;
            $builder->prependExtensionConfig('twig', ['paths' => $paths]);
        }
        $this->prependFormProfile($builder);
        $this->prependAltchaProfile($builder);
        if (!$builder->hasExtension('doctrine')) {
            return;
        }
        $manager = null;
        $mapping = 'xml';
        $store   = 'dbal';
        foreach ($builder->getExtensionConfig(self::ALIAS) as $config) {
            $doctrine = is_array($config) && is_array($config['doctrine'] ?? null) ? $config['doctrine'] : [];
            if (array_key_exists('entity_manager', $doctrine)) {
                $manager = is_string($doctrine['entity_manager']) && $doctrine['entity_manager'] !== '' ? $doctrine['entity_manager'] : null;
            }
            if (($doctrine['mapping'] ?? null) === 'attribute') {
                $mapping = 'attribute';
            }
            if (is_array($config) && is_array($config['decisions'] ?? null) && ($config['decisions']['store'] ?? null) === 'none') {
                $store = 'none';
            }
        }
        if ($store === 'none') {
            return;
        }
        $manager ??= $this->defaultEntityManager($builder);
        $builder->prependExtensionConfig('doctrine', ['orm' => ['entity_managers' => [$manager => ['mappings' => [self::MAPPING_NAME => [
            'type'      => $mapping,
            'dir'       => $mapping === 'xml' ? __DIR__ . '/Resources/config/doctrine' : __DIR__ . '/Infrastructure/Doctrine/Entity',
            'prefix'    => 'Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity',
            'is_bundle' => false,
        ]]]]]]);
    }

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        ServiceDefinitions::register($builder, $config);
    }

    /**
     * The FormKit profile of the admin forms (labels in the bundle domain), unless the host declares it.
     */
    private function prependFormProfile(ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('nowo_form_kit')) {
            return;
        }
        foreach ($builder->getExtensionConfig('nowo_form_kit') as $config) {
            if (is_array($config) && is_array($config['profiles'] ?? null) && array_key_exists(FormProfile::NAME, $config['profiles'])) {
                return;
            }
        }
        $builder->prependExtensionConfig('nowo_form_kit', ['profiles' => [FormProfile::NAME => [
            'alias'              => FormProfile::NAME,
            'translation_domain' => self::TRANSLATION_DOMAIN,
            'auto_placeholder'   => false,
            'auto_help'          => false,
            'defaults'           => ['attr' => ['class' => 'nowo-ui-input'], 'row_attr' => []],
        ]]]);
    }

    /**
     * The proof-of-work profile of the challenges (`challenge.altcha_profile`, default `ai_guard`: the difficulty of
     * the bundle's `default` profile), unless the host declares it.
     */
    private function prependAltchaProfile(ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('nowo_altcha_type')) {
            return;
        }
        $name = 'ai_guard';
        foreach ($builder->getExtensionConfig(self::ALIAS) as $config) {
            if (is_array($config) && is_array($config['challenge'] ?? null) && is_string($config['challenge']['altcha_profile'] ?? null)) {
                $name = $config['challenge']['altcha_profile'];
            }
        }
        foreach ($builder->getExtensionConfig('nowo_altcha_type') as $config) {
            if (is_array($config) && is_array($config['profiles'] ?? null) && array_key_exists($name, $config['profiles'])) {
                return;
            }
        }
        $builder->prependExtensionConfig('nowo_altcha_type', ['profiles' => [$name => ['cost' => 5000, 'counter_min' => 5000, 'counter_max' => 10000, 'expires' => '+10 minutes']]]);
    }

    /**
     * The host's default entity manager name: `doctrine.orm.default_entity_manager`, else the first declared one, else
     * `default` (DoctrineBundle's own rule).
     */
    private function defaultEntityManager(ContainerBuilder $builder): string
    {
        $first = null;
        foreach ($builder->getExtensionConfig('doctrine') as $doctrine) {
            $orm = is_array($doctrine) && is_array($doctrine['orm'] ?? null) ? $doctrine['orm'] : [];
            if (is_string($orm['default_entity_manager'] ?? null) && $orm['default_entity_manager'] !== '') {
                return $orm['default_entity_manager'];
            }
            if ($first === null && is_array($orm['entity_managers'] ?? null) && $orm['entity_managers'] !== []) {
                $first = (string) array_key_first($orm['entity_managers']);
            }
        }

        return $first ?? 'default';
    }
}
