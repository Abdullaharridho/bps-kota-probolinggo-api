<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class GoogleDriveService
{
    private Drive $drive;

    public function __construct()
    {
        $client = new Client();

        $client->setApplicationName('Koproda');
        $client->setClientId(config('services.google_drive.client_id'));
        $client->setClientSecret(config('services.google_drive.client_secret'));

        $client->setScopes([
            Drive::DRIVE_FILE,
        ]);

        $client->setAccessType('offline');

        // Kunci cache Access Token.
        $cacheKey = 'google_drive_access_token';

        // Ambil Access Token dari cache.
        $cachedToken = Cache::get($cacheKey);

        if ($cachedToken) {
            $client->setAccessToken($cachedToken);
        }

        // Periksa apakah Access Token belum tersedia atau sudah kedaluwarsa.
        if (!$cachedToken || $client->isAccessTokenExpired()) {

            $refreshToken = config('services.google_drive.refresh_token');

            if (empty($refreshToken)) {
                throw new RuntimeException(
                    'Google Drive Refresh Token belum dikonfigurasi.'
                );
            }

            // Minta Access Token baru menggunakan Refresh Token.
            $token = $client->fetchAccessTokenWithRefreshToken(
                $refreshToken
            );

            if (isset($token['error'])) {
                Cache::forget($cacheKey);

                throw new RuntimeException(
                    'Gagal autentikasi Google Drive: ' .
                    ($token['error_description'] ?? $token['error'])
                );
            }

            if (empty($token['access_token'])) {
                throw new RuntimeException(
                    'Google tidak mengembalikan Access Token.'
                );
            }

            $client->setAccessToken($token);

            // Simpan Access Token beserta informasi kedaluwarsanya.
            $accessToken = $client->getAccessToken();

            $expiresIn = (int) ($accessToken['expires_in'] ?? 3600);

            // Perbarui 5 menit sebelum kedaluwarsa.
            Cache::put(
                $cacheKey,
                $accessToken,
                now()->addSeconds(max(60, $expiresIn - 300))
            );
        }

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
            ]
        );

        if (empty($result->id)) {
            throw new RuntimeException(
                'Google Drive tidak mengembalikan File ID.'
            );
        }

        return $result->id;
    }

    public function download(string $fileId)
    {
        if (empty($fileId)) {
            throw new RuntimeException(
                'Google Drive File ID tidak boleh kosong.'
            );
        }

        return $this->drive->files->get(
            $fileId,
            ['alt' => 'media']
        );
    }

    public function delete(string $fileId): void
    {
        if (empty($fileId)) {
            return;
        }

        $this->drive->files->delete($fileId);
    }
}
