<?php
declare(strict_types=1);

namespace App;

/**
 * Limiteur de tentatives sans base de données (le schéma iRedMail ne doit pas changer) :
 * un fichier par clé, une ligne par échec (horodatage), fenêtre glissante de 15 minutes.
 * ponytail: fichiers + flock, suffisant pour une appli d'admin ; passer à Redis/APCu si plusieurs serveurs web.
 */
final class Throttle
{
    public const WINDOW = 900;

    public function __construct(private string $dir)
    {
    }

    public function tooMany(string $key, int $max): bool
    {
        return count($this->hits($key)) >= $max;
    }

    public function fail(string $key): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return; // pas de dossier inscriptible : on n'empêche pas la connexion, l'erreur apparaît dans les logs PHP
        }
        file_put_contents($this->path($key), implode("\n", [...$this->hits($key), time()]), LOCK_EX);
    }

    public function clear(string $key): void
    {
        @unlink($this->path($key));
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . hash('sha256', $key);
    }

    /** @return int[] horodatages des échecs encore dans la fenêtre */
    private function hits(string $key): array
    {
        $lines = @file($this->path($key), FILE_IGNORE_NEW_LINES) ?: [];
        $min = time() - self::WINDOW;
        return array_values(array_filter(array_map('intval', $lines), fn (int $t) => $t > $min));
    }
}
