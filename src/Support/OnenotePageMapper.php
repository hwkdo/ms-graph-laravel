<?php

declare(strict_types=1);

namespace Hwkdo\MsGraphLaravel\Support;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

final class OnenotePageMapper
{
    /**
     * @param  list<mixed>  $items
     * @return list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>
     */
    public static function fromPayloadList(array $items, string $pagesRequestUrl): array
    {
        $pages = [];

        foreach ($items as $page) {
            if (! is_array($page)) {
                continue;
            }

            $mapped = self::fromPayload($page, $pagesRequestUrl);
            if ($mapped !== null) {
                $pages[] = $mapped;
            }
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}|null
     */
    public static function fromPayload(array $page, string $pagesRequestUrl): ?array
    {
        $id = $page['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return null;
        }

        $contentUrl = OnenoteGraphUrl::pageContentUrl($pagesRequestUrl, $id, trim((string) ($page['contentUrl'] ?? '')));
        if ($contentUrl === '') {
            return null;
        }

        $title = trim((string) ($page['title'] ?? ''));

        return [
            'id' => $id,
            'title' => $title !== '' ? $title : 'Ohne Titel',
            'contentUrl' => $contentUrl,
            'lastModifiedAt' => self::modifiedAt($page['lastModifiedDateTime'] ?? null),
        ];
    }

    public static function modifiedAt(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance(DateTimeImmutable::createFromInterface($value))
                ->utc()
                ->startOfSecond()
                ->format('Y-m-d\TH:i:s\Z');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value)->utc()->startOfSecond()->format('Y-m-d\TH:i:s\Z');
    }
}
