<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Error;

use haddowg\JsonApi\Schema\Link\ErrorLinks;

/**
 * A single JSON:API error object.
 *
 * Construct-only and immutable: every member is supplied at construction. All
 * members are optional per the spec; absent string members are the empty string
 * and absent structured members are `null`, and each is omitted from
 * {@see transform()} accordingly. Use named arguments for readable construction:
 * `new Error(status: '404', code: 'NOT_FOUND', title: 'Resource not found')`.
 *
 * `title` and `detail` are message *templates*: the render layer interpolates
 * `{placeholder}` tokens in them from `$context` (locale-invariant, occurrence-
 * specific values such as a media type or an id), so an
 * {@see ErrorMessageResolverInterface} can supply a localized replacement template
 * keyed by the stable `$code`. `$context` is interpolation input only — it is
 * @internal and never serialized to the wire.
 *
 * `$detailVariant` names a more specific `detail` translation, such as
 * `ATTRIBUTE_VALUE_INVALID.date_time` for a date-time a write got wrong, which an
 * {@see ErrorDetailVariantResolverInterface} is asked for before the code's own. It is
 * never serialized either.
 *
 * @see https://jsonapi.org/format/1.1/#error-objects
 */
final readonly class Error
{
    /**
     * @param array<string, mixed>              $meta
     * @param array<string, scalar|\Stringable> $context
     */
    public function __construct(
        public string $id = '',
        public string $status = '',
        public string $code = '',
        public string $title = '',
        public string $detail = '',
        public ?ErrorSource $source = null,
        public ?ErrorLinks $links = null,
        public array $meta = [],
        public array $context = [],
        public string $detailVariant = '',
    ) {}

    /**
     * This error at another `source`, every other member kept.
     */
    public function withSource(?ErrorSource $source): self
    {
        return new self($this->id, $this->status, $this->code, $this->title, $this->detail, $source, $this->links, $this->meta, $this->context, $this->detailVariant);
    }

    /**
     * This error with another `meta`, every other member kept.
     *
     * @param array<string, mixed> $meta
     */
    public function withMeta(array $meta): self
    {
        return new self($this->id, $this->status, $this->code, $this->title, $this->detail, $this->source, $this->links, $meta, $this->context, $this->detailVariant);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function transform(): array
    {
        $content = [];

        if ($this->id !== '') {
            $content['id'] = $this->id;
        }

        if ($this->meta !== []) {
            $content['meta'] = $this->meta;
        }

        $links = $this->links?->transform() ?? [];
        if ($links !== []) {
            $content['links'] = $links;
        }

        if ($this->status !== '') {
            $content['status'] = $this->status;
        }

        if ($this->code !== '') {
            $content['code'] = $this->code;
        }

        if ($this->title !== '') {
            $content['title'] = $this->title;
        }

        if ($this->detail !== '') {
            $content['detail'] = $this->detail;
        }

        $source = $this->source?->transform() ?? [];
        if ($source !== []) {
            $content['source'] = $source;
        }

        return $content;
    }
}
