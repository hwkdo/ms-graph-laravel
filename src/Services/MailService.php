<?php

namespace Hwkdo\MsGraphLaravel\Services;

use Carbon\CarbonInterface;
use Hwkdo\MsGraphLaravel\Client;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Microsoft\Graph\Generated\Models\FileAttachment;
use Microsoft\Graph\Generated\Models\MailFolder;
use Microsoft\Graph\Generated\Models\Message;
use Microsoft\Graph\Generated\Models\MailFolderCollectionResponse;
use Microsoft\Graph\Generated\Users\Item\MailFolders\Item\ChildFolders\ChildFoldersRequestBuilderGetRequestConfiguration as ChildFoldersRequestConfiguration;
use Microsoft\Graph\Generated\Users\Item\MailFolders\Item\Messages\MessagesRequestBuilderGetRequestConfiguration as FolderMessagesRequestConfiguration;
use Microsoft\Graph\Generated\Users\Item\MailFolders\MailFoldersRequestBuilderGetRequestConfiguration as MailFoldersRequestConfiguration;
use Microsoft\Graph\Generated\Users\Item\Messages\Item\Move\MovePostRequestBody;
use Microsoft\Graph\Generated\Users\Item\Messages\MessagesRequestBuilderGetQueryParameters;
use Microsoft\Graph\Generated\Users\Item\Messages\MessagesRequestBuilderGetRequestConfiguration;
use Microsoft\Graph\GraphServiceClient;

class MailService
{
    protected static GraphServiceClient $graph;

    public function __construct()
    {
        $g = new Client;
        self::$graph = $g();
    }

    public static function get($resource)
    {
        $upn = str($resource)->after('Users/')->before('/Messages/')->value();
        $id = str($resource)->after('/Messages/')->value();

        return self::getByUpnAndId($upn, $id);
    }

    public static function getByUpnAndId($upn, $id)
    {
        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->byMessageId($id)
            ->get()
            ->wait();
    }

    public static function listAttachmentsByUpnAndId($upn, $id)
    {
        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->byMessageId($id)
            ->attachments()
            ->get()
            ->wait();
    }

    public static function saveAttachment(FileAttachment $attachment, $path, $filename = null)
    {
        if (! $filename) {
            $filename = $attachment->getName();
            Log::info('MsGraph - MailService - saveAttachment | No Filename given, using '.$filename);
        }
        if (! File::exists($path)) {
            Log::info('MsGraph - MailService - saveAttachment | Path '.$path.' does not exist. Creating');
            File::makeDirectory($path);
        }
        $put = File::put($path.$filename, self::getAttachmentContent($attachment));
        if ($put) {
            Log::info('MsGraph - MailService - saveAttachment | '.$path.$filename.' saved');
        }

        return $path.$filename;
    }

    public static function getAttachmentContent(FileAttachment $attachment)
    {
        return base64_decode(
            $attachment->getContentBytes()
        );
    }

    public static function list($upn, $onlyUnread = false)
    {
        $requestConfiguration = new MessagesRequestBuilderGetRequestConfiguration;
        $requestConfiguration->queryParameters = new MessagesRequestBuilderGetQueryParameters;

        if ($onlyUnread) {
            $requestConfiguration->queryParameters->filter = 'isRead eq false';
        }

        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->get($requestConfiguration)
            ->wait()
            ->getValue();
    }

    public static function update($upn, $id, $body)
    {
        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->byMessageId($id)
            ->patch($body)
            ->wait();
    }

    public static function setRead($upn, $id)
    {
        $body = [];
        $body['isRead'] = true;

        return self::update($upn, $id, $body);
    }

    /**
     * Markiert eine Nachricht als gelesen (PATCH mit Message-Modell).
     */
    public static function markAsRead(string $upn, string $id): Message
    {
        $message = new Message;
        $message->setIsRead(true);

        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->byMessageId($id)
            ->patch($message)
            ->wait();
    }

    /**
     * Nachrichten eines Ordners im Empfangszeitraum, seitenweise über @odata.nextLink.
     *
     * @return \Generator<int, Message>
     */
    public static function listReceivedBetween(
        string $upn,
        CarbonInterface $from,
        CarbonInterface $to,
        string $folder = 'inbox',
        int $pageSize = 50,
    ): \Generator {
        $configuration = new FolderMessagesRequestConfiguration;
        $configuration->queryParameters = FolderMessagesRequestConfiguration::createQueryParameters(
            filter: sprintf(
                'receivedDateTime ge %s and receivedDateTime le %s',
                $from->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                $to->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ),
            orderby: ['receivedDateTime asc'],
            select: ['id', 'subject', 'receivedDateTime'],
            top: $pageSize,
        );

        $builder = self::$graph->users()
            ->byUserId($upn)
            ->mailFolders()
            ->byMailFolderId($folder)
            ->messages();

        $page = $builder->get($configuration)->wait();

        while ($page !== null) {
            foreach ($page->getValue() ?? [] as $message) {
                yield $message;
            }

            $next = $page->getOdataNextLink();
            if (! is_string($next) || $next === '') {
                break;
            }

            $page = $builder->withUrl($next)->get()->wait();
        }
    }

    /**
     * Alle Ordner inklusive Unterordner (z. B. Posteingang/eInvoice, Gelöschte Objekte).
     *
     * @return list<MailFolder>
     */
    public static function listMailFolders(string $upn): array
    {
        return self::collectFolderTree($upn, null, 0);
    }

    /**
     * @return list<MailFolder>
     */
    private static function collectFolderTree(string $upn, ?string $parentId, int $depth): array
    {
        if ($depth > 6) {
            return [];
        }

        $folders = $parentId === null
            ? self::listRootFolders($upn)
            : self::listChildFolders($upn, $parentId);

        $all = [];
        foreach ($folders as $folder) {
            if ($folder->getIsHidden() === true || ! is_string($folder->getId()) || $folder->getId() === '') {
                continue;
            }

            $all[] = $folder;
            if (($folder->getChildFolderCount() ?? 0) > 0) {
                $all = [...$all, ...self::collectFolderTree($upn, $folder->getId(), $depth + 1)];
            }
        }

        return $all;
    }

    /**
     * @return list<MailFolder>
     */
    private static function listRootFolders(string $upn): array
    {
        $configuration = new MailFoldersRequestConfiguration;
        $configuration->queryParameters = MailFoldersRequestConfiguration::createQueryParameters(top: 200);

        $builder = self::$graph->users()->byUserId($upn)->mailFolders();

        return self::collectFolderPages(
            fn (?string $url) => ($url === null ? $builder->get($configuration) : $builder->withUrl($url)->get())->wait(),
        );
    }

    /**
     * @return list<MailFolder>
     */
    private static function listChildFolders(string $upn, string $parentId): array
    {
        $configuration = new ChildFoldersRequestConfiguration;
        $configuration->queryParameters = ChildFoldersRequestConfiguration::createQueryParameters(top: 200);

        $builder = self::$graph->users()->byUserId($upn)->mailFolders()->byMailFolderId($parentId)->childFolders();

        return self::collectFolderPages(
            fn (?string $url) => ($url === null ? $builder->get($configuration) : $builder->withUrl($url)->get())->wait(),
        );
    }

    /**
     * @param  callable(?string): mixed  $fetch
     * @return list<MailFolder>
     */
    private static function collectFolderPages(callable $fetch): array
    {
        $page = $fetch(null);
        $folders = [];

        while ($page instanceof MailFolderCollectionResponse) {
            foreach ($page->getValue() ?? [] as $folder) {
                if ($folder instanceof MailFolder) {
                    $folders[] = $folder;
                }
            }

            $next = $page->getOdataNextLink();
            if (! is_string($next) || $next === '') {
                break;
            }

            $page = $fetch($next);
        }

        return $folders;
    }

    /**
     * Verschiebt eine Nachricht. Graph vergibt dabei eine neue Message-ID.
     */
    public static function move(string $upn, string $id, string $destinationFolderId): Message
    {
        $body = new MovePostRequestBody;
        $body->setDestinationId($destinationFolderId);

        return self::$graph->users()
            ->byUserId($upn)
            ->messages()
            ->byMessageId($id)
            ->move()
            ->post($body)
            ->wait();
    }
}
