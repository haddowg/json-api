<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\OpenApi\DocumentMerger;
use haddowg\JsonApi\Remote\Console\RemoteCommands;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RemoteCommands::class)]
#[CoversClass(DocumentMerger::class)]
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
        foreach (['remote/contacts.json', 'remote/organisations.json', 'remote', 'crm.json', 'crm-current.json', 'marketing.json', 'api.json'] as $entry) {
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
    public function mergeWritesOneDocumentFromEachServers(): void
    {
        \file_put_contents($this->directory . '/crm-current.json', Federation::crmDocument(Federation::importedCampaigns()));
        \file_put_contents($this->directory . '/marketing.json', Federation::marketingDocument());

        self::assertSame(0, $this->command('openapi:merge', $this->directory . '/crm-current.json', $this->directory . '/marketing.json', '--out=' . $this->directory . '/api.json', '--title=Acme', '--version=2.0.0', '--server=https://api.acme.test'));
        self::assertStringContainsString('Merged 2 documents into', $this->written($this->stdout));

        $merged = \json_decode((string) \file_get_contents($this->directory . '/api.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($merged);
        self::assertSame(['title' => 'Acme', 'version' => '2.0.0'], \array_intersect_key((array) $merged['info'], ['title' => true, 'version' => true]));
        self::assertSame([['url' => 'https://api.acme.test']], $merged['servers']);

        // crm's contacts relate to notes, which neither server serves.
        self::assertSame(
            \sprintf("Warning: Type \"notes\" is the target of a relation in \"%1\$s/crm-current.json\", \"%1\$s/marketing.json\", but no document describes it as a resource.\n", $this->directory),
            $this->written($this->stderr),
        );
    }

    #[Test]
    public function mergeWarnsOfAMissingServerOrWithStrictFails(): void
    {
        \file_put_contents($this->directory . '/marketing.json', Federation::marketingDocument());
        $arguments = ['openapi:merge', $this->directory . '/marketing.json', '--out=' . $this->directory . '/api.json'];

        self::assertSame(1, $this->command(...[...$arguments, '--strict']));
        self::assertFileDoesNotExist($this->directory . '/api.json');
        $failure = $this->written($this->stderr);
        self::assertStringStartsWith("The merge is missing a server:\n- Type \"contacts\" is described only by copies stamped x-remote in", $failure);
        self::assertStringContainsString('Its owner "crm" is missing from the merge.', $failure);

        self::assertSame(0, $this->command(...$arguments));
        self::assertFileExists($this->directory . '/api.json');
        $warnings = \explode("\n", \trim(\substr($this->written($this->stderr), \strlen($failure))));
        self::assertCount(3, $warnings, 'contacts, organisations and notes');
        foreach ($warnings as $warning) {
            self::assertStringStartsWith('Warning: Type "', $warning);
        }
    }

    #[Test]
    public function mergeFailsNamingBothDocumentsOnAConflict(): void
    {
        \file_put_contents($this->directory . '/marketing.json', Federation::marketingDocument());

        self::assertSame(1, $this->command('openapi:merge', $this->directory . '/crm.json', $this->directory . '/marketing.json', '--out=' . $this->directory . '/api.json'));
        self::assertStringContainsString(\sprintf('"CampaignsAttributes" in "%s/crm.json" is a copy stamped x-remote that differs from the owner\'s in "%s/marketing.json"', $this->directory, $this->directory), $this->written($this->stderr));
        self::assertFileDoesNotExist($this->directory . '/api.json');

        self::assertSame(1, $this->command('openapi:merge', $this->directory . '/missing.json', '--out=' . $this->directory . '/api.json'));
        self::assertStringContainsString('Cannot read the OpenAPI document from', $this->written($this->stderr));
    }

    #[Test]
    public function missingArgumentsPrintTheUsage(): void
    {
        self::assertSame(2, $this->command('openapi:merge', $this->directory . '/crm.json'));
        self::assertSame(2, $this->command('openapi:merge', '--out=' . $this->directory . '/api.json'));
        self::assertSame(2, $this->command('openapi:merge', $this->directory . '/crm.json', $this->directory . '/crm.json', '--out=' . $this->directory . '/api.json'));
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
