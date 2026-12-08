<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\Serialization;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An empty PHP array in an operation example is an empty list in the JSON, and an empty
 * object where the field's schema is an object.
 */
#[CoversClass(Serialization::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
final class EmptyExampleValueTest extends TestCase
{
    #[Test]
    public function anEmptyListExampleRendersAsAList(): void
    {
        $attributes = $this->readAttributes([
            ArrayList::make('tags')->of('string')->example([])->build(),
            ArrayList::make('blocks')->of(Obj::make('block')->fields(Str::make('text')))->example([[]])->build(),
        ]);

        self::assertSame('[]', \json_encode($attributes->tags));
        self::assertSame('[{}]', \json_encode($attributes->blocks));
    }

    #[Test]
    public function anEmptyObjectExampleRendersAsAnObject(): void
    {
        $attributes = $this->readAttributes([
            Obj::make('settings')->fields(Str::make('theme'))->example([])->build(),
            ArrayHash::make('labels')->example([])->build(),
            Obj::make('profile')->fields(
                ArrayList::make('aliases')->of('string'),
                Obj::make('extra')->fields(Str::make('note')),
            )->example(['aliases' => [], 'extra' => []])->build(),
        ]);

        self::assertSame('{}', \json_encode($attributes->settings));
        self::assertSame('{}', \json_encode($attributes->labels));
        self::assertSame('{"aliases":[],"extra":{}}', \json_encode($attributes->profile));
    }

    #[Test]
    public function aWriteExampleShapesItsValuesTheSameWay(): void
    {
        $document = $this->document([ArrayList::make('tags')->of('string')->example([])->build()]);

        self::assertSame('[]', \json_encode($document->paths->{'/articles'}->post->requestBody->content->{'application/vnd.api+json'}->example->data->attributes->tags));
    }

    #[Test]
    public function aSuppliedExampleEncodesAsJsonEncodeWould(): void
    {
        $document = $this->document([Str::make('title')->build()], ['create' => new OperationExample(request: ['data' => ['type' => 'articles', 'attributes' => ['title' => 'Hi']], 'meta' => ['tags' => [], 'extra' => new \stdClass()]])]);

        self::assertSame(
            '{"tags":[],"extra":{}}',
            \json_encode($document->paths->{'/articles'}->post->requestBody->content->{'application/vnd.api+json'}->example->meta),
        );
    }

    #[Test]
    public function convertingAnExampleKeepsListsAndObjectsApart(): void
    {
        self::assertSame('{"a":[],"b":{},"c":[{"d":[]}]}', \json_encode(Serialization::convertExample(['a' => [], 'b' => new \stdClass(), 'c' => [['d' => []]]])));
        // The value-object maps keep rendering an empty map as an object.
        self::assertSame('{}', \json_encode(Serialization::convert([])));
    }

    /**
     * @param list<\haddowg\JsonApi\Resource\Field\FieldInterface> $fields
     */
    private function readAttributes(array $fields): \stdClass
    {
        $attributes = $this->document($fields)->paths->{'/articles/{id}'}->get->responses->{'200'}->content->{'application/vnd.api+json'}->example->data->attributes;
        self::assertInstanceOf(\stdClass::class, $attributes);

        return $attributes;
    }

    /**
     * @param list<\haddowg\JsonApi\Resource\Field\FieldInterface> $fields
     * @param array<string, OperationExample|false>                 $operationExamples
     */
    private function document(array $fields, array $operationExamples = []): \stdClass
    {
        $document = \json_decode((new OpenApiProjector())->project(new FakeServerMetadata(
            'Examples',
            '1',
            [FakeTypeMetadata::resource('articles', [Id::make()->example('art-1')->build(), ...$fields], operationExamples: $operationExamples)],
            servers: [new Server('https://api.example.com')],
            generatesExamples: true,
        ))->toJsonString(), false, 512, \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $document);

        return $document;
    }
}
