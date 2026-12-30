<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Resolve only the active profile's declared assets. Never inventory the shared library. */
final readonly class MusicCatalogue
{
    private function __construct(private array $tracks, public array $titles) {}

    public static function resolve(array $profile): self
    {
        $entries = $profile['songs'] ?? [];
        if (is_array($entries) && !array_is_list($entries)) return new self([], []);
        // Existing title-only lists remain useful for /song and /psycho, but a
        // title alone must never authorize playback of a similarly named file.
        if (!is_array($entries) || !array_any($entries, static fn($entry) => is_array($entry))) {
            return new self([], BotProfile::strings($entries));
        }
        $runtime = is_file(RuntimeConfig::registryFile()) ? RuntimeConfig::shared()['runtimeRoot'] ?? null : null;
        if (!is_string($runtime) || !str_starts_with($runtime, '/')) return new self([], []);
        clearstatcache(true);
        $root = realpath($runtime);
        if ($root === false) return new self([], []);
        $root = rtrim($root, '/').'/songs';
        if (!is_dir($root) || is_link($root)) return new self([], []);

        $tracks = $seen = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) continue;
            $id = $entry['id'] ?? null;
            $title = $entry['title'] ?? null;
            $asset = $entry['asset'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$/D', $id)) continue;
            if (isset($seen[$id])) {
                unset($tracks[$id]);
                continue;
            }
            $seen[$id] = true;
            if (!is_string($title) || trim($title) === '' || !is_string($asset)
                || !preg_match('/\.(?:mp3|flac)$/iD', $asset) || strpbrk($asset, "\\\0") !== false
                || array_intersect(['', '.', '..'], explode('/', $asset))) continue;
            $path = $root.'/'.$asset;
            // Both the declaration and canonical path must refer to this exact asset.
            if (realpath($path) !== $path || !is_file($path) || !is_readable($path) || !filesize($path)) continue;
            $tracks[$id] = ['id'=>$id, 'title'=>trim($title), 'path'=>$path];
        }
        return new self($tracks, array_column($tracks, 'title'));
    }

    public function randomTitle(): ?string
    {
        return $this->titles ? $this->titles[array_rand($this->titles)] : null;
    }

    public function candidates(): array
    {
        return array_map(static fn(array $track) => ['id'=>$track['id'], 'title'=>$track['title']], array_values($this->tracks));
    }

    public function byId(string $id): ?array
    {
        return $this->tracks[$id] ?? null;
    }

    public function choose(string $request): ?array
    {
        if (isset($this->tracks[$request])) return $this->tracks[$request];
        $matches = [];
        $needle = mb_strtolower($request);
        foreach ($this->tracks as $track) {
            if (mb_strtolower($track['title']) === $needle) return $track;
            if ($request === '' || mb_stripos($track['title'], $request) !== false) $matches[] = $track;
        }
        return $matches ? $matches[array_rand($matches)] : null;
    }
}
