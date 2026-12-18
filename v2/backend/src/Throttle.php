<?php
declare(strict_types=1);

namespace App;

/**
 * Limiteur de tentatives sans base de données (le schéma iRedMail ne doit pas changer) :
 * un fichier par clé, une ligne par tentative (horodatage), fenêtre glissante de 15 minutes.
 * La tentative est réservée de façon atomique (flock) AVANT la vérification du mot de passe : un contrôle
 * « lire puis écrire » laisserait passer une rafale de requêtes parallèles (testé : 45 essais pour une limite de 8).
 * ponytail: fichiers + flock, suffisant pour une appli d'admin ; passer à Redis/APCu si plusieurs serveurs web.
 */
final class Throttle
{
    public const WINDOW = 900;

    /**
     * Réserve une tentative. Retourne le nombre de tentatives dans la fenêtre, ou $max + 1 si la limite est déjà
     * atteinte (rien n'est alors ajouté : le blocage expire 15 min après la dernière tentative autorisée).
     */
    public function hit(string $key, int $max): int
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return 0; // pas de dossier inscriptible : on n'empêche pas la connexion, l'erreur apparaît dans les logs PHP
        }
        return $this->locked($key, function (array $hits) use ($max): array {
            if (count($hits) >= $max) {
                return [$hits, $max + 1];
            }
            $hits[] = time();
            return [$hits, count($hits)];
        });
    }

    /** Connexion réussie : la tentative réservée ne compte pas. */
    public function undo(string $key): void
    {
        if (is_file($this->path($key))) {
            $this->locked($key, fn (array $hits) => [array_slice($hits, 0, -1), 0]);
        }
    }

    public function clear(string $key): void
    {
        @unlink($this->path($key));
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . hash('sha256', $key);
    }

    /** Lit les horodatages encore dans la fenêtre, applique $fn sous verrou exclusif, réécrit le résultat. */
    private function locked(string $key, callable $fn): int
    {
        $f = fopen($this->path($key), 'c+');
        if (!$f || !flock($f, LOCK_EX)) {
            return 0;
        }
        $min = time() - self::WINDOW;
        $hits = array_values(array_filter(array_map('intval', explode("\n", (string) stream_get_contents($f))), fn (int $t) => $t > $min));
        [$hits, $ret] = $fn($hits);
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, implode("\n", $hits));
        fclose($f); // libère le verrou
        return $ret;
    }

    public function __construct(private string $dir)
    {
    }
}
