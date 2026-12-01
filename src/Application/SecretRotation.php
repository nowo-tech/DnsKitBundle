<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;

use function count;

/**
 * Re-seals every token sealed under another key than the box's current one (`nowo:dns-kit:secrets:rotate`, contract
 * section 12.2): keyset pages of `$batch` connections, one short unit per connection under its version (a connection
 * changed meanwhile is skipped and picked up by the next run). A token that does not open is marked invalid; a key
 * that is not configured is left as it is. Operator tool: no tenant gate, no event.
 */
final readonly class SecretRotation
{
    /**
     * Wires the ports.
     */
    public function __construct(
        private DnsConnectionStoreInterface $connections,
        private DnsSecretBoxInterface $box,
        private DnsWriteRunnerInterface $runner,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Runs the rotation.
     *
     * @return array{resealed: int, skipped: int, invalid: int, unavailable: int}
     */
    public function rotate(int $batch = 100): array
    {
        $current = $this->box->currentKeyId();
        $counts  = ['resealed' => 0, 'skipped' => 0, 'invalid' => 0, 'unavailable' => 0];
        $after   = null;
        do {
            $page = $this->connections->sealedWithOtherKey($current, $after, $batch);
            foreach ($page as $record) {
                $after = $record->id->value;
                if ($record->status === ConnectionStatus::Removing) {
                    // Its token was blanked at removal (ZGB-L3); the purge deletes the row.
                    ++$counts['skipped'];

                    continue;
                }
                $context = new SecretContext($record->tenant, $record->id);

                try {
                    $token  = $this->box->unseal($record->sealedToken, $context);
                    $sealed = $this->box->seal($token->reveal(), $context);
                    $done   = $this->runner->write(fn (): bool => $this->connections->update($record->withSealed($sealed, $this->clock->now()), $record->version));
                    ++$counts[$done ? 'resealed' : 'skipped'];
                } catch (DnsSecretUnsealException) {
                    $this->runner->write(fn () => $this->connections->markInvalid($record->tenant, $record->id, $this->clock->now()));
                    ++$counts['invalid'];
                } catch (DnsSecretKeyUnavailableException) {
                    ++$counts['unavailable'];
                } catch (ConcurrencyConflict) {
                    ++$counts['skipped'];
                }
            }
        } while ($page !== [] && count($page) === $batch);

        return $counts;
    }
}
