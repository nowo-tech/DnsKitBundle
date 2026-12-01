<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\TransactionContract\ConcurrencyConflict;
use SensitiveParameter;

/**
 * Tenant connections (contract section 8): label + sealed token. Permission `ManageConnections` (list: `View`). A
 * token is checked before it is stored and is never returned.
 */
interface DnsConnectionServiceInterface
{
    /**
     * Checks a token without storing anything (*Test connection*).
     *
     * @throws DnsKitException
     */
    public function check(DnsCommandContext $context, #[SensitiveParameter] DnsApiToken $token, ?ProviderKey $provider = null): TokenCheck;

    /**
     * Checks and stores a new connection.
     *
     * @throws DnsKitException `DNS_004` when the token is not active, `DNS_001` for a duplicate label, `DNS_012` at the cap
     * @throws ConcurrencyConflict
     */
    public function add(DnsCommandContext $context, ConnectionLabel $label, #[SensitiveParameter] DnsApiToken $token, ?ProviderKey $provider = null): ConnectionView;

    /**
     * Checks and stores a new token for a connection.
     *
     * @throws DnsKitException `DNS_010` when the version changed
     * @throws ConcurrencyConflict
     */
    public function replaceToken(DnsCommandContext $context, ConnectionId $id, #[SensitiveParameter] DnsApiToken $token, int $expectedVersion): ConnectionView;

    /**
     * Renames a connection.
     *
     * @throws DnsKitException `DNS_010` when the version changed, `DNS_001` for a duplicate label
     * @throws ConcurrencyConflict
     */
    public function relabel(DnsCommandContext $context, ConnectionId $id, ConnectionLabel $label, int $expectedVersion): ConnectionView;

    /**
     * Removes a connection and its sealed token.
     *
     * @throws DnsKitException `DNS_010` when the version changed
     * @throws ConcurrencyConflict
     */
    public function remove(DnsCommandContext $context, ConnectionId $id, int $expectedVersion): void;

    /**
     * Checks a stored connection's token again and keeps the newer result.
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict
     */
    public function recheck(DnsCommandContext $context, ConnectionId $id): ConnectionView;

    /**
     * The tenant's connections the context may view (`View` for the list, then per connection: a connection a
     * listener or a per-object checker refuses is left out; 0.2.0), without the ones being removed.
     *
     * @throws DnsKitException
     *
     * @return list<ConnectionView>
     */
    public function list(DnsCommandContext $context): array;
}
