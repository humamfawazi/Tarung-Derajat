<?php

namespace App\Services;

use Google\Client;
use Google\Service\YouTube;
use Google\Service\YouTube\Video;
use Google\Service\YouTube\VideoSnippet;
use Google\Service\YouTube\VideoStatus;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class YouTubeService
{
    private ?Client $client = null;
    private YouTubeTokenStore $tokenStore;

    public function __construct(YouTubeTokenStore $tokenStore)
    {
        $this->tokenStore = $tokenStore;
    }

    private function getAuthorizedClient(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $clientId = (string) config('services.youtube.client_id');
        $clientSecret = (string) config('services.youtube.client_secret');
        $refreshToken = $this->tokenStore->getRefreshToken();

        if ($clientId === '' || $clientSecret === '' || $refreshToken === null || trim($refreshToken) === '') {
            throw new RuntimeException('YouTube OAuth belum connect. Klik tombol Connect YouTube di Dashboard Admin.');
        }

        $client = new Client();
        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setAccessType('offline');
        $client->setScopes([YouTube::YOUTUBE_UPLOAD]);

        $token = $client->fetchAccessTokenWithRefreshToken($refreshToken);

        if (isset($token['error'])) {
            if (($token['error'] ?? '') === 'invalid_grant') {
                // Stored refresh token is no longer valid in Google; require reconnect.
                $this->tokenStore->clearRefreshToken();

                throw new RuntimeException('Refresh token YouTube tidak valid. Silakan reconnect YouTube di Dashboard Admin.');
            }

            $description = isset($token['error_description']) ? ' ('.$token['error_description'].')' : '';

            throw new RuntimeException('Gagal refresh access token YouTube: '.$token['error'].$description);
        }

        $client->setAccessToken($token);
        $this->client = $client;

        return $this->client;
    }

    /**
     * @return array<string, string>
     */
    public function upload(UploadedFile $file, string $title, ?string $description, string $privacyStatus = 'unlisted'): array
    {
        $youtube = new YouTube($this->getAuthorizedClient());

        $snippet = new VideoSnippet();
        $snippet->setTitle($title);
        $snippet->setDescription($description ?? '');

        $status = new VideoStatus();
        $status->setPrivacyStatus($privacyStatus);

        $video = new Video();
        $video->setSnippet($snippet);
        $video->setStatus($status);

        $response = $youtube->videos->insert(
            'snippet,status',
            $video,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType() ?: 'video/mp4',
                'uploadType' => 'multipart',
            ]
        );

        $videoId = (string) $response->getId();

        $thumbnail = '';
        $thumbs = $response->getSnippet()?->getThumbnails();
        if ($thumbs !== null && $thumbs->getHigh() !== null) {
            $thumbnail = (string) $thumbs->getHigh()->getUrl();
        } elseif ($thumbs !== null && $thumbs->getDefault() !== null) {
            $thumbnail = (string) $thumbs->getDefault()->getUrl();
        }

        return [
            'video_id' => $videoId,
            'youtube_url' => 'https://www.youtube.com/watch?v='.$videoId,
            'thumbnail_url' => $thumbnail,
        ];
    }
}
