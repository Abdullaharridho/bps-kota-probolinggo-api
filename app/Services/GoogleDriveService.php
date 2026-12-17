<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class GoogleDriveService
{
    private Drive $drive;

    public function __construct()
    {
        $credentialsPath = config(
            'services.google_drive.credentials_path',
            storage_path('app/google-service-account.json')
        );

        if (!is_file($credentialsPath)) {
            throw new RuntimeException(
                "File JSON Service Account tidak ditemukan di: {$credentialsPath}"
            );
        }

        $client = new Client();
        $client->setApplicationName('Koproda');
        $client->setAuthConfig($credentialsPath);
        $client->setScopes([
            Drive::DRIVE_FILE,
        ]);

        $this->drive = new Drive($client);
    }

    public function upload(UploadedFile $file): string
    {
        $metadata = new DriveFile([
            'name' => $file->getClientOriginalName(),
        ]);

        $folderId = config('services.google_drive.folder_id');

        if (!empty($folderId)) {
            $metadata->setParents([$folderId]);
        }

        $result = $this->drive->files->create(
            $metadata,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType(),
                'uploadType' => 'multipart',
                'fields' => 'id',
                'supportsAllDrives' => true,
            ]
        );

        if (empty($result->id)) {
            throw new RuntimeException('Google Drive tidak mengembalikan File ID.');
        }

        return $result->id;
    }

    public function download(string $fileId)
    {
        if (empty($fileId)) {
            throw new RuntimeException('Google Drive File ID tidak boleh kosong.');
        }

        return $this->drive->files->get(
            $fileId,
            [
                'alt' => 'media',
                'supportsAllDrives' => true,
            ]
        );
    }

    public function delete(string $fileId): void
    {
        if (empty($fileId)) {
            return;
        }

        $this->drive->files->delete($fileId, [
            'supportsAllDrives' => true,
        ]);
    }
}