<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionAdded;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionChecked;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRelabelled;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionTokenReplaced;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsDataEraserInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * {@see DnsConnectionServiceInterface}: the guard first, the provider check outside any unit, then one short unit
 * (unique label, per-tenant slot cap, version), and the event and audit entry after it (contract sections 8, 10, 12).
 * Stateless.
 */
final readonly class DnsConnectionService implements DnsConnectionServiceInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsKitGuard $guard,
        private ProviderRegistry $providers,
        private DnsConnectionStoreInterface $connections,
        private ConnectionAccess $access,
        private DnsSecretBoxInterface $box,
        private DnsWriteRunnerInterface $runner,
        private DnsWriteExecutor $writes,
        private DnsKitSettingsProviderInterface $settings,
        private DnsIdGeneratorInterface $ids,
        private ClockInterface $clock,
        private ?DnsDataEraserInterface $eraser = null,
        private ?DnsConnectionPurgeQueueInterface $purges = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function check(DnsCommandContext $context, #[SensitiveParameter] DnsApiToken $token, ?ProviderKey $provider = null): TokenCheck
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections);
        $this->writes->assertNoTransaction();

        return $this->providers->get($provider ?? $this->providers->defaultKey())->verifyToken($token);
    }

    /**
     * {@inheritDoc}
     */
    public function add(DnsCommandContext $context, ConnectionLabel $label, #[SensitiveParameter] DnsApiToken $token, ?ProviderKey $provider = null): ConnectionView
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections);
        $max = $this->settings->settings()->maxConnectionsPerTenant;
        if ($this->connections->count($context->tenant) >= $max) {
            throw new DnsLimitExceededException();
        }
        $key   = $provider ?? $this->providers->defaultKey();
        $check = $this->verified($key, $token);

        $id     = new ConnectionId($this->ids->next());
        $sealed = $this->box->seal($token->reveal(), new SecretContext($context->tenant, $id));
        $record = ConnectionRecord::create($id, $context->tenant, $key, $label, $sealed, $token->last4(), $check, $context->actor, $this->clock->now());
        $this->runner->write(fn () => $this->connections->insert($record, $max));

        $this->writes->publish(new DnsConnectionAdded($context->tenant, $context->actor, $id, $this->clock->now(), $key, $record->tokenLast4));

        return ConnectionView::of($record);
    }

    /**
     * {@inheritDoc}
     */
    public function replaceToken(DnsCommandContext $context, ConnectionId $id, #[SensitiveParameter] DnsApiToken $token, int $expectedVersion): ConnectionView
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections, new DnsSubjectRef($id));
        $current = $this->access->load($context, $id);
        $this->assertVersion($current, $expectedVersion);
        $check = $this->verified($current->provider, $token);

        $sealed  = $this->box->seal($token->reveal(), new SecretContext($context->tenant, $id));
        $updated = $current->withToken($sealed, $token->last4(), $check, $context->actor, $this->clock->now());
        $this->store($updated, $expectedVersion);

        $this->writes->publish(new DnsConnectionTokenReplaced($context->tenant, $context->actor, $id, $this->clock->now(), $current->provider, $current->tokenLast4, $updated->tokenLast4));

        return ConnectionView::of($updated);
    }

    /**
     * {@inheritDoc}
     */
    public function relabel(DnsCommandContext $context, ConnectionId $id, ConnectionLabel $label, int $expectedVersion): ConnectionView
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections, new DnsSubjectRef($id));
        // ZFN-L4: its event and audit entry must follow the commit, so it never runs inside a host transaction (D8).
        $this->writes->assertNoTransaction();
        $current = $this->access->load($context, $id);
        $this->assertVersion($current, $expectedVersion);
        $updated = $current->withLabel($label, $context->actor, $this->clock->now());
        $this->store($updated, $expectedVersion);

        $this->writes->publish(new DnsConnectionRelabelled($context->tenant, $context->actor, $id, $this->clock->now(), $current->provider));

        return ConnectionView::of($updated);
    }

    /**
     * {@inheritDoc}
     */
    public function remove(DnsCommandContext $context, ConnectionId $id, int $expectedVersion): void
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections, new DnsSubjectRef($id));
        // ZFN-L4: its event and audit entry must follow the commit, so it never runs inside a host transaction (D8).
        $this->writes->assertNoTransaction();
        $current = $this->access->load($context, $id);
        $this->assertVersion($current, $expectedVersion);
        $eraser = $this->eraser;
        if (!$eraser instanceof DnsDataEraserInterface) {
            if (!$this->runner->write(fn (): bool => $this->connections->delete($context->tenant, $id, $expectedVersion))) {
                throw $this->connections->find($context->tenant, $id) instanceof ConnectionRecord ? new StaleDnsRecordException() : new DnsNotFoundException();
            }
            $this->writes->publish(new DnsConnectionRemoved($context->tenant, $context->actor, $id, $this->clock->now(), $current->provider));

            return;
        }

        // 0.2.0 (contract section 10, audit ZFY-F4): mark removing (version) and blank the sealed token in the same
        // unit (ZGB-L3) — the connection is then gone everywhere — and hand the chunked deletion of its snapshot and
        // row to the purge queue (Messenger, else `connection:purge` / the Scheduler bridge): never a large delete
        // inside this call.
        $now = $this->clock->now();
        if (!$this->runner->write(static fn (): bool => $eraser->markRemoving($context->tenant, $id, $expectedVersion, $now))) {
            throw $this->connections->find($context->tenant, $id) instanceof ConnectionRecord ? new StaleDnsRecordException() : new DnsNotFoundException();
        }
        $this->writes->publish(new DnsConnectionRemoved($context->tenant, $context->actor, $id, $this->clock->now(), $current->provider));
        $this->handOffPurge($context, $id);
    }

    /**
     * {@inheritDoc}
     */
    public function recheck(DnsCommandContext $context, ConnectionId $id): ConnectionView
    {
        $this->guard->authorize($context, DnsPermission::ManageConnections, new DnsSubjectRef($id));
        $current = $this->access->load($context, $id);
        $this->writes->assertNoTransaction();
        $check = $this->providers->get($current->provider)->verifyToken($this->access->open($current));
        $now   = $this->clock->now();
        $this->runner->write(fn (): bool => $this->connections->applyCheck($context->tenant, $id, $check, $now));

        $this->writes->publish(new DnsConnectionChecked($context->tenant, $context->actor, $id, $now, $current->provider, $check->status, $check->scopes));

        return ConnectionView::of($this->access->load($context, $id));
    }

    /**
     * {@inheritDoc}
     */
    public function list(DnsCommandContext $context): array
    {
        $this->guard->authorize($context, DnsPermission::View);
        $views = [];
        foreach ($this->connections->listByTenant($context->tenant) as $record) {
            // A connection being removed is gone for everyone; a connection the person may not view is left out.
            if ($record->status !== ConnectionStatus::Removing && $this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($record->id))) {
                $views[] = ConnectionView::of($record);
            }
        }

        return $views;
    }

    /**
     * Hands the purge of a removed connection to the queue. The removal is committed by then, so a queue that cannot
     * take it (transport down, a handler run inline that fails) is logged and never fails the call (ZGB-L1):
     * `nowo:dns-kit:connection:purge` or the Scheduler bridge finishes every connection left `removing`.
     */
    private function handOffPurge(DnsCommandContext $context, ConnectionId $id): void
    {
        try {
            $this->purges?->enqueue($context->tenant, $id);
        } catch (Throwable $e) {
            $this->logger?->warning('DNS kit could not hand off the purge of a removed connection; connection:purge finishes it.', ['connection' => $id->value, 'exception_class' => ExceptionClass::of($e)]);
        }
    }

    /**
     * Checks a token before it is stored (no unit open): only an active token is accepted.
     *
     * @throws DnsAuthenticationException
     */
    private function verified(ProviderKey $provider, #[SensitiveParameter] DnsApiToken $token): TokenCheck
    {
        $this->writes->assertNoTransaction();
        $check = $this->providers->get($provider)->verifyToken($token);
        if ($check->status !== TokenStatus::Active) {
            throw new DnsAuthenticationException();
        }

        return $check;
    }

    /**
     * A stale form is refused before any provider call.
     *
     * @throws StaleDnsRecordException
     */
    private function assertVersion(ConnectionRecord $current, int $expectedVersion): void
    {
        if ($current->version !== $expectedVersion) {
            throw new StaleDnsRecordException();
        }
    }

    /**
     * Writes a changed connection under its version.
     *
     * @throws StaleDnsRecordException
     */
    private function store(ConnectionRecord $updated, int $expectedVersion): void
    {
        if (!$this->runner->write(fn (): bool => $this->connections->update($updated, $expectedVersion))) {
            throw new StaleDnsRecordException();
        }
    }
}
