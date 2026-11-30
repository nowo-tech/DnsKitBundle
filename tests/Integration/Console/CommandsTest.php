<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Console;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\RecordingLogger;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function base64_encode;
use function implode;
use function json_encode;
use function preg_match;
use function print_r;
use function rawurlencode;
use function substr;

/**
 * The console commands (contract section 20, S1): add (token from STDIN, never an argument), list, check, zones, remove,
 * secrets rotation and the schema check, through the kernel.
 */
final class CommandsTest extends KernelTestCase
{
    #[Test]
    public function theConnectionLifecycleRunsFromTheConsole(): void
    {
        $this->boot();
        $api   = $this->service('test.fake_api', FakeCloudflareApi::class);
        $token = Tokens::random();
        $api->addToken($token, [Harness::ACC1]);
        $api->addZone(Harness::ACC1, 'example.com');

        $add = $this->tester('nowo:dns-kit:connection:add', [$token]);
        self::assertSame(Command::SUCCESS, $add->execute(['label' => 'Main', '--tenant' => 'acme', '--actor' => 'ops'], ['interactive' => false]), $add->getDisplay());
        self::assertSame(1, preg_match('/Connection ([0-9a-f-]{36}) added/', $add->getDisplay(), $m));
        self::assertStringNotContainsString($token, $add->getDisplay());
        $id = $m[1];

        $list = $this->tester('nowo:dns-kit:connection:list');
        self::assertSame(Command::SUCCESS, $list->execute(['--tenant' => 'acme']));
        self::assertStringContainsString('****' . substr($token, -4), $list->getDisplay());

        $check = $this->tester('nowo:dns-kit:connection:check');
        self::assertSame(Command::SUCCESS, $check->execute(['id' => $id, '--tenant' => 'acme']));
        self::assertStringContainsString('zone_read', $check->getDisplay());

        $zones = $this->tester('nowo:dns-kit:zones:list');
        self::assertSame(Command::SUCCESS, $zones->execute(['connection' => $id, '--tenant' => 'acme']));
        self::assertStringContainsString('example.com', $zones->getDisplay());
        self::assertSame(Command::FAILURE, $zones->execute(['connection' => $id, '--tenant' => 'acme', '--cursor' => 'x']));
        self::assertStringContainsString('DNS_001', $zones->getDisplay());

        $remove = $this->tester('nowo:dns-kit:connection:remove');
        self::assertSame(Command::FAILURE, $remove->execute(['id' => $id, '--tenant' => 'acme']));
        self::assertSame(Command::FAILURE, $remove->execute(['id' => $id, '--tenant' => 'acme', '--expected-version' => '9']));
        self::assertStringContainsString('DNS_010', $remove->getDisplay());
        self::assertSame(Command::SUCCESS, $remove->execute(['id' => $id, '--tenant' => 'acme', '--expected-version' => '1']));
        self::assertSame(Command::FAILURE, $check->execute(['id' => $id, '--tenant' => 'acme']));
        self::assertSame(Command::SUCCESS, $list->execute([]), 'the default single tenant');
    }

    #[Test]
    public function theTokenPromptIsHiddenAndPagesContinue(): void
    {
        $this->boot();
        $api   = $this->service('test.fake_api', FakeCloudflareApi::class);
        $token = Tokens::random();
        $api->addToken($token, [Harness::ACC1]);
        for ($i = 0; $i < 51; ++$i) {
            $api->addZone(Harness::ACC1, 'zone' . $i . '.example');
        }
        $add  = $this->tester('nowo:dns-kit:connection:add', [$token]);
        $code = $add->execute(['label' => 'Main', '--tenant' => 'acme'], ['interactive' => true]);
        self::assertStringNotContainsString($token, $add->getDisplay());
        self::assertSame(Command::SUCCESS, $code, $add->getDisplay());
        self::assertSame(1, preg_match('/Connection ([0-9a-f-]{36}) added/', $add->getDisplay(), $m));
        $zones = $this->tester('nowo:dns-kit:zones:list');
        self::assertSame(Command::SUCCESS, $zones->execute(['connection' => $m[1], '--tenant' => 'acme']));
        self::assertStringContainsString('Next page: --cursor=2', $zones->getDisplay());
    }

    /**
     * Audit ZFN-I1: the canary read from STDIN, added, then refused by the provider (printed by
     * `CommandSupport::fail`), never appears in the output, the logs or the exception messages.
     */
    #[Test]
    public function theCanaryNeverLeaksFromTheConsole(): void
    {
        $this->boot();
        $api = $this->service('test.fake_api', FakeCloudflareApi::class);
        $api->addToken(Tokens::CANARY, [Harness::ACC1]);
        $out = [];
        $add = $this->tester('nowo:dns-kit:connection:add', [Tokens::CANARY]);
        self::assertSame(Command::SUCCESS, $add->execute(['label' => 'Canary', '--tenant' => 'acme'], ['interactive' => false]), $add->getDisplay());
        $out[] = $add->getDisplay();
        $api->queue(FakeCloudflareApi::error(401, 9109));
        $again = $this->tester('nowo:dns-kit:connection:add', [Tokens::CANARY]);
        self::assertSame(Command::FAILURE, $again->execute(['label' => 'Second', '--tenant' => 'acme'], ['interactive' => false]));
        self::assertStringContainsString('DNS_', $again->getDisplay());
        $out[] = $again->getDisplay();
        $list  = $this->tester('nowo:dns-kit:connection:list');
        $list->execute(['--tenant' => 'acme']);
        $out[]    = $list->getDisplay();
        $out[]    = print_r($this->service('logger', RecordingLogger::class)->records, true);
        $haystack = implode("\n", $out);
        foreach ([Tokens::CANARY, base64_encode(Tokens::CANARY), rawurlencode(Tokens::CANARY), (string) json_encode(Tokens::CANARY)] as $form) {
            self::assertStringNotContainsString($form, $haystack);
        }
        self::assertStringContainsString('****' . substr(Tokens::CANARY, -4), $haystack);
    }

    #[Test]
    public function failuresArePrintedAsCodes(): void
    {
        $this->boot(['gate' => 'test.checker']);
        $add = $this->tester('nowo:dns-kit:connection:add');
        self::assertSame(Command::FAILURE, $add->execute(['label' => 'Main', '--tenant' => 'acme'], ['interactive' => false]));
        self::assertStringContainsString('DNS_001', $add->getDisplay(), 'no token on STDIN');
        self::assertSame(Command::FAILURE, $add->execute(['label' => 'Main', '--tenant' => 'acme', '--provider' => 'nope'], ['interactive' => false]));
        $this->service('test.checker', GrantChecker::class)->disabled = ['acme'];
        self::assertSame(Command::FAILURE, $this->tester('nowo:dns-kit:connection:list')->execute(['--tenant' => 'acme']));
    }

    #[Test]
    public function secretsRotateAndSchemaCheck(): void
    {
        $this->boot();
        $schema = $this->tester('nowo:dns-kit:schema-check');
        self::assertSame(Command::SUCCESS, $schema->execute([]), $schema->getDisplay());
        $rotate = $this->tester('nowo:dns-kit:secrets:rotate');
        self::assertSame(Command::SUCCESS, $rotate->execute(['--batch' => '10']));
        // A row sealed under an older key that is no longer configured: reported, kept.
        $this->connection()->insert((new TableNames())->connection(), [
            'id'           => '01936f2a-0000-7000-8000-00000000000c', 'tenant_id' => 'acme', 'provider' => 'cloudflare', 'label' => 'Old', 'label_key' => 'old', 'slot' => 1,
            'token_sealed' => 'v1.k0.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'token_key_id' => 'k0', 'token_last4' => 'abcd', 'token_status' => 'active', 'scopes' => '{}', 'accounts' => '[]',
            'status'       => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'version' => 1,
        ]);
        self::assertSame(Command::FAILURE, $rotate->execute([]));
        self::assertStringContainsString('unavailable', $rotate->getDisplay());

        $this->connection()->executeStatement('DROP TABLE ' . (new TableNames())->writeLog());
        $this->connection()->executeStatement('DROP INDEX nowo_dns_connection_tenant_status' . ($this->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' ON nowo_dns_connection' : ''));
        $this->connection()->executeStatement('ALTER TABLE ' . (new TableNames())->connection() . ' DROP COLUMN status');
        self::assertSame(Command::FAILURE, $schema->execute([]));
        self::assertStringContainsString('nowo_dns_write_log', $schema->getDisplay());
        self::assertStringContainsString('nowo_dns_connection.status', $schema->getDisplay());
    }

    /**
     * @param list<string> $inputs lines of the input stream (the token)
     */
    private function tester(string $name, array $inputs = ['']): CommandTester
    {
        self::assertNotNull($this->kernel);
        $tester = new CommandTester((new Application($this->kernel))->find($name));
        $tester->setInputs($inputs);

        return $tester;
    }
}
