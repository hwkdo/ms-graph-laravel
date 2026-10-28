<?php

namespace Hwkdo\MsGraphLaravel\Interfaces;

use Carbon\CarbonInterface;
use Microsoft\Graph\Generated\Models\FileAttachment;
use Microsoft\Graph\Generated\Models\MailFolder;
use Microsoft\Graph\Generated\Models\Message;

interface MsGraphMailServiceInterface
{
    public static function get($resource);

    public static function getByUpnAndId($upn, $id);

    public static function listAttachmentsByUpnAndId($upn, $id);

    public static function saveAttachment(FileAttachment $attachment, $path, $filename = null);

    public static function getAttachmentContent(FileAttachment $attachment);

    public static function list($upn, $onlyUnread = false);

    public static function update($upn, $id, $body);

    public static function setRead($upn, $id);

    public static function markAsRead(string $upn, string $id): Message;

    /**
     * @return \Generator<int, Message>
     */
    public static function listReceivedBetween(
        string $upn,
        CarbonInterface $from,
        CarbonInterface $to,
        string $folder = 'inbox',
        int $pageSize = 50,
    ): \Generator;

    /**
     * @return list<MailFolder>
     */
    public static function listMailFolders(string $upn): array;

    public static function move(string $upn, string $id, string $destinationFolderId): Message;
}
