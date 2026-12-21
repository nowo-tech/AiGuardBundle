<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiGuardBundle\Application\Purger;
use Nowo\AiGuardBundle\Application\Rdns\RdnsCandidateCapture;
use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RdnsRunLockInterface;
use Nowo\AiGuardBundle\Domain\Port\ReverseDnsResolverInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalRdnsCandidateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Infrastructure\Rdns\DnsResolver;
use Nowo\AiGuardBundle\Infrastructure\Rdns\FileRunLock;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CatalogSyncCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\RdnsVerifyCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_values;

/**
 * Registers the reverse-DNS check (0.2.1, `rdns.enabled`): the candidate store (the bundle's tables), the resolver
 * (built-in client or `rdns.resolver`), the verifier of the sync and of `nowo:ai-guard:rdns:verify`, the capture of
 * the edge listener (after the response), the purge of candidates and negatives, and the classifier's positive TTL.
 * While it is off only the candidate store of the purge is registered (with `decisions.store: dbal`), which deletes
 * every leftover row: claims of entries without a range feed then stay `declared_bot` as in 0.2.0.
 *
 * @phpstan-type RdnsConfig array{enabled: bool, max_candidates: int, max_candidates_per_network: int, candidate_ttl: int, positive_ttl: int, negative_ttl: int, lookup_timeout: float, max_lookups: int, run_budget: int, max_verified_per_entry: int, resolver: ?string, nameservers: list<string>}
 */
final class RdnsDefinitions
{
    /**
     * Registers the services (after the commands, the listener, the classifier and the purger).
     *
     * @param array<string, mixed> $config the processed configuration
     */
    public static function register(ContainerBuilder $container, array $config, Reference $clock, Reference $events, Reference $logger): void
    {
        /** @var array{rdns: RdnsConfig, privacy: array{ip_hash_secret: string}, decisions: array{store: string}, catalog: array{snapshot_path: string}} $config */
        $rdns = $config['rdns'];
        if ($config['decisions']['store'] === 'dbal') {
            // The purge clears the tables whatever rdns.enabled says, so turning the check off leaves no raw address
            // behind (audit ZNW-L3).
            $container->setDefinition(DbalRdnsCandidateStore::class, new Definition(DbalRdnsCandidateStore::class, [
                new Reference(ServiceDefinitions::P . 'connection'),
                new Reference(TableNames::class),
                new Reference(WriteRunnerInterface::class),
                !$rdns['enabled'],
                $logger,
            ]));
            $container->setAlias(RdnsCandidateStoreInterface::class, DbalRdnsCandidateStore::class);
            $container->getDefinition(Purger::class)
                ->setArgument('$rdns', new Reference(RdnsCandidateStoreInterface::class))
                ->setArgument('$candidateTtl', $rdns['candidate_ttl'])
                ->setArgument('$rdnsEnabled', $rdns['enabled']);
        }
        if (!$rdns['enabled']) {
            return;
        }
        $container->setDefinition(FileRunLock::class, new Definition(FileRunLock::class, [$config['catalog']['snapshot_path'] . '.rdns.lock']));
        $container->setAlias(RdnsRunLockInterface::class, FileRunLock::class);
        $container->setDefinition(DnsResolver::class, new Definition(DnsResolver::class, [array_values($rdns['nameservers']), $rdns['lookup_timeout']]));
        $container->setAlias(ReverseDnsResolverInterface::class, $rdns['resolver'] ?? DnsResolver::class);
        $container->setDefinition(RdnsVerifier::class, (new Definition(RdnsVerifier::class, [
            new Reference(CatalogDataInterface::class),
            new Reference(RangesStoreInterface::class),
            new Reference(RdnsCandidateStoreInterface::class),
            new Reference(ReverseDnsResolverInterface::class),
            $events,
            $clock,
            $config['privacy']['ip_hash_secret'],
            $rdns['candidate_ttl'],
            $rdns['positive_ttl'],
            $rdns['negative_ttl'],
            $rdns['max_lookups'],
            $rdns['run_budget'],
            $rdns['max_verified_per_entry'],
        ]))->setArgument('$logger', $logger)->setArgument('$lock', new Reference(RdnsRunLockInterface::class))->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        $container->setDefinition(RdnsCandidateCapture::class, new Definition(RdnsCandidateCapture::class, [
            new Reference(RdnsCandidateStoreInterface::class),
            $clock,
            $config['privacy']['ip_hash_secret'],
            $rdns['max_candidates'],
            $rdns['max_candidates_per_network'],
        ]));
        $container->getDefinition(RequestClassifier::class)->setArgument('$rdnsTtl', $rdns['positive_ttl']);
        if ($container->hasDefinition(AiGuardListener::class)) {
            $container->getDefinition(AiGuardListener::class)->setArgument('$rdns', new Reference(RdnsCandidateCapture::class));
        }
        $container->getDefinition(CatalogSyncCommand::class)->setArgument('$rdns', new Reference(RdnsVerifier::class));
        $container->setDefinition(RdnsVerifyCommand::class, (new Definition(RdnsVerifyCommand::class, [new Reference(RdnsVerifier::class)]))
            ->addTag('console.command', ['command' => ServiceDefinitions::commandName(RdnsVerifyCommand::class)]));
    }
}
