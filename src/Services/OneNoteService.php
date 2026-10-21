<?php

declare(strict_types=1);

namespace Hwkdo\MsGraphLaravel\Services;

use Hwkdo\MsGraphLaravel\Authentication\OnenoteAccountAuthenticationProvider;
use Hwkdo\MsGraphLaravel\Exceptions\OneNoteGraphRequestException;
use Hwkdo\MsGraphLaravel\Interfaces\MsGraphOneNoteServiceInterface;
use Hwkdo\MsGraphLaravel\Interfaces\OnenoteDelegatedTokenInterface;
use Hwkdo\MsGraphLaravel\Support\GraphExceptionMessage;
use Hwkdo\MsGraphLaravel\Support\OnenoteGraphPacer;
use Hwkdo\MsGraphLaravel\Support\OnenoteGraphUrl;
use Hwkdo\MsGraphLaravel\Support\OnenotePageMapper;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Microsoft\Graph\BatchRequestBuilder;
use Microsoft\Graph\Core\Requests\BatchRequestContent;
use Microsoft\Graph\Core\Requests\BatchRequestItem;
use Microsoft\Graph\Generated\Groups\Item\Onenote\OnenoteRequestBuilder as GroupOnenoteRequestBuilder;
use Microsoft\Graph\Generated\Models\CopyNotebookModel;
use Microsoft\Graph\Generated\Models\Notebook;
use Microsoft\Graph\Generated\Models\ODataErrors\ODataError;
use Microsoft\Graph\Generated\Models\OnenotePageCollectionResponse;
use Microsoft\Graph\Generated\Models\OnenoteSectionCollectionResponse;
use Microsoft\Graph\Generated\Models\SectionGroupCollectionResponse;
use Microsoft\Graph\Generated\Users\Item\Onenote\Notebooks\GetNotebookFromWebUrl\GetNotebookFromWebUrlPostRequestBody;
use Microsoft\Graph\Generated\Users\Item\Onenote\OnenoteRequestBuilder as UserOnenoteRequestBuilder;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\HttpMethod;
use Microsoft\Kiota\Abstractions\RequestInformation;
use Psr\Http\Message\StreamInterface;
use Throwable;

class OneNoteService implements MsGraphOneNoteServiceInterface
{
    public function __construct(
        private OnenoteDelegatedTokenInterface $onenoteTokens,
        private ?OnenoteGraphPacer $pacer = null,
    ) {}

    /**
     * @return list<array{id: string, name: string, sectionsUrl: string, sectionGroupsUrl: string, webUrl: string, ownerUserId: string}>
     */
    public function listNotebooks(Authenticatable $actor, string $ownerType, string $ownerId): array
    {
        $response = $this->onenote($actor, $ownerType, $ownerId)->notebooks()->get()->wait();

        return $this->mapNotebooks($response?->getValue() ?? []);
    }

    /**
     * @return array{requestUrl: string, sections: list<array{id: string, name: string, pagesUrl: string}>}
     */
    public function listSections(Authenticatable $actor, string $sectionsUrl, string $sectionGroupsUrl, string $webUrl = ''): array
    {
        $resolved = $this->resolveNotebookUrls($actor, $webUrl);
        if ($resolved !== null) {
            [$sectionsUrl, $sectionGroupsUrl] = $resolved;
        }

        $sections = $this->mapSections($this->collection(
            $actor,
            $sectionsUrl,
            OnenoteSectionCollectionResponse::class,
        ), $sectionsUrl);

        if (trim($sectionGroupsUrl) !== '') {
            try {
                $sections = array_merge($sections, $this->sectionsInGroups($actor, $sectionGroupsUrl, '', 0));
            } catch (Throwable) {
                // Abschnittsgruppen bleiben optional, die direkten Abschnitte sind bereits geladen.
            }
        }

        return [
            'requestUrl' => $sectionsUrl,
            'sections' => $sections,
        ];
    }

    /**
     * @return array{requestUrl: string, pages: list<array{id: string, title: string, contentUrl: string}>}
     */
    public function listPages(Authenticatable $actor, string $pagesUrl, string $notebookWebUrl = '', string $fallbackOwnerId = ''): array
    {
        $ownerUserId = OnenoteGraphUrl::personalOwnerUpn($notebookWebUrl) ?? $this->personalSiteOwnerId($actor, $pagesUrl);
        $candidates = OnenoteGraphUrl::pageListCandidates($pagesUrl, $ownerUserId, $fallbackOwnerId);
        $lastException = null;
        $attempts = [];

        foreach ($candidates as $candidate) {
            try {
                return [
                    'requestUrl' => $candidate,
                    'pages' => $this->mapPages($this->collection($actor, OnenoteGraphUrl::withPageSize($candidate), OnenotePageCollectionResponse::class), $candidate),
                ];
            } catch (OneNoteGraphRequestException $exception) {
                $lastException = $exception;
                $attempts[] = $candidate.' → '.$exception->getMessage();
                if (! $this->isRetriableOnenoteError($exception)) {
                    break;
                }
            }
        }

        if ($lastException instanceof OneNoteGraphRequestException) {
            throw new OneNoteGraphRequestException(
                $candidates[0] ?? $lastException->requestUrl,
                implode("\n", $attempts),
                $lastException,
            );
        }

        throw new InvalidArgumentException('Für diesen Abschnitt hat Graph keine Seitenadresse geliefert.');
    }

    /**
     * @param  list<string>  $pagesUrls
     * @return array{
     *     pages: array<string, array{requestUrl: string, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>}>,
     *     failures: array<string, string>,
     *     batches: int
     * }
     */
    public function listPagesBatch(Authenticatable $actor, array $pagesUrls, string $fallbackOwnerId = ''): array
    {
        /** @var array<string, array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}> $pending */
        $pending = [];

        foreach ($pagesUrls as $pagesUrl) {
            if (! is_string($pagesUrl) || trim($pagesUrl) === '') {
                continue;
            }

            $candidates = OnenoteGraphUrl::pageListCandidates($pagesUrl, null, $fallbackOwnerId);
            if ($candidates === []) {
                continue;
            }

            $pending[$pagesUrl] = [
                'next' => OnenoteGraphUrl::withPageSize($candidates[0]),
                'candidates' => $candidates,
                'candidateIndex' => 0,
                'pages' => [],
                'requestUrl' => $candidates[0],
                'attempts' => 0,
            ];
        }

        $pages = [];
        $failures = [];
        $batches = 0;

        while ($pending !== []) {
            $chunkKeys = array_slice(array_keys($pending), 0, $this->pacer()->batchSize());
            $chunk = [];
            foreach ($chunkKeys as $key) {
                $chunk[$key] = $pending[$key];
            }

            if ($batches > 0) {
                $this->pacer()->pauseBetweenBatches();
            }
            $batches++;

            try {
                $responses = $this->executePageBatch($chunk);
            } catch (OneNoteGraphRequestException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                if (! $this->pacer()->isRateLimit($exception)) {
                    throw new OneNoteGraphRequestException(
                        (string) ($chunkKeys[0] ?? ''),
                        GraphExceptionMessage::resolve($exception, 'OneNote-Abruf fehlgeschlagen.'),
                        $exception,
                    );
                }

                $this->retryRateLimitedChunk($chunk, $pending, $failures, $exception);

                continue;
            }

            foreach ($chunk as $originalUrl => $state) {
                $this->applyPageBatchResponse(
                    $originalUrl,
                    $state,
                    $responses[$originalUrl] ?? [
                        'status' => 0,
                        'json' => [],
                        'headers' => [],
                        'message' => 'Keine Antwort von Graph.',
                    ],
                    $pending,
                    $pages,
                    $failures,
                );
            }
        }

        return [
            'pages' => $pages,
            'failures' => $failures,
            'batches' => $batches,
        ];
    }

    public function getPageHtml(Authenticatable $actor, string $contentUrl): string
    {
        $request = $this->graphRequest($contentUrl);
        $stream = $this->attempt(function () use ($request): mixed {
            return $this->graph()->getRequestAdapter()->sendPrimitiveAsync($request, StreamInterface::class, [
                'XXX' => [ODataError::class, 'createFromDiscriminatorValue'],
            ])->wait();
        }, $contentUrl);

        if (! $stream instanceof StreamInterface) {
            return '';
        }

        return $stream->getContents();
    }

    private function personalSiteOwnerId(Authenticatable $actor, string $pagesUrl): ?string
    {
        $siteKey = OnenoteGraphUrl::siteKeyFromPagesUrl($pagesUrl);
        if ($siteKey === null) {
            return null;
        }

        $url = 'https://graph.microsoft.com/v1.0/sites/'.$siteKey;

        try {
            $site = $this->graphJson($actor, $url.'?$select=webUrl');
        } catch (Throwable) {
            $site = null;
        }

        $webUrl = is_array($site) ? ($site['webUrl'] ?? null) : null;
        if (is_string($webUrl)) {
            $upn = OnenoteGraphUrl::personalOwnerUpn($webUrl);
            if ($upn !== null) {
                return $upn;
            }
        }

        try {
            $drive = $this->graphJson($actor, $url.'/drive?$select=owner');
        } catch (Throwable) {
            return null;
        }

        $ownerId = is_array($drive) ? ($drive['owner']['user']['id'] ?? null) : null;

        return is_string($ownerId) && $ownerId !== '' ? $ownerId : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function graphJson(Authenticatable $actor, string $url): ?array
    {
        $request = new RequestInformation;
        $request->httpMethod = HttpMethod::GET;
        $request->urlTemplate = '{+baseurl}';
        $request->pathParameters[RequestInformation::$RAW_URL_KEY] = $url;
        $stream = $this->graph()->getRequestAdapter()->sendPrimitiveAsync($request, StreamInterface::class, [
            'XXX' => [ODataError::class, 'createFromDiscriminatorValue'],
        ])->wait();

        if (! $stream instanceof StreamInterface) {
            return null;
        }

        $payload = json_decode($stream->getContents(), true);

        return is_array($payload) ? $payload : null;
    }

    private function isRetriableOnenoteError(OneNoteGraphRequestException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, '40007')
            || str_contains($message, '20102')
            || str_contains($message, 'UnknownError')
            || str_contains($message, 'No HTTP resource was found');
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function resolveNotebookUrls(Authenticatable $actor, string $webUrl): ?array
    {
        $webUrl = trim($webUrl);
        if ($webUrl === '') {
            return null;
        }

        $body = new GetNotebookFromWebUrlPostRequestBody;
        $body->setWebUrl($webUrl);

        try {
            $notebook = $this->graph()
                ->me()
                ->onenote()
                ->notebooks()
                ->getNotebookFromWebUrl()
                ->post($body)
                ->wait();
        } catch (Throwable) {
            return null;
        }

        if (! $notebook instanceof CopyNotebookModel) {
            return null;
        }

        $sectionsUrl = trim((string) $notebook->getSectionsUrl());
        if ($sectionsUrl === '') {
            return null;
        }

        return [$sectionsUrl, trim((string) $notebook->getSectionGroupsUrl())];
    }

    /**
     * @return list<array{id: string, name: string, pagesUrl: string}>
     */
    private function sectionsInGroups(Authenticatable $actor, string $groupsUrl, string $prefix, int $depth): array
    {
        if ($depth > 5) {
            return [];
        }

        $sections = [];
        $groups = $this->collection($actor, $groupsUrl, SectionGroupCollectionResponse::class);

        foreach ($groups as $group) {
            $name = trim((string) $group->getDisplayName());
            $label = $prefix !== '' && $name !== '' ? $prefix.' / '.$name : ($name !== '' ? $name : $prefix);
            $sectionsUrl = trim((string) $group->getSectionsUrl());

            if ($sectionsUrl !== '') {
                foreach ($this->mapSections($this->collection($actor, $sectionsUrl, OnenoteSectionCollectionResponse::class), $sectionsUrl) as $section) {
                    $sections[] = [
                        'id' => $section['id'],
                        'name' => $label !== '' ? $label.' / '.$section['name'] : $section['name'],
                        'pagesUrl' => $section['pagesUrl'],
                    ];
                }
            }

            $nestedUrl = trim((string) $group->getSectionGroupsUrl());
            if ($nestedUrl !== '') {
                $sections = array_merge($sections, $this->sectionsInGroups($actor, $nestedUrl, $label, $depth + 1));
            }
        }

        return $sections;
    }

    /**
     * @param  class-string<OnenoteSectionCollectionResponse|SectionGroupCollectionResponse|OnenotePageCollectionResponse>  $responseClass
     * @return list<object>
     */
    private function collection(Authenticatable $actor, string $url, string $responseClass): array
    {
        $items = [];
        $next = $url;
        $page = 0;

        while ($next !== '' && $page < 100) {
            if ($page > 0) {
                $this->pacer()->pauseBetweenPages();
            }

            $response = $this->attempt(function () use ($next, $responseClass): mixed {
                return $this->graph()->getRequestAdapter()->sendAsync(
                    $this->graphRequest($next),
                    [$responseClass, 'createFromDiscriminatorValue'],
                    ['XXX' => [ODataError::class, 'createFromDiscriminatorValue']],
                )->wait();
            }, $next);

            foreach ($response?->getValue() ?? [] as $item) {
                $items[] = $item;
            }

            $next = trim((string) $response?->getOdataNextLink());
            $page++;
        }

        if ($next !== '') {
            throw new OneNoteGraphRequestException($next, 'Die OneNote-Liste ist unvollständig.');
        }

        return $items;
    }

    /**
     * @param  array<string, array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}>  $chunk
     * @return array<string, array{status: int, json: array<string, mixed>, headers: array<string, mixed>, message: string}>
     */
    private function executePageBatch(array $chunk): array
    {
        $items = [];
        $originalUrls = [];
        $graph = $this->graph();

        foreach ($chunk as $originalUrl => $state) {
            $item = new BatchRequestItem($this->graphRequest($state['next']), (string) count($items));
            $originalUrls[$item->getId()] = $originalUrl;
            $items[] = $item;
        }

        $content = new BatchRequestContent($items);
        $batchResponse = (new BatchRequestBuilder($graph->getRequestAdapter()))
            ->postAsync($content)
            ->wait();

        if ($batchResponse === null) {
            throw new OneNoteGraphRequestException(
                (string) array_key_first($chunk),
                'Keine Antwort von Graph.',
            );
        }

        $parsed = [];
        foreach ($content->getRequests() as $request) {
            $originalUrl = $originalUrls[$request->getId()] ?? null;
            if (! is_string($originalUrl)) {
                continue;
            }

            try {
                $item = $batchResponse->getResponse($request->getId());
            } catch (Throwable) {
                $parsed[$originalUrl] = [
                    'status' => 0,
                    'json' => [],
                    'headers' => [],
                    'message' => 'Keine Antwort von Graph.',
                ];

                continue;
            }

            $raw = $item->getBody()?->getContents() ?? '';
            $json = json_decode($raw, true);
            if (! is_array($json) && $raw !== '') {
                $decoded = base64_decode($raw, true);
                if (is_string($decoded)) {
                    $json = json_decode($decoded, true);
                }
            }

            $payload = is_array($json) ? $json : [];
            $status = (int) $item->getStatusCode();
            $parsed[$originalUrl] = [
                'status' => $status,
                'json' => $payload,
                'headers' => $item->getHeaders() ?? [],
                'message' => $status >= 400 ? $this->odataMessage($payload, $raw) : '',
            ];
        }

        return $parsed;
    }

    /**
     * @param  array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}  $state
     * @param  array{status: int, json: array<string, mixed>, headers: array<string, mixed>, message: string}  $response
     * @param  array<string, array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}>  $pending
     * @param  array<string, array{requestUrl: string, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>}>  $pages
     * @param  array<string, string>  $failures
     */
    private function applyPageBatchResponse(
        string $originalUrl,
        array $state,
        array $response,
        array &$pending,
        array &$pages,
        array &$failures,
    ): void {
        $status = $response['status'];
        $message = $response['message'];

        if ($status === 401 || $this->isAuthenticationMessage($message)) {
            throw new OneNoteGraphRequestException(
                $state['next'],
                $message !== '' ? $message : 'InvalidAuthenticationToken',
            );
        }

        if ($status === 429 || $this->pacer()->isRateLimitMessage($message)) {
            $state['attempts']++;
            if ($state['attempts'] >= 5) {
                unset($pending[$originalUrl]);
                $failures[$originalUrl] = 'Graph-Rate-Limit. Der Abschnitt wird beim nächsten Lauf erneut gelesen.';

                return;
            }

            $pending[$originalUrl] = $state;
            $this->pacer()->pauseForRetryHeaders($response['headers'], $state['attempts']);

            return;
        }

        if ($status >= 200 && $status < 300) {
            $value = $response['json']['value'] ?? [];
            $state['pages'] = array_merge(
                $state['pages'],
                OnenotePageMapper::fromPayloadList(is_array($value) ? $value : [], $state['next']),
            );
            $state['attempts'] = 0;
            $next = trim((string) ($response['json']['@odata.nextLink'] ?? ''));
            if ($next !== '') {
                $state['next'] = $next;
                $pending[$originalUrl] = $state;

                return;
            }

            unset($pending[$originalUrl]);
            $pages[$originalUrl] = [
                'requestUrl' => $state['requestUrl'],
                'pages' => $state['pages'],
            ];

            return;
        }

        if ($state['pages'] === [] && $this->isRetriableMessage($message) && isset($state['candidates'][$state['candidateIndex'] + 1])) {
            $state['candidateIndex']++;
            $candidate = $state['candidates'][$state['candidateIndex']];
            $state['next'] = OnenoteGraphUrl::withPageSize($candidate);
            $state['requestUrl'] = $candidate;
            $pending[$originalUrl] = $state;

            return;
        }

        unset($pending[$originalUrl]);
        $failures[$originalUrl] = $message !== '' ? $message : 'Seiten konnten nicht gelesen werden.';
    }

    /**
     * @param  array<string, array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}>  $chunk
     * @param  array<string, array{next: string, candidates: list<string>, candidateIndex: int, pages: list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>, requestUrl: string, attempts: int}>  $pending
     * @param  array<string, string>  $failures
     */
    private function retryRateLimitedChunk(array $chunk, array &$pending, array &$failures, Throwable $exception): void
    {
        $retry = false;

        foreach ($chunk as $originalUrl => $state) {
            $state['attempts']++;
            if ($state['attempts'] >= 5) {
                unset($pending[$originalUrl]);
                $failures[$originalUrl] = 'Graph-Rate-Limit. Der Abschnitt wird beim nächsten Lauf erneut gelesen.';

                continue;
            }

            $pending[$originalUrl] = $state;
            $retry = true;
        }

        if ($retry) {
            $this->pacer()->pauseForRetry($exception, 1);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function odataMessage(array $payload, string $fallback): string
    {
        $error = $payload['error'] ?? null;
        if (! is_array($error)) {
            return $fallback !== '' ? $fallback : 'OneNote-Abruf fehlgeschlagen.';
        }

        $code = is_string($error['code'] ?? null) ? $error['code'] : '';
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        $text = trim($code !== '' && $message !== '' ? "[{$code}] {$message}" : $code.$message);

        return $text !== '' ? $text : ($fallback !== '' ? $fallback : 'OneNote-Abruf fehlgeschlagen.');
    }

    private function isAuthenticationMessage(string $message): bool
    {
        return str_contains($message, 'InvalidAuthenticationToken')
            || str_contains($message, 'Lifetime validation failed');
    }

    private function isRetriableMessage(string $message): bool
    {
        return str_contains($message, '40007')
            || str_contains($message, '20102')
            || str_contains($message, 'UnknownError')
            || str_contains($message, 'No HTTP resource was found');
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function attempt(callable $callback, string $url): mixed
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $callback();
            } catch (InvalidArgumentException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                if ($attempt < 5 && $this->pacer()->isRateLimit($exception)) {
                    $this->pacer()->pauseForRetry($exception, $attempt);

                    continue;
                }

                throw new OneNoteGraphRequestException(
                    $url,
                    GraphExceptionMessage::resolve($exception, 'OneNote-Abruf fehlgeschlagen.'),
                    $exception,
                );
            }
        }
    }

    private function pacer(): OnenoteGraphPacer
    {
        return $this->pacer ??= new OnenoteGraphPacer;
    }

    private function graphRequest(string $url): RequestInformation
    {
        $this->assertGraphOnenoteUrl($url);

        $request = new RequestInformation;
        $request->httpMethod = HttpMethod::GET;
        $request->urlTemplate = '{+baseurl}';
        $request->pathParameters[RequestInformation::$RAW_URL_KEY] = $url;

        return $request;
    }

    private function assertGraphOnenoteUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if ($host !== 'graph.microsoft.com' || ! str_contains($path, '/onenote/')) {
            throw new InvalidArgumentException('Ungültige OneNote-Adresse.');
        }
    }

    private function graph(): GraphServiceClient
    {
        return GraphServiceClient::createWithAuthenticationProvider(
            new OnenoteAccountAuthenticationProvider($this->onenoteTokens),
        );
    }

    private function onenote(Authenticatable $actor, string $ownerType, string $ownerId): UserOnenoteRequestBuilder|GroupOnenoteRequestBuilder
    {
        $ownerId = trim($ownerId);
        if ($ownerId === '') {
            throw new InvalidArgumentException('OneNote-Besitzer fehlt.');
        }

        $graph = $this->graph();

        return match ($ownerType) {
            'user' => $graph->users()->byUserId($ownerId)->onenote(),
            'group' => $graph->groups()->byGroupId($ownerId)->onenote(),
            default => throw new InvalidArgumentException('OneNote-Quelle muss user oder group sein.'),
        };
    }

    /**
     * @param  iterable<int, mixed>  $items
     * @return list<array{id: string, name: string, sectionsUrl: string, sectionGroupsUrl: string, webUrl: string, ownerUserId: string}>
     */
    private function mapNotebooks(iterable $items): array
    {
        $mapped = [];

        foreach ($items as $item) {
            if (! $item instanceof Notebook) {
                continue;
            }

            $id = $item->getId();
            if (! is_string($id) || $id === '') {
                continue;
            }

            $sectionsUrl = trim((string) $item->getSectionsUrl());

            $links = $item->getLinks();
            $webUrl = trim((string) $links?->getOneNoteWebUrl()?->getHref());
            if ($webUrl === '') {
                $webUrl = trim((string) $links?->getOneNoteClientUrl()?->getHref());
            }

            $ownerUserId = trim((string) $item->getCreatedBy()?->getUser()?->getId());
            $name = trim((string) $item->getDisplayName());
            $mapped[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : $id,
                'sectionsUrl' => $sectionsUrl,
                'sectionGroupsUrl' => trim((string) $item->getSectionGroupsUrl()),
                'webUrl' => $webUrl,
                'ownerUserId' => $ownerUserId,
            ];
        }

        return $mapped;
    }

    /**
     * @param  iterable<int, object>  $items
     * @return list<array{id: string, name: string, pagesUrl: string}>
     */
    private function mapSections(iterable $items, string $sectionsRequestUrl): array
    {
        $mapped = [];

        foreach ($items as $item) {
            $id = $item->getId();
            if (! is_string($id) || $id === '') {
                continue;
            }

            $parentSelf = trim((string) $item->getParentNotebook()?->getEscapedSelf());
            $pagesUrl = OnenoteGraphUrl::sectionPagesUrl(
                $sectionsRequestUrl,
                $id,
                trim((string) $item->getPagesUrl()),
                $parentSelf,
            );
            if ($pagesUrl === '') {
                continue;
            }

            $name = trim((string) $item->getDisplayName());
            $mapped[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : $id,
                'pagesUrl' => $pagesUrl,
            ];
        }

        return $mapped;
    }

    /**
     * @param  iterable<int, object>  $items
     * @return list<array{id: string, title: string, contentUrl: string, lastModifiedAt: ?string}>
     */
    private function mapPages(iterable $items, string $pagesRequestUrl): array
    {
        $pages = [];

        foreach ($items as $page) {
            $id = $page->getId();
            if (! is_string($id) || $id === '') {
                continue;
            }

            $contentUrl = OnenoteGraphUrl::pageContentUrl($pagesRequestUrl, $id, trim((string) $page->getContentUrl()));
            if ($contentUrl === '') {
                continue;
            }

            $title = trim((string) $page->getTitle());
            $pages[] = [
                'id' => $id,
                'title' => $title !== '' ? $title : 'Ohne Titel',
                'contentUrl' => $contentUrl,
                'lastModifiedAt' => OnenotePageMapper::modifiedAt($page->getLastModifiedDateTime()),
            ];
        }

        return $pages;
    }
}
