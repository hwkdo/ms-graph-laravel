<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Hwkdo\MsGraphLaravel\Services\OneDriveService;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\ApiException;
use Microsoft\Kiota\Abstractions\Authentication\AnonymousAuthenticationProvider;

/** @return array{OneDriveService, MockHandler} */
function fakeSharingDrive(Response ...$responses): array
{
    $handler = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"drive"}'),
        ...$responses,
    ]);
    $client = new Client(['handler' => $handler, 'http_errors' => false]);
    $adapter = new GraphRequestAdapter(new AnonymousAuthenticationProvider, $client);

    return [new OneDriveService(GraphServiceClient::createWithRequestAdapter($adapter)), $handler];
}

it('erteilt genau einer Person Leserechte ohne Link oder Einladungsmail', function (string $feld, string $empfaenger): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(200, ['Content-Type' => 'application/json'], '{"value":[{"id":"p1","roles":["read"]}]}'),
    );

    $id = $drive->invite('owner@example.org', 'folder', $empfaenger);

    expect($id)->toBe('p1');
    $request = $handler->getLastRequest();
    expect($request->getMethod())->toBe('POST');
    expect($request->getUri()->getPath())->toEndWith('/drives/drive/items/folder/invite');
    expect(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
        'recipients' => [[$feld => $empfaenger]],
        'roles' => ['read'],
        'requireSignIn' => true,
        'sendInvitation' => false,
    ]);
})->with([
    'Entra-ID' => ['objectId', 'b87762a2-d926-4584-9181-c2c30d1c701d'],
    'E-Mail' => ['email', 'person@example.org'],
]);

it('wertet eine unbestätigte oder falsche Freigabe nicht als Erfolg', function (string $antwort): void {
    [$drive] = fakeSharingDrive(new Response(207, ['Content-Type' => 'application/json'], $antwort));

    expect(fn () => $drive->invite('owner@example.org', 'folder', 'person@example.org'))
        ->toThrow(RuntimeException::class, 'OneDrive hat die persönliche Leseberechtigung nicht bestätigt.');
})->with([
    'Fehler' => '{"value":[{"error":{"code":"accessDenied"}}]}',
    'keine ID' => '{"value":[{"roles":["read"]}]}',
    'Schreibzugriff' => '{"value":[{"id":"p1","roles":["write"]}]}',
    'Link' => '{"value":[{"id":"p1","roles":["read"],"link":{"scope":"anonymous"}}]}',
]);

it('entzieht genau die gespeicherte Permission und toleriert nur ein bereits entferntes Recht', function (): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(204),
        new Response(404, ['Content-Type' => 'application/json'], '{"error":{"code":"itemNotFound"}}'),
        new Response(403, ['Content-Type' => 'application/json'], '{"error":{"code":"accessDenied"}}'),
    );

    $drive->revoke('owner@example.org', 'folder', 'p1');
    expect($handler->getLastRequest()->getMethod())->toBe('DELETE');
    expect($handler->getLastRequest()->getUri()->getPath())->toEndWith('/drives/drive/items/folder/permissions/p1');
    $drive->revoke('owner@example.org', 'folder', 'p1');
    expect(fn () => $drive->revoke('owner@example.org', 'folder', 'p2'))->toThrow(ApiException::class);
});

it('verknüpft einen Ordner im Stamm von Meine Dateien', function (): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"ziel"}'),
        new Response(201, ['Content-Type' => 'application/json'], '{"id":"shortcut","name":"3 Titel","remoteItem":{"id":"folder"}}'),
    );

    $id = $drive->verknuepfen('owner@example.org', 'folder', 'person@example.org', '3 Titel');

    $request = $handler->getLastRequest();
    expect($id)->toBe('shortcut')
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toEndWith('/drives/ziel/items/root/children')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'name' => '3 Titel',
            'remoteItem' => [
                'id' => 'folder',
                'parentReference' => ['driveId' => 'drive'],
            ],
        ]);
});

it('entfernt die Verknüpfung aus Meine Dateien und toleriert eine bereits gelöschte', function (): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(204),
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"ziel"}'),
        new Response(404, ['Content-Type' => 'application/json'], '{"error":{"code":"itemNotFound"}}'),
    );

    $drive->verknuepfungEntfernen('person@example.org', 'shortcut');
    expect($handler->getLastRequest()->getMethod())->toBe('DELETE')
        ->and($handler->getLastRequest()->getUri()->getPath())->toEndWith('/drives/drive/items/shortcut');

    $drive->verknuepfungEntfernen('person@example.org', 'shortcut');
});

it('verschiebt einen Ordner über seine Id in einen anderen Elternordner', function (): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"folder","name":"local-test 3 Titel"}'),
    );

    $drive->moveItem('owner@example.org', 'folder', 'umgebung', 'local-test 3 Titel');

    $request = $handler->getLastRequest();
    expect($request->getMethod())->toBe('PATCH')
        ->and($request->getUri()->getPath())->toEndWith('/drives/drive/items/folder')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'name' => 'local-test 3 Titel',
            'parentReference' => ['id' => 'umgebung'],
        ]);
});

it('benennt einen Ordner über seine Id um', function (): void {
    [$drive, $handler] = fakeSharingDrive(
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"folder","name":"3 Titel"}'),
    );

    $drive->renameItem('owner@example.org', 'folder', '3 Titel');

    $request = $handler->getLastRequest();
    expect($request->getMethod())->toBe('PATCH')
        ->and($request->getUri()->getPath())->toEndWith('/drives/drive/items/folder')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'name' => '3 Titel',
        ]);
});

it('verwendet bei paralleler Ordneranlage die bestehende ID und lädt per Item-ID hoch', function (): void {
    $json = ['Content-Type' => 'application/json'];
    [$drive, $handler] = fakeSharingDrive(
        new Response(404, $json, '{"error":{"code":"itemNotFound"}}'),
        new Response(409, $json, '{"error":{"code":"nameAlreadyExists"}}'),
        new Response(200, $json, '{"id":"existing","folder":{"childCount":0}}'),
        new Response(201, $json, '{"id":"file"}'),
    );

    $folder = $drive->ensureFolder('owner@example.org', 'Stelle-7', 'parent');
    expect($folder)->toBe('existing');
    expect($handler->getLastRequest()->getUri()->getPath())->toEndWith('/drives/drive/items/parent:/Stelle-7');

    $file = $drive->uploadToFolder('owner@example.org', $folder, 'Beleg 1.pdf', __FILE__);
    expect($file)->toBe('file');
    expect($handler->getLastRequest()->getMethod())->toBe('PUT');
    expect($handler->getLastRequest()->getUri()->getPath())->toEndWith('/drives/drive/items/existing:/Beleg%201.pdf:/content');
});
