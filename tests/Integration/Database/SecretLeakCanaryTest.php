<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use LogicException;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\HaliteRegistry;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestStrings;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Throwable;

use function array_map;
use function base64_encode;
use function implode;
use function ini_set;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function rawurlencode;
use function rtrim;
use function serialize;
use function str_contains;
use function strtr;
use function urlencode;
use function var_dump;
use function var_export;

/**
 * The secret-leak canary (contract section 12.3): a fixed fake token flows through check, add, recheck, replace,
 * every write, and the failures 401, 403, 429, 500, timeout and malformed body. Afterwards the canary (raw, base64,
 * base64url, URL-encoded, JSON-escaped) appears nowhere: not in logs, events, audit entries, exceptions (message and
 * trace with arguments), database rows other than the sealed column, dumps of the services, nor in any request but
 * its `Authorization` header. It runs on the sodium box and on the DoctrineEncrypt one (audit ZFN-I1); the console
 * path is in CommandsTest.
 */
final class SecretLeakCanaryTest extends TestCase
{
    /**
     * @return iterable<string, array{0: (callable(): DnsSecretBoxInterface)|null}>
     */
    public static function boxes(): iterable
    {
        yield 'sodium' => [null];
        yield 'doctrine_encrypt' => [static fn (): DnsSecretBoxInterface => new DoctrineEncryptDnsSecretBox(new HaliteRegistry())];
    }

    /**
     * @param (callable(): DnsSecretBoxInterface)|null $box
     */
    #[Test]
    #[DataProvider('boxes')]
    public function theCanaryNeverLeaks(?callable $box): void
    {
        ini_set('zend.exception_ignore_args', '0');
        $h = Harness::fresh($box === null ? null : $box());
        $h->api->addToken(Tokens::CANARY, [Harness::ACC1]);
        $canary = new DnsApiToken(Tokens::CANARY);
        $out    = [];

        $h->connections->check(Harness::ctx(), $canary);
        $conn = $h->connections->add(Harness::ctx(), new ConnectionLabel('Canary'), $canary)->id;
        $h->connections->recheck(Harness::ctx(), $conn);
        $zone = $h->zones->create(Harness::ctx(), $conn, new ZoneName('canary.example'))->zoneId;
        $rec  = $h->records->create(Harness::ctx(), $conn, $zone, new RecordInput(new RecordName('canary.example'), RecordContent::of(RecordType::TXT, 'v=spf1 -all'), new Ttl(1)))->recordId;
        $h->records->update(Harness::ctx(), $conn, $zone, $rec, new RecordPatch(ttl: new Ttl(120)));
        $h->records->delete(Harness::ctx(), $conn, $zone, $rec);

        $failures = [
            FakeCloudflareApi::error(403, 9109),
            new MockResponse('{"success":false}', ['http_code' => 429, 'response_headers' => ['retry-after: 5']]),
            new MockResponse('<html>' . Tokens::CANARY . '</html>', ['http_code' => 500]),
            new MockResponse('', ['error' => 'timeout ' . Tokens::CANARY]),
            new MockResponse('{"success":true,"result":' . json_encode(Tokens::CANARY) . ',', ['http_code' => 200]),
            new MockResponse('{"success":false,"errors":[{"code":1,"message":"bad token ' . Tokens::CANARY . '"}]}', ['http_code' => 400]),
            FakeCloudflareApi::error(401, 9109),
        ];
        foreach ($failures as $failure) {
            $h->api->queue($failure);
            try {
                $h->zones->create(Harness::ctx(), $conn, new ZoneName('fail.example'));
                self::fail('the queued failure');
            } catch (Throwable $e) {
                $out[] = $e->getMessage() . "\n" . $e->getTraceAsString() . "\n" . print_r($e->getTrace(), true);
            }
        }
        // Replace the (now invalid) connection's token with the canary again.
        $h->connections->replaceToken(Harness::ctx(), $conn, $canary, $h->access->load(Harness::ctx(), $conn)->version);

        $out[] = print_r($h->logger->records, true);
        $out[] = print_r($h->events->events, true);
        $out[] = print_r($h->audit->entries, true);
        foreach ($h->audit->entries as $entry) {
            $out[] = (string) json_encode($entry->toArray());
        }
        foreach ($h->connection->fetchAllAssociative('SELECT * FROM ' . (new TableNames())->connection()) as $row) {
            unset($row['token_sealed']);
            $out[] = implode('|', array_map(TestStrings::of(...), $row));
        }
        $out[] = print_r($h->connection->fetchAllAssociative('SELECT * FROM ' . (new TableNames())->writeLog()), true);
        ob_start();
        // The services (the HTTP client is left out: in these tests it is the fake API, which records the requests).
        var_dump($canary, $h->box, $h->access, $h->writes, $h->store, $h->access->load(Harness::ctx(), $conn), $h->connections->list(Harness::ctx()));
        $out[] = (string) ob_get_clean();
        $out[] = var_export($canary, true) . print_r($canary, true) . json_encode($canary) . $canary;
        $out[] = (string) (new CliDumper())->dump((new VarCloner())->cloneVar($canary), true);
        foreach ($h->api->requests as $request) {
            $out[] = $request['method'] . ' ' . $request['url'] . "\n" . $request['body'];
            foreach ($request['headers'] as $header) {
                if (!str_contains($header, 'Authorization: Bearer ')) {
                    $out[] = $header;
                }
            }
        }

        $haystack = implode("\n", $out);
        $forms    = [Tokens::CANARY, base64_encode(Tokens::CANARY), rtrim(strtr(base64_encode(Tokens::CANARY), '+/', '-_'), '='), rawurlencode(Tokens::CANARY), urlencode(Tokens::CANARY), (string) json_encode(Tokens::CANARY), 'GhSaQ7xLm2Rv9TzK4pWn8YcB3hJd6FsA1gEu5NoXqZiV'];
        foreach ($forms as $form) {
            self::assertStringNotContainsString($form === $forms[6] ? 'Q7xLm2Rv9TzK4pWn8YcB3hJd6FsA1gEu5NoXqZiV' : $form, $haystack);
        }
        self::assertStringContainsString('ZiV', $haystack, 'the last four characters are the only part shown');
        try {
            serialize($canary);
            self::fail('never serialised');
        } catch (LogicException) {
        }
        $h->connection->close();
    }
}
