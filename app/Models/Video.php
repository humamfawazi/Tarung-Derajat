<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Video extends Model
{
    use HasFactory;

    protected $fillable = [
        'uploader_id',
        'title',
        'description',
        'youtube_video_id',
        'youtube_url',
        'thumbnail_url',
        'visibility',
        'status',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    public static function extractYouTubeVideoId(string $url): ?string
    {
        $parsedUrl = parse_url(trim($url));
        if (!is_array($parsedUrl)) {
            return null;
        }

        $host = strtolower((string) ($parsedUrl['host'] ?? ''));
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        $path = (string) ($parsedUrl['path'] ?? '');
        $query = (string) ($parsedUrl['query'] ?? '');
        $candidate = null;

        if ($host === 'youtu.be') {
            $candidate = explode('/', trim($path, '/'))[0] ?? null;
        } elseif ($host === 'youtube.com' || str_ends_with($host, '.youtube.com')) {
            parse_str($query, $queryParams);

            if (isset($queryParams['v']) && is_string($queryParams['v'])) {
                $candidate = $queryParams['v'];
            } else {
                $segments = array_values(array_filter(explode('/', trim($path, '/'))));
                if (count($segments) >= 2 && in_array($segments[0], ['embed', 'shorts', 'live'], true)) {
                    $candidate = $segments[1];
                }
            }
        }

        if (!is_string($candidate) || $candidate === '') {
            return null;
        }

        $candidate = preg_replace('/[^A-Za-z0-9_-]/', '', $candidate) ?? '';

        return strlen($candidate) === 11 ? $candidate : null;
    }

    public static function normalizeYouTubeUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v='.$videoId;
    }

    public static function buildYouTubeThumbnailUrl(string $videoId): string
    {
        return 'https://i.ytimg.com/vi/'.$videoId.'/hqdefault.jpg';
    }
}
