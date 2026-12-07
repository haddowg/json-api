<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Remote\Console\RemoteCommands;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RemoteCommands::class)]
final class RemoteCommandsTest extends TestCase
{
    private string $directory;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/remote-commands-' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory);
        \file_put_contents($this->directory . '/crm.json', Federation::crmDocument());
        $this->stdout = self::stream();
        $this->stderr = self::stream();
    }

    protected function tearDown(): void
    {
        foreach (['remote/contacts.json', 'remote/organisations.json', 'remote', 'crm.json'] as $entry) {
            $path = $this->directory . '/' . $entry;
            \is_dir($path) ? @\rmdir($path) : @\unlink($path);
        }
        @\rmdir($this->directory);
    }

    #[Test]
    public function importWritesADescriptorPerTypeThatVerifyAccepts(): void
    {
        self::assertSame(0, $this->command('remote:import', $this->directory . '/crm.json', '--types=contacts,organisations', '--owner=crm', '--out=' . $this->directory . '/remote'));
        self::assertFileExists($this->directory . '/remote/contacts.json');
        self::assertSame(Federation::marketingDescriptors()[1]->toJson(), \file_get_contents($this->directory . '/remote/organisations.json'));

        self::assertSame(0, $this->command('remote:verify', $this->directory . '/crm.json', $this->directory . '/remote'));
        self::assertStringContainsString('contacts.json matches its owner.', $this->written($this->stdout));
    }

    #[Test]
    public function verifyFailsWhenTheOwnerHasDrifted(): void
    {
        $this->command('remote:import', $this->directory . '/crm.json', '--types=contacts', '--owner=crm', '--out=' . $this->directory . '/remote');
        $document = (string) \file_get_contents($this->directory . '/crm.json');
        \file_put_contents($this->directory . '/crm.json', \str_replace('"contacts:read"', '"contacts:view"', $document));

        self::assertSame(1, $this->command('remote:verify', $this->directory . '/crm.json', $this->directory . '/remote/contacts.json'));
        self::assertStringContainsString('no longer matches its owner: scopes changed', $this->written($this->stderr));
    }

    #[Test]
    public function verifyFailsWhenTheTypeNoLongerImports(): void
    {
        $this->command('remote:import', $this->directory . '/crm.json', '--types=contacts', '--owner=crm', '--out=' . $this->directory . '/remote');
        \file_put_contents($this->directory . '/crm.json', \str_replace('"fetchCollection.contacts"', '"listContacts"', (string) \file_get_contents($this->directory . '/crm.json')));

        self::assertSame(1, $this->command('remote:verify', $this->directory . '/crm.json', $this->directory . '/remote'));
        self::assertStringContainsString('no longer imports', $this->written($this->stderr));
    }

    #[Test]
    public function anUnreadableDocumentFails(): void
    {
        self::assertSame(1, $this->command('remote:import', $this->directory . '/missing.json', '--types=contacts', '--owner=crm', '--out=' . $this->directory . '/remote'));
        self::assertStringContainsString('Cannot read the owner\'s OpenAPI document', $this->written($this->stderr));
    }

    #[Test]
    public function missingArgumentsPrintTheUsage(): void
    {
        self::assertSame(2, $this->command('remote:import', $this->directory . '/crm.json'));
        self::assertSame(2, $this->command('remote:verify', $this->directory . '/crm.json'));
        self::assertSame(2, $this->command('remote:nothing'));
        self::assertSame(2, $this->command());
        self::assertStringContainsString('Usage:', $this->written($this->stderr));
    }

    private function command(string ...$arguments): int
    {
        return (new RemoteCommands($this->stdout, $this->stderr))->run(\array_values($arguments));
    }

    /**
     * @return resource
     */
    private static function stream()
    {
        $stream = \fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private function written($stream): string
    {
        \rewind($stream);

        return (string) \stream_get_contents($stream);
    }
}
