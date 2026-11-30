<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;

/**
 * Loads a tenant's connection by `(tenant, id)` (a foreign or removing one is "not found", `DNS_002`) and opens its
 * token for one call. No opened token is kept anywhere: the caller holds it in a local variable for that call only.
 */
final readonly class ConnectionAccess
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
     * The tenant's connection (any status but removing).
     *
     * @throws DnsNotFoundException
     */
    public function load(DnsCommandContext $context, ConnectionId $id): ConnectionRecord
    {
        $record = $this->connections->find($context->tenant, $id);
        if (!$record instanceof ConnectionRecord || $record->status === ConnectionStatus::Removing) {
            throw new DnsNotFoundException();
        }

        return $record;
    }

    /**
     * The tenant's connection for a provider call: active only (`DNS_004` when it needs a new token).
     *
     * @throws DnsNotFoundException
     * @throws DnsAuthenticationException
     */
    public function loadActive(DnsCommandContext $context, ConnectionId $id): ConnectionRecord
    {
        $record = $this->load($context, $id);
        if (!$record->isActive()) {
            throw new DnsAuthenticationException();
        }

        return $record;
    }

    /**
     * Opens the connection's token. A value that does not open marks the connection invalid ("needs a new token");
     * an unavailable key changes nothing.
     *
     * @throws DnsSecretUnsealException
     * @throws DnsSecretKeyUnavailableException
     */
    public function open(ConnectionRecord $record): DnsApiToken
    {
        try {
            return $this->box->unseal($record->sealedToken, new SecretContext($record->tenant, $record->id));
        } catch (DnsSecretUnsealException $e) {
            try {
                $this->runner->write(fn () => $this->connections->markInvalid($record->tenant, $record->id, $this->clock->now()));
            } catch (ConcurrencyConflict) {
                // Best effort: the next open marks it again.
            }

            throw $e;
        }
    }
}
