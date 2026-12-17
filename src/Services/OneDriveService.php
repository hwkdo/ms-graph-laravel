<?php

declare(strict_types=1);

namespace Hwkdo\MsGraphLaravel\Services;

use DateTime;
use DateTimeInterface;
use GuzzleHttp\Psr7\Utils;
use Hwkdo\MsGraphLaravel\Client;
use Hwkdo\MsGraphLaravel\Interfaces\MsGraphOneDriveServiceInterface;
use Hwkdo\MsGraphLaravel\Support\OnedriveFilename;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Microsoft\Graph\BatchRequestBuilder;
use Microsoft\Graph\Core\Requests\BatchRequestContent;
use Microsoft\Graph\Core\Requests\BatchRequestItem;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\Checkin\CheckinPostRequestBody;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\Children\ChildrenRequestBuilderGetQueryParameters;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\Children\ChildrenRequestBuilderGetRequestConfiguration;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\Content\ContentRequestBuilder;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\CreateLink\CreateLinkPostRequestBody;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder;
use Microsoft\Graph\Generated\Drives\Item\Items\Item\Invite\InvitePostRequestBody;
use Microsoft\Graph\Generated\Models\Drive;
use Microsoft\Graph\Generated\Models\DriveItem;
use Microsoft\Graph\Generated\Models\DriveItemCollectionResponse;
use Microsoft\Graph\Generated\Models\DriveRecipient;
use Microsoft\Graph\Generated\Models\Folder;
use Microsoft\Graph\Generated\Models\ItemReference;
use Microsoft\Graph\Generated\Models\Permission;
use Microsoft\Graph\Generated\Models\RemoteItem;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\ApiException;
use RuntimeException;
use Throwable;

class OneDriveService implements MsGraphOneDriveServiceInterface
{
    protected GraphServiceClient $graph;

    protected ?Drive $cachedDrive = null;

    protected ?string $cachedDriveUpn = null;

    public function __construct(?GraphServiceClient $graph = null)
    {
        $this->graph = $graph ?? (new Client)('onedrive');
    }

    public function getUserDriveDelta($upn, $endpoint = null, $token = null)
    {
        $driveId = $this->driveIdForUser($upn);

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId('root')
            ->delta()
            ->get()
            ->wait();
    }

    public function getItemIdByPath($upn, $path)
    {
        $item = str($path)->afterLast('/')->value;
        $dir = str($path)->beforeLast('/')->value;
        $dirs = $this->getUserDriveContent($upn, $dir !== '' ? $dir : null);
        $myItem = null;

        foreach ($dirs as $child) {
            if ($child->getName() == $item) {
                $myItem = $child->getId();
            }
        }

        return $myItem;
    }

    /*
     * https://learn.microsoft.com/en-us/graph/api/drive-get?view=graph-rest-1.0&tabs=http
     */
    public function getUserDrive($upn)
    {
        $upn = (string) $upn;

        if ($this->cachedDrive !== null && $this->cachedDriveUpn === $upn) {
            return $this->cachedDrive;
        }

        $drive = $this->retrieveUserDrive($upn);
        $this->cachedDrive = $drive instanceof Drive ? $drive : null;
        $this->cachedDriveUpn = $this->cachedDrive !== null ? $upn : null;

        return $drive;
    }

    public function getUserDriveQuota($upn)
    {
        return $this->getUserDrive($upn)->getQuota();
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-list-children?view=graph-rest-1.0
    */
    public function getUserDriveContent($upn, $subdir = null, array $options = [])
    {
        $driveId = $this->driveIdForUser($upn);
        $itemId = $this->itemPathId($subdir);
        $requestConfiguration = $this->childrenGetRequestConfiguration($options);

        $response = $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($itemId)
            ->children()
            ->get($requestConfiguration)
            ->wait();

        return $response?->getValue() ?? [];
    }

    /**
     * @param  list<string>  $subdirs
     * @return array<string, list<DriveItem>>
     */
    public function batchGetUserDriveContents(string $upn, array $subdirs): array
    {
        $subdirs = array_values(array_unique(array_map(
            fn (mixed $subdir): string => is_string($subdir) ? trim($subdir, '/') : '',
            $subdirs,
        )));

        if ($subdirs === []) {
            return [];
        }

        $driveId = $this->driveIdForUser($upn);
        $result = [];

        foreach (array_chunk($subdirs, 20) as $chunk) {
            $batchItems = [];
            $pathByRequestId = [];

            foreach ($chunk as $subdir) {
                $itemId = $this->itemPathId($subdir !== '' ? $subdir : null);
                $requestInfo = $this->graph->drives()
                    ->byDriveId($driveId)
                    ->items()
                    ->byDriveItemId($itemId)
                    ->children()
                    ->toGetRequestInformation();

                $batchItem = new BatchRequestItem($requestInfo);
                $batchItems[] = $batchItem;
            }

            $batchContent = new BatchRequestContent($batchItems);
            $requests = $batchContent->getRequests();

            foreach ($requests as $index => $request) {
                $pathByRequestId[$request->getId()] = $chunk[$index] ?? '';
            }

            $batchBuilder = new BatchRequestBuilder($this->graph->getRequestAdapter());
            $batchResponse = $batchBuilder->postAsync($batchContent)->wait();

            foreach ($pathByRequestId as $requestId => $subdir) {
                try {
                    $responseItem = $batchResponse->getResponse($requestId);
                } catch (Throwable) {
                    $result[$subdir] = [];

                    continue;
                }

                if ($responseItem === null || $responseItem->getStatusCode() !== 200) {
                    $result[$subdir] = [];

                    continue;
                }

                $body = $batchResponse->getResponseBody($requestId, DriveItemCollectionResponse::class);
                $result[$subdir] = $body?->getValue() ?? [];
            }
        }

        return $result;
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/drive-list?view=graph-rest-1.0
    */
    public function getUserDrives($upn)
    {
        $response = $this->graph->users()
            ->byUserId($upn)
            ->drives()
            ->get()
            ->wait();

        return $response?->getValue() ?? [];
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-delete?view=graph-rest-1.0
    */
    public function deleteItemById($drive_id, $item_id)
    {
        return $this->graph->drives()
            ->byDriveId($drive_id)
            ->items()
            ->byDriveItemId($item_id)
            ->delete()
            ->wait();
    }

    public function deleteItemByPath($upn, $path)
    {
        $itemId = $this->getItemIdByPath($upn, $path);
        $driveId = $this->getUserDrive(config('intranet.ms_graph.upn_file_service_account'))->getId();

        return $this->deleteItemById($driveId, $itemId);
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-put-content?view=graph-rest-1.0
     * Upload bis ~250 MB
    */
    public function uploadItemToUserDrive($upn, $filename, $path_to_file, $subdir = null)
    {
        $filename = OnedriveFilename::sanitize($filename);
        $driveId = $this->driveIdForUser($upn);

        $relativePath = $subdir
            ? trim((string) $subdir, '/').'/'.$filename
            : $filename;

        $stream = Utils::streamFor(fopen($path_to_file, 'r'));

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($this->itemPathId($relativePath))
            ->content()
            ->put($stream)
            ->wait();
    }

    /**
     * Exakter Pfad statt paginierter Children-Liste; auch parallele Aufrufe
     * liefern dieselbe Ordner-ID und legen keine umbenannten Kopien an.
     */
    public function ensureFolder(string $upn, string $name, string $parentId = 'root'): string
    {
        $driveId = $this->driveIdForUser($upn);
        $lookup = new DriveItemItemRequestBuilder(
            $this->childUrl($driveId, $parentId, $name),
            $this->graph->getRequestAdapter(),
        );

        try {
            $item = $lookup->get()->wait();
        } catch (ApiException $e) {
            if ($e->getResponseStatusCode() !== 404) {
                throw $e;
            }

            $folder = new DriveItem;
            $folder->setName($name);
            $folder->setFolder(new Folder);
            $folder->setAdditionalData(['@microsoft.graph.conflictBehavior' => 'fail']);

            try {
                $item = $this->graph->drives()->byDriveId($driveId)->items()
                    ->byDriveItemId($parentId)->children()->post($folder)->wait();
            } catch (ApiException $conflict) {
                if ($conflict->getResponseStatusCode() !== 409) {
                    throw $conflict;
                }

                $item = $lookup->get()->wait();
            }
        }

        if (! $item?->getFolder() || ! $item->getId() || $item->getRemoteItem() !== null) {
            throw new RuntimeException('OneDrive hat keinen lokalen Ordner mit ID zurückgegeben.');
        }

        return $item->getId();
    }

    public function renameItem(string $upn, string $itemId, string $name): void
    {
        if ($itemId === '' || $name === '' || OnedriveFilename::sanitize($name) !== $name) {
            throw new InvalidArgumentException('Ungültiger OneDrive-Name oder Ordner.');
        }

        $item = new DriveItem;
        $item->setName($name);
        $this->graph->drives()->byDriveId($this->driveIdForUser($upn))
            ->items()->byDriveItemId($itemId)
            ->patch($item)
            ->wait();
    }

    public function moveItem(string $upn, string $itemId, string $parentId, string $name): void
    {
        if ($itemId === '' || $parentId === '' || $name === '' || OnedriveFilename::sanitize($name) !== $name) {
            throw new InvalidArgumentException('Ungültiger OneDrive-Name oder Ordner.');
        }

        $parent = new ItemReference;
        $parent->setId($parentId);
        $item = new DriveItem;
        $item->setName($name);
        $item->setParentReference($parent);
        $this->graph->drives()->byDriveId($this->driveIdForUser($upn))
            ->items()->byDriveItemId($itemId)
            ->patch($item)
            ->wait();
    }

    public function uploadToFolder(string $upn, string $folderId, string $filename, string $localPath): string
    {
        $url = $this->childUrl($this->driveIdForUser($upn), $folderId, $filename).':/content';
        $content = new ContentRequestBuilder($url, $this->graph->getRequestAdapter());
        $stream = Utils::streamFor(Utils::tryFopen($localPath, 'rb'));

        try {
            $item = $content->put($stream)->wait();
        } finally {
            $stream->close();
        }

        if (! $item?->getId()) {
            throw new RuntimeException('OneDrive hat den Upload nicht bestätigt.');
        }

        return $item->getId();
    }

    private function vorhandeneVerknuepfung(string $driveId, string $name, string $itemId): DriveItem
    {
        $lookup = new DriveItemItemRequestBuilder(
            $this->childUrl($driveId, 'root', $name),
            $this->graph->getRequestAdapter(),
        );
        $item = $lookup->get()->wait();
        if (! $item?->getId() || $item->getRemoteItem()?->getId() !== $itemId) {
            throw new RuntimeException('OneDrive hat die Verknüpfung in „Meine Dateien“ nicht bestätigt.');
        }

        return $item;
    }

    private function childUrl(string $driveId, string $parentId, string $name): string
    {
        if ($name === '' || OnedriveFilename::sanitize($name) !== $name || $parentId === '') {
            throw new InvalidArgumentException('Ungültiger OneDrive-Name oder übergeordneter Ordner.');
        }

        $base = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/');
        $parent = $parentId === 'root' ? 'root' : 'items/'.rawurlencode($parentId);

        return $base.'/drives/'.rawurlencode($driveId).'/'.$parent.':/'.rawurlencode($name);
    }

    /**
     * Direkte Leseberechtigung für genau eine Entra-Objekt-ID oder E-Mail-Adresse.
     * Gibt die für den späteren Entzug benötigte Permission-ID zurück.
     */
    public function invite(string $upn, string $itemId, string $recipient): string
    {
        $person = new DriveRecipient;
        if (Str::isUuid($recipient)) {
            $person->setObjectId($recipient);
        } elseif (filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $person->setEmail($recipient);
        } else {
            throw new InvalidArgumentException('Ungültiger OneDrive-Empfänger.');
        }

        $body = new InvitePostRequestBody;
        $body->setRecipients([$person]);
        $body->setRoles(['read']);
        $body->setRequireSignIn(true);
        $body->setSendInvitation(false);

        $response = $this->graph->drives()->byDriveId($this->driveIdForUser($upn))
            ->items()->byDriveItemId($itemId)->invite()->post($body)->wait();
        $permissions = $response?->getValue() ?? [];
        $permission = $permissions[0] ?? null;

        if (count($permissions) !== 1 || ! $permission?->getId() || $permission->getLink() !== null
            || $permission->getRoles() !== ['read'] || isset($permission->getAdditionalData()['error'])) {
            throw new RuntimeException('OneDrive hat die persönliche Leseberechtigung nicht bestätigt.');
        }

        return $permission->getId();
    }

    /**
     * Legt die „Verknüpfung mit meinen Dateien“ im Stammverzeichnis des Empfängers an.
     * Der OneDrive-Client übernimmt sie auf den PC. Der Modus bleibt „verfügbar, wenn online“.
     */
    public function verknuepfen(string $quelleUpn, string $itemId, string $empfaenger, string $name): string
    {
        if ($itemId === '' || $empfaenger === '' || $name === '' || OnedriveFilename::sanitize($name) !== $name || $name === 'upload') {
            throw new InvalidArgumentException('Ungültige OneDrive-Verknüpfung.');
        }

        $quelleDrive = $this->driveIdForUser($quelleUpn);
        $zielDrive = $this->driveIdForUser($empfaenger);
        $herkunft = new ItemReference;
        $herkunft->setDriveId($quelleDrive);
        $remote = new RemoteItem;
        $remote->setId($itemId);
        $remote->setParentReference($herkunft);
        $item = new DriveItem;
        $item->setName($name);
        $item->setRemoteItem($remote);
        $item->setAdditionalData(['@microsoft.graph.conflictBehavior' => 'fail']);

        try {
            $angelegt = $this->graph->drives()->byDriveId($zielDrive)
                ->items()->byDriveItemId('root')->children()->post($item)->wait();
        } catch (ApiException $e) {
            if ($e->getResponseStatusCode() !== 409) {
                throw $e;
            }

            $angelegt = $this->vorhandeneVerknuepfung($zielDrive, $name, $itemId);
        }

        $id = $angelegt?->getId();
        $ziel = $angelegt?->getRemoteItem()?->getId();
        if (! is_string($id) || $id === '' || ($ziel !== null && $ziel !== $itemId)) {
            throw new RuntimeException('OneDrive hat die Verknüpfung in „Meine Dateien“ nicht bestätigt.');
        }

        return $id;
    }

    public function verknuepfungEntfernen(string $empfaenger, string $verknuepfungId): void
    {
        if ($empfaenger === '' || $verknuepfungId === '') {
            throw new InvalidArgumentException('Ungültige OneDrive-Verknüpfung.');
        }

        try {
            $this->deleteItemById($this->driveIdForUser($empfaenger), $verknuepfungId);
        } catch (ApiException $e) {
            if ($e->getResponseStatusCode() !== 404) {
                throw $e;
            }
        }
    }

    public function revoke(string $upn, string $itemId, string $permissionId): void
    {
        $permission = $this->graph->drives()->byDriveId($this->driveIdForUser($upn))
            ->items()->byDriveItemId($itemId)->permissions()->byPermissionId($permissionId);

        try {
            $permission->delete()->wait();
        } catch (ApiException $e) {
            if ($e->getResponseStatusCode() !== 404) {
                throw $e;
            }
        }
    }

    /*
     * https://learn.microsoft.com/en-us/graph/api/permission-update?view=graph-rest-1.0
     */
    public function updateLink($upn, $item_id, $perm_id, $data)
    {
        $driveId = $this->driveIdForUser($upn);
        $permission = new Permission;

        if (is_array($data)) {
            $permission->setAdditionalData($data);
        } elseif ($data instanceof Permission) {
            $permission = $data;
        }

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($item_id)
            ->permissions()
            ->byPermissionId($perm_id)
            ->patch($permission)
            ->wait();
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-createlink?view=graph-rest-1.0
    */
    public function createLink($upn, $item_id, $type, $scope, $password = null, $expirationDateTime = null)
    {
        $driveId = $this->driveIdForUser($upn);

        $body = new CreateLinkPostRequestBody;
        $body->setType($type);
        $body->setScope($scope);
        $body->setRetainInheritedPermissions(false);

        if ($password) {
            $body->setPassword($password);
        }

        if ($expirationDateTime) {
            $parsed = $expirationDateTime instanceof DateTimeInterface
                ? DateTime::createFromInterface($expirationDateTime)
                : new DateTime((string) $expirationDateTime);
            $body->setExpirationDateTime($parsed);
        }

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($item_id)
            ->createLink()
            ->post($body)
            ->wait();
    }

    public function shareReadOnly($upn, $item_id, $password = null, $expirationDateTime = null)
    {
        $result = $this->createLink($upn, $item_id, 'view', 'anonymous', $password, $expirationDateTime);

        return $result->getLink()->getWebUrl();
    }

    public function shareReadWrite($upn, $item_id, $password = null, $expirationDateTime = null)
    {
        $result = $this->createLink($upn, $item_id, 'edit', 'anonymous', $password, $expirationDateTime);

        return $result->getLink()->getWebUrl();
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-post-children?view=graph-rest-1.0
    */
    public function newDir($upn, $dir_name, $subdir = null)
    {
        $driveId = $this->driveIdForUser($upn);
        $parentId = $this->itemPathId($subdir);

        $driveItem = new DriveItem;
        $driveItem->setName($dir_name);
        $driveItem->setFolder(new Folder);
        $driveItem->setAdditionalData([
            '@microsoft.graph.conflictBehavior' => 'rename',
        ]);

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($parentId)
            ->children()
            ->post($driveItem)
            ->wait();
    }

    public function makeFolder($upn, $folder)
    {
        $subdirs = explode('/', $folder);
        Log::debug('------- makeFolder2', $subdirs);
        $rootItems = $this->getUserDriveContent($upn);
        $rootItem = false;

        foreach ($rootItems as $item) {
            if ($item->getName() == $subdirs[0] && $item->getFolder()) {
                $rootItem = $item;
                Log::debug('rootItem found', [$rootItem]);
            }
        }

        if (! $rootItem) {
            $rootItem = $this->newDir($upn, $subdirs[0]);
            Log::debug('rootItem created', [$rootItem]);
        }

        if (count($subdirs) == 1) {
            return $rootItem;
        }

        if (count($subdirs) > 1) {
            $dir = $subdirs[0];
            Log::debug('pre-loop setze dir auf '.$dir);

            for ($i = 1; $i < count($subdirs); $i++) {
                Log::debug($i.' < '.count($subdirs));
                Log::debug('not last round');

                $subItem = false;
                $subItems = $this->getUserDriveContent($upn, $dir);
                Log::info('Suche SubItem  '.$subdirs[$i].' in dir '.$dir, is_array($subItems) ? $subItems : [$subItems]);

                foreach ($subItems as $item) {
                    if ($item->getName() == $subdirs[$i] && $item->getFolder()) {
                        $subItem = $item;
                        Log::debug('subItem found', [$subItem]);
                    }
                }

                if (! $subItem) {
                    $subItem = $this->newDir($upn, $subdirs[$i], $dir);
                    Log::debug('subItem created in '.$dir, [$subItem]);
                }

                Log::info('SubItem Name '.$subItem->getName(), [$subItem]);
                $dir .= '/'.$subdirs[$i];
                Log::info('in-loop setze dir auf '.$dir);
            }

            return $subItem;
        }
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-checkin?view=graph-rest-1.0
    */
    public function checkIn($upn, $item_id)
    {
        $driveId = $this->driveIdForUser($upn);

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($item_id)
            ->checkin()
            ->post(new CheckinPostRequestBody)
            ->wait();
    }

    /*
    ** https://learn.microsoft.com/de-de/graph/api/driveitem-checkout?view=graph-rest-1.0
    */
    public function checkOut($upn, $item_id)
    {
        $driveId = $this->driveIdForUser($upn);

        return $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($item_id)
            ->checkout()
            ->post()
            ->wait();
    }

    public function getDriveItemPermissions($upn, $item_id, $scope = null)
    {
        $driveId = $this->driveIdForUser($upn);

        $response = $this->graph->drives()
            ->byDriveId($driveId)
            ->items()
            ->byDriveItemId($item_id)
            ->permissions()
            ->get()
            ->wait();

        $data = $response?->getValue() ?? [];

        if (! $scope) {
            return $data;
        }

        return collect($data)->filter(function ($perm) use ($scope) {
            return $perm->getLink() && $perm->getLink()->getScope() == $scope;
        });
    }

    /**
     * Graph-Abruf ohne Instance-Cache — überschreibbar in Tests.
     */
    protected function retrieveUserDrive(string $upn): mixed
    {
        return $this->graph->users()
            ->byUserId($upn)
            ->drive()
            ->get()
            ->wait();
    }

    protected function driveIdForUser(string $upn): string
    {
        $drive = $this->getUserDrive($upn);
        $driveId = $drive?->getId();

        if (! is_string($driveId) || $driveId === '') {
            throw new RuntimeException('OneDrive-ID für Benutzer '.$upn.' konnte nicht ermittelt werden.');
        }

        return $driveId;
    }

    /**
     * Path-basierte DriveItem-ID für Graph SDK v2 (kein itemWithPath).
     * root bzw. root:/relativer/pfad:
     */
    protected function itemPathId(?string $subdir = null): string
    {
        $subdir = is_string($subdir) ? trim($subdir, '/') : '';

        if ($subdir === '') {
            return 'root';
        }

        return 'root:/'.$subdir.':';
    }

    /**
     * @param  array{expand?: list<string>}  $options
     */
    protected function childrenGetRequestConfiguration(array $options = []): ?ChildrenRequestBuilderGetRequestConfiguration
    {
        $expand = $options['expand'] ?? null;

        if (! is_array($expand) || $expand === []) {
            return null;
        }

        $config = new ChildrenRequestBuilderGetRequestConfiguration;
        $config->queryParameters = new ChildrenRequestBuilderGetQueryParameters;
        $config->queryParameters->expand = array_values(array_filter(
            $expand,
            fn (mixed $value): bool => is_string($value) && $value !== '',
        ));

        return $config;
    }
}
