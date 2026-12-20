<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;
use Nowo\AiGuardBundle\Domain\Port\ReverseDnsResolverInterface;
use Symfony\Component\Clock\MockClock;

/**
 * A resolver answering from maps (`throw` as a value raises `RDNS_TIMEOUT`); each lookup can advance a mock clock.
 */
final class FakeResolver implements ReverseDnsResolverInterface
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, list<string>|string> $ptr address => names
     * @param array<string, list<string>|string> $forward name => addresses
     */
    public function __construct(public array $ptr = [], public array $forward = [], private ?MockClock $clock = null, private int $secondsPerLookup = 0)
    {
    }

    public function ptr(string $ip): array
    {
        return $this->answer('ptr ' . $ip, $this->ptr[$ip] ?? []);
    }

    public function forward(string $host): array
    {
        return $this->answer('forward ' . $host, $this->forward[$host] ?? []);
    }

    /**
     * @param list<string>|string $answer
     *
     * @return list<string>
     */
    private function answer(string $question, array|string $answer): array
    {
        $this->asked[] = $question;
        if ($this->secondsPerLookup > 0) {
            $this->clock?->sleep($this->secondsPerLookup);
        }
        if ($answer === 'throw') {
            throw new RdnsException('RDNS_TIMEOUT', 'No answer.');
        }

        return (array) $answer;
    }
}
