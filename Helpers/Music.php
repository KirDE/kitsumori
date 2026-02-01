<?php


namespace kirde\KobametalBot\Helpers;

use JamesHeinrich\GetID3\GetID3;

class Music
{

    public string $localPath;
    public array $id3 = [];

    public function __construct($localPath)
    {
        $this->localPath = $localPath;
    }

    public function getId3()
    {
        if (count($this->id3)) {
            return $this->id3;
        }
        // Ensure the file exists
        if (!file_exists($this->localPath)) {
            return null;
        }
        $getID3 = new getID3();
        $this->id3 = $getID3->analyze($this->localPath);
        return $this->id3;
    }

    public function getDuration(): ?int
    {
        if (!count($this->id3)) {
            $this->getId3();
        }
        return $this->id3['playtime_seconds'] ?? null;
    }

    public function getArtist(): ?string
    {
        if (!count($this->id3)) {
            $this->getId3();
        }
        return $this->id3['tags']['id3v2']['artist'][0] ?? null;
    }
    public function getTitle(): ?string
    {
        if (!count($this->id3)) {
            $this->getId3();
        }
        return $this->id3['tags']['id3v2']['title'][0] ?? null;
    }
}